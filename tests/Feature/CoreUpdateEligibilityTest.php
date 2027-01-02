<?php

use App\Engine\Health\Heartbeats;
use App\Engine\Settings\Settings;
use App\Engine\Trust\SignedDocument;
use App\Engine\Trust\TrustedKeys;
use App\Engine\Updates\CliFacts;
use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\UpdateCheck;
use App\Livewire\Admin\Updates;
use App\Models\SeriesArchiveImport;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\SignedDirectory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->root = storage_path('framework/testing/core-update-'.Str::uuid());
    File::ensureDirectoryExists($this->root);

    $commit = str_repeat('c', 40);
    File::put($this->root.'/KOMA-BUILD-METADATA.txt', implode("\n", [
        'format=koma-build-v1', 'artifact=flatfile', 'release_version=1.3.0', "source_commit={$commit}",
        'source_dirty=false', 'source_policy=exact-commit', 'build_id=1.3.0+'.substr($commit, 0, 12),
        'composer_lock_sha256='.str_repeat('1', 64), 'package_lock_sha256='.str_repeat('2', 64),
    ])."\n");
    config(['koma.version' => '1.3.0', 'koma.runtime' => 'standard', 'koma.updates.self_update_allowed' => true,
        'koma.release.metadata_path' => $this->root.'/KOMA-BUILD-METADATA.txt']);

    app(Heartbeats::class)->recordSchedulerRun();
    $this->web = [
        'recorded_at' => now()->toIso8601String(), 'uid' => 1000, 'user' => 'koma', 'php_version' => '8.4.1', 'sapi' => 'fpm-fcgi',
        'extensions' => ['sodium' => true, 'zip' => true], 'writable' => ['base' => true, 'parent' => true], 'through_symlink' => false,
        'opcache' => ['enabled' => true, 'validate_timestamps' => true, 'revalidate_freq' => 2], 'free_bytes' => 10 * 1024 ** 3,
    ];
    $this->cli = [
        'recorded_at' => now()->toIso8601String(), 'uid' => 1000, 'user' => 'koma', 'php_version' => '8.4.1', 'sapi' => 'cli',
        'extensions' => ['sodium' => true, 'zip' => true], 'writable' => ['base' => true, 'parent' => true], 'through_symlink' => false,
        'php_binary' => '/usr/bin/php', 'disable_functions' => [], 'proc_open' => true,
        'devices' => ['parent' => 7, 'storage' => 7], 'free_bytes' => 10 * 1024 ** 3,
        'package_files' => ['present' => true, 'checked' => 8000, 'bytes' => 40_000_000, 'malformed' => 0,
            'modified_count' => 0, 'missing_count' => 0, 'modified' => [], 'missing' => []],
    ];
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

function evaluateWith(array $web, array $cli): array
{
    Cache::forever(CliFacts::CACHE_KEY, $cli);

    return app(CoreUpdateEligibility::class)->evaluate($web);
}

function failingKeys(array $result): array
{
    return collect($result['checks'])->where('ok', false)->pluck('key')->values()->all();
}

test('a site that meets every condition can update itself', function () {
    $result = evaluateWith($this->web, $this->cli);

    expect($result['mode'])->toBe('self')
        ->and($result['eligible'])->toBeTrue()
        ->and(failingKeys($result))->toBe([])
        ->and(collect($result['checks'])->pluck('key')->all())->toBe([
            'self_update', 'runtime', 'official', 'cron', 'scheduler', 'same_user', 'writable',
            'same_filesystem', 'package_files', 'opcache', 'extensions', 'database', 'disk', 'imports', 'watermark',
        ])
        ->and(collect($result['checks'])->every(fn ($check) => $check['fix'] === null))->toBeTrue();
});

