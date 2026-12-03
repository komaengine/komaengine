<?php

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\Subscription;
use KomaEngine\PremiumChapters\Models\WebhookEvent;
use KomaEngine\PremiumChapters\SiteTag;
use Stripe\ApiRequestor;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

// The B5 owner gate found this: two sites on one Stripe account, whose
// readers and chapters share IDs, each acting on the other's sales.

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
    enablePremiumChapters();
    $this->site = seedPremiumSite();
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

/**
 * A paid chapter purchase made on another site, naming a reader and a
 * chapter with this site's IDs.
 *
 * @return array<string, mixed>
 */
function anotherSitesPurchase(User $user, Chapter $chapter, string $paymentIntent = 'pi_fixture_elsewhere'): array
{
    return paidSession($user, $chapter, [
        'id' => 'cs_fixture_'.$paymentIntent,
        'payment_intent' => $paymentIntent,
        'metadata' => anotherSiteMetadata(['koma_user_id' => (string) $user->id, 'koma_chapter_id' => (string) $chapter->id]),
    ]);
}

/** @return array<string, mixed> */
function anotherSitesSubscription(User $user, string $status = 'active'): array
{
    return stripeSubscription($user, $status, ['id' => 'sub_fixture_elsewhere', 'metadata' => anotherSiteMetadata(['koma_user_id' => (string) $user->id])]);
}

test('the tag comes from the application key, and a rotated key still recognises it', function () {
    $tag = SiteTag::metadata();

    expect($tag['koma_plugin'])->toBe('premium-chapters')
        ->and($tag[SiteTag::KEY])->toMatch('/^[0-9a-f]{32}$/')
        ->and(SiteTag::owns($tag))->toBeTrue()
        ->and(SiteTag::owns([...$tag, 'koma_user_id' => '7']))->toBeTrue()
        ->and(SiteTag::owns(['koma_plugin' => 'premium-chapters']))->toBeFalse()
        ->and(SiteTag::owns(anotherSiteMetadata()))->toBeFalse()
        ->and(SiteTag::owns([...$tag, 'koma_plugin' => 'another-plugin']))->toBeFalse()
        ->and(SiteTag::owns([...$tag, SiteTag::KEY => 7]))->toBeFalse()
        ->and(SiteTag::owns(null))->toBeFalse();

    config(['app.previous_keys' => [config('app.key')], 'app.key' => 'plain-fixture-next-site-key']);

    expect(SiteTag::metadata()[SiteTag::KEY])->not->toBe($tag[SiteTag::KEY])
        ->and(SiteTag::owns($tag))->toBeTrue();

    config(['app.previous_keys' => []]);

    expect(SiteTag::owns($tag))->toBeFalse();
});

test('a webhook does not unlock another site\'s purchase', function (Closure $session) {
    $stripe = routedStripe();

    postStripeEvent($this, stripeEvent('checkout.session.completed', $session($this->site)))->assertOk();

    expect(Entitlement::count())->toBe(0)
        ->and($stripe->requests)->toBe([])
        ->and(WebhookEvent::query()->sole()->processed_at)->not->toBeNull();
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
})->with([
    'another site\'s' => [fn ($site) => anotherSitesPurchase($site->reader, $site->paid)],
    'no site tag' => [fn ($site) => paidSession($site->reader, $site->paid, ['metadata' => ['koma_plugin' => 'premium-chapters', 'koma_user_id' => (string) $site->reader->id, 'koma_chapter_id' => (string) $site->paid->id]])],
]);

test('a refund or dispute of another site\'s payment records nothing here', function (array $event) {
    routedStripe([
        'GET /v1/checkout/sessions' => stripeList('/v1/checkout/sessions', [anotherSitesPurchase($this->site->reader, $this->site->paid)]),
    ]);

    postStripeEvent($this, $event)->assertOk();

    expect(Entitlement::count())->toBe(0);
})->with([
    'refunded' => [stripeEvent('charge.refunded', ['id' => 'ch_fixture_elsewhere', 'object' => 'charge', 'refunded' => true, 'payment_intent' => 'pi_fixture_elsewhere'])],
    'disputed' => [stripeEvent('charge.dispute.created', ['id' => 'dp_fixture_elsewhere', 'object' => 'dispute', 'status' => 'needs_response', 'charge' => 'ch_fixture_elsewhere', 'payment_intent' => 'pi_fixture_elsewhere'])],
]);

test('another site\'s subscription events are not followed', function (Closure $event) {
    $reader = $this->site->reader;
    $stripe = routedStripe(['GET /v1/subscriptions/sub_fixture_elsewhere' => anotherSitesSubscription($reader)]);

    postStripeEvent($this, $event($reader))->assertOk();

    expect(Subscription::count())->toBe(0)->and(Entitlement::count())->toBe(0);
    $this->actingAs($reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
})->with([
    'subscription created' => [fn ($reader) => stripeEvent('customer.subscription.created', anotherSitesSubscription($reader))],
    'checkout completed' => [fn ($reader) => stripeEvent('checkout.session.completed', ['id' => 'cs_fixture_elsewhere_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete',
        'subscription' => 'sub_fixture_elsewhere', 'client_reference_id' => (string) $reader->id, 'metadata' => anotherSiteMetadata(['koma_user_id' => (string) $reader->id])])],
    'invoice paid' => [fn ($reader) => stripeEvent('invoice.paid', ['id' => 'in_fixture_elsewhere', 'object' => 'invoice',
        'parent' => ['type' => 'subscription_details', 'subscription_details' => ['subscription' => 'sub_fixture_elsewhere', 'metadata' => anotherSiteMetadata(['koma_user_id' => (string) $reader->id])]]])],
]);

test('reconcile leaves another site\'s sales alone', function () {
    $reader = $this->site->reader;
    $buyer = $this->site->buyer;
    $refunded = anotherSitesPurchase($buyer, $this->site->paid, 'pi_fixture_elsewhere_refunded');
    routedStripe([
        'GET /v1/refunds' => stripeList('/v1/refunds', [['id' => 're_fixture_elsewhere', 'object' => 'refund', 'status' => 'succeeded', 'payment_intent' => 'pi_fixture_elsewhere_refunded',
            'charge' => ['id' => 'ch_fixture_elsewhere', 'object' => 'charge', 'refunded' => true, 'payment_intent' => 'pi_fixture_elsewhere_refunded']]]),
        'GET /v1/disputes' => stripeList('/v1/disputes'),
        'GET /v1/checkout/sessions' => fn (array $params): array => stripeList('/v1/checkout/sessions', isset($params['payment_intent']) ? [$refunded] : [
            anotherSitesPurchase($reader, $this->site->paid),
            $refunded,
            ['id' => 'cs_fixture_elsewhere_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete', 'subscription' => 'sub_fixture_elsewhere',
                'client_reference_id' => (string) $reader->id, 'metadata' => anotherSiteMetadata(['koma_user_id' => (string) $reader->id])],
        ]),
        'GET /v1/subscriptions/sub_fixture_elsewhere' => anotherSitesSubscription($reader, 'canceled'),
    ]);

    $this->artisan('premium-chapters:reconcile')->expectsOutput('No changes.')->assertExitCode(0);

    expect(Entitlement::count())->toBe(0)->and(Subscription::count())->toBe(0);
    $this->actingAs($reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
});
