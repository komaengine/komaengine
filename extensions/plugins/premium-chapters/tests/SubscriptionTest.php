<?php

use App\Engine\Settings\Settings;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use KomaEngine\PremiumChapters\Http\CheckoutController;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\Subscription;
use KomaEngine\PremiumChapters\SiteTag;
use KomaEngine\PremiumChapters\StripeConnection;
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

/** A subscription whose renewal failed, as Stripe returns it with its latest invoice. */
function unpaidSubscription(User $user, string $status = 'past_due', array $invoice = []): array
{
    return stripeSubscription($user, $status, ['latest_invoice' => array_replace([
        'id' => 'in_fixture', 'object' => 'invoice', 'status' => 'open', 'hosted_invoice_url' => 'https://invoice.stripe.test/i/fixture',
    ], $invoice)]);
}

test('a reader whose renewal failed pays for it instead of subscribing twice', function (string $status) {
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader));
    app(Subscriptions::class)->sync(stripeSubscription($reader, $status));

    $this->actingAs($reader)->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertSeeText('Your subscription is waiting for a payment. Pay it to read every paid chapter, or buy this chapter for USD 1.99.')
        ->assertSee('Pay for your subscription</button>', false)
        ->assertDontSee('Subscribe for USD 9.99 a month');
    $this->actingAs($reader)->get(route('plugin.premium-chapters.purchases'))
        ->assertSee('Pay for your subscription</button>', false)
        ->assertDontSee('Subscribe for USD 9.99 a month');

    $stripe = routedStripe(['GET /v1/subscriptions/sub_fixture_'.$reader->id => unpaidSubscription($reader, $status)]);
    $this->actingAs($reader)->post($this->subscribe)->assertRedirect('https://invoice.stripe.test/i/fixture');

    expect($stripe->sent())->toBe(['GET /v1/subscriptions/sub_fixture_'.$reader->id])
        ->and($stripe->requests[0]['params'])->toBe(['expand' => ['latest_invoice']]);
})->with(['past_due', 'unpaid', 'incomplete']);

test('the unpaid subscription can be paid after the plan is off sale', function () {
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader, 'past_due'));
    app(Settings::class)->set('plugin.premium-chapters.plan', null);
    ChapterPrice::query()->update(['currency' => 'eur']);

    $this->actingAs($reader)->get(premiumReaderUrl($this->site->paid))
        ->assertSeeText('Your subscription is waiting for a payment. Pay it to read this and every other paid chapter.')
        ->assertSee('Pay for your subscription</button>', false);

    routedStripe(['GET /v1/subscriptions/sub_fixture_'.$reader->id => unpaidSubscription($reader)]);
    $this->actingAs($reader)->post($this->subscribe)->assertRedirect('https://invoice.stripe.test/i/fixture');
});

test('a subscription with nothing to pay online never leads to a second one', function (Closure $answer, string $message) {
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader, 'past_due'));
    $stripe = routedStripe(['GET /v1/subscriptions/sub_fixture_'.$reader->id => $answer($reader)]);

    $this->actingAs($reader)->post($this->subscribe)
        ->assertRedirect(route('plugin.premium-chapters.purchases'))
        ->assertSessionHas(CheckoutController::STATUS, $message);

    expect($stripe->sent())->not->toContain('POST /v1/checkout/sessions');
})->with([
    'a draft invoice' => [fn (User $user) => unpaidSubscription($user, 'unpaid', ['status' => 'draft', 'hosted_invoice_url' => null]), 'Your subscription is waiting for a payment that cannot be made here. Contact this site before you subscribe again.'],
    'no invoice' => [fn (User $user) => stripeSubscription($user, 'paused', ['latest_invoice' => null]), 'Your subscription is waiting for a payment that cannot be made here. Contact this site before you subscribe again.'],
    'Stripe is down' => [fn (User $user) => [500, ['error' => ['type' => 'api_error', 'message' => 'Down.']]], 'Your subscription is waiting for a payment, and Stripe could not be reached. Try again in a moment.'],
    'paid meanwhile' => [fn (User $user) => stripeSubscription($user), 'Your subscription is active. Every paid chapter is unlocked.'],
]);

test('a subscription that ended unnoticed, or was made with other keys, lets the reader subscribe', function (?string $status) {
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader, 'past_due'));
    $new = ['POST /v1/checkout/sessions' => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/new']];
    routedStripe($new + ($status === null ? [] : ['GET /v1/subscriptions/sub_fixture_'.$reader->id => stripeSubscription($reader, $status)]));

    $this->actingAs($reader)->post($this->subscribe)->assertRedirect('https://checkout.stripe.test/new');

    expect(Subscription::query()->sole()->status)->toBe($status ?? 'past_due');
})->with(['canceled' => 'canceled', 'other keys' => null]);

