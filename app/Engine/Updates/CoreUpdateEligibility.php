<?php

namespace App\Engine\Updates;

use App\Engine\Health\BuildIdentity;
use App\Engine\Health\Heartbeats;
use App\Media\Watermark\LibraryMarker;
use App\Models\SeriesArchiveImport;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Throwable;

/**
 * Whether this site can update itself, as a checklist: each condition with
 * whether it holds, what was found, and how to fix it. The website's PHP
 * facts come from the request that shows the Updates page and cron's from
 * CliFacts, because the update itself runs from cron.
 *
 * Read-only: nothing here changes the site or makes a request.
 */
class CoreUpdateEligibility
{
    public const WEB_FACTS_KEY = 'koma:update-web-facts';

    /** The scheduler heartbeat must be this fresh. */
    public const HEARTBEAT_MINUTES = 5;

    /** Free disk needed: this many copies of the package, plus the database snapshot. */
    public const PACKAGE_COPIES = 3;

    public function __construct(
        private readonly CliFacts $cli,
        private readonly CoreUpdateFeed $feed,
        private readonly Heartbeats $heartbeats,
        private readonly Repository $cache,
    ) {}

    /**
     * The website's facts from this request, kept for koma:update:status.
     *
     * @return array<string, mixed>
     */
    public function recordWebFacts(): array
    {
        $facts = [
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
            ...CliFacts::process(),
            'opcache' => self::opcache(),
            'free_bytes' => CliFacts::freeBytes(dirname(base_path())),
        ];
        $this->cache->forever(self::WEB_FACTS_KEY, $facts);

        return $facts;
    }

    /** @return array<string, mixed>|null the website's facts from the last time the Updates page was shown */
    public function storedWebFacts(): ?array
    {
        $facts = $this->cache->get(self::WEB_FACTS_KEY);

        return is_array($facts) && is_string($facts['recorded_at'] ?? null) ? $facts : null;
    }

    /**
     * @param  array<string, mixed>|null  $web  the website's facts; null when they are not known
     * @return array{mode: 'self'|'docker'|'manual', eligible: bool, checks: list<array{key: string, ok: bool, message: string, fix: ?string}>,
     *     guide_url: string, commands: list<string>, manifest: ?array<string, mixed>, web: ?array<string, mixed>, cli: ?array<string, mixed>}
     */
    public function evaluate(?array $web): array
    {
        $cli = $this->cli->latest();
        $manifest = $this->feed->manifest();
        $result = ['mode' => 'manual', 'eligible' => false, 'checks' => [], 'guide_url' => self::guideUrl('shared-hosting.md#update-and-rollback'),
            'commands' => [], 'manifest' => $manifest, 'web' => $web, 'cli' => $cli === null ? null : ['recorded_at' => $cli['recorded_at']->toIso8601String()] + $cli];

        if (config('koma.runtime') === 'docker-compose') {
            $version = $manifest['version'] ?? '<version>';

            // As docs/install/docker.md#safe-update-outline: pull the
            // published image, or rebuild from the release's source.
            return ['mode' => 'docker', 'guide_url' => self::guideUrl('docker.md#safe-update-outline'), 'commands' => [
                "# With the published image: in the Docker env file set KOMA_APP_IMAGE=ghcr.io/komaengine/komaengine:{$version}, then",
                'docker compose --env-file ../koma.docker.env pull',
                'docker compose --env-file ../koma.docker.env up -d --no-build --wait',
                "# Or, building from source: check out v{$version}, then",
                'docker compose --env-file ../koma.docker.env up -d --build --wait',
                '# Then check the site',
                'docker compose --env-file ../koma.docker.env exec app gosu www-data php artisan koma:doctor --mode=operational',
            ], 'checks' => [self::check('docker', false, 'Docker installs update by pulling the new image or rebuilding it.',
                'Back up first, then run the commands below with the image of the new version.')]] + $result;
        }

        if (($web['through_symlink'] ?? false) === true || ($cli['through_symlink'] ?? false) === true) {
            return ['guide_url' => self::guideUrl('ubuntu-vps.md#next-steps'), 'checks' => [self::check('layout', false,
                'This site runs from a release folder reached through a link (such as current), as in the Ubuntu server guide, so it updates by hand.',
                'Follow the update steps in the Ubuntu server guide.')]] + $result;
        }

        $checks = [
            $this->selfUpdateCheck(),
            $this->runtimeCheck(),
            $this->officialCheck(),
            $this->cronCheck($cli),
            $this->schedulerCheck(),
            $this->sameUserCheck($web, $cli),
            $this->writableCheck($web, $cli),
            $this->filesystemCheck($cli),
            $this->packageFilesCheck($cli),
            $this->opcacheCheck($web),
            $this->extensionsCheck($web, $cli),
            $this->databaseCheck(),
            $this->diskCheck($web, $cli),
            $this->importsCheck(),
            $this->watermarkCheck(),
            ...($manifest === null ? [] : [$this->minFromCheck($manifest), $this->phpCheck($manifest, $web, $cli)]),
        ];
        $eligible = collect($checks)->every(fn (array $check) => $check['ok']);

        return ['mode' => $eligible ? 'self' : 'manual', 'eligible' => $eligible, 'checks' => $checks] + $result;
    }

