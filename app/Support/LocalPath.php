<?php

namespace App\Support;

use Illuminate\Http\Request;

/** A path on this site to send a visitor back to, taken from a link or a form. */
final class LocalPath
{
    /** The path when it can only lead to this site, or null. */
    public static function safe(mixed $path): ?string
    {
        if (! is_string($path)
            || ! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return null;
        }

        return $path;
    }

    /** The full address of a safe path. It already holds the folder a site is installed in. */
    public static function url(Request $request, string $path): string
    {
        return $request->getSchemeAndHttpHost().$path;
    }
}
