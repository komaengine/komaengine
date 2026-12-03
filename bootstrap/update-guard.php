<?php

/*
 * The one-click update boot guard (C5). artisan requires this before the
 * autoloader, so it works when a new version cannot load Composer or the
 * framework at all. It is plain PHP on purpose: no autoloader, no framework.
 *
 * With no update under way it checks that one file is absent and returns
 * null. From the switch until the finish starts migrating, it counts the
 * runs that tried to start the new version and did not get as far as the
 * framework booting. On the third such run it rolls the update back itself
 * by renaming what the journal says was moved (no database restore is
 * needed, because migrations never started), journals
 * `rolled_back_by_guard`, and exits; the old version reports it on its next
 * run. Once migrations have started the framework has booted, so a rollback
 * stays with CoreUpdater.
 *
 * Otherwise it returns a closure that artisan passes to $app->booted(),
 * which clears the count when the framework starts.
 */

if (! is_file(__DIR__.'/../storage/app/updates/state.json')) {
    return null;
}

return (static function (string $root): ?Closure {
    $updates = $root.'/storage/app/updates';
    $counterFile = $updates.'/boot-guard.json';

    $readJson = static function (string $path): ?array {
        $data = is_file($path) && ! is_link($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($data) ? $data : null;
    };
    $writeJson = static function (string $path, array $data): void {
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        if (file_put_contents($temporary, $json, LOCK_EX) === false || ! chmod($temporary, 0600) || ! rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("{$path} could not be written.");
        }
    };
    $steps = static fn (array $state): array => array_values(array_filter(
        array_map(static fn ($entry) => is_array($entry) ? ($entry['step'] ?? null) : null, (array) ($state['journal'] ?? [])),
        static fn ($step) => is_string($step) && $step !== 'resumed',
    ));

    // The guarded stretch: the new version is in the site folder with
    // storage/, and nothing has touched the database yet.
    $guarded = static function (?array $state) use ($root, $steps): bool {
        if ($state === null || ! is_string($state['id'] ?? null) || ! is_string($state['from'] ?? null) || ! is_string($state['to'] ?? null)) {
            return false;
        }

        $done = $steps($state);
        $last = end($done);
        $window = match ($state['phase'] ?? null) {
            'switching' => in_array($last, ['renaming_new', 'switched'], true),
            'finishing' => ! in_array('migrating', $done, true),
            'rolling_back' => ! in_array('migrating', $done, true) && $last !== 'rollback_stopped',
            default => false,
        };

        return $window && trim((string) @file_get_contents($root.'/VERSION')) === $state['to'];
    };

    if (! $guarded($readJson($updates.'/state.json'))) {
        return null;
    }

    $lock = @fopen($updates.'/state.lock', 'c+');

    if ($lock === false) {
        return null;
    }

    // An update run holds the lock, so the new version did start.
    if (! flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);

        return null;
    }

    ftruncate($lock, 0);
    fwrite($lock, json_encode(['pid' => getmypid(), 'at' => time()])."\n");
    fflush($lock);
    $release = static function () use ($lock): void {
        ftruncate($lock, 0);
        flock($lock, LOCK_UN);
        fclose($lock);
    };

    $state = $readJson($updates.'/state.json');

    if (! $guarded($state)) {
        $release();

        return null;
    }

    $position = $state['id'].':'.count((array) $state['journal']);
    $counter = $readJson($counterFile);
    $counter = ($counter['position'] ?? null) === $position ? $counter : ['position' => $position, 'attempts' => 0, 'error' => null];
    $counter['attempts'] = (int) $counter['attempts'] + 1;

    if ($counter['attempts'] < 3) {
        try {
            $writeJson($counterFile, $counter);
        } finally {
            $release();
        }

        $booted = false;

        // A run that dies before the framework boots leaves its fatal error
        // for the rollback's reason.
        register_shutdown_function(static function () use (&$booted, $updates, $counterFile, $position, $readJson, $writeJson): void {
            $error = error_get_last();
            $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

            if ($booted || $error === null || ($error['type'] & $fatal) === 0) {
                return;
            }

            $lock = @fopen($updates.'/state.lock', 'c+');

            if ($lock === false) {
                return;
            }

            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);

                return;
            }

            try {
                $counter = $readJson($counterFile);

                if (($counter['position'] ?? null) === $position) {
                    $counter['error'] = substr(trim((string) strtok($error['message'], "\n")), 0, 500);
                    $writeJson($counterFile, $counter);
                }
            } catch (Throwable) {
                // The count stands without the reason.
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        });

        return static function () use (&$booted, $counterFile): void {
            $booted = true;
            @unlink($counterFile);
        };
    }

    // The third run that could not start: put the old version back.
    $from = $state['from'];
    $to = $state['to'];
    $parent = dirname($root);
    $name = basename($root);
    $previous = is_string($state['previous'] ?? null) ? $state['previous'] : $parent.'/'.$name.'.previous-'.$from;
    $failed = is_string($state['failed'] ?? null) ? $state['failed'] : $parent.'/'.$name.'.failed-'.$to;

    if (! is_string($state['failed'] ?? null) && (file_exists($failed) || is_link($failed))) {
        $failed .= '-'.gmdate('Ymd-His');
    }

    $sqlite = is_string($state['plan']['sqlite'] ?? null) ? $state['plan']['sqlite'] : null;
    $reason = $to.' could not start'.(is_string($counter['error'] ?? null) && $counter['error'] !== ''
        ? ': '.$counter['error'] : ', and stopped before it finished starting.');
    $storage = $root.'/storage';

    $record = static function (string $step, ?string $phase = null, array $changes = [], ?string $note = null) use (&$state, &$storage, $writeJson): void {
        $state = array_replace($state, $changes, $phase === null ? [] : ['phase' => $phase]);
        $state['journal'] = [...(array) $state['journal'], ['step' => $step, 'at' => gmdate('Y-m-d\TH:i:s\Z')] + ($note === null ? [] : ['note' => $note])];
        $writeJson($storage.'/app/updates/state.json', $state);
    };
    $move = static function (string $from, string $to): void {
        if (! @rename($from, $to)) {
            throw new RuntimeException("{$from} could not be renamed to {$to}.");
        }
    };

    try {
        if ($state['phase'] !== 'rolling_back') {
            $record('rolling_back', 'rolling_back', ['error' => $reason, 'failed' => $failed],
                "The boot guard rolls back: three runs could not start {$to}.");
        }

        if (! is_dir($previous) || is_link($previous) || file_exists($previous.'/storage') || is_link($storage) || ! is_dir($storage)) {
            throw new RuntimeException("The previous version is not intact at {$previous}.");
        }

        $record('returning_storage', changes: ['failed' => $failed]);
        $move($storage, $previous.'/storage');
        $storage = $previous.'/storage';

        if ($sqlite !== null) {
            $record('returning_database');

            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                $source = $root.'/'.$sqlite.$suffix;
                $target = $previous.'/'.$sqlite.$suffix;

                if (! file_exists($source)) {
                    continue;
                }

                if (file_exists($target) || (! is_dir(dirname($target)) && ! @mkdir(dirname($target), 0755, true))) {
                    throw new RuntimeException("The database cannot be moved to {$target}.");
                }

                $move($source, $target);
            }
        }

        $record('renaming_failed');
        $move($root, $failed);
        $record('renaming_previous');
        $move($previous, $root);
        $storage = $root.'/storage';
        $record('rolled_back_by_guard', 'rolled_back', ['reported' => false],
            "The site folder holds {$from} again; {$to} is kept as {$failed}.");
        @unlink($storage.'/app/updates/boot-guard.json');
        fwrite(STDERR, "KomaEngine {$to} could not start, so the update was rolled back to {$from}. The next cron run reports it.\n");
    } catch (Throwable $exception) {
        // Never leave the site folder empty.
        if (! file_exists($root)) {
            foreach ([$previous, $failed] as $candidate) {
                if (is_dir($candidate) && @rename($candidate, $root)) {
                    break;
                }
            }
        }

        $storage = is_dir($root.'/storage') ? $root.'/storage' : (is_dir($previous.'/storage') ? $previous.'/storage' : $storage);

        try {
            $record('rollback_stopped', changes: ['error' => $reason.' Rolling back then failed, so the site stays in maintenance: '.$exception->getMessage()]);
        } catch (Throwable) {
            // The journal shows the last step that was written.
        }

        fwrite(STDERR, "KomaEngine {$to} could not start, and rolling back to {$from} stopped: {$exception->getMessage()}\n"
            ."See \"Finish or undo an update by hand\" in docs/install/recovery.md.\n");
    }

    $release();

    exit(1);
})(dirname(__DIR__));