    /**
     * Whether Update now could start an update from these facts: every
     * condition passes and a newer verified release is known.
     *
     * @param  array<string, mixed>|null  $web
     */
    public function readyToUpdate(?array $web): bool
    {
        $result = $this->evaluate($web);

        return $result['mode'] === 'self' && $result['eligible'] && $result['manifest'] !== null;
    }

    /** @return array{key: string, ok: bool, message: string, fix: ?string} */
    private static function check(string $key, bool $ok, string $message, ?string $fix = null): array
    {
        return ['key' => $key, 'ok' => $ok, 'message' => $message, 'fix' => $ok ? null : $fix];
    }

    private static function count(int $count, string $one, string $many): string
    {
        return $count === 1 ? "1 {$one}" : number_format($count)." {$many}";
    }

    /** @return array{key: string, ok: bool, message: string, fix: ?string} */
    private static function waiting(string $key, ?array $web, ?array $cli): array
    {
        $who = match (true) {
            $web === null && $cli === null => 'the website and cron have',
            $web === null => 'the website has',
            default => 'cron has',
        };

        return self::check($key, false, "Not known yet: {$who} not reported.",
            $web === null ? 'Open this page in the admin so the website\'s PHP is checked.' : 'See the cron check above.');
    }

    private function selfUpdateCheck(): array
    {
        return (bool) config('koma.updates.self_update_allowed', true)
            ? self::check('self_update', true, 'One-click updates are allowed on this server.')
            : self::check('self_update', false, 'One-click updates are turned off on this server (KOMA_SELF_UPDATE=false).',
                'Remove KOMA_SELF_UPDATE=false from .env to allow them.');
    }

    private function runtimeCheck(): array
    {
        $runtime = (string) config('koma.runtime');

        return $runtime === 'standard'
            ? self::check('runtime', true, 'This site runs from the release ZIP (KOMA_RUNTIME=standard).')
            : self::check('runtime', false, "This site runs as KOMA_RUNTIME={$runtime}, which updates by hand.",
                'Follow the update guide for how this site is installed.');
    }

    private function officialCheck(): array
    {
        $build = BuildIdentity::forThisSite();

        return $build['official'] && $build['source'] === 'metadata'
            ? self::check('official', true, "This site runs the official release ZIP of {$build['version']}.")
            : self::check('official', false, $build['reason'] ?? 'This copy is not an official release build.',
                'Install from the official release ZIP; a copy built or changed by hand updates by hand.');
    }

