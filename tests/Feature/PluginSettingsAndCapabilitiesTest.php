<?php

use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));
});

/** Boots the capable fixture as a fresh request would. */
function bootCapablePlugin(): void
{
    app(Settings::class)->set('enabled_plugins', ['capable']);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginCapabilities::class);
    app(PluginManager::class)->boot();
}

function capableRole(string $name): Role
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return Role::findByName($name, 'web');
}

test('plugin settings live under the plugin prefix and cannot reach other keys', function () {
    bootCapablePlugin();
    app(Settings::class)->set('site_title', 'Core Title');
    $settings = app(PluginManager::class)->context('capable')->settings();

    $settings->set('colour', 'teal');
    $settings->setMany(['size' => 3, 'nested.key' => ['a' => 1]]);

    expect($settings->get('colour'))->toBe('teal')
        ->and($settings->get('size'))->toBe(3)
        ->and($settings->get('nested.key'))->toBe(['a' => 1])
        ->and(app(Settings::class)->get('plugin.capable.colour'))->toBe('teal')
        ->and($settings->get('site_title'))->toBeNull()
        ->and($settings->has('site_title'))->toBeFalse()
        ->and(app(Settings::class)->get('site_title'))->toBe('Core Title');

    $settings->forget('colour');
    expect($settings->has('colour'))->toBeFalse();

    foreach (['', '../site_title', 'Site Title', 'a..b', '.hidden'] as $key) {
        expect(fn () => $settings->get($key))->toThrow(InvalidArgumentException::class);
    }
});

test('plugin secrets are stored encrypted and shown only as a hint', function () {
    bootCapablePlugin();
    $settings = app(PluginManager::class)->context('capable')->settings();

    // Plain words, never a real provider's key format.
    $plain = 'plain-fixture-value-abcd';
    $settings->setSecret('api_key', $plain);
    $stored = app(Settings::class)->get('plugin.capable.api_key');

    expect($stored)->not->toContain('plain-fixture')
        ->and(Crypt::decryptString($stored))->toBe($plain)
        ->and($settings->getSecret('api_key'))->toBe($plain)
        ->and($settings->hasSecret('api_key'))->toBeTrue()
        ->and($settings->secretHint('api_key'))->toBe('••••abcd');

    $settings->setSecret('short', 'abc123');
    expect($settings->secretHint('short'))->toBe('••••');

    $settings->setSecret('api_key', null);
    expect($settings->hasSecret('api_key'))->toBeFalse()
        ->and($settings->secretHint('api_key'))->toBeNull();
});

test('disabling a plugin keeps its settings', function () {
    bootCapablePlugin();
    app(PluginManager::class)->context('capable')->settings()->set('colour', 'teal');

    app(PluginManager::class)->disable('capable');

    expect(app(Settings::class)->get('plugin.capable.colour'))->toBe('teal');
});

test('declared capabilities are created and granted to their default roles once', function () {
    bootCapablePlugin();

    expect(Permission::query()->whereIn('name', ['capable.manage', 'capable.review'])->count())->toBe(2)
        ->and(capableRole('Editor')->hasPermissionTo('capable.manage'))->toBeTrue()
        ->and(capableRole('Moderator')->hasPermissionTo('capable.manage'))->toBeFalse()
        ->and(capableRole('Moderator')->hasPermissionTo('capable.review'))->toBeTrue()
        ->and(capableRole('Administrator')->hasPermissionTo('capable.manage'))->toBeTrue()
        ->and(array_keys(app(Settings::class)->get(PluginCapabilities::GRANTS_SETTING)))
        ->toBe(['capable.manage', 'capable.review']);

    $editor = User::factory()->create();
    $editor->assignRole('Editor');
    $member = User::factory()->create();
    $member->assignRole('Member');

    expect($editor->can('capable.manage'))->toBeTrue()
        ->and($member->can('capable.manage'))->toBeFalse();
});

test('a grant an operator removes is never given back', function () {
    bootCapablePlugin();
    capableRole('Editor')->revokePermissionTo('capable.manage');

    bootCapablePlugin();
    bootCapablePlugin();

    expect(capableRole('Editor')->hasPermissionTo('capable.manage'))->toBeFalse()
        ->and(capableRole('Moderator')->hasPermissionTo('capable.review'))->toBeTrue();
});

test('a capability missing after an upgrade or restore is created again', function () {
    // An upgrade that adds a capability: no permission row, no grant record.
    bootCapablePlugin();
    Permission::findByName('capable.manage', 'web')->delete();
    $grants = app(Settings::class)->get(PluginCapabilities::GRANTS_SETTING);
    unset($grants['capable.manage']);
    app(Settings::class)->set(PluginCapabilities::GRANTS_SETTING, $grants);

    bootCapablePlugin();
    expect(capableRole('Editor')->hasPermissionTo('capable.manage'))->toBeTrue();

    // The row deleted by hand while the grant is recorded: recreated, and
    // left for the operator to grant again.
    Permission::findByName('capable.manage', 'web')->delete();
    bootCapablePlugin();

    expect(Permission::query()->where('name', 'capable.manage')->exists())->toBeTrue()
        ->and(capableRole('Editor')->hasPermissionTo('capable.manage'))->toBeFalse();
});

test('declaring a capability before the database is migrated does nothing', function () {
    Schema::drop('role_has_permissions');
    Schema::drop('model_has_permissions');
    Schema::drop('permissions');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    bootCapablePlugin();

    expect(app(PluginManager::class)->isEnabled('capable'))->toBeTrue()
        ->and(app(PluginManager::class)->failures())->toBe([]);
});

test('capability declarations are validated', function (string $name, string $label, string $message) {
    bootCapablePlugin();
    $context = app(PluginManager::class)->context('capable');

    expect(fn () => $context->capability($name, $label))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'bad name' => ['Manage Things', 'Label', 'lowercase letters'],
    'dotted name' => ['other.manage', 'Label', 'lowercase letters'],
    'no label' => ['other', ' ', 'needs a label'],
    'duplicate' => ['manage', 'Again', 'already declared'],
]);

test('the users screen lists every core capability and each plugin capability', function () {
    bootCapablePlugin();
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    $this->actingAs($admin)
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSeeInOrder([
            'Upload chapters', 'Edit any series', 'Manage genres &amp; tags', 'Moderate comments',
            'View analytics', 'Manage users', 'Configure monetization', 'Manage settings',
            'Manage themes', 'Manage plugins', 'Comment &amp; follow',
            'Manage capable things', '· Capable Fixture plugin',
            'Review capable things', '· Capable Fixture plugin',
        ], false);
});
