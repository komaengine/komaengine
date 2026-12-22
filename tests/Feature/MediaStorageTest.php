<?php

use App\Engine\Settings\Settings;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Livewire\Admin\SystemHealth;
use App\Media\MediaStorage;
use App\Media\StorageMarker;
use App\Media\UnavailableMediaAdapter;
use App\Models\User;
use App\Recovery\SiteBackupCreator;
use App\Recovery\SiteBackupException;
use Aws\Credentials\CredentialProvider;
use Database\Seeders\RolePermissionSeeder;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToRetrieveMetadata;
use Livewire\Livewire;
use Psr\Http\Message\RequestInterface;
use Tests\Support\Buckets;
use Tests\Support\FakeBucket;

uses(RefreshDatabase::class);

// MEDIA_DISK_DRIVER=s3 and the MEDIA_S3_* values select a bucket for media
// (docs/storage.md). These tests cover the configuration, the checks behind
// koma:doctor and Health with their failure codes, the prefix marker, and
// the guards for backups and legacy media. A FakeBucket stands in for a
// provider where a refusal must be staged; the S3 test server runs the same
// flows for real in group s3.

beforeEach(function () {
    $this->root = storage_path('framework/testing/media-storage-'.Str::uuid());
    File::ensureDirectoryExists($this->root.'/target');
    symlink($this->root.'/target', $this->root.'/public-storage');
    config([
        'installer.public_storage_link' => $this->root.'/public-storage',
        'installer.public_storage_target' => $this->root.'/target',
        'installer.legacy_public_media_path' => $this->root.'/legacy-media',
    ]);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

/**
 * Environment values for a bucket on a provider that only exists in tests.
 *
 * @return array<string, mixed>
 */
function mediaBucketEnvironment(array $overrides = []): array
{
    return array_merge([
        'MEDIA_DISK_DRIVER' => 's3',
        'MEDIA_S3_BUCKET' => 'koma-media',
        'MEDIA_S3_REGION' => 'auto',
        'MEDIA_S3_ENDPOINT' => 'https://storage.example.test',
        'MEDIA_S3_ACCESS_KEY_ID' => 'koma-test-access-key',
        'MEDIA_S3_SECRET_ACCESS_KEY' => 'koma-test-secret-value',
        'MEDIA_S3_PATH_STYLE' => true,
        'MEDIA_S3_PREFIX' => 'sites/koma',
    ], $overrides);
}

function useFakeBucket(FakeBucket $bucket, array $overrides = []): void
{
    Buckets::useMedia(mediaBucketEnvironment($overrides), ['handler' => $bucket->handler()]);
}

/**
 * Runs $callback with these process environment values set (null unsets
 * one), as config files and the AWS SDK read them, then puts them back.
 *
 * @param  array<string, ?string>  $environment
 */
function withProcessEnvironment(array $environment, Closure $callback): mixed
{
    $saved = [];

    foreach ($environment as $name => $value) {
        $saved[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);

        if ($value !== null) {
            $_ENV[$name] = $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }
    }

    try {
        return $callback();
    } finally {
        foreach ($saved as $name => [$env, $server, $process]) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($process !== false) {
                putenv("{$name}={$process}");
            }
        }
    }
}

/** The media disk config/filesystems.php builds from this environment. */
function mediaDiskFromEnvironment(array $environment): array
{
    $names = ['MEDIA_DISK_DRIVER', 'MEDIA_S3_BUCKET', 'MEDIA_S3_REGION', 'MEDIA_S3_ENDPOINT', 'MEDIA_S3_ACCESS_KEY_ID',
        'MEDIA_S3_SECRET_ACCESS_KEY', 'MEDIA_S3_PATH_STYLE', 'MEDIA_S3_PREFIX', 'MEDIA_S3_ALLOW_HTTP'];

    return withProcessEnvironment(
        $environment + array_fill_keys($names, null),
        fn () => (require config_path('filesystems.php'))['disks']['media'],
    );
}

/** @return array{0: int, 1: array<string, mixed>} */
function mediaDoctor(string $mode = 'operational'): array
{
    $status = Artisan::call('koma:doctor', ['--mode' => $mode, '--json' => true]);

    return [$status, json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)];
}

/** A listening socket that answers nothing, to see whether anything connects to it. */
function connectionSpy(): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);

    return [$server, 'http://'.stream_socket_get_name($server, false)];
}

function connectionSpyWasCalled($server): bool
{
    $connection = @stream_socket_accept($server, 0.2);

    if ($connection === false) {
        return false;
    }

    fclose($connection);

    return true;
}