    private function cronCheck(?array $cli): array
    {
        if ($cli !== null && $cli['recorded_at']->greaterThan(CarbonImmutable::now()->subMinutes(CliFacts::STALE_MINUTES))) {
            return self::check('cron', true, 'Cron last reported '.$cli['recorded_at']->diffForHumans().'.');
        }

        return self::check('cron', false, 'Cron has not run KomaEngine\'s scheduler in the last hour, so its PHP could not be checked.',
            'Add the cron job from the install guide, running every minute: cd '.base_path().' && php artisan schedule:run');
    }

    private function schedulerCheck(): array
    {
        $last = $this->heartbeats->lastSchedulerRun();

        if ($last !== null && $last->greaterThan(CarbonImmutable::now()->subMinutes(self::HEARTBEAT_MINUTES))) {
            return self::check('scheduler', true, 'The scheduler ran '.$last->diffForHumans().'.');
        }

        return self::check('scheduler', false, $last === null
            ? 'The scheduler has never run.'
            : 'The scheduler has not run since '.$last->diffForHumans().'.', 'Make sure cron runs schedule:run every minute.');
    }

    private function sameUserCheck(?array $web, ?array $cli): array
    {
        if ($web === null || $cli === null) {
            return self::waiting('same_user', $web, $cli);
        }

        $name = fn (array $facts) => ($facts['user'] ?? null) ?: 'user ID '.($facts['uid'] ?? 'unknown');

        if ($web['uid'] === null || $cli['uid'] === null) {
            return self::check('same_user', false, 'The user that PHP runs as could not be found.', 'Update by hand.');
        }

        return $web['uid'] === $cli['uid']
            ? self::check('same_user', true, "The website and cron both run as {$name($web)}.")
            : self::check('same_user', false, "The website runs as {$name($web)}, but cron runs as {$name($cli)}.",
                'Run the cron job as the same user as the website (in a control panel, the site\'s own cron jobs do).');
    }

    private function writableCheck(?array $web, ?array $cli): array
    {
        if ($web === null || $cli === null) {
            return self::waiting('writable', $web, $cli);
        }

        $base = base_path();
        $parent = dirname($base);
        $problems = [];

        foreach (['website' => $web, 'cron' => $cli] as $who => $facts) {
            foreach (['base' => $base, 'parent' => $parent] as $which => $folder) {
                if (($facts['writable'][$which] ?? false) !== true) {
                    $problems[] = "{$who} cannot write {$folder}";
                }
            }
        }

        return $problems === []
            ? self::check('writable', true, 'The website and cron can write the application folder and the folder that holds it.')
            : self::check('writable', false, ucfirst(implode('; ', $problems)).'.',
                "Give the site's user ownership of {$base} and {$parent}; a site whose files belong to root updates by hand.");
    }

    private function filesystemCheck(?array $cli): array
    {
        if ($cli === null) {
            return self::waiting('same_filesystem', [], null);
        }

        $devices = $cli['devices'] ?? [];
        $parent = dirname(base_path());

        if (($devices['parent'] ?? null) === null || ($devices['storage'] ?? null) === null) {
            return self::check('same_filesystem', false, 'Which disk the folders are on could not be found.', 'Update by hand.');
        }

        return $devices['parent'] === $devices['storage']
            ? self::check('same_filesystem', true, "storage/ is on the same disk as {$parent}.")
            : self::check('same_filesystem', false, "storage/ is on a different disk from {$parent}, so it cannot be moved into the new version.",
                'Keep storage/ on the same disk as the application folder, or update by hand.');
    }

