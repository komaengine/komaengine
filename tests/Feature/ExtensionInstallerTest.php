<?php

use App\Engine\Extensions\ExtensionDirectory;
use App\Engine\Extensions\ExtensionHistory;
use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Engine\Trust\RemoteFetcher;
use App\Engine\Trust\TrustedKeys;
use App\Support\Zip\SafeZipExtractor;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

const XI_INDEX = 'https://komaengine.com/directory/index.json';
const XI_DOWNLOADS = 'https://komaengine.com/downloads/';

beforeEach(function () {
    $this->root = storage_path('framework/testing/installer-'.str()->uuid());
    foreach (['bundled/plugins', 'bundled/themes', 'installed/plugins', 'installed/themes', 'files'] as $folder) {
        File::ensureDirectoryExists($this->root.'/'.$folder);
    }
    $pair = sodium_crypto_sign_keypair();
    $this->secret = sodium_crypto_sign_secretkey($pair);
    $public = sodium_crypto_sign_publickey($pair);
    $this->keyId = TrustedKeys::idFor($public);
    config([
        'koma.paths.plugins' => $this->root.'/bundled/plugins',
        'koma.paths.themes' => $this->root.'/bundled/themes',
        'koma.paths.installed_plugins' => $this->root.'/installed/plugins',
        'koma.paths.installed_themes' => $this->root.'/installed/themes',
        'koma.trust.keys' => [$this->keyId => base64_encode($public)],
        'koma.trust.test_keys' => null,
        'koma.trust.hosts' => ['https://komaengine.com/'],
        'koma.extensions.installs' => true,
        'koma.extensions.directory_url' => XI_INDEX,
    ]);
    foreach ([PluginManager::class, ThemeManager::class] as $manager) {
        app()->forgetInstance($manager);
    }
    // Aozora is the bundled theme a site always falls back to.
    File::ensureDirectoryExists($this->root.'/bundled/themes/aozora');
    File::put($this->root.'/bundled/themes/aozora/theme.json', json_encode(['slug' => 'aozora', 'name' => 'Aozora', 'version' => '1.0.0']));
    $this->served = [];
    $this->serial = 0;
    Http::preventStrayRequests();
    Http::fake(fn (Request $request) => array_key_exists($request->url(), $this->served)
        ? Http::response($this->served[$request->url()])
        : Http::response('missing', 404));
    File::deleteDirectory(storage_path('app/extension-staging'));
});

afterEach(function () {
    File::deleteDirectory($this->root);
    File::deleteDirectory(storage_path('app/extension-staging'));
    unset($GLOBALS['xi_loaded']);
});

/**
 * A package ZIP. $files maps names under the root folder to contents;
 * plugin.json and the entry file are written unless $files sets them.
 */
function xiZip(string $path, string $type, string $slug, string $version = '1.0.0', array $manifest = [], array $files = [], ?string $root = null): string
{
    $root ??= $slug;
    $manifest += ['name' => ucfirst($slug), 'slug' => $slug, 'version' => $version, 'requires' => ['koma' => '0.1.0']];
    if ($type === 'plugin') {
        $manifest += ['class' => 'XiFixturePlugin', 'entry' => 'plugin.php'];
        $files += ['plugin.php' => "<?php\n\$GLOBALS['xi_loaded'] = true;\n"];
    }
    $files += ["{$type}.json" => json_encode($manifest)];
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $contents) {
        $zip->addFromString(str_starts_with($name, '/') ? ltrim($name, '/') : "{$root}/{$name}", $contents);
    }
    $zip->close();

    return $path;
}

