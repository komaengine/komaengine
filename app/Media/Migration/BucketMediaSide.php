<?php

namespace App\Media\Migration;

use App\Media\MediaStorage;
use App\Recovery\MediaKeys;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use RuntimeException;

/**
 * A bucket prefix as one end of a migration, through a disk built from the
 * bucket settings with MediaStorage's transfer timeout, so one large object
 * does not fail the run. Only describe() and summary() leave this object,
 * never the key or secret.
 */
final class BucketMediaSide extends MediaSide
{
    /** Keys per DeleteObjects request; providers accept up to 1,000. */
    private const DELETE_BATCH = 500;

    private ?AwsS3V3Adapter $disk = null;

    /** @param  array<string, mixed>  $config  bucket disk settings from MediaStorage::diskConfig() */
    public function __construct(private readonly array $config) {}

    public function kind(): string
    {
        return self::BUCKET;
    }

    /** @return array<string, string> */
    public function describe(): array
    {
        return MediaStorage::describeBucket($this->config);
    }

    /** @return array<string, mixed> */
    public function diskConfig(): array
    {
        return $this->config;
    }

    public function operator(): FilesystemOperator
    {
        return $this->disk()->getDriver();
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    public function objects(): iterable
    {
        foreach ($this->operator()->listContents('', true) as $item) {
            if (! $item instanceof FileAttributes || MediaKeys::isOwn($key = $item->path())) {
                continue;
            }
            if (! MediaKeys::isSafe($key)) {
                throw self::unsafeKey($key);
            }

            $bytes = (int) $item->fileSize();
            $etag = trim((string) ($item->extraMetadata()['ETag'] ?? ''), '"');

            yield $key => [$bytes, $bytes.':'.(int) $item->lastModified().':'.$etag];
        }
    }

    /** @return resource */
    public function readStream(string $key)
    {
        return $this->operator()->readStream($key);
    }

    /**
     * @param  resource  $input
     */
    public function writeStream(string $key, $input): ?array
    {
        try {
            $this->operator()->writeStream($key, $input);
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
        }

        return null;
    }

    /**
     * Deletes in batches of DELETE_BATCH keys with one request each.
     *
     * @param  list<string>  $keys
     */
    public function delete(array $keys): void
    {
        $disk = $this->disk();

        foreach (array_chunk(array_values($keys), self::DELETE_BATCH) as $batch) {
            $result = $disk->getClient()->deleteObjects([
                'Bucket' => $this->config['bucket'],
                'Delete' => [
                    'Objects' => array_map(fn (string $key) => ['Key' => $disk->path($key)], $batch),
                    'Quiet' => true,
                ],
            ]);

            if (($result['Errors'] ?? []) !== []) {
                throw new RuntimeException('The bucket refused to delete '.count($result['Errors']).' media objects.');
            }
        }
    }

    private function disk(): AwsS3V3Adapter
    {
        if ($this->disk === null) {
            $disk = Storage::build(['throw' => true] + MediaStorage::transferConfig($this->config));
            if (! $disk instanceof AwsS3V3Adapter) {
                throw new RuntimeException('The bucket disk could not be built.');
            }
            $this->disk = $disk;
        }

        return $this->disk;
    }
}