test('each condition fails on its own with a reason and a fix', function (Closure $change, string $key, string $message) {
    [$web, $cli] = $change($this->web, $this->cli);
    $result = evaluateWith($web, $cli);
    $check = collect($result['checks'])->firstWhere('key', $key);

    expect(failingKeys($result))->toBe([$key])
        ->and($result['mode'])->toBe('manual')
        ->and($result['eligible'])->toBeFalse()
        ->and($check['message'])->toContain($message)
        ->and($check['fix'])->toBeString()->not->toBe('');
})->with([
    'KOMA_SELF_UPDATE=false' => [function ($web, $cli) {
        config(['koma.updates.self_update_allowed' => false]);

        return [$web, $cli];
    }, 'self_update', 'KOMA_SELF_UPDATE=false'],
    'another runtime' => [function ($web, $cli) {
        config(['koma.runtime' => 'custom']);

        return [$web, $cli];
    }, 'runtime', 'KOMA_RUNTIME=custom'],
    'not an official build' => [function ($web, $cli) {
        File::put(config('koma.release.metadata_path'), str_replace('source_policy=exact-commit', 'source_policy=working-tree', File::get(config('koma.release.metadata_path'))));

        return [$web, $cli];
    }, 'official', 'built from a working tree'],
    'stale cron facts' => [fn ($web, $cli) => [$web, ['recorded_at' => now()->subMinutes(61)->toIso8601String()] + $cli], 'cron', 'Cron has not run'],
    'an old scheduler heartbeat' => [function ($web, $cli) {
        Cache::forever(Heartbeats::SCHEDULER_KEY, ['at' => now()->subMinutes(6)->toIso8601String()]);

        return [$web, $cli];
    }, 'scheduler', 'The scheduler has not run since'],
    'cron as another user' => [fn ($web, $cli) => [$web, ['uid' => 33, 'user' => 'www-data'] + $cli], 'same_user', 'The website runs as koma, but cron runs as www-data.'],
    'a parent the website cannot write' => [fn ($web, $cli) => [['writable' => ['base' => true, 'parent' => false]] + $web, $cli], 'writable', 'Website cannot write '],
    'storage on another disk' => [fn ($web, $cli) => [$web, ['devices' => ['parent' => 7, 'storage' => 8]] + $cli], 'same_filesystem', 'on a different disk'],
    'changed package files' => [fn ($web, $cli) => [$web, ['package_files' => ['modified_count' => 2, 'missing_count' => 1,
        'modified' => ['app/Models/User.php', 'public/index.php'], 'missing' => ['routes/web.php']] + $cli['package_files']] + $cli],
        'package_files', '3 package files differ from the release (2 changed, 1 missing): app/Models/User.php, public/index.php, routes/web.php.'],
    'no KOMA-FILES.sha256' => [fn ($web, $cli) => [$web, ['package_files' => ['present' => false] + $cli['package_files']] + $cli], 'package_files', 'no KOMA-FILES.sha256'],
    'OPcache that never revalidates' => [fn ($web, $cli) => [['opcache' => ['enabled' => true, 'validate_timestamps' => false, 'revalidate_freq' => 2]] + $web, $cli], 'opcache', 'opcache.validate_timestamps=0'],
    'no sodium for cron' => [fn ($web, $cli) => [$web, ['extensions' => ['sodium' => false, 'zip' => true]] + $cli], 'extensions', 'sodium for cron'],
    'too little disk space' => [fn ($web, $cli) => [['free_bytes' => 50_000_000] + $web, $cli], 'disk', 'Only 47.7 MB free; an update needs about 114.4 MB.'],
    'an import waiting' => [function ($web, $cli) {
        SeriesArchiveImport::query()->forceCreate(['id' => (string) Str::uuid(), 'user_id' => User::factory()->create()->id,
            'source_name' => 'one.koma.zip', 'status' => SeriesArchiveImport::STATUS_QUEUED]);

        return [$web, $cli];
    }, 'imports', '1 archive import is running or waiting.'],
]);

