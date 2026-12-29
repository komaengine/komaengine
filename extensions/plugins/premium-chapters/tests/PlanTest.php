<?php

use App\Engine\Settings\Settings;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Admin\SettingsPage;
use KomaEngine\PremiumChapters\Plan;
use KomaEngine\PremiumChapters\SiteTag;
use KomaEngine\PremiumChapters\StripeCredentials;
use KomaEngine\PremiumChapters\StripeEvents;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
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

    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    app(Settings::class)->set('plugin.premium-chapters.currency', 'usd');
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, PREMIUM_TEST_SECRET_KEY);
});

afterEach(function () {
    ApiRequestor::setHttpClient(null);
});

function planCreated(): array
{
    return [
        'POST /v1/products' => ['id' => 'prod_fixture_new', 'object' => 'product'],
        'POST /v1/prices' => ['id' => 'price_fixture_new', 'object' => 'price'],
    ];
}

function savePlanAs(User $admin, string $name, string $amount, string $interval): Testable
{
    return Livewire::actingAs($admin)->test(SettingsPage::class)
        ->set('planName', $name)
        ->set('planAmount', $amount)
        ->set('planInterval', $interval)
        ->call('savePlan');
}

test('saving the plan creates a Product and a recurring Price in Stripe', function () {
    $stripe = routedStripe(planCreated());

    savePlanAs($this->admin, 'Every chapter', '9.99', 'month')
        ->assertHasNoErrors()
        ->assertSet('planResult', ['ok' => true, 'message' => 'Plan saved. Readers can now subscribe.'])
        ->assertSee('USD 9.99 a month');

    expect($stripe->sent())->toBe(['POST /v1/products', 'POST /v1/prices'])
        ->and($stripe->requests[0]['params'])->toBe(['name' => 'Every chapter', 'metadata' => SiteTag::metadata()])
        ->and($stripe->requests[1]['params'])->toBe([
            'product' => 'prod_fixture_new',
            'currency' => 'usd',
            'unit_amount' => 999,
            'recurring' => ['interval' => 'month'],
            'metadata' => SiteTag::metadata(),
        ])
        ->and(Plan::current())->toBe([
            'name' => 'Every chapter',
            'amount' => 999,
            'currency' => 'usd',
            'interval' => 'month',
            'product' => 'prod_fixture_new',
            'price' => 'price_fixture_new',
        ]);
});

test('a new plan replaces the old one and archives it in Stripe', function () {
    savePremiumPlan();
    $stripe = routedStripe(planCreated() + [
        'POST /v1/prices/price_fixture_plan' => ['id' => 'price_fixture_plan', 'object' => 'price', 'active' => false],
        'POST /v1/products/prod_fixture_plan' => ['id' => 'prod_fixture_plan', 'object' => 'product', 'active' => false],
    ]);

    savePlanAs($this->admin, 'All paid chapters', '99', 'year')
        ->assertSet('planResult.message', 'Plan saved. New subscribers get the new plan; current subscribers keep theirs.');

    expect($stripe->sent())->toBe(['POST /v1/products', 'POST /v1/prices', 'POST /v1/prices/price_fixture_plan', 'POST /v1/products/prod_fixture_plan'])
        ->and($stripe->requests[1]['params']['recurring'])->toBe(['interval' => 'year'])
        ->and($stripe->requests[1]['params']['unit_amount'])->toBe(9900)
        // The SDK sends booleans as Stripe's form encoding spells them.
        ->and($stripe->requests[2]['params'])->toBe(['active' => 'false'])
        ->and($stripe->requests[3]['params'])->toBe(['active' => 'false'])
        ->and(Plan::current()['price'])->toBe('price_fixture_new');
});

test('saving the same plan again only checks that Stripe still sells it', function () {
    savePremiumPlan();
    $stripe = routedStripe(['GET /v1/prices/price_fixture_plan' => ['id' => 'price_fixture_plan', 'object' => 'price', 'active' => true]]);

    savePlanAs($this->admin, 'All paid chapters', '9.99', 'month')->assertSet('planResult.message', 'The plan is unchanged.');

    expect($stripe->sent())->toBe(['GET /v1/prices/price_fixture_plan']);
});

