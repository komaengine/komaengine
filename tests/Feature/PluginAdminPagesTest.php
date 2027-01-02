<?php

use App\Engine\Admin\AdminMenu;
use App\Engine\Admin\AdminPages;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\User;
use App\Support\Facades\Hook;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));

    $this->admin = User::factory()->create(['name' => 'Avery Admin']);
    $this->admin->assignRole('Administrator');
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor');
    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('Moderator');
});

/**
 * Boots the admin-panel fixture as a request would: the plugin registers its
 * pages, then the admin route group adds them. The routes already loaded when
 * the test application booted, so the group is added here.
 */
function bootAdminPanelPlugin(): void
{
    app(Settings::class)->set('enabled_plugins', ['admin-panel']);
    app()->forgetInstance(PluginManager::class);
    app(PluginManager::class)->boot();

    Route::middleware('web')->group(function () {
        Route::middleware(['auth', 'can:access-admin'])->prefix('admin')->group(function () {
            app(AdminPages::class)->registerRoutes();
        });
    });
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

/** The page's Livewire snapshot, as the browser would send it back. */
function adminPanelSnapshot(TestResponse $response): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $match);

    return html_entity_decode($match[1] ?? '', ENT_QUOTES);
}

function adminPanelUpdate(string $snapshot, string $method): TestResponse
{
    return test()->withHeaders(['X-Livewire' => 'true'])->postJson(app(HandleRequests::class)->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [],
            'calls' => [['path' => '', 'method' => $method, 'params' => []]],
        ]],
    ]);
}

test('a plugin admin page lives under its plugin path, behind its capability, with its own title', function () {
    bootAdminPanelPlugin();

    expect(route('admin.plugin.admin-panel.overview', [], false))->toBe('/admin/plugins/admin-panel/overview')
        ->and(route('admin.plugin.admin-panel.report', ['period' => 'weekly'], false))->toBe('/admin/plugins/admin-panel/reports/weekly');

    $this->actingAs($this->editor)
        ->get('/admin/plugins/admin-panel/overview')
        ->assertOk()
        ->assertSee('>Fixture Overview</h1>', false)
        ->assertSee('Fixture overview count: 0');

    $this->actingAs($this->editor)->get('/admin/plugins/admin-panel/reports/weekly')
        ->assertOk()
        ->assertSee('Fixture report: weekly')
        ->assertSee('>Fixture Report</h1>', false);

    $this->actingAs($this->moderator)->get('/admin/plugins/admin-panel/overview')->assertForbidden();

    auth()->logout();
    $this->get('/admin/plugins/admin-panel/overview')->assertRedirect(route('login'));
});

test('livewire updates from a plugin page re-check its capability', function () {
    bootAdminPanelPlugin();
    $snapshot = adminPanelSnapshot($this->actingAs($this->editor)->get('/admin/plugins/admin-panel/overview')->assertOk());
    expect($snapshot)->not->toBe('');

    $this->actingAs($this->moderator);
    adminPanelUpdate($snapshot, 'bump')->assertForbidden();

    $this->actingAs($this->editor);
    expect(adminPanelUpdate($snapshot, 'bump')->assertOk()->getContent())->toContain('Fixture overview count: 1');
});

// Its own test: Livewire applies a route's middleware once per request cycle,
// and the test application does not end that cycle between requests.
test('livewire updates from a plugin page stop once the plugin is disabled', function () {
    bootAdminPanelPlugin();
    $snapshot = adminPanelSnapshot($this->actingAs($this->editor)->get('/admin/plugins/admin-panel/overview')->assertOk());

    app(Settings::class)->set('enabled_plugins', []);
    adminPanelUpdate($snapshot, 'bump')->assertNotFound();
});

test('plugin menu items join System and existing core sections without changing core items', function () {
    bootAdminPanelPlugin();

    $response = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk();

    $response->assertSeeInOrder([
        'Dashboard', 'Series &amp; Chapters', 'All Series', 'Import Archive', 'Fixture Settings',
        'Comments', 'Users &amp; Roles', 'API Access',
        'Themes', 'Plugins', 'Settings', 'Health', 'Fixture Panel', 'Fixture Home',
    ], false)
        ->assertSee('href="'.route('admin.plugin.admin-panel.overview').'"', false)
        ->assertSee('href="'.route('admin.plugin.admin-panel.settings').'"', false)
        ->assertSee('<circle cx="12" cy="12" r="9"/>', false)
        ->assertDontSee('Renamed Series')
        ->assertDontSee('Not A Plugin Page')
        ->assertDontSee('No Capability')
        ->assertDontSee('Sneaky Link');

    $this->actingAs($this->moderator)->get(route('admin.comments'))
        ->assertOk()
        ->assertSee('Comments')
        ->assertDontSee('Fixture Panel')
        ->assertDontSee('Fixture Settings');
});

test('a plugin child page makes its core section current', function () {
    bootAdminPanelPlugin();

    $html = $this->actingAs($this->admin)
        ->get(route('admin.plugin.admin-panel.settings'))
        ->assertOk()
        ->assertSee('>Fixture Settings</h1>', false)
        ->getContent();

    expect($html)->toMatch('/data-nav-submenu="series-chapters"\s+data-nav-mode="inline"/')
        ->toMatch('#href="'.preg_quote(route('admin.plugin.admin-panel.settings'), '#').'"\s+aria-current="page"#');
});

