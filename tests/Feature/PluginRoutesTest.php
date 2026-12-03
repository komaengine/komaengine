<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Http\Middleware\EnsureKomaInstalled;
use App\Http\Middleware\EnsurePluginEnabled;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\Fixtures\Plugins\Courier\CourierPlugin;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Fixtures/plugins/courier/courier.php';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));
});

/**
 * Boots the courier fixture as a request would, then loads the route files
 * again exactly as bootstrap/app.php does: the routes already loaded when the
 * test application booted, before the plugin was enabled.
 */
function bootCourierPlugin(bool $enabled = true): void
{
    app(Settings::class)->set('enabled_plugins', $enabled ? ['courier'] : []);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginRoutes::class);
    app(PluginManager::class)->boot();

    app()->call((new ReflectionProperty(RouteServiceProvider::class, 'alwaysLoadRoutesUsing'))->getValue());
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

function courierRoute(string $name): ?Route
{
    return app('router')->getRoutes()->getByName($name);
}

/** The CSRF middleware skips its check in unit tests; this one checks. */
function enforceCsrf(): void
{
    app()->instance(ValidateCsrfToken::class, new class(app(), app('encrypter')) extends ValidateCsrfToken
    {
        protected function runningUnitTests()
        {
            return false;
        }
    });
}

function signedDelivery(string $event): array
{
    $body = json_encode(['event' => $event], JSON_THROW_ON_ERROR);

    return [$body, ['X-Courier-Signature' => hash_hmac('sha256', $body, CourierPlugin::SECRET), 'Content-Type' => 'application/json']];
}

test('public plugin routes sit under the plugin prefix in the web group', function () {
    bootCourierPlugin();
    $route = courierRoute('plugin.courier.board');
    $middleware = app('router')->gatherRouteMiddleware($route);

    expect($route->uri())->toBe('plugins/courier/board')
        ->and(courierRoute('plugin.courier.notes')->uri())->toBe('plugins/courier/notes')
        ->and($middleware)->toContain(StartSession::class)
        ->and($middleware)->toContain(ValidateCsrfToken::class)
        ->and($middleware)->toContain(EnsureKomaInstalled::class)
        ->and($middleware)->toContain(EnsurePluginEnabled::class.':courier');

    $this->get('/plugins/courier/board')->assertOk()->assertSee('Courier board');
});

test('a public plugin POST needs a CSRF token, and core routes still do', function () {
    bootCourierPlugin();
    enforceCsrf();

    $this->post('/plugins/courier/notes', ['note' => 'no token'])->assertStatus(419);
    $this->post(route('mature.confirm'))->assertStatus(419);

    $this->withSession(['_token' => 'fixture-token'])
        ->post('/plugins/courier/notes', ['_token' => 'fixture-token', 'note' => 'with token'])
        ->assertOk()
        ->assertJson(['note' => 'with token', 'session' => true]);

    // Nothing is exempt by name: webhooks are simply outside the web group.
    expect((new ReflectionProperty(ValidateCsrfToken::class, 'neverVerify'))->getValue())->toBe([]);
});

test('a webhook accepts a POST without a token or a session, and the plugin checks its signature', function () {
    bootCourierPlugin();
    enforceCsrf();
    $route = courierRoute('webhook.courier.delivery');
    $middleware = app('router')->gatherRouteMiddleware($route);
    [$body, $headers] = signedDelivery('parcel.delivered');

    expect($route->uri())->toBe('webhooks/courier/delivery')
        ->and($middleware)->not->toContain(StartSession::class)
        ->and($middleware)->not->toContain(ValidateCsrfToken::class)
        ->and($middleware)->toContain(EnsurePluginEnabled::class.':courier')
        ->and($middleware)->toContain('Illuminate\Routing\Middleware\ThrottleRequests:plugin-webhooks');

    $this->call('POST', '/webhooks/courier/delivery', [], [], [], $this->transformHeadersToServerVars($headers), $body)
        ->assertOk()
        ->assertJson(['event' => 'parcel.delivered', 'session' => false])
        ->assertCookieMissing(config('session.cookie'));

    $this->call('POST', '/webhooks/courier/delivery', [], [], [], $this->transformHeadersToServerVars(['X-Courier-Signature' => 'forged']), $body)
        ->assertStatus(400);
});

