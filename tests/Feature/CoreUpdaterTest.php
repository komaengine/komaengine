<?php

use App\Engine\Health\Heartbeats;
use App\Engine\Notifications\AdminNotifier;
use App\Engine\Settings\Settings;
use App\Engine\Trust\RemoteFetcher;
use App\Engine\Updates\CliFacts;
use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\CoreUpdateException;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\CoreUpdater;
use App\Engine\Updates\UpdateSnapshot;
use App\Engine\Updates\UpdateSnapshotRestorer;
use App\Engine\Updates\UpdateState;
use App\Models\SeriesArchiveImport;
use App\Models\User;
use App\Support\Zip\SafeZipExtractor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\CoreUpdateSite;
use Tests\Support\InterruptingUpdateState;
use Tests\Support\SignedDirectory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());

    $this->base = sys_get_temp_dir().'/koma-core-updater-'.bin2hex(random_bytes(6));
    $this->site = $this->base.'/site';
    $this->priorStorage = storage_path();
    app()->useStoragePath($this->base.'/storage');
    File::ensureDirectoryExists(storage_path('app'));
    CoreUpdateSite::install($this->site);

    config(['koma.version' => '1.3.0', 'koma.runtime' => 'standard', 'koma.updates.self_update_allowed' => true,
        'koma.updates.allowed' => true, 'koma.release.metadata_path' => $this->site.'/KOMA-BUILD-METADATA.txt']);

    app(Heartbeats::class)->recordSchedulerRun();
    [$web, $cli] = CoreUpdateSite::facts();
    Cache::forever(CoreUpdateEligibility::WEB_FACTS_KEY, $web);
    Cache::forever(CliFacts::CACHE_KEY, $cli);

    $this->directory = new SignedDirectory($this->base.'/signed');
    $this->publishSuccessor = fn (array $zip = [], array $manifest = []) => CoreUpdateSite::publish($this->directory, $this->base, $zip, $manifest);
    ($this->publishSuccessor)();
    app(CoreUpdateFeed::class)->refresh();

    // A run past `staged` switches; it must never end the test process.
    $this->updater = app(CoreUpdater::class)->useRoot($this->site)->onProcessEnd(fn () => null);
    app()->instance(CoreUpdater::class, $this->updater);
    $this->next = $this->base.'/site.next-1.3.1';
});

afterEach(function () {
    app()->useStoragePath($this->priorStorage);
    File::deleteDirectory($this->base);
});

function treeHashes(string $root): array
{
    return CoreUpdateSite::hashes($root);
}

function updateRun(): string
{
    Artisan::call('koma:update:run');

    return trim(Artisan::output());
}

function updateState(): array
{
    return app(UpdateState::class)->read();
}

function journalSteps(): array
{
    return array_column(updateState()['journal'], 'step');
}

test('a requested update is staged beside the site, verified, with a carry-over plan', function () {
    $live = treeHashes($this->site);
    $requested = $this->updater->request('admin:1');

    expect($requested)->toMatchArray(['from' => '1.3.0', 'to' => '1.3.1', 'phase' => 'requested', 'requested_by' => 'admin:1', 'error' => null])
        ->and($requested['id'])->toMatch('/\A\d{8}-\d{6}-1\.3\.1\z/');

    expect(updateRun())->toBe("Staged 1.3.1 beside the site in {$this->next}.");

    $state = updateState();
    expect($state['phase'])->toBe('staged')
        ->and(journalSteps())->toBe(['requested', 'staging', 'checked', 'downloaded', 'extracting', 'extracted', 'verified', 'planned', 'staged'])
        ->and(trim(File::get($this->next.'/VERSION')))->toBe('1.3.1')
        ->and(File::get($this->next.'/artisan'))->toBe("<?php // 1.3.1\n")
        ->and(fileperms($this->next.'/scripts/install-ubuntu-services.sh') & 0100)->toBe(0100)
        ->and(fileperms($this->next.'/artisan') & 0100)->toBe(0)
        ->and(file_exists($this->base.'/.site.next-1.3.1.unpack'))->toBeFalse()
        ->and(is_file(storage_path("app/updates/{$state['id']}/package.zip")))->toBeTrue()
        ->and($state['package']['url'])->toBe(CoreUpdateSite::SUCCESSOR_URL)
        ->and(treeHashes($this->site))->toBe($live);

    $plan = collect($state['plan']['files'])->keyBy('path');
    expect($plan->keys()->all())->toBe(['.env', '.user.ini', 'plugins/my-plugin/plugin.json', 'plugins/my-plugin/src/Plugin.php',
        'public/my-plugin-assets', 'public/robots.txt'])
        ->and($plan['.env'])->toBe(['path' => '.env', 'type' => 'file', 'mode' => 0600, 'bytes' => 23])
        ->and($plan['public/my-plugin-assets'])->toBe(['path' => 'public/my-plugin-assets', 'type' => 'link', 'target' => '../plugins/my-plugin'])
        ->and($state['plan']['htaccess_handler'])->toStartWith('# php -- BEGIN cPanel-generated handler')
        ->and($state['plan']['sqlite'])->toBeNull();
});

