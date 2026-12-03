<?php

use App\Engine\Settings\Settings;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use KomaEngine\PremiumChapters\Admin\SettingsPage;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use KomaEngine\PremiumChapters\StripeCredentials;
use Livewire\Livewire;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

// Plain words, never a real provider's key format.
const SETTINGS_SECRET_KEY = 'plain-fixture-secret-wxyz';
const SETTINGS_WEBHOOK_SECRET = 'plain-fixture-signing-text';
const SETTINGS_ENVIRONMENT_SECRET = 'plain-environment-secret-lmno';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
    enablePremiumChapters();

    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->url = route('admin.plugin.premium-chapters.settings');
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
    unset($_SERVER['PREMIUM_CHAPTERS_STRIPE_SECRET_KEY'], $_ENV['PREMIUM_CHAPTERS_STRIPE_SECRET_KEY']);
});

function storedSetting(string $key): mixed
{
    return app(Settings::class)->get('plugin.premium-chapters.'.$key);
}

test('settings round trip with the secrets encrypted and never shown in full', function () {
    $component = Livewire::actingAs($this->admin)
        ->test(SettingsPage::class)
        ->set('currency', 'eur')
        ->set('publishableKey', 'plain-fixture-publishable-key')
        ->set('secretKey', SETTINGS_SECRET_KEY)
        ->set('webhookSecret', SETTINGS_WEBHOOK_SECRET)
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('secretKey', '')
        ->assertSet('webhookSecret', '')
        ->assertSeeHtml('<p role="status" class="text-[12.5px] font-semibold text-[oklch(0.4_0.12_150)]">Settings saved.</p>');

    expect($component->html())->not->toContain(SETTINGS_SECRET_KEY)->not->toContain(SETTINGS_WEBHOOK_SECRET)
        ->and(storedSetting('currency'))->toBe('eur')
        ->and(storedSetting('stripe_publishable_key'))->toBe('plain-fixture-publishable-key')
        ->and(storedSetting('stripe_secret_key'))->not->toContain('plain-fixture')
        ->and(Crypt::decryptString(storedSetting('stripe_secret_key')))->toBe(SETTINGS_SECRET_KEY)
        ->and(Crypt::decryptString(storedSetting('stripe_webhook_secret')))->toBe(SETTINGS_WEBHOOK_SECRET)
        ->and(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))->toBe(SETTINGS_SECRET_KEY);

    $this->actingAs($this->admin)->get($this->url)
        ->assertOk()
        ->assertSee('Premium Chapters settings')
        ->assertSee('Stored: ••••wxyz. Leave empty to keep it.')
        ->assertSee('Stored: ••••text. Leave empty to keep it.')
        ->assertSee(url('webhooks/premium-chapters/stripe'))
        ->assertDontSee(SETTINGS_SECRET_KEY)
        ->assertDontSee(SETTINGS_WEBHOOK_SECRET);

    // The page opens with the public key and empty secret fields.
    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->assertSet('currency', 'eur')
        ->assertSet('publishableKey', 'plain-fixture-publishable-key')
        ->assertSet('secretKey', '')
        ->assertSet('webhookSecret', '');
});

test('saving with the secret fields empty keeps the stored secrets, and Remove clears one', function () {
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, SETTINGS_SECRET_KEY);
    StripeCredentials::forSite()->store(StripeCredentials::WEBHOOK_SECRET, SETTINGS_WEBHOOK_SECRET);

    Livewire::actingAs($this->admin)
        ->test(SettingsPage::class)
        ->assertSet('secretKey', '')
        ->set('currency', 'usd')
        ->call('save')
        ->assertHasNoErrors()
        ->call('forget', StripeCredentials::WEBHOOK_SECRET)
        ->assertHasNoErrors();

    expect(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))->toBe(SETTINGS_SECRET_KEY)
        ->and(StripeCredentials::forSite()->get(StripeCredentials::WEBHOOK_SECRET))->toBe('');

    Livewire::actingAs($this->admin)->test(SettingsPage::class)->call('forget', 'currency')->assertNotFound();
});

test('a currency is required and cannot change while prices exist', function () {
    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->call('save')->assertHasErrors(['currency' => 'required'])->assertDontSee('Settings saved.')
        ->set('currency', 'xyz')->call('save')->assertHasErrors('currency')
        ->set('currency', 'usd')->call('save')->assertHasNoErrors()->assertSee('Settings saved.')
        ->set('currency', 'xyz')->call('save')->assertHasErrors('currency')->assertDontSee('Settings saved.');

    $series = Series::create(['title' => 'Paper Moons', 'slug' => 'paper-moons', 'content_rating' => 'safe', 'is_public' => true]);
    SeriesDefault::create(['series_id' => $series->id, 'price' => 399, 'currency' => 'usd']);

    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->set('currency', 'jpy')->call('save')
        ->assertHasErrors('currency')
        ->assertSee('Prices are set in USD. Remove them on the Pricing page before changing the currency.');

    expect(storedSetting('currency'))->toBe('usd');
    $this->actingAs($this->admin)->get($this->url)->assertSee('Prices are set in this currency.');
});