test('a reader whose Stripe customer is gone subscribes as a new one', function () {
    Subscription::create(['user_id' => $this->site->reader->id, 'stripe_customer_id' => 'cus_fixture_gone', 'stripe_subscription_id' => 'sub_fixture_old', 'status' => 'canceled']);
    $stripe = routedStripe(['POST /v1/checkout/sessions' => fn (array $params): array => isset($params['customer'])
        ? [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'param' => 'customer', 'message' => 'No such customer.']]]
        : ['id' => 'cs_fixture_new', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/new']]);

    $this->actingAs($this->site->reader)->post($this->subscribe)->assertRedirect('https://checkout.stripe.test/new');

    expect($stripe->sent())->toHaveCount(2)
        ->and(array_diff_key($stripe->requests[0]['params'], ['customer' => 1]))->toBe($stripe->requests[1]['params']);
});

test('a plan the Stripe account does not have is not on sale, and staff are told why', function () {
    Exceptions::fake();
    Subscription::create(['user_id' => $this->site->reader->id, 'stripe_customer_id' => 'cus_fixture_old', 'stripe_subscription_id' => 'sub_fixture_old', 'status' => 'canceled']);
    $stripe = routedStripe(['POST /v1/checkout/sessions' => [400, ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'param' => 'line_items[0][price]', 'message' => 'No such price.']]]]);

    $this->actingAs($this->site->reader)->post($this->subscribe)->assertSessionHas(CheckoutController::STATUS, 'Subscriptions are not on sale right now.');

    expect($stripe->sent())->toHaveCount(2);
    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'Save the plan again under Premium Chapters → Settings.'));
});

test('the period end is stored in the site\'s own time', function (string $zone, string $date) {
    config(['app.timezone' => $zone]);
    $before = date_default_timezone_get();
    date_default_timezone_set($zone);

    try {
        // 31 January 2027, 18:30 UTC.
        app(Subscriptions::class)->sync(stripeSubscription($this->site->reader, 'active', ['items' => ['object' => 'list', 'data' => [['id' => 'si_fixture', 'object' => 'subscription_item', 'current_period_end' => 1801420200]]]]));

        $row = Subscription::query()->sole();
        expect($row->current_period_end->getTimestamp())->toBe(1801420200);
        $this->actingAs($this->site->reader)->get(route('plugin.premium-chapters.purchases'))->assertSee("The current period ends {$date}.");
    } finally {
        date_default_timezone_set($before);
    }
})->with([['Asia/Tokyo', '1 Feb 2027'], ['America/New_York', '31 Jan 2027'], ['UTC', '31 Jan 2027']]);

