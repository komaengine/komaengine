<?php

namespace App\Engine\Health;

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsSchema;
use App\Engine\Themes\ThemeManager;
use App\Engine\Trust\SignedDocument;
use App\Install\InstalledState;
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

    public function __construct(
        private readonly InstalledState $installedState,
        private readonly PluginManager $plugins,
        private readonly Settings $settings,
        private readonly SignedDocument $signedDocuments,
    ) {}

    /**
     * Warnings never make a site unready; they name something the operator
     * should change.
     *
     * @return array{mode: string, ready: bool, checks: array<string, bool>, pending?: list<string>, warnings?: list<string>}
     */
    public function run(string $mode): array
    {
        $installed = $this->installedState->installed();
        // Before the web installer runs, a flat-file site has a reachable but
        // empty database: its migrations are pending, not failed.
        $migrationsPending = $mode === 'bootstrap' && ! $installed && $this->databaseIsEmpty();

        $checks = [
            'app_key' => $this->validApplicationKey(),
            'media_driver' => config('filesystems.disks.media.driver') === 'local',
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

        $warnings = $this->warnings();

        if ($mode === 'operational' && ! $this->signedDocuments->available()) {
            $warnings[] = 'One-click updates and the directory need the PHP sodium extension.';
        }

        if ($mode === 'operational') {
            array_push($warnings, ...$this->installedExtensionWarnings());
        }

        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }

        return $result;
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
        return [
            storage_path('framework/cache'),
            storage_path('framework/sessions'),
            storage_path('framework/views'),
            storage_path('logs'),
            storage_path('app/media'),
            storage_path('app/private'),
            storage_path('app/archive-import-temp'),
            base_path('bootstrap/cache'),
        ];
    }
}