test('a key in the server environment takes the place of the stored one and is not shown', function () {
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, SETTINGS_SECRET_KEY);
    $_SERVER['PREMIUM_CHAPTERS_STRIPE_SECRET_KEY'] = $_ENV['PREMIUM_CHAPTERS_STRIPE_SECRET_KEY'] = SETTINGS_ENVIRONMENT_SECRET;

    expect(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))->toBe(SETTINGS_ENVIRONMENT_SECRET);

    $this->actingAs($this->admin)->get($this->url)
        ->assertOk()
        ->assertSee('PREMIUM_CHAPTERS_STRIPE_SECRET_KEY')
        ->assertSee('••••lmno')
        ->assertDontSee(SETTINGS_ENVIRONMENT_SECRET)
        ->assertDontSee('id="premium-chapters-stripe_secret_key"', false);

    // The page offers no field; a value sent anyway does not replace the stored one.
    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->set('currency', 'usd')->set('secretKey', 'plain-other-secret-qrst')->call('save');

    expect(Crypt::decryptString(storedSetting('stripe_secret_key')))->toBe(SETTINGS_SECRET_KEY);
});

test('a secret stored under another application key asks to be entered again', function () {
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, SETTINGS_SECRET_KEY);
    // As after a restore onto a site with another APP_KEY.
    app()->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
    Crypt::clearResolvedInstance('encrypter');

    expect(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))->toBe('')
        ->and(StripeCredentials::forSite()->unreadable(StripeCredentials::SECRET_KEY))->toBeTrue();

    $this->actingAs($this->admin)->get($this->url)
        ->assertOk()
        ->assertSee("A secret key is stored but cannot be read with this site's application key", false)
        ->assertSee('placeholder="Not set"', false);
});

test('test connection reports the mode Stripe answers in and sends the stored key', function (bool $live, string $message) {
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, SETTINGS_SECRET_KEY);
    $stripe = new FakeStripeHttp(200, ['object' => 'balance', 'livemode' => $live, 'available' => [], 'pending' => []]);
    ApiRequestor::setHttpClient($stripe);

    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->call('testConnection')
        ->assertSet('connection', ['ok' => true, 'message' => $message])
        ->assertSee($message)
        ->assertDontSee(SETTINGS_SECRET_KEY);

    expect($stripe->requests)->toHaveCount(1)
        ->and($stripe->requests[0]['method'])->toBe('get')
        ->and($stripe->requests[0]['url'])->toBe('https://api.stripe.com/v1/balance')
        ->and($stripe->requests[0]['headers'])->toContain('Authorization: Bearer '.SETTINGS_SECRET_KEY);
})->with([
    'test mode' => [false, 'Connected to Stripe in test mode. No real payments will be taken.'],
    'live mode' => [true, 'Connected to Stripe in live mode. Real payments will be taken.'],
]);

test('test connection explains failures without repeating the key or Stripe\'s message', function (FakeStripeHttp $stripe, string $message) {
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, SETTINGS_SECRET_KEY);
    ApiRequestor::setHttpClient($stripe);

    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->call('testConnection')
        ->assertSet('connection.ok', false)
        ->assertSet('connection.message', $message)
        ->assertDontSee(SETTINGS_SECRET_KEY)
        ->assertDontSee('Invalid API Key provided');
})->with([
    'refused key' => [
        fn () => new FakeStripeHttp(401, ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided: ••••wxyz']]),
        'Stripe did not accept the secret key. Copy it again from the Stripe Dashboard.',
    ],
    'restricted key' => [
        fn () => new FakeStripeHttp(403, ['error' => ['type' => 'invalid_request_error', 'message' => 'The provided key does not have the required permissions.']]),
        'Stripe accepted the key but it cannot read the account balance. Use a secret key, or a restricted key that may.',
    ],
    'no network' => [
        fn () => new FakeStripeHttp(throw: ApiConnectionException::factory('Could not connect to Stripe.')),
        'Could not reach Stripe. Check that this server can make outgoing HTTPS requests.',
    ],
    'server error' => [
        fn () => new FakeStripeHttp(500, ['error' => ['type' => 'api_error', 'message' => 'Something went wrong.']]),
        'Stripe returned an error (HTTP 500). Try again in a moment.',
    ],
]);

test('test connection without a secret key asks for one and calls nobody', function () {
    $stripe = new FakeStripeHttp(200, ['object' => 'balance', 'livemode' => false]);
    ApiRequestor::setHttpClient($stripe);

    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->call('testConnection')
        ->assertSet('connection', ['ok' => false, 'message' => 'Add a secret key first.']);

    expect($stripe->requests)->toBe([]);
});
