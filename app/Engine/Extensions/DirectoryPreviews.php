<?php

namespace App\Engine\Extensions;

use App\Engine\Trust\RemoteFetcher;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * Preview images for themes in the directory, fetched by the server so the
 * administrator's browser never loads anything from komaengine.com.
 *
 * An image is kept only when it matches the SHA-256 the signed index lists,
 * is at most 512 KB, and is a real PNG, JPEG, or WebP of sane dimensions (no
 * SVG). Kept images live in storage/app/extension-previews/<sha256>.<ext> and
 * are served by an admin route; anything else falls back to the card's
 * artwork.
 */
class DirectoryPreviews
{
    public const MAX_BYTES = 524288;

    public const MAX_SIDE = 4096;

    private const TYPES = [
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_WEBP => 'webp',
    ];

    public const CONTENT_TYPES = [
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];

    public function __construct(private readonly RemoteFetcher $fetcher) {}

    /**
     * The stored preview for a directory entry, fetching it once; null when
     * the entry has none or it fails a check.
     *
     * @param  array<string, mixed>  $entry
     */
    public function pathFor(array $entry): ?string
    {
        $url = $entry['preview_url'] ?? null;
        $sha256 = $entry['preview_sha256'] ?? null;

        if (! is_string($url) || ! is_string($sha256) || preg_match('/\A[0-9a-f]{64}\z/D', $sha256) !== 1) {
            return null;
        }

        return $this->stored($sha256) ?? $this->fetch($url, $sha256);
    }

    /** A stored preview by its SHA-256, or null. */
    public function stored(string $sha256): ?string
    {
        if (preg_match('/\A[0-9a-f]{64}\z/D', $sha256) !== 1) {
            return null;
        }

        foreach (self::TYPES as $extension) {
            $path = $this->root()."/{$sha256}.{$extension}";

            if (is_file($path) && ! is_link($path)) {
                return $path;
            }
        }

        return null;
    }

    private function fetch(string $url, string $sha256): ?string
    {
        $temporary = $this->root().'/.incoming-'.Str::uuid();

        try {
            File::ensureDirectoryExists($this->root(), 0775);
            $this->fetcher->download($url, $temporary, self::MAX_BYTES, $sha256);
            $info = @getimagesize($temporary);
            $extension = is_array($info) ? (self::TYPES[$info[2]] ?? null) : null;

            if ($extension === null || $info[0] < 1 || $info[1] < 1
                || $info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
                return null;
            }

            $target = $this->root()."/{$sha256}.{$extension}";

            return @rename($temporary, $target) || is_file($target) ? $target : null;
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($temporary);
        }
    }

    private function root(): string
    {
        return storage_path('app/extension-previews');
    }
}