test('a plan Stripe refuses changes nothing and leaves no Product behind', function () {
    savePremiumPlan();
    $stripe = routedStripe([
        'POST /v1/products' => ['id' => 'prod_fixture_new', 'object' => 'product'],
        'POST /v1/prices' => [400, ['error' => ['type' => 'invalid_request_error', 'message' => 'Invalid API Key provided: ••••wxyz']]],
        'POST /v1/products/prod_fixture_new' => ['id' => 'prod_fixture_new', 'object' => 'product', 'active' => false],
    ]);

    savePlanAs($this->admin, 'All paid chapters', '12', 'month')
        ->assertSet('planResult', ['ok' => false, 'message' => 'Stripe did not accept the plan, so nothing changed. Check the secret key with Test connection, then try again.'])
        ->assertDontSee('Invalid API Key provided');

    expect($stripe->sent())->toBe(['POST /v1/products', 'POST /v1/prices', 'POST /v1/products/prod_fixture_new'])
        ->and(Plan::current()['price'])->toBe('price_fixture_plan');
});

test('a plan saved while the old one cannot be archived says so', function () {
    savePremiumPlan();
    routedStripe(planCreated() + ['POST /v1/prices/price_fixture_plan' => [500, ['error' => ['type' => 'api_error', 'message' => 'Down.']]]]);

    savePlanAs($this->admin, 'All paid chapters', '12', 'month')
        ->assertSet('planResult.message', 'Plan saved. The previous plan could not be archived in Stripe; archive it in the Stripe Dashboard so nobody new can buy it.');

    expect(Plan::current()['price'])->toBe('price_fixture_new');
});

test('stopping the plan takes it off sale and archives it', function (bool $withKey, string $message, array $sent) {
    savePremiumPlan();
    if (! $withKey) {
        StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, '');
    }
    $stripe = routedStripe([
        'POST /v1/prices/price_fixture_plan' => ['id' => 'price_fixture_plan', 'object' => 'price'],
        'POST /v1/products/prod_fixture_plan' => ['id' => 'prod_fixture_plan', 'object' => 'product'],
    ]);

    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->call('stopPlan')
        ->assertSet('planResult.message', $message)
        ->assertSee('No plan is on sale.');

    expect(Plan::current())->toBeNull()->and($stripe->sent())->toBe($sent);
})->with([
    'with the secret key' => [true, 'Subscriptions are no longer on sale. Current subscribers keep theirs until it ends.', ['POST /v1/prices/price_fixture_plan', 'POST /v1/products/prod_fixture_plan']],
    'without it' => [false, 'Subscriptions are no longer on sale here, but the plan could not be archived in Stripe; archive it in the Stripe Dashboard.', []],
]);

test('a plan needs a currency, a secret key, and a price above zero', function (Closure $setUp, string $amount, string $interval, string $field, string $error) {
    $setUp();
    $stripe = routedStripe(planCreated());

    savePlanAs($this->admin, 'All paid chapters', $amount, $interval)->assertHasErrors($field)->assertSee($error);

    expect($stripe->requests)->toBe([])->and(Plan::current())->toBeNull();
})->with([
    'no currency' => [fn () => app(Settings::class)->set('plugin.premium-chapters.currency', null), '9.99', 'month', 'planAmount', 'Choose and save the site currency first.'],
    'no secret key' => [fn () => StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, ''), '9.99', 'month', 'planAmount', 'Save the Stripe secret key first.'],
    'zero' => [fn () => null, '0', 'month', 'planAmount', 'Enter a price above zero in USD, like 4.99.'],
    'three decimals' => [fn () => null, '9.999', 'month', 'planAmount', 'Enter a price above zero in USD, like 4.99.'],
    'not a number' => [fn () => null, 'nine', 'month', 'planAmount', 'Enter a price above zero in USD, like 4.99.'],
    'weekly' => [fn () => null, '9.99', 'week', 'planInterval', 'Choose monthly or yearly billing.'],
]);