    private function packageFilesCheck(?array $cli): array
    {
        if ($cli === null) {
            return self::waiting('package_files', [], null);
        }

        $files = $cli['package_files'] ?? [];
        $version = (string) config('koma.version');
        $fix = "Restore the changed files from the release ZIP of {$version}, or update by hand so your changes are kept.";

        if (($files['present'] ?? false) !== true) {
            return self::check('package_files', false, 'This copy has no KOMA-FILES.sha256, the release ZIP\'s list of its files.',
                'Install from the official release ZIP, or update by hand.');
        }

        if (($files['malformed'] ?? 0) > 0) {
            return self::check('package_files', false, "KOMA-FILES.sha256 has {$files['malformed']} lines that are not a hash and a file.", $fix);
        }

        $changed = (int) ($files['modified_count'] ?? 0);
        $missing = (int) ($files['missing_count'] ?? 0);

        if ($changed === 0 && $missing === 0) {
            return self::check('package_files', true, 'All '.number_format((int) $files['checked']).' package files match KOMA-FILES.sha256.');
        }

        $named = [...($files['modified'] ?? []), ...($files['missing'] ?? [])];
        $more = $changed + $missing - count($named);

        return self::check('package_files', false, sprintf('%s from the release (%s changed, %s missing): %s%s.',
            self::count($changed + $missing, 'package file differs', 'package files differ'),
            number_format($changed), number_format($missing), implode(', ', $named), $more > 0 ? ', and '.number_format($more).' more' : ''), $fix);
    }

    private function opcacheCheck(?array $web): array
    {
        if ($web === null) {
            return self::waiting('opcache', null, []);
        }

        $opcache = $web['opcache'] ?? [];

        if (($opcache['enabled'] ?? false) !== true) {
            return self::check('opcache', true, 'OPcache is off for the website.');
        }

        return ($opcache['validate_timestamps'] ?? false) === true
            ? self::check('opcache', true, 'The website\'s OPcache checks files for changes (opcache.revalidate_freq='.($opcache['revalidate_freq'] ?? '?').').')
            : self::check('opcache', false, 'The website\'s OPcache never checks files for changes (opcache.validate_timestamps=0), so it would keep running the old code.',
                'Set opcache.validate_timestamps=1 for the website\'s PHP, or update by hand and restart PHP.');
    }

    private function extensionsCheck(?array $web, ?array $cli): array
    {
        if ($web === null || $cli === null) {
            return self::waiting('extensions', $web, $cli);
        }

        $missing = [];

        foreach (['website' => $web, 'cron' => $cli] as $who => $facts) {
            foreach (['sodium', 'zip'] as $extension) {
                if (($facts['extensions'][$extension] ?? false) !== true) {
                    $missing[] = "{$extension} for {$who}";
                }
            }
        }

        return $missing === []
            ? self::check('extensions', true, 'The sodium and zip extensions load for the website and for cron.')
            : self::check('extensions', false, 'Missing PHP extensions: '.implode(', ', $missing).'.',
                'Turn on the PHP sodium and zip extensions for both (in a control panel, for the site\'s PHP version).');
    }

