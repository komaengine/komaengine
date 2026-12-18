<?php

use App\Branding\SiteBranding;
use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsConfigBridge;
use App\Install\EnvironmentWriter;
use App\Install\InstallationException;
use App\Install\InstallerService;
use App\Install\InstallerSetupAuthority;
use App\Livewire\Install\Installer;
use App\Media\BucketAddress;
use App\Media\MediaStorage;
use App\Media\StorageMarker;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\Support\Buckets;
use Tests\Support\FakeBucket;

uses(RefreshDatabase::class);

// The installer's storage step (S11): the local disk or a bucket checked
// with Settings → Media & Storage's rules, behind the setup token. A
// FakeBucket answers for the provider and a fixed resolver for DNS, so
// nothing leaves the test; group s3 installs onto the S3 test server.

const INSTALLER_CANARY = 'koma-s11-secret-CANARY-4b2e7d';

const INSTALLER_SECRET_SESSION = 'koma.installer.bucket_secret';

beforeEach(function () {
    Cache::flush();
    config(['filesystems.media_managed_by' => MediaStorage::SETTINGS, 'filesystems.media_allow_http' => null]);

    // Host name => addresses; anything else looks up as one public address.
    $this->resolved = [];
    app()->instance(BucketAddress::class, new BucketAddress(fn (string $host) => $this->resolved[$host] ?? ['93.184.216.34']));
});

function grantInstallerSetup(): void
{
    test()->withSession(['koma.installer.setup_grant' => app(InstallerSetupAuthority::class)->sessionGrant()]);
}

/** Every bucket disk built from now on answers from this FakeBucket. */
function installerProvider(FakeBucket $bucket): FakeBucket
{
    Storage::extend('s3', fn ($app, array $config) => (new FilesystemManager($app))->createS3Driver($config + ['handler' => $bucket->handler()]));

    return $bucket;
}

/** @return array<string, mixed> the step's bucket fields for a provider that only exists in tests */
function bucketForm(array $overrides = []): array
{
    return array_merge([
        'media_s3_provider' => 'generic',
        'media_s3_endpoint' => 'https://storage.example.test',
        'media_s3_region' => 'auto',
        'media_s3_bucket' => 'koma-media',
        'media_s3_prefix' => 'sites/koma',
        'media_s3_path_style' => true,
        'media_s3_access_key_id' => 'koma-s11-access-key',
    ], $overrides);
}

/** The installer on its storage step with the bucket chosen and these values typed. */
function installerStorage(array $values = [], ?string $secret = INSTALLER_CANARY)
{
    $component = Livewire::test(Installer::class)->set('step', 3)->call('chooseStorage', 's3');
    foreach ($values as $key => $value) {
        $component->set('bucket.'.$key, $value);
    }
    if ($secret !== null) {
        $component->set('bucketSecret', $secret);
    }

    return $component;
}

/** The step-4 values that finish an install. */
function finishInstaller($component)
{
    return $component
        ->set('dbConnection', 'sqlite')
        ->set('dbDatabase', ':memory:')
        ->set('siteTitle', 'Koma Bucket Library')
        ->set('appUrl', 'http://koma.test')
        ->set('adminName', 'Site Owner')
        ->set('adminEmail', 'owner@koma.test')
        ->set('adminPassword', 'correct-horse-1')
        ->set('adminPasswordConfirmation', 'correct-horse-1');
}

/** @return array<string, mixed> InstallerService's payload for a local install */
function storageInstallPayload(array $overrides = []): array
{
    return array_merge([
        'language' => 'en',
        'db_connection' => 'sqlite',
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_database' => ':memory:',
        'db_username' => '',
        'db_password' => '',
        'db_prefix' => '',
        'storage_driver' => 'local',
        'site_title' => 'Installer Storage Test',
        'app_url' => 'http://koma.test',
        'admin_name' => 'Site Owner',
        'admin_email' => 'owner@koma.test',
        'admin_password' => 'correct-horse-1',
        'default_direction' => 'rtl',
        'mature_gate' => true,
        'discourage_indexing' => false,
    ], $overrides);
}

