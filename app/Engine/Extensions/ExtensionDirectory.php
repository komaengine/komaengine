<?php

namespace App\Engine\Extensions;

use App\Engine\Trust\RemoteFetcher;
use App\Engine\Trust\SignedDocument;
use App\Engine\Trust\TrustException;
use Illuminate\Contracts\Cache\Repository;

/**
 * The signed list of first-party plugins and themes on komaengine.com.
 *
 * Fetched only when an administrator browses, installs, updates, or checks
 * an upload, then kept for an hour. Every entry is checked before use; the
 * index's serial is accepted only once its entries are cached.
 */
class ExtensionDirectory
{
    public const CACHE_KEY = 'koma:extension-directory';

    public const CACHE_SECONDS = 3600;

    public const MAX_INDEX_BYTES = 1048576;

    private const VERSION = '/\A[0-9]+\.[0-9]+\.[0-9]+\z/D';

    public function __construct(
        private readonly RemoteFetcher $fetcher,
        private readonly SignedDocument $signed,
        private readonly Repository $cache,
    ) {}

    /**
     * @return list<array<string, mixed>> the verified entries
     *
     * @throws ExtensionOperationException
     */
    public function index(bool $refresh = false): array
    {
        if (! ExtensionInstaller::allowed()) {
            throw new ExtensionOperationException(ExtensionInstaller::DISABLED_MESSAGE);
        }

        $cached = $refresh ? null : $this->cache->get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        try {
            $fetched = $this->fetcher->document((string) config('koma.extensions.directory_url'), self::MAX_INDEX_BYTES);
            $document = $this->signed->verify($fetched['body'], $fetched['sig'], 'koma-directory-v1', self::MAX_INDEX_BYTES);
        } catch (TrustException $exception) {
            throw new ExtensionOperationException('The extension directory could not be loaded: '.$exception->getMessage(), 0, $exception);
        }

        $entries = $this->entries($document);
        $this->cache->put(self::CACHE_KEY, $entries, self::CACHE_SECONDS);
        $this->signed->accept($document);

        return $entries;
    }

    /**
     * The entries fetched in the last hour, or null; never makes a request.
     *
     * @return list<array<string, mixed>>|null
     */
    public function cached(): ?array
    {
        $cached = $this->cache->get(self::CACHE_KEY);

        return is_array($cached) ? $cached : null;
    }

    /** @return array<string, mixed>|null */
    public function find(string $type, string $slug, bool $refresh = false): ?array
    {
        foreach ($this->index($refresh) as $entry) {
            if ($entry['type'] === $type && $entry['slug'] === $slug) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * The directory entry an uploaded ZIP is byte for byte, or null when it
     * matches none or the directory cannot be reached.
     *
     * @return array<string, mixed>|null
     */
    public function matching(string $type, string $slug, string $sha256): ?array
    {
        try {
            $entry = $this->find($type, $slug);
        } catch (ExtensionOperationException) {
            return null;
        }

        return $entry !== null && hash_equals($entry['sha256'], $sha256) ? $entry : null;
    }

    /**
     * Directory entries newer than the installed extensions given.
     *
     * @param  list<array{type: string, slug: string, version: string}>  $installed
     * @return array<string, array<string, mixed>> keyed by type:slug
     */
    public function updatesFor(array $installed): array
    {
        $updates = [];

        foreach ($installed as $extension) {
            $entry = $this->find($extension['type'], $extension['slug']);

            if ($entry !== null && version_compare($entry['version'], $extension['version'], '>')) {
                $updates["{$extension['type']}:{$extension['slug']}"] = $entry;
            }
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<array<string, mixed>>
     */
    private function entries(array $document): array
    {
        $packages = $document['packages'] ?? null;

        if (! is_array($packages) || ! array_is_list($packages)) {
            throw new ExtensionOperationException('The extension directory has no package list.');
        }

        $entries = [];
        $maxBytes = max(1, (int) config('koma.extensions.upload_max_kb', 51200)) * 1024;

        foreach ($packages as $package) {
            $type = is_array($package) ? ($package['type'] ?? null) : null;
            $slug = is_array($package) ? ($package['slug'] ?? null) : null;
            $version = is_array($package) ? ($package['version'] ?? null) : null;
            $url = is_array($package) ? ($package['zip_url'] ?? null) : null;
            $requires = is_array($package) ? ($package['requires'] ?? null) : null;

            if (! in_array($type, ['plugin', 'theme'], true) || ManifestRules::slugProblem($slug) !== null
                || ! is_string($version) || preg_match(self::VERSION, $version) !== 1
                || ! is_string($url) || ! $this->fetcher->allowed($url) || basename($url) !== "{$slug}-{$version}.zip"
                || ! is_string($package['sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/D', $package['sha256']) !== 1
                || ! is_int($package['bytes'] ?? null) || $package['bytes'] < 1 || $package['bytes'] > $maxBytes
                || ! is_string($package['name'] ?? null) || ! is_array($requires)
                || ! is_string($requires['koma'] ?? null) || preg_match(self::VERSION, $requires['koma']) !== 1) {
                throw new ExtensionOperationException('The extension directory has an entry KomaEngine cannot use; try again after the directory is republished.');
            }

            // A theme's preview image is optional; one that fails its checks is
            // left out, and the card shows the fallback artwork.
            $previewUrl = $package['preview_url'] ?? null;
            $previewSha = $package['preview_sha256'] ?? null;
            $preview = $type === 'theme' && is_string($previewUrl) && $this->fetcher->allowed($previewUrl)
                && preg_match('/\/[a-z0-9][a-z0-9.-]*\.(png|jpg|webp)\z/D', $previewUrl) === 1
                && is_string($previewSha) && preg_match('/\A[0-9a-f]{64}\z/D', $previewSha) === 1
                ? ['preview_url' => $previewUrl, 'preview_sha256' => $previewSha]
                : [];

            $entries[] = $preview + [
                'type' => $type,
                'slug' => $slug,
                'name' => $package['name'],
                'version' => $version,
                'description' => is_string($package['description'] ?? null) ? $package['description'] : '',
                'author' => is_string($package['author'] ?? null) ? $package['author'] : '',
                'requires' => array_filter([
                    'koma' => $requires['koma'],
                    'php' => is_string($requires['php'] ?? null) ? $requires['php'] : null,
                ]),
                'zip_url' => $url,
                'sha256' => $package['sha256'],
                'bytes' => $package['bytes'],
                'homepage' => is_string($package['homepage'] ?? null) && str_starts_with($package['homepage'], 'https://') ? $package['homepage'] : null,
            ];
        }

        return $entries;
    }
}