/** Start a subscription Checkout that Stripe then reports as `$session`. */
function startedCheckout(Tests\TestCase $test, array $session, array $routes = [], array $from = []): RoutedStripeHttp
{
    routedStripe(['POST /v1/checkout/sessions' => ['id' => 'cs_fixture_first', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/first']]);
    $test->actingAs($test->site->reader)->post($test->subscribe, $from)->assertRedirect('https://checkout.stripe.test/first');

    return routedStripe($routes + [
        'GET /v1/checkout/sessions/cs_fixture_first' => ['id' => 'cs_fixture_first', 'object' => 'checkout.session', ...$session],
        'POST /v1/checkout/sessions' => ['id' => 'cs_fixture_next', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/next'],
    ]);
}

test('Subscribe again goes on with the Checkout still open', function () {
    $stripe = startedCheckout($this, ['status' => 'open', 'url' => 'https://checkout.stripe.test/first']);

    $this->actingAs($this->site->reader)->post($this->subscribe)->assertRedirect('https://checkout.stripe.test/first');

    expect($stripe->sent())->toBe(['GET /v1/checkout/sessions/cs_fixture_first']);
});

test('an open Checkout for another plan or chapter is closed before the next one', function (bool $newPlan) {
    $stripe = startedCheckout($this, ['status' => 'open', 'url' => 'https://checkout.stripe.test/first'], [
        'POST /v1/checkout/sessions/cs_fixture_first/expire' => ['id' => 'cs_fixture_first', 'object' => 'checkout.session', 'status' => 'expired'],
    ]);
    if ($newPlan) {
        app(Settings::class)->set('plugin.premium-chapters.plan', ['price' => 'price_fixture_new'] + app(Settings::class)->get('plugin.premium-chapters.plan'));
    }

    $this->actingAs($this->site->reader)->post($this->subscribe, $newPlan ? [] : ['chapter' => (string) $this->site->paid->id])->assertRedirect('https://checkout.stripe.test/next');

    expect($stripe->sent())->toBe(['GET /v1/checkout/sessions/cs_fixture_first', 'POST /v1/checkout/sessions/cs_fixture_first/expire', 'POST /v1/checkout/sessions']);
})->with(['another plan' => true, 'another chapter' => false]);

test('a Checkout paid before the site heard of it is recorded, not paid again', function () {
    $reader = $this->site->reader;
    $stripe = startedCheckout($this, ['status' => 'complete', 'subscription' => 'sub_fixture_'.$reader->id], ['GET /v1/subscriptions/sub_fixture_'.$reader->id => stripeSubscription($reader)]);

    $this->actingAs($reader)->post($this->subscribe)->assertSessionHas(CheckoutController::STATUS, 'Your subscription is active. Every paid chapter is unlocked.');

    expect($stripe->sent())->not->toContain('POST /v1/checkout/sessions')->and(readsPaidChapter($this, $reader))->toBeTrue();
});

test('no second Checkout starts while Stripe cannot say what became of the first', function () {
    $stripe = startedCheckout($this, [], ['GET /v1/checkout/sessions/cs_fixture_first' => [500, ['error' => ['type' => 'api_error', 'message' => 'Down.']]]]);

    $this->actingAs($this->site->reader)->post($this->subscribe)->assertSessionHas(CheckoutController::STATUS, 'Checkout could not start. Try again in a moment.');

    expect($stripe->sent())->not->toContain('POST /v1/checkout/sessions');
});

test('a Checkout that expired, or was made with other keys, does not hold up a new one', function (?string $status) {
    startedCheckout($this, ['status' => $status], $status === null ? ['GET /v1/checkout/sessions/cs_fixture_first' => [404, ['error' => ['type' => 'invalid_request_error', 'message' => 'No such session.']]]] : []);

    $this->actingAs($this->site->reader)->post($this->subscribe)->assertRedirect('https://checkout.stripe.test/next');
})->with(['expired' => 'expired', 'other keys' => null]);

test('every unpaid subscription is looked at before a new one starts', function (?string $newer) {
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader, 'past_due'));
    app(Subscriptions::class)->sync(stripeSubscription($reader, 'past_due', ['id' => 'sub_fixture_newer']));
    $stripe = routedStripe(['GET /v1/subscriptions/sub_fixture_'.$reader->id => unpaidSubscription($reader)]
        + ($newer === null ? [] : ['GET /v1/subscriptions/sub_fixture_newer' => stripeSubscription($reader, $newer, ['id' => 'sub_fixture_newer'])]));

    $this->actingAs($reader)->post($this->subscribe)->assertRedirect('https://invoice.stripe.test/i/fixture');

    expect($stripe->sent())->toBe(['GET /v1/subscriptions/sub_fixture_newer', 'GET /v1/subscriptions/sub_fixture_'.$reader->id]);
})->with(['the newer one ended' => 'canceled', 'the newer one is of other keys' => null]);

test('a reader is not asked to pay a subscription the Stripe account does not have', function () {
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader, 'past_due'));
    $page = function () use ($reader) {
        app()->forgetScopedInstances();

        return $this->actingAs($reader)->get(route('plugin.premium-chapters.purchases'));
    };
    $page()->assertSee('Pay for your subscription</button>', false);

    routedStripe(['POST /v1/checkout/sessions' => ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/new']]);
    $this->actingAs($reader)->post($this->subscribe)->assertRedirect('https://checkout.stripe.test/new');
    $page()->assertDontSee('Pay for your subscription')->assertSee('Subscribe for USD 9.99 a month');

    // The right keys come back, and with them the debt.
    routedStripe(['GET /v1/subscriptions/sub_fixture_'.$reader->id => unpaidSubscription($reader)]);
    Subscriptions::fetch(StripeConnection::client(PREMIUM_TEST_SECRET_KEY), 'sub_fixture_'.$reader->id);
    $page()->assertSee('Pay for your subscription</button>', false);
});

test('a subscription paid by an account deleted meanwhile is kept, and staff are told to cancel it', function () {
    Log::spy();
    $reader = $this->site->reader;
    $paid = stripeSubscription($reader);
    $reader->delete();

    sendSubscriptionEvent($this, 'customer.subscription.created', $paid, $paid);

    expect(Subscription::query()->sole()->only(['user_id', 'status']))->toBe(['user_id' => null, 'status' => 'active'])
        ->and(Entitlement::count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->with("Premium Chapters: Recorded subscription {$paid['id']} for user #{$reader->id} (active). That account no longer exists: cancel the subscription in Stripe.");
});

test('two clicks at once never open two Checkouts', function () {
    $reader = $this->site->reader;
    // The second click arrives while Stripe is still answering the first.
    $inside = null;
    routedStripe(['POST /v1/checkout/sessions' => function () use ($reader, &$inside): array {
        $inside = Cache::lock('premium-chapters:subscribe:'.$reader->id, 1)->get();

        return ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.test/new'];
    }]);

    $this->actingAs($reader)->post($this->subscribe)->assertRedirect('https://checkout.stripe.test/new');
    expect($inside)->toBeFalse();

    // Released afterwards; while another request holds it, nobody asks Stripe.
    $lock = Cache::lock('premium-chapters:subscribe:'.$reader->id, 60);
    expect($lock->get())->toBeTrue();
    $stripe = routedStripe();
    Sleep::fake(syncWithCarbon: true);
    $this->actingAs($reader)->post($this->subscribe)->assertSessionHas(CheckoutController::STATUS, 'Checkout could not start. Try again in a moment.');
    expect($stripe->requests)->toBe([]);
});
