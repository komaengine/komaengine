<?php

namespace App\Media\Migration;

use App\Media\MediaStorage;
use App\Recovery\MediaKeys;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The local media folder (storage/app/media) as one end of a migration.
 * Files are written as koma:media:protect writes them: no symbolic link
 * anywhere under the folder, folders 0700, files 0600, and each file
 * written to a temporary name and renamed into place, so a reader never
 * sees half a file.
 */
final class LocalMediaSide extends MediaSide
{
    private readonly string $root;

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/\\');
    }

    public function kind(): string
    {
        return self::LOCAL;
    }

    /** @return array<string, string> */
    public function describe(): array
    {
        return ['driver' => MediaStorage::LOCAL];
    }

    /** @return array<string, mixed> */
    public function diskConfig(): array
    {
        return ['driver' => 'local', 'root' => $this->root, 'visibility' => 'private', 'throw' => false, 'report' => false];
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * The folder must be under storage/, outside the public storage folder,
     * and not a link.
     */
    public function assertSafe(): void
    {
        $root = rtrim(str_replace('\\', '/', $this->root), '/');
        $storage = rtrim(str_replace('\\', '/', storage_path()), '/');
        $public = rtrim(str_replace('\\', '/', storage_path('app/public')), '/');

        if ($root === '' || ! str_starts_with($root, $storage.'/') || $root === $public || str_starts_with($root, $public.'/')
            || is_link($this->root) || (file_exists($this->root) && ! is_dir($this->root))) {
            throw new MediaMigrationFailed('local_unsafe', 'The local media folder must be a private folder under storage/ that is not a link, outside storage/app/public. Nothing was switched.');
        }
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    public function objects(): iterable
    {
        $this->assertSafe();
        if (! is_dir($this->root)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        /** @var SplFileInfo $entry */
        foreach ($entries as $entry) {
            $key = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($this->root) + 1));
            if ($entry->isLink() || ! $entry->isFile()) {
                throw new MediaMigrationFailed('local_unsafe', 'The local media folder holds a symbolic link or special file: "'
                    .MediaKeys::printable($key).'". Remove it, then run the migration again. Nothing was switched.');
            }
            if (MediaKeys::isOwn($key)) {
                continue;
            }
            if (! MediaKeys::isSafe($key)) {
                throw self::unsafeKey($key);
            }

            yield $key => [$entry->getSize(), $entry->getSize().':'.$entry->getMTime()];
        }
    }

    /** @return resource */
    public function readStream(string $key)
    {
        $stream = @fopen($this->pathFor($key), 'rb');
        if ($stream === false) {
            throw new RuntimeException('A local media file could not be opened.');
        }

        return $stream;
    }

    /**
     * @param  resource  $input
     * @return array{0: int, 1: string}
     */
    public function writeStream(string $key, $input): array
    {
        $this->assertSafe();
        $destination = $this->pathFor($key);
        $this->ensureDirectory(dirname($destination));
        if (is_link($destination) || (file_exists($destination) && ! is_file($destination))) {
            throw new MediaMigrationFailed('local_unsafe', 'The local media folder has a link or folder where a file goes: "'
                .MediaKeys::printable($key).'". Remove it, then run the migration again. Nothing was switched.');
        }

        $temporary = dirname($destination).DIRECTORY_SEPARATOR.'.koma-migrate-'.bin2hex(random_bytes(8));
        $output = @fopen($temporary, 'xb');
        if ($output === false) {
            fclose($input);
            throw new RuntimeException('A local media file could not be created.');
        }

        try {
            $hash = hash_init('sha256');
            $bytes = 0;
            try {
                while (! feof($input)) {
                    $chunk = fread($input, 1024 * 1024);
                    if ($chunk === false || ($chunk === '' && (stream_get_meta_data($input)['timed_out'] ?? false))) {
                        throw new RuntimeException('A media object could not be read to the end.');
                    }
                    for ($written = 0; $written < strlen($chunk); $written += $result) {
                        $result = fwrite($output, substr($chunk, $written));
                        if ($result === false || $result === 0) {
                            throw new RuntimeException('A local media file could not be written.');
                        }
                    }
                    hash_update($hash, $chunk);
                    $bytes += strlen($chunk);
                }
                if (! fflush($output) || (function_exists('fsync') && ! fsync($output))) {
                    throw new RuntimeException('A local media file could not be written.');
                }
            } finally {
                fclose($input);
                fclose($output);
            }

            if (! @chmod($temporary, 0600) || ! @rename($temporary, $destination)) {
                throw new RuntimeException('A local media file could not be put in place.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return [$bytes, hash_final($hash)];
    }

    /** @param  list<string>  $keys */
    public function delete(array $keys): void
    {
        $folders = [];
        foreach ($keys as $key) {
            $path = $this->pathFor($key);
            if ((is_file($path) || is_link($path)) && ! @unlink($path)) {
                throw new RuntimeException('A local media file could not be removed.');
            }
            $folders[dirname($path)] = true;
        }

        // Folders left empty go too, deepest first, never the media folder itself.
        $folders = array_keys($folders);
        usort($folders, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        foreach ($folders as $folder) {
            while ($folder !== $this->root && str_starts_with($folder, $this->root.DIRECTORY_SEPARATOR)
                && is_dir($folder) && ! is_link($folder) && (new FilesystemIterator($folder))->valid() === false) {
                if (! @rmdir($folder)) {
                    break;
                }
                $folder = dirname($folder);
            }
        }
    }

    /** The file for a key; no part of the path below the media folder may be a link. */
    private function pathFor(string $key): string
    {
        if (! MediaKeys::isSafe($key)) {
            throw self::unsafeKey($key);
        }

        $cursor = $this->root;
        foreach (explode('/', $key) as $segment) {
            $cursor .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($cursor)) {
                throw new MediaMigrationFailed('local_unsafe', 'The local media folder holds a symbolic link: "'
                    .MediaKeys::printable($key).'". Remove it, then run the migration again. Nothing was switched.');
            }
        }

        return $cursor;
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($this->root) && ! @mkdir($this->root, 0700, true) && ! is_dir($this->root)) {
            throw new RuntimeException('The local media folder could not be created.');
        }

        $cursor = $this->root;
        foreach (explode(DIRECTORY_SEPARATOR, ltrim(substr($directory, strlen($this->root)), DIRECTORY_SEPARATOR)) as $segment) {
            if ($segment === '') {
                continue;
            }
            $cursor .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($cursor) || (file_exists($cursor) && ! is_dir($cursor))) {
                throw new MediaMigrationFailed('local_unsafe', 'The local media folder has a link or file where a folder goes. Remove it, then run the migration again. Nothing was switched.');
            }
            if (! is_dir($cursor) && ! @mkdir($cursor, 0700) && ! is_dir($cursor)) {
                throw new RuntimeException('A local media folder could not be created.');
            }
        }
    }
}