/** Serve a package and list it in a freshly signed index. */
function xiPublish(object $test, array $packages, array $index = [], bool $forgetCached = true): void
{
    $entries = [];
    foreach ($packages as $package) {
        $bytes = File::get($package['zip']);
        $url = XI_DOWNLOADS."{$package['slug']}-{$package['version']}.zip";
        $test->served[$url] = $package['serve'] ?? $bytes;
        $entries[] = [
            'type' => $package['type'], 'slug' => $package['slug'], 'name' => ucfirst($package['slug']),
            'version' => $package['version'], 'description' => '', 'author' => 'KomaEngine',
            'requires' => ['koma' => $package['koma'] ?? '0.1.0'], 'zip_url' => $url,
            'sha256' => $package['sha256'] ?? hash('sha256', $bytes), 'bytes' => strlen($bytes),
            'homepage' => 'https://komaengine.com/',
        ];
    }
    $now = CarbonImmutable::now('UTC');
    $body = json_encode($index + [
        'schema' => 'koma-directory-v1', 'serial' => ++$test->serial,
        'generated_at' => $now->subHour()->format('Y-m-d\TH:i:s\Z'),
        'expires_at' => $now->addDays(29)->format('Y-m-d\TH:i:s\Z'),
        'packages' => $entries,
    ]);
    $test->served[XI_INDEX] = $body;
    $test->served[XI_INDEX.'.sig'] = json_encode([
        'key_id' => $test->keyId,
        'signature' => base64_encode(sodium_crypto_sign_detached($body, $test->secret)),
    ]);
    if ($forgetCached) {
        Cache::forget(ExtensionDirectory::CACHE_KEY);
    }
}

function xiInstaller(): ExtensionInstaller
{
    return app(ExtensionInstaller::class);
}

/** Staging workspaces left behind (the kept previous copies do not count). */
function xiLeftovers(): array
{
    return array_values(array_diff(scandir(storage_path('app/extension-staging')) ?: [], ['.', '..', 'previous']));
}

function xiPluginVersion(object $test, string $slug): ?string
{
    $file = $test->root."/installed/plugins/{$slug}/plugin.json";

    return is_file($file) ? json_decode(File::get($file), true)['version'] : null;
}

test('a plugin installs from the directory into the installed root, unverified code never loaded', function () {
    $zip = xiZip($this->root.'/files/note.zip', 'plugin', 'note');
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => $zip]]);

    $package = xiInstaller()->installFromDirectory('plugin', 'note');

    expect($package->verified)->toBeTrue()
        ->and($package->source)->toBe('directory')
        ->and($package->sha256)->toBe(hash_file('sha256', $zip))
        ->and(xiPluginVersion($this, 'note'))->toBe('1.0.0')
        ->and(app(PluginManager::class)->discover()['note']['source'])->toBe('installed')
        ->and(app(PluginManager::class)->isEnabled('note'))->toBeFalse()
        ->and($GLOBALS['xi_loaded'] ?? false)->toBeFalse()
        ->and(xiLeftovers())->toBe([])
        ->and(app(ExtensionHistory::class)->all()[0])->toMatchArray([
            'action' => 'install', 'type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0',
            'source' => 'directory', 'verified' => true, 'user_id' => null,
        ]);
});

