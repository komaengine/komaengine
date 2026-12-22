<?php

use App\Engine\Extensions\ExtensionHistory;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Livewire\Admin\Extensions;
use App\Livewire\Admin\PluginDirectory;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Support\SignedDirectory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->root = storage_path('framework/testing/plugin-directory-'.str()->uuid());
    foreach (['bundled/plugins', 'bundled/themes', 'installed/plugins', 'installed/themes'] as $folder) {
        File::ensureDirectoryExists($this->root.'/'.$folder);
    }
    File::copyDirectory(base_path('plugins/hello-koma'), $this->root.'/bundled/plugins/hello-koma');
    config([
        'koma.paths.plugins' => $this->root.'/bundled/plugins',
        'koma.paths.themes' => base_path('themes'),
        'koma.paths.installed_plugins' => $this->root.'/installed/plugins',
        'koma.paths.installed_themes' => $this->root.'/installed/themes',
        'koma.extensions.installs' => true,
    ]);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(ThemeManager::class);
    $this->directory = new SignedDirectory($this->root.'/zips');
});

afterEach(function () {
    File::deleteDirectory($this->root);
    File::deleteDirectory(storage_path('app/extension-staging'));
});

function publishNote(object $test, string $version = '1.0.0', array $files = []): string
{
    $zip = $test->directory->zip('plugin', 'reading-note', $version, files: $files);
    $test->directory->publish([['type' => 'plugin', 'slug' => 'reading-note', 'version' => $version, 'zip' => $zip,
        'description' => 'Keeps reading notes beside each chapter.']]);

    return $zip;
}

test('every Plugins screen and action needs the plugin permission', function () {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');

    foreach (['admin.plugins', 'admin.plugins.add', 'admin.plugins.upload'] as $route) {
        $this->actingAs($editor)->get(route($route))->assertForbidden();
        $this->actingAs($this->admin)->get(route($route))->assertOk();
    }

    $this->actingAs($editor)->post(route('admin.plugins.upload.store'))->assertForbidden();
    Livewire::actingAs($editor)->test(PluginDirectory::class, ['tab' => 'add'])->assertForbidden();
});

test('the Installed screen never contacts komaengine.com', function () {
    publishNote($this);
    Http::assertNothingSent();

    $this->actingAs($this->admin)->get(route('admin.plugins'))
        ->assertOk()
        ->assertSee('Check for updates')
        ->assertSee('It sends nothing about this site.');

    Http::assertNothingSent();
});

test('Add new fetches the signed list when opened and searches it', function () {
    publishNote($this);
    $other = $this->directory->zip('plugin', 'series-stats');
    $this->directory->publish([
        ['type' => 'plugin', 'slug' => 'reading-note', 'version' => '1.0.0', 'zip' => $this->directory->zip('plugin', 'reading-note'), 'description' => 'Keeps reading notes beside each chapter.'],
        ['type' => 'plugin', 'slug' => 'series-stats', 'version' => '2.1.0', 'zip' => $other, 'description' => 'Counts views per series.'],
    ]);

    $this->actingAs($this->admin)->get(route('admin.plugins.add'))
        ->assertOk()
        ->assertSee('This page asks komaengine.com for its list of first-party plugins')
        ->assertSee('Reading Note')
        ->assertSee('Series Stats')
        ->assertDontSee('Koma &gt;=', false)
        ->assertDontSee('/ PHP '.PHP_VERSION);
    Http::assertSentCount(2);

    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])
        ->set('search', 'views per')
        ->assertSee('Series Stats')
        ->assertDontSee('Reading Note');
});

test('Add new lists only the plugins this site can run', function () {
    $zip = $this->directory->zip('plugin', 'reading-note');
    $this->directory->publish([
        ['type' => 'plugin', 'slug' => 'reading-note', 'version' => '1.0.0', 'zip' => $zip],
        ['type' => 'plugin', 'slug' => 'far-future', 'version' => '1.0.0', 'zip' => $zip, 'requires' => ['koma' => '99.0.0']],
        ['type' => 'plugin', 'slug' => 'new-php', 'version' => '1.0.0', 'zip' => $zip, 'requires' => ['koma' => '0.1.0', 'php' => '99.0.0']],
    ]);

    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])
        ->assertSeeHtml('data-testid="directory-reading-note"')
        ->assertDontSeeHtml('data-testid="directory-far-future"')
        ->assertDontSeeHtml('data-testid="directory-new-php"')
        ->assertDontSee('Requires Koma Engine 99.0.0 or newer.');

    $this->directory->publish([
        ['type' => 'plugin', 'slug' => 'far-future', 'version' => '1.0.0', 'zip' => $zip, 'requires' => ['koma' => '99.0.0']],
    ]);
    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])
        ->assertDontSeeHtml('data-testid="directory-far-future"')
        ->assertSee('The directory has no plugins for this version of KomaEngine yet.');
});

