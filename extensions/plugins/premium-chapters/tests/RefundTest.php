<?php

use App\Engine\Settings\Settings;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\WebhookEvent;
use KomaEngine\PremiumChapters\StripeCredentials;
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
    $this->session = paidSession($this->site->reader, $this->site->paid, ['payment_intent' => 'pi_fixture_reader']);
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

/** @return array<string, mixed> */
function stripeCharge(string $paymentIntent, bool $fullyRefunded = true): array
{
    return ['id' => 'ch_fixture_'.$paymentIntent, 'object' => 'charge', 'amount' => 199, 'amount_refunded' => $fullyRefunded ? 199 : 50,
        'refunded' => $fullyRefunded, 'payment_intent' => $paymentIntent];
}

/** Stripe's answer to "which Checkout Session made this payment?". */
function sessionsByPayment(array ...$sessions): Closure
{
    return fn (array $params): array => stripeList('/v1/checkout/sessions', array_values(array_filter(
        $sessions,
        fn (array $session): bool => ($session['payment_intent'] ?? null) === ($params['payment_intent'] ?? false),
    )));
}

test('a full refund locks the chapter again and keeps the purchase with its reason', function () {
    app(Entitlements::class)->grantFromCheckout($this->session);
    $stripe = routedStripe();

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_reader')))->assertOk();

    expect(Entitlement::query()->sole()->only(['kind', 'reason', 'stripe_object_id', 'stripe_payment_intent_id']))->toBe([
        'kind' => 'chapter', 'reason' => 'refunded', 'stripe_object_id' => $this->session['id'], 'stripe_payment_intent_id' => 'pi_fixture_reader',
    ])
        ->and(Entitlement::query()->sole()->revoked_at)->not->toBeNull()
        ->and($stripe->requests)->toBe([]);

    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
    $this->actingAs($this->site->reader)->get(route('media.page', [$this->site->series, $this->site->paid, $this->site->pages[0]]))->assertNotFound();
});

test('a partial refund leaves the purchase in place', function () {
    app(Entitlements::class)->grantFromCheckout($this->session);
    $stripe = routedStripe();

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_reader', fullyRefunded: false)))->assertOk();

    expect(Entitlement::query()->active()->count())->toBe(1)->and($stripe->requests)->toBe([]);
});

test('a dispute locks the chapter again', function (Closure $dispute, array $routes) {
    app(Entitlements::class)->grantFromCheckout($this->session);
    routedStripe($routes);

    postStripeEvent($this, stripeEvent('charge.dispute.created', $dispute()))->assertOk();

    expect(Entitlement::query()->sole()->reason)->toBe('disputed');
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
})->with([
    'naming the payment' => [fn () => ['id' => 'dp_fixture', 'object' => 'dispute', 'status' => 'needs_response', 'charge' => 'ch_fixture_pi_fixture_reader', 'payment_intent' => 'pi_fixture_reader'], []],
    'naming only the charge' => [
        fn () => ['id' => 'dp_fixture', 'object' => 'dispute', 'status' => 'needs_response', 'charge' => 'ch_fixture_pi_fixture_reader', 'payment_intent' => null],
        ['GET /v1/charges/ch_fixture_pi_fixture_reader' => stripeCharge('pi_fixture_reader', fullyRefunded: false)],
    ],
]);

test('a refund that arrives before the purchase is recorded keeps the chapter locked for good', function () {
    $stripe = routedStripe(['GET /v1/checkout/sessions' => sessionsByPayment($this->session)]);

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_reader')))->assertOk();

    expect(Entitlement::query()->sole()->only(['reason', 'stripe_object_id']))->toBe(['reason' => 'refunded', 'stripe_object_id' => $this->session['id']])
        ->and($stripe->requests[0]['params'])->toMatchArray(['payment_intent' => 'pi_fixture_reader']);

    // The purchase's own events, delivered late, unlock nothing.
    postStripeEvent($this, stripeEvent('checkout.session.completed', $this->session, 'evt_fixture_2'))->assertOk();
    routedStripe(['GET /v1/checkout/sessions/'.$this->session['id'] => $this->session]);
    $this->actingAs($this->site->reader)
        ->get(route('plugin.premium-chapters.return', [$this->site->series, '1']).'?session_id='.$this->session['id']);

    expect(Entitlement::query()->active()->count())->toBe(0);
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
});

test('refunding a second payment for a chapter leaves the first purchase', function () {
    app(Entitlements::class)->grantFromCheckout($this->session);
    $second = paidSession($this->site->reader, $this->site->paid, ['id' => 'cs_fixture_second', 'payment_intent' => 'pi_fixture_second']);
    app(Entitlements::class)->grantFromCheckout($second);
    routedStripe(['GET /v1/checkout/sessions' => sessionsByPayment($this->session, $second)]);

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_second')))->assertOk();

    expect(Entitlement::query()->orderBy('id')->get()->map->only(['stripe_object_id', 'reason'])->all())->toBe([
        ['stripe_object_id' => $this->session['id'], 'reason' => null],
        ['stripe_object_id' => 'cs_fixture_second', 'reason' => 'refunded'],
    ]);
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertOk();
});

test('refunds of payments no Checkout here made change nothing', function () {
    app(Entitlements::class)->grantFromCheckout($this->session);
    routedStripe(['GET /v1/checkout/sessions' => sessionsByPayment()]);

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_invoice')))->assertOk();

    expect(Entitlement::query()->active()->count())->toBe(1)->and(WebhookEvent::query()->sole()->processed_at)->not->toBeNull();
});

test('an event that needs Stripe is left for Stripe to send again when it cannot be read', function (Closure $setUp, string $message) {
    $setUp();
    routedStripe();

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_reader')))
        ->assertStatus(500)
        ->assertExactJson(['message' => $message]);

    expect(WebhookEvent::count())->toBe(0);
})->with([
    'Stripe unreachable' => [fn () => null, 'Stripe could not be read; send the event again.'],
    'no secret key' => [fn () => StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, ''), 'The Stripe secret key is not set.'],
]);

test('refunding the first of two payments for a chapter leaves the second purchase', function () {
    $second = paidSession($this->site->reader, $this->site->paid, ['id' => 'cs_fixture_second', 'payment_intent' => 'pi_fixture_second']);
    routedStripe(['GET /v1/checkout/sessions' => sessionsByPayment($this->session, $second)]);
    postStripeEvent($this, stripeEvent('checkout.session.completed', $this->session, 'evt_fixture_1'))->assertOk();
    postStripeEvent($this, stripeEvent('checkout.session.completed', $second, 'evt_fixture_2'))->assertOk();

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_reader'), 'evt_fixture_3'))->assertOk();
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertOk();

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_second'), 'evt_fixture_4'))->assertOk();
    app(Entitlements::class)->forget();
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
    expect(Entitlement::query()->pluck('reason')->all())->toBe(['refunded', 'refunded']);
});

test('a refund locks every row version 1.0.0 recorded for one payment', function () {
    app(Entitlements::class)->grantFromCheckout($this->session);
    Entitlement::query()->sole()->replicate()->save();

    postStripeEvent($this, stripeEvent('charge.refunded', stripeCharge('pi_fixture_reader')))->assertOk();

    expect(Entitlement::query()->active()->count())->toBe(0);
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
});
