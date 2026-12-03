<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Livewire\Admin\Extensions;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = storage_path('framework/testing/installed-'.str()->uuid());
    foreach (['bundled/plugins', 'bundled/themes', 'installed/plugins', 'installed/themes'] as $folder) {
        File::ensureDirectoryExists($this->root.'/'.$folder);
    }
    config([
        'koma.paths.plugins' => $this->root.'/bundled/plugins',
        'koma.paths.themes' => $this->root.'/bundled/themes',
        'koma.paths.installed_plugins' => $this->root.'/installed/plugins',
        'koma.paths.installed_themes' => $this->root.'/installed/themes',
    ]);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(ThemeManager::class);
    // An uninstalled site sends every request to the installer.
    app(Settings::class)->set('installed_at', now()->toIso8601String());
});

afterEach(function () {
    foreach (Schema::getTableListing() as $table) {
        if (str_starts_with((string) $table, 'plugin_installed_probe')) {
            Schema::drop($table);
        }
    }
    File::deleteDirectory($this->root);
});

/**
 * A plugin with its own migration whose boot() leaves a mark, under a class
 * name no other test loads.
 */
function installedProbePlugin(string $root, string $slug = 'installed-probe'): string
{
    $class = 'InstalledProbe'.bin2hex(random_bytes(6)).'Plugin';
    $path = $root.'/'.$slug;
    File::ensureDirectoryExists($path.'/database/migrations');
    File::put($path.'/plugin.json', json_encode([
        'name' => 'Installed Probe', 'slug' => $slug, 'version' => '1.0.0',
        'requires' => ['koma' => '0.1.0'], 'class' => $class, 'entry' => 'probe.php',
    ]));
    File::put($path.'/probe.php', "<?php\n\nclass {$class} implements App\\Engine\\Plugins\\Contracts\\Plugin\n{\n"
        ."    public function register(): void {}\n\n"
        ."    public function boot(): void { \$GLOBALS['installed_probe_booted'] = '{$slug}'; }\n}\n");
    File::put($path.'/database/migrations/2026_11_24_000000_create_plugin_installed_probe_items_table.php',
        "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\n\n"
        ."return new class extends Migration\n{\n    public function up(): void\n    {\n"
        ."        Schema::create('plugin_installed_probe_items', fn (Blueprint \$table) => \$table->id());\n    }\n};\n");

    return $path;
}

function installedTheme(string $root, string $slug, array $manifest = []): string
{
    $path = $root.'/'.$slug;
    File::ensureDirectoryExists($path.'/views');
    File::ensureDirectoryExists($path.'/assets');
    File::put($path.'/theme.json', json_encode($manifest + [
        'name' => ucfirst($slug), 'slug' => $slug, 'version' => '1.0.0', 'requires' => ['koma' => '0.1.0'],
    ]));
    File::put($path.'/assets/theme.css', "body { color: #123456; } /* {$slug} */\n");

    return $path;
}

test('an installed plugin is discovered from storage, enables, migrates, and boots', function () {
    installedProbePlugin($this->root.'/installed/plugins');
    $plugins = app(PluginManager::class);

    $manifest = $plugins->discover()['installed-probe'];
    expect($manifest['source'])->toBe('installed')
        ->and($manifest['entry_path'])->toBe(realpath($this->root.'/installed/plugins/installed-probe/probe.php'))
        ->and($plugins->enable('installed-probe'))->toBeTrue()
        ->and(Schema::hasTable('plugin_installed_probe_items'))->toBeTrue();

    unset($GLOBALS['installed_probe_booted']);
    app()->forgetInstance(PluginManager::class);
    app(PluginManager::class)->boot();

    expect($GLOBALS['installed_probe_booted'] ?? null)->toBe('installed-probe')
        ->and(app(PluginManager::class)->failures())->not->toHaveKey('installed-probe');
});

test('bundled plugins are listed first and an installed plugin with a bundled slug is shadowed', function () {
    File::copyDirectory(base_path('tests/Fixtures/plugins/margin-note'), $this->root.'/bundled/plugins/margin-note');
    File::copyDirectory(base_path('tests/Fixtures/plugins/margin-note'), $this->root.'/installed/plugins/margin-note');
    installedProbePlugin($this->root.'/installed/plugins');
    $plugins = app(PluginManager::class);

    expect(array_map(fn (array $plugin) => $plugin['source'], $plugins->discover()))
        ->toBe(['margin-note' => 'bundled', 'installed-probe' => 'installed'])
        ->and($plugins->discover()['margin-note']['path'])->toBe($this->root.'/bundled/plugins/margin-note')
        ->and($plugins->rejected())->toHaveCount(1)
        ->and($plugins->rejected()[0])->toMatchArray([
            'folder' => 'margin-note',
            'source' => 'installed',
            'reason' => 'Shadowed by the bundled copy: the bundled plugin with this slug loads instead.',
        ])
        ->and($plugins->bundledSlugs())->toBe(['margin-note']);
});

test('an installed theme activates, renders, and serves its assets', function () {
    installedTheme($this->root.'/bundled/themes', 'aozora');
    $installed = installedTheme($this->root.'/installed/themes', 'paper-moon', ['accent' => '#112233']);
    $themes = app(ThemeManager::class);

    expect($themes->discover()['paper-moon']['source'])->toBe('installed')
        ->and($themes->activate('paper-moon'))->toBeTrue()
        ->and($themes->activeSlug())->toBe('paper-moon')
        ->and($themes->viewPaths()[0])->toBe(realpath($installed.'/views'));

    $response = $this->get('/theme-assets/theme.css?theme=paper-moon')->assertOk();
    expect($response->baseResponse->getFile()->getRealPath())->toBe(realpath($installed.'/assets/theme.css'));

    $this->get($themes->asset('theme.css'))->assertOk();
});

