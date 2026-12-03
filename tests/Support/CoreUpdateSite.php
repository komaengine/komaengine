<?php

namespace Tests\Support;

use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ZipArchive;

/**
 * Fixtures for the core updater tests: an installed flat-file site on a
 * temporary path, release ZIPs shaped like build-flatfile.sh's, and the
 * facts that make the site eligible.
 */
final class CoreUpdateSite
{
    public const SUCCESSOR_URL = SignedDirectory::DOWNLOADS.'komaengine-20261126-030000.zip';

    /**
     * An installed 1.3.0 site at $site: listed package files, generated and
     * excluded ones, and files the operator added (`.env`, `.user.ini`,
     * `public/robots.txt`, a plugin folder, a link, cPanel's handler block).
     */
    public static function install(string $site): void
    {
        $package = [
            'VERSION' => "1.3.0\n",
            'KOMA-BUILD-METADATA.txt' => self::metadata('1.3.0', str_repeat('c', 40)),
            'artisan' => "<?php // 1.3.0\n",
            'public/index.php' => "<?php // front controller 1.3.0\n",
            'public/.htaccess' => "RewriteEngine On\n",
            'plugins/bundled/plugin.json' => '{"slug":"bundled"}',
            'storage/app/.gitignore' => "*\n",
            'bootstrap/cache/.gitignore' => "*\n",
        ];
        self::write($site, $package);
        File::put($site.'/KOMA-FILES.sha256', self::listing($site, array_keys($package)));

        self::write($site, [
            '.env' => "APP_KEY=base64:fixture\n",
            '.user.ini' => "memory_limit=512M\n",
            'public/robots.txt' => "User-agent: *\n",
            'plugins/my-plugin/plugin.json' => '{"slug":"my-plugin"}',
            'plugins/my-plugin/src/Plugin.php' => '<?php',
            'bootstrap/cache/packages.php' => '<?php return [];',
            'bootstrap/cache/config.php' => '<?php return [];',
            'vendor/autoload.php' => '<?php',
            'node_modules/x/index.js' => '1',
            'storage/logs/laravel.log' => 'log',
        ]);
        chmod($site.'/.env', 0600);
        symlink($site.'/storage/app/public', $site.'/public/storage');
        symlink('../plugins/my-plugin', $site.'/public/my-plugin-assets');
        File::append($site.'/public/.htaccess', self::cpanelBlock());
    }

    public static function cpanelBlock(): string
    {
        return "# php -- BEGIN cPanel-generated handler, do not edit\nAddHandler application/x-httpd-ea-php84 .php\n# php -- END cPanel-generated handler, do not edit\n";
    }

    /** Facts for the eligibility cache: website first, then cron. @return array{0: array, 1: array} */
    public static function facts(): array
    {
        $facts = ['recorded_at' => now()->toIso8601String(), 'uid' => 1000, 'user' => 'koma', 'php_version' => '8.4.1',
            'extensions' => ['sodium' => true, 'zip' => true], 'writable' => ['base' => true, 'parent' => true], 'through_symlink' => false,
            'free_bytes' => 10 * 1024 ** 3];

        return [
            $facts + ['sapi' => 'fpm-fcgi', 'opcache' => ['enabled' => true, 'validate_timestamps' => true, 'revalidate_freq' => 2]],
            $facts + ['sapi' => 'cli', 'php_binary' => '/usr/bin/php', 'disable_functions' => [], 'proc_open' => true,
                'devices' => ['parent' => 7, 'storage' => 7],
                'package_files' => ['present' => true, 'checked' => 8, 'bytes' => 40_000_000, 'malformed' => 0,
                    'modified_count' => 0, 'missing_count' => 0, 'modified' => [], 'missing' => []]],
        ];
    }

