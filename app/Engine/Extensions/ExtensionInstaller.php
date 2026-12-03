<?php

namespace App\Engine\Extensions;

use App\Engine\Plugins\PluginManager;
use App\Engine\Themes\ThemeManager;
use App\Engine\Trust\RemoteFetcher;
use App\Engine\Trust\TrustException;
use App\Support\Zip\SafeZipExtractor;
use App\Support\Zip\UnsafeZipException;
use App\Support\Zip\ZipLimits;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * Installs, updates, and deletes plugins and themes in the installed root,
 * storage/app/extensions. The admin pages and the koma:extension commands
 * both use it, so every package goes through the same checks: a directory
 * package must match the signed index's SHA-256; every package is unpacked
 * by SafeZipExtractor into a fresh staging folder, must hold one folder named
 * after its slug with a valid manifest of the requested type, must be
 * compatible, and must not use a bundled slug. Only then is it renamed into
 * place. One operation runs at a time.
 *
 * New code is never loaded in the process that installs it: a plugin's
 * migrations run when it is enabled or by `migrate --force`, and workers are
 * asked to restart so the next process boots the new files.
 */
class ExtensionInstaller
{
    public const DISABLED_MESSAGE = 'Installing, updating, and deleting extensions is turned off on this server (KOMA_EXTENSION_INSTALLS=false).';

    private const LOCK = 'koma:extension-operation';

    private const LOCK_SECONDS = 600;

    private const VERSION = '/\A[0-9]+\.[0-9]+\.[0-9]+\z/D';

    public function __construct(
        private readonly ExtensionDirectory $directory,
        private readonly RemoteFetcher $fetcher,
        private readonly SafeZipExtractor $extractor,
        private readonly PluginManager $plugins,
        private readonly ThemeManager $themes,
        private readonly ExtensionHistory $history,
    ) {}

    public static function allowed(): bool
    {
        return (bool) config('koma.extensions.installs', true);
    }

    /**
     * @param  'plugin'|'theme'  $type
     *
     * @throws ExtensionOperationException
     */
    public function installFromDirectory(string $type, string $slug): ExtensionPackage
    {
        return $this->operation(function (string $staging) use ($type, $slug) {
            $entry = $this->directoryEntry($type, $slug);
            $this->assertNotInstalled($type, $slug);
            $package = $this->stage($this->download($entry, $staging), $staging, $type, $entry['slug'], $entry['version'], 'directory', true);
            $this->moveIntoPlace($package);
            $this->finished('install', $package);

            return $package;
        });
    }

    /**
     * Install a ZIP from an upload or a file on this server. It counts as
     * verified only when its SHA-256 matches the signed directory entry for
     * the same plugin or theme.
     *
     * @param  'plugin'|'theme'  $type
     *
     * @throws ExtensionOperationException
     */
    public function installFromUpload(string $type, string $zipPath): ExtensionPackage
    {
        return $this->operation(function (string $staging) use ($type, $zipPath) {
            $maxBytes = $this->maxBytes();
            $size = is_file($zipPath) ? filesize($zipPath) : false;

            if ($size === false || $size < 1) {
                throw new ExtensionOperationException('The uploaded file could not be read.');
            }

            if ($size > $maxBytes) {
                throw new ExtensionOperationException('The uploaded file is larger than '.intdiv($maxBytes, 1024).' KB.');
            }

            $zip = $staging.'/package.zip';

            if (! @copy($zipPath, $zip)) {
                throw new ExtensionOperationException('The uploaded file could not be copied into staging.');
            }

            $package = $this->stage($zip, $staging, $type, null, null, 'upload', false);
            $this->assertNotInstalled($type, $package->slug);
            $verified = $this->directory->matching($type, $package->slug, $package->sha256) !== null;
            $package = new ExtensionPackage($package->type, $package->slug, $package->version, $package->path,
                $package->manifest, $package->sha256, 'upload', $verified);
            $this->moveIntoPlace($package);
            $this->finished('install', $package);

            return $package;
        });
    }

    /**
     * Replace an installed extension with the newer version the directory
     * lists, keeping the replaced copy until the next update succeeds.
     *
     * @param  'plugin'|'theme'  $type
     *
     * @throws ExtensionOperationException
     */
    public function update(string $type, string $slug): ExtensionPackage
    {
        return $this->operation(function (string $staging) use ($type, $slug) {
            $current = $this->installed($type, $slug)
                ?? throw new ExtensionOperationException("No installed {$type} uses the slug {$slug}.");
            $entry = $this->directoryEntry($type, $slug, refresh: true);

            if (! version_compare($entry['version'], (string) $current['version'], '>')) {
                throw new ExtensionOperationException("The directory offers {$slug} {$entry['version']}, which is not newer than the installed {$current['version']}.");
            }

            $package = $this->stage($this->download($entry, $staging), $staging, $type, $slug, $entry['version'], 'directory', true);
            $this->replace($package, (string) $current['version']);
            $this->finished('update', $package);

            return $package;
        });
    }