test('OPcache that is off passes', function () {
    $result = evaluateWith(['opcache' => ['enabled' => false, 'validate_timestamps' => false, 'revalidate_freq' => null]] + $this->web, $this->cli);

    expect(collect($result['checks'])->firstWhere('key', 'opcache'))->toMatchArray(['ok' => true, 'message' => 'OPcache is off for the website.']);
});

test('a database the snapshot cannot copy rules out self-update', function () {
    config(['database.connections.koma_other' => ['driver' => 'pgsql', 'database' => 'koma', 'host' => '127.0.0.1'], 'database.default' => 'koma_other']);
    Cache::forever(CliFacts::CACHE_KEY, $this->cli);

    try {
        $check = collect(app(CoreUpdateEligibility::class)->evaluate($this->web)['checks'])->firstWhere('key', 'database');
    } finally {
        config(['database.default' => 'sqlite']);
    }

    expect($check)->toMatchArray([
        'ok' => false,
        'message' => 'Updates can copy and restore SQLite, MySQL and MariaDB databases; this site uses pgsql.',
        'fix' => 'Update by hand.',
    ]);
});

test('without cron facts the cron-side checks wait for cron', function () {
    Cache::forget(CliFacts::CACHE_KEY);
    $result = app(CoreUpdateEligibility::class)->evaluate($this->web);

    expect(failingKeys($result))->toBe(['cron', 'same_user', 'writable', 'same_filesystem', 'package_files', 'extensions', 'disk'])
        ->and(collect($result['checks'])->firstWhere('key', 'cron')['message'])->toContain('Cron has not run')
        ->and(collect($result['checks'])->firstWhere('key', 'same_user')['message'])->toBe('Not known yet: cron has not reported.');
});

test('Docker installs see the image commands instead of the checklist', function () {
    config(['koma.runtime' => 'docker-compose']);
    $result = evaluateWith($this->web, $this->cli);

    expect($result['mode'])->toBe('docker')
        ->and($result['eligible'])->toBeFalse()
        ->and($result['checks'])->toHaveCount(1)
        ->and($result['checks'][0]['message'])->toBe('Docker installs update by pulling the new image or rebuilding it.')
        ->and($result['commands'])->toContain('docker compose --env-file ../koma.docker.env pull')
        ->and($result['guide_url'])->toEndWith('/install/docker.md#safe-update-outline');
});

test('a release folder reached through a current link updates by hand', function () {
    $result = evaluateWith(['through_symlink' => true] + $this->web, $this->cli);

    expect($result['mode'])->toBe('manual')
        ->and(failingKeys($result))->toBe(['layout'])
        ->and($result['guide_url'])->toEndWith('/install/ubuntu-vps.md#next-steps');
});

test('only a link to the application folder itself counts, not one higher up', function () {
    $real = $this->root.'/real';
    File::ensureDirectoryExists($real.'/releases/r1/komaengine/public');
    File::ensureDirectoryExists($real.'/home/site/komaengine/public');
    symlink($real.'/releases/r1/komaengine', $this->root.'/current');
    symlink($real.'/home', $this->root.'/home');
    $vps = realpath($real.'/releases/r1/komaengine');
    $shared = realpath($real.'/home/site/komaengine');

    expect(CliFacts::reachedThroughSymlink($this->root.'/current/public/index.php', $vps))->toBeTrue()
        ->and(CliFacts::reachedThroughSymlink($this->root.'/current/artisan', $vps))->toBeTrue()
        ->and(CliFacts::reachedThroughSymlink($real.'/releases/r1/komaengine/public/index.php', $vps))->toBeFalse()
        ->and(CliFacts::reachedThroughSymlink($this->root.'/home/site/komaengine/public/index.php', $shared))->toBeFalse()
        ->and(CliFacts::reachedThroughSymlink($this->root.'/home/site/komaengine/artisan', $shared))->toBeFalse();
});

