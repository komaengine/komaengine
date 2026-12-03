<?php

use App\Engine\Settings\Settings;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Http\CheckoutController;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\Subscription;
use KomaEngine\PremiumChapters\SiteTag;
use KomaEngine\PremiumChapters\StripeCredentials;
use KomaEngine\PremiumChapters\Subscriptions;
use Stripe\ApiRequestor;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
    enablePremiumChapters();
    $this->site = seedPremiumSite();
    savePremiumPlan();
    $this->subscribe = route('plugin.premium-chapters.subscribe');
    $this->eventCount = 0;
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

/** Post a subscription event while Stripe answers with `$current` for that subscription. */
function sendSubscriptionEvent(Tests\TestCase $test, string $type, array $eventObject, array $current): void
{
    routedStripe(['GET /v1/subscriptions/'.$current['id'] => $current]);
    postStripeEvent($test, stripeEvent($type, $eventObject, 'evt_fixture_'.(++$test->eventCount)))->assertOk();
}

function readsPaidChapter(Tests\TestCase $test, User $user): bool
{
    return $test->actingAs($user)->get(premiumReaderUrl($test->site->paid))->getStatusCode() === 200;
}

test('Subscribe starts a Stripe Checkout for the plan that names the reader in the subscription', function () {
    $stripe = routedStripe(['POST /v1/checkout/sessions' => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_fixture_sub']]);
    $reader = $this->site->reader;
    $chapter = $this->site->paid;

    $this->actingAs($reader)->post($this->subscribe, ['chapter' => (string) $chapter->id])
        ->assertRedirect('https://checkout.stripe.com/c/pay/cs_fixture_sub');

    $ids = [...SiteTag::metadata(), 'koma_user_id' => (string) $reader->id];
    expect($stripe->sent())->toBe(['POST /v1/checkout/sessions'])
        ->and($stripe->requests[0]['params'])->toBe([
            'mode' => 'subscription',
            'line_items' => [['price' => 'price_fixture_plan', 'quantity' => 1]],
            'client_reference_id' => (string) $reader->id,
            'metadata' => $ids,
            'subscription_data' => ['metadata' => $ids],
            'managed_payments' => ['enabled' => 'false'],
            'success_url' => route('plugin.premium-chapters.subscribed', ['chapter' => $chapter->id]).'&session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => premiumReaderUrl($chapter),
        ]);
});

test('Subscribe reuses the reader\'s Stripe customer', function () {
    Subscription::create(['user_id' => $this->site->reader->id, 'stripe_customer_id' => 'cus_fixture_old', 'stripe_subscription_id' => 'sub_fixture_old', 'status' => 'canceled']);
    $stripe = routedStripe(['POST /v1/checkout/sessions' => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_fixture_sub']]);

    $this->actingAs($this->site->reader)->post($this->subscribe)->assertRedirect('https://checkout.stripe.com/c/pay/cs_fixture_sub');

    expect($stripe->requests[0]['params']['customer'])->toBe('cus_fixture_old')
        ->and($stripe->requests[0]['params']['cancel_url'])->toBe(route('plugin.premium-chapters.purchases'));
});

test('Subscribe calls nobody when there is nothing to sell', function (Closure $setUp, string $message) {
    $setUp($this->site);
    $stripe = routedStripe();

    $this->actingAs($this->site->reader)->post($this->subscribe, ['chapter' => (string) $this->site->paid->id])
        ->assertRedirect(premiumReaderUrl($this->site->paid))
        ->assertSessionHas(CheckoutController::STATUS, $message);

    expect($stripe->requests)->toBe([]);
})->with([
    'no plan' => [fn () => app(Settings::class)->set('plugin.premium-chapters.plan', null), 'Subscriptions are not on sale right now.'],
    'a plan in another currency' => [fn () => app(Settings::class)->set('plugin.premium-chapters.currency', 'eur'), 'Subscriptions are not on sale right now.'],
    'no secret key' => [fn () => StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, ''), 'Subscriptions are not on sale right now.'],
    'already subscribed' => [fn ($site) => app(Subscriptions::class)->sync(stripeSubscription($site->reader)), 'Your subscription already unlocks every paid chapter.'],
]);

test('Subscribe needs a signed-in reader', function () {
    $this->post($this->subscribe)->assertRedirect(route('login'));
});

test('a chapter in a hidden series is never the way back', function () {
    $this->site->series->update(['is_public' => false]);
    $stripe = routedStripe(['POST /v1/checkout/sessions' => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_fixture_sub']]);

    $this->actingAs($this->site->reader)->post($this->subscribe, ['chapter' => (string) $this->site->paid->id]);

    expect($stripe->requests[0]['params']['cancel_url'])->toBe(route('plugin.premium-chapters.purchases'))
        ->and($stripe->requests[0]['params']['success_url'])->toBe(route('plugin.premium-chapters.subscribed').'?session_id={CHECKOUT_SESSION_ID}')
        ->and(json_encode($stripe->requests[0]['params']))->not->toContain('ink-harbor');
});

test('a subscriber reads every paid chapter, its page images, and sees it unlocked', function () {
    $reader = $this->site->reader;
    $subscription = stripeSubscription($reader);
    expect(readsPaidChapter($this, $reader))->toBeFalse();

    sendSubscriptionEvent($this, 'customer.subscription.created', $subscription, $subscription);

    expect(readsPaidChapter($this, $reader))->toBeTrue()
        ->and(Subscription::query()->sole()->only(['user_id', 'stripe_customer_id', 'stripe_subscription_id', 'status']))->toBe([
            'user_id' => $reader->id,
            'stripe_customer_id' => 'cus_fixture_'.$reader->id,
            'stripe_subscription_id' => 'sub_fixture_'.$reader->id,
            'status' => 'active',
        ])
        ->and(Subscription::query()->sole()->current_period_end->getTimestamp())->toBe($subscription['items']['data'][0]['current_period_end'])
        ->and(Entitlement::query()->sole()->only(['user_id', 'kind', 'source', 'revoked_at']))->toBe([
            'user_id' => $reader->id, 'kind' => 'subscription', 'source' => 'subscription', 'revoked_at' => null,
        ]);

    $this->actingAs($reader)->get(route('media.page', [$this->site->series, $this->site->paid, $this->site->pages[0]]))->assertOk();
    $this->actingAs($reader)->get(route('series.show', $this->site->series))->assertSee('<span class="chapter-badge">Unlocked</span>', false);
    $this->actingAs($this->site->buyer)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
});

test('cancelling at period end keeps chapters readable until Stripe ends the subscription', function () {
    $reader = $this->site->reader;
    $active = stripeSubscription($reader);
    $ending = stripeSubscription($reader, overrides: ['cancel_at_period_end' => true]);
    $ended = stripeSubscription($reader, 'canceled', ['cancel_at_period_end' => true]);

    sendSubscriptionEvent($this, 'customer.subscription.created', $active, $active);
    sendSubscriptionEvent($this, 'customer.subscription.updated', $ending, $ending);
    expect(readsPaidChapter($this, $reader))->toBeTrue();

    $this->travel(32)->days();
    sendSubscriptionEvent($this, 'customer.subscription.deleted', $ended, $ended);

    expect(readsPaidChapter($this, $reader))->toBeFalse()
        ->and(Subscription::query()->sole()->status)->toBe('canceled')
        ->and(Entitlement::query()->sole()->only(['kind', 'reason']))->toBe(['kind' => 'subscription', 'reason' => 'canceled'])
        ->and(Entitlement::query()->sole()->revoked_at)->not->toBeNull();
});

test('a failed renewal locks chapters while Stripe says so, and paying unlocks them again', function () {
    $reader = $this->site->reader;
    $id = 'sub_fixture_'.$reader->id;
    $invoice = fn (string $status) => ['id' => 'in_fixture_'.$status, 'object' => 'invoice', 'status' => $status,
        'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => $id, 'metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $reader->id]]]];

    sendSubscriptionEvent($this, 'customer.subscription.created', stripeSubscription($reader), stripeSubscription($reader));
    sendSubscriptionEvent($this, 'invoice.payment_failed', $invoice('open'), stripeSubscription($reader, 'past_due'));

    expect(readsPaidChapter($this, $reader))->toBeFalse()
        ->and(Subscription::query()->sole()->status)->toBe('past_due');

    sendSubscriptionEvent($this, 'invoice.paid', $invoice('paid'), stripeSubscription($reader));

    expect(readsPaidChapter($this, $reader))->toBeTrue()
        ->and(Entitlement::query()->orderBy('id')->get()->map->only(['reason'])->all())->toBe([['reason' => 'past_due'], ['reason' => null]]);
});

test('an invoice from before Stripe moved the subscription under parent is read too', function () {
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader));

    sendSubscriptionEvent($this, 'invoice.payment_failed', ['id' => 'in_fixture_old', 'object' => 'invoice', 'subscription' => 'sub_fixture_'.$reader->id], stripeSubscription($reader, 'unpaid'));

    expect(Subscription::query()->sole()->status)->toBe('unpaid')->and(readsPaidChapter($this, $reader))->toBeFalse();
});