test('an in-tree SQLite database is planned as a move, not a copy', function () {
    File::ensureDirectoryExists($this->site.'/database');
    touch($this->site.'/database/database.sqlite');
    touch($this->site.'/database/database.sqlite-wal');
    config(['database.connections.sqlite.database' => $this->site.'/database/database.sqlite']);

    $plan = $this->updater->carryOverPlan();

    expect($plan['sqlite'])->toBe('database/database.sqlite')
        ->and(collect($plan['files'])->pluck('path')->filter(fn ($path) => str_starts_with($path, 'database/'))->all())->toBe([]);
});

test('staging fails and cleans up when the package cannot be trusted', function (Closure $break, string $error) {
    $this->updater->request('admin:1');
    $break->call($this);

    expect(updateRun())->toStartWith('The update to 1.3.1 failed: ');

    $state = updateState();
    expect($state['phase'])->toBe('failed')
        ->and($state['error'])->toContain($error)
        ->and(last(journalSteps()))->toBe('failed')
        ->and(file_exists($this->next))->toBeFalse()
        ->and(file_exists($this->base.'/.site.next-1.3.1.unpack'))->toBeFalse()
        ->and(file_exists(storage_path("app/updates/{$state['id']}/package.zip")))->toBeFalse();
})->with([
    'a bad manifest signature' => [function () {
        $this->directory->publishUpdate(['version' => '1.3.1', 'min_from' => '1.3.0'], sign: false);
    }, 'The update manifest could not be loaded'],
    'a ZIP that does not match the signed SHA-256' => [function () {
        ($this->publishSuccessor)([], ['zip_sha256' => str_repeat('0', 64)]);
    }, 'The download does not match its expected SHA-256.'],
    'a file changed inside the ZIP' => [function () {
        ($this->publishSuccessor)(['afterListing' => ['artisan' => "<?php // tampered\n"]]);
    }, '1 files in the package do not match its KOMA-FILES.sha256: artisan.'],
    'a file the list does not name' => [function () {
        ($this->publishSuccessor)(['unlisted' => ['public/extra.php' => '<?php']]);
    }, '1 files in the package do not match its KOMA-FILES.sha256: public/extra.php.'],
    'a package of another version' => [function () {
        ($this->publishSuccessor)(['version' => '1.3.2']);
    }, 'The package is version 1.3.2, not 1.3.1.'],
    'build metadata that is not official' => [function () {
        ($this->publishSuccessor)(['metadata' => ['source_dirty' => 'true']]);
    }, 'The package is not an official release ZIP: The build does not record a clean source tree.'],
    'a manifest that now offers another version' => [function () {
        ($this->publishSuccessor)(['version' => '1.3.2'], ['version' => '1.3.2']);
    }, 'The verified manifest no longer offers 1.3.1; it offers 1.3.2. Request the update again.'],
    'eligibility lost since the request' => [function () {
        SeriesArchiveImport::query()->forceCreate(['id' => (string) Str::uuid(), 'user_id' => User::factory()->create()->id,
            'source_name' => 'one.koma.zip', 'status' => SeriesArchiveImport::STATUS_QUEUED]);
    }, 'This site cannot update itself now: 1 archive import is running or waiting.'],
]);

test('a folder by the staging name that this update did not make is left alone', function () {
    File::ensureDirectoryExists($this->next);
    File::put($this->next.'/mine.txt', 'not the updater\'s');
    $this->updater->request('admin:1');

    updateRun();

    expect(updateState()['error'])->toBe("A folder named {$this->next} already exists beside the site. Remove it, then request the update again.")
        ->and(File::get($this->next.'/mine.txt'))->toBe('not the updater\'s');
});

test('staging that stopped part-way starts again from its own leftovers', function () {
    $this->updater->request('admin:1');
    $state = app(UpdateState::class);
    $state->record($state->read(), 'staging', 'staging');
    $state->record($state->read(), 'extracting', changes: ['next' => $this->next, 'unpack' => $this->base.'/.site.next-1.3.1.unpack']);
    File::ensureDirectoryExists($this->next.'/half');
    File::ensureDirectoryExists($this->base.'/.site.next-1.3.1.unpack/komaengine');

    expect(updateRun())->toBe("Staged 1.3.1 beside the site in {$this->next}.")
        ->and(file_exists($this->next.'/half'))->toBeFalse()
        ->and(file_exists($this->base.'/.site.next-1.3.1.unpack'))->toBeFalse();
});