/** @return array<string, mixed> the payload the installer sends for a bucket */
function bucketInstallPayload(string $binding, array $overrides = []): array
{
    return storageInstallPayload([
        'storage_driver' => 's3',
        'storage_bucket' => bucketForm($overrides) + ['media_s3_secret_access_key' => INSTALLER_CANARY],
        'storage_binding' => $binding,
    ]);
}

/** Setting keys a bucket install writes beyond a local one. */
function bucketRows(): array
{
    return collect(array_keys(app(Settings::class)->all()))
        ->filter(fn (string $key) => str_starts_with($key, 'media_s3_') || $key === StorageMarker::SETTING)
        ->values()->all();
}

/** The page's Livewire snapshot, as the browser would send it back. */
function installerSnapshot(TestResponse $response): string
{
    preg_match('/wire:snapshot="([^"]+)"/', $response->getContent(), $match);

    return html_entity_decode($match[1] ?? '', ENT_QUOTES);
}

/** @param  list<array{0: string, 1: array}>  $calls */
function installerUpdate(string $snapshot, array $updates, array $calls): TestResponse
{
    return test()->withHeaders(['X-Livewire' => 'true'])->postJson(app(HandleRequests::class)->getUpdateUri(), [
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => array_map(fn (array $call) => ['path' => '', 'method' => $call[0], 'params' => $call[1]], $calls),
        ]],
    ]);
}

describe('the storage step', function () {
    test('offers the local disk, preselected, and an S3-compatible bucket, and no longer says not supported', function () {
        grantInstallerSetup();

        Livewire::test(Installer::class)->set('step', 3)
            ->assertSet('storageDriver', 'local')
            ->assertSee('Where should pages live?')
            ->assertSee('A private folder on this server (storage/app/media).')
            ->assertSee('S3-compatible bucket')
            ->assertSee('Readers still get every image through this site, and full-site backups include the bucket\'s media.')
            ->assertDontSee('not supported yet')
            ->assertDontSee('Not yet')
            ->assertDontSeeHtml('data-testid="installer-bucket-form"')
            ->call('chooseStorage', 's3')
            ->assertSet('storageDriver', 's3')
            ->assertSeeHtml('data-testid="installer-bucket-form"')
            ->assertSee('Test connection')
            ->call('chooseStorage', 'local')
            ->assertSet('storageDriver', 'local')
            ->call('next')
            ->assertSet('step', 4);
    });

    test('the requirements list the bucket extensions as optional, and a missing one disables only the bucket', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);
        $passes = fn (array $rows) => collect($rows)->every(fn (array $row) => ! $row['required'] || $row['ok']);

        $present = collect(Livewire::test(Installer::class)->instance()->requirements())->keyBy('label');
        expect($present['Bucket storage extensions'])->toBe([
            'label' => 'Bucket storage extensions', 'value' => 'curl and SimpleXML available', 'ok' => true, 'required' => false,
        ]);

        config(['installer.bucket_extensions' => ['curl' => 'curl', 'koma_missing_extension' => 'SimpleXML']]);
        $component = Livewire::test(Installer::class);
        $missing = collect($component->instance()->requirements())->keyBy('label');

        expect($missing['Bucket storage extensions'])->toBe([
            'label' => 'Bucket storage extensions', 'value' => 'SimpleXML missing; needed only for bucket storage', 'ok' => false, 'required' => false,
        ])
            ->and($passes($missing->except('Bucket storage extensions')->all()))->toBe($passes($present->except('Bucket storage extensions')->all()))
            ->and($passes($missing->all()))->toBe($passes($present->all()));

        $component->set('step', 3)
            ->assertSee('Needs the PHP SimpleXML extension, which this server does not have. Ask your host to enable it, or keep the local disk.')
            ->assertSee('Unavailable')
            ->call('chooseStorage', 's3')
            ->assertSet('storageDriver', 'local')
            ->call('testStorage')
            ->assertSet('storageTest', null)
            ->call('next')
            ->assertSet('step', 4);

        expect($bucket->operations)->toBe([]);
    });

    test('when the server environment chooses storage, the step says so and offers no bucket', function () {
        grantInstallerSetup();
        config(['filesystems.media_managed_by' => MediaStorage::ENVIRONMENT]);

        Livewire::test(Installer::class)->set('step', 3)
            ->assertSee('Set by the server environment')
            ->assertSee('Local disk (storage/app/media)')
            ->assertDontSeeHtml('data-testid="installer-storage-s3"')
            ->call('chooseStorage', 's3')
            ->assertSet('storageDriver', 'local')
            ->call('next')
            ->assertSet('step', 4);

        try {
            app(InstallerService::class)->install(bucketInstallPayload(str_repeat('a', 32)));
            $this->fail('An environment-managed site took a bucket from the installer.');
        } catch (InstallationException $exception) {
            expect($exception->errorCode)->toBe('STORAGE_SET_BY_ENVIRONMENT');
        }

        expect(User::query()->exists())->toBeFalse();
    });
});