test('changed, missing, and replaced package files are found, and storage and bootstrap/cache are skipped', function () {
    $base = $this->root.'/site';
    $files = [
        'app/One.php' => '<?php // one', 'app/Two.php' => '<?php // two', 'public/index.php' => '<?php // index',
        'routes/web.php' => '<?php // routes', 'storage/app/.gitignore' => "*\n", 'bootstrap/cache/packages.php' => '<?php return [];',
    ];
    $lines = [];
    foreach ($files as $relative => $contents) {
        File::ensureDirectoryExists(dirname($base.'/'.$relative));
        File::put($base.'/'.$relative, $contents);
        $lines[] = hash('sha256', $contents).'  ./'.$relative;
    }
    File::put($base.'/KOMA-FILES.sha256', implode("\n", $lines)."\n");

    expect(CliFacts::packageFiles($base))->toMatchArray(['present' => true, 'checked' => 4, 'modified_count' => 0, 'missing_count' => 0, 'malformed' => 0]);

    File::put($base.'/app/Two.php', '<?php // edited');
    File::delete($base.'/routes/web.php');
    File::delete($base.'/public/index.php');
    symlink($base.'/app/One.php', $base.'/public/index.php');
    File::put($base.'/storage/app/.gitignore', 'changed');
    File::put($base.'/bootstrap/cache/packages.php', '<?php return ["generated"];');
    File::append($base.'/KOMA-FILES.sha256', "not a hash line\n");

    expect(CliFacts::packageFiles($base))->toMatchArray([
        'checked' => 4, 'modified_count' => 2, 'missing_count' => 1, 'malformed' => 1,
        'modified' => ['app/Two.php', 'public/index.php'], 'missing' => ['routes/web.php'],
    ])->and(CliFacts::packageFiles($this->root.'/nowhere')['present'])->toBeFalse();
});

test("cPanel's PHP handler block in public/.htaccess is not a change", function (string $where) {
    $base = $this->root.'/site';
    $shipped = File::get(base_path('public/.htaccess'));
    File::ensureDirectoryExists($base.'/public');
    File::put($base.'/KOMA-FILES.sha256', hash('sha256', $shipped)."  ./public/.htaccess\n");
    $block = "# php -- BEGIN cPanel-generated handler, do not edit\n# Set the “ea-php84” package as the default “PHP” programming language.\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php84 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n";

    File::put($base.'/public/.htaccess', $where === 'end' ? $shipped."\n".$block : $block."\n".$shipped);
    expect(CliFacts::packageFiles($base))->toMatchArray(['checked' => 1, 'modified_count' => 0]);

    File::put($base.'/public/.htaccess', $shipped.$block.'RewriteRule ^secret - [L]'."\n");
    expect(CliFacts::packageFiles($base))->toMatchArray(['modified_count' => 1, 'modified' => ['public/.htaccess']]);
})->with(['end', 'start']);

test('the scheduler records cron facts at most every 15 minutes, never from a web request', function () {
    Cache::forget(CliFacts::CACHE_KEY);

    $this->actingAs($this->admin)->get(route('admin.updates'))->assertOk()->assertSee('Cron has not run');
    expect(Cache::get(CliFacts::CACHE_KEY))->toBeNull();

    $this->travelTo('2026-11-24 10:01:00');
    Artisan::call('schedule:run');
    $first = app(CliFacts::class)->latest();

    expect($first['recorded_at']->toIso8601String())->toBe('2026-11-24T10:01:00+00:00')
        ->and($first['php_version'])->toBe(PHP_VERSION)
        ->and($first['package_files'])->toHaveKey('present');

    $this->travelTo('2026-11-24 10:10:00');
    Artisan::call('schedule:run');
    expect(app(CliFacts::class)->latest()['recorded_at']->toIso8601String())->toBe('2026-11-24T10:01:00+00:00');

    $this->travelTo('2026-11-24 10:16:00');
    Artisan::call('schedule:run');
    expect(app(CliFacts::class)->latest()['recorded_at']->toIso8601String())->toBe('2026-11-24T10:16:00+00:00');
});

