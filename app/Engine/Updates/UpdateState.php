<?php

namespace App\Engine\Updates;

use Carbon\CarbonImmutable;

/**
 * The core update state file, storage/app/updates/state.json (D7). It moves
 * with storage/ when the trees swap, so old and new code read the same file.
 *
 * It holds the update's id, from and to versions, phase, who asked for it,
 * the last error, and an append-only journal of the steps taken, each with
 * its time. Every write goes to a temporary file that is then renamed over
 * the old one, and a phase runs while holding an exclusive lock on
 * storage/app/updates/state.lock, which the system drops if the process dies.
 * A lock held for over 30 minutes counts as abandoned (C5).
 *
 * state.json exists only while an update is under way. When one ends, its
 * state is renamed to last.json, which read() falls back to, so artisan's
 * boot guard and the scheduler find one file missing the rest of the time.
 */
class UpdateState
{
    /** Phases in which an update has started and not yet ended. */
    public const IN_PROGRESS = ['requested', 'staging', 'staged', 'switching', 'finishing', 'rolling_back'];

    /** Phases an update ends in. */
    public const ENDED = ['done', 'failed', 'cancelled', 'rolled_back'];

    /** A phase lock held this long counts as abandoned (C5). */
    public const ABANDONED_AFTER = 1800;

    /** @var resource|null */
    private $lock = null;

    /** When the abandoned lock that lock() set aside was taken, if it did. */
    private ?int $abandonedSince = null;

    /** Where storage/ is while the updater moves it between trees. */
    private ?string $storage = null;

    public function path(): string
    {
        return $this->storagePath('app/updates/state.json');
    }

    /** Where the latest ended update's state is kept until the next one starts. */
    public function lastPath(): string
    {
        return $this->storagePath('app/updates/last.json');
    }

    /**
     * Read and write the state in another storage/ folder, or in storage_path()
     * again with null. The switch and the rollback move storage/ to the other
     * tree before the trees swap, and the journal goes with it.
     */
    public function useStorage(?string $storage): void
    {
        $this->storage = $storage === null ? null : rtrim($storage, '/');
    }

    /** The other storage/ folder in use, or null for storage_path(). */
    public function storageFolder(): ?string
    {
        return $this->storage;
    }

    /** The folder that holds one update's download and database snapshot. */
    public function directory(string $id): string
    {
        if (! self::validId($id)) {
            throw new UpdateSnapshotException('The update id is not valid.');
        }

        return $this->storagePath('app/updates/'.$id);
    }

    /**
     * The update under way, or else the latest one that ended.
     *
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        $path = is_file($this->path()) || is_link($this->path()) ? $this->path() : $this->lastPath();

        if (! is_file($path) || is_link($path)) {
            return null;
        }

        $state = json_decode((string) file_get_contents($path), true);

        return is_array($state) ? $state : null;
    }

    /**
     * Whether $state has ended: done, failed, cancelled, or rolled back and
     * reported. A rollback the old code has yet to report has not.
     *
     * @param  array<string, mixed>  $state
     */
    public static function ended(array $state): bool
    {
        $phase = $state['phase'] ?? null;

        return in_array($phase, self::ENDED, true) && ! ($phase === 'rolled_back' && ($state['reported'] ?? true) === false);
    }

    /** Whether the state file says update $id is under way. */
    public function inProgress(string $id): bool
    {
        $state = $this->read();

        return $state !== null
            && ($state['id'] ?? null) === $id
            && in_array($state['phase'] ?? null, self::IN_PROGRESS, true);
    }

    /** The update under way, if any. @return array<string, mixed>|null */
    public function current(): ?array
    {
        $state = $this->read();

        return $state !== null && in_array($state['phase'] ?? null, self::IN_PROGRESS, true) ? $state : null;
    }

    /**
     * The latest updates, newest first: the one under way or last ended, and
     * the records kept in each update's folder. Each is its state without the
     * plan or the bypass secret.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $limit = 10): array
    {
        $records = [];

        foreach ([$this->path(), $this->lastPath(), ...(glob(dirname($this->path()).'/*/state.json') ?: [])] as $path) {
            $state = is_file($path) && ! is_link($path) ? json_decode((string) file_get_contents($path), true) : null;

