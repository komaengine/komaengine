<?php

use App\Branding\SiteBranding;
use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsConfigBridge;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Media\BucketAddress;
use App\Media\BucketAddressRefused;
use App\Media\MediaStorage;
use App\Media\StorageMarker;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\Support\Buckets;
use Tests\Support\FakeBucket;

uses(RefreshDatabase::class);

// Settings → Media & Storage (S9): bucket values typed by an administrator,
// Test connection, the switch for a site with no media, and the environment's
// bucket read-only. A FakeBucket answers for the provider and a fixed
// resolver for DNS, so nothing leaves the test; group s3 runs the same flows
// against the S3 test server.

const STORAGE_CANARY = 'koma-s9-secret-CANARY-7f3a91';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Cache::flush();
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');

    config(['filesystems.media_managed_by' => MediaStorage::SETTINGS, 'filesystems.media_allow_http' => null]);

    // Host name => addresses; anything else looks up as one public address.
    $this->resolved = [];
    app()->instance(BucketAddress::class, new BucketAddress(fn (string $host) => $this->resolved[$host] ?? ['93.184.216.34']));
});

/** @return array<string, mixed> the form's bucket values for a provider that only exists in tests */
function storageForm(array $overrides = []): array
{
    return array_merge([
        'media_s3_provider' => 'generic',
        'media_s3_endpoint' => 'https://storage.example.test',
        'media_s3_region' => 'auto',
        'media_s3_bucket' => 'koma-media',
        'media_s3_prefix' => 'sites/koma',
        'media_s3_path_style' => true,
        'media_s3_access_key_id' => 'koma-s9-access-key',
        'media_s3_secret_access_key' => STORAGE_CANARY,
    ], $overrides);
}

/** Stores bucket values as a save would, the secret encrypted, and applies them. */
function storageSaved(array $overrides = [], string $disk = 'local'): void
{
    $values = storageForm($overrides);
    $secret = $values['media_s3_secret_access_key'];
    unset($values['media_s3_secret_access_key']);
    app(Settings::class)->setManyWithSecrets($values + ['media_disk' => $disk], ['media_s3_secret_access_key' => $secret]);
    app(SettingsConfigBridge::class)->apply();
}

/** Every bucket disk built from now on answers from this FakeBucket. */
function storageProvider(FakeBucket $bucket): FakeBucket
{
    Storage::extend('s3', fn ($app, array $config) => (new FilesystemManager($app))->createS3Driver($config + ['handler' => $bucket->handler()]));
    Storage::forgetDisk('media');

    return $bucket;
}

function storagePanel(array $values = [])
{
    $component = Livewire::actingAs(test()->admin)->test(SettingsComponent::class, ['tab' => 'media']);
    // As in the browser: pick a provider, which opens the bucket form, then type.
    if (array_intersect_key($values, array_flip(MediaStorage::bucketSettingKeys())) !== [] && $component->get('storageProvider') === '') {
        $component->set('storageProvider', $values['media_s3_provider'] ?? 'generic');
    }
    foreach ($values as $key => $value) {
        $component->set('values.'.$key, $value);
    }

    return $component;
}

/** The page's Livewire snapshot, as the browser would send it back. */
function storageSnapshot(TestResponse $response): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $match);

    return html_entity_decode($match[1] ?? '', ENT_QUOTES);
}

function storageUpdate(string $snapshot, string $method, array $updates = []): TestResponse
{
    return test()->withHeaders(['X-Livewire' => 'true'])->postJson(app(HandleRequests::class)->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => [['path' => '', 'method' => $method, 'params' => []]],
        ]],
    ]);
}

/**
 * config/filesystems.php's answer for this process environment.
 *
 * @param  array<string, ?string>  $environment
 */
