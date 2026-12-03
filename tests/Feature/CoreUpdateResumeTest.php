<?php

use App\Engine\Settings\Settings;
use App\Engine\Updates\TableChecksum;
use App\Engine\Updates\UpdateInterruptedException;
use App\Engine\Updates\UpdateState;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CoreUpdateSite;
use Tests\Support\CoreUpdateSwitchFixture;
use Tests\Support\InterruptingUpdateState;

/*
 * C5: a run of the updater killed at any journal step, and the next runs
 * finishing or rolling back from the journal and the disk. Each "run" is a
 * new CoreUpdater and UpdateState, as a new process would have.
 */

beforeEach(function () {
    CoreUpdateSwitchFixture::setUp($this);

    // migrate runs only what has not run yet, so running it again is safe.
    $this->migration = function () {
        if (! Schema::hasTable('from_new_version')) {
            Schema::create('from_new_version', fn (Blueprint $table) => $table->id());
            app(Settings::class)->set('site_title', 'Changed by the new version');
        }
    };
});

afterEach(fn () => CoreUpdateSwitchFixture::tearDown($this));

/** The state wherever it is: in the site, or in the tree storage/ was moved to. */
function resumeState(object $test): ?array
{
    foreach ([$test->site, $test->next, $test->previous] as $tree) {
        $state = new UpdateState;
        $state->useStorage($tree.'/storage');

        if (($read = $state->read()) !== null) {
            return $read;
        }
    }

    return null;
}

function resumeSteps(object $test): array
{
    return array_column(resumeState($test)['journal'] ?? [], 'step');
}

/** Run the updater, as cron would, until $until says the update is over; at most $runs times. */
function runUntil(object $test, Closure $until, ?UpdateState $first = null, int $runs = 8): array
{
    $outcomes = [];

    for ($run = 0; $run < $runs && ! $until(resumeState($test)); $run++) {
        if ($first instanceof InterruptingUpdateState) {
            $first->useStorage(null);
        }

        $outcomes[] = ($test->updater)($first)->run();
        $first = $first instanceof InterruptingUpdateState && $first->stopped === 0 ? $first : null;
    }

    return $outcomes;
}

$switchAndFinish = ['switching', 'checked_again', 'queue_restart', 'maintenance_on', 'snapshot', 'snapshot_taken', 'carrying',
    'carried', 'moving_storage', 'storage_moved', 'moving_database', 'database_moved', 'renaming_site', 'renaming_new', 'switched',
    'finishing', 'clearing_caches', 'linking_storage', 'migrating', 'protecting_media', 'checking'];
$killedInSwitchOrFinish = [];

foreach ($switchAndFinish as $step) {
    $killedInSwitchOrFinish["after {$step}"] = [$step, true];
}

foreach ([...$switchAndFinish, 'done'] as $step) {
    $killedInSwitchOrFinish["before {$step}"] = [$step, false];
}

$killedInRollback = [];

foreach (['rolling_back', 'restoring_database', 'database_restored', 'returning_storage', 'returning_database', 'renaming_failed',
    'renaming_previous', 'rolled_back'] as $step) {
    $killedInRollback["after {$step}"] = [$step, true];
    $killedInRollback["before {$step}"] = [$step, false];
}

test('an update killed at any step of the switch or the finish carries on and is done', function (string $step, bool $after) {
    $killer = new InterruptingUpdateState($step, $after);
    $outcomes = runUntil($this, fn (?array $state) => ($state['phase'] ?? null) === 'done', $killer);

    expect($killer->stopped)->toBe(1)
        ->and($outcomes)->toContain(($after ? 'Killed after journaling ' : 'Killed before journaling ').$step.'.')
        ->and(resumeState($this))->toMatchArray(['phase' => 'done', 'error' => null, 'bypass_secret' => null])
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.1')
        ->and(trim(File::get($this->previous.'/VERSION')))->toBe('1.3.0')
        ->and(file_exists($this->next))->toBeFalse()
        ->and(file_exists($this->previous.'/storage'))->toBeFalse()
        ->and(File::get($this->site.'/storage/app/private/marker.txt'))->toBe('uploaded media and private files')
        ->and(fileperms($this->site.'/.env') & 0777)->toBe(0600)
        ->and(File::get($this->site.'/.user.ini'))->toBe("memory_limit=512M\n")
        ->and(readlink($this->site.'/public/my-plugin-assets'))->toBe('../plugins/my-plugin')
        ->and(app(MaintenanceMode::class)->active())->toBeFalse()
        ->and(Schema::hasTable('from_new_version'))->toBeTrue()
        ->and(app(Settings::class)->get('site_title'))->toBe('Changed by the new version')
        ->and(glob($this->base.'/*/storage.recreated-*'))->toBe([]);

    // Stopping just before the switch or just after it leaves nothing half done.
    $resting = (! $after && $step === 'switching') || ($after && $step === 'switched') || (! $after && $step === 'finishing');
    expect(in_array('resumed', resumeSteps($this), true))->toBe(! $resting);
})->with($killedInSwitchOrFinish);