describe('Test connection', function () {
    test('needs the setup token, and without it sends nothing and keeps no secret', function () {
        installerProvider($bucket = new FakeBucket);

        $component = Livewire::test(Installer::class)
            ->set('step', 3)
            ->set('bucketSecret', INSTALLER_CANARY)
            ->call('chooseStorage', 's3')
            ->assertSet('storageDriver', 'local')
            ->call('testStorage')
            ->assertSet('setupError', 'Enter the setup token generated on the server before continuing.')
            ->assertSet('storageTest', null);

        expect($bucket->operations)->toBe([])
            ->and(session()->has(INSTALLER_SECRET_SESSION))->toBeFalse()
            ->and(json_encode($component->snapshot).$component->html())->not->toContain(INSTALLER_CANARY);
    });

    test('checks the typed values, says what the prefix holds, and leaves nothing behind', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);
        $before = config('filesystems.disks.media');

        installerStorage(bucketForm())
            ->call('testStorage')
            ->assertHasNoErrors()
            ->assertSet('storageTest.ready', true)
            ->assertSee('Connected. KomaEngine wrote, read, listed, and deleted a test file in Bucket "koma-media" at https://storage.example.test, region auto, prefix "sites/koma".')
            ->assertSee('The prefix is empty, so this site can use it.');

        expect($bucket->objects)->toBe([])
            ->and($bucket->operations)->toContain('PutObject', 'GetObject', 'ListObjectsV2', 'DeleteObject')
            ->and(config('filesystems.disks.media'))->toBe($before)
            ->and(app(Settings::class)->all())->toBe([]);
    });

    test('holds the values to Settings\' rules and sends nothing for an address it must not contact', function (array $overrides, string $field, string $message) {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);

        installerStorage(bucketForm($overrides))
            ->call('testStorage')
            ->assertHasErrors([$field])
            ->assertSee($message)
            ->assertSet('storageTest', null);

        expect($bucket->operations)->toBe([]);
    })->with([
        'metadata address' => [['media_s3_endpoint' => 'https://169.254.169.254'], 'bucket.media_s3_endpoint', 'Endpoint must not be a private, loopback, link-local, or reserved IP address.'],
        'IPv6 metadata address' => [['media_s3_endpoint' => 'https://[fd00:ec2::254]'], 'bucket.media_s3_endpoint', 'Endpoint must not be a private, loopback, link-local, or reserved IP address.'],
        'loopback' => [['media_s3_endpoint' => 'https://127.0.0.1:9000'], 'bucket.media_s3_endpoint', 'Endpoint must not be a private, loopback, link-local, or reserved IP address.'],
        'localhost' => [['media_s3_endpoint' => 'https://localhost:9000'], 'bucket.media_s3_endpoint', 'Endpoint must not be localhost.'],
        'a number for an address' => [['media_s3_endpoint' => 'https://2130706433'], 'bucket.media_s3_endpoint', 'Endpoint must be a host name or an IP address in the usual dotted form.'],
        'http without the flag' => [['media_s3_endpoint' => 'http://storage.example.test'], 'bucket.media_s3_endpoint', 'Endpoint must start with https://.'],
        'a path' => [['media_s3_endpoint' => 'https://storage.example.test/bucket'], 'bucket.media_s3_endpoint', 'Endpoint must be only the provider'],
        'capitals in the bucket' => [['media_s3_bucket' => 'Koma_Media'], 'bucket.media_s3_bucket', 'Bucket must be 3 to 63 lowercase letters'],
        'a leading slash' => [['media_s3_prefix' => '/sites/koma'], 'bucket.media_s3_prefix', 'Prefix must not start with /.'],
        'a parent folder' => [['media_s3_prefix' => 'sites/../koma'], 'bucket.media_s3_prefix', 'Prefix must be a plain folder path'],
        'no region' => [['media_s3_region' => ''], 'bucket.media_s3_region', 'Region is not set.'],
        'an unknown provider' => [['media_s3_provider' => 'acme'], 'bucket.media_s3_provider', 'The selected provider is invalid.'],
    ]);

    test('names a missing secret on its field', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);

        installerStorage(bucketForm(), secret: null)
            ->call('testStorage')
            ->assertHasErrors(['bucketSecret'])
            ->assertSee('Secret access key is not set.');

        expect($bucket->operations)->toBe([]);
    });

    test('refuses a host name that leads to a metadata or loopback address before anything is sent', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);
        $this->resolved['storage.example.test'] = ['93.184.216.34', '169.254.169.254'];

        installerStorage(bucketForm())
            ->call('testStorage')
            ->assertSet('storageTest.ready', false)
            ->assertSee('The bucket address leads to a loopback, link-local, cloud metadata, or reserved network address, which KomaEngine does not contact. Use the provider\'s public address as the Endpoint.');

        expect($bucket->operations)->toBe([]);
    });

    test('refuses a prefix that is not empty', function (Closure $stage, string $text) {
        grantInstallerSetup();
        $stage(installerProvider(new FakeBucket));

        installerStorage(bucketForm())
            ->call('testStorage')
            ->assertSet('storageTest.ready', false)
            ->assertSee($text)
            ->call('next')
            ->assertSet('step', 3)
            ->assertHasErrors(['storage']);
    })->with([
        'another site\'s marker' => [fn (FakeBucket $bucket) => $bucket->objects['sites/koma/.koma/site.json'] = json_encode(['format' => StorageMarker::FORMAT, 'binding' => str_repeat('d', 32)]),
            'This bucket prefix belongs to another copy of the site: its .koma/site.json names a different site.'],
        'someone else\'s files' => [fn (FakeBucket $bucket) => $bucket->objects['sites/koma/notes.txt'] = 'not ours',
            'The bucket prefix already holds files that KomaEngine did not put there. Use an empty prefix of its own (Prefix).'],
        'a failing provider' => [fn (FakeBucket $bucket) => $bucket->fail('PutObject', 'SignatureDoesNotMatch', 403),
            'The provider rejected the access key. Check Access key ID, Secret access key, and Region.'],
    ]);

    test('is throttled per visitor', function () {
        grantInstallerSetup();
        installerProvider(new FakeBucket);
        $component = installerStorage(bucketForm());

        foreach (range(1, MediaStorage::CHECKS_PER_MINUTE) as $attempt) {
            $component->call('testStorage')->assertSet('storageTest.ready', true);
        }

        $component->call('testStorage')
            ->assertSet('storageTest', null)
            ->assertHasErrors(['storage'])
            ->assertSee('Too many storage checks in a minute.');
    });

    test('a provider preset fills in what it knows', function () {
        grantInstallerSetup();

        installerStorage(['media_s3_region' => '', 'media_s3_path_style' => true], secret: null)
            ->set('bucket.media_s3_provider', 'r2')
            ->assertSet('bucket.media_s3_region', 'auto')
            ->assertSet('bucket.media_s3_path_style', false)
            ->assertSee('Use the access key ID and secret of an R2 API token.')
            ->set('bucket.media_s3_provider', 'minio')
            ->assertSet('bucket.media_s3_path_style', true);
    });

    test('Continue waits for a passing test of the values shown', function () {
        grantInstallerSetup();
        installerProvider(new FakeBucket);
        $component = installerStorage(bucketForm());

        $component->call('next')->assertSet('step', 3)->assertHasErrors(['storage'])
            ->assertSee('Choose Test connection and wait for it to pass with these bucket values before you continue.');

        $component->call('testStorage')->assertSet('storageTest.ready', true)
            ->set('bucket.media_s3_prefix', 'sites/other')
            ->assertSet('storageTest', null)
            ->call('next')->assertSet('step', 3)->assertHasErrors(['storage']);

        // A new secret is a new value too.
        $component->set('bucket.media_s3_prefix', 'sites/koma')->call('testStorage')->assertSet('storageTest.ready', true)
            ->set('bucketSecret', 'another-secret-entirely')
            ->assertSet('storageTest', null)
            ->call('next')->assertSet('step', 3);

        $component->set('bucketSecret', INSTALLER_CANARY)->call('next')->assertSet('step', 4);
    });
});

