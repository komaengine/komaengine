<?php

namespace App\Media;

use App\Models\Page;
use App\Models\Series;

/**
 * The one place media URLs are made: pages, covers and thumbnails, and the
 * site logo and icon. Each is the route on this site, as always, unless a
 * CDN is set (MediaCdn) and the media is public to everyone (PublicMedia):
 * then the same path is on the CDN's host, with a `v` parameter that
 * changes when the file does (branding names carry their own hash). The
 * CDN fetches that path from this site.
 *
 * Callers that pass `$cdn = false`, the admin screens, always get this
 * site's own URL.
 */
final class MediaUrls
{
    public function __construct(
        private readonly MediaCdn $cdn,
        private readonly PublicMedia $public,
    ) {}

    public function page(Page $page, bool $cdn = true): string
    {
        $page->loadMissing('chapter.series');

        $url = route('media.page', [
            'series' => $page->chapter->series,
            'chapter' => $page->chapter,
            'page' => $page,
        ]);

        $base = $cdn ? $this->cdn->url() : null;
        if ($base === null || ! $this->public->chapter($page->chapter)) {
            return $url;
        }

        // A replaced page has a new image path and a new update time.
        return $this->onCdn($base, $url, $page->image_path.'|'.$page->updated_at?->getTimestamp());
    }

    /** A cover or thumbnail; the series must have a cover. */
    public function series(Series $series, string $variant, bool $cdn = true): string
    {
        $url = route('media.series', ['series' => $series, 'variant' => $variant]);

        $base = $cdn ? $this->cdn->url() : null;
        if ($base === null || ! $this->public->series($series)) {
            return $url;
        }

        // A new cover is stored under a new path.
        $path = $variant === 'thumbnail' ? ($series->cover_thumbnail_path ?: $series->cover_path) : $series->cover_path;

        return $this->onCdn($base, $url, (string) $path);
    }

    /** A logo or icon file name from SiteBranding, which carries a content hash. */
    public function branding(string $file, bool $cdn = true): string
    {
        $url = route('branding', ['file' => $file]);

        $base = $cdn ? $this->cdn->url() : null;

        return $base === null ? $url : $this->onCdn($base, $url, null);
    }

    /** The URL's path and query on the CDN's host, versioned when `$version` is given. */
    private function onCdn(string $base, string $url, ?string $version): string
    {
        $query = array_filter([
            parse_url($url, PHP_URL_QUERY),
            $version === null ? null : MediaCdn::VERSION.'='.substr(hash('sha256', $version), 0, 12),
        ]);

        return $base.parse_url($url, PHP_URL_PATH).($query === [] ? '' : '?'.implode('&', $query));
    }
}