    /**
     * Delete an installed extension's files. Its database tables, settings,
     * and capabilities stay, as when it is disabled.
     *
     * @param  'plugin'|'theme'  $type
     *
     * @throws ExtensionOperationException
     */
    public function delete(string $type, string $slug): void
    {
        $this->operation(function (string $staging) use ($type, $slug) {
            $current = $this->installed($type, $slug)
                ?? throw new ExtensionOperationException(in_array($slug, $this->manager($type)->bundledSlugs(), true)
                    ? "{$slug} is bundled with KomaEngine and cannot be deleted."
                    : "No installed {$type} uses the slug {$slug}.");

            if ($type === 'plugin' && $this->plugins->isEnabled($slug)) {
                throw new ExtensionOperationException("Disable {$slug} before deleting it.");
            }

            if ($type === 'theme' && $this->themes->activeSlug() === $slug) {
                throw new ExtensionOperationException("{$slug} is the active theme; activate another theme before deleting it.");
            }

            // Moving it out first makes it disappear in one step; the copy
            // in staging goes with the staging folder.
            $this->move($current['path'], $staging.'/deleted');
            $this->finished('delete', null, $type, $slug, (string) $current['version']);
        });
    }

    /**
     * @template T
     *
     * @param  callable(string): T  $work
     * @return T
     */
    private function operation(callable $work): mixed
    {
        if (! self::allowed()) {
            throw new ExtensionOperationException(self::DISABLED_MESSAGE);
        }

        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new ExtensionOperationException('Another extension install, update, or delete is running. Try again in a moment.');
        }

        $staging = $this->stagingRoot().'/'.Str::uuid();

        try {
            File::ensureDirectoryExists($staging, 0775);

            if (! is_dir($staging)) {
                throw new ExtensionOperationException('The staging folder could not be created.');
            }

            return $work($staging);
        } catch (ExtensionOperationException $exception) {
            throw $exception;
        } catch (TrustException|UnsafeZipException $exception) {
            throw new ExtensionOperationException($exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            report($exception);

            throw new ExtensionOperationException('The extension operation failed; nothing was changed.', 0, $exception);
        } finally {
            File::deleteDirectory($staging);
            $lock->release();
        }
    }

    /** @return array<string, mixed> */
    private function directoryEntry(string $type, string $slug, bool $refresh = false): array
    {
        if (ManifestRules::slugProblem($slug) !== null) {
            throw new ExtensionOperationException(ManifestRules::slugProblem($slug));
        }

        if (in_array($slug, $this->manager($type)->bundledSlugs(), true)) {
            throw new ExtensionOperationException("{$slug} is bundled with KomaEngine; the bundled copy is always used and updates with KomaEngine.");
        }

        return $this->directory->find($type, $slug, $refresh)
            ?? throw new ExtensionOperationException("The extension directory has no {$type} {$slug}.");
    }

    /** @param  array<string, mixed>  $entry */
    private function download(array $entry, string $staging): string
    {
        $zip = $staging.'/package.zip';
        $this->fetcher->download($entry['zip_url'], $zip, min($entry['bytes'], $this->maxBytes()), $entry['sha256']);

        if (filesize($zip) !== $entry['bytes']) {
            throw new ExtensionOperationException('The downloaded package is not the size the directory lists.');
        }

        return $zip;
    }