describe('configuration', function () {
    test('without MEDIA_DISK_DRIVER, or with local, the media disk is exactly the local disk it was', function (array $environment) {
        expect(mediaDiskFromEnvironment($environment))->toBe([
            'driver' => 'local',
            'root' => storage_path('app/media'),
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ]);
    })->with([
        'unset' => [[]],
        'local' => [['MEDIA_DISK_DRIVER' => 'local', 'MEDIA_S3_BUCKET' => 'ignored']],
    ]);

    test('s3 builds a private bucket disk from MEDIA_S3_* alone, never from AWS_*', function () {
        $canary = 'CANARY'.Str::random(20);
        $aws = [
            'AWS_ACCESS_KEY_ID' => $canary.'-key',
            'AWS_SECRET_ACCESS_KEY' => $canary.'-secret',
            'AWS_ENDPOINT_URL' => 'https://'.strtolower($canary).'.example.test',
            'AWS_ENDPOINT_URL_S3' => 'https://'.strtolower($canary).'.example.test',
            'AWS_DEFAULT_REGION' => 'eu-'.strtolower($canary),
            'AWS_MAX_ATTEMPTS' => '9',
        ];

        withProcessEnvironment($aws, function () use ($canary) {
            $config = mediaDiskFromEnvironment([
                'MEDIA_DISK_DRIVER' => 's3',
                'MEDIA_S3_BUCKET' => 'koma-media',
                'MEDIA_S3_REGION' => 'auto',
                'MEDIA_S3_ENDPOINT' => 'https://storage.example.test',
                'MEDIA_S3_ACCESS_KEY_ID' => 'koma-media-key',
                'MEDIA_S3_SECRET_ACCESS_KEY' => 'koma-media-secret',
                'MEDIA_S3_PATH_STYLE' => 'true',
                'MEDIA_S3_PREFIX' => '/sites/koma/',
            ]);

            expect($config)->toMatchArray([
                'driver' => 's3',
                'credentials' => ['key' => 'koma-media-key', 'secret' => 'koma-media-secret'],
                'region' => 'auto',
                'bucket' => 'koma-media',
                'endpoint' => 'https://storage.example.test',
                'use_path_style_endpoint' => true,
                'root' => 'sites/koma',
                'visibility' => 'private',
                'throw' => false,
                'report' => false,
                'use_aws_shared_config_files' => false,
                'ignore_configured_endpoint_urls' => true,
                'csm' => false,
                'request_checksum_calculation' => 'when_required',
                'response_checksum_validation' => 'when_required',
                'retries' => ['mode' => 'standard', 'max_attempts' => 2],
                'http' => ['connect_timeout' => 5, 'timeout' => 15],
            ])
                ->and($config)->not->toHaveKeys(['key', 'secret'])
                ->and(json_encode($config))->not->toContain($canary);

            config(['filesystems.disks.media' => $config]);
            Storage::forgetDisk('media');
            $disk = Storage::disk('media');
            $client = $disk->getClient();
            $credentials = $client->getCredentials()->wait();

            expect($disk)->toBeInstanceOf(AwsS3V3Adapter::class)
                ->and($credentials->getAccessKeyId())->toBe('koma-media-key')
                ->and($credentials->getSecretKey())->toBe('koma-media-secret')
                ->and((string) $client->getEndpoint())->toBe('https://storage.example.test')
                ->and($client->getRegion())->toBe('auto')
                ->and($disk->path('pages/1.webp'))->toBe('sites/koma/pages/1.webp');
        });
    });

    test('incomplete bucket settings name each missing variable and leave the app running', function () {
        $config = mediaDiskFromEnvironment(['MEDIA_DISK_DRIVER' => 's3', 'MEDIA_S3_BUCKET' => 'koma-media']);
        config(['filesystems.disks.media' => $config]);
        Storage::forgetDisk('media');
        $media = app(MediaStorage::class);

        expect($config['driver'])->toBe(MediaStorage::UNAVAILABLE_DRIVER)
            ->and($media->driver())->toBe('s3')
            ->and($media->configured())->toBe([
                'MEDIA_S3_REGION' => 'is not set',
                'MEDIA_S3_ACCESS_KEY_ID' => 'is not set',
                'MEDIA_S3_SECRET_ACCESS_KEY' => 'is not set',
            ])
            ->and(Storage::disk('media')->getAdapter())->toBeInstanceOf(UnavailableMediaAdapter::class)
            ->and(Storage::disk('media')->put('pages/one.webp', 'bytes'))->toBeFalse()
            ->and(Storage::disk('media')->get('pages/one.webp'))->toBeNull();

        [$status, $payload] = mediaDoctor('bootstrap');

        expect($status)->toBe(1)
            ->and($payload['checks']['media_driver'])->toBeFalse()
            ->and(array_keys($payload))->toBe(['mode', 'ready', 'checks']);

        $this->artisan('koma:doctor', ['--mode' => 'operational'])
            ->expectsOutputToContain('Media storage: Bucket (settings incomplete)')
            ->expectsOutputToContain('MEDIA_S3_REGION is not set; MEDIA_S3_ACCESS_KEY_ID is not set; MEDIA_S3_SECRET_ACCESS_KEY is not set.')
            ->assertExitCode(1);
    });

    test('an unknown MEDIA_DISK_DRIVER fails the doctor instead of stopping the app', function () {
        config(['filesystems.disks.media' => mediaDiskFromEnvironment(['MEDIA_DISK_DRIVER' => 'gcs'])]);
        Storage::forgetDisk('media');

        $this->get('/up')->assertOk();

        [$status, $payload] = mediaDoctor('bootstrap');
        expect($status)->toBe(1)
            ->and($payload['checks']['media_driver'])->toBeFalse()
            ->and(app(MediaStorage::class)->driver())->toBe('unsupported');

        $this->artisan('koma:doctor', ['--mode' => 'bootstrap'])
            ->expectsOutputToContain('MEDIA_DISK_DRIVER must be local or s3.')
            ->assertExitCode(1);
    });

    test('a value it cannot use is named, without repeating the value', function (array $overrides, string $variable, string $reason) {
        $config = MediaStorage::diskConfig(mediaBucketEnvironment($overrides));

        expect($config['driver'])->toBe(MediaStorage::UNAVAILABLE_DRIVER)
            ->and($config['invalid'])->toBe([$variable => $reason])
            ->and(json_encode($config))->not->toContain('s3cr3t');
    })->with([
        'http without consent' => [['MEDIA_S3_ENDPOINT' => 'http://minio.internal:9000'], 'MEDIA_S3_ENDPOINT',
            'uses http://, which needs MEDIA_S3_ALLOW_HTTP=true (only for a test server on a private network)'],
        'a password in the address' => [['MEDIA_S3_ENDPOINT' => 'https://user:s3cr3t@storage.example.test'], 'MEDIA_S3_ENDPOINT',
            'must be an https:// address with no user name, password, query, or fragment'],
        'not an address' => [['MEDIA_S3_ENDPOINT' => 'storage.example.test'], 'MEDIA_S3_ENDPOINT',
            'must be an https:// address with no user name, password, query, or fragment'],
        'a climbing prefix' => [['MEDIA_S3_PREFIX' => 'sites/../s3cr3t'], 'MEDIA_S3_PREFIX',
            'must be a plain folder path such as komaengine or sites/komaengine'],
        'a backslash prefix' => [['MEDIA_S3_PREFIX' => 'sites\\koma'], 'MEDIA_S3_PREFIX',
            'must be a plain folder path such as komaengine or sites/komaengine'],
        'a bucket with a slash' => [['MEDIA_S3_BUCKET' => 'koma/s3cr3t'], 'MEDIA_S3_BUCKET',
            'must be a bucket name, without slashes or spaces'],
        'a region with a slash' => [['MEDIA_S3_REGION' => 'eu/1'], 'MEDIA_S3_REGION',
            'must be a region name such as us-east-1 or auto'],
        'a word for a flag' => [['MEDIA_S3_PATH_STYLE' => 'sometimes'], 'MEDIA_S3_PATH_STYLE', 'must be true or false'],
    ]);

    test('http is accepted for a private test server when MEDIA_S3_ALLOW_HTTP is true', function () {
        $config = MediaStorage::diskConfig(mediaBucketEnvironment([
            'MEDIA_S3_ENDPOINT' => 'http://minio.internal:9000',
            'MEDIA_S3_ALLOW_HTTP' => 'true',
        ]));

        expect($config['driver'])->toBe('s3')
            ->and($config['endpoint'])->toBe('http://minio.internal:9000');
    });

    test('settings it cannot use never build a client, so no metadata address is asked for credentials', function () {
        [$spy, $address] = connectionSpy();
        $environment = [
            'AWS_ACCESS_KEY_ID' => null,
            'AWS_SECRET_ACCESS_KEY' => null,
            'AWS_EC2_METADATA_SERVICE_ENDPOINT' => $address,
            'AWS_METADATA_SERVICE_TIMEOUT' => '1',
            'AWS_METADATA_SERVICE_NUM_ATTEMPTS' => '1',
        ];

        withProcessEnvironment($environment, function () use ($spy) {
            Buckets::useMedia(mediaBucketEnvironment([
                'MEDIA_S3_ACCESS_KEY_ID' => '',
                'MEDIA_S3_SECRET_ACCESS_KEY' => '',
            ]));
            $started = microtime(true);

            Storage::disk('media')->put('pages/one.webp', 'bytes');
            Storage::disk('media')->get('pages/one.webp');
            mediaDoctor('operational');
            app(MediaStorage::class)->probe();

            expect(connectionSpyWasCalled($spy))->toBeFalse()
                ->and(microtime(true) - $started)->toBeLessThan(2.0);

            // The spy notices the SDK's own fallback, which explicit
            // credentials never reach.
            try {
                CredentialProvider::defaultProvider(['use_aws_shared_config_files' => false])()->wait();
            } catch (Throwable) {
                // No credentials anywhere, as expected.
            }

            expect(connectionSpyWasCalled($spy))->toBeTrue();
        });

        fclose($spy);
    });

    test('bucket requests wait 5 seconds to connect and 15 to finish, with one retry; checks get one try', function () {
        $seen = [];
        $handler = function (RequestInterface $request, array $options) use (&$seen) {
            $seen[] = ['connect_timeout' => $options['connect_timeout'] ?? null, 'timeout' => $options['timeout'] ?? null];

            return Create::rejectionFor([
                'exception' => new ConnectException('down', $request),
                'connection_error' => true,
                'response' => null,
            ]);
        };
        Buckets::useMedia(mediaBucketEnvironment(), ['http_handler' => $handler]);

        expect(fn () => Storage::disk('media')->getDriver()->fileSize('pages/one.webp'))->toThrow(UnableToRetrieveMetadata::class)
            ->and($seen)->toBe(array_fill(0, 2, ['connect_timeout' => 5, 'timeout' => 15]));

        $seen = [];
        $status = app(MediaStorage::class)->probe();

        expect($status->code)->toBe('unreachable')
            ->and($seen)->toBe([['connect_timeout' => 5, 'timeout' => 15]]);
    });
});

