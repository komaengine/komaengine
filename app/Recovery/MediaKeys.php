<?php

namespace App\Recovery;

/**
 * Bucket object keys as full-site backups see them. A key becomes a file
 * under storage/public/media/ in a backup and under storage/app/media/ in a
 * local restore, so it is treated like a path from a ZIP: it must be a plain
 * relative path that the v1 verifier accepts, or the whole backup or restore
 * stops.
 */
final class MediaKeys
{
    /** KomaEngine's own folder in a bucket prefix: the marker and probe files. */
    public const OWN_FOLDER = '.koma';

    /** Whether a key is in KomaEngine's own folder, which is never backed up. */
    public static function isOwn(string $key): bool
    {
        return $key === self::OWN_FOLDER || str_starts_with($key, self::OWN_FOLDER.'/');
    }

    /**
     * Non-empty segments of letters, digits, dots, dashes, and underscores,
     * none of them . or .., within the lengths a file system allows.
     */
    public static function isSafe(string $key): bool
    {
        if ($key === '' || strlen($key) > 1024) {
            return false;
        }

        foreach (explode('/', $key) as $segment) {
            if ($segment === '.' || $segment === '..' || strlen($segment) > 255
                || preg_match('/\A[A-Za-z0-9._-]+\z/D', $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** A key fit for a message: other bytes become ?, and a long key is cut. */
    public static function printable(string $key): string
    {
        $shown = (string) preg_replace('/[^\x20-\x7E]/', '?', $key);

        return strlen($shown) > 120 ? substr($shown, 0, 117).'...' : $shown;
    }
}