    /**
     * Unpack and check a package. The slug and version are those the
     * directory lists, or null for an upload, where the package names them.
     */
    private function stage(string $zip, string $staging, string $type, ?string $slug, ?string $version, string $source, bool $verified): ExtensionPackage
    {
        if (! in_array($type, ['plugin', 'theme'], true)) {
            throw new ExtensionOperationException('The type must be plugin or theme.');
        }

        $unpacked = $staging.'/unpacked';
        File::ensureDirectoryExists($unpacked, 0775);
        $root = $this->extractor->extract($zip, $unpacked, ZipLimits::extension(), requireSingleRoot: true)['root'];
        $folder = $unpacked.'/'.$root;
        $other = $type === 'plugin' ? 'theme' : 'plugin';

        if (! is_file("{$folder}/{$type}.json")) {
            throw new ExtensionOperationException(is_file("{$folder}/{$other}.json")
                ? "This package is a {$other}, not a {$type}."
                : "The package's folder has no {$type}.json.");
        }

        if (is_file("{$folder}/{$other}.json")) {
            throw new ExtensionOperationException('The package holds both plugin.json and theme.json.');
        }

        ['manifest' => $manifest, 'reason' => $reason] = $this->manager($type)->inspectFolder($folder);

        if ($manifest === null) {
            throw new ExtensionOperationException('The package does not load: '.$reason);
        }

        if ($manifest['slug'] !== $root) {
            throw new ExtensionOperationException("The package's folder is {$root}, but its manifest's slug is {$manifest['slug']}.");
        }

        if ($slug !== null && $manifest['slug'] !== $slug) {
            throw new ExtensionOperationException("The package holds {$manifest['slug']}, not {$slug}.");
        }

        if (! is_string($manifest['version']) || preg_match(self::VERSION, $manifest['version']) !== 1) {
            throw new ExtensionOperationException('The package version must be x.y.z.');
        }

        if ($version !== null && $manifest['version'] !== $version) {
            throw new ExtensionOperationException("The package is version {$manifest['version']}, but the directory lists {$version}.");
        }

        $compatibility = ExtensionCompatibility::evaluate($manifest);

        if (! $compatibility['compatible']) {
            throw new ExtensionOperationException(implode(' ', $compatibility['issues']));
        }

        if (in_array($manifest['slug'], $this->manager($type)->bundledSlugs(), true)) {
            throw new ExtensionOperationException("{$manifest['slug']} is bundled with KomaEngine; the bundled copy is always used and updates with KomaEngine.");
        }

        return new ExtensionPackage($type, $manifest['slug'], $manifest['version'], $folder, $manifest,
            (string) hash_file('sha256', $zip), $source, $verified);
    }

    private function assertNotInstalled(string $type, string $slug): void
    {
        if (is_dir($this->installedRoot($type).'/'.$slug) || is_link($this->installedRoot($type).'/'.$slug)) {
            throw new ExtensionOperationException("{$slug} is already installed; update it instead.");
        }
    }

    private function moveIntoPlace(ExtensionPackage $package): void
    {
        $root = $this->installedRoot($package->type);
        File::ensureDirectoryExists($root, 0775);
        $this->move($package->path, $root.'/'.$package->slug);
    }

    /**
     * Swap the new copy in, keeping the old one under extension-staging/previous
     * and putting it back if the swap fails.
     */
    private function replace(ExtensionPackage $package, string $currentVersion): void
    {
        $target = $this->installedRoot($package->type).'/'.$package->slug;
        $previousRoot = $this->stagingRoot().'/previous';
        File::ensureDirectoryExists($previousRoot, 0775);
        $previous = $previousRoot.'/'.$package->type.'-'.$package->slug.'-'.$currentVersion.'-'.now()->utc()->format('Ymd\THis\Z');

        $this->move($target, $previous);

        try {
            $this->move($package->path, $target);
        } catch (Throwable $exception) {
            if (! file_exists($target)) {
                $this->move($previous, $target);
            }

            throw $exception;
        }

        foreach (glob($previousRoot.'/'.$package->type.'-'.$package->slug.'-*', GLOB_ONLYDIR) ?: [] as $older) {
            if ($older !== $previous) {
                File::deleteDirectory($older);
            }
        }
    }

    /**
     * Rename within storage/app, which is one filesystem, so a folder appears
     * or disappears in one step.
     */
    protected function move(string $from, string $to): void
    {
        if (file_exists($to) || is_link($to) || ! @rename($from, $to)) {
            throw new ExtensionOperationException('A folder could not be moved into place; check the free disk space and that the PHP user owns storage/app.');
        }
    }

    private function finished(string $action, ?ExtensionPackage $package, ?string $type = null, ?string $slug = null, ?string $version = null): void
    {
        $type ??= $package?->type;
        $this->history->record($action, (string) $type, (string) ($slug ?? $package?->slug), $version ?? $package?->version,
            $package?->source, $package?->verified ?? false);

        if ($type === 'plugin') {
            $this->plugins->codeChanged();
        } else {
            $this->themes->forgetDiscovery();
        }
    }

    /** @return array<string, mixed>|null the installed (not bundled) manifest */
    private function installed(string $type, string $slug): ?array
    {
        $manifest = $this->manager($type)->discover()[$slug] ?? null;

        return ($manifest['source'] ?? null) === 'installed' ? $manifest : null;
    }

    private function manager(string $type): PluginManager|ThemeManager
    {
        return match ($type) {
            'plugin' => $this->plugins,
            'theme' => $this->themes,
            default => throw new ExtensionOperationException('The type must be plugin or theme.'),
        };
    }

    private function installedRoot(string $type): string
    {
        return $this->manager($type)->installedPath();
    }

    private function stagingRoot(): string
    {
        return storage_path('app/extension-staging');
    }

    private function maxBytes(): int
    {
        return max(1, (int) config('koma.extensions.upload_max_kb', 51200)) * 1024;
    }
}
