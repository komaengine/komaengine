<?php

namespace App\Media;

use App\Branding\SiteBranding;
use App\Media\Watermark\Watermark;
use Illuminate\Database\Connection;

/**
 * The media files the database names: every page image, the original beside a
 * marked one, every cover, cover thumbnail, logo, site icon, and the
 * watermark's logo. A bucket
 * listing cannot show what is missing from it, so full-site backups and media
 * migrations compare what they copied with this list.
 */
final class ReferencedMedia
{
    /**
     * @return iterable<string>
     */
    public static function paths(Connection $connection): iterable
    {
        // An update backs the site up before it adds the column.
        $columns = $connection->getSchemaBuilder()->hasColumn('pages', 'clean_path')
            ? ['image_path', 'clean_path']
            : ['image_path'];

        foreach ($connection->table('pages')->select(['id', ...$columns])->lazyById(1000) as $page) {
            foreach ($columns as $column) {
                if (is_string($page->{$column}) && $page->{$column} !== '') {
                    yield $page->{$column};
                }
            }
        }

        foreach ($connection->table('series')->select(['id', 'cover_path', 'cover_thumbnail_path'])->lazyById(1000) as $series) {
            foreach ([$series->cover_path, $series->cover_thumbnail_path] as $path) {
                if (is_string($path) && $path !== '') {
                    yield $path;
                }
            }
        }

        // As SiteBranding and Watermark read them: a path they would not use is no logo.
        $images = $connection->table('settings')
            ->whereIn('key', [SiteBranding::LOGO, SiteBranding::ICON, Watermark::LOGO])
            ->pluck('value', 'key');

        foreach ($images as $key => $value) {
            $stored = is_string($value) ? json_decode($value, true) : null;
            $path = is_array($stored) ? ($stored['path'] ?? null) : null;

            if ($key === Watermark::LOGO) {
                $path = Watermark::logoPath($stored);
            } elseif (! is_string($path) || preg_match('#\A'.SiteBranding::DIRECTORY.'/'.SiteBranding::FILE_PATTERN.'\z#', $path) !== 1) {
                $path = null;
            }

            if ($path !== null) {
                yield $path;
            }
        }
    }
}