test('a package is refused, and staging cleaned, when it fails a check', function (Closure $arrange, string $message) {
    [$type, $slug] = $arrange($this);

    expect(fn () => xiInstaller()->installFromDirectory($type, $slug))
        ->toThrow(ExtensionOperationException::class, $message)
        ->and(scandir($this->root.'/installed/plugins'))->toBe(['.', '..'])
        ->and(scandir($this->root.'/installed/themes'))->toBe(['.', '..'])
        ->and(xiLeftovers())->toBe([])
        ->and(app(ExtensionHistory::class)->all())->toBe([]);
})->with([
    'a SHA-256 that does not match' => [function ($test) {
        $zip = xiZip($test->root.'/files/note.zip', 'plugin', 'note');
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => $zip, 'sha256' => str_repeat('0', 64)]]);

        return ['plugin', 'note'];
    }, 'does not match its expected SHA-256'],
    'a package changed after signing' => [function ($test) {
        $zip = xiZip($test->root.'/files/note.zip', 'plugin', 'note');
        $bytes = File::get($zip);
        $bytes[40] = chr(ord($bytes[40]) ^ 1);
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => $zip, 'serve' => $bytes]]);

        return ['plugin', 'note'];
    }, 'does not match its expected SHA-256'],
    'a bad signature' => [function ($test) {
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($test->root.'/files/note.zip', 'plugin', 'note')]]);
        $test->served[XI_INDEX] .= ' ';

        return ['plugin', 'note'];
    }, 'does not match its signature'],
    'an expired index' => [function ($test) {
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($test->root.'/files/note.zip', 'plugin', 'note')]], [
            'generated_at' => CarbonImmutable::now('UTC')->subDays(40)->format('Y-m-d\TH:i:s\Z'),
            'expires_at' => CarbonImmutable::now('UTC')->subDay()->format('Y-m-d\TH:i:s\Z'),
        ]);

        return ['plugin', 'note'];
    }, 'expired at'],
    'a root folder named otherwise' => [function ($test) {
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($test->root.'/files/note.zip', 'plugin', 'note', root: 'notes')]]);

        return ['plugin', 'note'];
    }, 'folder is notes'],
    'two root folders' => [function ($test) {
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($test->root.'/files/note.zip', 'plugin', 'note', files: ['/extra/readme.txt' => 'x'])]]);

        return ['plugin', 'note'];
    }, 'exactly one top-level folder'],
    'a theme requested as a plugin' => [function ($test) {
        xiPublish($test, [['type' => 'plugin', 'slug' => 'paper', 'version' => '1.0.0', 'zip' => xiZip($test->root.'/files/paper.zip', 'theme', 'paper')]]);

        return ['plugin', 'paper'];
    }, 'This package is a theme, not a plugin.'],
    'a newer KomaEngine required' => [function ($test) {
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'koma' => '99.0.0',
            'zip' => xiZip($test->root.'/files/note.zip', 'plugin', 'note', manifest: ['requires' => ['koma' => '99.0.0']])]]);

        return ['plugin', 'note'];
    }, 'Requires Koma Engine 99.0.0 or newer.'],
    'a bundled slug' => [function ($test) {
        File::copyDirectory(base_path('tests/Fixtures/plugins/margin-note'), $test->root.'/bundled/plugins/margin-note');
        xiPublish($test, [['type' => 'plugin', 'slug' => 'margin-note', 'version' => '1.0.0', 'zip' => xiZip($test->root.'/files/m.zip', 'plugin', 'margin-note')]]);

        return ['plugin', 'margin-note'];
    }, 'is bundled with KomaEngine'],
    'an entry outside the plugin' => [function ($test) {
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0',
            'zip' => xiZip($test->root.'/files/note.zip', 'plugin', 'note', manifest: ['entry' => '../escape.php'])]]);

        return ['plugin', 'note'];
    }, "is not a file inside the plugin's folder"],
    'a version that disagrees with the index' => [function ($test) {
        xiPublish($test, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.1', 'zip' => xiZip($test->root.'/files/note.zip', 'plugin', 'note', '1.0.0')]]);

        return ['plugin', 'note'];
    }, 'the directory lists 1.0.1'],
    'a slug the index lacks' => [function ($test) {
        xiPublish($test, []);

        return ['plugin', 'note'];
    }, 'has no plugin note'],
]);

test('an installed slug cannot be installed again', function () {
    $zip = xiZip($this->root.'/files/note.zip', 'plugin', 'note');
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => $zip]]);
    xiInstaller()->installFromDirectory('plugin', 'note');

    expect(fn () => xiInstaller()->installFromDirectory('plugin', 'note'))
        ->toThrow(ExtensionOperationException::class, 'already installed; update it instead')
        ->and(fn () => xiInstaller()->installFromUpload('plugin', $zip))
        ->toThrow(ExtensionOperationException::class, 'already installed');
});

test('an update replaces the installed copy and keeps exactly one previous copy', function () {
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($this->root.'/files/a.zip', 'plugin', 'note', '1.0.0')]]);
    xiInstaller()->installFromDirectory('plugin', 'note');
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.1.0', 'zip' => xiZip($this->root.'/files/b.zip', 'plugin', 'note', '1.1.0')]]);

    xiInstaller()->update('plugin', 'note');
    $first = glob(storage_path('app/extension-staging/previous/plugin-note-*'));
    $this->travel(2)->seconds();
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.2.0', 'zip' => xiZip($this->root.'/files/c.zip', 'plugin', 'note', '1.2.0')]]);
    $package = xiInstaller()->update('plugin', 'note');
    $previous = glob(storage_path('app/extension-staging/previous/plugin-note-*'));

    expect($package->version)->toBe('1.2.0')
        ->and(xiPluginVersion($this, 'note'))->toBe('1.2.0')
        ->and($first)->toHaveCount(1)
        ->and(basename($first[0]))->toStartWith('plugin-note-1.0.0-')
        ->and($previous)->toHaveCount(1)
        ->and(basename($previous[0]))->toStartWith('plugin-note-1.1.0-')
        ->and(json_decode(File::get($previous[0].'/plugin.json'), true)['version'])->toBe('1.1.0')
        ->and(xiLeftovers())->toBe([])
        ->and(collect(app(ExtensionHistory::class)->all())->pluck('action')->all())->toBe(['update', 'update', 'install']);
});