test('Check now verifies the manifest and adds the release checks', function () {
    $directory = new SignedDirectory($this->root.'/zips');
    $directory->publishUpdate(['version' => '1.3.1', 'min_from' => '1.3.0', 'requires' => ['php' => '8.3.0']]);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertSee('KomaEngine has not checked for a newer version yet.')
        ->call('checkNow')
        ->assertSee('Version 1.3.1 is available and its manifest is verified.')
        ->assertSee('KomaEngine 1.3.1 is available.')
        ->assertSee('Last checked');

    expect(app(SignedDocument::class)->highestSerial('koma-update-v1'))->toBe(1);
    Http::assertSentCount(2);

    $result = evaluateWith($this->web, $this->cli);
    expect(collect($result['checks'])->pluck('key')->take(-2)->values()->all())->toBe(['min_from', 'php'])
        ->and(failingKeys($result))->toBe([]);

    $directory->publishUpdate(['version' => '1.3.2', 'min_from' => '1.3.1', 'requires' => ['php' => '8.5.0']]);
    app(CoreUpdateFeed::class)->refresh();
    $result = evaluateWith($this->web, $this->cli);

    expect(failingKeys($result))->toBe(['min_from', 'php'])
        ->and(collect($result['checks'])->firstWhere('key', 'min_from')['message'])->toBe('Version 1.3.2 updates only from 1.3.1 or later; this site runs 1.3.0.')
        ->and(collect($result['checks'])->firstWhere('key', 'php')['message'])->toBe('Version 1.3.2 needs PHP 8.5.0; the website runs 8.4.1 and cron runs 8.4.1.');
});

test('a manifest for this version or an older one is not kept', function (string $version) {
    $directory = new SignedDirectory($this->root.'/zips');
    $directory->publishUpdate(['version' => '1.3.1']);
    app(CoreUpdateFeed::class)->refresh();
    expect(app(CoreUpdateFeed::class)->manifest()['version'])->toBe('1.3.1');

    $directory->publishUpdate(['version' => $version]);
    $state = app(CoreUpdateFeed::class)->refresh();

    expect($state['manifest'])->toBeNull()
        ->and($state['error'])->toBeNull()
        ->and($state['checked_at'])->not->toBeNull();
})->with(['1.3.0', '1.2.9']);

test('a kept manifest is dropped once the site runs its version', function () {
    $directory = new SignedDirectory($this->root.'/zips');
    $directory->publishUpdate(['version' => '1.3.1']);
    app(CoreUpdateFeed::class)->refresh();

    config(['koma.version' => '1.3.1']);

    expect(app(CoreUpdateFeed::class)->manifest())->toBeNull();
});

test('a bad signature or a malformed manifest is refused and says why', function (array $fields, bool $sign, string $error) {
    $directory = new SignedDirectory($this->root.'/zips');
    $directory->publishUpdate(['version' => '1.3.1']);
    app(CoreUpdateFeed::class)->refresh();
    $directory->publishUpdate($fields, $sign);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->call('checkNow')
        ->assertSee($error)
        ->assertSee('The last verified answer is kept.')
        ->assertSee('The last check failed:')
        ->assertSee('KomaEngine 1.3.1 is available.');
})->with([
    'a signature over other bytes' => [['version' => '1.3.2'], false, 'The document does not match its signature.'],
    'a package off the trusted host' => [['version' => '1.3.2', 'zip_url' => 'https://example.com/komaengine-20261120-120000.zip'], true, 'its package address is not a release ZIP on a trusted host'],
    'a min_from that is not a version' => [['version' => '1.3.2', 'min_from' => 'any'], true, 'its min_from is not x.y.z'],
]);

test('with update checks off on the server nothing is fetched, even by Check now', function () {
    Http::preventStrayRequests();
    Http::fake();
    config(['koma.updates.allowed' => false]);

    Livewire::actingAs($this->admin)->test(Updates::class)
        ->assertDontSeeHtml('wire:click="checkNow"')
        ->call('checkNow')
        ->assertSee('Update checks are turned off on this server (KOMA_UPDATE_CHECK=false).');
    app(CoreUpdateFeed::class)->refresh();
    app(UpdateCheck::class)->runIfDue();

    Http::assertNothingSent();
});

