<?php

namespace App\Media;

use Illuminate\Support\Facades\Storage;
use League\Flysystem\PathTraversalDetected;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Sends files from the media disk. Series covers and thumbnails, chapter
 * pages, and the site logo and icon all leave the server through here, so
 * path containment and caching headers are decided in one place.
 *
 * Only the local media disk is supported. A path that is empty, missing, or
 * resolves outside the disk root (a `..` segment or a symbolic link) is a 404.
 */
class MediaDelivery
{
    /** Pages and covers: never kept by a browser or a shared cache. */
    public function protectedFile(?string $path): BinaryFileResponse
    {
        $response = response()->file($this->resolve($path), [
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /**
     * Files whose name carries a content hash, such as the site logo: the
     * response never changes and may be cached publicly for a year.
     */
    public function immutableFile(string $path, string $contentType): BinaryFileResponse
    {
        $response = response()->file($this->resolve($path), [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'public, max-age=31536000, immutable');

        return $response;
    }

    /** The real path of a file inside the media disk root, or a 404. */
    protected function resolve(?string $path): string
    {
        if (! is_string($path) || $path === '') {
            abort(404);
        }

        $disk = Storage::disk('media');

        try {
            $exists = $disk->exists($path);
        } catch (PathTraversalDetected) {
            $exists = false;
        }
        if (! $exists) {
            abort(404);
        }

        $resolved = realpath($disk->path($path));
        $root = realpath($disk->path(''));
        if ($resolved === false || $root === false || ! str_starts_with($resolved, $root.DIRECTORY_SEPARATOR)) {
            abort(404);
        }

        return $resolved;
    }
}
