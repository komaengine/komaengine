<?php

use App\Engine\Updates\UpdateRetention;
use App\Engine\Updates\UpdateState;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;

/*
 * What one-click updates keep for rolling back is deleted after 14 days, or
 * once a later update succeeds if that is later (D8, O5). The history, now
 * minus days: 1.2.9 → 1.3.0 (40), 1.3.0 → 1.3.1 (30), 1.3.1 → 1.3.2 rolled
 * back (25), 1.3.1 → 1.3.3 (20, the latest success), 1.3.3 → 1.3.4 rolled
 * back (3).
 */

beforeEach(function () {
    $this->base = sys_get_temp_dir().'/koma-update-retention-'.bin2hex(random_bytes(6));
    $this->site = $this->base.'/site';
    $this->priorStorage = storage_path();
    File::ensureDirectoryExists($this->site.'/storage/app/updates');
    app()->useStoragePath($this->site.'/storage');
    $this->retention = app(UpdateRetention::class)->useRoot($this->site);
    $daysAgo = fn (float $days) => (int) (time() - $days * 86400);

    $this->trees = [];
    foreach (['previous-1.2.9' => 40, 'previous-1.3.0' => 30, 'failed-1.3.2' => 25, 'previous-1.3.1' => 20,
        'failed-1.3.4-20261124-030000' => 3] as $suffix => $days) {
        $tree = $this->base.'/site.'.$suffix;
        File::ensureDirectoryExists($tree.'/public');
        File::put($tree.'/VERSION', "x\n");
        touch($tree, $daysAgo($days));
        $this->trees[$suffix] = $tree;
    }

    $this->updates = [];
    foreach ([['1.3.0', 40, 'done'], ['1.3.1', 30, 'done'], ['1.3.2', 25, 'rolled_back'], ['1.3.3', 20, 'done'], ['1.3.4', 3, 'rolled_back']] as [$to, $days, $phase]) {
        $id = date('Ymd-His', $daysAgo($days + 0.05)).'-'.$to;
        $folder = storage_path('app/updates/'.$id);
        File::ensureDirectoryExists($folder);
        File::put($folder.'/state.json', json_encode(['id' => $id, 'to' => $to, 'phase' => $phase, 'reported' => true,
            'requested_at' => gmdate('Y-m-d\TH:i:s\Z', $daysAgo($days + 0.05))]));

        foreach (['database.sqlite', 'snapshot.json', 'package.zip'] as $file) {
            File::put($folder.'/'.$file, $file);
            touch($folder.'/'.$file, $daysAgo($days));
        }

        $this->updates[$to] = $folder;
    }

    // The latest update is last.json, not yet filed in its folder.
    File::move($this->updates['1.3.4'].'/state.json', storage_path('app/updates/last.json'));
    File::ensureDirectoryExists($this->base.'/site.backup-by-hand');
    touch($this->base.'/site.backup-by-hand', $daysAgo(90));
});

afterEach(function () {
    app()->useStoragePath($this->priorStorage);
    File::deleteDirectory($this->base);
});

test('old previous and failed versions and database copies go; the newest previous version and recent ones stay', function () {
    $deleted = $this->retention->prune();

    expect(is_dir($this->trees['previous-1.2.9']))->toBeFalse()
        ->and(is_dir($this->trees['previous-1.3.0']))->toBeFalse()
        ->and(is_dir($this->trees['failed-1.3.2']))->toBeFalse()
        ->and(is_dir($this->trees['previous-1.3.1']))->toBeTrue()
        ->and(is_dir($this->trees['failed-1.3.4-20261124-030000']))->toBeTrue()
        ->and(is_dir($this->base.'/site.backup-by-hand'))->toBeTrue()
        ->and(is_dir($this->site))->toBeTrue();

    foreach (['1.3.0', '1.3.1', '1.3.2'] as $to) {
        expect(scandir($this->updates[$to]))->toBe(['.', '..', 'state.json']);
    }

    foreach (['1.3.3', '1.3.4'] as $to) {
        expect(is_file($this->updates[$to].'/database.sqlite'))->toBeTrue()
            ->and(is_file($this->updates[$to].'/package.zip'))->toBeTrue();
    }

    expect($deleted)->toContain($this->trees['previous-1.3.0'], $this->updates['1.3.1'].'/database.sqlite')
        ->and($deleted)->toHaveCount(3 + 3 * 3)
        ->and($this->retention->prune())->toBe([]);
});

test('without a later successful update nothing goes, however old', function () {
    foreach (glob(storage_path('app/updates/*/state.json')) as $record) {
        File::put($record, json_encode(['phase' => 'rolled_back']));
    }

    expect($this->retention->prune())->toBe([])
        ->and(is_dir($this->trees['previous-1.2.9']))->toBeTrue()
        ->and(is_file($this->updates['1.3.0'].'/database.sqlite'))->toBeTrue();
});

test('nothing goes while an update is under way or holds the lock', function () {
    File::put(app(UpdateState::class)->path(), json_encode(['id' => 'u-1', 'phase' => 'staged']));
    expect($this->retention->prune())->toBe([]);

    File::delete(app(UpdateState::class)->path());
    $lock = new UpdateState;
    $lock->lock();
    expect($this->retention->prune())->toBe([])
        ->and(is_dir($this->trees['previous-1.2.9']))->toBeTrue();
    $lock->unlock();
});

test('a folder beside the site that holds the site\'s storage is never deleted', function () {
    File::ensureDirectoryExists($this->trees['previous-1.3.0'].'/storage/app/updates');
    touch($this->trees['previous-1.3.0'], time() - 60 * 86400);
    symlink($this->trees['previous-1.2.9'], $this->base.'/site.previous-1.2.8');

    $this->retention->prune();

    expect(is_dir($this->trees['previous-1.3.0']))->toBeTrue()
        ->and(is_link($this->base.'/site.previous-1.2.8'))->toBeTrue();
});

test('the scheduler runs the retention once a day', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'koma:update-retention');

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * *');
});
