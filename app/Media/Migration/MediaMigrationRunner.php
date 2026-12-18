<?php

namespace App\Media\Migration;

use App\Jobs\MigrateMediaStorage;
use App\Media\MediaStorage;
use Illuminate\Contracts\Cache\Repository;
use Throwable;

/**
 * The queued side of a media move started from Settings (S10): which chain
 * of MigrateMediaStorage batches runs it, when that chain last showed it is
 * alive, how it ended, and an abort asked for while a batch held the lock.
 * The migration itself, its phase, counts, and freeze, stay in
 * MediaMigrationState; this adds only what Settings needs to tell queued
 * from running from stalled.
 *
 * Each record lives in its own cache key, as Heartbeats does: Settings
 * writes clear the settings cache, and a batch writes its heartbeat every
 * few seconds. Only dispatch() writes the chain's token, so a batch's
 * heartbeat never overwrites a newer chain.
 */
final class MediaMigrationRunner
{
    private const CHAIN_KEY = 'koma:media-migration:chain';

    private const BEAT_KEY = 'koma:media-migration:beat';

    private const OUTCOME_KEY = 'koma:media-migration:outcome';

    private const ABORT_KEY = 'koma:media-migration:abort';

    /** Seconds between a batch's heartbeats while it works. */
    private const BEAT_EVERY = 5;

    /** Seconds without a heartbeat or saved progress before a running move counts as stalled. */
    public const STALL_AFTER = 180;

    /** Seconds a queued batch may wait before Settings says no worker has taken it. */
    public const QUEUE_WAIT = 60;

    /** Seconds after its last saved progress that a move nobody queued (the command) counts as running. */
    private const COMMAND_RECENT = 30;

    /** Step names as the command prints them. */
    public const STEPS = [
        'plan' => 'Preparing the target',
        'copy' => 'Copying',
        'freeze' => 'Pausing media changes',
        'delta' => 'Copying the last changes',
        'verify' => 'Verifying every copy',
        'switch' => 'Switching storage',
        'restart' => 'Restarting queue workers',
        'unfreeze' => 'Opening media changes',
        'completed' => 'Finished',
        'aborted' => 'Cancelled',
    ];

    private float $beatAt = 0.0;

    public function __construct(private readonly Repository $cache) {}

    /**
     * Queues a new chain of batches for the migration: resume, finish, or
     * prune. A chain already queued or running for it stops at its next
     * batch.
     */
    public function dispatch(string $action, string $migrationId): void
    {
        $token = bin2hex(random_bytes(8));
        $this->write(self::CHAIN_KEY, ['migration' => $migrationId, 'action' => $action, 'token' => $token, 'queued_at' => now()->getTimestamp()]);
        $this->forget(self::OUTCOME_KEY);

        MigrateMediaStorage::dispatch($action, $migrationId, $token);
    }

    /** Queues a job that does nothing, so the next queue heartbeat shows a worker is there. Returns when. */
    public function ping(): int
    {
        $at = now()->getTimestamp();
        MigrateMediaStorage::dispatch(MigrateMediaStorage::PING);

        return $at;
    }

    /**
     * Whether a batch of this chain may run: its token is the newest. With
     * no record (a cleared cache) the batch carries on; the engine's lock
     * still keeps it to one run at a time.
     */
    public function owns(string $token): bool
    {
        $chain = $this->read(self::CHAIN_KEY);

        return $chain === null || $chain['token'] === $token;
    }

    /** A batch of the chain is working; at most every few seconds unless $force. */
    public function beat(string $token, bool $force = false): void
    {
        $now = microtime(true);
        if (! $force && $now - $this->beatAt < self::BEAT_EVERY) {
            return;
        }
        $this->beatAt = $now;

        $beat = $this->read(self::BEAT_KEY);
        $this->write(self::BEAT_KEY, [
            'token' => $token,
            'started_at' => ($beat['token'] ?? null) === $token ? ($beat['started_at'] ?? now()->getTimestamp()) : now()->getTimestamp(),
            'at' => now()->getTimestamp(),
        ]);
    }

    /** The chain stopped: done, waiting for the operator, or with a fixed message. */
    public function ended(string $token, ?string $code = null, ?string $message = null): void
    {
        $chain = $this->read(self::CHAIN_KEY);
        if ($chain !== null && $chain['token'] !== $token) {
            return;
        }

        $this->write(self::OUTCOME_KEY, ['token' => $token, 'migration' => $chain['migration'] ?? null,
            'action' => $chain['action'] ?? null, 'code' => $code, 'message' => $message, 'at' => now()->getTimestamp()]);
    }