test('a plugin installs from Add new and can be enabled there', function () {
    publishNote($this);

    $component = Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])
        ->call('install', 'reading-note')
        ->assertSee('Installed reading-note 1.0.0. It stays off until you enable it.')
        ->assertSee('Enable');

    expect(is_file($this->root.'/installed/plugins/reading-note/plugin.json'))->toBeTrue()
        ->and(app(PluginManager::class)->isEnabled('reading-note'))->toBeFalse();

    $component->call('enable', 'reading-note')->assertSee('Plugin enabled. It will boot on the next request.');

    expect(app(PluginManager::class)->isEnabled('reading-note'))->toBeTrue();
    $this->actingAs($this->admin)->get(route('admin.plugins'))
        ->assertSeeHtml('data-testid="plugin-source-reading-note">From the directory<');
});

test('Add new shows bundled, installed, and newer versions for what it lists', function () {
    $zip = $this->directory->zip('plugin', 'hello-koma', '9.0.0');
    $this->directory->publish([['type' => 'plugin', 'slug' => 'hello-koma', 'version' => '9.0.0', 'zip' => $zip]]);

    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])
        ->assertSee('Bundled with KomaEngine')
        ->assertDontSee('Install</span>', false);

    publishNote($this);
    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])->call('install', 'reading-note');
    publishNote($this, '1.2.0');

    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])
        ->assertSee('Version 1.0.0 installed')
        ->assertSee('Update to 1.2.0')
        ->call('updatePlugin', 'reading-note');

    expect(json_decode(File::get($this->root.'/installed/plugins/reading-note/plugin.json'), true)['version'])->toBe('1.2.0');
});

test('an error from the directory shows as one sentence', function () {
    $this->directory->offline();

    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])
        ->assertSee('The extension directory could not be loaded: komaengine.com answered with HTTP 404.')
        ->assertSeeHtml('data-testid="directory-error"');
});

test('Installed offers a newer version only after Check for updates, and updates it', function () {
    publishNote($this);
    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])->call('install', 'reading-note');
    publishNote($this, '1.1.0');

    $installed = Livewire::actingAs($this->admin)->test(Extensions::class, ['tab' => 'plugins'])
        ->assertDontSeeHtml('data-testid="plugin-update-reading-note"')
        ->call('checkForUpdates')
        ->assertSeeHtml('data-testid="plugin-update-reading-note"')
        ->assertSee('Update to 1.1.0')
        ->call('updatePlugin', 'reading-note')
        ->assertSee('Updated reading-note to 1.1.0. The new version runs from the next page you open.');

    expect(json_decode(File::get($this->root.'/installed/plugins/reading-note/plugin.json'), true)['version'])->toBe('1.1.0');
    $installed->assertSee('Update reading-note 1.1.0')->assertSee('Install reading-note 1.0.0');
});

test('Installed deletes a disabled installed plugin and keeps its data', function () {
    publishNote($this);
    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])->call('install', 'reading-note');

    Livewire::actingAs($this->admin)->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSeeHtml('wire:confirm="Delete Reading Note? Its files are removed; its database tables and settings are kept."')
        ->call('deletePlugin', 'reading-note')
        ->assertSee('Deleted reading-note. Its database tables and settings are kept.');

    expect(file_exists($this->root.'/installed/plugins/reading-note'))->toBeFalse();

    Livewire::actingAs($this->admin)->test(Extensions::class, ['tab' => 'plugins'])
        ->call('deletePlugin', 'hello-koma')
        ->assertSeeHtml('role="alert"')
        ->assertSee('hello-koma is bundled with KomaEngine and cannot be deleted.');
});

