<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use KomaEngine\PremiumChapters\Entitlements;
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
    $this->freezeTime();
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

/**
 * Stripe as reconcile reads it: recent refunds (with their charges),
 * disputes, and complete Checkout Sessions, and each subscription by ID.
 *
 * @param  list<array<string, mixed>>  $subscriptions
 */
function stripeActivity(array $refunds = [], array $disputes = [], array $sessions = [], array $subscriptions = []): RoutedStripeHttp
{
    $routes = [
        'GET /v1/refunds' => stripeList('/v1/refunds', $refunds),
        'GET /v1/disputes' => stripeList('/v1/disputes', $disputes),
        'GET /v1/checkout/sessions' => fn (array $params): array => stripeList('/v1/checkout/sessions', array_values(array_filter(
            $sessions,
            fn (array $session): bool => ! isset($params['payment_intent']) || ($session['payment_intent'] ?? null) === $params['payment_intent'],
        ))),
    ];

    foreach ($subscriptions as $subscription) {
        $routes['GET /v1/subscriptions/'.$subscription['id']] = $subscription;
    }

    return routedStripe($routes);
}

/** @return array<string, mixed> */
function stripeRefund(string $paymentIntent, bool $fullyRefunded = true): array
{
    return ['id' => 're_fixture_'.$paymentIntent, 'object' => 'refund', 'status' => 'succeeded', 'payment_intent' => $paymentIntent,
        'charge' => ['id' => 'ch_fixture_'.$paymentIntent, 'object' => 'charge', 'refunded' => $fullyRefunded, 'payment_intent' => $paymentIntent]];
}

test('reconcile repairs a missed purchase and a missed refund, and a second run changes nothing', function () {
    Log::spy();
    $reader = $this->site->reader;
    $buyer = $this->site->buyer;
    $missed = paidSession($reader, $this->site->paid, ['payment_intent' => 'pi_fixture_reader']);
    $refunded = paidSession($buyer, $this->site->paid, ['payment_intent' => 'pi_fixture_buyer']);
    app(Entitlements::class)->grantFromCheckout($refunded);
    $stripe = stripeActivity(refunds: [stripeRefund('pi_fixture_buyer')], sessions: [$missed, $refunded]);

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput("Locked Ink Harbor · Chapter 1 for user #{$buyer->id} again: payment pi_fixture_buyer was refunded.")
        ->expectsOutput("Unlocked Ink Harbor · Chapter 1 for user #{$reader->id} from Checkout {$missed['id']}.")
        ->expectsOutput('2 changes.')
        ->assertExitCode(0);

    $since = ['gte' => now()->subDays(3)->getTimestamp()];
    expect($stripe->requests[0]['params'])->toMatchArray(['created' => $since, 'limit' => 100])
        ->and($stripe->requests[0]['params']['expand'])->toBe(['data.charge'])
        ->and($stripe->requests[2]['params'])->toMatchArray(['created' => $since, 'status' => 'complete']);
    Log::shouldHaveReceived('info')->twice();

    $this->artisan('premium-chapters:reconcile')->expectsOutput('No changes.')->assertExitCode(0);

    $this->actingAs($reader)->get(premiumReaderUrl($this->site->paid))->assertOk();
    $this->actingAs($buyer)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
});

test('reconcile follows subscriptions Stripe changed while the webhook missed it', function () {
    $reader = $this->site->reader;
    $buyer = $this->site->buyer;
    app(Subscriptions::class)->sync(stripeSubscription($reader));
    $started = ['id' => 'cs_fixture_sub', 'object' => 'checkout.session', 'mode' => 'subscription', 'status' => 'complete',
        'subscription' => 'sub_fixture_'.$buyer->id, 'client_reference_id' => (string) $buyer->id,
        'metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $buyer->id]];
    stripeActivity(sessions: [$started], subscriptions: [stripeSubscription($reader, 'canceled'), stripeSubscription($buyer)]);

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput("Recorded subscription sub_fixture_{$buyer->id} for user #{$buyer->id} (active).")
        ->expectsOutput("Unlocked every paid chapter for user #{$buyer->id} (subscription sub_fixture_{$buyer->id}).")
        ->expectsOutput("Subscription sub_fixture_{$reader->id} for user #{$reader->id}: active → canceled.")
        ->expectsOutput("Locked paid chapters again for user #{$reader->id}: subscription sub_fixture_{$reader->id} is canceled.")
        ->expectsOutput('4 changes.')
        ->assertExitCode(0);

    $this->artisan('premium-chapters:reconcile')->expectsOutput('No changes.');

    $this->actingAs($reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
    $this->actingAs($buyer)->get(premiumReaderUrl($this->site->paid))->assertOk();
});

test('subscriptions that ended for good are not read again', function () {
    app(Subscriptions::class)->sync(stripeSubscription($this->site->reader, 'canceled'));
    $stripe = stripeActivity();

    $this->artisan('premium-chapters:reconcile')->expectsOutput('No changes.');

    expect($stripe->sent())->toBe(['GET /v1/refunds', 'GET /v1/disputes', 'GET /v1/checkout/sessions']);
});

test('a purchase both missed and refunded is recorded as refunded and never unlocks', function () {
    $missed = paidSession($this->site->reader, $this->site->paid, ['payment_intent' => 'pi_fixture_reader']);
    stripeActivity(refunds: [stripeRefund('pi_fixture_reader')], sessions: [$missed]);

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput("Recorded the refunded purchase of Ink Harbor · Chapter 1 for user #{$this->site->reader->id} (payment pi_fixture_reader), so it never unlocks.")
        ->expectsOutput('1 change.');

    expect(Entitlement::query()->active()->count())->toBe(0);
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
});

test('partial refunds and disputes the site won change nothing', function () {
    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->reader, $this->site->paid, ['payment_intent' => 'pi_fixture_reader']));
    stripeActivity(
        refunds: [stripeRefund('pi_fixture_reader', fullyRefunded: false)],
        disputes: [['id' => 'dp_fixture_won', 'object' => 'dispute', 'status' => 'won', 'charge' => 'ch_fixture_pi_fixture_reader', 'payment_intent' => 'pi_fixture_reader']],
    );

    $this->artisan('premium-chapters:reconcile')->expectsOutput('No changes.');

    expect(Entitlement::query()->active()->count())->toBe(1);
});