test('showing the Updates page makes no request while checks are off', function () {
    Http::preventStrayRequests();
    Http::fake();

    $this->actingAs($this->admin)->get(route('admin.updates'))
        ->assertOk()
        ->assertSee('Current version:')
        ->assertSee('Check now');

    Http::assertNothingSent();
});

test('the daily update check also refreshes the manifest', function () {
    $directory = new SignedDirectory($this->root.'/zips');
    $directory->served['https://komaengine.com/releases/latest.json'] = json_encode(['version' => '1.3.1', 'tag' => 'v1.3.1',
        'released' => '2026-11-20', 'release_url' => 'https://github.com/komaengine/komaengine/releases/tag/v1.3.1']);
    $directory->publishUpdate(['version' => '1.3.1']);
    app(Settings::class)->set(UpdateCheck::SETTING, true);

    app(UpdateCheck::class)->runIfDue();

    expect(app(UpdateCheck::class)->status()['update_available'])->toBeTrue()
        ->and(app(CoreUpdateFeed::class)->manifest()['version'])->toBe('1.3.1');
});

test('the Updates page shows the checklist and records the website facts', function () {
    Cache::forever(CliFacts::CACHE_KEY, $this->cli);

    $this->actingAs($this->admin)->get(route('admin.updates'))
        ->assertOk()
        ->assertSeeHtml('data-testid="check-cron" data-ok="true"')
        ->assertSeeHtml('data-testid="check-official" data-ok="true"')
        ->assertSee('Fix:');

    expect(app(CoreUpdateEligibility::class)->storedWebFacts())->toHaveKeys(['uid', 'opcache', 'writable', 'php_version']);
});

test('the Updates page warns when test signing keys are trusted', function () {
    $public = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
    config(['koma.trust.test_keys' => TrustedKeys::idFor($public).':'.base64_encode($public)]);

    $this->actingAs($this->admin)->get(route('admin.updates'))
        ->assertSeeHtml('data-testid="updates-test-keys"')
        ->assertSee('Test mode:')
        ->assertSee('test signing keys are trusted');
});

test('an editor cannot see the checklist or check now', function () {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');

    $this->actingAs($editor)->get(route('admin.updates'))->assertForbidden();
    Livewire::actingAs($editor)->test(Updates::class)->call('checkNow')->assertForbidden();
});

test('koma:update:status prints the checklist from the recorded facts', function () {
    Cache::forever(CliFacts::CACHE_KEY, $this->cli);
    Cache::forever(CoreUpdateEligibility::WEB_FACTS_KEY, ['uid' => 33, 'user' => 'www-data'] + $this->web);

    Artisan::call('koma:update:status', ['--json' => true]);
    $json = json_decode(Artisan::output(), true);

    expect($json['mode'])->toBe('manual')
        ->and(collect($json['checks'])->where('ok', false)->pluck('key')->all())->toBe(['same_user'])
        ->and($json['cli']['package_files']['checked'])->toBe(8000);

    $this->artisan('koma:update:status')
        ->expectsOutputToContain('This site updates by hand.')
        ->expectsOutputToContain('fail  The website runs as www-data, but cron runs as koma.')
        ->assertSuccessful();
});

test('koma:update:status says the website has not reported before the page is opened', function () {
    Cache::forever(CliFacts::CACHE_KEY, $this->cli);
    Cache::forget(CoreUpdateEligibility::WEB_FACTS_KEY);

    Artisan::call('koma:update:status', ['--json' => true]);
    $json = json_decode(Artisan::output(), true);

    expect(collect($json['checks'])->firstWhere('key', 'same_user')['message'])->toBe('Not known yet: the website has not reported.');
});
