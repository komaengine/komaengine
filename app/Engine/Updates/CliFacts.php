<?php

namespace App\Engine\Updates;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use LogicException;
use Throwable;

/**
 * Facts about the PHP that cron runs, recorded by the scheduler so the
 * Updates page can compare them with the website's PHP: the user, PHP
 * version and settings, extensions, what it can write, which disks the
 * folders are on, and whether any package file was changed.
 *
 * Hashing the package files reads every file the release ZIP listed, so it
 * runs only here, in the scheduler, never in a web request.
 */
class CliFacts
{
    public const CACHE_KEY = 'koma:update-cli-facts';

    /** The scheduler records facts this often. */
    public const INTERVAL_MINUTES = 15;

    /** Older facts mean cron has stopped. */
    public const STALE_MINUTES = 60;

    /** How many changed or missing files are named; the counts are always complete. */
    public const LISTED_FILES = 50;

    public const FILES_MANIFEST = 'KOMA-FILES.sha256';

    private const CPANEL_HANDLER = '/^# php -- BEGIN cPanel-generated handler, do not edit\R.*?^# php -- END cPanel-generated handler, do not edit(?:\R|\z)/ms';

    public function __construct(private readonly Repository $cache) {}

    /**
     * Called every minute by the scheduler; records at most once every
     * INTERVAL_MINUTES, so the first facts arrive a minute after install.
     */
    public function recordIfDue(): void
    {
        $latest = $this->latest();

        if ($latest !== null && $latest['recorded_at']->greaterThan(CarbonImmutable::now()->subMinutes(self::INTERVAL_MINUTES - 1))) {
            return;
        }

        $this->record();
    }

    /** @return array<string, mixed> the facts recorded */
    public function record(): array
    {
        if (! app()->runningInConsole()) {
            throw new LogicException('Cron facts are recorded only by the scheduler, never in a web request.');
        }

        $base = base_path();
        $parent = dirname($base);
        $disabled = self::disabledFunctions();
        $facts = [
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
            ...self::process(),
            'php_binary' => PHP_BINARY,
            'disable_functions' => $disabled,
            'proc_open' => function_exists('proc_open') && ! in_array('proc_open', $disabled, true),
            'devices' => ['parent' => self::device($parent), 'storage' => self::device(storage_path())],
            'free_bytes' => self::freeBytes($parent),
            'package_files' => self::packageFiles($base),
        ];

        $this->cache->forever(self::CACHE_KEY, $facts);

        return $this->latest() ?? throw new LogicException('Cron facts could not be stored.');
    }