test('the currency stays fixed while a plan is on sale', function () {
    savePremiumPlan();

    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->set('currency', 'eur')
        ->call('save')
        ->assertHasErrors('currency')
        ->assertSee('The subscription plan is in USD. Stop it below before changing the currency.');

    expect(app(Settings::class)->get('plugin.premium-chapters.currency'))->toBe('usd');
});

test('Settings lists every event the webhook needs', function () {
    $page = $this->actingAs($this->admin)->get(route('admin.plugin.premium-chapters.settings'))->assertOk();

    foreach (StripeEvents::HANDLED as $event) {
        $page->assertSee('<li>'.$event.'</li>', false);
    }
});

test('saving the same plan with other keys creates it in their account', function (array $price) {
    savePremiumPlan();
    $stripe = routedStripe(planCreated() + $price);

    savePlanAs($this->admin, 'All paid chapters', '9.99', 'month')->assertSet('planResult', ['ok' => true, 'message' => 'Plan saved. Readers can now subscribe.']);

    // Nothing of the old account's is touched: this one does not have it.
    expect($stripe->sent())->toBe(['GET /v1/prices/price_fixture_plan', 'POST /v1/products', 'POST /v1/prices'])
        ->and(Plan::current()['price'])->toBe('price_fixture_new');
})->with([
    'an account that never had it' => [[]],
    'archived in the Dashboard' => [['GET /v1/prices/price_fixture_plan' => ['id' => 'price_fixture_plan', 'object' => 'price', 'active' => false]]],
    'its Product archived' => [['GET /v1/prices/price_fixture_plan' => ['id' => 'price_fixture_plan', 'object' => 'price', 'active' => true, 'product' => ['id' => 'prod_fixture_plan', 'object' => 'product', 'active' => false]]]],
]);

test('the same plan stays when Stripe cannot be read', function () {
    savePremiumPlan();
    $stripe = routedStripe(planCreated() + ['GET /v1/prices/price_fixture_plan' => [500, ['error' => ['type' => 'api_error', 'message' => 'Down.']]]]);

    savePlanAs($this->admin, 'All paid chapters', '9.99', 'month')->assertSet('planResult.ok', false);

    expect($stripe->sent())->not->toContain('POST /v1/products')->and(Plan::current()['price'])->toBe('price_fixture_plan');
});

test('changing the secret key says when the plan is not in that account', function (bool $known) {
    savePremiumPlan();
    $stripe = routedStripe($known ? ['GET /v1/prices/price_fixture_plan' => ['id' => 'price_fixture_plan', 'object' => 'price', 'active' => true]] : []);
    $notice = 'Readers cannot subscribe: this plan is not on sale in the Stripe account the saved key belongs to.';

    $page = Livewire::actingAs($this->admin)->test(SettingsPage::class)->set('secretKey', 'plain-fixture-other-secret')->call('save')->assertHasNoErrors()->assertSet('saved', 'Settings saved.');

    $known ? $page->assertDontSee($notice) : $page->assertSee($notice);
    expect($stripe->sent())->toBe(['GET /v1/prices/price_fixture_plan'])->and(Plan::current())->not->toBeNull();

    // Saving without a new key asks nobody.
    $stripe->requests = [];
    $page->call('save');
    expect($stripe->requests)->toBe([]);
})->with(['it has it' => true, 'it does not' => false]);

test('Test connection notices the plan too, for keys set on the server', function () {
    savePremiumPlan();
    routedStripe(['GET /v1/balance' => ['object' => 'balance', 'livemode' => true]]);

    Livewire::actingAs($this->admin)->test(SettingsPage::class)
        ->call('testConnection')
        ->assertSet('connection.ok', true)
        ->assertSee('Readers cannot subscribe: this plan is not on sale in the Stripe account the saved key belongs to.');
});

test('a key with a space inside it is refused before it is saved', function (string $field) {
    savePremiumPlan();
    $stripe = routedStripe();

    Livewire::actingAs($this->admin)->test(SettingsPage::class)->set($field, 'plain fixture secret')->call('save')->assertHasErrors([$field => 'regex']);

    expect($stripe->requests)->toBe([])->and(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))->toBe(PREMIUM_TEST_SECRET_KEY);
})->with(['secretKey', 'webhookSecret']);
