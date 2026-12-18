<?php

namespace Tests\Support;

use App\Media\MediaStorage;
use Aws\S3\S3Client;
use Closure;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Assert;

/**
 * Disks for storage tests. A bucket disk talks to the throwaway S3 server
 * that `KOMA_TEST_S3=1 scripts/test-in-docker.sh` starts, under a prefix of
 * its own; without that server the test is skipped. A path-less disk keeps
 * its files in a temporary folder but, like a bucket, has no local path and
 * no local adapter. Everything a test creates here is removed after it
 * (tests/Pest.php).
 */
final class Buckets
{
    public const SKIP_REASON = 'bucket tests need KOMA_TEST_S3=1';

    /** @var list<Closure> */
    private static array $cleanups = [];

    private static bool $bucketReady = false;

    /**
     * The settings for an S3 disk on the test server, or null without one.
     *
     * @return array<string, mixed>|null
     */
    public static function config(): ?array
    {
        $values = [];

        foreach (['endpoint', 'key', 'secret', 'bucket', 'region'] as $name) {
            $value = getenv('KOMA_TEST_S3_'.strtoupper($name));

            if (! is_string($value) || $value === '') {
                return null;
            }

            $values[$name] = $value;
        }

        return $values + [
            'driver' => 's3',
            'use_path_style_endpoint' => true,
            'throw' => true,
        ];
    }

    public static function disk(): FilesystemAdapter
    {
        $config = self::config() ?? Assert::markTestSkipped(self::SKIP_REASON);

        $disk = Storage::build($config + ['root' => 'koma-tests/'.Str::uuid()]);
        self::ensureBucket($disk->getClient(), $config['bucket']);
        self::$cleanups[] = fn () => $disk->deleteDirectory('');

        return $disk;
    }

    /**
     * The MEDIA_* environment values that point a site at the test server,
     * under a prefix of its own that is emptied after the test.
     *
     * @return array<string, string|bool>
     */
    public static function mediaEnvironment(): array
    {
        $config = self::config() ?? Assert::markTestSkipped(self::SKIP_REASON);
        $prefix = 'koma-tests/'.Str::uuid();

        $disk = Storage::build($config + ['root' => $prefix]);
        self::ensureBucket($disk->getClient(), $config['bucket']);
        self::$cleanups[] = fn () => $disk->deleteDirectory('');

        return [
            'MEDIA_DISK_DRIVER' => 's3',
            'MEDIA_S3_BUCKET' => $config['bucket'],
            'MEDIA_S3_REGION' => $config['region'],
            'MEDIA_S3_ENDPOINT' => $config['endpoint'],
            'MEDIA_S3_ACCESS_KEY_ID' => $config['key'],
            'MEDIA_S3_SECRET_ACCESS_KEY' => $config['secret'],
            'MEDIA_S3_PATH_STYLE' => true,
            'MEDIA_S3_PREFIX' => $prefix,
            'MEDIA_S3_ALLOW_HTTP' => true,
        ];
    }

    /**
     * Makes the media disk the one these environment values select, as
     * config/filesystems.php would, with the environment managing storage.
     * $extra reaches the SDK client, such as a FakeBucket handler.
     *
     * @param  array<string, mixed>  $environment
     * @param  array<string, mixed>  $extra
     */
    public static function useMedia(array $environment, array $extra = []): void
    {
        $config = MediaStorage::diskConfig($environment);

        config([
            'filesystems.disks.media' => $config['driver'] === 's3' ? $config + $extra : $config,
            'filesystems.media_managed_by' => MediaStorage::ENVIRONMENT,
        ]);
        Storage::forgetDisk('media');
    }

    public static function pathless(): FilesystemAdapter
    {
        $root = sys_get_temp_dir().'/koma-pathless-'.Str::uuid();
        $adapter = new OpaqueAdapter(new LocalFilesystemAdapter($root));
        self::$cleanups[] = fn () => (new Filesystem)->deleteDirectory($root);

        return new PathlessDisk(new Flysystem($adapter), $adapter, ['root' => $root, 'throw' => true]);
    }

    /**
     * Fakes the media disk: a local temporary disk, or a bucket disk when
     * KOMA_TEST_MEDIA=s3, so a whole suite can be run against the S3 test
     * server.
     */
    public static function fakeMedia(): FilesystemAdapter
    {
        if (getenv('KOMA_TEST_MEDIA') !== 's3') {
            return Storage::fake('media');
        }

        Storage::set('media', $disk = self::disk());

        return $disk;
    }

    public static function cleanUp(): void
    {
        $cleanups = array_reverse(self::$cleanups);
        self::$cleanups = [];

        foreach ($cleanups as $cleanup) {
            $cleanup();
        }
    }

    private static function ensureBucket(S3Client $client, string $bucket): void
    {
        if (! self::$bucketReady && ! $client->doesBucketExistV2($bucket, false)) {
            $client->createBucket(['Bucket' => $bucket]);
        }

        self::$bucketReady = true;
    }
}