test('only active and trialing subscriptions unlock', function (string $status, bool $reads) {
    app(Subscriptions::class)->sync(stripeSubscription($this->site->reader, $status));

    expect(readsPaidChapter($this, $this->site->reader))->toBe($reads);
})->with([
    ['active', true], ['trialing', true], ['past_due', false], ['unpaid', false],
    ['incomplete', false], ['incomplete_expired', false], ['paused', false], ['canceled', false],
]);

test('the status comes from Stripe, not from an event that arrives late', function () {
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader));

    // An old "updated" event, delivered after the subscription ended.
    sendSubscriptionEvent($this, 'customer.subscription.updated', stripeSubscription($reader), stripeSubscription($reader, 'canceled'));

    expect(readsPaidChapter($this, $reader))->toBeFalse()->and(Subscription::query()->sole()->status)->toBe('canceled');
});

test('subscriptions this module did not start are left alone, without asking Stripe', function () {
    $stripe = routedStripe();
    $foreign = stripeSubscription($this->site->reader, overrides: ['id' => 'sub_fixture_foreign', 'metadata' => []]);

    postStripeEvent($this, stripeEvent('customer.subscription.created', $foreign))->assertOk();
    postStripeEvent($this, stripeEvent('invoice.paid', ['id' => 'in_fixture_foreign', 'object' => 'invoice', 'subscription' => 'sub_fixture_foreign'], 'evt_fixture_2'))->assertOk();

    expect($stripe->requests)->toBe([])->and(Subscription::count())->toBe(0);
});

