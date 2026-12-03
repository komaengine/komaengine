<?php

use Illuminate\Support\Facades\File;

/*
 * bootstrap/update-guard.php in real PHP processes, on a temporary site
 * that has just switched to a new version: the site folder holds 1.3.1 with
 * storage/ and the SQLite database, and 1.3.0 waits beside it as
 * site.previous-1.3.0. Each run is an artisan stand-in that requires the
 * guard, then the new version's bootstrap/app.php, then calls the closure
 * the guard returned as $app->booted() would.
 */

beforeEach(function () {
    $this->base = sys_get_temp_dir().'/koma-update-guard-'.bin2hex(random_bytes(6));
    $this->site = $this->base.'/site';
    $this->previous = $this->base.'/site.previous-1.3.0';
    $this->failed = $this->base.'/site.failed-1.3.1';

    foreach ([$this->site => '1.3.1', $this->previous => '1.3.0'] as $tree => $version) {
        File::ensureDirectoryExists($tree.'/bootstrap');
        File::put($tree.'/VERSION', "{$version}\n");
        File::copy(base_path('bootstrap/update-guard.php'), $tree.'/bootstrap/update-guard.php');
        File::put($tree.'/run.php', <<<'PHP'
            <?php
            $guard = require __DIR__.'/bootstrap/update-guard.php';
            require __DIR__.'/bootstrap/app.php';
            if ($guard !== null) {
                $guard();
            }
            echo "started\n";
            PHP);
        File::put($tree.'/bootstrap/app.php', "<?php\n");
    }

    File::ensureDirectoryExists($this->site.'/storage/app/updates');
    File::ensureDirectoryExists($this->site.'/storage/framework');
    File::put($this->site.'/storage/framework/down', '{}');
    File::put($this->site.'/storage/app/private.txt', 'the site\'s own files');
    File::ensureDirectoryExists($this->site.'/database');
    File::put($this->site.'/database/database.sqlite', 'sqlite');
    File::put($this->site.'/database/database.sqlite-wal', 'wal');

    $this->breakNewVersion = fn () => File::put($this->site.'/bootstrap/app.php',
        "<?php\nthrow new RuntimeException('The new version is broken.');\n");
    $this->writeState = function (string $phase, array $steps) {
        $journal = array_map(fn (string $step) => ['step' => $step, 'at' => '2026-11-27T03:00:00Z'], $steps);
        File::put($this->site.'/storage/app/updates/state.json', json_encode([
            'id' => '20261127-030000-1.3.1', 'from' => '1.3.0', 'to' => '1.3.1', 'phase' => $phase, 'requested_by' => 'admin:1',
            'error' => null, 'previous' => $this->previous, 'plan' => ['files' => [], 'bytes' => 0, 'sqlite' => 'database/database.sqlite'],
            'bypass_secret' => 'secret', 'maintenance_was_on' => false, 'journal' => $journal,
        ]));
    };
    $this->switched = ['requested', 'staging', 'staged', 'switching', 'checked_again', 'maintenance_on', 'snapshot', 'snapshot_taken',
        'carrying', 'carried', 'moving_storage', 'storage_moved', 'moving_database', 'database_moved', 'renaming_site', 'renaming_new', 'switched'];
    ($this->writeState)('switching', $this->switched);

    $this->start = function (): array {
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $this->site.'/run.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->site);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    };
    $this->guardState = fn (string $tree = 'site') => json_decode(File::get($this->base."/{$tree}/storage/app/updates/state.json"), true);
});

afterEach(fn () => File::deleteDirectory($this->base));

test('a new version that cannot start is rolled back by the guard on the third run', function () {
    ($this->breakNewVersion)();

    foreach ([1, 2] as $run) {
        [$code, , $errors] = ($this->start)();
        expect($code)->toBe(255)
            ->and($errors)->toContain('The new version is broken.')
            ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.1');
    }

    expect(json_decode(File::get($this->site.'/storage/app/updates/boot-guard.json'), true))->toMatchArray(['attempts' => 2])
        ->and(json_decode(File::get($this->site.'/storage/app/updates/boot-guard.json'), true)['error'])
        ->toStartWith('Uncaught RuntimeException: The new version is broken.');

    [$code, , $errors] = ($this->start)();
    $state = ($this->guardState)();

    expect($code)->toBe(1)
        ->and($errors)->toBe("KomaEngine 1.3.1 could not start, so the update was rolled back to 1.3.0. The next cron run reports it.\n")
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.0')
        ->and(trim(File::get($this->failed.'/VERSION')))->toBe('1.3.1')
        ->and(file_exists($this->previous))->toBeFalse()
        ->and(file_exists($this->failed.'/storage'))->toBeFalse()
        ->and(File::get($this->site.'/storage/app/private.txt'))->toBe('the site\'s own files')
        ->and(is_file($this->site.'/storage/framework/down'))->toBeTrue()
        ->and(File::get($this->site.'/database/database.sqlite'))->toBe('sqlite')
        ->and(File::get($this->site.'/database/database.sqlite-wal'))->toBe('wal')
        ->and(file_exists($this->failed.'/database/database.sqlite'))->toBeFalse()
        ->and(file_exists($this->site.'/storage/app/updates/boot-guard.json'))->toBeFalse()
        ->and($state)->toMatchArray(['phase' => 'rolled_back', 'reported' => false, 'failed' => $this->failed])
        ->and($state['error'])->toStartWith('1.3.1 could not start: Uncaught RuntimeException: The new version is broken.')
        ->and(array_slice(array_column($state['journal'], 'step'), -6))->toBe(['rolling_back', 'returning_storage',
            'returning_database', 'renaming_failed', 'renaming_previous', 'rolled_back_by_guard'])
        ->and(last($state['journal'])['note'])->toBe("The site folder holds 1.3.0 again; 1.3.1 is kept as {$this->failed}.");

    // The old version starts again, and the guard leaves it alone.
    [$code, $output] = ($this->start)();
    expect($code)->toBe(0)->and($output)->toBe("started\n");
});

test('a new version that starts clears the count each time', function () {
    foreach (range(1, 5) as $run) {
        [$code, $output] = ($this->start)();
        expect($code)->toBe(0)->and($output)->toBe("started\n");
    }

    expect(file_exists($this->site.'/storage/app/updates/boot-guard.json'))->toBeFalse()
        ->and(($this->guardState)()['phase'])->toBe('switching')
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.1');
});

test('the guard covers the finish until it migrates, and the step before the switch was journaled', function (string $phase, array $more, bool $guarded) {
    ($this->writeState)($phase, [...array_slice($this->switched, 0, -1), ...$more]);
    ($this->breakNewVersion)();

    foreach (range(1, 4) as $run) {
        ($this->start)();
    }

    expect(trim(File::get($this->site.'/VERSION')))->toBe($guarded ? '1.3.0' : '1.3.1')
        ->and(($this->guardState)()['phase'])->toBe($guarded ? 'rolled_back' : $phase);
})->with([
    'switched' => ['switching', ['switched'], true],
    'renaming_new, then stopped' => ['switching', [], true],
    'finishing' => ['finishing', ['switched', 'finishing', 'clearing_caches', 'linking_storage'], true],
    'resumed before migrating' => ['finishing', ['switched', 'finishing', 'clearing_caches', 'resumed'], true],
    'migrating' => ['finishing', ['switched', 'finishing', 'clearing_caches', 'linking_storage', 'migrating'], false],
    'rolling back after migrating' => ['rolling_back', ['switched', 'finishing', 'migrating', 'rolling_back'], false],
]);

test('while an update run holds the lock the guard counts nothing', function () {
    ($this->breakNewVersion)();
    $lock = fopen($this->site.'/storage/app/updates/state.lock', 'c+');
    flock($lock, LOCK_EX);

    foreach (range(1, 4) as $run) {
        expect(($this->start)()[0])->toBe(255);
    }

    flock($lock, LOCK_UN);
    fclose($lock);

    expect(file_exists($this->site.'/storage/app/updates/boot-guard.json'))->toBeFalse()
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.1');
});

test('a guard that cannot put the previous version back stops and keeps the site folder', function () {
    ($this->breakNewVersion)();
    File::deleteDirectory($this->previous);

    foreach (range(1, 3) as $run) {
        [$code, , $errors] = ($this->start)();
    }

    expect($code)->toBe(1)
        ->and($errors)->toContain("KomaEngine 1.3.1 could not start, and rolling back to 1.3.0 stopped: The previous version is not intact at {$this->previous}.")
        ->and(trim(File::get($this->site.'/VERSION')))->toBe('1.3.1')
        ->and(($this->guardState)())->toMatchArray(['phase' => 'rolling_back'])
        ->and(last(($this->guardState)()['journal'])['step'])->toBe('rollback_stopped')
        ->and(($this->guardState)()['error'])->toContain('Rolling back then failed, so the site stays in maintenance');
});

test('with no update under way the guard checks one file and returns nothing', function () {
    File::deleteDirectory($this->site.'/storage/app/updates');
    File::ensureDirectoryExists($this->site.'/storage/app/updates');
    File::put($this->site.'/storage/app/updates/last.json', json_encode(['phase' => 'done']));
    $before = guardTreeListing($this->base);

    $started = hrtime(true);
    foreach (range(1, 1000) as $run) {
        $result = require $this->site.'/bootstrap/update-guard.php';
    }
    $perRun = (hrtime(true) - $started) / 1000;

    expect($result)->toBeNull()
        ->and(guardTreeListing($this->base))->toBe($before)
        ->and($perRun)->toBeLessThan(1_000_000);

    // The source: the only work before returning null is that check.
    $source = File::get(base_path('bootstrap/update-guard.php'));
    expect(preg_replace('/\A<\?php\s*(\/\*.*?\*\/\s*)?/s', '', $source))
        ->toStartWith("if (! is_file(__DIR__.'/../storage/app/updates/state.json')) {\n    return null;\n}\n");

    // artisan requires it before the autoloader and hands its closure to booted().
    $artisan = File::get(base_path('artisan'));
    expect(strpos($artisan, "require __DIR__.'/bootstrap/update-guard.php'"))->toBeLessThan(strpos($artisan, "require __DIR__.'/vendor/autoload.php'"))
        ->and($artisan)->toContain("if (\$updateGuard !== null) {\n    \$app->booted(\$updateGuard);\n}");
});

/** Every path under $root with its size and modification time. */
function guardTreeListing(string $root): array
{
    $paths = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
        $paths[$item->getPathname()] = [$item->getSize(), $item->getMTime()];
    }
    ksort($paths);

    return $paths;
}