function storageManagedBy(array $environment): string
{
    $names = ['MEDIA_DISK_DRIVER', 'MEDIA_S3_BUCKET', 'MEDIA_S3_REGION', 'MEDIA_S3_ENDPOINT', 'MEDIA_S3_ACCESS_KEY_ID',
        'MEDIA_S3_SECRET_ACCESS_KEY', 'MEDIA_S3_PATH_STYLE', 'MEDIA_S3_PREFIX', 'MEDIA_S3_ALLOW_HTTP'];
    $saved = [];
    foreach ($names as $name) {
        $saved[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
        unset($_ENV[$name], $_SERVER[$name]);
        putenv($name);
        if (($environment[$name] ?? null) !== null) {
            $_ENV[$name] = $_SERVER[$name] = $environment[$name];
            putenv("{$name}={$environment[$name]}");
        }
    }

    try {
        return (require config_path('filesystems.php'))['media_managed_by'];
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

describe('who chooses storage', function () {
    test('the environment does when it selects a driver or holds a bucket value; otherwise Settings do', function (array $environment, string $expected) {
        expect(storageManagedBy($environment))->toBe($expected);
    })->with([
        'nothing set' => [[], 'settings'],
        'local, as installers write it' => [['MEDIA_DISK_DRIVER' => 'local'], 'settings'],
        'Docker\'s false flags' => [['MEDIA_DISK_DRIVER' => 'local', 'MEDIA_S3_PATH_STYLE' => 'false', 'MEDIA_S3_ALLOW_HTTP' => 'false', 'MEDIA_S3_BUCKET' => ''], 'settings'],
        's3' => [['MEDIA_DISK_DRIVER' => 's3'], 'environment'],
        'an unsupported driver' => [['MEDIA_DISK_DRIVER' => 'ftp'], 'environment'],
        'bucket values staged for a migration' => [['MEDIA_DISK_DRIVER' => 'local', 'MEDIA_S3_BUCKET' => 'koma-media'], 'environment'],
    ]);

    test('without the decision in config, the environment keeps it', function () {
        config(['filesystems.media_managed_by' => null]);

        expect(MediaStorage::managedBy())->toBe(MediaStorage::ENVIRONMENT);
    });

    test('a Settings-managed bucket becomes the media disk only when media_disk is s3', function () {
        storageSaved();
        expect(config('filesystems.disks.media'))->toBe(config('filesystems.media_local'))
            ->and(config('filesystems.media_bucket.driver'))->toBe('s3')
            ->and(config('filesystems.media_bucket.credentials.secret'))->toBe(STORAGE_CANARY);

        app(Settings::class)->set('media_disk', 's3');
        app(SettingsConfigBridge::class)->apply();
        expect(app(MediaStorage::class)->describe())->toBe([
            'driver' => 's3', 'bucket' => 'koma-media', 'endpoint' => 'https://storage.example.test', 'region' => 'auto', 'prefix' => 'sites/koma',
        ]);
    });

    test('an environment-managed site ignores the Settings bucket', function () {
        config(['filesystems.media_managed_by' => MediaStorage::ENVIRONMENT]);
        $before = config('filesystems.disks.media');

        storageSaved(disk: 's3');

        expect(config('filesystems.disks.media'))->toBe($before);
    });

    test('a secret this APP_KEY cannot decrypt is named, not used', function () {
        storageSaved(disk: 's3');
        $undecryptable = 'eyJpdiI6Im5vdC1hLXJlYWwtdmFsdWUifQ==';
        app(Settings::class)->set('media_s3_secret_access_key', $undecryptable);
        app(SettingsConfigBridge::class)->apply();

        expect(app(MediaStorage::class)->check()->problem())
            ->toBe("Secret access key cannot be decrypted with this site's APP_KEY; enter it again. See docs/storage.md.");
    });

    test('the doctor fails a site whose environment took the choice from a Settings bucket and selects local', function () {
        storageSaved(disk: 's3');
        config(['filesystems.media_managed_by' => MediaStorage::ENVIRONMENT, 'filesystems.disks.media' => config('filesystems.media_local')]);

        Artisan::call('koma:doctor', ['--mode' => 'operational', '--json' => true]);
        $doctor = json_decode(Artisan::output(), true);

        expect($doctor['checks']['media_driver'])->toBeFalse()
            ->and(Artisan::call('koma:doctor', ['--mode' => 'operational']))->toBe(1)
            ->and(Artisan::output())->toContain('MEDIA_DISK_DRIVER=local selects the local disk, where that media is not.');
    });
});

describe('the secret', function () {
    test('never reaches the browser: component state, HTML, snapshots, and error bags', function () {
        storageProvider(new FakeBucket);
        storageSaved();
        $outputs = [];

        $component = storagePanel()->assertSet('values.media_s3_secret_access_key', SettingsComponent::SECRET_PLACEHOLDER);
        $outputs[] = json_encode($component->get('values'));
        $outputs[] = $component->html();
        $outputs[] = json_encode($component->snapshot);

        $component->call('testStorage')->assertHasNoErrors();
        $outputs[] = json_encode($component->get('storageTest'));
        $outputs[] = json_encode($component->snapshot).json_encode($component->effects).$component->html();

        // Validation failures with the saved secret behind the mask.
        $component->set('values.media_s3_endpoint', 'https://169.254.169.254')->call('save')->assertHasErrors(['values.media_s3_endpoint']);
        $outputs[] = json_encode($component->errors()->toArray()).json_encode($component->snapshot).$component->html();
        $component->set('values.media_s3_endpoint', 'https://storage.example.test')->set('values.media_s3_bucket', '')->call('testStorage');
        $outputs[] = json_encode($component->errors()->toArray()).json_encode($component->snapshot);

        // The page as a browser gets it, and a request back from it.
        $page = $this->actingAs($this->admin)->get(route('admin.settings', ['tab' => 'media']))->assertOk();
        $outputs[] = $page->getContent();
        $outputs[] = storageUpdate(storageSnapshot($page), 'testStorage')->assertOk()->getContent();
        $outputs[] = storageUpdate(storageSnapshot($page), 'save', ['values.media_s3_bucket' => 'Not A Bucket'])->assertOk()->getContent();

        expect(implode("\n", $outputs))->not->toContain(STORAGE_CANARY)
            ->and(app(Settings::class)->getSecret('media_s3_secret_access_key'))->toBe(STORAGE_CANARY);
    });

    test('is encrypted, survives the mask round trip, comes back as the mask after a save, and clears when blank', function () {
        storagePanel(storageForm(['media_s3_secret_access_key' => 'typed-secret-'.Str::random(8)]))
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('values.media_s3_secret_access_key', SettingsComponent::SECRET_PLACEHOLDER);
        $settings = app(Settings::class);
        $ciphertext = $settings->get('media_s3_secret_access_key');
        expect($ciphertext)->toBeString()->not->toContain('typed-secret-')
            ->and($settings->getSecret('media_s3_secret_access_key'))->toStartWith('typed-secret-');

        storagePanel()->assertSet('values.media_s3_secret_access_key', SettingsComponent::SECRET_PLACEHOLDER)
            ->set('values.media_s3_region', 'us-east-1')
            ->call('save')
            ->assertHasNoErrors();
        expect($settings->get('media_s3_secret_access_key'))->toBe($ciphertext)
            ->and($settings->get('media_s3_region'))->toBe('us-east-1');

        storagePanel(array_map(fn () => '', array_diff_key(storageForm(), ['media_s3_provider' => 0, 'media_s3_path_style' => 0])))
            ->call('save')
            ->assertHasNoErrors();
        expect($settings->hasSecret('media_s3_secret_access_key'))->toBeFalse()
            ->and($settings->get('media_s3_bucket'))->toBe('');
    });

    test('saving the upload limits stores no bucket values', function () {
        storagePanel(['upload_max_kb' => 4096])->call('save')->assertHasNoErrors();

        expect(app(Settings::class)->get('upload_max_kb'))->toBe(4096)
            ->and(collect(array_keys(app(Settings::class)->all()))->filter(fn ($key) => str_starts_with($key, 'media_s3_'))->all())->toBe([]);
    });
});

describe('validation', function () {
    test('refuses an endpoint this server must not contact, and saves nothing', function (string $endpoint, string $reason) {
        storagePanel(storageForm(['media_s3_endpoint' => $endpoint]))
            ->call('save')
            ->assertHasErrors(['values.media_s3_endpoint'])
            ->assertSee('Endpoint '.$reason);

        expect(app(Settings::class)->has('media_s3_endpoint'))->toBeFalse();
    })->with([
        'metadata address' => ['https://169.254.169.254', 'must not be a private, loopback, link-local, or reserved IP address'],
        'IPv6 metadata address' => ['https://[fd00:ec2::254]', 'must not be a private, loopback, link-local, or reserved IP address'],
        'IPv4 in IPv6' => ['https://[::ffff:169.254.169.254]', 'must not be a private, loopback, link-local, or reserved IP address'],
        'NAT64' => ['https://[64:ff9b::a9fe:a9fe]', 'must not be a private, loopback, link-local, or reserved IP address'],
        'loopback' => ['https://127.0.0.1:9000', 'must not be a private, loopback, link-local, or reserved IP address'],
        'IPv6 loopback' => ['https://[::1]', 'must not be a private, loopback, link-local, or reserved IP address'],
        'unspecified' => ['https://0.0.0.0', 'must not be a private, loopback, link-local, or reserved IP address'],
        'private' => ['https://10.0.0.5', 'must not be a private, loopback, link-local, or reserved IP address'],
        'localhost' => ['https://localhost:9000', 'must not be localhost'],
        'a .localhost name' => ['https://minio.localhost', 'must not be localhost'],
        'a number for an address' => ['https://2130706433', 'must be a host name or an IP address in the usual dotted form'],
        'hex for an address' => ['https://0x7f.1', 'must be a host name or an IP address in the usual dotted form'],
        'http without the flag' => ['http://storage.example.test', 'must start with https://'],
        'a user name' => ['https://user:pass@storage.example.test', 'must be only the provider\'s address'],
        'a path' => ['https://storage.example.test/bucket', 'must be only the provider\'s address'],
        'not an address' => ['storage.example.test', 'must be an https:// address'],
    ]);

    test('accepts http:// only when the environment allows it, for a test server', function () {
        config(['filesystems.media_allow_http' => 'true']);

        storagePanel(storageForm(['media_s3_endpoint' => 'http://minio.internal.test:9000']))->call('save')->assertHasNoErrors();

        expect(app(Settings::class)->get('media_s3_endpoint'))->toBe('http://minio.internal.test:9000');
    });

    test('refuses bucket names and prefixes S3 or KomaEngine would not use', function (string $key, string $value, string $message) {
        storagePanel(storageForm([$key => $value]))
            ->call('save')
            ->assertHasErrors(['values.'.$key])
            ->assertSee($message);
    })->with([
        'capitals' => ['media_s3_bucket', 'Koma_Media', 'Bucket must be 3 to 63 lowercase letters'],
        'too short' => ['media_s3_bucket', 'ab', 'Bucket must be 3 to 63 lowercase letters'],
        'a space' => ['media_s3_bucket', 'koma media', 'Bucket must be'],
        'a leading slash' => ['media_s3_prefix', '/sites/koma', 'Prefix must not start with /'],
        'a parent folder' => ['media_s3_prefix', 'sites/../koma', 'Prefix must be a plain folder path'],
        'a control character' => ['media_s3_prefix', "sites\x01koma", 'Prefix must be a plain folder path'],
        'a region that is not one' => ['media_s3_region', 'us east', 'Region must be a region name'],
    ]);

    test('lists what is missing when some bucket values are typed', function () {
        storagePanel(['media_s3_bucket' => 'koma-media'])
            ->call('save')
            ->assertHasErrors(['values.media_s3_region', 'values.media_s3_access_key_id', 'values.media_s3_secret_access_key'])
            ->assertSee('Region is not set.');
    });
});

describe('the address a check connects to', function () {
    test('IP ranges: never contacted, and never typed', function () {
        foreach (['169.254.169.254', '127.0.0.2', '0.0.0.0', '::1', '::', 'fe80::1', 'fd00:ec2::254', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:a9fe:a9fe::1', '224.0.0.1', '100.100.100.200'] as $address) {
            expect(BucketAddress::never($address))->toBeTrue($address);
        }
        foreach (['10.1.2.3', '172.20.0.5', '192.168.1.10', 'fd12::5', '100.64.0.1'] as $address) {
            expect(BucketAddress::never($address))->toBeFalse($address)
                ->and(BucketAddress::internal($address))->toBeTrue($address);
        }
        foreach (['93.184.216.34', '2606:4700::6810:84e5'] as $address) {
            expect(BucketAddress::internal($address))->toBeFalse($address);
        }
    });

    test('a host name is looked up once, held to the ranges, and pinned for the request', function () {
        $config = MediaStorage::settingsDiskConfig(storageForm(['media_s3_path_style' => false]));
        $this->resolved['koma-media.storage.example.test'] = ['10.0.0.7', '2001:db8::7'];

        $pinned = app(BucketAddress::class)->pin($config);

        expect($pinned['http']['curl'][CURLOPT_RESOLVE])->toBe(['koma-media.storage.example.test:443:10.0.0.7,[2001:db8::7]'])
            ->and($pinned['http']['timeout'])->toBe(MediaStorage::REQUEST_TIMEOUT);

        $this->resolved['storage.example.test'] = ['10.0.0.8'];
        expect(app(BucketAddress::class)->pin(MediaStorage::settingsDiskConfig(storageForm()))['http']['curl'][CURLOPT_RESOLVE])
            ->toBe(['storage.example.test:443:10.0.0.8']);
    });

    test('a host name that leads to a metadata or loopback address is refused before anything is sent', function (array $addresses, string $code) {
        $this->resolved['storage.example.test'] = $addresses;

        expect(fn () => app(BucketAddress::class)->pin(MediaStorage::settingsDiskConfig(storageForm())))
            ->toThrow(fn (BucketAddressRefused $refused) => expect($refused->problem)->toBe($code));
    })->with([
        'metadata' => [['169.254.169.254'], 'address_refused'],
        'one bad address among good ones' => [['93.184.216.34', '127.0.0.1'], 'address_refused'],
        'IPv6 metadata' => [['fd00:ec2::254'], 'address_refused'],
        'no address' => [[], 'unreachable'],
    ]);

    test('Test connection reports a refused address with a fixed message and sends nothing', function () {
        $bucket = storageProvider(new FakeBucket);
        $this->resolved['storage.example.test'] = ['169.254.169.254'];

        storagePanel(storageForm())->call('testStorage')
            ->assertSet('storageTest.ready', false)
            ->assertSee('leads to a loopback, link-local, cloud metadata, or reserved network address');

        expect($bucket->operations)->toBe([]);
    });

    test('Amazon S3 and environment-managed endpoints are not looked up', function () {
        $amazon = MediaStorage::settingsDiskConfig(storageForm(['media_s3_endpoint' => '', 'media_s3_region' => 'eu-west-1']));
        expect(app(BucketAddress::class)->pin($amazon))->toBe($amazon);

        config(['filesystems.media_managed_by' => MediaStorage::ENVIRONMENT]);
        $this->resolved['storage.example.test'] = ['127.0.0.1'];
        expect(app(MediaStorage::class)->connectConfig(['endpoint' => 'https://storage.example.test']))->toBe(['endpoint' => 'https://storage.example.test']);
    });
});

describe('Test connection', function () {
    test('checks the unsaved values without touching the active disk, and says what the prefix holds', function () {
        $bucket = storageProvider(new FakeBucket);
        $before = config('filesystems.disks.media');

        storagePanel(storageForm())->call('testStorage')
            ->assertHasNoErrors()
            ->assertSet('storageTest.ready', true)
            ->assertSee('Connected. KomaEngine wrote, read, listed, and deleted a test file in Bucket "koma-media" at https://storage.example.test, region auto, prefix "sites/koma".')
            ->assertSee('The prefix is empty, so this site can use it.');

        expect(config('filesystems.disks.media'))->toBe($before)
            ->and(app(Settings::class)->has('media_s3_bucket'))->toBeFalse()
            ->and(array_keys($bucket->objects))->toBe([]);
    });

    test('gives the fixed text for each failure, naming the form\'s fields', function (Closure $stage, string $text) {
        $stage(storageProvider(new FakeBucket));

        storagePanel(storageForm())->call('testStorage')
            ->assertSet('storageTest.ready', false)
            ->assertSee($text);
    })->with([
        'wrong secret' => [fn (FakeBucket $bucket) => $bucket->fail('PutObject', 'SignatureDoesNotMatch', 403),
            'The provider rejected the access key. Check Access key ID, Secret access key, and Region.'],
        'wrong bucket' => [fn (FakeBucket $bucket) => $bucket->fail('PutObject', 'NoSuchBucket', 404),
            'The bucket does not exist at this address. Check Bucket, Region, and Endpoint, and create the bucket first.'],
        'another site\'s prefix' => [fn (FakeBucket $bucket) => $bucket->objects['sites/koma/.koma/site.json'] = json_encode(['format' => StorageMarker::FORMAT, 'binding' => str_repeat('d', 32)]),
            'This bucket prefix belongs to another copy of the site'],
        'someone else\'s files' => [fn (FakeBucket $bucket) => $bucket->objects['sites/koma/notes.txt'] = 'not ours',
            'The bucket prefix already holds files that KomaEngine did not put there. Use an empty prefix of its own (Prefix).'],
    ]);

    test('the masked secret means the saved one', function () {
        storageProvider(new FakeBucket);
        storageSaved();

        storagePanel()->assertSet('values.media_s3_secret_access_key', SettingsComponent::SECRET_PLACEHOLDER)
            ->call('testStorage')
            ->assertSet('storageTest.ready', true);
    });

    test('is throttled per administrator', function () {
        storageProvider(new FakeBucket);
        $component = storagePanel(storageForm());

        foreach (range(1, SettingsComponent::STORAGE_CHECKS_PER_MINUTE) as $attempt) {
            $component->call('testStorage')->assertSet('storageTest.ready', true);
        }

        $component->call('testStorage')
            ->assertSet('storageTest', null)
            ->assertHasErrors(['storage'])
            ->assertSee('Too many storage checks in a minute.');
    });

    test('Provider starts at Disabled until a bucket is saved, and choosing it again drops typed values', function () {
        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->assertSet('storageProvider', '')
            ->set('storageProvider', 'minio')
            ->set('values.media_s3_bucket', 'typed-bucket')
            ->set('storageProvider', '')
            ->assertSet('values.media_s3_bucket', '')
            ->assertDontSee('wire:model="values.media_s3_bucket"', false)
            ->call('save')
            ->assertHasNoErrors();
        expect(app(Settings::class)->get('media_s3_bucket', ''))->toBe('');

        // Once a bucket value is saved, Disabled is no longer offered.
        app(Settings::class)->set('media_s3_bucket', 'saved-bucket');
        Livewire::actingAs($this->admin)->test(SettingsComponent::class, ['tab' => 'media'])
            ->assertSet('storageProvider', 'generic')
            ->assertDontSee('Disabled (local storage)')
            ->assertSee('wire:model="values.media_s3_bucket"', false)
            ->set('storageProvider', '')
            ->assertSet('storageProvider', 'generic');
    });

    test('a provider preset fills in what it knows', function () {
        storagePanel(['media_s3_region' => '', 'media_s3_path_style' => true])
            ->set('storageProvider', 'r2')
            ->assertSet('values.media_s3_provider', 'r2')
            ->assertSet('values.media_s3_region', 'auto')
            ->assertSet('values.media_s3_path_style', false)
            ->assertSee('Use the access key ID and secret of an R2 API token.')
            ->set('storageProvider', 'minio')
            ->assertSet('values.media_s3_path_style', true)
            ->assertSet('values.media_s3_region', 'auto');
    });
});

describe('an environment-managed bucket', function () {
    beforeEach(function () {
        $this->environmentBucket = new FakeBucket;
        Buckets::useMedia([
            'MEDIA_DISK_DRIVER' => 's3', 'MEDIA_S3_BUCKET' => 'koma-env', 'MEDIA_S3_REGION' => 'auto', 'MEDIA_S3_ENDPOINT' => 'https://env.example.test',
            'MEDIA_S3_ACCESS_KEY_ID' => 'env-key', 'MEDIA_S3_SECRET_ACCESS_KEY' => STORAGE_CANARY, 'MEDIA_S3_PATH_STYLE' => true, 'MEDIA_S3_PREFIX' => 'env',
        ], ['handler' => $this->environmentBucket->handler()]);
        config(['filesystems.media_bucket' => config('filesystems.disks.media')]);
    });

    test('is read-only, shows only whether each credential is set, and refuses a crafted save', function () {
        $component = storagePanel()
            ->assertSee('Set by the server environment')
            ->assertDontSee('wire:model="values.media_s3_bucket"', false)
            ->assertDontSee(STORAGE_CANARY)
            ->assertDontSee('env-key');

        $component->set('values.media_s3_bucket', 'attacker-bucket')
            ->set('values.media_s3_secret_access_key', 'attacker-secret')
            ->call('save')
            ->assertHasErrors(['storage'])
            ->assertSee('Bucket storage is set by the server environment, so it cannot be changed here. Nothing was saved.');

        storagePanel(['upload_max_kb' => 4096])->call('save')->assertHasNoErrors();
        expect(app(Settings::class)->has('media_s3_bucket'))->toBeFalse()
            ->and(app(Settings::class)->hasSecret('media_s3_secret_access_key'))->toBeFalse()
            ->and(app(Settings::class)->get('upload_max_kb'))->toBe(4096);
    });

    test('Test connection checks the environment\'s bucket', function () {
        storagePanel()->call('testStorage')
            ->assertSet('storageTest.ready', true)
            ->assertSee('Bucket "koma-env" at https://env.example.test, region auto, prefix "env"');

        expect($this->environmentBucket->operations)->toContain('PutObject');
    });

    test('offers no switch', function () {
        storagePanel()->assertDontSee('Switch to the')->call('switchStorage', 'local')->assertHasErrors(['storage']);

        expect(app(MediaStorage::class)->isLocal())->toBeFalse();
    });
});

describe('saving while media is in the bucket', function () {
    beforeEach(function () {
        $this->bucket = storageProvider(new FakeBucket);
        storageSaved(disk: 's3');
        expect(app(MediaStorage::class)->check()->ready)->toBeTrue();
    });

    test('accepts new values that reach this site\'s own prefix, such as a rotated key', function () {
        storagePanel(['media_s3_access_key_id' => 'rotated-key', 'media_s3_secret_access_key' => 'rotated-secret'])
            ->call('save')
            ->assertHasNoErrors();

        expect(app(Settings::class)->getSecret('media_s3_secret_access_key'))->toBe('rotated-secret')
            ->and(config('filesystems.disks.media.credentials'))->toBe(['key' => 'rotated-key', 'secret' => 'rotated-secret']);
    });

    test('refuses values that would move the site away from its media', function (array $values) {
        storagePanel($values)
            ->call('save')
            ->assertHasErrors(['storage'])
            ->assertSee('Media is kept in the bucket now, so these settings may change only to values that pass the check and reach this site\'s own prefix.');

        expect(app(Settings::class)->get('media_s3_prefix'))->toBe('sites/koma');
    })->with([
        'an empty prefix' => [['media_s3_prefix' => 'sites/elsewhere']],
        'no values at all' => [['media_s3_bucket' => '', 'media_s3_region' => '', 'media_s3_endpoint' => '', 'media_s3_access_key_id' => '', 'media_s3_secret_access_key' => '', 'media_s3_prefix' => '']],
    ]);
});

describe('the switch', function () {
    beforeEach(function () {
        $this->bucket = storageProvider(new FakeBucket);
        storageSaved();
    });

    test('moves a site with no media to the saved bucket: marker, media_disk, disk, and a queue restart', function () {
        storagePanel()
            ->assertSee('Switch to the bucket')
            ->call('switchStorage', 'bucket')
            ->assertHasNoErrors()
            ->assertSee('Media is now kept in Bucket &quot;koma-media&quot;', false)
            ->assertSee('Queue workers were asked to restart so they use it too.');

        $marker = json_decode($this->bucket->objects['sites/koma/.koma/site.json'], true);
        expect(app(Settings::class)->get('media_disk'))->toBe('s3')
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBe($marker['binding'])
            ->and(app(MediaStorage::class)->summary())->toBe('Bucket "koma-media" at https://storage.example.test, region auto, prefix "sites/koma"')
            ->and(Cache::get('illuminate:queue:restart'))->toBeInt();

        // An upload after the switch lands in the bucket.
        app(SiteBranding::class)->storeLogo(UploadedFile::fake()->image('logo.png', 64, 64));
        expect(collect(array_keys($this->bucket->objects))->filter(fn ($key) => str_starts_with($key, 'sites/koma/branding/'))->count())->toBe(1);
    });

    test('and back to the local disk while the bucket holds nothing of the site\'s', function () {
        storagePanel()->call('switchStorage', 'bucket')->assertHasNoErrors();

        storagePanel()->assertSee('Switch to the local disk')->call('switchStorage', 'local')->assertHasNoErrors();

        expect(app(Settings::class)->get('media_disk'))->toBe('local')
            ->and(app(MediaStorage::class)->isLocal())->toBeTrue();
    });

    test('is refused, and names the migration, when the site already has media', function () {
        app(Settings::class)->set(SiteBranding::LOGO, ['path' => 'branding/logo-'.str_repeat('a', 32).'.webp', 'width' => 10, 'height' => 10, 'mime' => 'image/webp']);

        storagePanel()
            ->assertSee('Plan a move to the bucket')
            ->assertDontSee("switchStorage('bucket')", false)
            ->call('switchStorage', 'bucket')
            ->assertHasErrors(['storage'])
            ->assertSee('This site already has media, and switching would leave it behind.');

        expect(app(Settings::class)->get('media_disk'))->toBe('local')
            ->and($this->bucket->objects)->toBe([]);
    });

    test('is refused when the bucket fails its check or belongs to another site', function (Closure $stage, string $text) {
        $stage($this->bucket);

        storagePanel()->call('switchStorage', 'bucket')->assertHasErrors(['storage'])->assertSee($text);

        expect(app(Settings::class)->get('media_disk'))->toBe('local');
    })->with([
        'wrong secret' => [fn (FakeBucket $bucket) => $bucket->fail('PutObject', 'SignatureDoesNotMatch', 403), 'The saved bucket failed its check: The provider rejected the access key.'],
        'another site' => [fn (FakeBucket $bucket) => $bucket->objects['sites/koma/.koma/site.json'] = json_encode(['format' => StorageMarker::FORMAT, 'binding' => str_repeat('d', 32)]),
            'This bucket prefix belongs to another copy of the site'],
    ]);

    test('back to local is refused while the bucket holds media files', function () {
        storagePanel()->call('switchStorage', 'bucket')->assertHasNoErrors();
        $this->bucket->objects['sites/koma/pages/1/001.webp'] = 'orphan';

        storagePanel()->call('switchStorage', 'local')->assertHasErrors(['storage'])->assertSee('The bucket still holds media files.');

        expect(app(Settings::class)->get('media_disk'))->toBe('s3');
    });
});

describe('who may use it', function () {
    test('only administrators see, test, save, or switch', function () {
        $editor = User::factory()->create();
        $editor->assignRole('Editor');
        storageSaved();

        $this->actingAs($editor)->get(route('admin.settings', ['tab' => 'media']))->assertForbidden();
        foreach (['testStorage' => [], 'save' => [], 'switchStorage' => ['bucket']] as $method => $arguments) {
            Livewire::actingAs($editor)->test(SettingsComponent::class, ['tab' => 'media'])
                ->call($method, ...$arguments)
                ->assertForbidden();
        }

        expect(app(Settings::class)->get('media_disk'))->toBe('local');
    });
});

describe('on the S3 test server', function () {
    beforeEach(function () {
        // Real DNS: the test server's host name is a private network address.
        app()->forgetInstance(BucketAddress::class);
        config(['filesystems.media_allow_http' => 'true']);
        $environment = Buckets::mediaEnvironment();
        $this->serverForm = [
            'media_s3_provider' => 'minio',
            'media_s3_endpoint' => $environment['MEDIA_S3_ENDPOINT'],
            'media_s3_region' => $environment['MEDIA_S3_REGION'],
            'media_s3_bucket' => $environment['MEDIA_S3_BUCKET'],
            'media_s3_prefix' => $environment['MEDIA_S3_PREFIX'],
            'media_s3_path_style' => true,
            'media_s3_access_key_id' => $environment['MEDIA_S3_ACCESS_KEY_ID'],
            'media_s3_secret_access_key' => $environment['MEDIA_S3_SECRET_ACCESS_KEY'],
        ];
    });

    test('Test connection passes, and sorts a wrong secret, a wrong bucket, and a stopped server', function () {
        storagePanel($this->serverForm)->call('testStorage')
            ->assertSet('storageTest.ready', true)
            ->assertSee('The prefix is empty, so this site can use it.');

        foreach ([
            'auth' => ['media_s3_secret_access_key' => 'not-the-secret'],
            'no_bucket' => ['media_s3_bucket' => 'koma-missing-bucket'],
            'unreachable' => ['media_s3_endpoint' => preg_replace('/:\d+$/', ':7071', $this->serverForm['media_s3_endpoint'])],
        ] as $code => $overrides) {
            RateLimiter::clear('koma-storage-check:'.$this->admin->id);
            storagePanel(array_merge($this->serverForm, $overrides))->call('testStorage')
                ->assertSet('storageTest.ready', false)
                ->assertSee(MediaStorage::problemText($code));
        }
    });

    test('a check connects only to the address that was looked up', function () {
        $host = parse_url($this->serverForm['media_s3_endpoint'], PHP_URL_HOST);
        $real = gethostbynamel($host);
        expect($real)->not->toBeEmpty();

        // The pinned address answers nothing; DNS would have found the server.
        app()->instance(BucketAddress::class, new BucketAddress(fn (string $name) => $name === $host ? [gethostbyname(gethostname())] : []));
        storagePanel($this->serverForm)->call('testStorage')
            ->assertSet('storageTest.ready', false)
            ->assertSee(MediaStorage::problemText('unreachable'));

        app()->instance(BucketAddress::class, new BucketAddress(fn (string $name) => $name === $host ? $real : []));
        storagePanel($this->serverForm)->call('testStorage')->assertSet('storageTest.ready', true);
    });

    test('save, switch an empty site, upload into the bucket, and switch back once it is empty', function () {
        storagePanel($this->serverForm)->call('save')->assertHasNoErrors();
        storagePanel()->call('switchStorage', 'bucket')->assertHasNoErrors();

        $client = Storage::build(Buckets::config())->getClient();
        $list = fn () => array_column($client->listObjectsV2(['Bucket' => $this->serverForm['media_s3_bucket'], 'Prefix' => $this->serverForm['media_s3_prefix'].'/'])['Contents'] ?? [], 'Key');
        expect(app(Settings::class)->get('media_disk'))->toBe('s3')
            ->and(Cache::get('illuminate:queue:restart'))->toBeInt()
            ->and($list())->toBe([$this->serverForm['media_s3_prefix'].'/.koma/site.json'])
            ->and(app(MediaStorage::class)->check()->ready)->toBeTrue();

        app(SiteBranding::class)->storeLogo(UploadedFile::fake()->image('logo.png', 64, 64));
        $logo = app(Settings::class)->get(SiteBranding::LOGO)['path'];
        expect($list())->toContain($this->serverForm['media_s3_prefix'].'/'.$logo)
            ->and(Storage::disk('media')->exists($logo))->toBeTrue();

        // With media now, the switch back is refused and names the migration.
        storagePanel()->call('switchStorage', 'local')->assertHasErrors(['storage'])->assertSee('koma:media:migrate --to=local');

        app(SiteBranding::class)->removeLogo();
        storagePanel()->call('switchStorage', 'local')->assertHasNoErrors();
        expect(app(MediaStorage::class)->isLocal())->toBeTrue();
    });
})->group('s3');