test('a rollback killed at any step carries on, restores the database, and is reported', function (string $step, bool $after) {
    $this->migration = function () {
        if (! Schema::hasTable('from_new_version')) {
            Schema::create('from_new_version', fn (Blueprint $table) => $table->id());
        }

        throw new RuntimeException('The new migration broke.');
    };
    $killer = new InterruptingUpdateState($step, $after);
    runUntil($this, fn (?array $state) => ($state['phase'] ?? null) === 'rolled_back' && ($state['reported'] ?? false) === true, $killer);

    expect($killer->stopped)->toBe(1)
        ->and(resumeState($this))->toMatchArray(['phase' => 'rolled_back', 'reported' => true, 'error' => 'The new migration broke.'])
        ->and(resumeSteps($this))->toContain('database_restored', 'rolled_back', 'reported')
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0')
        ->and(trim(File::get($this->failed.'/VERSION')))->toBe('1.3.1')
        ->and(file_exists($this->previous))->toBeFalse()
        ->and(file_exists($this->failed.'/storage'))->toBeFalse()
        ->and(CoreUpdateSite::hashes($this->site, ['storage', 'database']))->toBe($this->liveTree)
        ->and(File::get($this->site.'/storage/app/private/marker.txt'))->toBe('uploaded media and private files')
        ->and(TableChecksum::sqlite(DB::connection()->getPdo()))->toBe($this->liveData)
        ->and(app(MaintenanceMode::class)->active())->toBeFalse();
})->with($killedInRollback);

test('a switch step that stops two runs is not tried a third time: the switch is undone', function () {
    $killer = new InterruptingUpdateState('snapshot', times: 2);

    // The first run and the resumed one both stop there; the third gives up.
    expect(($this->updater)($killer)->run())->toBe('Killed after journaling snapshot.');
    $killer->useStorage(null);
    expect(($this->updater)($killer)->run())->toBe('Killed after journaling snapshot.')
        ->and(($this->updater)()->run())->toBe('The update to 1.3.1 failed before the switch: The update stopped twice at snapshot.')
        ->and(resumeState($this))->toMatchArray(['phase' => 'failed', 'error' => 'The update stopped twice at snapshot.'])
        ->and(last(array_filter(resumeState($this)['journal'], fn ($entry) => $entry['step'] === 'resumed'))['note'])
        ->toBe('The run working on snapshot stopped; that step has now stopped two runs, so it is not tried again.')
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0')
        ->and(CoreUpdateSite::hashes($this->site, ['storage', 'database']))->toBe($this->liveTree)
        ->and(TableChecksum::sqlite(DB::connection()->getPdo()))->toBe($this->liveData)
        ->and(file_exists($this->next))->toBeFalse()
        ->and(app(MaintenanceMode::class)->active())->toBeFalse();
});

test('a finish step that stops two runs rolls the update back instead', function () {
    ($this->updater)()->run();
    $killer = new InterruptingUpdateState('migrating', times: 2);

    expect(($this->updater)($killer)->run())->toBe('Killed after journaling migrating.');
    $killer->useStorage(null);
    expect(($this->updater)($killer)->run())->toBe('Killed after journaling migrating.')
        ->and(($this->updater)()->run())->toBe('The update to 1.3.1 failed and was rolled back: The update stopped twice at migrating.')
        ->and(resumeSteps($this))->toContain('restoring_database', 'database_restored')
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0')
        ->and(Schema::hasTable('from_new_version'))->toBeFalse()
        ->and(TableChecksum::sqlite(DB::connection()->getPdo()))->toBe($this->liveData);
});