    /** Publish a signed manifest for $version with its ZIP; $zip and $manifest override parts of them. */
    public static function publish(SignedDirectory $directory, string $scratch, array $zip = [], array $manifest = []): void
    {
        $bytes = self::successorZip($scratch, ...$zip);
        $directory->serve(self::SUCCESSOR_URL, $bytes);
        $directory->publishUpdate($manifest + ['version' => '1.3.1', 'min_from' => '1.3.0', 'zip_url' => self::SUCCESSOR_URL,
            'zip_sha256' => hash('sha256', $bytes), 'zip_bytes' => strlen($bytes),
            'release_url' => 'https://github.com/komaengine/komaengine/releases/tag/v1.3.1']);
    }

    public static function metadata(string $version, string $commit, array $overrides = []): string
    {
        $fields = $overrides + [
            'format' => 'koma-build-v1', 'artifact' => 'flatfile', 'release_version' => $version, 'source_commit' => $commit,
            'source_dirty' => 'false', 'source_policy' => 'exact-commit', 'build_id' => $version.'+'.substr($commit, 0, 12),
            'composer_lock_sha256' => str_repeat('1', 64), 'package_lock_sha256' => str_repeat('2', 64),
        ];

        return implode("\n", array_map(fn ($key, $value) => "{$key}={$value}", array_keys($fields), $fields))."\n";
    }

    /** @param  list<string>  $paths */
    public static function listing(string $root, array $paths): string
    {
        sort($paths);

        return implode('', array_map(fn ($path) => hash_file('sha256', $root.'/'.$path)."  ./{$path}\n", $paths));
    }

    /**
     * A release ZIP for the successor, as build-flatfile.sh makes it: one
     * komaengine/ folder whose KOMA-FILES.sha256 lists every other file.
     */
    public static function successorZip(string $scratch, string $version = '1.3.1', array $metadata = [], array $afterListing = [], array $unlisted = []): string
    {
        $files = [
            'VERSION' => "{$version}\n",
            'KOMA-BUILD-METADATA.txt' => self::metadata($version, str_repeat('d', 40), $metadata),
            '.koma-release-build' => "KomaEngine {$version}\n",
            'artisan' => "<?php // {$version}\n",
            'public/index.php' => "<?php // front controller {$version}\n",
            'public/.htaccess' => "RewriteEngine On\nOptions -Indexes\n",
            'plugins/bundled/plugin.json' => '{"slug":"bundled","version":"'.$version.'"}',
            'scripts/install-ubuntu-services.sh' => "#!/usr/bin/env bash\necho {$version}\n",
            'storage/app/.gitignore' => "*\n",
            'bootstrap/cache/packages.php' => '<?php return ["generated" => "'.$version.'"];',
        ];
        $paths = array_keys($files);
        sort($paths);
        $listing = implode('', array_map(fn ($path) => hash('sha256', $files[$path])."  ./{$path}\n", $paths));
        $files = array_replace($files, $afterListing, $unlisted, ['KOMA-FILES.sha256' => $listing]);

        File::ensureDirectoryExists($scratch);
        $path = $scratch.'/successor-'.bin2hex(random_bytes(4)).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL);
        foreach ($files as $name => $contents) {
            $zip->addFromString('komaengine/'.$name, $contents);
            $zip->setExternalAttributesName('komaengine/'.$name, ZipArchive::OPSYS_UNIX,
                (str_ends_with($name, '.sh') ? 0100755 : 0100644) << 16);
        }
        $zip->close();
        $bytes = File::get($path);
        File::delete($path);

        return $bytes;
    }

    /** SHA-256 of every file under $root (a link by its target), leaving out the given top-level folders. */
    public static function hashes(string $root, array $except = []): array
    {
        $hashes = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if (in_array(explode('/', $relative)[0], $except, true)) {
                continue;
            }
            $hashes[$relative] = is_link($file->getPathname())
                ? 'link:'.readlink($file->getPathname()) : hash_file('sha256', $file->getPathname());
        }
        ksort($hashes);

        return $hashes;
    }

    /** @param  array<string, string>  $files */
    private static function write(string $root, array $files): void
    {
        foreach ($files as $path => $contents) {
            File::ensureDirectoryExists(dirname($root.'/'.$path));
            File::put($root.'/'.$path, $contents);
        }
    }
}