test('an update never enables, migrates, or loads the new code in the same process', function () {
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($this->root.'/files/a.zip', 'plugin', 'note', '1.0.0')]]);
    xiInstaller()->installFromDirectory('plugin', 'note');
    $migration = "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Support\\Facades\\Schema;\n"
        ."return new class extends Migration { public function up(): void { Schema::create('plugin_note_items', fn (\$t) => \$t->id()); } };\n";
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '2.0.0', 'zip' => xiZip($this->root.'/files/b.zip', 'plugin', 'note', '2.0.0',
        files: ['database/migrations/2026_11_24_000000_create_plugin_note_items_table.php' => $migration])]]);

    xiInstaller()->update('plugin', 'note');

    expect(xiPluginVersion($this, 'note'))->toBe('2.0.0')
        ->and(Schema::hasTable('plugin_note_items'))->toBeFalse()
        ->and(app(PluginManager::class)->isEnabled('note'))->toBeFalse()
        ->and($GLOBALS['xi_loaded'] ?? false)->toBeFalse();
});

test('an update that fails while swapping puts the previous copy back', function () {
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($this->root.'/files/a.zip', 'plugin', 'note', '1.0.0')]]);
    xiInstaller()->installFromDirectory('plugin', 'note');
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.1.0', 'zip' => xiZip($this->root.'/files/b.zip', 'plugin', 'note', '1.1.0')]]);
    // Fail the second move of the swap: the new copy into place.
    $installer = new class(app(ExtensionDirectory::class), app(RemoteFetcher::class), app(SafeZipExtractor::class), app(PluginManager::class), app(ThemeManager::class), app(ExtensionHistory::class)) extends ExtensionInstaller
    {
        public int $moves = 0;

        protected function move(string $from, string $to): void
        {
            if (++$this->moves === 2) {
                throw new ExtensionOperationException('Simulated full disk.');
            }

            parent::move($from, $to);
        }
    };

    expect(fn () => $installer->update('plugin', 'note'))->toThrow(ExtensionOperationException::class, 'Simulated full disk.')
        ->and(xiPluginVersion($this, 'note'))->toBe('1.0.0')
        ->and(glob(storage_path('app/extension-staging/previous/plugin-note-*')))->toBe([])
        ->and(xiLeftovers())->toBe([])
        ->and(collect(app(ExtensionHistory::class)->all())->pluck('action')->all())->toBe(['install']);
});

test('an update to the same or a lower version is refused', function (string $offered) {
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.1.0', 'zip' => xiZip($this->root.'/files/a.zip', 'plugin', 'note', '1.1.0')]]);
    xiInstaller()->installFromDirectory('plugin', 'note');
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => $offered, 'zip' => xiZip($this->root.'/files/b.zip', 'plugin', 'note', $offered)]]);

    expect(fn () => xiInstaller()->update('plugin', 'note'))->toThrow(ExtensionOperationException::class, 'is not newer than the installed 1.1.0')
        ->and(xiPluginVersion($this, 'note'))->toBe('1.1.0');
})->with(['same' => ['1.1.0'], 'lower' => ['1.0.9']]);

test('an upload is verified only when it is byte for byte a directory package', function () {
    $listed = xiZip($this->root.'/files/note.zip', 'plugin', 'note');
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => $listed]]);
    $other = xiZip($this->root.'/files/memo.zip', 'plugin', 'memo');

    $verified = xiInstaller()->installFromUpload('plugin', $listed);
    $unverified = xiInstaller()->installFromUpload('plugin', $other);

    expect($verified->verified)->toBeTrue()
        ->and($verified->source)->toBe('upload')
        ->and($unverified->verified)->toBeFalse()
        ->and(xiPluginVersion($this, 'memo'))->toBe('1.0.0')
        ->and(collect(app(ExtensionHistory::class)->all())->map(fn ($e) => [$e['slug'], $e['source'], $e['verified']])->all())
        ->toBe([['memo', 'upload', false], ['note', 'upload', true]]);
});

