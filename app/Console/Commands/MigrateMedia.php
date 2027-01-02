<?php

namespace App\Console\Commands;

use App\Media\MediaStorage;
use App\Media\Migration\MediaMigrationFailed;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaMigrator;
use Illuminate\Console\Command;

class MigrateMedia extends Command
{
    protected $signature = 'koma:media:migrate
        {--to= : Where media goes: bucket (the MEDIA_S3_* bucket) or local (storage/app/media)}
        {--dry-run : Show what the migration would move, and change nothing}
        {--resume : Continue the unfinished migration}
        {--abort : Cancel the unfinished migration before it switches; the site keeps its current storage}
        {--finish : Complete the migration after MEDIA_DISK_DRIVER has been changed and KomaEngine restarted}
        {--prune-source : Show the old copy a finished migration left}
        {--confirm-prune : With --prune-source, remove that old copy}
        {--json : Print the result as JSON}';

    protected $description = 'Move media between the local media folder and an S3-compatible bucket while the site stays readable';

    private float $printedAt = 0.0;

    public function handle(MediaMigrator $migrator): int
    {
        $to = $this->option('to');
        $actions = array_keys(array_filter([
            'start' => is_string($to) && ! $this->option('dry-run'),
            'dry-run' => (bool) $this->option('dry-run'),
            'resume' => (bool) $this->option('resume'),
            'abort' => (bool) $this->option('abort'),
            'finish' => (bool) $this->option('finish'),
            'prune' => (bool) $this->option('prune-source'),
        ]));

        if (count($actions) !== 1 || ($actions[0] === 'dry-run' && ! is_string($to))
            || ($this->option('confirm-prune') && $actions[0] !== 'prune')
            || (is_string($to) && ! in_array($actions[0], ['start', 'dry-run'], true))) {
            return $this->usage('Choose one: --to=bucket|local (with --dry-run to preview), --resume, --finish, --abort, or --prune-source (with --confirm-prune to remove).');
        }
        if (is_string($to) && ! in_array($to, ['bucket', 'local'], true)) {
            return $this->usage('--to must be bucket or local.');
        }

        if (! $this->option('json')) {
            $migrator->onProgress($this->progress(...));
        }

        try {
            return match ($actions[0]) {
                'dry-run' => $this->plan($migrator->plan($to)),
                'start' => $this->outcome($migrator, $migrator->start($to)),
                'resume' => $this->outcome($migrator, $migrator->resume()),
                'finish' => $this->outcome($migrator, $migrator->finish()),
                'abort' => $this->aborted($migrator->abort()),
                'prune' => $this->pruned($migrator->prune((bool) $this->option('confirm-prune')), (bool) $this->option('confirm-prune')),
            };
        } catch (MediaMigrationFailed $failure) {
            $state = MediaMigrationState::current();

            if ($this->option('json')) {
                $this->json(['result' => 'failed', 'code' => $failure->problem, 'message' => $failure->getMessage(),
                    'migration' => $state?->toArray()]);
            } else {
                $this->error($failure->getMessage());
            }

            return $failure->problem === 'usage' ? self::INVALID : self::FAILURE;
        }
    }

    /** @param  array<string, mixed>  $plan */
    private function plan(array $plan): int
    {
        if ($this->option('json')) {
            $this->json(['result' => 'dry_run', 'plan' => $plan]);

            return self::SUCCESS;
        }

        $this->line("Dry run: nothing was changed.\n");
        $this->line("From: {$plan['source_summary']}");
        $this->line("To:   {$plan['target_summary']}".($plan['target_state'] === 'reused'
            ? " (holds {$plan['target_objects']} of this site's files from an earlier migration; they are copied over, and those the site no longer has are removed)"
            : ' (empty)'));
        $this->line('Media: '.$this->count($plan['objects'], 'file').', '.self::bytes($plan['bytes']));
        $this->line('Files the database refers to: '.$plan['references']
            .($plan['missing_references'] > 0 ? " ({$plan['missing_references']} missing already; they stay missing)" : ''));
        $this->line('Bucket downloads: about '.self::bytes($plan['bucket_download_bytes'])
            .($plan['direction'] === 'bucket' ? ' (each file read back after the copy, and again in verify)' : ''));
        $this->line('Switch: '.($plan['managed_by'] === 'environment'
            ? 'you change MEDIA_DISK_DRIVER and restart KomaEngine when the copy is verified; media changes are paused until then'
            : 'automatic, once the copy is verified'));

        return self::SUCCESS;
    }

