<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Livewire\Admin\Extensions;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

uses(RefreshDatabase::class);

const KEEPSAKE_MIGRATION = '2026_10_29_000000_create_plugin_keepsake_notes_table';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    app(Settings::class)->set('enabled_plugins', []);
    usePluginFolder(base_path('tests/Fixtures/plugins'));
});

function usePluginFolder(string $path): void
{
    config()->set('koma.paths.plugins', $path);
    app()->forgetInstance(PluginManager::class);
}

function pluginMigrationsRan(): array
{
    return DB::table('migrations')->where('migration', 'like', '2026_10_29_%')->orderBy('migration')->pluck('migration')->all();
}

/** The migrator and `migrate` command a fresh `php artisan migrate` process would build. */
function freshMigrateCommand(): void
{
    app()->forgetInstance('migrator');
    app()->forgetInstance(MigrateCommand::class);
    app(Kernel::class)->setArtisan(null);
}

test('enabling a plugin runs its own pending migrations and nothing else', function () {
    expect(app(PluginManager::class)->enable('keepsake'))->toBeTrue()
        ->and(app(PluginManager::class)->isEnabled('keepsake'))->toBeTrue()
        ->and(Schema::hasTable('plugin_keepsake_notes'))->toBeTrue()
        ->and(Schema::hasTable('plugin_faulty_schema_items'))->toBeFalse()
        ->and(pluginMigrationsRan())->toBe([KEEPSAKE_MIGRATION])
        ->and(app(PluginManager::class)->failures())->toBe([]);
});

test('disabling a plugin keeps its table and rows, and enabling it again runs nothing twice', function () {
    $plugins = app(PluginManager::class);
    $plugins->enable('keepsake');
    DB::table('plugin_keepsake_notes')->insert(['body' => 'kept']);

    $plugins->disable('keepsake');

    expect($plugins->isEnabled('keepsake'))->toBeFalse()
        ->and(DB::table('plugin_keepsake_notes')->pluck('body')->all())->toBe(['kept']);

    expect($plugins->enable('keepsake'))->toBeTrue()
        ->and(DB::table('migrations')->where('migration', KEEPSAKE_MIGRATION)->count())->toBe(1)
        ->and(DB::table('plugin_keepsake_notes')->pluck('body')->all())->toBe(['kept']);
});

test('a failing migration leaves the plugin disabled with the failure shown', function () {
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    Livewire::actingAs($admin)
        ->test(Extensions::class, ['tab' => 'plugins'])
        ->call('togglePlugin', 'faulty-schema')
        ->assertSee('Disabled after migration failure')
        ->assertSee('The faulty-schema fixture migration failed on purpose.');

    $plugins = app(PluginManager::class);
    expect($plugins->isEnabled('faulty-schema'))->toBeFalse()
        ->and($plugins->failures()['faulty-schema']['stage'])->toBe('migration')
        // The migration before the failing one ran and is recorded, so a
        // fixed plugin carries on from the failing one.
        ->and(pluginMigrationsRan())->toBe(['2026_10_29_000000_create_plugin_faulty_schema_items_table'])
        ->and($plugins->pendingMigrations('faulty-schema'))->toBe(['2026_10_29_000001_add_plugin_faulty_schema_items_size']);
});

test('a plugin migration named like one in core or another plugin stops the plugin', function (string $migration, string $owner) {
    $folder = storage_path('framework/testing/plugins-'.str()->uuid());
    File::copyDirectory(base_path('tests/Fixtures/plugins/keepsake'), $folder.'/keepsake');
    File::ensureDirectoryExists($folder.'/clash/database/migrations');
    File::put($folder.'/clash/plugin.json', json_encode(['slug' => 'clash', 'class' => 'ClashPlugin', 'entry' => 'clash.php']));
    // An entry file must exist inside the folder for the plugin to load at all.
    File::put($folder.'/clash/clash.php', "<?php\n");
    File::put($folder.'/clash/database/migrations/'.$migration.'.php', "<?php\n\nreturn new class extends Illuminate\\Database\\Migrations\\Migration {\n    public function up(): void {}\n};\n");
    usePluginFolder($folder);

    try {
        $plugins = app(PluginManager::class);

        expect($plugins->enable('clash'))->toBeFalse()
            ->and($plugins->isEnabled('clash'))->toBeFalse()
            ->and($plugins->failures()['clash']['message'])
            ->toBe("Migration [{$migration}] has the same name as one in {$owner}. Rename the plugin's migration file.");
    } finally {
        File::deleteDirectory($folder);
    }
})->with([
    'core' => ['0001_01_01_000000_create_users_table', 'core'],
    'another plugin' => [KEEPSAKE_MIGRATION, 'the keepsake plugin'],
]);

test('migrate runs the migrations of enabled plugins only', function () {
    app(Settings::class)->set('enabled_plugins', ['keepsake']);
    usePluginFolder(base_path('tests/Fixtures/plugins'));
    freshMigrateCommand();

    expect(app('migrator')->paths())->toContain(base_path('tests/Fixtures/plugins/keepsake/database/migrations'))
        ->not->toContain(base_path('tests/Fixtures/plugins/faulty-schema/database/migrations'));

    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(Schema::hasTable('plugin_keepsake_notes'))->toBeTrue()
        ->and(Schema::hasTable('plugin_faulty_schema_items'))->toBeFalse()
        ->and(pluginMigrationsRan())->toBe([KEEPSAKE_MIGRATION]);
});

test('the doctor and the plugins screen report a pending plugin migration', function () {
    // Enabled without the Plugins screen, as copying in a plugin update
    // or setting the list by hand would leave it.
    app(Settings::class)->set('enabled_plugins', ['keepsake']);
    usePluginFolder(base_path('tests/Fixtures/plugins'));
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
    $pending = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    $this->actingAs($admin)
        ->get(route('admin.plugins'))
        ->assertOk()
        ->assertSee('Database update pending')
        ->assertSee('1 database update from this plugin has not run.');
    $this->get(route('admin.health'))
        ->assertOk()
        ->assertSee('Some database updates, from KomaEngine or an enabled plugin, have not run.');

    freshMigrateCommand();
    Artisan::call('migrate', ['--force' => true]);
    Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
    $migrated = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect($pending['checks']['migrations'])->toBeFalse()
        ->and($migrated['checks']['migrations'])->toBeTrue();

    $this->get(route('admin.plugins'))->assertDontSee('Database update pending');
});

test('a disabled plugin\'s migrations are neither run nor expected', function () {
    Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
    $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

    expect(app(PluginManager::class)->migrationPaths())->toBe([])
        ->and($payload['checks']['migrations'])->toBeTrue();
});