test('a completed subscription Checkout links the subscription', function () {
    $reader = $this->site->reader;
    $session = ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete',
        'subscription' => 'sub_fixture_'.$reader->id, 'client_reference_id' => (string) $reader->id,
        'metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $reader->id]];

    sendSubscriptionEvent($this, 'checkout.session.completed', $session, stripeSubscription($reader, 'trialing'));

    expect(Subscription::query()->sole()->status)->toBe('trialing')->and(readsPaidChapter($this, $reader))->toBeTrue();
});

test('the return page starts the subscription at once and goes back to the chapter', function () {
    $reader = $this->site->reader;
    routedStripe([
        'GET /v1/checkout/sessions/cs_fixture_sub' => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete',
            'subscription' => 'sub_fixture_'.$reader->id, 'client_reference_id' => (string) $reader->id,
            'metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $reader->id]],
        'GET /v1/subscriptions/sub_fixture_'.$reader->id => stripeSubscription($reader),
    ]);

    $this->actingAs($reader)->get(route('plugin.premium-chapters.subscribed', ['chapter' => $this->site->paid->id, 'session_id' => 'cs_fixture_sub']))
        ->assertRedirect(premiumReaderUrl($this->site->paid))
        ->assertSessionHas(CheckoutController::STATUS, 'Your subscription is active. Every paid chapter is unlocked.');

    expect(readsPaidChapter($this, $reader))->toBeTrue();
});