test('staging that stops two runs at the same step fails and cleans up', function () {
    $this->updater->request('admin:1');
    $killer = new InterruptingUpdateState('extracting', times: 2);
    $killedRun = fn () => (new CoreUpdater($killer, ...array_map(fn ($class) => app($class), [CoreUpdateEligibility::class,
        CoreUpdateFeed::class, RemoteFetcher::class, SafeZipExtractor::class, UpdateSnapshot::class, UpdateSnapshotRestorer::class,
        MaintenanceMode::class, AdminNotifier::class])))->useRoot($this->site)->onProcessEnd(fn () => null)->run();

    expect($killedRun())->toBe('Killed after journaling extracting.')
        ->and($killedRun())->toBe('Killed after journaling extracting.')
        ->and(updateRun())->toBe('The update to 1.3.1 failed: The update stopped twice at extracting.')
        ->and(updateState())->toMatchArray(['phase' => 'failed', 'error' => 'The update stopped twice at extracting.'])
        ->and(array_count_values(journalSteps())['resumed'])->toBe(2)
        ->and(file_exists($this->next))->toBeFalse()
        ->and(glob(storage_path('app/updates/*/package.zip')))->toBe([]);
});

test('cancel deletes the staged tree and the download while requested or staged', function () {
    $this->updater->request('admin:1');
    updateRun();
    $id = updateState()['id'];

    expect(Artisan::call('koma:update:run', ['--cancel' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('The update to 1.3.1 is cancelled')
        ->and(updateState()['phase'])->toBe('cancelled')
        ->and(last(updateState()['journal']))->toMatchArray(['step' => 'cancelled', 'note' => 'Cancelled by the command line.'])
        ->and(file_exists($this->next))->toBeFalse()
        ->and(file_exists(storage_path("app/updates/{$id}/package.zip")))->toBeFalse();

    // The ended update is kept as last.json, so none is under way.
    expect(file_exists(app(UpdateState::class)->path()))->toBeFalse()
        ->and(Artisan::call('koma:update:run', ['--cancel' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('No update has been requested.');

    // A new request may follow; the cancelled one's state is kept in its folder.
    $this->updater->request('admin:1');
    expect(json_decode(File::get(storage_path("app/updates/{$id}/state.json")), true)['phase'])->toBe('cancelled');
});

test('a requested update can be cancelled before it is staged', function () {
    $this->updater->request('admin:1');

    expect($this->updater->cancel('admin:1')['phase'])->toBe('cancelled')
        ->and(updateRun())->toBe('');
});

test('a second run while a phase holds the lock does nothing', function () {
    $this->updater->request('admin:1');
    $other = new UpdateState;
    expect($other->lock())->toBeTrue();

    try {
        expect(updateRun())->toBe('Another update run is working on this step.')
            ->and(updateState()['phase'])->toBe('requested')
            ->and(fn () => $this->updater->cancel('admin:1'))->toThrow(CoreUpdateException::class, 'An update step is running. Try again in a minute.')
            ->and(fn () => $this->updater->request('admin:2'))->toThrow(CoreUpdateException::class, 'An update step is running. Try again in a minute.');
    } finally {
        $other->unlock();
    }

    expect(updateRun())->toStartWith('Staged 1.3.1');
});

test('with nothing requested the run only looks for the state file', function () {
    expect(Artisan::call('koma:update:run'))->toBe(0)
        ->and(Artisan::output())->toBe('')
        ->and(file_exists(storage_path('app/updates')))->toBeFalse()
        ->and(Artisan::call('koma:update:run', ['--cancel' => true]))->toBe(1);
});

test('a request needs an eligible site, a verified newer release, and no update under way', function () {
    $this->updater->request('admin:1');
    expect(fn () => $this->updater->request('admin:2'))->toThrow(CoreUpdateException::class, 'An update to 1.3.1 is already in progress.');

    $this->updater->cancel('admin:1');
    config(['koma.updates.self_update_allowed' => false]);
    expect(fn () => $this->updater->request('admin:1'))->toThrow(CoreUpdateException::class, 'This site cannot update itself now: One-click updates are turned off');

    config(['koma.updates.self_update_allowed' => true, 'koma.version' => '1.3.1']);
    expect(fn () => $this->updater->request('admin:1'))->toThrow(CoreUpdateException::class, 'No newer verified release is known. Click Check now first.');
});

test('koma:update:status shows the update and its latest steps', function () {
    $this->updater->request('admin:1');
    updateRun();

    Artisan::call('koma:update:status');
    $text = Artisan::output();
    Artisan::call('koma:update:status', ['--json' => true]);
    $json = json_decode(Artisan::output(), true);

    expect($text)->toMatch('/Update 1\.3\.0 → 1\.3\.1 \(\d{8}-\d{6}-1\.3\.1\): staged\./')
        ->and($text)->toContain('verified  All 10 files match KOMA-FILES.sha256; version 1.3.1, official build.')
        ->and($json['update']['phase'])->toBe('staged')
        ->and($json['update'])->not->toHaveKey('plan');
});

test('the scheduler runs the updater first, every minute, even in maintenance mode', function () {
    $event = collect(app(Schedule::class)->events())->first();

    expect($event->command)->toContain('koma:update:run')
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->evenInMaintenanceMode)->toBeTrue();
});
