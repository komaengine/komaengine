<?php

namespace App\Support\Zip;

use Throwable;
use ZipArchive;

/**
 * Unpacks a plugin, theme, or core package ZIP into an empty folder.
 *
 * Every entry is checked before anything is written: names must be plain
 * relative paths made of `[A-Za-z0-9._@+~-]` segments, with no `.` or `..`
 * segment, no absolute path, backslash, NUL, or empty segment, and no two
 * names that match ignoring case. Links, special files, and encrypted
 * entries are refused, as are archives over the entry-count, per-entry,
 * total, or compression-ratio limits. Entries are then streamed out with a
 * byte cap, and on any failure the folder is emptied again.
 */
final class SafeZipExtractor
{
    private const SEGMENT = '/\A[A-Za-z0-9._@+~-]+\z/D';

    private const MAX_PATH_BYTES = 1024;

    private const MAX_SEGMENT_BYTES = 255;

    private const CHUNK_BYTES = 1048576;

    private const TYPE_MASK = 0170000;

    private const TYPE_FILE = 0100000;

    private const TYPE_DIRECTORY = 0040000;

    /**
     * Returns the entry count, the bytes written, and, when $requireSingleRoot
     * is set, the name of the one top-level folder.
     *
     * @return array{entries: int, bytes: int, root: ?string}
     *
     * @throws UnsafeZipException
     */
    public function extract(string $zipPath, string $emptyTarget, ZipLimits $limits, bool $requireSingleRoot = false): array
    {
        $target = rtrim($emptyTarget, '/');
        $this->assertEmptyDirectory($target);

        $zip = new ZipArchive;

        if (! is_file($zipPath) || $zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new UnsafeZipException('The file is not a readable ZIP archive.');
        }

        try {
            [$entries, $root] = $this->inspect($zip, $limits, $requireSingleRoot);

            try {
                $written = $this->unpack($zip, $entries, $target, $limits);
            } catch (Throwable $exception) {
                $this->removeContents($target);

                throw $exception instanceof UnsafeZipException
                    ? $exception
                    : new UnsafeZipException('The archive could not be unpacked completely.', 0, $exception);
            }
        } finally {
            $zip->close();
        }

        return ['entries' => count($entries), 'bytes' => $written, 'root' => $root];
    }

    /**
     * @return array{0: list<array{index: int, path: string, directory: bool, size: int}>, 1: ?string}
     */
    private function inspect(ZipArchive $zip, ZipLimits $limits, bool $requireSingleRoot): array
    {
        if ($zip->numFiles < 1) {
            throw new UnsafeZipException('The archive is empty.');
        }

        if ($zip->numFiles > $limits->maxEntries) {
            throw new UnsafeZipException("The archive has more than {$limits->maxEntries} entries.");
        }

        $entries = [];
        $exact = [];
        $folded = [];
        $files = [];
        $roots = [];
        $expanded = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index, ZipArchive::FL_UNCHANGED);
            $name = is_array($stat) ? ($stat['name'] ?? null) : null;

            if (! is_string($name)) {
                throw new UnsafeZipException('The archive has an unreadable entry.');
            }

            $directory = str_ends_with($name, '/');
            $path = $directory ? substr($name, 0, -1) : $name;
            $label = self::label($name);

            if (! self::safePath($path)) {
                throw new UnsafeZipException("The archive has an unsafe entry name: {$label}");
            }

            $key = strtolower($path);

            if (isset($exact[$path])) {
                throw new UnsafeZipException("The archive has two entries named {$label}");
            }

            if (isset($folded[$key])) {
                throw new UnsafeZipException("The archive has two entries whose names differ only in case: {$label}");
            }

            $exact[$path] = true;
            $folded[$key] = true;

            if ($this->isLinkOrSpecial($zip, $index, $directory)) {
                throw new UnsafeZipException("The archive has a link or special file: {$label}");
            }

            $size = (int) ($stat['size'] ?? -1);
            $compressed = (int) ($stat['comp_size'] ?? -1);

            if ($size < 0 || $compressed < 0 || (int) ($stat['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_NONE) {
                throw new UnsafeZipException("The archive has an unreadable or encrypted entry: {$label}");
            }

            if ($directory && $size !== 0) {
                throw new UnsafeZipException("The archive has a folder entry with contents: {$label}");
            }

            if (! $directory) {
                if ($size > $limits->maxEntryBytes) {
                    throw new UnsafeZipException("The archive entry {$label} is larger than {$limits->maxEntryBytes} bytes.");
                }

                if ($size > 0 && ($compressed === 0 || $size / $compressed > $limits->maxCompressionRatio)) {
                    throw new UnsafeZipException("The archive entry {$label} is compressed more than {$limits->maxCompressionRatio} to 1.");
                }

                if ($expanded > $limits->maxExpandedBytes - $size) {
                    throw new UnsafeZipException("The archive expands to more than {$limits->maxExpandedBytes} bytes.");
                }

                $expanded += $size;
                $files[$key] = true;
            }

            if ($requireSingleRoot && ! $directory && ! str_contains($path, '/')) {
                throw new UnsafeZipException("The archive has a file outside its top-level folder: {$label}");
            }

            $roots[explode('/', $path, 2)[0]] = true;
            $entries[] = ['index' => $index, 'path' => $path, 'directory' => $directory, 'size' => $size];
        }

        // An entry cannot live inside a name another entry uses as a file.
        foreach ($entries as $entry) {
            $prefix = '';

            foreach (array_slice(explode('/', strtolower($entry['path'])), 0, -1) as $segment) {
                $prefix = $prefix === '' ? $segment : $prefix.'/'.$segment;

                if (isset($files[$prefix])) {
                    throw new UnsafeZipException('The archive uses a file as a folder: '.self::label($entry['path']));
                }
            }
        }

        if ($requireSingleRoot && count($roots) !== 1) {
            throw new UnsafeZipException('The archive must hold exactly one top-level folder.');
        }

        return [$entries, $requireSingleRoot ? (string) array_key_first($roots) : null];
    }

