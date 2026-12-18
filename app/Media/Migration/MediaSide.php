<?php

namespace App\Media\Migration;

use App\Media\MediaStorage;
use App\Recovery\MediaKeys;
use RuntimeException;

/**
 * One end of a media migration: the local media folder or a bucket prefix.
 * Object keys are the same relative paths on both (pages/…, covers/…,
 * branding/…, plugins/…); KomaEngine's own .koma/ folder is never one of
 * them. Every key is held to MediaKeys::isSafe() before it is used (rule 10).
 */
abstract class MediaSide
{
    public const LOCAL = 'local';

    public const BUCKET = 'bucket';

    /** local or bucket. */
    abstract public function kind(): string;

    /**
     * As MediaStorage::describe() gives the media disk when it is this side.
     *
     * @return array<string, string>
     */
    abstract public function describe(): array;

    /**
     * The media disk settings that make this side the media disk.
     *
     * @return array<string, mixed>
     */
    abstract public function diskConfig(): array;

    /**
     * Every object, as key => [bytes, fingerprint]. The fingerprint changes
     * when the object does (its size and time, and a bucket's ETag).
     *
     * @return iterable<string, array{0: int, 1: string}>
     *
     * @throws MediaMigrationFailed for a name that is not a plain relative path
     */
    abstract public function objects(): iterable;

    /** @return resource */
    abstract public function readStream(string $key);

    /**
     * Stores an object from a stream. A local folder hashes what it writes
     * and returns [bytes, SHA-256]; a bucket returns null.
     *
     * @param  resource  $input
     * @return array{0: int, 1: string}|null
     */
    abstract public function writeStream(string $key, $input): ?array;

    /** @param  list<string>  $keys */
    abstract public function delete(array $keys): void;

    public function summary(): string
    {
        return MediaStorage::summarize($this->describe());
    }

    /**
     * Reads an object and returns [bytes, SHA-256].
     *
     * @return array{0: int, 1: string}
     */
    public function hash(string $key): array
    {
        return self::hashStream($this->readStream($key));
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return $this->describe();
    }

    /**
     * @param  resource|mixed  $stream
     * @return array{0: int, 1: string}
     */
    protected static function hashStream(mixed $stream): array
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('The media object could not be opened.');
        }

        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false || ($chunk === '' && (stream_get_meta_data($stream)['timed_out'] ?? false))) {
                    throw new RuntimeException('The media object could not be read to the end.');
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
            }
        } finally {
            fclose($stream);
        }

        return [$bytes, hash_final($hash)];
    }

    protected static function unsafeKey(string $key): MediaMigrationFailed
    {
        return new MediaMigrationFailed('unsafe_key', 'The media holds a file whose name is not a plain relative path (letters, digits, ., _, and -, separated by /): "'
            .MediaKeys::printable($key).'". Rename or remove it, then run the migration again. Nothing was switched.');
    }
}