describe('checks', function () {
    test('a reachable private bucket is ready; the probe leaves nothing and the prefix is claimed', function () {
        $bucket = new FakeBucket;
        useFakeBucket($bucket);

        [$status, $payload] = mediaDoctor('operational');
        $binding = app(Settings::class)->get(StorageMarker::SETTING);
        $marker = json_decode($bucket->objects['sites/koma/.koma/site.json'] ?? '{}', true);

        expect($status)->toBe(0)
            ->and($payload['checks']['media_driver'])->toBeTrue()
            ->and($payload)->not->toHaveKey('warnings')
            ->and(array_keys($bucket->objects))->toBe(['sites/koma/.koma/site.json'])
            ->and($binding)->toMatch('/\A[0-9a-f]{32}\z/')
            ->and($marker['format'])->toBe(StorageMarker::FORMAT)
            ->and($marker['binding'])->toBe($binding)
            ->and($bucket->operations)->toContain('PutObject', 'GetObject', 'HeadObject', 'ListObjectsV2', 'DeleteObject');

        // Later checks keep the claim.
        mediaDoctor('operational');
        expect(app(Settings::class)->get(StorageMarker::SETTING))->toBe($binding);
    });

    test('the quick check that the healthcheck runs only reads the marker', function () {
        $bucket = new FakeBucket;
        useFakeBucket($bucket);
        mediaDoctor('operational');
        $bucket->operations = [];

        [$status] = mediaDoctor('bootstrap');

        expect($status)->toBe(0)
            ->and($bucket->operations)->toBe(['GetObject']);
    });

    test('the quick check on an unclaimed prefix runs the full check and claims it', function () {
        $bucket = new FakeBucket;
        useFakeBucket($bucket);

        [$status] = mediaDoctor('bootstrap');

        expect($status)->toBe(0)
            ->and($bucket->objects)->toHaveKey('sites/koma/.koma/site.json')
            ->and($bucket->operations)->toContain('PutObject', 'DeleteObject');
    });

    test('each refusal has a fixed code and fix text, and the probe object is removed when it can be', function (string $operation, ?string $error, ?int $httpStatus, int $errno, string $code, string $fix) {
        $bucket = (new FakeBucket)->fail($operation, $error, $httpStatus, $errno);
        useFakeBucket($bucket);

        $status = app(MediaStorage::class)->check();
        [$exit, $payload] = mediaDoctor('operational');

        expect($status->ready)->toBeFalse()
            ->and($status->code)->toBe($code)
            ->and($status->problem())->toContain($fix)
            ->and($exit)->toBe(1)
            ->and($payload['checks']['media_driver'])->toBeFalse()
            // A key that may not delete leaves one tiny probe object per check.
            ->and($bucket->objects)->toHaveCount($operation === 'DeleteObject' ? 2 : 0);
    })->with([
        'write denied' => ['PutObject', 'AccessDenied', 403, 0, 'denied_write', 's3:PutObject'],
        'read denied' => ['GetObject', 'AccessDenied', 403, 0, 'denied_read', 's3:GetObject'],
        'list denied' => ['ListObjectsV2', 'AccessDenied', 403, 0, 'denied_list', 's3:ListBucket'],
        'delete denied' => ['DeleteObject', 'AccessDenied', 403, 0, 'denied_delete', 's3:DeleteObject'],
        'unknown key' => ['PutObject', 'InvalidAccessKeyId', 403, 0, 'auth', 'MEDIA_S3_ACCESS_KEY_ID'],
        'wrong secret' => ['PutObject', 'SignatureDoesNotMatch', 403, 0, 'auth', 'MEDIA_S3_SECRET_ACCESS_KEY'],
        'no bucket' => ['PutObject', 'NoSuchBucket', 404, 0, 'no_bucket', 'create the bucket first'],
        'wrong clock' => ['PutObject', 'RequestTimeTooSkewed', 403, 0, 'clock_skew', 'time server'],
        'provider error' => ['PutObject', 'InternalError', 500, 0, 'unexpected', 'did not answer the write step'],
        'no connection' => ['PutObject', null, null, 7, 'unreachable', 'could not connect'],
        'certificate' => ['PutObject', null, null, 60, 'tls', 'TLS certificate'],
    ]);

    test('the healthcheck does not write again and again to a bucket it cannot claim', function () {
        $bucket = (new FakeBucket)->fail('DeleteObject', 'AccessDenied', 403);
        useFakeBucket($bucket);
        $writes = fn () => count(array_keys($bucket->operations, 'PutObject', true));

        foreach (range(1, 3) as $run) {
            expect(mediaDoctor('bootstrap')[0])->toBe(1);
        }

        expect($writes())->toBe(1)
            ->and($bucket->objects)->toHaveCount(1);

        // The operational doctor, which an operator runs after a fix, always
        // checks afresh.
        mediaDoctor('operational');
        expect($writes())->toBe(2);
    });

    test('a bucket anyone can read is a warning, not a failure', function () {
        $bucket = new FakeBucket;
        $bucket->public = true;
        useFakeBucket($bucket);

        [$status, $payload] = mediaDoctor('operational');

        expect($status)->toBe(0)
            ->and($payload['warnings'])->toBe([MediaStorage::WARNINGS['public_read']]);
    });

    test('a prefix whose marker names another site fails, and nothing is written', function () {
        $bucket = new FakeBucket;
        $bucket->objects['sites/koma/.koma/site.json'] = json_encode(['format' => StorageMarker::FORMAT, 'binding' => str_repeat('a', 32)]);
        $bucket->objects['sites/koma/pages/1/1/001.webp'] = 'their page';
        app(Settings::class)->set(StorageMarker::SETTING, str_repeat('b', 32));
        useFakeBucket($bucket);

        foreach (['operational', 'bootstrap'] as $mode) {
            [$status, $payload] = mediaDoctor($mode);
            expect($status)->toBe(1)->and($payload['checks']['media_driver'])->toBeFalse();
        }

        expect(app(MediaStorage::class)->check()->problem())->toContain('belongs to another copy of the site')
            ->and(json_decode($bucket->objects['sites/koma/.koma/site.json'], true)['binding'])->toBe(str_repeat('a', 32));
    });

    test('a site with no binding yet does not take over a prefix that has a marker', function () {
        $bucket = new FakeBucket;
        $bucket->objects['sites/koma/.koma/site.json'] = json_encode(['format' => StorageMarker::FORMAT, 'binding' => str_repeat('a', 32)]);
        useFakeBucket($bucket);

        expect(app(MediaStorage::class)->check()->code)->toBe('marker_mismatch')
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBeNull();
    });

    test('a prefix that holds other files but no marker is not claimed', function () {
        $bucket = new FakeBucket;
        $bucket->objects['sites/koma/backups/old.zip'] = 'someone else';
        useFakeBucket($bucket);

        $status = app(MediaStorage::class)->check();

        expect($status->code)->toBe('foreign_objects')
            ->and($status->problem())->toContain('did not put there')
            ->and($bucket->objects)->not->toHaveKey('sites/koma/.koma/site.json')
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBeNull();
    });

    test('files outside the prefix do not count against it', function () {
        $bucket = new FakeBucket;
        $bucket->objects['sites/other/pages/1.webp'] = 'another site';
        useFakeBucket($bucket);

        expect(app(MediaStorage::class)->check()->ready)->toBeTrue();
    });

    test('an unreachable bucket fails at once and the healthcheck mode fails too', function () {
        Buckets::useMedia(mediaBucketEnvironment([
            'MEDIA_S3_ENDPOINT' => 'http://127.0.0.1:9',
            'MEDIA_S3_ALLOW_HTTP' => true,
        ]));
        $started = microtime(true);

        [$bootstrap, $quick] = mediaDoctor('bootstrap');
        [$operational, $full] = mediaDoctor('operational');

        expect($bootstrap)->toBe(1)
            ->and($quick['checks']['media_driver'])->toBeFalse()
            ->and($operational)->toBe(1)
            ->and($full['checks']['media_driver'])->toBeFalse()
            ->and(app(MediaStorage::class)->check()->code)->toBe('unreachable')
            ->and(microtime(true) - $started)->toBeLessThan(5.0);
    });

    test('a bucket site does not probe the local media folder', function () {
        // A storage folder whose app/media cannot be a folder.
        $original = storage_path();
        File::ensureDirectoryExists($this->root.'/storage/app');
        File::put($this->root.'/storage/app/media', 'not a folder');
        app()->useStoragePath($this->root.'/storage');

        try {
            [, $local] = mediaDoctor('bootstrap');
            useFakeBucket(new FakeBucket);
            [, $bucket] = mediaDoctor('bootstrap');
        } finally {
            app()->useStoragePath($original);
        }

        expect($local['checks']['runtime_paths'])->toBeFalse()
            ->and($bucket['checks']['runtime_paths'])->toBeTrue();
    });
});

