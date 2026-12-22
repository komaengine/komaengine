<?php

use App\Engine\Extensions\DirectoryPreviews;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Livewire\Admin\Extensions;
use App\Livewire\Admin\ThemeDirectory;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\SignedDirectory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->root = storage_path('framework/testing/theme-directory-'.str()->uuid());
    foreach (['installed/plugins', 'installed/themes'] as $folder) {
        File::ensureDirectoryExists($this->root.'/'.$folder);
    }
    config([
        'koma.paths.plugins' => base_path('plugins'),
        'koma.paths.themes' => base_path('themes'),
        'koma.paths.installed_plugins' => $this->root.'/installed/plugins',
        'koma.paths.installed_themes' => $this->root.'/installed/themes',
        'koma.extensions.installs' => true,
    ]);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(ThemeManager::class);
    File::deleteDirectory(storage_path('app/extension-previews'));
    $this->directory = new SignedDirectory($this->root.'/zips');
});

afterEach(function () {
    File::deleteDirectory($this->root);
    File::deleteDirectory(storage_path('app/extension-staging'));
    File::deleteDirectory(storage_path('app/extension-previews'));
});

function themeZip(object $test, string $version = '1.0.0'): string
{
    return $test->directory->zip('theme', 'paper-moon', $version, manifest: ['accent' => '#335577'],
        files: ['views/home.blade.php' => '<main>Paper Moon home</main>', 'assets/theme.css' => 'body { color: #335577; }']);
}

function publishPaperMoon(object $test, string $version = '1.0.0', array $extra = []): void
{
    $test->directory->publish([['type' => 'theme', 'slug' => 'paper-moon', 'version' => $version,
        'zip' => themeZip($test, $version), 'description' => 'A quiet, paper-white reading theme.'] + $extra]);
}

test('every Themes screen and action needs the theme permission', function () {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');

    foreach (['admin.themes', 'admin.themes.add', 'admin.themes.upload'] as $route) {
        $this->actingAs($editor)->get(route($route))->assertForbidden();
        $this->actingAs($this->admin)->get(route($route))->assertOk();
    }

    $this->actingAs($editor)->post(route('admin.themes.upload.store'))->assertForbidden();
    $this->actingAs($editor)->post(route('admin.themes.live-preview', ['theme' => 'kasai']))->assertForbidden();
    $this->actingAs($editor)->get(route('admin.themes.directory-preview', ['sha256' => str_repeat('a', 64)]))->assertForbidden();
    Livewire::actingAs($editor)->test(ThemeDirectory::class, ['tab' => 'add'])->assertForbidden();
});

test('the Installed screen never contacts komaengine.com', function () {
    publishPaperMoon($this, extra: ['preview' => SignedDirectory::png()]);

    $this->actingAs($this->admin)->get(route('admin.themes'))
        ->assertOk()
        ->assertSee('Check for updates')
        ->assertSeeInOrder(['Installed', 'Add new', 'Upload']);

    Http::assertNothingSent();
});