test('plugin webhooks are throttled per address', function () {
    config()->set('koma.plugins.webhook_rate_limit_per_minute', 3);
    bootCourierPlugin();
    [$body, $headers] = signedDelivery('parcel.delivered');
    $server = $this->transformHeadersToServerVars($headers);

    foreach (range(1, 3) as $attempt) {
        $this->call('POST', '/webhooks/courier/delivery', [], [], [], $server, $body)->assertOk();
    }

    $this->call('POST', '/webhooks/courier/delivery', [], [], [], $server, $body)->assertStatus(429);
    $this->call('POST', '/webhooks/courier/delivery', [], [], [], ['REMOTE_ADDR' => '203.0.113.9'] + $server, $body)->assertOk();
});

test('a plugin that is not enabled has no routes, and disabling one makes its routes 404', function () {
    bootCourierPlugin(enabled: false);

    expect(courierRoute('plugin.courier.board'))->toBeNull()
        ->and(courierRoute('webhook.courier.delivery'))->toBeNull();
    $this->get('/plugins/courier/board')->assertNotFound();

    bootCourierPlugin();
    app(PluginManager::class)->disable('courier');
    [$body, $headers] = signedDelivery('parcel.delivered');

    // The routes are still registered, as in a cached route file.
    expect(courierRoute('plugin.courier.board'))->not->toBeNull();
    $this->get('/plugins/courier/board')->assertNotFound();
    $this->call('POST', '/webhooks/courier/delivery', [], [], [], $this->transformHeadersToServerVars($headers), $body)
        ->assertNotFound();
});

test('enabling or disabling a plugin clears a cached route file', function () {
    $cache = storage_path('framework/testing/routes-'.str()->uuid().'.php');
    File::ensureDirectoryExists(dirname($cache));
    $_SERVER['APP_ROUTES_CACHE'] = $cache;

    // Whether routes are cached is decided once per request, at boot.
    $cacheRoutes = function () use ($cache): void {
        File::put($cache, '<?php');
        app()->forgetInstance('routes.cached');
    };

    try {
        $cacheRoutes();
        expect(app()->routesAreCached())->toBeTrue()
            ->and(app(PluginManager::class)->enable('courier'))->toBeTrue()
            ->and(File::exists($cache))->toBeFalse();

        $cacheRoutes();
        app(PluginManager::class)->disable('courier');
        expect(File::exists($cache))->toBeFalse();
    } finally {
        unset($_SERVER['APP_ROUTES_CACHE']);
        File::delete($cache);
    }
});

test('a route callback that throws disables the plugin and leaves core routes alone', function () {
    app(Settings::class)->set('plugin.courier.mode', 'throw');
    bootCourierPlugin();

    $plugins = app(PluginManager::class);
    expect($plugins->isEnabled('courier'))->toBeFalse()
        ->and($plugins->failures()['courier'])->toMatchArray([
            'stage' => 'routes',
            'message' => 'The courier fixture routes failed on purpose.',
        ])
        ->and(courierRoute('home'))->not->toBeNull();

    $this->get(route('home'))->assertOk();
    $this->get('/plugins/courier/board')->assertNotFound();
});

test('plugins and webhooks cannot be the series permalink base', function (string $base) {
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    Livewire::actingAs($admin)
        ->test(SettingsComponent::class, ['tab' => 'permalinks'])
        ->set('values.permalink_series_base', $base)
        ->call('save')
        ->assertHasErrors('values.permalink_series_base');
})->with(['plugins', 'webhooks']);
