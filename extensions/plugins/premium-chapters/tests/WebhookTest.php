<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\WebhookEvent;
use KomaEngine\PremiumChapters\StripeCredentials;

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
    $this->completed = stripeEvent('checkout.session.completed', paidSession($this->site->reader, $this->site->paid));
});

test('a signed checkout.session.completed unlocks the chapter and is recorded as handled', function () {
    postStripeEvent($this, $this->completed)->assertOk()->assertExactJson(['received' => true]);

    expect(Entitlement::query()->sole()->only(['user_id', 'chapter_id', 'source', 'stripe_object_id']))->toBe([
        'user_id' => $this->site->reader->id,
        'chapter_id' => $this->site->paid->id,
        'source' => 'purchase',
        'stripe_object_id' => "cs_fixture_{$this->site->reader->id}_{$this->site->paid->id}",
    ]);
    $event = WebhookEvent::query()->sole();
    expect($event->stripe_event_id)->toBe('evt_fixture_1')
        ->and($event->type)->toBe('checkout.session.completed')
        ->and($event->processed_at)->not->toBeNull();

    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertOk();
});

test('a request Stripe did not sign is refused with 400 and changes nothing', function (Closure $send) {
    $send($this)->assertStatus(400)->assertExactJson(['message' => 'Invalid signature.']);

    expect(WebhookEvent::count())->toBe(0)->and(Entitlement::count())->toBe(0);
})->with([
    'no signature' => [fn ($test) => postStripeEvent($test, $test->completed, secret: null)],
    'another secret' => [fn ($test) => postStripeEvent($test, $test->completed, secret: 'plain-other-signing-text')],
    'body changed after signing' => [fn ($test) => postStripeEvent(
        $test,
        $test->completed,
        body: json_encode(stripeEvent('checkout.session.completed', paidSession($test->site->buyer, $test->site->paid))),
        signed: json_encode($test->completed),
    )],
    'signed too long ago' => [fn ($test) => postStripeEvent($test, $test->completed, timestamp: time() - 600)],
    'not JSON' => [fn ($test) => postStripeEvent($test, $test->completed, body: 'not json')],
]);

test('with no signing secret saved every event is refused', function () {
    StripeCredentials::forSite()->store(StripeCredentials::WEBHOOK_SECRET, '');

    postStripeEvent($this, $this->completed)->assertStatus(400)->assertExactJson(['message' => 'Webhook signing secret is not set.']);
    expect(WebhookEvent::count())->toBe(0)->and(Entitlement::count())->toBe(0);
});

test('a repeated event is acknowledged and grants nothing more', function () {
    postStripeEvent($this, $this->completed)->assertOk();
    postStripeEvent($this, $this->completed)->assertOk()->assertExactJson(['received' => true, 'duplicate' => true]);
    // A later event for the same session is new, but the session grants once.
    postStripeEvent($this, stripeEvent(
        'checkout.session.async_payment_succeeded',
        paidSession($this->site->reader, $this->site->paid),
        'evt_fixture_2',
    ))->assertOk()->assertExactJson(['received' => true]);

    expect(Entitlement::count())->toBe(1)->and(WebhookEvent::count())->toBe(2);
});

test('events that prove no payment are recorded and grant nothing', function (Closure $event) {
    postStripeEvent($this, $event($this->site))->assertOk()->assertExactJson(['received' => true]);

    expect(Entitlement::count())->toBe(0)
        ->and(WebhookEvent::query()->sole()->processed_at)->not->toBeNull();
})->with([
    'completed but unpaid' => [fn ($site) => stripeEvent('checkout.session.completed', paidSession($site->reader, $site->paid, ['payment_status' => 'unpaid']))],
    'another kind of event' => [fn ($site) => stripeEvent('invoice.paid', ['id' => 'in_fixture', 'object' => 'invoice'])],
    'a session not created by this module' => [fn ($site) => stripeEvent('checkout.session.completed', paidSession($site->reader, $site->paid, ['metadata' => ['order' => '42']]))],
]);

test('an event that fails while being handled leaves no record, so Stripe retries it', function () {
    Schema::drop('plugin_premium_chapters_entitlements');

    postStripeEvent($this, $this->completed)->assertServerError();

    expect(WebhookEvent::count())->toBe(0);
});

test('the webhook answers 404 once the module is disabled', function () {
    app(PluginManager::class)->disable('premium-chapters');

    postStripeEvent($this, $this->completed)->assertNotFound();
    expect(WebhookEvent::count())->toBe(0);
});

test('a payment for a chapter deleted meanwhile is kept for staff to refund', function () {
    Log::spy();
    $session = paidSession($this->site->reader, $this->site->paid, ['payment_intent' => 'pi_fixture_late']);
    $this->site->paid->delete();

    postStripeEvent($this, stripeEvent('checkout.session.completed', $session))->assertOk();

    $entitlement = Entitlement::query()->sole();
    expect($entitlement->only(['user_id', 'chapter_id', 'stripe_payment_intent_id', 'revoked_at', 'reason']))->toBe([
        'user_id' => $this->site->reader->id, 'chapter_id' => null, 'stripe_payment_intent_id' => 'pi_fixture_late', 'revoked_at' => null, 'reason' => 'undelivered',
    ]);
    Log::shouldHaveReceived('warning')->once()->with("Premium Chapters: Recorded a payment for a deleted chapter for user #{$this->site->reader->id} that unlocks nothing (Checkout {$session['id']}). Refund payment pi_fixture_late in Stripe.");

    // The reader and staff both see what became of the money.
    $this->actingAs($this->site->reader)->get(route('plugin.premium-chapters.purchases'))
        ->assertSee('A chapter that is no longer on this site')
        ->assertSee('but the chapter had been removed. Contact this site for a refund.');
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');
    $this->actingAs($admin)->get(route('admin.plugin.premium-chapters.sales'))
        ->assertSee('Unlocked nothing: refund it in Stripe')
        ->assertSeeInOrder(['Chapter unlocks', '0', 'Subscribers']);

    // The refund closes it.
    routedStripe();
    postStripeEvent($this, stripeEvent('charge.refunded', ['id' => 'ch_fixture_late', 'object' => 'charge', 'refunded' => true, 'payment_intent' => 'pi_fixture_late'], 'evt_fixture_2'))->assertOk();
    expect($entitlement->fresh()->reason)->toBe('refunded')->and($entitlement->fresh()->revoked_at)->not->toBeNull();
});

test('a payment from an account deleted meanwhile is kept and unlocks nothing', function () {
    $session = paidSession($this->site->reader, $this->site->paid);
    $this->site->reader->delete();

    postStripeEvent($this, stripeEvent('checkout.session.completed', $session))->assertOk();

    expect(Entitlement::query()->sole()->only(['user_id', 'chapter_id', 'reason']))->toBe(['user_id' => null, 'chapter_id' => $this->site->paid->id, 'reason' => 'undelivered']);
});

test('only the same event counts as a duplicate, not another row that is there already', function () {
    Entitlement::creating(fn () => throw new UniqueConstraintViolationException('testing', 'insert into other_table', [], new PDOException('Duplicate entry')));

    try {
        postStripeEvent($this, $this->completed)->assertServerError();
    } finally {
        Entitlement::flushEventListeners();
    }

    expect(WebhookEvent::count())->toBe(0);
});
