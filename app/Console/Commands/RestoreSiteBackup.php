<?php

namespace App\Console\Commands;

use App\Recovery\SiteBackupException;
use App\Recovery\SiteBackupRestorePlan;
use App\Recovery\SiteBackupRestorer;
use Illuminate\Console\Command;

class RestoreSiteBackup extends Command
{
    protected $signature = 'koma:site-backup:restore
        {backup : Absolute published full-site backup directory}
        {--target-root= : Absolute new directory beneath an existing isolated writable parent}
        {--database-credentials= : Absolute mode-0600 client credentials file for an isolated MySQL/MariaDB target}
        {--database-target= : Explicit empty MySQL/MariaDB target database name}
        {--media-target=local : Where media goes: local (the target root\'s storage/app/media) or bucket (an empty bucket prefix)}
        {--media-credentials= : Absolute mode-0600 file with the MEDIA_S3_* values of the empty bucket prefix, for --media-target=bucket}
        {--force : Publish the verified restore into the isolated target root}';

    protected $description = 'Inspect or explicitly restore a verified site backup into isolated filesystem and database targets';

    public function handle(SiteBackupRestorer $restorer): int
    {
        $targetRoot = $this->option('target-root');
        if (! is_string($targetRoot) || $targetRoot === '') {
            $this->error('The --target-root option is required.');

            return self::INVALID;
        }

        $mediaTarget = $this->option('media-target');
        $mediaCredentials = $this->option('media-credentials');

        try {
            $plan = $this->option('force')
                ? $restorer->restore(
                    (string) $this->argument('backup'),
                    $targetRoot,
                    true,
                    $this->option('database-credentials'),
                    $this->option('database-target'),
                    is_string($mediaTarget) ? $mediaTarget : null,
                    is_string($mediaCredentials) ? $mediaCredentials : null,
                )
                : $restorer->inspect(
                    (string) $this->argument('backup'),
                    $targetRoot,
                    $this->option('database-credentials'),
                    $this->option('database-target'),
                    is_string($mediaTarget) ? $mediaTarget : null,
                    is_string($mediaCredentials) ? $mediaCredentials : null,
                );
        } catch (SiteBackupException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->displayPlan($plan);
        if (! $this->option('force')) {
            $this->warn('Inspection only. No target files were written. Re-run with --force to publish this isolated restore.');

            return self::SUCCESS;
        }

        $this->info('Verified site backup restored into the isolated target.');
        $this->line('Target: '.$plan->targetRoot);
        $this->line($plan->mediaBucket === null
            ? 'Media: in the target\'s storage/app/media, and the restored database names no media bucket and keeps no bucket settings. Start the restored site with MEDIA_DISK_DRIVER=local.'
            : 'Media: uploaded to '.$plan->mediaBucket->summary().' with a new marker, which the restored database\'s media binding names; the source site\'s bucket settings were removed from it. '
                .'Before the restored site first starts, set its MEDIA_DISK_DRIVER=s3 and MEDIA_S3_* values to this bucket and prefix, never the source site\'s; '
                .'or, where the environment leaves storage to Settings, enter them under Settings → Media & Storage, where the check fails until then.');

        return self::SUCCESS;
    }

    private function displayPlan(SiteBackupRestorePlan $plan): void
    {
        $this->line('Verified backup: '.$plan->backup->path);
        $this->line('Planned target: '.$plan->targetRoot);
        $this->line('Media target: '.($plan->mediaBucket === null
            ? 'local (the target\'s storage/app/media); any bucket binding and bucket settings in the restored database are removed'
            : $plan->mediaBucket->summary().', empty'));
        $this->table(
            ['Action', 'Source', 'Target'],
            array_map(
                fn (array $action): array => [$action['action'], $action['source'] ?? '—', $action['target']],
                $plan->actions,
            ),
        );
    }
}