    public function requestAbort(string $migrationId): void
    {
        $this->write(self::ABORT_KEY, ['migration' => $migrationId, 'at' => now()->getTimestamp()]);
    }

    public function abortRequested(string $migrationId): bool
    {
        return ($this->read(self::ABORT_KEY)['migration'] ?? null) === $migrationId;
    }

    public function clearAbort(): void
    {
        $this->forget(self::ABORT_KEY);
    }

    /**
     * The migration on record and what is running it, for Settings, Health,
     * and the admin banner; null when no migration was ever started. Names
     * the two sides only as MediaStorage summarizes them.
     *
     * @return array<string, mixed>|null
     */
    public function status(?MediaMigrationState $state = null): ?array
    {
        $state ??= MediaMigrationState::current();
        if ($state === null) {
            return null;
        }

        $now = now()->getTimestamp();
        $chain = $this->read(self::CHAIN_KEY);
        $chain = ($chain['migration'] ?? null) === $state->id() ? $chain : null;
        $beat = $chain !== null ? $this->read(self::BEAT_KEY) : null;
        $beat = ($beat['token'] ?? null) === ($chain['token'] ?? false) ? $beat : null;
        $outcome = $chain !== null ? $this->read(self::OUTCOME_KEY) : null;
        $outcome = ($outcome['token'] ?? null) === ($chain['token'] ?? false) ? $outcome : null;

        $updated = (int) $state->get('updated_at', 0);
        $waiting = $state->phase() === 'switch' && (bool) $state->get('waiting');
        $error = is_string($state->get('error')) ? $state->get('error') : null;
        $lastSeen = max($updated, (int) ($beat['at'] ?? 0));
        $running = $state->phase() === 'completed' ? ($chain['action'] ?? null) === MigrateMediaStorage::PRUNE : ! $state->finished();

        $activity = match (true) {
            $chain !== null && $outcome === null && $running => match (true) {
                $beat === null => 'queued',
                $now - $lastSeen <= self::STALL_AFTER => 'running',
                default => 'stalled',
            },
            ! $state->finished() && ! $waiting && $error === null && $now - $updated <= self::COMMAND_RECENT => 'running',
            default => 'idle',
        };

        return [
            'id' => $state->id(),
            'direction' => $state->direction(),
            'source' => MediaStorage::summarize((array) $state->get('source')),
            'target' => MediaStorage::summarize((array) $state->get('target')),
            'managed_by' => (string) $state->get('managed_by'),
            'phase' => $state->phase(),
            'step' => self::STEPS[$state->phase()] ?? $state->phase(),
            'finished' => $state->finished(),
            'waiting_for_switch' => $waiting,
            'frozen_since' => $state->frozenAt(),
            'objects' => (int) $state->get('objects'),
            'bytes' => (int) $state->get('bytes'),
            'copied' => (int) $state->get('copied'),
            'copied_bytes' => (int) $state->get('copied_bytes'),
            'verified' => (int) $state->get('verified'),
            'verified_bytes' => (int) $state->get('verified_bytes'),
            'pruned' => (int) $state->get('pruned'),
            'pruned_bytes' => (int) $state->get('pruned_bytes'),
            'pruned_at' => is_int($state->get('pruned_at')) ? $state->get('pruned_at') : null,
            'started_at' => (int) $state->get('started_at'),
            'finished_at' => is_int($state->get('finished_at')) ? $state->get('finished_at') : null,
            'error_code' => $error,
            'error' => $error === null ? null : (is_string($state->get('error_message')) ? $state->get('error_message')
                : 'The move stopped at step '.$state->phase().' ('.$error.').'),
            'activity' => $activity,
            'action' => $chain['action'] ?? null,
            'queued_at' => $chain['queued_at'] ?? null,
            'last_seen' => $lastSeen,
            // A refusal outside a run (finish before the switch, for one) is
            // not in the state; the chain's outcome has it.
            'outcome' => $outcome !== null && $outcome['code'] !== null && $outcome['code'] !== $error
                ? ['code' => $outcome['code'], 'message' => $outcome['message'], 'action' => $outcome['action']] : null,
        ];
    }

    /** @return array<string, mixed>|null */
    private function read(string $key): ?array
    {
        try {
            $value = $this->cache->get($key);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        return is_array($value) && (isset($value['token']) || isset($value['migration'])) ? $value : null;
    }

    /** @param  array<string, mixed>  $value */
    private function write(string $key, array $value): void
    {
        // What runs the move must never fail because its bookkeeping did.
        try {
            $this->cache->forever($key, $value);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function forget(string $key): void
    {
        try {
            $this->cache->forget($key);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