    /** @return array<string, mixed>|null the last facts, with recorded_at as a time */
    public function latest(): ?array
    {
        $facts = $this->cache->get(self::CACHE_KEY);

        if (! is_array($facts) || ! is_string($facts['recorded_at'] ?? null)) {
            return null;
        }

        try {
            return ['recorded_at' => CarbonImmutable::parse($facts['recorded_at'])] + $facts;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Facts about the current PHP process that the website and cron both
     * report.
     *
     * @return array{uid: ?int, user: ?string, php_version: string, sapi: string, extensions: array{sodium: bool, zip: bool},
     *     writable: array{base: bool, parent: bool}, through_symlink: bool}
     */
    public static function process(): array
    {
        $uid = self::uid();
        $base = base_path();

        return [
            'uid' => $uid,
            'user' => $uid !== null && function_exists('posix_getpwuid') ? ((posix_getpwuid($uid) ?: [])['name'] ?? null) : null,
            'php_version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'extensions' => ['sodium' => extension_loaded('sodium'), 'zip' => extension_loaded('zip')],
            'writable' => ['base' => is_writable($base), 'parent' => is_writable(dirname($base))],
            'through_symlink' => self::reachedThroughSymlink(),
        ];
    }

    /**
     * Check every file KOMA-FILES.sha256 lists against its hash. storage/ and
     * bootstrap/cache/ hold the site's own data and generated files, so they
     * are skipped; a cPanel PHP handler block in public/.htaccess is not a
     * change. Files the list does not name are not checked here.
     *
     * @return array{present: bool, checked: int, bytes: int, malformed: int, modified_count: int, missing_count: int,
     *     modified: list<string>, missing: list<string>}
     */
    public static function packageFiles(string $base): array
    {
        $result = ['present' => false, 'checked' => 0, 'bytes' => 0, 'malformed' => 0,
            'modified_count' => 0, 'missing_count' => 0, 'modified' => [], 'missing' => []];
        $list = $base.'/'.self::FILES_MANIFEST;
        $handle = is_file($list) && ! is_link($list) ? @fopen($list, 'rb') : false;

        if (! is_resource($handle)) {
            return $result;
        }

        $result['present'] = true;

        try {
            while (($line = fgets($handle)) !== false) {
                $line = rtrim($line, "\r\n");

                if ($line === '') {
                    continue;
                }

                if (preg_match('/\A([0-9a-f]{64})  \.\/([^\x00]+)\z/D', $line, $match) !== 1
                    || str_contains('/'.$match[2].'/', '/../') || str_contains('/'.$match[2].'/', '/./')) {
                    $result['malformed']++;

                    continue;
                }

                [, $expected, $relative] = $match;

                if (str_starts_with($relative, 'storage/') || str_starts_with($relative, 'bootstrap/cache/')) {
                    continue;
                }

                $path = $base.'/'.$relative;
                $result['checked']++;

                if (is_link($path) || ! is_file($path)) {
                    $kind = is_link($path) || file_exists($path) ? 'modified' : 'missing';
                    self::note($result, $kind, $relative);

                    continue;
                }

                $result['bytes'] += (int) @filesize($path);

                if (! self::matches($path, $relative, $expected)) {
                    self::note($result, 'modified', $relative);
                }
            }
        } finally {
            fclose($handle);
        }

        return $result;
    }

    /**
     * public/.htaccess with cPanel's generated PHP handler block taken out,
     * in the forms it may have had before cPanel added the block.
     *
     * @return list<string>
     */
    public static function withoutCpanelHandler(string $contents): array
    {
        $stripped = preg_replace(self::CPANEL_HANDLER, '', $contents);

        if (! is_string($stripped) || $stripped === $contents) {
            return [$contents];
        }

        $leading = ltrim($stripped, "\r\n");

        return array_values(array_unique([$stripped, $leading, rtrim($stripped)."\n", rtrim($leading)."\n"]));
    }

    /** The cPanel-generated PHP handler block in $contents, if there is one. */
    public static function cpanelHandlerBlock(string $contents): ?string
    {
        return preg_match(self::CPANEL_HANDLER, $contents, $match) === 1 ? $match[0] : null;
    }

    /** @return list<string> */
    public static function disabledFunctions(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions')))));
    }

    public static function freeBytes(string $path): ?int
    {
        if (! function_exists('disk_free_space') || in_array('disk_free_space', self::disabledFunctions(), true)) {
            return null;
        }

        $free = @disk_free_space($path);

        return is_float($free) || is_int($free) ? (int) $free : null;
    }

    private static function matches(string $path, string $relative, string $expected): bool
    {
        $actual = @hash_file('sha256', $path);

        if ($actual === $expected) {
            return true;
        }

        if ($relative !== 'public/.htaccess' || ! is_string($contents = @file_get_contents($path))) {
            return false;
        }

        foreach (self::withoutCpanelHandler($contents) as $candidate) {
            if (hash('sha256', $candidate) === $expected) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $result */
    private static function note(array &$result, string $kind, string $relative): void
    {
        $result[$kind.'_count']++;

        if (count($result[$kind]) < self::LISTED_FILES) {
            $result[$kind][] = $relative;
        }
    }

    private static function device(string $path): ?int
    {
        $stat = @stat($path);

        return is_array($stat) ? (int) $stat['dev'] : null;
    }

    /** The process's effective user: from posix, or else the owner of a file it creates. */
    private static function uid(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }

        $probe = storage_path('framework/.koma-uid-'.bin2hex(random_bytes(6)));

        try {
            if (@file_put_contents($probe, '') === false) {
                return null;
            }

            $owner = @fileowner($probe);

            return is_int($owner) ? $owner : null;
        } finally {
            @unlink($probe);
        }
    }

    /**
     * True when the running script reaches the application folder through a
     * link to that folder, as with the Ubuntu guide's /srv/komaengine/current.
     * Renaming the real folder would leave such a link on the old copy. A
     * link higher up (a host's /home pointing elsewhere) is harmless: the
     * same path still leads to whatever folder holds the new copy.
     */
    public static function reachedThroughSymlink(?string $script = null, ?string $base = null): bool
    {
        $script ??= $_SERVER['SCRIPT_FILENAME'] ?? null;
        $base ??= base_path();

        if (! is_string($script) || $script === '') {
            return false;
        }

        if (! str_starts_with($script, '/')) {
            $cwd = getcwd();

            if (! is_string($cwd)) {
                return false;
            }

            $script = $cwd.'/'.$script;
        }

        $realBase = realpath($base) ?: $base;
        $candidate = dirname($script);

        // The website's script is public/index.php and cron's is artisan, so
        // the application folder is the script's folder or one above it.
        for ($depth = 0; $depth < 2 && $candidate !== '/' && $candidate !== '.'; $depth++) {
            if (realpath($candidate) === $realBase) {
                return basename($candidate) !== basename($realBase)
                    || realpath(dirname($candidate)) !== dirname($realBase);
            }

            $candidate = dirname($candidate);
        }

        return false;
    }
}