test('an installed theme with a bundled slug is shadowed and the bundled one is used', function () {
    $bundled = installedTheme($this->root.'/bundled/themes', 'aozora');
    installedTheme($this->root.'/installed/themes', 'aozora');
    $themes = app(ThemeManager::class);

    expect($themes->discover()['aozora']['path'])->toBe($bundled)
        ->and($themes->rejected()[0])->toMatchArray(['source' => 'installed', 'slug' => 'aozora'])
        ->and($themes->rejected()[0]['reason'])->toContain('Shadowed by the bundled copy');
});

test('installed theme assets stay inside the theme\'s assets folder', function () {
    installedTheme($this->root.'/bundled/themes', 'aozora');
    $installed = installedTheme($this->root.'/installed/themes', 'paper-moon');
    File::put($this->root.'/installed/themes/secret.txt', 'outside the theme');
    File::put($installed.'/private.txt', 'outside assets');
    symlink($this->root.'/installed/themes/secret.txt', $installed.'/assets/linked.txt');
    $themes = app(ThemeManager::class);

    expect($themes->assetPathForTheme('paper-moon', 'theme.css'))->toBe(realpath($installed.'/assets/theme.css'))
        ->and($themes->assetPathForTheme('paper-moon', '../private.txt'))->toBeNull()
        ->and($themes->assetPathForTheme('paper-moon', '../../secret.txt'))->toBeNull()
        ->and($themes->assetPathForTheme('paper-moon', 'linked.txt'))->toBeNull()
        ->and($themes->assetPathForTheme('paper-moon', "theme.css\0.png"))->toBeNull();

    $this->get('/theme-assets/../private.txt?theme=paper-moon')->assertNotFound();
    $this->get('/theme-assets/linked.txt?theme=paper-moon')->assertNotFound();
});

test('the Plugins and Themes screens say which extensions are bundled and which are installed', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');
    File::copyDirectory(base_path('tests/Fixtures/plugins/margin-note'), $this->root.'/bundled/plugins/margin-note');
    File::copyDirectory(base_path('tests/Fixtures/plugins/margin-note'), $this->root.'/installed/plugins/margin-note');
    installedProbePlugin($this->root.'/installed/plugins');
    installedTheme($this->root.'/bundled/themes', 'aozora');
    installedTheme($this->root.'/installed/themes', 'paper-moon');

    Livewire::actingAs($admin)->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSeeInOrder(['Margin Note Fixture', 'Bundled', 'Installed Probe', 'Installed'])
        ->assertSeeHtml('data-testid="plugin-source-installed-probe">Installed<')
        ->assertSeeHtml('data-testid="plugin-source-margin-note">Bundled<')
        ->assertSee('storage/app/extensions/plugins/margin-note')
        ->assertSee('Shadowed by the bundled copy');

    Livewire::actingAs($admin)->test(Extensions::class, ['tab' => 'themes'])
        ->assertSeeHtml('data-testid="theme-source-aozora">Bundled<')
        ->assertSeeHtml('data-testid="theme-source-paper-moon">Installed<');
});

test('the operational doctor warns when an installed root cannot be created, unless installs are off', function () {
    $this->seed(RolePermissionSeeder::class);
    // A folder cannot be made inside a regular file, whoever runs the check.
    File::put($this->root.'/not-a-folder', 'file');
    config(['koma.paths.installed_plugins' => $this->root.'/not-a-folder/plugins']);
    app()->forgetInstance(PluginManager::class);

    Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
    $payload = json_decode(Artisan::output(), true);

    config(['koma.extensions.installs' => false]);
    Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
    $off = json_decode(Artisan::output(), true);

    expect(collect($payload['warnings'] ?? [])->filter(fn ($w) => str_contains($w, 'cannot write to '.$this->root.'/not-a-folder/plugins')))->toHaveCount(1)
        ->and(collect($off['warnings'] ?? [])->filter(fn ($w) => str_contains($w, 'cannot write to')))->toHaveCount(0);
});

test('the operational doctor warns when installed extensions sit inside the public folder', function () {
    $this->seed(RolePermissionSeeder::class);
    File::ensureDirectoryExists(public_path('extensions-test-'.basename($this->root)));
    config(['koma.paths.installed_themes' => public_path('extensions-test-'.basename($this->root))]);
    app()->forgetInstance(ThemeManager::class);

    try {
        Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
        $warnings = json_decode(Artisan::output(), true)['warnings'] ?? [];
    } finally {
        File::deleteDirectory(public_path('extensions-test-'.basename($this->root)));
    }

    expect(collect($warnings)->filter(fn ($w) => str_contains($w, 'inside the public web folder')))->toHaveCount(1);
});

test('with nothing installed the bundled extensions and doctor are unchanged', function () {
    config([
        'koma.paths.plugins' => base_path('plugins'),
        'koma.paths.themes' => base_path('themes'),
    ]);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(ThemeManager::class);

    expect(array_keys(app(PluginManager::class)->discover()))->toBe(['hello-koma', 'members-only'])
        ->and(array_keys(app(ThemeManager::class)->discover()))->toBe(['aozora', 'kasai', 'sumi', 'tankobon'])
        ->and(collect(app(PluginManager::class)->discover())->pluck('source')->unique()->all())->toBe(['bundled'])
        ->and(app(ThemeManager::class)->activeSlug())->toBe('aozora');
});
