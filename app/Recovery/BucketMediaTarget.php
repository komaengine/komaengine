<?php

namespace App\Recovery;

use App\Media\MediaStorage;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemOperator;

/**
 * A new, empty bucket prefix that a full-site restore puts media into
 * (--media-target=bucket). Its settings come from a credentials file the
 * operator writes: one NAME=value per line with the MEDIA_S3_* names and
 * rules of .env (docs/storage.md). Like --database-credentials, the file
 * must be an absolute, regular file that group and other users cannot
 * read; it must also belong to the user running the restore. Only
 * describe() and summary() leave this object, never the key or secret.
 */
final class BucketMediaTarget
{
    /** The names a credentials file may set. */
    private const NAMES = [
        'MEDIA_DISK_DRIVER', 'MEDIA_S3_BUCKET', 'MEDIA_S3_REGION', 'MEDIA_S3_ENDPOINT', 'MEDIA_S3_ACCESS_KEY_ID',
        'MEDIA_S3_SECRET_ACCESS_KEY', 'MEDIA_S3_PATH_STYLE', 'MEDIA_S3_PREFIX', 'MEDIA_S3_ALLOW_HTTP',
    ];

    /** @param  array<string, mixed>  $config  the bucket disk's settings */
    private function __construct(private readonly array $config) {}

    public static function fromCredentialsFile(?string $file): self
    {
        if (! is_string($file) || ! str_starts_with($file, DIRECTORY_SEPARATOR) || str_contains($file, "\0")
            || ! is_file($file) || is_link($file)) {
            throw new SiteBackupException('A bucket media target needs --media-credentials: the absolute path of a credentials file with the target bucket\'s MEDIA_S3_* values.');
        }
        self::assertNoSymlinks($file);

        $mode = fileperms($file);
        if ($mode === false || ($mode & 0077) !== 0) {
            throw new SiteBackupException('The media credentials file must not be accessible to group or other users (chmod 600).');
        }
        if (fileowner($file) !== self::effectiveUser()) {
            throw new SiteBackupException('The media credentials file must belong to the user running the restore.');
        }

        $resolved = realpath($file);
        $contents = $resolved === false || filesize($resolved) > 65536 ? false : file_get_contents($resolved);
        if (! is_string($contents)) {
            throw new SiteBackupException('The media credentials file is unsafe or could not be read.');
        }

        $values = self::values($contents);
        if (($values['MEDIA_DISK_DRIVER'] ?? MediaStorage::S3) !== MediaStorage::S3) {
            throw new SiteBackupException('MEDIA_DISK_DRIVER in the media credentials file must be s3, or left out.');
        }

        $config = MediaStorage::diskConfig(['MEDIA_DISK_DRIVER' => MediaStorage::S3] + $values);
        if (($config['driver'] ?? null) !== MediaStorage::S3) {
            $problems = [];
            foreach ((array) ($config['invalid'] ?? []) as $name => $reason) {
                $problems[] = "{$name} {$reason}";
            }

            throw new SiteBackupException('The media credentials file cannot be used: '.implode('; ', $problems).'. See docs/storage.md.');
        }

        return new self($config);
    }

    /**
     * @return array{driver: string, bucket: string, endpoint: string, region: string, prefix: string}
     */
    public function describe(): array
    {
        return MediaStorage::describeBucket($this->config);
    }

    public function summary(): string
    {
        return MediaStorage::summarize($this->describe());
    }

    /**
     * The target's disk with the transfer timeout. $extra reaches the SDK
     * client, such as a test's handler.
     *
     * @param  array<string, mixed>  $extra
     */
    public function disk(array $extra = []): FilesystemOperator
    {
        return Storage::build(MediaStorage::transferConfig($this->config) + $extra)->getDriver();
    }

    /**
     * Whether this is the bucket prefix the running site uses for media, or
     * a folder that holds it or sits inside it: the same bucket at the same
     * endpoint, as written.
     *
     * @param  array<string, mixed>  $active  the running site's media disk settings
     */
    public function overlaps(array $active): bool
    {
        if (($active['driver'] ?? null) !== MediaStorage::S3
            || ($active['bucket'] ?? null) !== $this->config['bucket']
            || self::endpoint($active) !== self::endpoint($this->config)) {
            return false;
        }

        $mine = (string) ($this->config['root'] ?? '');
        $theirs = trim((string) ($active['root'] ?? ''), '/');

        return $mine === '' || $theirs === ''
            || str_starts_with($mine.'/', $theirs.'/') || str_starts_with($theirs.'/', $mine.'/');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return $this->describe();
    }

    /**
     * @return array<string, string>
     */
    private static function values(#[\SensitiveParameter] string $contents): array
    {
        if (str_contains($contents, "\0")) {
            throw new SiteBackupException('The media credentials file is not a text file.');
        }

        $values = [];
        foreach (preg_split('/\r?\n/', $contents) ?: [] as $index => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            // The value is never part of a message.
            if (preg_match('/\A([A-Z][A-Z0-9_]*)\s*=\s*(.*)\z/D', $line, $matches) !== 1) {
                throw new SiteBackupException('Line '.($index + 1).' of the media credentials file is not NAME=value.');
            }
            [, $name, $value] = $matches;
            if (! in_array($name, self::NAMES, true)) {
                throw new SiteBackupException("The media credentials file sets {$name}, which is not a bucket media setting.");
            }
            if (array_key_exists($name, $values)) {
                throw new SiteBackupException("The media credentials file sets {$name} twice.");
            }
            if (strlen($value) >= 2 && in_array($value[0], ['"', "'"], true) && str_ends_with($value, $value[0])) {
                $value = substr($value, 1, -1);
            }

            $values[$name] = $value;
        }

        return $values;
    }

    /** @param  array<string, mixed>  $config */
    private static function endpoint(array $config): string
    {
        $endpoint = $config['endpoint'] ?? null;
        $parts = is_string($endpoint) && $endpoint !== '' ? parse_url($endpoint) : false;
        if (! is_array($parts)) {
            return 'Amazon S3';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));

        return $scheme.'://'.strtolower((string) ($parts['host'] ?? '')).':'.($parts['port'] ?? ($scheme === 'http' ? 80 : 443));
    }

    private static function effectiveUser(): int|false
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
    }

    private static function assertNoSymlinks(string $path): void
    {
        $cursor = '';
        foreach (explode(DIRECTORY_SEPARATOR, trim($path, DIRECTORY_SEPARATOR)) as $segment) {
            if ($segment === '') {
                continue;
            }
            $cursor .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($cursor)) {
                throw new SiteBackupException('The media credentials path contains a symbolic link.');
            }
        }
    }
}