            if (is_array($state) && is_string($state['id'] ?? null) && self::validId($state['id']) && ! isset($records[$state['id']])) {
                $records[$state['id']] = array_diff_key($state, array_flip(['plan', 'bypass_secret', 'resume']));
            }
        }

        krsort($records, SORT_STRING);

        return array_slice(array_values($records), 0, $limit);
    }

    /**
     * Begin a new update in the `requested` phase. The state of an earlier,
     * ended update is kept as state.json in its own folder.
     *
     * @param  array{id: string, from: string, to: string, requested_by: string}  $fields
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function start(array $fields, array $extra = []): array
    {
        if (! self::validId($fields['id'])) {
            throw new UpdateSnapshotException('The update id is not valid.');
        }

        $previous = $this->read();

        if ($previous !== null && ! self::ended($previous)) {
            throw new CoreUpdateException('An update to '.($previous['to'] ?? '?').' is already in progress.');
        }

        if ($previous !== null && is_string($previous['id'] ?? null) && self::validId($previous['id'])) {
            UpdateSnapshot::prepareDirectory($this->directory($previous['id']));
            UpdateSnapshot::writeJson($this->directory($previous['id']).'/state.json', $previous);
        }

        $state = [
            'id' => $fields['id'],
            'from' => $fields['from'],
            'to' => $fields['to'],
            'phase' => 'requested',
            'requested_by' => $fields['requested_by'],
            'requested_at' => self::now(),
            'error' => null,
            'journal' => [['step' => 'requested', 'at' => self::now()]],
        ] + $extra;

        $this->write($state);

        return $state;
    }

    /**
     * Journal one step and save it, optionally moving to a new phase and
     * merging other fields into the state.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function record(array $state, string $step, ?string $phase = null, array $changes = [], ?string $note = null): array
    {
        $entry = ['step' => $step, 'at' => self::now()] + ($note === null ? [] : ['note' => $note]);
        $state = array_replace($state, $changes, $phase === null ? [] : ['phase' => $phase]);
        $state['journal'] = [...($state['journal'] ?? []), $entry];

        $this->write($state);

        return $state;
    }

    /**
     * Save the state. An ended one is then filed as last.json. A run whose
     * lock was set aside as abandoned stops here instead of writing.
     *
     * @param  array<string, mixed>  $state
     */
    public function write(array $state): void
    {
        $this->assertStillLocked();

        // An ended update needs no maintenance bypass any more.
        if (self::ended($state)) {
            $state['bypass_secret'] = null;
        }

        UpdateSnapshot::prepareDirectory(dirname($this->path()));
        UpdateSnapshot::writeJson($this->path(), $state);

        if (self::ended($state) && ! @rename($this->path(), $this->lastPath())) {
            throw new CoreUpdateException('The ended update\'s state could not be renamed to last.json.');
        }
    }

    /**
     * Take the phase lock without waiting. False when another process holds
     * it, so a second run while a phase is working does nothing. A lock
     * taken over 30 minutes ago belongs to a stuck run: its file is set
     * aside as state.lock.abandoned and a new one is taken, and the stuck
     * run stops at its next journal write.
     */
    public function lock(): bool
    {
        if ($this->lock !== null) {
            return true;
        }

        UpdateSnapshot::prepareDirectory(dirname($this->path()));
        $path = $this->lockPath();
        $handle = self::openLock($path);

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            $holder = json_decode((string) stream_get_contents($handle), true);
            $since = is_array($holder) && is_int($holder['at'] ?? null) ? $holder['at'] : null;
            $held = fstat($handle);
            fclose($handle);

            if ($since === null || time() - $since < self::ABANDONED_AFTER || ! self::sameFile($held, @stat($path))
                || ! @rename($path, $path.'.abandoned')) {
                return false;
            }

            $handle = self::openLock($path);

            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);

                return false;
            }

            $this->abandonedSince = $since;
        }

        ftruncate($handle, 0);
        fwrite($handle, json_encode(['pid' => getmypid(), 'at' => time()])."\n");
        fflush($handle);
        $this->lock = $handle;

        return true;
    }

    public function unlock(): void
    {
        if ($this->lock !== null) {
            if (self::sameFile(fstat($this->lock), @stat($this->lockPath()))) {
                ftruncate($this->lock, 0);
            }

            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    /** When the abandoned lock that lock() set aside was taken (a Unix time), if it did. */
    public function abandonedLockSince(): ?int
    {
        return $this->abandonedSince;
    }

    private function lockPath(): string
    {
        return dirname($this->path()).'/state.lock';
    }

    /** @return resource */
    private static function openLock(string $path)
    {
        $handle = @fopen($path, 'c+');

        if ($handle === false) {
            throw new CoreUpdateException('The update lock file could not be opened.');
        }

        return $handle;
    }

    private function assertStillLocked(): void
    {
        if ($this->lock !== null && ! self::sameFile(fstat($this->lock), @stat($this->lockPath()))) {
            throw new UpdateInterruptedException('Another run took this update over after this one held its lock for over 30 minutes, so this one stops here.');
        }
    }

    /**
     * @param  array<int|string, int>|false  $a
     * @param  array<int|string, int>|false  $b
     */
    private static function sameFile(array|false $a, array|false $b): bool
    {
        return $a !== false && $b !== false && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
    }

    private function storagePath(string $relative): string
    {
        return $this->storage === null ? storage_path($relative) : $this->storage.'/'.$relative;
    }

    public static function validId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z/D', $id) === 1;
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