test('Run database update runs an enabled plugin\'s pending migrations', function () {
    $migration = "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Support\\Facades\\Schema;\n"
        ."return new class extends Migration { public function up(): void { Schema::create('plugin_reading_note_items', fn (\$t) => \$t->id()); } };\n";
    publishNote($this);
    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])->call('install', 'reading-note');
    app(PluginManager::class)->enable('reading-note');
    publishNote($this, '1.1.0', ['database/migrations/2026_11_24_000000_create_plugin_reading_note_items_table.php' => $migration]);
    Livewire::actingAs($this->admin)->test(PluginDirectory::class, ['tab' => 'add'])->call('updatePlugin', 'reading-note');
    app()->forgetInstance(PluginManager::class);

    Livewire::actingAs($this->admin)->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSee('Database update pending')
        ->assertSee('Run database update')
        ->call('runDatabaseUpdate', 'reading-note')
        ->assertSee('Database update finished.');

    expect(Schema::hasTable('plugin_reading_note_items'))->toBeTrue();
    $this->actingAs($this->admin)->get(route('admin.plugins'))->assertDontSee('Database update pending');
});

test('an upload installs and says whether it is verified', function (bool $listed, string $label, string $result) {
    $zip = publishNote($this);
    $file = $listed ? $zip : $this->directory->zip('plugin', 'reading-note', '1.0.0', files: ['notes.txt' => 'changed']);

    $this->actingAs($this->admin)
        ->post(route('admin.plugins.upload.store'), ['package' => new UploadedFile($file, 'reading-note.zip', 'application/zip', null, true)])
        ->assertRedirect(route('admin.plugins.upload'));

    $this->actingAs($this->admin)->get(route('admin.plugins.upload'))
        ->assertSee('Installed Reading Note 1.0.0')
        ->assertSee($result);
    $this->actingAs($this->admin)->get(route('admin.plugins'))
        ->assertSeeHtml('data-testid="plugin-source-reading-note">'.$label.'<');
})->with([
    'a directory package' => [true, 'Uploaded — verified', 'Verified: this file is the package the KomaEngine directory signed.'],
    'another file' => [false, 'Uploaded — not verified', 'Uploaded — not verified: KomaEngine could not match this file'],
]);

test('Upload shows the warning and refuses what X1 refuses, in one sentence', function () {
    $this->actingAs($this->admin)->get(route('admin.plugins.upload'))
        ->assertSee('Plugins run code with full access to your site. Install only plugins you trust.');

    $theme = $this->directory->zip('theme', 'paper-moon');
    $this->actingAs($this->admin)->from(route('admin.plugins.upload'))
        ->post(route('admin.plugins.upload.store'), ['package' => new UploadedFile($theme, 'paper-moon.zip', 'application/zip', null, true)])
        ->assertRedirect(route('admin.plugins.upload'))
        ->assertSessionHasErrors(['package' => 'This package is a theme, not a plugin.']);

    $text = $this->root.'/notes.txt';
    File::put($text, 'not a zip');
    $this->actingAs($this->admin)->from(route('admin.plugins.upload'))
        ->post(route('admin.plugins.upload.store'), ['package' => new UploadedFile($text, 'notes.txt', 'text/plain', null, true)])
        ->assertSessionHasErrors(['package' => 'Choose a .zip file.']);
});

test('with installs turned off the screens hide Add new, Upload, Update, and Delete and say why', function () {
    config(['koma.extensions.installs' => false]);
    $this->directory->publish([]);

    $this->actingAs($this->admin)->get(route('admin.plugins'))
        ->assertOk()
        ->assertSeeHtml('data-testid="installs-off"')
        ->assertDontSee('Check for updates')
        ->assertDontSee(route('admin.plugins.add'), false)
        ->assertSee('Enable');
    $this->actingAs($this->admin)->get(route('admin.plugins.add'))
        ->assertOk()
        ->assertSee('KOMA_EXTENSION_INSTALLS=false')
        ->assertDontSee('This page asks komaengine.com');
    $this->actingAs($this->admin)->from(route('admin.plugins.upload'))
        ->post(route('admin.plugins.upload.store'), ['package' => new UploadedFile(publishNote($this), 'n.zip', 'application/zip', null, true)])
        ->assertSessionHas('error');

    Http::assertNothingSent();
});

test('the Plugins menu has Installed, Add new, Upload, and Hooks', function () {
    $this->actingAs($this->admin)->get(route('admin.plugins'))
        ->assertSeeInOrder(['Installed', 'Add new', 'Upload', 'Hooks']);
    expect(app(ExtensionHistory::class)->all())->toBe([]);
});