describe('the secret', function () {
    test('never reaches the browser: component state, HTML, snapshots, error bags, and responses', function () {
        grantInstallerSetup();
        installerProvider(new FakeBucket);
        $outputs = [];

        $component = installerStorage(bucketForm())->assertSet('bucketSecret', '')->assertSee('A secret is kept for this install on the server');
        $outputs[] = json_encode($component->snapshot).json_encode($component->effects).$component->html();

        $component->call('testStorage')->assertSet('storageTest.ready', true);
        $outputs[] = json_encode($component->snapshot).json_encode($component->effects).$component->html();

        $component->set('bucket.media_s3_endpoint', 'https://169.254.169.254')->call('testStorage')->assertHasErrors(['bucket.media_s3_endpoint']);
        $outputs[] = json_encode($component->errors()->toArray()).json_encode($component->snapshot).$component->html();

        $component->set('bucketSecret', str_repeat('x', 401).INSTALLER_CANARY)->assertHasErrors(['bucketSecret']);
        $outputs[] = json_encode($component->errors()->toArray()).json_encode($component->snapshot).$component->html();

        // The page as a browser gets it, and a request back from it that types the secret and tests it.
        $page = $this->get(route('install'))->assertOk();
        $outputs[] = $page->getContent();
        $updates = ['step' => 3, 'bucketSecret' => INSTALLER_CANARY];
        foreach (bucketForm() as $key => $value) {
            $updates['bucket.'.$key] = $value;
        }
        $response = installerUpdate(installerSnapshot($page), $updates, [['chooseStorage', ['s3']], ['testStorage', []]])->assertOk();
        $outputs[] = $response->getContent();

        expect(implode("\n", $outputs))->not->toContain(INSTALLER_CANARY)
            ->and($response->getContent())->toContain('Connected. KomaEngine wrote, read, listed, and deleted a test file')
            ->and(session(INSTALLER_SECRET_SESSION))->toBeString()->not->toContain(INSTALLER_CANARY)
            ->and(Crypt::decryptString(session(INSTALLER_SECRET_SESSION)))->toBe(INSTALLER_CANARY);
    });

    test('an empty field keeps the secret held for this install', function () {
        grantInstallerSetup();
        installerProvider(new FakeBucket);

        installerStorage(bucketForm())->set('bucketSecret', '')->call('testStorage')->assertSet('storageTest.ready', true);
    });
});

