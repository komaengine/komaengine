<?php

use App\Engine\Extensions\ExtensionDirectory;
use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Livewire\Admin\Updates;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\SignedDirectory;

/*
 * C8: the Updates page lists newer directory versions of the plugins and
 * themes installed from the directory, and Check again fetches the
 * directory with the manifest. Opening the page makes no request.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->root = storage_path('framework/testing/updates-extensions-'.str()->uuid());
    foreach (['bundled/plugins', 'installed/plugins', 'installed/themes'] as $folder) {
        File::ensureDirectoryExists($this->root.'/'.$folder);
    }
    config([
        'koma.paths.plugins' => $this->root.'/bundled/plugins',
        'koma.paths.themes' => base_path('themes'),
        'koma.paths.installed_plugins' => $this->root.'/installed/plugins',
        'koma.paths.installed_themes' => $this->root.'/installed/themes',
        'koma.extensions.installs' => true,
        // Only the directory: the update feed is not part of these tests.
        'koma.updates.allowed' => false,
    ]);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(ThemeManager::class);
    $this->directory = new SignedDirectory($this->root.'/zips');
});

afterEach(function () {
    File::deleteDirectory($this->root);
    File::deleteDirectory(storage_path('app/extension-staging'));
});

function publishReadingNote(object $test, string $version): void
{
    $zip = $test->directory->zip('plugin', 'reading-note', $version);
    $test->directory->publish([['type' => 'plugin', 'slug' => 'reading-note', 'version' => $version, 'zip' => $zip]]);
}

test('without plugins or themes from the directory there is no section and no directory request', function () {
    Http::preventStrayRequests();
    Http::fake();

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertDontSeeHtml('data-testid="extension-updates"')
        ->assertDontSeeHtml('wire:click="checkNow"');

    Http::assertNothingSent();
});

test('a newer version of an installed plugin is listed with a link to Plugins after Check again', function () {
    publishReadingNote($this, '1.0.0');
    app(ExtensionInstaller::class)->installFromDirectory('plugin', 'reading-note');

    // The install fetched the index; it lists 1.0.0.
    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSeeHtml('data-testid="extension-updates"')
        ->assertSee('Your plugins and themes are up to date.');

    publishReadingNote($this, '1.1.0');
    expect(app(ExtensionDirectory::class)->cached())->toBeNull();

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSee('Not checked in the last hour.')
        ->assertSeeHtml('wire:click="checkNow"')
        ->call('checkNow')
        ->assertSee('Plugins and themes are checked.')
        ->assertSeeHtml('data-testid="extension-update"')
        ->assertSee('1.0.0 → 1.1.0')
        ->assertSee('Update on the Plugins page')
        ->assertSeeHtml('href="'.route('admin.plugins').'"');
});

test('a directory that cannot be loaded is said at the top', function () {
    publishReadingNote($this, '1.0.0');
    app(ExtensionInstaller::class)->installFromDirectory('plugin', 'reading-note');
    $this->directory->served[SignedDirectory::INDEX.'.sig'] = json_encode(['key_id' => 'nope', 'signature' => base64_encode(str_repeat('x', 64))]);
    Cache::forget(ExtensionDirectory::CACHE_KEY);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->call('checkNow')
        ->assertSee('The extension directory could not be loaded:')
        ->assertSee('Not checked in the last hour.');
});
