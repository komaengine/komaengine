<?php

namespace App\Engine\Health;

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsSchema;
use App\Engine\Themes\ThemeManager;
use App\Engine\Trust\SignedDocument;
use App\Install\InstalledState;
use App\Media\MediaCdn;
use App\Media\MediaStorage;
use App\Media\MediaStorageStatus;
use App\Media\Migration\MediaMigrationState;
use App\Support\TrustedProxies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The readiness checks behind `koma:doctor` and the System Health page.
 */
final class ReadinessChecks
{
    public const MODES = ['bootstrap', 'operational'];

    /** The last bucket check, when media is not on the local disk. */
    private ?MediaStorageStatus $mediaStatus = null;

    public function __construct(
        private readonly InstalledState $installedState,
        private readonly PluginManager $plugins,
        private readonly Settings $settings,
        private readonly SignedDocument $signedDocuments,
        private readonly MediaStorage $media,
    ) {}

    /**
     * Warnings never make a site unready; they name something the operator
     * should change.
     *
     * `media_driver` means "media storage is configured and answers". The
     * local disk passes as before. A bucket gets MediaStorage's full check in
     * operational mode and its quick check in bootstrap mode, which the
     * container healthcheck runs every few seconds; Health may reuse a
     * recent full check ($cachedMediaCheck).
     *
     * @return array{mode: string, ready: bool, checks: array<string, bool>, pending?: list<string>, warnings?: list<string>}
     */
    public function run(string $mode, bool $cachedMediaCheck = false): array
    {
        $installed = $this->installedState->installed();
        // Before the web installer runs, a flat-file site has a reachable but
        // empty database: its migrations are pending, not failed.
        $migrationsPending = $mode === 'bootstrap' && ! $installed && $this->databaseIsEmpty();

        $checks = [
            'app_key' => $this->validApplicationKey(),
            'media_driver' => $this->mediaStorageReady($mode, $cachedMediaCheck),
            'database' => $this->databaseReady(),
            'migrations' => $migrationsPending || $this->migrationsReady(),
            'runtime_paths' => $this->runtimePathsReady(),
            'cache' => $this->cacheReady(),
            'storage_link' => $this->storageLinkReady(),
            'legacy_public_media_absent' => ! file_exists((string) config('installer.legacy_public_media_path'))
                && ! is_link((string) config('installer.legacy_public_media_path')),
        ];

        if ($mode === 'operational') {
            $checks['installed'] = $installed;
        }

        $result = [
            'mode' => $mode,
            'ready' => ! in_array(false, $checks, true),
            'checks' => $checks,
        ];

        if ($migrationsPending) {
            $result['pending'] = ['migrations'];
        }

        $warnings = [...$this->warnings(), ...($this->mediaStatus?->warningMessages() ?? [])];

        if (($problem = MediaCdn::problem(config('filesystems.media_cdn_url'))) !== null) {
            $warnings[] = "Media stays on this site's own address: {$problem}";
        }

        if (($problem = TrustedProxies::problem()) !== null) {
            $warnings[] = $problem;
        }

        if ($mode === 'operational' && ! $this->signedDocuments->available()) {
            $warnings[] = 'One-click updates and the directory need the PHP sodium extension.';
        }

        if ($mode === 'operational') {
            array_push($warnings, ...$this->installedExtensionWarnings());

            if (($migration = $this->mediaMigrationWarning()) !== null) {
                $warnings[] = $migration;
            }
        }

        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }

        return $result;
    }

    /**
     * An unfinished media migration, and above all one holding the media
     * write freeze, which pauses every upload and deletion until it ends.
     */
    private function mediaMigrationWarning(): ?string
    {
        try {
            $migration = MediaMigrationState::current();
        } catch (Throwable) {
            return null;
        }

        if ($migration === null || $migration->finished()) {
            return null;
        }

        $target = MediaStorage::summarize((array) $migration->get('target'));
        $step = $migration->phase().(is_string($migration->get('error')) ? ', stopped: '.$migration->get('error') : '');

        if (($since = $migration->frozenAt()) !== null) {
            $next = $migration->phase() === 'switch' && $migration->get('waiting')
                ? 'Switch MEDIA_DISK_DRIVER, then choose Finish under Settings → Media & Storage or run php artisan koma:media:migrate --finish (or --abort)'
                : 'Follow it under Settings → Media & Storage; if it stopped, resume it there or with php artisan koma:media:migrate --resume (or --abort before it switches)';

            return 'Media changes (uploads and deletions) have been paused for '.self::age(time() - $since)
                ." while media moves to {$target} (step: {$step}). {$next}.";
        }

        return "A media move to {$target} is unfinished (step: {$step}). Follow it under Settings → Media & Storage, or run php artisan koma:media:migrate --resume (or --abort).";
    }

    private static function age(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        if ($minutes < 1) {
            return 'under a minute';
        }
        if ($minutes < 120) {
            return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
        }
        $hours = intdiv($minutes, 60);

        return $hours < 48 ? "{$hours} hours" : intdiv($hours, 24).' days';
    }

    /** The bucket check behind the last run's `media_driver`; null on the local disk. */
    public function mediaStatus(): ?MediaStorageStatus
    {
        return $this->mediaStatus;
    }

    private function mediaStorageReady(string $mode, bool $cached): bool
    {
        $this->mediaStatus = null;

        if ($this->media->isLocal()) {
            // Settings moved media into a bucket, but MEDIA_S3_* values in the
            // environment have since taken the choice from Settings, with
            // MEDIA_DISK_DRIVER=local: the site would read an empty folder.
            if (MediaStorage::managedBy() === MediaStorage::ENVIRONMENT && $this->settingsChoseBucket()) {
                $this->mediaStatus = MediaStorageStatus::failed('settings_bucket_ignored');

                return false;
            }

            return true;
        }

        try {
            $this->mediaStatus = $this->media->check(full: $mode === 'operational', cached: $cached);
        } catch (Throwable) {
            $this->mediaStatus = MediaStorageStatus::failed('unexpected');
        }

        return $this->mediaStatus->ready;
    }

    private function settingsChoseBucket(): bool
    {
        try {
            return $this->settings->get(MediaStorage::DISK_SETTING) === MediaStorage::S3;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private function warnings(): array
    {
        try {
            $seriesBase = trim((string) $this->settings->get('permalink_series_base', 'series'), '/');
        } catch (Throwable) {
            return [];
        }

        if (! in_array($seriesBase, SettingsSchema::RESERVED_SERIES_BASES, true)) {
            return [];
        }

        return ["The series permalink base \"{$seriesBase}\" is reserved for Koma's own pages, so some series URLs may not open. Choose another under Settings → Permalinks."];
    }

    /**
     * Installed plugins and themes live under storage/app/extensions. They
     * hold PHP, so that folder must never be inside the public web folder, and
     * installing needs it to be writable unless installs are turned off.
     *
     * @return list<string>
     */
    private function installedExtensionWarnings(): array
    {
        $warnings = [];
        $public = realpath(public_path());

        foreach ([$this->plugins->installedPath(), app(ThemeManager::class)->installedPath()] as $root) {
            $existing = $root;
            while (! file_exists($existing) && dirname($existing) !== $existing) {
                $existing = dirname($existing);
            }

            $resolved = realpath($existing);

            if ($public !== false && $resolved !== false
                && ($resolved === $public || str_starts_with($resolved, $public.DIRECTORY_SEPARATOR))) {
                $warnings[] = "Installed extensions in {$root} are inside the public web folder, so their PHP files can be requested directly. Move storage/ out of public/.";
            }

            // The nearest existing folder must be one Koma can create the root in.
            if ((bool) config('koma.extensions.installs', true) && ! (is_dir($existing) && is_writable($existing))) {
                $warnings[] = "KomaEngine cannot write to {$root}, so plugins and themes cannot be installed from the admin. Give the PHP user ownership of storage/app, or set KOMA_EXTENSION_INSTALLS=false.";
            }
        }

        return array_values(array_unique($warnings));
    }

    private function validApplicationKey(): bool
    {
        $key = (string) config('app.key', '');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return $decoded !== false && strlen($decoded) === 32;
        }

        return strlen($key) === 32;
    }

    private function databaseReady(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function databaseIsEmpty(): bool
    {
        try {
            DB::select('select 1');

            return ! Schema::hasTable('migrations');
        } catch (Throwable) {
            return false;
        }
    }

    private function migrationsReady(): bool
    {
        try {
            if (! Schema::hasTable('migrations')) {
                return false;
            }

            $ran = DB::table('migrations')->pluck('migration')->all();
            $expected = collect(File::files(database_path('migrations')))
                ->map(fn ($file) => pathinfo($file->getFilename(), PATHINFO_FILENAME))
                ->all();

            // Enabled plugins' migrations run with core's, so one still
            // pending is reported here too.
            foreach ($this->plugins->migrationPaths() as $path) {
                foreach (File::glob($path.'/*_*.php') as $file) {
                    $expected[] = pathinfo($file, PATHINFO_FILENAME);
                }
            }

            return array_diff($expected, $ran) === [];
        } catch (Throwable) {
            return false;
        }
    }

    private function runtimePathsReady(): bool
    {
        foreach ($this->runtimePaths() as $path) {
            try {
                File::ensureDirectoryExists($path);
                $probe = $path.'/.koma-doctor-'.str()->uuid();

                if (File::put($probe, 'ready') === false
                    || File::get($probe) !== 'ready'
                    || ! File::delete($probe)) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }

    private function cacheReady(): bool
    {
        $key = 'koma.doctor.'.str()->uuid();

        try {
            Cache::put($key, 'ready', 30);
            $ready = Cache::get($key) === 'ready';
            Cache::forget($key);

            return $ready;
        } catch (Throwable) {
            return false;
        }
    }

    private function storageLinkReady(): bool
    {
        $link = (string) config('installer.public_storage_link', public_path('storage'));
        $target = (string) config('installer.public_storage_target', storage_path('app/public'));

        $resolved = realpath($link);

        // A dangling link and a missing target both resolve to false; that is
        // a broken link, not a matching one.
        return is_link($link) && $resolved !== false && $resolved === realpath($target);
    }

    /**
     * @return list<string>
     */
    private function runtimePaths(): array
    {
        return array_values(array_filter([
            storage_path('framework/cache'),
            storage_path('framework/sessions'),
            storage_path('framework/views'),
            storage_path('logs'),
            // A bucket site keeps no media here; the bucket check covers it.
            $this->media->isLocal() ? storage_path('app/media') : null,
            storage_path('app/private'),
            storage_path('app/archive-import-temp'),
            base_path('bootstrap/cache'),
        ]));
    }
}