describe('the install', function () {
    test('stores the bucket as Settings do, then marks the prefix and restarts the queue workers', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);
        $markedBeforeCommit = null;
        DB::listen(function ($query) use ($bucket, &$markedBeforeCommit) {
            // installed_at is the settings transaction's last write.
            if (in_array('installed_at', $query->bindings, true)) {
                $markedBeforeCommit = isset($bucket->objects['sites/koma/.koma/site.json']);
            }
        });

        $component = installerStorage(bucketForm())->call('testStorage')->assertSet('storageTest.ready', true)
            ->call('next')->assertSet('step', 4);
        finishInstaller($component)->call('install')
            ->assertSet('installError', null)
            ->assertSet('installed', true)
            ->assertSee('Koma Engine is installed')
            ->assertSeeHtml('<div class="mt-1 font-bold">Bucket</div>');

        $settings = app(Settings::class);
        $binding = $settings->get(StorageMarker::SETTING);
        expect($settings->get('media_disk'))->toBe('s3')
            ->and(collect(bucketForm())->map(fn ($value, $key) => $settings->get($key))->all())->toBe(bucketForm())
            ->and($settings->get('media_s3_secret_access_key'))->toBeString()->not->toContain(INSTALLER_CANARY)
            ->and($settings->getSecret('media_s3_secret_access_key'))->toBe(INSTALLER_CANARY)
            ->and($binding)->toMatch('/\A[0-9a-f]{32}\z/')
            ->and(array_keys($bucket->objects))->toBe(['sites/koma/.koma/site.json'])
            ->and(json_decode($bucket->objects['sites/koma/.koma/site.json'], true))->toMatchArray(['format' => StorageMarker::FORMAT, 'binding' => $binding])
            ->and($markedBeforeCommit)->toBeFalse()
            ->and(Cache::get('illuminate:queue:restart'))->toBeInt()
            ->and(session()->has(INSTALLER_SECRET_SESSION))->toBeFalse();

        // The next boot uses the bucket, and its check passes.
        app(SettingsConfigBridge::class)->apply();
        expect(app(MediaStorage::class)->describe())->toBe([
            'driver' => 's3', 'bucket' => 'koma-media', 'endpoint' => 'https://storage.example.test', 'region' => 'auto', 'prefix' => 'sites/koma',
        ])->and(app(MediaStorage::class)->check()->ready)->toBeTrue();
    });

    test('a local install passes the same payload as before and touches no bucket', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);
        $service = new class(app(EnvironmentWriter::class)) extends InstallerService
        {
            /** @var list<array<string, mixed>> */
            public array $payloads = [];

            public function install(array $data): User
            {
                $this->payloads[] = $data;

                return parent::install($data);
            }
        };
        app()->instance(InstallerService::class, $service);

        finishInstaller(Livewire::test(Installer::class)->set('step', 3))
            ->call('next')
            ->call('install')
            ->assertSet('installed', true)
            ->assertSeeHtml('<div class="mt-1 font-bold">Local disk</div>');

        expect($service->payloads)->toBe([[
            'language' => 'en', 'db_connection' => 'sqlite', 'db_host' => config('database.connections.mysql.host', '127.0.0.1'),
            'db_port' => (string) config('database.connections.mysql.port', '3306'), 'db_database' => ':memory:',
            'db_username' => (string) config('database.connections.mysql.username', ''), 'db_password' => '', 'db_prefix' => '',
            'storage_driver' => 'local', 'site_title' => 'Koma Bucket Library', 'app_url' => 'http://koma.test',
            'admin_name' => 'Site Owner', 'admin_email' => 'owner@koma.test', 'admin_password' => 'correct-horse-1',
            'default_direction' => 'rtl', 'mature_gate' => true, 'discourage_indexing' => false, 'check_for_updates' => false,
        ]])
            ->and(app(Settings::class)->get('media_disk'))->toBe('local')
            ->and(bucketRows())->toBe([])
            ->and(Cache::get('illuminate:queue:restart'))->toBeNull()
            ->and($bucket->operations)->toBe([]);
    });

    test('checks the bucket again and refuses one that changed since its test, writing nothing', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);
        $component = installerStorage(bucketForm())->call('testStorage')->assertSet('storageTest.ready', true)->call('next');

        $bucket->objects['sites/koma/photo.jpg'] = 'arrived after the test';
        finishInstaller($component)->call('install')
            ->assertSet('installed', false)
            ->assertSet('installError', '[STORAGE_CHECK_FAILED] The bucket failed its check: The bucket prefix already holds files that KomaEngine did not put there. Use an empty prefix of its own (Prefix). Go back to Storage, correct it, and test the connection again.');

        expect(User::query()->exists())->toBeFalse()
            ->and(app(Settings::class)->all())->toBe([])
            ->and(array_keys($bucket->objects))->toBe(['sites/koma/photo.jpg']);
    });

    test('refuses values changed after their test, before checking anything', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);
        $component = installerStorage(bucketForm())->call('testStorage')->assertSet('storageTest.ready', true)->call('next');
        $operations = count($bucket->operations);

        finishInstaller($component)->set('bucket.media_s3_bucket', 'other-media')->call('install')
            ->assertSet('installed', false)
            ->assertSet('installError', '[STORAGE_NOT_TESTED] The bucket values changed after their last test. Go back to Storage and choose Test connection.');

        expect(count($bucket->operations))->toBe($operations)
            ->and(User::query()->exists())->toBeFalse();
    });

    test('a failed install leaves no marker and no secret, and a retry with the same binding finishes it', function () {
        installerProvider($bucket = new FakeBucket);
        $binding = str_repeat('b', 32);

        $failing = new class(app(EnvironmentWriter::class)) extends InstallerService
        {
            protected function runArtisan(string $command, array $arguments): int
            {
                return $command === 'db:seed' ? 1 : 0;
            }
        };
        expect(fn () => $failing->install(bucketInstallPayload($binding)))->toThrow(InstallationException::class);
        expect($bucket->objects)->toBe([])->and(bucketRows())->toBe([]);

        // A failure inside the settings transaction rolls the bucket rows back with it.
        DB::statement(<<<'SQL'
            CREATE TRIGGER fail_installed_marker
            BEFORE INSERT ON settings
            WHEN NEW.key = 'installed_at'
            BEGIN
                SELECT RAISE(ABORT, 'forced terminal marker failure');
            END
            SQL);
        expect(fn () => app(InstallerService::class)->install(bucketInstallPayload($binding)))->toThrow(QueryException::class);
        expect($bucket->objects)->toBe([])
            ->and(bucketRows())->toBe([])
            ->and(app(Settings::class)->has('media_disk'))->toBeFalse();

        DB::statement('DROP TRIGGER fail_installed_marker');
        app(InstallerService::class)->install(bucketInstallPayload($binding));

        expect(app(Settings::class)->get(StorageMarker::SETTING))->toBe($binding)
            ->and(json_decode($bucket->objects['sites/koma/.koma/site.json'], true)['binding'])->toBe($binding);
    });

    test('a retry recognises its own marker, and another binding\'s marker is refused', function () {
        grantInstallerSetup();
        installerProvider($bucket = new FakeBucket);
        $component = installerStorage(bucketForm());
        $marker = fn (string $binding) => json_encode(['format' => StorageMarker::FORMAT, 'binding' => $binding]);

        $bucket->objects['sites/koma/.koma/site.json'] = $marker(str_repeat('c', 32));
        $component->call('testStorage')->assertSet('storageTest.ready', false);

        // The binding is made with the first check and kept for this session.
        $ours = session('koma.installer.bucket_binding');
        expect($ours)->toMatch('/\A[0-9a-f]{32}\z/');
        $bucket->objects['sites/koma/.koma/site.json'] = $marker($ours);
        $component->call('testStorage')
            ->assertSet('storageTest.ready', true)
            ->assertSee('The prefix is this site\'s: its marker names this site.')
            ->call('next')
            ->assertSet('step', 4);
        finishInstaller($component)->call('install')->assertSet('installed', true);

        expect(app(Settings::class)->get(StorageMarker::SETTING))->toBe($ours);
    });

    test('a marker that cannot be written does not undo the install; the first full check writes it', function () {
        installerProvider($bucket = new FakeBucket);
        $bucket->failWrite('sites/koma/.koma/site.json', 'InternalError', 500);
        Log::spy();

        app(InstallerService::class)->install(bucketInstallPayload($binding = str_repeat('e', 32)));

        Log::shouldHaveReceived('warning')->with('Installer could not mark the bucket prefix; the first full storage check will.', Mockery::type('array'))->once();
        expect(app(Settings::class)->has('installed_at'))->toBeTrue()
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBe($binding)
            ->and($bucket->objects)->toBe([]);

        $bucket->writeFailures = [];
        app(SettingsConfigBridge::class)->apply();
        expect(app(MediaStorage::class)->check()->ready)->toBeTrue()
            ->and(json_decode($bucket->objects['sites/koma/.koma/site.json'], true)['binding'])->toBe($binding);
    });

    test('the environment file keeps MEDIA_DISK_DRIVER=local and no bucket value; Docker writes none', function () {
        $root = storage_path('framework/testing/installer-bucket-env-'.str()->uuid());
        File::ensureDirectoryExists($root);
        File::put($root.'/.env.example', "APP_KEY=\nMEDIA_DISK_DRIVER=local\n");
        config([
            'installer.environment_mode' => 'file',
            'installer.write_env_in_tests' => true,
            'installer.environment_path' => $root.'/.env',
            'installer.environment_example_path' => $root.'/.env.example',
            'installer.cached_config_path' => $root.'/config.php',
        ]);
        $service = new class(app(EnvironmentWriter::class)) extends InstallerService
        {
            public function environmentFor(array $data): void
            {
                $this->writeEnvironment($data)?->commit();
            }
        };

        try {
            $service->environmentFor(storageInstallPayload());
            $local = File::get($root.'/.env');
            File::delete($root.'/.env');

            $service->environmentFor(bucketInstallPayload(str_repeat('a', 32)));
            $bucket = File::get($root.'/.env');
            File::delete($root.'/.env');

            expect($bucket)->toBe($local)
                ->and($bucket)->toContain("MEDIA_DISK_DRIVER=local\n")
                ->not->toContain('MEDIA_S3_')
                ->not->toContain(INSTALLER_CANARY);

            config(['installer.environment_mode' => 'process']);
            $service->environmentFor(bucketInstallPayload(str_repeat('a', 32)));
            expect(File::exists($root.'/.env'))->toBeFalse();
        } finally {
            File::deleteDirectory($root);
        }
    });
});

