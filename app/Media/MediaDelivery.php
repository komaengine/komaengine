<?php

namespace App\Media;

use Aws\Exception\AwsException;
use DateTimeImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathTraversalDetected;
use League\Flysystem\UnableToReadFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Sends files from the media disk. Series covers and thumbnails, chapter
 * pages, and the site logo and icon all leave the server through here, so
 * containment and caching headers are decided in one place.
 *
 * A local disk sends the file itself: a path that is empty, missing, or
 * resolves outside the disk root (a `..` segment or a symbolic link) is a 404.
 *
 * Any other disk, such as an S3 bucket, is streamed through the app with the
 * same caching headers. A key that is not plainly inside the disk is a 404
 * before any storage call, and so is a missing object; a storage failure is
 * a 503 whose log line names neither the endpoint nor a credential.
 *
 * With a CDN set (MediaCdn), pages and covers that are public to everyone
 * (PublicMedia) go out as sharedFile(), and those answers and branding files
 * are marked so ShareableMediaResponses sends them without cookies.
 */
class MediaDelivery
{
    /** The longest key sent to a disk without local paths, in bytes. */
    public const MAX_KEY_BYTES = 1024;

    /** What a streamed page or cover may be sent as, by file extension. */
    protected const CONTENT_TYPES = [
        'webp' => 'image/webp',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'avif' => 'image/avif',
    ];

    /** Bytes read from storage and written to the reader at a time. */
    protected const CHUNK_BYTES = 65536;

    /** Pages and covers: never kept by a browser or a shared cache. */
    public function protectedFile(?string $path): Response
    {
        $headers = [
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $response = $this->servesLocalFiles()
            ? response()->file($this->resolve($path), $headers)
            : $this->stream($path, null, $headers);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /**
     * Pages and covers that are public to everyone, on a site with a CDN:
     * the CDN and browsers may keep them for MediaCdn::MAX_AGE seconds. The
     * caller has applied rule E (PublicMedia); nothing here asks who is
     * reading.
     */
    public function sharedFile(?string $path): Response
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
        ];

        $response = $this->servesLocalFiles()
            ? response()->file($this->resolve($path), $headers)
            : $this->stream($path, null, $headers);
        $response->headers->set('Cache-Control', 'public, max-age='.MediaCdn::MAX_AGE);
        request()->attributes->set(MediaCdn::SHARED, true);

        return $response;
    }

    /**
     * Files whose name carries a content hash, such as the site logo: the
     * response never changes and may be cached publicly for a year.
     */
    public function immutableFile(string $path, string $contentType): Response
    {
        $headers = [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
        ];

        $response = $this->servesLocalFiles()
            ? response()->file($this->resolve($path), $headers)
            : $this->stream($path, $contentType, $headers);
        $response->headers->set('Cache-Control', 'public, max-age=31536000, immutable');

        // Branding is public to everyone; with a CDN it must reach it without cookies.
        if (app(MediaCdn::class)->enabled()) {
            request()->attributes->set(MediaCdn::SHARED, true);
        }

        return $response;
    }

    /** Whether the media disk keeps its files at real local paths. */
    protected function servesLocalFiles(): bool
    {
        $disk = Storage::disk('media');

        return $disk instanceof FilesystemAdapter && $disk->getAdapter() instanceof LocalFilesystemAdapter;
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

    /**
     * Streams a file from a disk without local paths. The content type comes
     * from the caller or the key's extension, never from the stored object.
     * A HEAD request reads no body.
     *
     * @param  array<string, string>  $headers
     */
    protected function stream(?string $path, ?string $contentType, array $headers): StreamedResponse
    {
        if (! is_string($path) || ! $this->isContainedKey($path)) {
            abort(404);
        }

        $contentType ??= self::CONTENT_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        if ($contentType === null) {
            abort(404);
        }

        $disk = Storage::disk('media');

        try {
            $size = $disk->size($path);
            $modified = $disk->lastModified($path);
            $stream = null;

            if (! request()->isMethod('HEAD')) {
                $stream = $disk->readStream($path);

                if (! is_resource($stream)) {
                    throw UnableToReadFile::fromLocation($path, 'the disk returned no stream');
                }
            }
        } catch (PathTraversalDetected) {
            abort(404);
        } catch (FilesystemException|AwsException $exception) {
            $this->missingOrUnavailable($disk, $path, $exception);
        }

        $response = new StreamedResponse(function () use ($stream): void {
            if ($stream === null) {
                return;
            }

            try {
                while (! feof($stream) && ! connection_aborted()) {
                    $chunk = fread($stream, self::CHUNK_BYTES);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    echo $chunk;
                    flush();
                }
            } finally {
                fclose($stream);
            }
        }, Response::HTTP_OK, $headers + [
            'Content-Type' => $contentType,
            'Content-Length' => (string) $size,
        ]);
        $response->setLastModified(DateTimeImmutable::createFromFormat('U', (string) $modified));

        return $response;
    }

    /**
     * Whether a key names a file inside the disk: not empty, at most
     * MAX_KEY_BYTES, not absolute, and free of backslashes, control
     * characters, and empty, `.`, or `..` segments, also once
     * percent-decoded. Checked before any storage call.
     */
    protected function isContainedKey(string $key): bool
    {
        if ($key === '' || strlen($key) > self::MAX_KEY_BYTES) {
            return false;
        }

        do {
            if (str_starts_with($key, '/') || str_contains($key, '\\') || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
                return false;
            }

            foreach (explode('/', $key) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    return false;
                }
            }

            $previous = $key;
            $key = rawurldecode($key);
        } while ($key !== $previous);

        return true;
    }

    /**
     * Answers a failed storage call: a 404 when the object is not there, a
     * 503 when storage cannot say. A request that got no answer at all is a
     * 503 at once: it cannot mean the object is missing, and asking again
     * would only hold the reader for another timeout. The log line names the
     * key and the kind of error, never the endpoint, a credential, or a
     * signed URL.
     */
    protected function missingOrUnavailable(Filesystem $disk, string $path, Throwable $failure): never
    {
        $aws = MediaStorage::awsCause($failure);

        if ($aws === null || $aws->getResponse() !== null) {
            try {
                $exists = $disk->exists($path);
            } catch (PathTraversalDetected) {
                abort(404);
            } catch (FilesystemException|AwsException) {
                $exists = true;
            }

            if (! $exists) {
                abort(404);
            }
        }

        Log::warning('Media storage did not answer, so a media file was not sent.', ['path' => $path]
            + MediaStorage::failureContext($failure));

        abort(503);
    }
}