test('an upload is checked like a directory package and counted unverified when the directory is unreachable', function () {
    $this->served = [];

    $package = xiInstaller()->installFromUpload('theme', xiZip($this->root.'/files/paper.zip', 'theme', 'paper'));

    expect($package->verified)->toBeFalse()
        ->and(is_file($this->root.'/installed/themes/paper/theme.json'))->toBeTrue()
        ->and(fn () => xiInstaller()->installFromUpload('plugin', xiZip($this->root.'/files/odd.zip', 'plugin', 'odd', files: ['/odd/../../x.php' => 'x'])))
        ->toThrow(ExtensionOperationException::class, 'unsafe entry name')
        ->and(xiLeftovers())->toBe([]);
});

test('an upload larger than the limit is refused before it is read', function () {
    config(['koma.extensions.upload_max_kb' => 1]);

    xiInstaller()->installFromUpload('plugin', xiZip($this->root.'/files/big.zip', 'plugin', 'big', files: ['data.bin' => random_bytes(4096)]));
})->throws(ExtensionOperationException::class, 'larger than 1 KB');

test('delete removes an installed extension but not an enabled plugin, the active theme, or a bundled one', function () {
    xiPublish($this, [
        ['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($this->root.'/files/note.zip', 'plugin', 'note')],
        ['type' => 'theme', 'slug' => 'paper', 'version' => '1.0.0', 'zip' => xiZip($this->root.'/files/paper.zip', 'theme', 'paper')],
    ]);
    xiInstaller()->installFromDirectory('plugin', 'note');
    xiInstaller()->installFromDirectory('theme', 'paper');
    app(Settings::class)->set('enabled_plugins', ['note']);
    app(ThemeManager::class)->activate('paper');

    expect(fn () => xiInstaller()->delete('plugin', 'note'))->toThrow(ExtensionOperationException::class, 'Disable note before deleting it.')
        ->and(fn () => xiInstaller()->delete('theme', 'paper'))->toThrow(ExtensionOperationException::class, 'is the active theme')
        ->and(fn () => xiInstaller()->delete('theme', 'aozora'))->toThrow(ExtensionOperationException::class, 'is bundled with KomaEngine and cannot be deleted');

    app(Settings::class)->set('enabled_plugins', []);
    app(ThemeManager::class)->activate('aozora');
    xiInstaller()->delete('plugin', 'note');
    xiInstaller()->delete('theme', 'paper');

    expect(file_exists($this->root.'/installed/plugins/note'))->toBeFalse()
        ->and(file_exists($this->root.'/installed/themes/paper'))->toBeFalse()
        ->and(xiLeftovers())->toBe([])
        ->and(collect(app(ExtensionHistory::class)->all())->take(2)->map(fn ($e) => [$e['action'], $e['slug'], $e['version']])->all())
        ->toBe([['delete', 'paper', '1.0.0'], ['delete', 'note', '1.0.0']]);
});

test('KOMA_EXTENSION_INSTALLS=false refuses every change and the directory', function () {
    config(['koma.extensions.installs' => false]);
    $zip = xiZip($this->root.'/files/note.zip', 'plugin', 'note');

    foreach ([
        fn () => xiInstaller()->installFromDirectory('plugin', 'note'),
        fn () => xiInstaller()->installFromUpload('plugin', $zip),
        fn () => xiInstaller()->update('plugin', 'note'),
        fn () => xiInstaller()->delete('plugin', 'note'),
        fn () => app(ExtensionDirectory::class)->index(),
    ] as $call) {
        expect($call)->toThrow(ExtensionOperationException::class, 'turned off on this server (KOMA_EXTENSION_INSTALLS=false)');
    }

    Http::assertNothingSent();
});

test('a second operation while one runs is refused', function () {
    $lock = Cache::lock('koma:extension-operation', 60);
    $lock->get();

    try {
        expect(fn () => xiInstaller()->installFromUpload('plugin', xiZip($this->root.'/files/note.zip', 'plugin', 'note')))
            ->toThrow(ExtensionOperationException::class, 'Another extension install, update, or delete is running.');
    } finally {
        $lock->release();
    }

    expect(xiInstaller()->installFromUpload('plugin', xiZip($this->root.'/files/note.zip', 'plugin', 'note'))->slug)->toBe('note');
});

test('the history keeps the last 50 operations, newest first', function () {
    $history = app(ExtensionHistory::class);
    foreach (range(1, 55) as $n) {
        $history->record('install', 'plugin', "p{$n}", '1.0.0', 'upload', false);
    }

    expect($history->all())->toHaveCount(50)
        ->and($history->all()[0]['slug'])->toBe('p55')
        ->and($history->all()[49]['slug'])->toBe('p6');
});

test('the directory caches the verified index for an hour and lists updates', function () {
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($this->root.'/files/a.zip', 'plugin', 'note')]]);
    $directory = app(ExtensionDirectory::class);

    $directory->index();
    $directory->index();
    Http::assertSentCount(2);

    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.4.0', 'zip' => xiZip($this->root.'/files/b.zip', 'plugin', 'note', '1.4.0')]]);
    expect($directory->updatesFor([['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0']]))->toHaveKey('plugin:note')
        ->and($directory->updatesFor([['type' => 'plugin', 'slug' => 'note', 'version' => '1.4.0']]))->toBe([])
        ->and(app(App\Engine\Trust\SignedDocument::class)->highestSerial('koma-directory-v1'))->toBe(2);
});