describe('on the S3 test server', function () {
    test('installs onto a bucket, then an upload lands in it and is served from it', function () {
        // Real DNS: the test server's host name is a private network address.
        app()->forgetInstance(BucketAddress::class);
        config(['filesystems.media_allow_http' => 'true']);
        $environment = Buckets::mediaEnvironment();
        grantInstallerSetup();

        $component = installerStorage([
            'media_s3_provider' => 'minio',
            'media_s3_endpoint' => $environment['MEDIA_S3_ENDPOINT'],
            'media_s3_region' => $environment['MEDIA_S3_REGION'],
            'media_s3_bucket' => $environment['MEDIA_S3_BUCKET'],
            'media_s3_prefix' => $environment['MEDIA_S3_PREFIX'],
            'media_s3_access_key_id' => $environment['MEDIA_S3_ACCESS_KEY_ID'],
        ], $environment['MEDIA_S3_SECRET_ACCESS_KEY'])
            ->assertSet('bucket.media_s3_path_style', true)
            ->call('testStorage')
            ->assertSet('storageTest.ready', true)
            ->call('next')
            ->assertSet('step', 4);
        finishInstaller($component)->call('install')->assertSet('installError', null)->assertSet('installed', true);

        $prefix = $environment['MEDIA_S3_PREFIX'];
        $client = Storage::build(Buckets::config())->getClient();
        $list = fn () => array_column($client->listObjectsV2(['Bucket' => $environment['MEDIA_S3_BUCKET'], 'Prefix' => $prefix.'/'])['Contents'] ?? [], 'Key');
        $marker = json_decode((string) $client->getObject(['Bucket' => $environment['MEDIA_S3_BUCKET'], 'Key' => $prefix.'/.koma/site.json'])['Body'], true);
        expect($list())->toBe([$prefix.'/.koma/site.json'])
            ->and($marker['binding'])->toBe(app(Settings::class)->get(StorageMarker::SETTING))
            ->and(app(Settings::class)->get('media_disk'))->toBe('s3');

        app(SettingsConfigBridge::class)->apply();
        expect(app(MediaStorage::class)->check()->ready)->toBeTrue();

        app(SiteBranding::class)->storeLogo(UploadedFile::fake()->image('logo.png', 64, 64));
        $logo = app(SiteBranding::class)->logo();
        $stored = (string) $client->getObject(['Bucket' => $environment['MEDIA_S3_BUCKET'], 'Key' => $prefix.'/'.$logo['path']])['Body'];
        expect($list())->toContain($prefix.'/'.$logo['path'])
            ->and(File::exists(storage_path('app/media/'.$logo['path'])))->toBeFalse();

        $served = $this->get($logo['url'])->assertOk();
        expect($served->streamedContent())->toBe($stored);
    });
})->group('s3');