    private function outcome(MediaMigrator $migrator, MediaMigrationState $state): int
    {
        $target = MediaStorage::summarize((array) $state->get('target'));
        $source = MediaStorage::summarize((array) $state->get('source'));

        if ($state->phase() === 'completed') {
            $next = ['php artisan koma:media:migrate --prune-source'];
            if ($this->option('json')) {
                $this->json(['result' => 'completed', 'migration' => $state->toArray(), 'next' => $next]);
            } else {
                $this->info("Media now on {$target}: ".$this->count((int) $state->get('objects'), 'file')
                    .', '.self::bytes((int) $state->get('bytes')).' verified. Media changes are open again.');
                $this->line("The old copy stays on {$source} until you remove it: php artisan koma:media:migrate --prune-source");
            }

            return self::SUCCESS;
        }

        if ($state->phase() === 'switch' && $state->get('waiting')) {
            $steps = $migrator->switchInstructions($state);
            if ($this->option('json')) {
                $this->json(['result' => 'waiting_for_switch', 'migration' => $state->toArray(), 'next' => $steps]);
            } else {
                $this->info("Every file is copied to {$target}, and every copy is verified.");
                $this->warn('Media changes stay paused until the switch is finished. Readers are not affected.');
                $this->line('To switch:');
                foreach ($steps as $step) {
                    $this->line("  {$step}");
                }
                $this->line('To cancel instead and keep '.$source.': php artisan koma:media:migrate --abort');
            }

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->json(['result' => 'stopped', 'migration' => $state->toArray(), 'next' => ['php artisan koma:media:migrate --resume']]);
        } else {
            $this->warn('The migration stopped at step '.$state->phase().'. Run php artisan koma:media:migrate --resume to continue.');
        }

        return self::SUCCESS;
    }

    private function aborted(MediaMigrationState $state): int
    {
        if ($this->option('json')) {
            $this->json(['result' => 'aborted', 'migration' => $state->toArray()]);
        } else {
            $this->info('Migration cancelled. Media stays on '.MediaStorage::summarize((array) $state->get('source'))
                .', and media changes are open again.');
            $this->line('What was already copied stays on '.MediaStorage::summarize((array) $state->get('target'))
                .'; a later migration to it reuses it.');
        }

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $result */
    private function pruned(array $result, bool $confirmed): int
    {
        $state = MediaMigrationState::current();
        $source = MediaStorage::summarize((array) $state?->get('source'));

        if ($this->option('json')) {
            $this->json(['result' => $confirmed ? 'pruned' : 'prune_preview', 'prune' => $result, 'migration' => $state?->toArray()]);
        } elseif (! $confirmed) {
            $this->line("The old copy on {$source}: ".$this->count($result['objects'], 'file').', '.self::bytes($result['bytes']).'.');
            foreach ($result['sample'] as $key) {
                $this->line("  {$key}");
            }
            $this->line('Nothing was removed. Each file is removed only after its copy on the media disk is read back and matches. To remove them:');
            $this->line('  php artisan koma:media:migrate --prune-source --confirm-prune');
        } else {
            $this->info("Removed {$result['removed']} of {$result['objects']} files (".self::bytes($result['removed_bytes'])
                .") from {$source}.");
            if ($result['skipped'] !== []) {
                $this->warn(count($result['skipped']).' files were kept because their copy on the media disk is gone or did not match, for example: '
                    .implode(', ', array_slice($result['skipped'], 0, 5)));
            }
        }

        return self::SUCCESS;
    }

    private function progress(string $phase, MediaMigrationState $state, int $done, int $bytes): void
    {
        $now = microtime(true);
        $labels = ['plan' => 'Preparing the target', 'copy' => 'Copying', 'freeze' => 'Pausing media changes',
            'delta' => 'Copying the last changes', 'verify' => 'Verifying every copy', 'switch' => 'Switching storage',
            'restart' => 'Restarting queue workers', 'unfreeze' => 'Opening media changes'];

        if ($done === 0) {
            $this->line(($labels[$phase] ?? $phase).'...');
            $this->printedAt = $now;
        } elseif ($now - $this->printedAt >= 5.0) {
            $this->line('  '.$this->count($done, 'file').', '.self::bytes($bytes)
                .($phase === 'copy' ? ' of '.self::bytes((int) $state->get('bytes')) : ''));
            $this->printedAt = $now;
        }
    }

    private function usage(string $message): int
    {
        if ($this->option('json')) {
            $this->json(['result' => 'failed', 'code' => 'usage', 'message' => $message]);
        } else {
            $this->error($message);
        }

        return self::INVALID;
    }

    /** @param  array<string, mixed>  $values */
    private function json(array $values): void
    {
        $this->line(json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function count(int $count, string $noun): string
    {
        return number_format($count).' '.$noun.($count === 1 ? '' : 's');
    }

    private static function bytes(int $bytes): string
    {
        $units = ['bytes', 'KB', 'MB', 'GB', 'TB'];
        $unit = 0;
        $value = (float) $bytes;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return $unit === 0 ? "{$bytes} bytes" : number_format($value, 1).' '.$units[$unit];
    }
}
