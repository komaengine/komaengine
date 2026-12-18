<?php

namespace App\Media;

use App\Branding\SiteBranding;
use Illuminate\Database\Connection;

/**
 * The media files the database names: every page image, cover, cover
 * thumbnail, logo, and site icon. A bucket listing cannot show what is
 * missing from it, so full-site backups and media migrations compare what
 * they copied with this list.
 */
final class ReferencedMedia
{
    /**
     * @return iterable<string>
     */
    public static function paths(Connection $connection): iterable
    {
        foreach ($connection->table('pages')->select(['id', 'image_path'])->lazyById(1000) as $page) {
            if (is_string($page->image_path) && $page->image_path !== '') {
                yield $page->image_path;
            }
        }

        foreach ($connection->table('series')->select(['id', 'cover_path', 'cover_thumbnail_path'])->lazyById(1000) as $series) {
            foreach ([$series->cover_path, $series->cover_thumbnail_path] as $path) {
                if (is_string($path) && $path !== '') {
                    yield $path;
                }
            }
        }

        // As SiteBranding reads them: a path it would not serve is no logo.
        foreach ($connection->table('settings')->whereIn('key', [SiteBranding::LOGO, SiteBranding::ICON])->pluck('value') as $value) {
            $stored = is_string($value) ? json_decode($value, true) : null;
            $path = is_array($stored) ? ($stored['path'] ?? null) : null;
            if (is_string($path) && preg_match('#\A'.SiteBranding::DIRECTORY.'/'.SiteBranding::FILE_PATTERN.'\z#', $path) === 1) {
                yield $path;
            }
        }
    }
}