test('a plugin item under a core section may have a submenu of its own', function () {
    bootAdminPanelPlugin();
    $below = function (User $user, string $page): array {
        $html = $this->actingAs($user)->get(route($page))->assertOk()->assertDontSee('Too Deep')->assertDontSee('Not A Shelf Page')->getContent();
        // The last of its copies is the one in the wide sidebar.
        expect(preg_match_all('#<li class="([^"]*)">\s*<a [^>]*href="[^"]*/shelf"[^>]*?(?:aria-current="(\w+)")?\s+class[^>]*>\s*Fixture Shelf.*?<ul data-nav-below="fixture-shelf"(.*?)</ul>#s', $html, $found, PREG_SET_ORDER))->toBeGreaterThan(0);
        [, $item, $current, $list] = end($found);
        preg_match_all('#<a href="[^"]*"\s+(aria-current="page")?[^>]*>\s*(.*?)\s*</a>#s', $list, $links, PREG_SET_ORDER);

        return [
            'pops out' => str_contains($item, 'group/below') && str_contains($list, 'lg:group-hover/below:visible') && str_contains($list, 'lg:group-focus-within/below:visible'),
            'current' => $current,
            'links' => array_column($links, 1, 2),
        ];
    };

    // Beside the item elsewhere, also from inside the open section.
    foreach (['admin.dashboard', 'admin.series.index'] as $page) {
        expect($below($this->admin, $page))->toBe(['pops out' => true, 'current' => '', 'links' => ['Fixture Top Row' => '', 'Fixture Rows' => '']]);
    }
    // Listed under it on its own pages.
    expect($below($this->admin, 'admin.plugin.admin-panel.shelf'))->toBe(['pops out' => false, 'current' => 'true', 'links' => ['Fixture Top Row' => 'aria-current="page"', 'Fixture Rows' => '']])
        ->and($below($this->admin, 'admin.plugin.admin-panel.row'))->toBe(['pops out' => false, 'current' => 'true', 'links' => ['Fixture Top Row' => '', 'Fixture Rows' => 'aria-current="page"']])
        ->and($this->get(route('admin.plugin.admin-panel.row'))->getContent())->toMatch('/data-nav-submenu="series-chapters"\s+data-nav-mode="inline"/')
        ->and($below($this->editor, 'admin.series.index')['links'])->toBe(['Fixture Top Row' => '']);
});

test('a top-level item without an icon gets one, and an item under a core section needs none', function () {
    Route::get('/icons', fn () => '')->name('admin.plugin.icons.page');
    Route::getRoutes()->refreshNameLookups();
    Hook::addFilter('admin.menu', function (array $menu): array {
        $item = ['route' => 'admin.plugin.icons.page', 'label' => 'Icons', 'can' => 'access-admin'];

        return ['primary' => [[...$menu['primary'][0], 'children' => [$item]]], 'system' => [
            // Only pages of the same plugin count, and a label must be text.
            [...$item, 'match' => ['admin.plugin.icons.edit', 'admin.plugin.*', 'admin.plugin.other.page', 'admin.*', 7]],
            [...$item, 'label' => ['Icons']],
        ]];
    });
    [$primary, , $system] = app(AdminMenu::class)->extend([['route' => 'admin.dashboard', 'label' => 'Dashboard', 'match' => 'admin.dashboard']], [], []);

    expect($system)->toHaveCount(1)
        ->and($system[0]['icon'])->toStartWith('<path')
        ->and($system[0]['match'])->toBe(['admin.plugin.icons.page', 'admin.plugin.icons.edit'])
        ->and($primary[0]['children'][0])->toBe(['route' => 'admin.plugin.icons.page', 'label' => 'Icons', 'match' => ['admin.plugin.icons.page'], 'can' => 'access-admin']);
});

test('a disabled plugin has no pages and no menu items', function () {
    $this->actingAs($this->admin)->get('/admin/plugins/admin-panel/overview')->assertNotFound();
    $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee('Fixture Panel');

    // A route that outlives the plugin, as in a cached route file, still 404s.
    bootAdminPanelPlugin();
    app(Settings::class)->set('enabled_plugins', []);
    $this->actingAs($this->admin)->get('/admin/plugins/admin-panel/overview')->assertNotFound();
});

test('admin page and component registrations are validated', function (Closure $register, string $message) {
    bootAdminPanelPlugin();
    $context = app(PluginManager::class)->context('admin-panel');

    expect(fn () => $register($context))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'bad name' => [fn ($context) => $context->adminPage('Overview!', 'x', Tests\Fixtures\Plugins\AdminPanel\SettingsPage::class, 'edit_series', 'X'), 'lowercase words'],
    'bad path' => [fn ($context) => $context->adminPage('other', '../escape', Tests\Fixtures\Plugins\AdminPanel\SettingsPage::class, 'edit_series', 'X'), 'invalid path'],
    'not livewire' => [fn ($context) => $context->adminPage('other', 'other', stdClass::class, 'edit_series', 'X'), 'Livewire component'],
    'no capability' => [fn ($context) => $context->adminPage('other', 'other', Tests\Fixtures\Plugins\AdminPanel\SettingsPage::class, ' ', 'X'), 'capability'],
    'duplicate' => [fn ($context) => $context->adminPage('overview', 'again', Tests\Fixtures\Plugins\AdminPanel\SettingsPage::class, 'edit_series', 'X'), 'already registered'],
    'bad component name' => [fn ($context) => $context->livewire('Bad Name', Tests\Fixtures\Plugins\AdminPanel\SettingsPage::class), 'Livewire component names'],
]);

test('only an installed, enabled plugin gets a context', function () {
    expect(fn () => app(PluginManager::class)->context('admin-panel'))->toThrow(RuntimeException::class, 'not installed and enabled')
        ->and(fn () => app(PluginManager::class)->context('missing'))->toThrow(RuntimeException::class);
});