test('Add new shows a server-fetched preview, installs the theme, and activates it', function () {
    $png = SignedDirectory::png();
    publishPaperMoon($this, extra: ['preview' => $png]);

    $component = Livewire::actingAs($this->admin)->test(ThemeDirectory::class, ['tab' => 'add'])
        ->assertSee('preview images are fetched and checked by your server, not your browser')
        ->assertSee('Paper Moon')
        ->assertSee(route('admin.themes.directory-preview', ['sha256' => hash('sha256', $png)], false), false)
        ->assertDontSee('komaengine.com/downloads', false)
        ->call('install', 'paper-moon')
        ->assertSee('Installed paper-moon 1.0.0. Your site keeps its current theme until you activate this one.')
        ->assertSee('Activate');

    expect(app(ThemeManager::class)->activeSlug())->toBe('aozora');
    $component->call('activate', 'paper-moon')->assertSee('Theme activated.');
    expect(app(ThemeManager::class)->activeSlug())->toBe('paper-moon');

    $this->actingAs($this->admin)->get(route('admin.themes.directory-preview', ['sha256' => hash('sha256', $png)]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'max-age=3600, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($this->admin)->get(route('admin.themes'))
        ->assertSeeHtml('data-testid="theme-source-paper-moon">From the directory<');
});

test('Add new lists only the themes this site can run, without requirement chips', function () {
    $this->directory->publish([
        ['type' => 'theme', 'slug' => 'paper-moon', 'version' => '1.0.0', 'zip' => themeZip($this)],
        ['type' => 'theme', 'slug' => 'far-future', 'version' => '1.0.0', 'zip' => themeZip($this), 'requires' => ['koma' => '99.0.0']],
        ['type' => 'theme', 'slug' => 'new-php', 'version' => '1.0.0', 'zip' => themeZip($this), 'requires' => ['koma' => '0.1.0', 'php' => '99.0.0']],
    ]);

    Livewire::actingAs($this->admin)->test(ThemeDirectory::class, ['tab' => 'add'])
        ->assertSeeHtml('data-testid="directory-paper-moon"')
        ->assertDontSeeHtml('data-testid="directory-far-future"')
        ->assertDontSeeHtml('data-testid="directory-new-php"')
        ->assertDontSee('Requires Koma Engine 99.0.0 or newer.')
        ->assertDontSee('Koma &gt;=', false)
        ->assertDontSee('/ PHP '.PHP_VERSION);

    $this->directory->publish([
        ['type' => 'theme', 'slug' => 'far-future', 'version' => '1.0.0', 'zip' => themeZip($this), 'requires' => ['koma' => '99.0.0']],
    ]);
    Livewire::actingAs($this->admin)->test(ThemeDirectory::class, ['tab' => 'add'])
        ->assertDontSeeHtml('data-testid="directory-far-future"')
        ->assertSee('The directory has no themes for this version of KomaEngine yet.');
});

test('a preview that fails a check is not kept and the card falls back to artwork', function (Closure $preview) {
    [$bytes, $extra] = $preview();
    publishPaperMoon($this, extra: ['preview' => $bytes] + $extra);

    Livewire::actingAs($this->admin)->test(ThemeDirectory::class, ['tab' => 'add'])
        ->assertSee('Paper Moon')
        ->assertSee('Preview unavailable for Paper Moon')
        ->assertDontSee('/admin/themes/directory-previews/', false);

    expect(glob(storage_path('app/extension-previews/*')) ?: [])->toBe([]);
})->with([
    'a SHA-256 mismatch' => fn () => [SignedDirectory::png(), ['preview_sha256' => str_repeat('0', 64)]],
    'over 512 KB' => fn () => [str_repeat('x', DirectoryPreviews::MAX_BYTES + 1), []],
    'not an image' => fn () => ['plain text, not a picture', []],
    'an SVG named .png' => fn () => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', []],
    'too large an image' => fn () => [SignedDirectory::png(DirectoryPreviews::MAX_SIDE + 1, 10), []],
]);

test('an SVG preview is not accepted from the index at all', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"></svg>';
    $this->directory->publish([['type' => 'theme', 'slug' => 'paper-moon', 'version' => '1.0.0', 'zip' => themeZip($this),
        'preview' => $svg, 'preview_name' => 'paper-moon-1.0.0-preview.svg']]);

    $entries = app(App\Engine\Extensions\ExtensionDirectory::class)->index();

    expect($entries[0])->not->toHaveKey('preview_url');
});

test('a stored preview is served from the cache without another request', function () {
    $png = SignedDirectory::png();
    publishPaperMoon($this, extra: ['preview' => $png]);
    $previews = app(DirectoryPreviews::class);
    $entry = app(App\Engine\Extensions\ExtensionDirectory::class)->index()[0];

    $first = $previews->pathFor($entry);
    Http::assertSentCount(3);
    $second = $previews->pathFor($entry);

    expect($first)->toBe($second)
        ->and($first)->toBe(storage_path('app/extension-previews/'.hash('sha256', $png).'.png'));
    Http::assertSentCount(3);
});

test('Installed updates, live-previews, and deletes an installed theme, never the active one', function () {
    publishPaperMoon($this);
    Livewire::actingAs($this->admin)->test(ThemeDirectory::class, ['tab' => 'add'])->call('install', 'paper-moon');
    publishPaperMoon($this, '1.1.0');

    Livewire::actingAs($this->admin)->test(Extensions::class, ['tab' => 'themes'])
        ->call('checkForUpdates')
        ->assertSee('Update to 1.1.0')
        ->call('updateTheme', 'paper-moon')
        ->assertSee('Updated paper-moon to 1.1.0.')
        ->assertSee('Update paper-moon 1.1.0');

    $this->actingAs($this->admin)->post(route('admin.themes.live-preview', ['theme' => 'paper-moon']))->assertRedirect('/');
    $this->actingAs($this->admin)->get(route('admin.themes'))
        ->assertSeeHtml('data-testid="live-preview-banner"')
        ->assertSee('You are previewing');
    expect(app(ThemeManager::class)->activeSlug())->toBe('aozora');
    $this->actingAs($this->admin)->post(route('admin.themes.live-preview.stop'))->assertRedirect(route('admin.themes'));
    $this->actingAs($this->admin)->get(route('admin.themes'))->assertDontSeeHtml('data-testid="live-preview-banner"');

    app(ThemeManager::class)->activate('paper-moon');
    Livewire::actingAs($this->admin)->test(Extensions::class, ['tab' => 'themes'])
        ->call('deleteTheme', 'paper-moon')
        ->assertSee('paper-moon is the active theme; activate another theme before deleting it.');

    app(ThemeManager::class)->activate('aozora');
    Livewire::actingAs($this->admin)->test(Extensions::class, ['tab' => 'themes'])
        ->assertSeeHtml('wire:confirm="Delete Paper Moon? Its files are removed."')
        ->call('deleteTheme', 'paper-moon')
        ->assertSee('Deleted paper-moon.');
    expect(file_exists($this->root.'/installed/themes/paper-moon'))->toBeFalse();
});

test('a live preview renders the theme for that administrator only', function () {
    publishPaperMoon($this);
    Livewire::actingAs($this->admin)->test(ThemeDirectory::class, ['tab' => 'add'])->call('install', 'paper-moon');
    $this->actingAs($this->admin)->post(route('admin.themes.live-preview', ['theme' => 'paper-moon']));

    $this->actingAs($this->admin)->get('/')->assertSee('Paper Moon home');
    $asset = app(ThemeManager::class)->asset('theme.css');
    expect($asset)->toContain('theme=paper-moon');

    auth()->logout();
    $this->flushSession();
    $this->get('/')->assertDontSee('Paper Moon home');
    expect(app(ThemeManager::class)->activeSlug())->toBe('aozora');
});

test('a theme uploads and says whether it is verified', function () {
    publishPaperMoon($this);
    $zip = $this->directory->zip('theme', 'night-shade');

    $this->actingAs($this->admin)
        ->post(route('admin.themes.upload.store'), ['package' => new UploadedFile($zip, 'night-shade.zip', 'application/zip', null, true)])
        ->assertRedirect(route('admin.themes.upload'));

    $this->actingAs($this->admin)->get(route('admin.themes.upload'))
        ->assertSee('Themes run code with full access to your site. Install only themes you trust.')
        ->assertSee('Installed Night Shade 1.0.0')
        ->assertSee('Uploaded — not verified');

    $plugin = $this->directory->zip('plugin', 'reading-note');
    $this->actingAs($this->admin)->from(route('admin.themes.upload'))
        ->post(route('admin.themes.upload.store'), ['package' => new UploadedFile($plugin, 'reading-note.zip', 'application/zip', null, true)])
        ->assertSessionHasErrors(['package' => 'This package is a plugin, not a theme.']);
});

test('with installs turned off Themes hides Add new, Upload, Update, and Delete and says why', function () {
    config(['koma.extensions.installs' => false]);

    $this->actingAs($this->admin)->get(route('admin.themes'))
        ->assertOk()
        ->assertSeeHtml('data-testid="installs-off"')
        ->assertDontSee('Check for updates')
        ->assertDontSee(route('admin.themes.add'), false)
        ->assertSee('Activate');
    $this->actingAs($this->admin)->get(route('admin.themes.add'))
        ->assertOk()
        ->assertSee('KOMA_EXTENSION_INSTALLS=false');

    Http::assertNothingSent();
});