test('the return page grants nothing unless the session is this reader\'s finished subscription', function (Closure $session) {
    $reader = $this->site->reader;
    $stripe = routedStripe([
        'GET /v1/checkout/sessions/cs_fixture_sub' => $session($reader, $this->site->buyer),
        'GET /v1/subscriptions/sub_fixture_'.$reader->id => stripeSubscription($reader),
    ]);

    $this->actingAs($reader)->get(route('plugin.premium-chapters.subscribed', ['session_id' => 'cs_fixture_sub']))
        ->assertRedirect(route('plugin.premium-chapters.purchases'))
        ->assertSessionHas(CheckoutController::STATUS, 'We have not received your payment yet. If you paid, your subscription starts within a few minutes.');

    expect($stripe->sent())->toBe(['GET /v1/checkout/sessions/cs_fixture_sub'])->and(Subscription::count())->toBe(0);
})->with([
    'another reader\'s' => [fn ($reader, $other) => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete', 'subscription' => 'sub_fixture_'.$reader->id, 'client_reference_id' => (string) $other->id, 'metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $other->id]]],
    'still open' => [fn ($reader) => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'open', 'subscription' => null, 'client_reference_id' => (string) $reader->id, 'metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $reader->id]]],
    'a one-time purchase' => [fn ($reader) => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'complete', 'subscription' => 'sub_fixture_'.$reader->id, 'client_reference_id' => (string) $reader->id, 'metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $reader->id]]],
    'not this module\'s' => [fn ($reader) => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete', 'subscription' => 'sub_fixture_'.$reader->id, 'client_reference_id' => (string) $reader->id, 'metadata' => []]],
    'another site\'s' => [fn ($reader) => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete', 'subscription' => 'sub_fixture_'.$reader->id, 'client_reference_id' => (string) $reader->id, 'metadata' => anotherSiteMetadata(['koma_user_id' => (string) $reader->id])]],
]);

test('the locked page and My purchases offer the subscription', function () {
    $reader = $this->site->reader;

    $this->actingAs($reader)->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertSee('Buy this chapter for USD 1.99, or subscribe for USD 9.99 a month to read every paid chapter.')
        ->assertSee('<input type="hidden" name="chapter" value="'.$this->site->paid->id.'">', false)
        ->assertSeeInOrder(['<div class="premium-chapters-actions" style="margin: 0.5rem -0.25rem;">', 'style="display: inline-block; margin: 0.25rem;">', 'Buy for USD 1.99', 'style="display: inline-block; margin: 0.25rem;">', 'Subscribe for USD 9.99 a month', '</div>'], false)
        ->assertSee('<button type="submit" class="koma-button">Buy for USD 1.99</button>', false)
        ->assertSee('<button type="submit" class="koma-button koma-button-quiet">Subscribe for USD 9.99 a month</button>', false);

    $this->actingAs($reader)->get(route('plugin.premium-chapters.purchases'))
        ->assertOk()
        ->assertSee('<button type="submit" class="koma-button">Subscribe for USD 9.99 a month</button>', false);

    app(Subscriptions::class)->sync(stripeSubscription($reader));

    $this->actingAs($reader)->get(route('plugin.premium-chapters.purchases'))
        ->assertSee('Active: every paid chapter is unlocked.')
        ->assertDontSee('Subscribe for USD 9.99 a month');
});

test('a signed-out reader is told they can buy or subscribe after signing in', function () {
    $this->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertSee('Sign in to buy this chapter for USD 1.99, or to subscribe for USD 9.99 a month and read every paid chapter.')
        ->assertDontSee('premium-chapters-offer', false)
        ->assertDontSee('name="chapter"', false);
});
