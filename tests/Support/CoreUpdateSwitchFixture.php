<?php

namespace Tests\Support;

use App\Engine\Health\Heartbeats;
use App\Engine\Notifications\AdminNotifier;
use App\Engine\Settings\Settings;
use App\Engine\Trust\RemoteFetcher;
use App\Engine\Updates\CliFacts;
use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\CoreUpdater;
use App\Engine\Updates\TableChecksum;
use App\Engine\Updates\UpdateSnapshot;
use App\Engine\Updates\UpdateSnapshotRestorer;
use App\Engine\Updates\UpdateState;
use App\Support\Zip\SafeZipExtractor;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

/**
 * A staged one-click update on a temporary app-shaped tree, for the switch,
 * finish, rollback, and resume tests: its own storage/, an in-tree SQLite
 * database migrated like a site, real renames, and file-based maintenance.
 * The artisan commands the finish runs are stood in for, so a test decides
 * what the new version's migration does and whether its doctor passes.
 *
 * It sets on the test: base, site, next, previous, failed, updater (a
 * factory taking an optional UpdateState, like a fresh process), commands
 * (what ran), migration, doctor (its exit code), ended (process ends),
 * liveTree, and liveData.
 */
final class CoreUpdateSwitchFixture
{
    public static function setUp(object $test): void
    {
        $test->base = sys_get_temp_dir().'/koma-core-switch-'.bin2hex(random_bytes(6));
        $test->site = $test->base.'/site';
        $test->next = $test->base.'/site.next-1.3.1';
        $test->previous = $test->base.'/site.previous-1.3.0';
        $test->failed = $test->base.'/site.failed-1.3.1';
        CoreUpdateSite::install($test->site);

        // The live storage/ is the site's own, as in a flat-file install.
        $test->priorStorage = storage_path();
        $test->priorDatabase = config('database.connections.sqlite.database');
        app()->useStoragePath($test->site.'/storage');
        File::ensureDirectoryExists(storage_path('framework'));
        File::ensureDirectoryExists(storage_path('app/private'));
        File::put(storage_path('app/private/marker.txt'), 'uploaded media and private files');

        File::ensureDirectoryExists($test->site.'/database');
        touch($test->site.'/database/database.sqlite');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $test->site.'/database/database.sqlite']);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
        app(Settings::class)->set('installed_at', now()->toIso8601String());
        app(Settings::class)->set('site_title', 'Before the update');

        config(['koma.version' => '1.3.0', 'koma.runtime' => 'standard', 'koma.updates.self_update_allowed' => true,
            'koma.updates.allowed' => true, 'koma.release.metadata_path' => $test->site.'/KOMA-BUILD-METADATA.txt']);
        app(Heartbeats::class)->recordSchedulerRun();
        [$web, $cli] = CoreUpdateSite::facts();
        Cache::forever(CoreUpdateEligibility::WEB_FACTS_KEY, $web);
        Cache::forever(CliFacts::CACHE_KEY, $cli);

        $test->directory = new SignedDirectory($test->base.'/signed');
        CoreUpdateSite::publish($test->directory, $test->base);
        app(CoreUpdateFeed::class)->refresh();

        // What the new version's commands do: its migration adds a table and
        // changes a row, and its doctor passes unless a test says otherwise.
        $test->commands = [];
        $test->migration = function () {
            Schema::create('from_new_version', fn (Blueprint $table) => $table->id());
            app(Settings::class)->set('site_title', 'Changed by the new version');
        };
        $test->doctor = 0;
        $test->ended = 0;
        $test->updater = fn (?UpdateState $state = null) => ($state === null ? app(CoreUpdater::class) : new CoreUpdater($state, ...array_map(
            fn ($class) => app($class),
            [CoreUpdateEligibility::class, CoreUpdateFeed::class, RemoteFetcher::class, SafeZipExtractor::class,
                UpdateSnapshot::class, UpdateSnapshotRestorer::class, MaintenanceMode::class, AdminNotifier::class],
        )))->useRoot($test->site)
            ->onProcessEnd(function () use ($test) {
                $test->ended++;
            })
            ->useCommands(function (string $command, array $parameters) use ($test) {
                $test->commands[] = $command;

                return match ($command) {
                    'migrate' => [($test->migration)() ?? 0, 'Migrated.'],
                    'koma:doctor' => [$test->doctor, json_encode(['ready' => $test->doctor === 0, 'pending' => [],
                        'checks' => ['database' => true, 'storage' => $test->doctor === 0]])],
                    default => [0, ''],
                };
            });

        ($test->updater)()->request('admin:1');
        expect(($test->updater)()->run())->toStartWith('Staged 1.3.1');
        $test->liveTree = CoreUpdateSite::hashes($test->site, ['storage', 'database']);
        $test->liveData = TableChecksum::sqlite(DB::connection()->getPdo());
    }

    public static function tearDown(object $test): void
    {
        DB::disconnect('sqlite');
        app()->useStoragePath($test->priorStorage);
        config(['database.connections.sqlite.database' => $test->priorDatabase]);
        DB::purge('sqlite');
        File::deleteDirectory($test->base);
    }
}
