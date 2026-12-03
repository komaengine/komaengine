<?php

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use KomaEngine\PremiumChapters\Http\CheckoutController;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\SiteTag;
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
    $this->buy = route('plugin.premium-chapters.buy', [$this->site->series, '1']);
    $this->return = route('plugin.premium-chapters.return', [$this->site->series, '1']);
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

const PENDING_MESSAGE = 'We have not received your payment yet. If you paid, this chapter unlocks within a few minutes.';

function fakeStripe(int $status = 200, array $body = []): FakeStripeHttp
{
    $stripe = new FakeStripeHttp($status, $body);
    ApiRequestor::setHttpClient($stripe);

    return $stripe;
}

test('Buy starts a Stripe Checkout for the chapter at its price', function () {
    $stripe = fakeStripe(200, ['id' => 'cs_fixture_new', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_fixture_new']);
    $reader = $this->site->reader;

    $this->actingAs($reader)->post($this->buy)->assertRedirect('https://checkout.stripe.com/c/pay/cs_fixture_new');

    $ids = [...SiteTag::metadata(), 'koma_user_id' => (string) $reader->id, 'koma_chapter_id' => (string) $this->site->paid->id];
    expect($stripe->requests)->toHaveCount(1)
        ->and($stripe->requests[0]['method'])->toBe('post')
        ->and($stripe->requests[0]['url'])->toBe('https://api.stripe.com/v1/checkout/sessions')
        ->and($stripe->requests[0]['headers'])->toContain('Authorization: Bearer '.PREMIUM_TEST_SECRET_KEY)
        ->and($stripe->requests[0]['params'])->toMatchArray([
            'mode' => 'payment',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => ['currency' => 'usd', 'unit_amount' => 199, 'product_data' => ['name' => 'Ink Harbor · Chapter 1']],
            ]],
            'client_reference_id' => (string) $reader->id,
            'metadata' => $ids,
            'payment_intent_data' => ['metadata' => $ids],
            // Off, so Stripe's default for new accounts does not refuse the session.
            'managed_payments' => ['enabled' => 'false'],
            'success_url' => $this->return.'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => premiumReaderUrl($this->site->paid),
        ]);
});

test('Buy calls nobody when there is nothing to sell', function (string $who, Closure $setUp, string $outcome) {
    $stripe = fakeStripe();
    $user = $who === 'guest' ? null : $this->site->{$who};
    $url = $setUp($this->site);
    $url = is_string($url) ? $url : $this->buy;

    $response = $user ? $this->actingAs($user)->post($url) : $this->post($url);

    match ($outcome) {
        'login' => $response->assertRedirect(route('login')),
        'reader' => $response->assertRedirect(premiumReaderUrl($this->site->paid))->assertSessionMissing(CheckoutController::STATUS),
        'not on sale' => $response->assertRedirect(premiumReaderUrl($this->site->paid))->assertSessionHas(CheckoutController::STATUS, 'This chapter is not on sale right now.'),
        '404' => $response->assertNotFound(),
    };
    expect($stripe->requests)->toBe([]);
})->with([
    'signed out' => ['guest', fn () => null, 'login'],
    'already bought' => ['buyer', function ($site) {
        Entitlement::create(['user_id' => $site->buyer->id, 'kind' => 'chapter', 'chapter_id' => $site->paid->id, 'source' => 'staff', 'granted_at' => now()]);
    }, 'reader'],
    'staff' => ['editor', fn () => null, 'reader'],
    'no secret key' => ['reader', fn () => StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, ''), 'not on sale'],
    'unpublished chapter' => ['reader', fn ($site) => $site->paid->update(['status' => Chapter::STATUS_DRAFT]), '404'],
    'hidden series' => ['reader', fn ($site) => $site->series->update(['is_public' => false]), '404'],
]);

test('a free chapter sends Buy straight to the chapter', function () {
    $stripe = fakeStripe();

    $this->actingAs($this->site->reader)
        ->post(route('plugin.premium-chapters.buy', [$this->site->series, '2']))
        ->assertRedirect(premiumReaderUrl($this->site->free));

    expect($stripe->requests)->toBe([]);
});