    /** The pre-update snapshot (UpdateSnapshot) can copy and restore this database. */
    private function databaseCheck(): array
    {
        $driver = (string) config('database.connections.'.config('database.default').'.driver');
        $name = ['sqlite' => 'SQLite', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'][$driver] ?? null;

        return $name !== null
            ? self::check('database', true, "The {$name} database can be copied before the update and put back if the update fails.")
            : self::check('database', false, "Updates can copy and restore SQLite, MySQL and MariaDB databases; this site uses {$driver}.",
                'Update by hand.');
    }

    private function diskCheck(?array $web, ?array $cli): array
    {
        $package = $cli['package_files']['bytes'] ?? null;

        if ($cli === null || ! is_int($package) || $package < 1) {
            return $cli === null
                ? self::waiting('disk', [], null)
                : self::check('disk', false, 'The size of the package could not be measured.', 'Install from the official release ZIP, or update by hand.');
        }

        $free = $web['free_bytes'] ?? $cli['free_bytes'] ?? null;
        $needed = self::PACKAGE_COPIES * $package + ($this->databaseBytes() ?? 0);
        $parent = dirname(base_path());

        if (! is_int($free)) {
            return self::check('disk', false, 'The free disk space could not be measured.', 'Update by hand.');
        }

        return $free >= $needed
            ? self::check('disk', true, Number::fileSize($free, 1).' free; an update needs about '.Number::fileSize($needed, 1).'.')
            : self::check('disk', false, 'Only '.Number::fileSize($free, 1).' free; an update needs about '.Number::fileSize($needed, 1).'.',
                "Free up space on the disk that holds {$parent}.");
    }

    private function importsCheck(): array
    {
        try {
            $count = SeriesArchiveImport::query()->whereIn('status', [
                SeriesArchiveImport::STATUS_QUEUED, SeriesArchiveImport::STATUS_VALIDATING, SeriesArchiveImport::STATUS_IMPORTING,
            ])->count();
        } catch (Throwable) {
            return self::check('imports', false, 'Archive imports could not be checked.', 'Check that the database is reachable.');
        }

        return $count === 0
            ? self::check('imports', true, 'No archive import is running or waiting.')
            : self::check('imports', false, self::count($count, 'archive import is', 'archive imports are').' running or waiting.',
                'Wait for them to finish (Series & Chapters → Import Archive).');
    }

    private function watermarkCheck(): array
    {
        try {
            $active = LibraryMarker::atWork();
        } catch (Throwable) {
            return self::check('watermark', false, 'Whether pages are being marked could not be checked.', 'Check that the database is reachable.');
        }

        return $active
            ? self::check('watermark', false, 'The watermark is being added to or removed from the pages on this site.',
                'Wait until it is finished, or pause it (Settings → Media & Storage → Watermark).')
            : self::check('watermark', true, 'No watermark is being added to or removed from existing pages.');
    }

    /** @param  array<string, mixed>  $manifest */
    private function minFromCheck(array $manifest): array
    {
        $installed = (string) config('koma.version');

        return version_compare($installed, $manifest['min_from'], '>=')
            ? self::check('min_from', true, "Version {$manifest['version']} can update this site's {$installed} in one step.")
            : self::check('min_from', false, "Version {$manifest['version']} updates only from {$manifest['min_from']} or later; this site runs {$installed}.",
                "Update by hand to {$manifest['min_from']} or later first.");
    }

    /** @param  array<string, mixed>  $manifest */
    private function phpCheck(array $manifest, ?array $web, ?array $cli): array
    {
        if ($web === null || $cli === null) {
            return self::waiting('php', $web, $cli);
        }

        $needed = $manifest['requires_php'];

        return version_compare($web['php_version'], $needed, '>=') && version_compare($cli['php_version'], $needed, '>=')
            ? self::check('php', true, "The website and cron run PHP {$needed} or later, as version {$manifest['version']} needs.")
            : self::check('php', false, "Version {$manifest['version']} needs PHP {$needed}; the website runs {$web['php_version']} and cron runs {$cli['php_version']}.",
                "Move the website and cron to PHP {$needed} or later first.");
    }

    /** @return array{enabled: bool, validate_timestamps: bool, revalidate_freq: ?int} */
    private static function opcache(): array
    {
        $flag = fn (string $name) => filter_var(ini_get($name), FILTER_VALIDATE_BOOL);
        $enabled = (extension_loaded('Zend OPcache') || extension_loaded('opcache')) && $flag('opcache.enable');
        $frequency = ini_get('opcache.revalidate_freq');

        return [
            'enabled' => $enabled,
            'validate_timestamps' => $flag('opcache.validate_timestamps'),
            'revalidate_freq' => is_numeric($frequency) ? (int) $frequency : null,
        ];
    }

    /** About how large the pre-update database snapshot will be. */
    private function databaseBytes(): ?int
    {
        try {
            $connection = DB::connection();

            return match ($connection->getDriverName()) {
                'sqlite' => is_file($path = (string) $connection->getConfig('database')) ? (int) filesize($path) : 0,
                'mysql', 'mariadb' => (int) $connection->selectOne('select coalesce(sum(data_length + index_length), 0) as bytes from information_schema.tables where table_schema = database()')->bytes,
                'pgsql' => (int) $connection->selectOne('select pg_database_size(current_database()) as bytes')->bytes,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    public static function guideUrl(string $page): string
    {
        return rtrim((string) config('koma.docs_url'), '/').'/install/'.$page;
    }
}
