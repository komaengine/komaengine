<?php

namespace App\Jobs;

use App\Engine\Settings\SettingsConfigBridge;
use App\Media\Migration\MediaMigrationFailed;
use App\Media\Migration\MediaMigrationRunner;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaMigrator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * A media move started from Settings → Media & Storage, run by the engine
 * behind koma:media:migrate (MediaMigrator) in time-boxed batches on the
 * default queue. Each batch works for koma.media_migration.batch_seconds,
 * saves its progress, and queues the next, so none comes near a worker's
 * timeout; the freeze, switch, worker restart, and unfreeze happen inside
 * these batches exactly as in the command. The engine's lock keeps it to one
 * run at a time, the command's included.
 *
 * The batches of one chain share a token (MediaMigrationRunner). Resume
 * starts a new chain, so a batch of an older one, such as one a killed
 * worker hands back much later, does nothing.
 */
class MigrateMediaStorage implements ShouldQueue
{
    use Queueable;

    public const RESUME = 'resume';

    public const FINISH = 'finish';

    public const PRUNE = 'prune';

    /** Does nothing: the queue heartbeat it leaves shows a worker is there. */
    public const PING = 'ping';

    /** The longest batch, reached only after batches that got nothing done. */
    public const MAX_BATCH_SECONDS = 900;

    /** Seconds before trying again while another run holds the migration lock. */
    public const BUSY_RETRY_SECONDS = 15;

    /** A batch a stopped worker hands back runs again; the engine resumes safely. */
    public int $tries = 3;

    /** The longest batch plus one large object's transfer (MediaStorage::TRANSFER_TIMEOUT). */
    public int $timeout = 1800;

    public function __construct(
        public string $action,
        public string $migrationId = '',
        public string $token = '',
        public ?int $seconds = null,
    ) {
        $this->onQueue('default');
    }

    public function handle(MediaMigrator $migrator, MediaMigrationRunner $runner): void
    {
        if ($this->action === self::PING) {
            return;
        }

        // A worker applies Settings once, when it starts; the bucket was
        // likely saved after that, just before the move.
        app(SettingsConfigBridge::class)->apply();

        $sync = $this->job === null || $this->job instanceof SyncJob;
        $seconds = $this->seconds ?? max(1, (int) config('koma.media_migration.batch_seconds', 60));

        while (true) {
            if (! $runner->owns($this->token)) {
                return;
            }
            if (! $this->applies(MediaMigrationState::current())) {
                $runner->ended($this->token);

                return;
            }
            if ($runner->abortRequested($this->migrationId)) {
                $this->abort($migrator, $runner, $sync, $seconds);

                return;
            }

            $runner->beat($this->token, force: true);
            $migrator->onProgress(fn () => $runner->beat($this->token));
            $before = $this->progress();

            try {
                $until = microtime(true) + $seconds;
                $more = match ($this->action) {
                    self::PRUNE => ! $migrator->prune(true, $until)['complete'],
                    self::FINISH => $this->continues($migrator->finish($until)),
                    default => $this->continues($migrator->resume($until)),
                };
            } catch (MediaMigrationFailed $failure) {
                if ($failure->problem === 'busy' && ! $sync) {
                    $this->next($this->action, $seconds, self::BUSY_RETRY_SECONDS);

                    return;
                }

                // The engine recorded a stop inside a run in the state; the
                // outcome carries it and any refusal before one.
                $runner->ended($this->token, $failure->problem === 'nothing' ? null : $failure->problem, $failure->getMessage());

                return;
            } finally {
                $migrator->onProgress(null);
            }

            if ($runner->abortRequested($this->migrationId)) {
                $this->abort($migrator, $runner, $sync, $seconds);

                return;
            }
            if (! $more) {
                $runner->ended($this->token);

                return;
            }

            // Listing a large bucket can take a whole batch; the next gets longer.
            if ($this->progress() === $before) {
                $seconds = min(self::MAX_BATCH_SECONDS, $seconds * 2);
            }
            $this->action = $this->action === self::PRUNE ? self::PRUNE : self::RESUME;

            if (! $sync) {
                $this->next($this->action, $seconds);

                return;
            }
            // A synchronous queue would run the next job inside this one; carry on here instead.
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->action === self::PING) {
            return;
        }

        app(MediaMigrationRunner::class)->ended($this->token, 'job_stopped',
            'The queue worker stopped a batch of the move before it finished. Resume continues from where it stopped.');
    }

    /** Whether the recorded migration is still the one this chain works on, with work left. */
    private function applies(?MediaMigrationState $state): bool
    {
        if ($state === null || $state->id() !== $this->migrationId) {
            return false;
        }

        return $this->action === self::PRUNE ? $state->phase() === 'completed' : ! $state->finished();
    }

    /** More to do: not finished, and not waiting for the operator to change the environment. */
    private function continues(MediaMigrationState $state): bool
    {
        return ! $state->finished() && ! ($state->phase() === 'switch' && $state->get('waiting'));
    }

    /** @return list<mixed> what changes when a batch gets anything done */
    private function progress(): array
    {
        $state = MediaMigrationState::current();

        return array_map(fn (string $key) => $state?->get($key),
            ['phase', 'copied', 'removed', 'verified', 'verify_round', 'delta_rounds', 'pruned']);
    }

    /** An abort asked for while a batch held the lock, done between batches. */
    private function abort(MediaMigrator $migrator, MediaMigrationRunner $runner, bool $sync, int $seconds): void
    {
        try {
            $migrator->abort();
            $runner->clearAbort();
            $runner->ended($this->token);
        } catch (MediaMigrationFailed $failure) {
            if ($failure->problem === 'busy' && ! $sync) {
                $this->next($this->action, $seconds, self::BUSY_RETRY_SECONDS);

                return;
            }

            // Too late (it switched) or nothing left to abort: say so once.
            $runner->clearAbort();
            $runner->ended($this->token, $failure->problem === 'nothing' ? null : $failure->problem, $failure->getMessage());
        }
    }

    private function next(string $action, int $seconds, int $delay = 0): void
    {
        $job = (new self($action, $this->migrationId, $this->token, $seconds))->onConnection($this->job?->getConnectionName());

        Bus::dispatch($delay > 0 ? $job->delay($delay) : $job);
    }
}