test('a dispute the webhook missed locks the chapter', function () {
    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->reader, $this->site->paid, ['payment_intent' => 'pi_fixture_reader']));
    stripeActivity(disputes: [['id' => 'dp_fixture', 'object' => 'dispute', 'status' => 'needs_response', 'charge' => 'ch_fixture_pi_fixture_reader', 'payment_intent' => 'pi_fixture_reader']]);

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput("Locked Ink Harbor · Chapter 1 for user #{$this->site->reader->id} again: payment pi_fixture_reader was disputed.");

    expect(Entitlement::query()->sole()->reason)->toBe('disputed');
});

test('--days chooses how far back reconcile reads', function () {
    $stripe = stripeActivity();

    $this->artisan('premium-chapters:reconcile', ['--days' => '30'])->assertExitCode(0);
    $this->artisan('premium-chapters:reconcile', ['--days' => '91'])->expectsOutput('--days must be a whole number from 1 to 90.')->assertExitCode(2);

    expect($stripe->requests[0]['params']['created'])->toBe(['gte' => now()->subDays(30)->getTimestamp()]);
});

test('without a secret key reconcile has nothing to do', function () {
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, '');
    $stripe = stripeActivity();

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput('Stripe is not set up yet, so there is nothing to reconcile.')
        ->assertExitCode(0);

    expect($stripe->requests)->toBe([]);
});

test('a Stripe error stops reconcile with its kind only', function () {
    routedStripe(['GET /v1/refunds' => [401, ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided: ••••wxyz']]]]);

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput('Stripe could not be read (AuthenticationException). Run it again later.')
        ->doesntExpectOutputToContain('Invalid API Key')
        ->assertExitCode(1);
});

test('reconcile runs every hour from the scheduler while the module is enabled', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_ends_with((string) $event->command, ' premium-chapters:reconcile'))
        ->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->runInBackground)->toBeTrue()
        ->and($events[0]->withoutOverlapping)->toBeTrue();

    app(PluginManager::class)->disable('premium-chapters');
    app()->forgetInstance(PluginManager::class);
    app(Kernel::class)->setArtisan(null);
    app()->forgetInstance(Schedule::class);

    expect(Artisan::all())->not->toHaveKey('premium-chapters:reconcile')
        ->and(collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => str_contains((string) $event->command, 'premium-chapters:')))->toBeEmpty();
});

test('a subscription this Stripe account does not have stops nothing and is left as it is', function () {
    $reader = $this->site->reader;
    $buyer = $this->site->buyer;
    // Made with test keys, before the site changed to live ones.
    app(Subscriptions::class)->sync(stripeSubscription($buyer));
    app(Subscriptions::class)->sync(stripeSubscription($reader));
    stripeActivity(subscriptions: [stripeSubscription($reader, 'canceled')]);

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput("Locked paid chapters again for user #{$reader->id}: subscription sub_fixture_{$reader->id} is canceled.")
        ->expectsOutput("Skipped 1 subscription this Stripe account does not have, made with other keys such as test keys: sub_fixture_{$buyer->id}.")
        ->expectsOutput('2 changes.')
        ->assertExitCode(0);

    // Wrong keys entered for a moment must not lock anyone out.
    expect(app(Entitlements::class)->subscribes($buyer))->toBeTrue();
});

test('any other error reading a subscription still stops reconcile', function () {
    app(Subscriptions::class)->sync(stripeSubscription($this->site->reader));
    $stripe = stripeActivity();
    $stripe->routes['GET /v1/subscriptions/sub_fixture_'.$this->site->reader->id] = [403, ['error' => ['type' => 'invalid_request_error', 'message' => 'Not permitted.']]];

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput('Stripe could not be read (PermissionException). Run it again later.')
        ->assertExitCode(1);
});

test('reconcile records a payment whose chapter was deleted meanwhile, once', function () {
    $session = paidSession($this->site->reader, $this->site->paid, ['payment_intent' => 'pi_fixture_late']);
    $this->site->paid->delete();
    stripeActivity(sessions: [$session]);

    $this->artisan('premium-chapters:reconcile')
        ->expectsOutput("Recorded a payment for a deleted chapter for user #{$this->site->reader->id} that unlocks nothing (Checkout {$session['id']}). Refund payment pi_fixture_late in Stripe.")
        ->expectsOutput('1 change.');
    $this->artisan('premium-chapters:reconcile')->expectsOutput('No changes.');

    expect(Entitlement::query()->sole()->reason)->toBe('undelivered');
});