describe('administration', function () {
    beforeEach(function () {
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Administrator');
    });

    test('Health shows where media is kept, and reuses a recent check instead of writing again', function () {
        $bucket = new FakeBucket;
        useFakeBucket($bucket);

        $this->actingAs($this->admin)->get(route('admin.health'))
            ->assertOk()
            ->assertSee('Bucket &quot;koma-media&quot; at https://storage.example.test, region auto, prefix &quot;sites/koma&quot;', false)
            ->assertSee('for local storage (<code class="font-mono">storage/</code>)', false);
        $writes = count(array_keys($bucket->operations, 'PutObject', true));

        Livewire::actingAs($this->admin)->test(SystemHealth::class)->call('$refresh');

        expect($writes)->toBe(2)
            ->and(count(array_keys($bucket->operations, 'PutObject', true)))->toBe(2);
    });

    test('Health gives the fix for a failing bucket', function () {
        useFakeBucket((new FakeBucket)->fail('ListObjectsV2', 'AccessDenied', 403));

        $this->actingAs($this->admin)->get(route('admin.health'))
            ->assertOk()
            ->assertSee('The access key may not list the bucket. Its policy needs s3:ListBucket on the bucket.');
    });

    test('Settings shows the environment bucket read-only', function () {
        useFakeBucket(new FakeBucket);
        config(['filesystems.media_bucket' => config('filesystems.disks.media')]);

        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->assertDontSee('Chosen by')
            ->assertDontSee('Disabled (local storage)')
            ->assertSee('Bucket "koma-media" at https://storage.example.test, region auto, prefix "sites/koma"')
            ->assertSee('Reachable')
            ->assertSee('Set by the server environment (MEDIA_DISK_DRIVER and the MEDIA_S3_* values), so it cannot be changed here.')
            ->assertSeeInOrder(['Access key ID', 'Set', 'Secret access key', 'Set'])
            ->assertDontSee('wire:model="values.media_s3_bucket"', false)
            ->assertDontSee('is not supported yet');
    });

    test('a local site with no bucket in its environment gets the Settings bucket form', function () {
        config(['filesystems.media_managed_by' => MediaStorage::SETTINGS]);

        // Provider starts at Disabled (local storage), with the rest of the form hidden.
        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->assertSee('Local disk (storage/app/media)')
            ->assertDontSee('Chosen by')
            ->assertSet('storageProvider', '')
            ->assertSee('Disabled (local storage)')
            ->assertSee("Media stays on this server's disk. Pick a provider to set up a bucket.")
            ->assertDontSee('wire:model="values.media_s3_bucket"', false)
            ->assertDontSee('Test connection')
            ->assertDontSeeHtml('data-testid="storage-switch"')
            ->set('storageProvider', 'generic')
            ->assertSet('values.media_s3_provider', 'generic')
            ->assertSee('wire:model="values.media_s3_bucket"', false)
            ->assertSee('Test connection')
            ->assertSee('The button will enable after you test and save your bucket settings. It will move your current local media to the new provider.')
            ->assertDontSee('is not supported yet')
            ->assertDontSee('Set by the server environment');
    });

    test('no surface shows or logs the key or the secret', function () {
        $canary = 'CANARY'.Str::random(24);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message.' '.var_export(array_map(
                fn ($value) => $value instanceof Throwable ? (string) $value : $value,
                $event->context,
            ), true);
        });
        Exceptions::fake();
        $outputs = [];

        foreach ([
            'ready' => [new FakeBucket, []],
            'refused' => [(new FakeBucket)->fail('PutObject', 'SignatureDoesNotMatch', 403), []],
            'unreachable' => [null, ['MEDIA_S3_ENDPOINT' => 'http://127.0.0.1:9', 'MEDIA_S3_ALLOW_HTTP' => true]],
        ] as [$bucket, $overrides]) {
            $environment = mediaBucketEnvironment($overrides + [
                'MEDIA_S3_ACCESS_KEY_ID' => $canary.'-key',
                'MEDIA_S3_SECRET_ACCESS_KEY' => $canary.'-secret',
            ]);
            Buckets::useMedia($environment, $bucket === null ? [] : ['handler' => $bucket->handler()]);
            cache()->flush();

            $media = app(MediaStorage::class);
            $outputs[] = json_encode([$media->describe(), $media->summary(), $media->check()->toArray()]);
            Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
            $outputs[] = Artisan::output();
            Artisan::call('koma:doctor', ['--mode' => 'bootstrap']);
            $outputs[] = Artisan::output();
            cache()->flush();
            $outputs[] = $this->actingAs($this->admin)->get(route('admin.health'))->assertOk()->getContent();
            $outputs[] = Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])->html();
        }

        Exceptions::assertNothingReported();
        expect(implode("\n", $outputs))->not->toContain($canary)
            ->and(implode("\n", $logged))->not->toContain($canary)
            ->and(implode("\n", $logged))->not->toContain('127.0.0.1')
            ->and(implode("\n", $logged))->toContain('Media storage check failed.');
    });
});

