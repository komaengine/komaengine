<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    'a chapter that no longer exists' => [function ($site) {
        $session = paidSession($site->reader, $site->paid);
        $session['metadata']['koma_chapter_id'] = '999999';

        return stripeEvent('checkout.session.completed', $session);
    }],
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