test('an index entry with a download off the trusted hosts makes the whole index unusable', function () {
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($this->root.'/files/a.zip', 'plugin', 'note')]]);
    $index = json_decode($this->served[XI_INDEX], true);
    $index['packages'][0]['zip_url'] = 'https://evil.example/note-1.0.0.zip';
    $body = json_encode($index);
    $this->served[XI_INDEX] = $body;
    $this->served[XI_INDEX.'.sig'] = json_encode(['key_id' => $this->keyId, 'signature' => base64_encode(sodium_crypto_sign_detached($body, $this->secret))]);

    app(ExtensionDirectory::class)->index();
})->throws(ExtensionOperationException::class, 'an entry KomaEngine cannot use');

test('the commands install, list updates, update, and delete', function () {
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.0.0', 'zip' => xiZip($this->root.'/files/a.zip', 'plugin', 'note')]]);

    $this->artisan('koma:extension:install', ['type' => 'plugin', 'slug' => 'note'])
        ->expectsOutputToContain('Installed plugin note 1.0.0 (verified')
        ->assertSuccessful();

    // The installer's copy of the index is still cached: --updates asks again.
    xiPublish($this, [['type' => 'plugin', 'slug' => 'note', 'version' => '1.1.0', 'zip' => xiZip($this->root.'/files/b.zip', 'plugin', 'note', '1.1.0')]], forgetCached: false);
    expect(app(ExtensionDirectory::class)->cached()[0]['version'])->toBe('1.0.0');
    $this->artisan('koma:extension:list', ['--updates' => true])
        ->expectsTable(['Type', 'Slug', 'Version', 'Source', 'State', 'Update'], [
            ['plugin', 'note', '1.0.0', 'installed', 'disabled', '1.1.0'],
            ['theme', 'aozora', '1.0.0', 'bundled', 'active', ''],
        ])
        ->assertSuccessful();
    $this->artisan('koma:extension:update', ['type' => 'plugin', 'slug' => 'note'])
        ->expectsOutputToContain('Updated plugin note to 1.1.0')
        ->assertSuccessful();
    $this->artisan('koma:extension:delete', ['type' => 'plugin', 'slug' => 'note'])
        ->expectsOutputToContain('Deleted the plugin note.')
        ->assertSuccessful();
    $this->artisan('koma:extension:install', ['type' => 'plugin', 'slug' => 'missing'])
        ->expectsOutputToContain('has no plugin missing')
        ->assertFailed();
    $this->artisan('koma:extension:install', ['type' => 'plugin'])->assertExitCode(2);
});