describe('guards', function () {
    // Backups of a usable bucket are in SiteBackupBucketTest.
    test('a full-site backup refuses before writing anything when the bucket settings cannot be used', function (array $environment) {
        Buckets::useMedia($environment);
        $destination = $this->root.'/backup';

        expect(fn () => app(SiteBackupCreator::class)->create($destination, $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, 'media storage settings cannot be used, so its media cannot be backed up. Run php artisan koma:doctor to see which value to fix. Nothing was written.')
            ->and(file_exists($destination))->toBeFalse()
            ->and(app()->maintenanceMode()->active())->toBeFalse();

        $this->artisan('koma:site-backup:create', ['destination' => $destination])
            ->expectsOutputToContain('Nothing was written.')
            ->assertExitCode(1);
    })->with([
        'incomplete' => [['MEDIA_DISK_DRIVER' => 's3']],
        'unknown driver' => [['MEDIA_DISK_DRIVER' => 'ftp']],
    ]);

    test('protecting media is a no-op on a bucket site, and refuses while legacy media remains', function () {
        useFakeBucket($bucket = new FakeBucket);

        $this->artisan('koma:media:protect')
            ->expectsOutputToContain('Media is kept in a bucket; there is no legacy public media to move.')
            ->assertExitCode(0);

        File::ensureDirectoryExists($this->root.'/legacy-media/pages');
        File::put($this->root.'/legacy-media/pages/one.jpg', 'legacy');

        $this->artisan('koma:media:protect')
            ->expectsOutputToContain('Move legacy media before switching to a bucket')
            ->assertExitCode(1);

        expect(File::get($this->root.'/legacy-media/pages/one.jpg'))->toBe('legacy')
            ->and(File::exists(storage_path('app/media/pages/one.jpg')))->toBeFalse()
            ->and($bucket->objects)->toBe([]);
    });

    test('the update finish steps pass on a bucket site', function () {
        useFakeBucket(new FakeBucket);

        expect(Artisan::call('koma:media:protect'))->toBe(0)
            ->and(Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]))->toBe(0);
    });

    test('koma:setup prepares a bucket site', function () {
        useFakeBucket(new FakeBucket);
        File::ensureDirectoryExists($this->root.'/storage/app/public');
        File::put($this->root.'/.env.example', "APP_NAME=KomaEngine\nAPP_KEY=\nAPP_URL=https://manga.example.com\nDB_CONNECTION=sqlite\n");
        config([
            'installer.environment_mode' => 'file',
            'installer.environment_path' => $this->root.'/.env',
            'installer.environment_example_path' => $this->root.'/.env.example',
            'installer.public_storage_link' => $this->root.'/public/storage',
            'installer.public_storage_target' => $this->root.'/storage/app/public',
            'installer.installed_marker_path' => $this->root.'/koma-installed',
            'app.url' => 'https://manga.example.com',
        ]);
        File::ensureDirectoryExists($this->root.'/public');
        config(['app.key' => '']);

        // The first run creates .env; the second checks readiness.
        Artisan::call('koma:setup', ['--json' => true]);
        preg_match('/^APP_KEY=(.*)$/m', File::get($this->root.'/.env'), $key);
        config(['app.key' => $key[1]]);
        Artisan::call('koma:setup', ['--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $media = collect($payload['steps'])->firstWhere('step', 'media');

        expect($media['ok'])->toBeTrue()
            ->and($media['detail'])->toBe('kept in a bucket; no legacy media to move')
            ->and($payload['doctor']['checks']['media_driver'])->toBeTrue();
    });
});

describe('on the S3 test server', function () {
    test('with the environment pointing at it, a chapter is stored, read through media.page, and deleted', function () {
        $environment = Buckets::mediaEnvironment();
        Buckets::useMedia($environment);
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole('Administrator');
        $series = App\Models\Series::create([
            'title' => 'Bucket Pages',
            'slug' => 'bucket-pages',
            'status' => 'ongoing',
            'reading_direction' => 'rtl',
            'content_rating' => 'safe',
            'is_public' => true,
        ]);

        [$status, $payload] = mediaDoctor('operational');
        expect($status)->toBe(0, json_encode($payload))
            ->and(mediaDoctor('bootstrap')[0])->toBe(0);

        Livewire::actingAs($admin)
            ->test(App\Livewire\Admin\Uploader::class)
            ->set('seriesId', $series->id)
            ->set('number', '1')
            ->set('incoming', [Illuminate\Http\UploadedFile::fake()->image('page.jpg', 800, 1200)])
            ->call('saveDraft')
            ->assertHasNoErrors();
        $chapter = App\Models\Chapter::query()->where('series_id', $series->id)->sole();
        $chapter->update(['status' => App\Models\Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute()]);
        $page = $chapter->pages()->sole();
        $client = Storage::disk('media')->getClient();
        $key = $environment['MEDIA_S3_PREFIX'].'/'.$page->image_path;

        expect($client->doesObjectExistV2($environment['MEDIA_S3_BUCKET'], $key))->toBeTrue();

        $response = $this->get($page->url())->assertOk();
        expect($response->streamedContent())->toBe(Storage::disk('media')->get($page->image_path))
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');

        app(App\Publishing\ChapterDeletionService::class)->delete($chapter);

        $keys = array_column($client->listObjectsV2([
            'Bucket' => $environment['MEDIA_S3_BUCKET'],
            'Prefix' => $environment['MEDIA_S3_PREFIX'].'/',
        ])['Contents'] ?? [], 'Key');

        expect($keys)->toBe([$environment['MEDIA_S3_PREFIX'].'/.koma/site.json']);
    });

    test('the probe sorts a wrong secret, a missing bucket, and a stopped server', function (array $overrides, string $code) {
        Buckets::useMedia(array_merge(Buckets::mediaEnvironment(), $overrides));

        expect(app(MediaStorage::class)->check()->code)->toBe($code);
    })->with([
        'wrong secret' => [['MEDIA_S3_SECRET_ACCESS_KEY' => 'not-the-secret'], 'auth'],
        'missing bucket' => [['MEDIA_S3_BUCKET' => 'koma-missing-bucket'], 'no_bucket'],
        'stopped server' => [['MEDIA_S3_ENDPOINT' => 'http://127.0.0.1:9'], 'unreachable'],
    ]);

    test('objects are private, and the marker claims, matches, and refuses', function () {
        $environment = Buckets::mediaEnvironment();
        Buckets::useMedia($environment);

        $first = app(MediaStorage::class)->check();
        expect($first->ready)->toBeTrue()
            ->and($first->warnings)->toBe([]);

        // Another copy of the site with its own binding.
        app(Settings::class)->set(StorageMarker::SETTING, str_repeat('c', 32));
        expect(app(MediaStorage::class)->check()->code)->toBe('marker_mismatch');

        // A prefix with someone else's files and no marker.
        $other = Buckets::mediaEnvironment();
        Buckets::useMedia($other);
        Storage::disk('media')->put('notes/readme.txt', 'not KomaEngine');
        app(Settings::class)->forget(StorageMarker::SETTING);
        expect(app(MediaStorage::class)->check()->code)->toBe('foreign_objects');
    });

    test('media protection is a no-op', function () {
        Buckets::useMedia(Buckets::mediaEnvironment());

        expect(Artisan::call('koma:media:protect'))->toBe(0);
    });
})->group('s3');