test('a Stripe error sends the reader back with a message and logs no key', function () {
    Exceptions::fake();
    fakeStripe(401, ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided: ••••wxyz']]);

    $this->actingAs($this->site->reader)->post($this->buy)
        ->assertRedirect(premiumReaderUrl($this->site->paid))
        ->assertSessionHas(CheckoutController::STATUS, 'Checkout could not start. Try again in a moment.');

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Premium Chapters could not start a Stripe Checkout: AuthenticationException (HTTP 401).');
    expect(Entitlement::count())->toBe(0);
});

test('coming back from a paid session unlocks the chapter once', function () {
    $reader = $this->site->reader;
    $stripe = fakeStripe(200, paidSession($reader, $this->site->paid));
    $url = $this->return.'?session_id=cs_fixture_'.$reader->id.'_'.$this->site->paid->id;

    $this->actingAs($reader)->get($url)
        ->assertRedirect(premiumReaderUrl($this->site->paid))
        ->assertSessionMissing(CheckoutController::STATUS);
    $this->actingAs($reader)->get($url)->assertRedirect(premiumReaderUrl($this->site->paid));

    expect($stripe->requests)->toHaveCount(2)
        ->and($stripe->requests[0]['method'])->toBe('get')
        ->and($stripe->requests[0]['url'])->toBe('https://api.stripe.com/v1/checkout/sessions/cs_fixture_'.$reader->id.'_'.$this->site->paid->id)
        ->and(Entitlement::query()->sole()->only(['user_id', 'kind', 'chapter_id', 'source', 'stripe_object_id']))->toBe([
            'user_id' => $reader->id,
            'kind' => 'chapter',
            'chapter_id' => $this->site->paid->id,
            'source' => 'purchase',
            'stripe_object_id' => 'cs_fixture_'.$reader->id.'_'.$this->site->paid->id,
        ]);
    $this->actingAs($reader)->get(premiumReaderUrl($this->site->paid))->assertOk();
});

test('coming back grants nothing unless the session is paid and names this reader and chapter', function (Closure $session) {
    $stripe = fakeStripe(200, $session($this->site));

    $this->actingAs($this->site->reader)->get($this->return.'?session_id=cs_fixture_session')
        ->assertRedirect(premiumReaderUrl($this->site->paid))
        ->assertSessionHas(CheckoutController::STATUS, PENDING_MESSAGE);

    expect($stripe->requests)->toHaveCount(1)->and(Entitlement::count())->toBe(0);
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
})->with([
    'unpaid' => [fn ($site) => paidSession($site->reader, $site->paid, ['payment_status' => 'unpaid'])],
    'still open' => [fn ($site) => paidSession($site->reader, $site->paid, ['status' => 'open'])],
    'another reader\'s session' => [fn ($site) => paidSession($site->buyer, $site->paid)],
    'another chapter\'s session' => [fn ($site) => paidSession($site->reader, $site->free)],
    'metadata changed' => [fn ($site) => paidSession($site->reader, $site->paid, ['metadata' => [...SiteTag::metadata(), 'koma_user_id' => (string) $site->buyer->id, 'koma_chapter_id' => (string) $site->paid->id]])],
    'not ours' => [fn ($site) => paidSession($site->reader, $site->paid, ['metadata' => []])],
    'another site\'s, with this reader\'s and chapter\'s IDs' => [fn ($site) => paidSession($site->reader, $site->paid, ['metadata' => anotherSiteMetadata(['koma_user_id' => (string) $site->reader->id, 'koma_chapter_id' => (string) $site->paid->id])])],
    'no site tag' => [fn ($site) => paidSession($site->reader, $site->paid, ['metadata' => ['koma_plugin' => 'premium-chapters', 'koma_user_id' => (string) $site->reader->id, 'koma_chapter_id' => (string) $site->paid->id]])],
    'a subscription' => [fn ($site) => paidSession($site->reader, $site->paid, ['mode' => 'subscription'])],
]);

test('a refunded unlock is not granted again by replaying its session', function () {
    $reader = $this->site->reader;
    $session = paidSession($reader, $this->site->paid);
    Entitlement::create([
        'user_id' => $reader->id, 'kind' => 'chapter', 'chapter_id' => $this->site->paid->id, 'source' => 'purchase',
        'stripe_object_id' => $session['id'], 'granted_at' => now()->subDay(), 'revoked_at' => now(), 'reason' => 'refunded',
    ]);
    fakeStripe(200, $session);

    $this->actingAs($reader)->get($this->return.'?session_id='.$session['id'])
        ->assertSessionHas(CheckoutController::STATUS, PENDING_MESSAGE);

    expect(Entitlement::count())->toBe(1)->and(Entitlement::query()->active()->count())->toBe(0);
});

test('a session id that is not one is never sent to Stripe', function (string $id) {
    $stripe = fakeStripe(200, paidSession($this->site->reader, $this->site->paid));

    $this->actingAs($this->site->reader)->get($this->return.'?session_id='.urlencode($id))
        ->assertSessionHas(CheckoutController::STATUS, PENDING_MESSAGE);

    expect($stripe->requests)->toBe([])->and(Entitlement::count())->toBe(0);
})->with(['', 'not-a-session', 'cs_../balance', '{CHECKOUT_SESSION_ID}']);

test('My purchases lists only the reader\'s own unlocks', function () {
    Entitlement::create(['user_id' => $this->site->buyer->id, 'kind' => 'chapter', 'chapter_id' => $this->site->paid->id, 'source' => 'purchase', 'granted_at' => now()->setDate(2026, 11, 3)]);
    Entitlement::create(['user_id' => $this->site->buyer->id, 'kind' => 'chapter', 'chapter_id' => $this->site->free->id, 'source' => 'purchase', 'granted_at' => now(), 'revoked_at' => now(), 'reason' => 'refunded']);
    Entitlement::create(['user_id' => $this->site->reader->id, 'kind' => 'chapter', 'chapter_id' => $this->site->free->id, 'source' => 'purchase', 'granted_at' => now()]);

    $this->actingAs($this->site->buyer)->get(route('plugin.premium-chapters.purchases'))
        ->assertOk()
        ->assertSee('<a class="koma-link" href="'.premiumReaderUrl($this->site->paid).'">', false)
        ->assertSee('Unlocked 3 Nov 2026')
        ->assertSee('Refunded or revoked');
    $this->actingAs($this->site->reader)->get(route('plugin.premium-chapters.purchases'))
        ->assertOk()
        ->assertDontSee('Ink Harbor · Chapter 1');

    auth()->logout();
    $this->get(route('plugin.premium-chapters.purchases'))->assertRedirect(route('login'));
});