test('a rollback step that stops two runs is left for recovery by hand', function () {
    $this->doctor = 1;
    ($this->updater)()->run();
    $killer = new InterruptingUpdateState('restoring_database', times: 2);

    expect(($this->updater)($killer)->run())->toBe('Killed after journaling restoring_database.');
    $killer->useStorage(null);
    expect(($this->updater)($killer)->run())->toBe('Killed after journaling restoring_database.')
        ->and(($this->updater)()->run())->toStartWith('The update to 1.3.1 failed and rolling back stopped: The update stopped twice at restoring_database.')
        ->and(resumeState($this))->toMatchArray(['phase' => 'rolling_back'])
        ->and(resumeState($this)['error'])->toContain('Rolling back then stopped, so the site stays in maintenance')
        ->and(last(resumeSteps($this)))->toBe('rollback_stopped')
        ->and(($this->updater)()->run())->toBe('The update to 1.3.1 stopped while rolling back. See "Finish or undo an update by hand" in the recovery guide.')
        ->and(app(MaintenanceMode::class)->active())->toBeTrue();
});

test('a storage folder made in the site after storage moved is set aside before the switch carries on', function () {
    expect(($this->updater)(new InterruptingUpdateState('storage_moved'))->run())->toBe('Killed after journaling storage_moved.')
        ->and(is_dir($this->next.'/storage/app/updates'))->toBeTrue();

    // A page view or a log write in the gap recreates part of storage/.
    File::ensureDirectoryExists($this->site.'/storage/logs');
    File::put($this->site.'/storage/logs/laravel.log', 'written while storage was away');

    expect(($this->updater)()->run())->toBe('Switched to 1.3.1; the next run finishes the update.');
    $aside = glob($this->previous.'/storage.recreated-*');
    $resumed = collect(resumeState($this)['journal'])->firstWhere('step', 'resumed');

    expect($aside)->toHaveCount(1)
        ->and(File::get($aside[0].'/logs/laravel.log'))->toBe('written while storage was away')
        ->and($resumed['note'])->toContain('A storage folder made in the site meanwhile is set aside as '.$this->site.'/storage.recreated-')
        ->and(File::get($this->site.'/storage/app/private/marker.txt'))->toBe('uploaded media and private files')
        ->and(($this->updater)()->run())->toBe('Updated to 1.3.1.');
});

test('a lock held for over 30 minutes is set aside, and the stuck run stops at its next write', function () {
    $stuck = new UpdateState;
    expect($stuck->lock())->toBeTrue();
    $state = $stuck->record($stuck->record($stuck->read(), 'switching', 'switching'), 'checked_again',
        changes: ['previous' => $this->previous]);
    $lock = dirname($stuck->path()).'/state.lock';

    // Held for five minutes: another run waits.
    File::put($lock, json_encode(['pid' => 1, 'at' => time() - 300]));
    expect(($this->updater)()->run())->toBe('Another update run is working on this step.');

    File::put($lock, json_encode(['pid' => 1, 'at' => time() - UpdateState::ABANDONED_AFTER - 60]));
    expect(($this->updater)()->run())->toBe('Switched to 1.3.1; the next run finishes the update.')
        ->and(is_file($lock.'.abandoned'))->toBeTrue()
        ->and(collect(resumeState($this)['journal'])->firstWhere('step', 'resumed')['note'])
        ->toBe('The run working on checked_again held its lock for over 30 minutes; continuing from there.');

    expect(fn () => $stuck->record($state, 'queue_restart'))->toThrow(UpdateInterruptedException::class,
        'Another run took this update over after this one held its lock for over 30 minutes, so this one stops here.');
    $stuck->unlock();
});

test('an ended update is kept as last.json and the scheduler then checks one file', function () {
    ($this->updater)()->run();
    ($this->updater)()->run();
    $state = app(UpdateState::class);

    expect(file_exists($state->path()))->toBeFalse()
        ->and($state->read()['phase'])->toBe('done')
        ->and($state->current())->toBeNull()
        ->and(Artisan::call('koma:update:run'))->toBe(0)
        ->and(trim(Artisan::output()))->toBe('');
});
