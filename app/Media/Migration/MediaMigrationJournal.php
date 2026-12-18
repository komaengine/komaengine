<?php

namespace App\Media\Migration;

use RuntimeException;

/**
 * Per-object progress of one media migration, one JSON line per event in
 * storage/app/media-migration/<id>.jsonl: an object copied and read back
 * (key, size, SHA-256, and the source's fingerprint when it was listed),
 * verified in a verify round, removed from the target, or found wrong and to
 * be copied again. A resumed run replays it, so nothing already copied and
 * unchanged is copied twice. It holds object keys and hashes, nothing else.
 */
final class MediaMigrationJournal
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private readonly string $path) {}

    public static function directory(): string
    {
        return storage_path('app/media-migration');
    }

    public static function for(string $id): self
    {
        return new self(self::directory().DIRECTORY_SEPARATOR.$id.'.jsonl');
    }

    /** The folder for journals and the lock, private to the PHP user. */
    public static function ensureDirectory(): string
    {
        $directory = self::directory();

        if (is_link($directory) || (file_exists($directory) && ! is_dir($directory))) {
            throw new RuntimeException('storage/app/media-migration must be a folder, not a link.');
        }
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('storage/app/media-migration could not be created.');
        }

        return $directory;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * Replays the journal: every object copied and not since removed or found
     * wrong, as key => [bytes, SHA-256, source fingerprint, verify round].
     *
     * @return array<string, array{0: int, 1: string, 2: string, 3: int}>
     */
    public function load(): array
    {
        $entries = [];
        $handle = is_file($this->path) ? fopen($this->path, 'rb') : false;
        if ($handle === false) {
            return [];
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $record = json_decode($line, true);
                // A line cut short by a crash is ignored; that object is copied again.
                if (! is_array($record) || ! is_string($key = $record['key'] ?? null)) {
                    continue;
                }

                if (is_string($record['sha256'] ?? null)) {
                    $entries[$key] = [(int) ($record['size'] ?? 0), $record['sha256'], (string) ($record['fingerprint'] ?? ''), 0];
                } elseif (isset($record['verified'], $entries[$key])) {
                    $entries[$key][3] = (int) $record['verified'];
                } elseif (($record['removed'] ?? false) === true || ($record['invalid'] ?? false) === true) {
                    unset($entries[$key]);
                }
            }
        } finally {
            fclose($handle);
        }

        return $entries;
    }

    public function copied(string $key, int $bytes, string $sha256, string $fingerprint): void
    {
        $this->append(['key' => $key, 'size' => $bytes, 'sha256' => $sha256, 'fingerprint' => $fingerprint, 'copied' => true]);
    }

    public function verified(string $key, int $round): void
    {
        $this->append(['key' => $key, 'verified' => $round]);
    }

    public function removed(string $key): void
    {
        $this->append(['key' => $key, 'removed' => true]);
    }

    /** The target's copy did not match; the next delta copies it again. */
    public function invalid(string $key): void
    {
        $this->append(['key' => $key, 'invalid' => true]);
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
    }

    /** @param  array<string, mixed>  $record */
    private function append(array $record): void
    {
        if (! is_resource($this->handle)) {
            self::ensureDirectory();
            $handle = fopen($this->path, 'ab');
            if ($handle === false) {
                throw new RuntimeException('The media migration journal could not be opened.');
            }
            @chmod($this->path, 0600);
            $this->handle = $handle;
        }

        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
        if (fwrite($this->handle, $line) !== strlen($line) || ! fflush($this->handle)) {
            throw new RuntimeException('The media migration journal could not be written.');
        }
    }
}
