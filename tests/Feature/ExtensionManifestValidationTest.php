<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Livewire\Admin\Extensions;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->root = storage_path('framework/testing/manifests-'.str()->uuid());
    File::ensureDirectoryExists($this->root.'/plugins');
    File::ensureDirectoryExists($this->root.'/themes');
});

afterEach(function () {
    File::deleteDirectory($this->root);
    unset($GLOBALS['manifest_outside_entry_ran']);
});

/** Point both managers at fresh copies of the given folders under the test root. */
function useExtensionRoot(string $root): void
{
    config(['koma.paths.plugins' => $root.'/plugins', 'koma.paths.themes' => $root.'/themes']);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(ThemeManager::class);
}

/** A copy of a fixture plugin under another folder name, with manifest changes. */
function fixturePlugin(string $root, string $fixture, string $folder, array $changes = []): string
{
    $path = $root.'/plugins/'.$folder;
    File::copyDirectory(base_path('tests/Fixtures/plugins/'.$fixture), $path);
    $manifest = array_merge(json_decode(File::get($path.'/plugin.json'), true), $changes);
    File::put($path.'/plugin.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return $path;
}

function fixtureTheme(string $root, string $folder, array $manifest): string
{
    $path = $root.'/themes/'.$folder;
    File::ensureDirectoryExists($path);
    File::put($path.'/theme.json', json_encode($manifest + [
        'name' => 'Fixture '.$folder, 'version' => '1.0.0', 'requires' => ['koma' => '0.1.0'],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return $path;
}

/** @return array<string, string> folder => reason */
function rejectedReasons(array $rejected): array
{
    return collect($rejected)->pluck('reason', 'folder')->all();
}

test('an entry file outside the plugin folder is never loaded', function (Closure $entry) {
    // A file that records it ran, outside the plugin's folder.
    File::put($this->root.'/outside.php', "<?php\n\$GLOBALS['manifest_outside_entry_ran'] = true;\n");
    $path = fixturePlugin($this->root, 'margin-note', 'escape', ['slug' => 'escape', 'entry' => $entry($this->root)]);
    if (is_link($path.'/linked.php') === false && str_contains($entry($this->root), 'linked.php')) {
        symlink($this->root.'/outside.php', $path.'/linked.php');
    }
    useExtensionRoot($this->root);
    app(Settings::class)->set('enabled_plugins', ['escape']);
    $plugins = app(PluginManager::class);

    $plugins->boot();

    expect($plugins->discover())->not->toHaveKey('escape')
        ->and(rejectedReasons($plugins->rejected())['escape'])->toContain("is not a file inside the plugin's folder")
        ->and($GLOBALS['manifest_outside_entry_ran'] ?? false)->toBeFalse()
        ->and($plugins->failures()['escape']['stage'])->toBe('loading')
        ->and($plugins->failures()['escape']['message'])->toContain("is not a file inside the plugin's folder")
        ->and($plugins->isEnabled('escape'))->toBeFalse();
})->with([
    'a parent path' => fn ($root) => '../../outside.php',
    'an absolute path' => fn ($root) => $root.'/outside.php',
    'a link out of the folder' => fn ($root) => 'linked.php',
    'a missing file' => fn ($root) => 'missing.php',
    'the folder itself' => fn ($root) => '.',
]);

test('a slug that breaks the rule is not loaded', function (mixed $slug) {
    fixturePlugin($this->root, 'margin-note', 'odd-plugin', ['slug' => $slug]);
    fixtureTheme($this->root, 'odd-theme', ['slug' => $slug]);
    useExtensionRoot($this->root);

    expect(app(PluginManager::class)->discover())->toBe([])
        ->and(rejectedReasons(app(PluginManager::class)->rejected())['odd-plugin'])->toContain('is not allowed')
        ->and(app(ThemeManager::class)->discover())->toBe([])
        ->and(rejectedReasons(app(ThemeManager::class)->rejected())['odd-theme'])->toContain('is not allowed');
})->with([
    'upper case' => ['Margin-Note'],
    'a leading hyphen' => ['-x'],
    '65 characters' => [str_repeat('a', 65)],
    'a space' => ['margin note'],
    'a dot' => ['margin.note'],
    'a number' => [12],
    'empty' => [''],
]);

test('a 64-character slug and a slug derived from the folder name load', function () {
    $long = str_repeat('a', 64);
    fixturePlugin($this->root, 'margin-note', 'long', ['slug' => $long]);
    fixtureTheme($this->root, 'Derived Theme', []);
    useExtensionRoot($this->root);

    expect(array_keys(app(PluginManager::class)->discover()))->toBe([$long])
        ->and(array_keys(app(ThemeManager::class)->discover()))->toBe(['derived-theme'])
        ->and(app(PluginManager::class)->rejected())->toBe([])
        ->and(app(ThemeManager::class)->rejected())->toBe([]);
});

test('two plugins with one slug both stay out, and the enabled slug fails loading', function () {
    fixturePlugin($this->root, 'margin-note', 'note-a');
    fixturePlugin($this->root, 'margin-note', 'note-b');
    useExtensionRoot($this->root);
    app(Settings::class)->set('enabled_plugins', ['margin-note']);
    $plugins = app(PluginManager::class);

    $plugins->boot();
    $reason = 'Two plugins use the slug margin-note: note-a, note-b. None of them loads until only one remains.';

    expect($plugins->discover())->toBe([])
        ->and(rejectedReasons($plugins->rejected()))->toBe(['note-a' => $reason, 'note-b' => $reason])
        ->and($plugins->failures()['margin-note'])->toMatchArray(['stage' => 'loading', 'message' => $reason])
        ->and($plugins->isEnabled('margin-note'))->toBeFalse();
});

test('two copies of an enabled plugin that guards access keep every chapter closed', function () {
    fixturePlugin($this->root, 'gatekeeper', 'gate-a');
    fixturePlugin($this->root, 'gatekeeper', 'gate-b');
    useExtensionRoot($this->root);
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    $plugins = app(PluginManager::class);

    $plugins->boot();

    expect($plugins->isEnabled('gatekeeper'))->toBeTrue()
        ->and($plugins->failedGuards())->toHaveKey('gatekeeper')
        ->and($plugins->failedGuards()['gatekeeper']['stage'])->toBe('loading');
});

test('two themes with one slug both stay out and the active theme falls back', function () {
    fixtureTheme($this->root, 'aozora', ['slug' => 'aozora']);
    fixtureTheme($this->root, 'night-a', ['slug' => 'night']);
    fixtureTheme($this->root, 'night-b', ['slug' => 'night']);
    useExtensionRoot($this->root);
    app(Settings::class)->set('active_theme', 'night');
    $themes = app(ThemeManager::class);

    expect(array_keys($themes->discover()))->toBe(['aozora'])
        ->and(rejectedReasons($themes->rejected()))->toBe([
            'night-a' => 'Two themes use the slug night: night-a, night-b. None of them loads until only one remains.',
            'night-b' => 'Two themes use the slug night: night-a, night-b. None of them loads until only one remains.',
        ])
        ->and($themes->activeSlug())->toBe('aozora');
});

test('a theme accent that is not a plain colour falls back to the default', function (mixed $accent, string $expected) {
    fixtureTheme($this->root, 'tinted', ['slug' => 'tinted', 'accent' => $accent]);
    useExtensionRoot($this->root);

    expect(app(ThemeManager::class)->discover()['tinted']['accent'])->toBe($expected);
})->with([
    'hex' => ['#0064a3', '#0064a3'],
    'oklch' => ['oklch(0.55 0.19 32)', 'oklch(0.55 0.19 32)'],
    'oklch with a percentage' => ['oklch(55% 0.19 32)', 'oklch(55% 0.19 32)'],
    'a name' => ['red', '#2f6df6'],
    'short hex' => ['#fff', '#2f6df6'],
    'not hex' => ['#12345g', '#2f6df6'],
    'a style break-out' => ['#000; } </style><script>alert(1)</script>', '#2f6df6'],
    'oklch with more CSS' => ['oklch(0.5 0.1 30); background: url(x)', '#2f6df6'],
    'not text' => [['#0064a3'], '#2f6df6'],
    'missing' => [null, '#2f6df6'],
]);

test('a manifest that is not a JSON object, or a plugin without class and entry, is not loaded', function () {
    File::ensureDirectoryExists($this->root.'/plugins/garbled');
    File::put($this->root.'/plugins/garbled/plugin.json', '{"slug": ');
    fixturePlugin($this->root, 'margin-note', 'classless', ['slug' => 'classless', 'class' => null]);
    File::ensureDirectoryExists($this->root.'/themes/listed');
    File::put($this->root.'/themes/listed/theme.json', '["aozora"]');
    File::ensureDirectoryExists($this->root.'/plugins/no-manifest');
    useExtensionRoot($this->root);

    expect(rejectedReasons(app(PluginManager::class)->rejected()))->toBe([
        'classless' => 'Its plugin.json needs a "class" and an "entry" file.',
        'garbled' => 'Its plugin.json is not a valid JSON object.',
    ])
        ->and(rejectedReasons(app(ThemeManager::class)->rejected()))->toBe([
            'listed' => 'Its theme.json is not a valid JSON object.',
        ]);
});

test('the Plugins and Themes screens list what was not loaded and why', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');
    fixturePlugin($this->root, 'margin-note', 'margin-note');
    fixturePlugin($this->root, 'margin-note', 'Shouty', ['slug' => 'Shouty']);
    fixtureTheme($this->root, 'aozora', ['slug' => 'aozora']);
    fixtureTheme($this->root, 'bad-slug', ['slug' => 'Bad_Slug']);
    useExtensionRoot($this->root);

    Livewire::actingAs($admin)->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSeeHtml('data-testid="plugins-not-loaded"')
        ->assertSee('plugins/Shouty')
        ->assertSee('The slug "Shouty" is not allowed.')
        ->assertSee('Margin Note Fixture');

    Livewire::actingAs($admin)->test(Extensions::class, ['tab' => 'themes'])
        ->assertSeeHtml('data-testid="themes-not-loaded"')
        ->assertSee('themes/bad-slug')
        ->assertSee('The slug "Bad_Slug" is not allowed.');
});

test('without rejected folders there is no Not loaded list', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Administrator');

    Livewire::actingAs($admin)->test(Extensions::class, ['tab' => 'plugins'])
        ->assertDontSeeHtml('data-testid="plugins-not-loaded"');
    Livewire::actingAs($admin)->test(Extensions::class, ['tab' => 'themes'])
        ->assertDontSeeHtml('data-testid="themes-not-loaded"');
});

test('the bundled plugins and themes load exactly as before', function () {
    $plugins = app(PluginManager::class);
    $themes = app(ThemeManager::class);

    expect(array_keys($plugins->discover()))->toBe(['hello-koma', 'members-only'])
        ->and($plugins->rejected())->toBe([])
        ->and(array_map(fn (array $theme) => $theme['accent'], $themes->discover()))->toBe([
            'aozora' => '#0064a3',
            'kasai' => 'oklch(0.55 0.19 32)',
            'sumi' => 'oklch(0.72 0.17 55)',
            'tankobon' => 'oklch(0.55 0.19 25)',
        ])
        ->and($themes->rejected())->toBe([])
        ->and($plugins->discover()['members-only']['entry_path'])
        ->toBe(realpath(base_path('plugins/members-only/members-only.php')));
});