    /**
     * @param  list<array{index: int, path: string, directory: bool, size: int}>  $entries
     */
    private function unpack(ZipArchive $zip, array $entries, string $target, ZipLimits $limits): int
    {
        $written = 0;

        foreach ($entries as $entry) {
            if ($entry['directory']) {
                $this->makeDirectories($target, $entry['path']);

                continue;
            }

            $parent = dirname($entry['path']);

            if ($parent !== '.') {
                $this->makeDirectories($target, $parent);
            }

            $written += $this->copyEntry($zip, $entry, $target.'/'.$entry['path'], $limits->maxExpandedBytes - $written);
        }

        return $written;
    }

    /**
     * @param  array{index: int, path: string, directory: bool, size: int}  $entry
     */
    private function copyEntry(ZipArchive $zip, array $entry, string $destination, int $remaining): int
    {
        $label = self::label($entry['path']);
        $source = $zip->getStreamIndex($entry['index'], ZipArchive::FL_UNCHANGED);
        // 'x' never opens an existing path, so it cannot write through a link.
        $output = @fopen($destination, 'xb');

        try {
            if (! is_resource($source) || ! is_resource($output)) {
                throw new UnsafeZipException("The archive entry {$label} could not be unpacked.");
            }

            $bytes = 0;

            while (! feof($source)) {
                $chunk = fread($source, self::CHUNK_BYTES);

                if ($chunk === false) {
                    throw new UnsafeZipException("The archive entry {$label} could not be read.");
                }

                $bytes += strlen($chunk);

                if ($bytes > $entry['size'] || $bytes > $remaining) {
                    throw new UnsafeZipException("The archive entry {$label} holds more than its header says.");
                }

                if ($chunk !== '' && fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new UnsafeZipException("The archive entry {$label} could not be written completely.");
                }
            }

            if ($bytes !== $entry['size']) {
                throw new UnsafeZipException("The archive entry {$label} is shorter than its header says.");
            }

            return $bytes;
        } finally {
            if (is_resource($source)) {
                fclose($source);
            }

            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    private function makeDirectories(string $target, string $relative): void
    {
        $path = $target;

        foreach (explode('/', $relative) as $segment) {
            $path .= '/'.$segment;
            $stat = @lstat($path);

            if ($stat !== false) {
                if (($stat['mode'] & self::TYPE_MASK) !== self::TYPE_DIRECTORY) {
                    throw new UnsafeZipException('The archive uses a file as a folder: '.self::label($relative));
                }

                continue;
            }

            if (! @mkdir($path, 0777) && ! is_dir($path)) {
                throw new UnsafeZipException('A folder from the archive could not be created: '.self::label($relative));
            }
        }
    }

    private function assertEmptyDirectory(string $target): void
    {
        $stat = $target === '' ? false : @lstat($target);
        $names = $stat !== false && ($stat['mode'] & self::TYPE_MASK) === self::TYPE_DIRECTORY ? @scandir($target) : false;

        if ($names === false || array_diff($names, ['.', '..']) !== []) {
            throw new UnsafeZipException('The unpack target must be an empty folder.');
        }
    }

    /** Empty the target again without following any link. */
    private function removeContents(string $directory): void
    {
        foreach (array_diff(@scandir($directory) ?: [], ['.', '..']) as $name) {
            $path = $directory.'/'.$name;
            $stat = @lstat($path);

            if ($stat !== false && ($stat['mode'] & self::TYPE_MASK) === self::TYPE_DIRECTORY) {
                $this->removeContents($path);
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
    }

    private function isLinkOrSpecial(ZipArchive $zip, int $index, bool $directory): bool
    {
        $system = 0;
        $attributes = 0;

        if (! $zip->getExternalAttributesIndex($index, $system, $attributes, ZipArchive::FL_UNCHANGED)
            || $system !== ZipArchive::OPSYS_UNIX) {
            return false;
        }

        $type = ($attributes >> 16) & self::TYPE_MASK;

        return $type !== 0 && $type !== ($directory ? self::TYPE_DIRECTORY : self::TYPE_FILE);
    }

    private static function safePath(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_PATH_BYTES) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..' || strlen($segment) > self::MAX_SEGMENT_BYTES
                || preg_match(self::SEGMENT, $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** An entry name safe to put in a message: printable ASCII, at most 120 characters. */
    private static function label(string $name): string
    {
        $printable = preg_replace('/[^\x20-\x7E]/', '?', $name) ?? '?';

        return strlen($printable) > 120 ? substr($printable, 0, 117).'...' : $printable;
    }
}
