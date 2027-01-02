<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\User;
use App\Support\Facades\Hook;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Admin\PricingPage;
use KomaEngine\PremiumChapters\Admin\SalesPage;
use KomaEngine\PremiumChapters\Admin\SettingsPage;
use KomaEngine\PremiumChapters\StripeCredentials;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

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
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor');
    $this->member = User::factory()->create();
    $this->member->assignRole('Member');
});

const PREMIUM_CHAPTERS_PAGES = [
    'sales' => 'Premium Chapters sales',
    'pricing' => 'Premium Chapters pricing',
    'settings' => 'Premium Chapters settings',
];

test('the capability is declared and granted to administrators only', function () {
    expect(Role::findByName('Administrator')->hasPermissionTo('premium-chapters.manage'))->toBeTrue()
        ->and(Role::findByName('Editor')->hasPermissionTo('premium-chapters.manage'))->toBeFalse()
        ->and(Role::findByName('Moderator')->hasPermissionTo('premium-chapters.manage'))->toBeFalse();
});

test('every page is open to holders of the capability only', function () {
    foreach (PREMIUM_CHAPTERS_PAGES as $name => $title) {
        $url = route("admin.plugin.premium-chapters.{$name}");

        expect(route("admin.plugin.premium-chapters.{$name}", [], false))->toBe("/admin/plugins/premium-chapters/{$name}");
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee($title);
        $this->actingAs($this->editor)->get($url)->assertForbidden();
        $this->actingAs($this->member)->get($url)->assertForbidden();
        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));
    }

    // The grant, not the role name, opens them.
    $this->editor->givePermissionTo('premium-chapters.manage');
    foreach (array_keys(PREMIUM_CHAPTERS_PAGES) as $name) {
        $this->actingAs($this->editor->fresh())->get(route("admin.plugin.premium-chapters.{$name}"))->assertOk();
    }
});

test('every component refuses to mount for someone without the capability', function (string $component) {
    Livewire::actingAs($this->editor)->test($component)->assertForbidden();
})->with([SalesPage::class, PricingPage::class, SettingsPage::class]);

test('every action is checked again when called directly', function (string $component, string $method, array $arguments) {
    $page = Livewire::actingAs($this->admin)->test($component);

    // The same component, now driven by someone without the capability.
    $this->actingAs($this->editor);
    $page->call($method, ...$arguments)->assertForbidden();

    expect(app(Settings::class)->get('plugin.premium-chapters.currency'))->toBeNull()
        ->and(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))->toBe('');
})->with([
    'save settings' => [SettingsPage::class, 'save', []],
    'remove a secret' => [SettingsPage::class, 'forget', [StripeCredentials::SECRET_KEY]],
    'test connection' => [SettingsPage::class, 'testConnection', []],
    'save the plan' => [SettingsPage::class, 'savePlan', []],
    'stop the plan' => [SettingsPage::class, 'stopPlan', []],
    'save series defaults' => [PricingPage::class, 'saveSeries', []],
    'save a chapter' => [PricingPage::class, 'saveChapter', [1]],
]);

test('the menu offers the pages to those who may use them', function (string $version, string $place) {
    config(['koma.version' => $version]);
    $links = collect(array_keys(PREMIUM_CHAPTERS_PAGES))
        ->map(fn (string $name) => 'href="'.route("admin.plugin.premium-chapters.{$name}").'"');

    $admin = $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertSee('Premium Chapters');
    $links->each(fn (string $link) => $admin->assertSee($link, false));
    expect(collect(['below Series & Chapters' => 'data-nav-below="premium-chapters"', 'an item of its own' => 'data-nav-submenu="premium-chapters"'])
        ->filter(fn (string $mark): bool => str_contains($admin->getContent(), $mark))->keys()->all())->toBe([$place]);
    // Once, on its own pages: in one section, and open there.
    $own = $this->get(route('admin.plugin.premium-chapters.pricing'))->assertOk()->getContent();
    expect(preg_match_all('#href="[^"]*/premium-chapters/sales"[^>]*>\s*Sales#', $own))->toBe(1)
        ->and(preg_match_all('#href="[^"]*/premium-chapters/pricing"\s+aria-current="page"#', $own))->toBe(1)
        ->and($own)->toMatch('/data-nav-submenu="'.($place === 'an item of its own' ? 'premium-chapters' : 'series-chapters').'"\s+data-nav-mode="inline"/');

    $editor = $this->actingAs($this->editor)->get(route('admin.dashboard'))->assertOk();
    $links->each(fn (string $link) => $editor->assertDontSee($link, false));
})->with([
    ['1.5.0', 'below Series & Chapters'],
    ['1.6.2', 'below Series & Chapters'],
    ['1.5.0-rc.1', 'below Series & Chapters'],
    // There an item inside a section cannot have links of its own.
    ['1.4.3', 'an item of its own'],
    ['1.3.0', 'an item of its own'],
]);

test('the menu item stays when another plugin returns the menu without its section', function () {
    config(['koma.version' => '1.5.0']);
    Hook::addFilter('admin.menu', fn (array $menu): array => ['system' => $menu['system']], 1);

    $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertOk()->assertSee('data-nav-below="premium-chapters"', false);
});

test('disabling the module takes its pages away and keeps its settings', function () {
    app(Settings::class)->set('plugin.premium-chapters.currency', 'usd');

    app(PluginManager::class)->disable('premium-chapters');

    foreach (array_keys(PREMIUM_CHAPTERS_PAGES) as $name) {
        $this->actingAs($this->admin)->get(route("admin.plugin.premium-chapters.{$name}"))->assertNotFound();
    }
    expect(app(Settings::class)->get('plugin.premium-chapters.currency'))->toBe('usd');
});
