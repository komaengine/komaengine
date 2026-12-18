<?php

use App\Engine\Health\Heartbeats;
use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsConfigBridge;
use App\Jobs\MigrateMediaStorage;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Livewire\Admin\SystemHealth;
use App\Media\BucketAddress;
use App\Media\MediaStorage;
use App\Media\Migration\MediaMigrationJournal;
use App\Media\Migration\MediaMigrationRunner;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaMigrator;
use App\Media\Migration\MediaWriteFreeze;
use App\Media\StorageMarker;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\Buckets;
use Tests\Support\FakeBucket;

uses(RefreshDatabase::class);

// Settings → Media & Storage moves a site's media (S10): the migration card
// plans a move with koma:media:migrate's engine, starts it, and queued
// batches (MigrateMediaStorage) copy, pause media changes, verify, and
// switch; the card follows them, resumes, cancels, finishes an
// environment-managed switch, and removes the old copy after a
// confirmation. A FakeBucket answers for the provider; group s3 runs a move
// on the S3 test server through the job on a synchronous queue.

const CARD_CANARY = 'koma-s10-secret-CANARY-51c2e8';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Cache::flush();
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');

    $this->priorStorage = app()->storagePath();
    $this->priorConfig = [
        'filesystems.disks.media' => config('filesystems.disks.media'),
        'filesystems.media_local' => config('filesystems.media_local'),
        'filesystems.media_bucket' => config('filesystems.media_bucket'),
        'filesystems.media_managed_by' => config('filesystems.media_managed_by'),
        'filesystems.media_allow_http' => config('filesystems.media_allow_http'),
        'koma.media_migration' => config('koma.media_migration'),
        'queue.default' => config('queue.default'),
    ];

    // A storage folder of its own, so the journal and lock never touch the real one.
    $this->storageRoot = sys_get_temp_dir().'/koma-media-card-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->storageRoot.'/app/media');
    app()->useStoragePath($this->storageRoot);

    $local = ['driver' => 'local', 'root' => storage_path('app/media'), 'visibility' => 'private', 'throw' => false, 'report' => false];
    config([
        'filesystems.disks.media' => $local,
        'filesystems.media_local' => $local,
        'filesystems.media_managed_by' => MediaStorage::SETTINGS,
        'filesystems.media_allow_http' => null,
        'koma.media_migration.settle_seconds' => 0,
        // The card refuses a synchronous queue, where a move would run inside the request.
        'queue.default' => 'database',
    ]);
    Storage::forgetDisk('media');

    // Every host name looks up as one public address; nothing leaves the test.
    app()->instance(BucketAddress::class, new BucketAddress(fn (string $host) => ['93.184.216.34']));
    $this->bucket = new FakeBucket;
    Storage::extend('s3', fn ($app, array $config) => (new FilesystemManager($app))->createS3Driver($config + ['handler' => $this->bucket->handler()]));
    cardBucketSaved();
});

afterEach(function () {
    app()->useStoragePath($this->priorStorage);
    config($this->priorConfig);
    Storage::forgetDisk('media');
    File::deleteDirectory($this->storageRoot);
});

/** Bucket values saved in Settings, as a save stores them, and applied. */
function cardBucketSaved(array $overrides = [], string $disk = 'local'): void
{
    $values = array_merge([
        'media_s3_provider' => 'generic',
        'media_s3_endpoint' => 'https://storage.example.test',
        'media_s3_region' => 'auto',
        'media_s3_bucket' => 'koma-media',
        'media_s3_prefix' => 'sites/koma',
        'media_s3_path_style' => true,
        'media_s3_access_key_id' => 'koma-s10-access-key',
    ], $overrides);
    $secret = $values['media_s3_secret_access_key'] ?? CARD_CANARY;
    unset($values['media_s3_secret_access_key']);
    app(Settings::class)->setManyWithSecrets($values + ['media_disk' => $disk], ['media_s3_secret_access_key' => $secret]);
    app(SettingsConfigBridge::class)->apply();
}

/**
 * Pages, a cover and thumbnail, and a logo on the media disk, with the rows
 * that name them.
 *
 * @return array<string, string> key => bytes
 */
function cardMedia(int $pages = 6): array
{
    $series = Series::create([
        'title' => 'Card Series', 'author' => 'Author', 'status' => 'ongoing',
        'reading_direction' => 'rtl', 'content_rating' => 'safe',
        'cover_path' => 'covers/5e6f70/cover.webp', 'cover_thumbnail_path' => 'covers/5e6f70/thumbnail.webp',
    ]);
    $chapter = $series->chapters()->create(['number' => 1, 'status' => 'published']);

    $media = [
        'covers/5e6f70/cover.webp' => 'cover-'.random_bytes(64),
        'covers/5e6f70/thumbnail.webp' => 'thumbnail-'.random_bytes(32),
        'branding/logo-'.str_repeat('b', 32).'.png' => 'logo-'.random_bytes(48),
    ];
    for ($number = 1; $number <= $pages; $number++) {
        $key = sprintf('pages/%d/%d/%03d.webp', $series->id, $chapter->id, $number);
        $media[$key] = "page-{$number}-".random_bytes(200 + $number);
        $chapter->pages()->create(['image_path' => $key, 'sort_order' => $number]);
    }
    app(Settings::class)->set('branding_logo', ['path' => 'branding/logo-'.str_repeat('b', 32).'.png', 'width' => 10, 'height' => 10, 'mime' => 'image/png']);

    foreach ($media as $key => $bytes) {
        Storage::disk('media')->put($key, $bytes);
    }
    ksort($media);

    return $media;
}

function card(?User $user = null)
{
    return Livewire::actingAs($user ?? test()->admin)->test(SettingsComponent::class, ['tab' => 'media']);
}

/** @return array<string, string> key => bytes on one side, KomaEngine's .koma/ left out */
function cardFiles(string $kind): array
{
    $disk = Storage::build(config($kind === 'bucket' ? 'filesystems.media_bucket' : 'filesystems.media_local'));
    $files = [];
    foreach ($disk->allFiles() as $key) {
        if (! str_starts_with($key, '.koma/')) {
            $files[$key] = $disk->get($key);
        }
    }
    ksort($files);

    return $files;
}

/** The MigrateMediaStorage jobs queued so far, oldest first. */
function cardJobs(): array
{
    return Queue::pushed(MigrateMediaStorage::class)->values()->all();
}

/** Runs a queued batch as a worker would, on a synchronous queue it carries on itself. */
function cardRun(MigrateMediaStorage $job): void
{
    $job->handle(app(MediaMigrator::class), app(MediaMigrationRunner::class));
}

/** Plans and starts a move from the card; the first batch is left queued. */
function cardStart(): MigrateMediaStorage
{
    card()->call('planMigration')->assertHasNoErrors()->call('startMigration')->assertHasNoErrors();

    return collect(cardJobs())->last(fn (MigrateMediaStorage $job) => $job->action === MigrateMediaStorage::RESUME);
}

/** A migrator that stops or changes things at a chosen point. */
class CardCheckpointMigrator extends MediaMigrator
{
    /** @var (callable(string, ?string): void)|null */
    public $at = null;

    protected function checkpoint(string $phase, ?string $key = null): void
    {
        if ($this->at !== null) {
            ($this->at)($phase, $key);
        }
    }
}

describe('the plan', function () {
    test('names both sides, the files, the bytes, the bucket downloads, an estimate from a sample, and the pause, and moves nothing', function () {
        Queue::fake();
        $media = cardMedia();
        $bytes = array_sum(array_map('strlen', $media));

        card()
            ->assertSee('Plan a move to the bucket')
            ->assertDontSee('Migrate and switch to the bucket…')
            ->call('planMigration')
            ->assertHasNoErrors()
            ->assertSee('Move media to Bucket "koma-media" at https://storage.example.test, region auto, prefix "sites/koma"?')
            ->assertSee('Local disk (storage/app/media)')
            ->assertSee('9 files, '.Illuminate\Support\Number::fileSize($bytes, precision: 1))
            ->assertSee('Each file is read back after the copy and again in the final check.')
            ->assertSee('From a sample of 5 files copied just now.')
            ->assertSee('media changes are paused', false)
            ->assertSee('Once every copy is verified, this site switches to Bucket "koma-media"')
            ->assertSee('The old copy stays on Local disk (storage/app/media) until you remove it.')
            ->assertSee('Checking for a queue worker…')
            ->assertSee('Start the move');

        // The probe and the sample went to .koma/ and were removed; nothing else was written.
        expect($this->bucket->objects)->toBe([])
            ->and(MediaMigrationState::current())->toBeNull()
            ->and(cardFiles('local'))->toBe($media);
        Queue::assertPushed(MigrateMediaStorage::class, fn (MigrateMediaStorage $job) => $job->action === MigrateMediaStorage::PING);
    });

    test('says whether a queue worker answered its ping', function () {
        Queue::fake();
        cardMedia(2);
        $component = card()->call('planMigration');

        $this->travel(30)->seconds();
        $component->call('$refresh')
            ->assertSee('No queue worker has answered. Start the queue worker first:')
            ->assertSee('Start it as your install guide says');

        app(Heartbeats::class)->recordProcessedJob('default');
        $component->call('$refresh')->assertSee('A queue worker answered.')->assertDontSee('No queue worker has answered');
    });

    test('is refused, with the command instead, on a synchronous queue', function () {
        Queue::fake();
        config(['queue.default' => 'sync']);
        cardMedia(2);

        card()->call('planMigration')
            ->assertSee('This site runs queued work inside the web request')
            ->assertSee('php artisan koma:media:migrate --to=bucket')
            ->call('startMigration')
            ->assertHasErrors(['migration']);

        expect(MediaMigrationState::current())->toBeNull()
            ->and($this->bucket->objects)->toBe([]);
        Queue::assertNothingPushed();
    });

    test('refuses a bucket prefix that holds files KomaEngine did not put there, and a bucket that fails its check', function () {
        Queue::fake();
        cardMedia(2);
        $this->bucket->objects['sites/koma/somebody-else.txt'] = 'not ours';

        card()->call('planMigration')
            ->assertHasErrors(['migration'])
            ->assertSee('already holds 1 file')
            ->assertDontSee('Start the move');

        unset($this->bucket->objects['sites/koma/somebody-else.txt']);
        $this->bucket->fail('PutObject', 'SignatureDoesNotMatch', 403);
        card()->call('planMigration')
            ->assertHasErrors(['migration'])
            ->assertSee('The provider rejected the access key.');

        expect(MediaMigrationState::current())->toBeNull();
    });

    test('is offered only for a site with media; without media the switch stays', function () {
        card()->assertDontSee('Plan a move to the bucket')->assertSee('Switch to the bucket');

        cardMedia(1);
        card()->assertSee('Plan a move to the bucket')->assertDontSee("switchStorage('bucket')", false);
    });
});

describe('a move from Settings', function () {
    test('starts with the target marked, runs on the queue, follows its progress, and switches the site', function () {
        Queue::fake();
        $media = cardMedia();

        $job = cardStart();
        $state = MediaMigrationState::current();
        expect($job->migrationId)->toBe($state->id())
            ->and($state->phase())->toBe('copy')
            ->and($state->get('managed_by'))->toBe('settings')
            ->and($this->bucket->objects)->toHaveKey('sites/koma/.koma/site.json')
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse();

        card()
            ->assertSee('Moving media from Local disk (storage/app/media) to Bucket "koma-media"')
            ->assertSee('0 of 9 files copied')
            ->assertSee('Waiting for the queue worker to start the next batch…')
            ->assertSeeHtml('wire:poll.3s')
            ->assertSee('Cancel the move');

        // A worker has started it.
        app(MediaMigrationRunner::class)->beat($job->token, force: true);
        card()->assertSee('Working, a batch at a time on the queue worker.')->assertDontSee('Resume');

        cardRun($job);

        $state = MediaMigrationState::current();
        expect($state->phase())->toBe('completed')
            ->and(app(Settings::class)->get('media_disk'))->toBe('s3')
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse()
            ->and(cardFiles('bucket'))->toBe($media)
            ->and(cardFiles('local'))->toBe($media)
            ->and(Cache::get('illuminate:queue:restart'))->toBeInt();

        card()
            ->assertSee('Last move: 9 files')
            ->assertSee('The old copy stays on Local disk (storage/app/media) until you remove it.')
            ->assertSee('Remove the old copy…')
            ->assertDontSeeHtml('wire:poll.3s');
    });

    test('uses the bucket saved after the queue worker started', function () {
        Queue::fake();
        $media = cardMedia(3);
        $job = cardStart();

        // A worker booted before the bucket was saved knows no bucket.
        config(['filesystems.media_bucket' => MediaStorage::diskConfig(['MEDIA_DISK_DRIVER' => 's3'])]);
        cardRun($job);

        expect(MediaMigrationState::current()->phase())->toBe('completed')
            ->and(cardFiles('bucket'))->toBe($media);
    });

    test('shows where an injected failure stopped it, and resumes copying only the rest', function () {
        Queue::fake();
        $media = cardMedia();
        $job = cardStart();

        $migrator = new CardCheckpointMigrator(...array_map(fn ($class) => app($class), [App\Media\Migration\MediaMigrationSides::class, MediaStorage::class, Settings::class, StorageMarker::class]));
        $copied = 0;
        $migrator->at = function (string $phase, ?string $key) use (&$copied): void {
            if ($phase === 'copy' && $key !== null && ++$copied === 5) {
                throw new RuntimeException('injected failure');
            }
        };
        app()->instance(MediaMigrator::class, $migrator);
        cardRun($job);

        $state = MediaMigrationState::current();
        expect($state->phase())->toBe('copy')
            ->and($state->get('copied'))->toBe(4)
            ->and($state->get('error'))->toBe('unexpected');

        card()
            ->assertSee('4 of 9 files copied')
            ->assertSee('The migration stopped unexpectedly at step copy.')
            ->assertSee('Resume')
            ->assertSee('Cancel the move')
            ->assertDontSeeHtml('wire:poll.3s');

        $migrator->at = null;
        card()->call('resumeMigration')->assertHasNoErrors();
        $resumed = collect(cardJobs())->last();
        expect($resumed->token)->not->toBe($job->token);
        cardRun($resumed);

        $state = MediaMigrationState::current();
        expect($state->phase())->toBe('completed')
            ->and($state->get('copied'))->toBe(count($media))
            ->and($state->get('error'))->toBeNull()
            ->and(cardFiles('bucket'))->toBe($media);

        // A batch of the older chain, handed back late, does nothing.
        cardRun($job);
        expect(MediaMigrationState::current()->phase())->toBe('completed');
    });

    test('says when no progress has been seen for minutes, and offers Resume', function () {
        Queue::fake();
        cardMedia(2);
        $job = cardStart();
        app(MediaMigrationRunner::class)->beat($job->token, force: true);

        $this->travel(MediaMigrationRunner::STALL_AFTER + 30)->seconds();

        card()->assertSee('the queue worker may have stopped. Start it again, then choose Resume.')->assertSee('Resume');
    });

    test('cancels before the switch: at once, or after the batch that holds the lock', function () {
        Queue::fake();
        $media = cardMedia();
        cardStart();

        card()->call('abortMigration')->assertHasNoErrors()->assertSee('Move cancelled. Media stays on Local disk');
        expect(MediaMigrationState::current()->phase())->toBe('aborted')
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse()
            ->and(app(MediaStorage::class)->isLocal())->toBeTrue();
        card()->assertSee('The last move, to Bucket "koma-media"')->assertSee('was cancelled');

        // A batch is running: the abort waits for it.
        $job = cardStart();
        $lock = fopen(MediaMigrationJournal::ensureDirectory().'/.lock', 'c');
        flock($lock, LOCK_EX);
        try {
            card()->call('abortMigration')->assertHasNoErrors()->assertSee('Cancelling: the move stops after the batch it is working on');
            expect(MediaMigrationState::current()->finished())->toBeFalse();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        cardRun($job);
        expect(MediaMigrationState::current()->phase())->toBe('aborted')
            ->and(app(MediaMigrationRunner::class)->abortRequested(MediaMigrationState::current()->id()))->toBeFalse()
            ->and(cardFiles('local'))->toBe($media);
    });

    test('an environment-managed move stops verified with media changes paused, names the change, and finishes after it', function () {
        Queue::fake();
        config([
            'filesystems.media_managed_by' => MediaStorage::ENVIRONMENT,
            'filesystems.media_bucket' => MediaStorage::diskConfig([
                'MEDIA_DISK_DRIVER' => 's3', 'MEDIA_S3_BUCKET' => 'koma-env', 'MEDIA_S3_REGION' => 'auto',
                'MEDIA_S3_ENDPOINT' => 'https://storage.example.test', 'MEDIA_S3_ACCESS_KEY_ID' => 'koma-s10-env-key',
                'MEDIA_S3_SECRET_ACCESS_KEY' => CARD_CANARY, 'MEDIA_S3_PATH_STYLE' => true, 'MEDIA_S3_PREFIX' => 'env/koma',
            ]),
        ]);
        $media = cardMedia();

        card()->call('planMigration')->assertHasNoErrors()
            ->assertSee('you change MEDIA_DISK_DRIVER in the server environment, restart KomaEngine, and choose Finish here.');
        $job = cardStart();
        cardRun($job);

        $state = MediaMigrationState::current();
        expect($state->phase())->toBe('switch')
            ->and($state->get('waiting'))->toBeTrue()
            ->and(app(MediaWriteFreeze::class)->active())->toBeTrue();

        card()
            ->assertSee('Every file is copied to Bucket "koma-env"')
            ->assertSee('KOMA_MEDIA_DISK_DRIVER=s3')
            ->assertSee('3. Choose Finish below, or run php artisan koma:media:migrate --finish.')
            ->assertSee('Finish')
            ->assertSee('Media changes are paused')
            ->assertDontSee('Resume');
        $this->actingAs($this->admin)->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Media changes are paused')
            ->assertSee('while media moves to Bucket &quot;koma-env&quot;', false)
            ->assertSee('Follow the move');

        // Finish before the environment changed: refused, still paused.
        card()->call('finishMigration')->assertHasNoErrors();
        cardRun(collect(cardJobs())->last());
        expect(MediaMigrationState::current()->phase())->toBe('switch');
        card()->assertSee('This site does not use Bucket "koma-env"')->assertSee('Finish');

        // The operator changes MEDIA_DISK_DRIVER and restarts.
        config(['filesystems.disks.media' => config('filesystems.media_bucket')]);
        Storage::forgetDisk('media');
        card()->call('finishMigration');
        cardRun(collect(cardJobs())->last());

        expect(MediaMigrationState::current()->phase())->toBe('completed')
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse()
            ->and(cardFiles('bucket'))->toBe($media);
        $this->get(route('admin.dashboard'))->assertDontSee('Media changes are paused');
    });

    test('removes the old copy only after its confirmation, which names the files and bytes and says it cannot be undone', function () {
        Queue::fake();
        $media = cardMedia();
        cardRun(cardStart());
        $bytes = array_sum(array_map('strlen', $media));

        // Asked for without the confirmation: refused.
        card()->call('confirmPrune')->assertHasErrors(['migration'])->assertSee('Review what would be removed first');
        expect(cardFiles('local'))->toBe($media);
        expect(fn () => card()->set('prunePreview', ['migration' => MediaMigrationState::current()->id(), 'objects' => 9, 'bytes' => 1, 'source' => 'x', 'target' => 'y']))
            ->toThrow(CannotUpdateLockedPropertyException::class);

        card()->call('previewPrune')
            ->assertSee('Remove the old copy?')
            ->assertSeeText('This removes 9 files ('.Illuminate\Support\Number::fileSize($bytes, precision: 1).') from Local disk (storage/app/media).')
            ->assertSee('This cannot be undone.')
            ->call('cancelPrune')
            ->assertDontSee('Remove the old copy?');
        expect(cardFiles('local'))->toBe($media);

        card()->call('previewPrune')->call('confirmPrune')->assertHasNoErrors()
            ->assertSee('Removing the old copy on Local disk (storage/app/media)');
        $prune = collect(cardJobs())->last();
        expect($prune->action)->toBe(MigrateMediaStorage::PRUNE);
        cardRun($prune);

        expect(cardFiles('local'))->toBe([])
            ->and(cardFiles('bucket'))->toBe($media)
            ->and(MediaMigrationState::current()->get('pruned'))->toBe(9);
        card()->assertSee('The old copy was removed (9 files');
    });

    test('runs in time-boxed batches on the database queue, each queueing the next until the move is done', function () {
        config(['koma.media_migration.batch_seconds' => 1]);
        $media = cardMedia(8);
        $migrator = new CardCheckpointMigrator(...array_map(fn ($class) => app($class), [App\Media\Migration\MediaMigrationSides::class, MediaStorage::class, Settings::class, StorageMarker::class]));
        $migrator->at = function (string $phase, ?string $key): void {
            if ($phase === 'copy' && $key !== null) {
                usleep(300_000);
            }
        };
        app()->instance(MediaMigrator::class, $migrator);

        card()->call('planMigration')->call('startMigration')->assertHasNoErrors();

        $batches = 0;
        while (($job = Queue::connection('database')->pop('default')) !== null) {
            $payload = $job->payload();
            $job->fire();
            if (str_contains($payload['displayName'], 'MigrateMediaStorage') && unserialize($payload['data']['command'])->action !== MigrateMediaStorage::PING) {
                $batches++;
            }
            expect($batches)->toBeLessThan(40);
        }

        expect($batches)->toBeGreaterThanOrEqual(3)
            ->and(MediaMigrationState::current()->phase())->toBe('completed')
            ->and(cardFiles('bucket'))->toBe($media);
    });
});

test('only an administrator with manage_settings can plan, start, resume, finish, cancel, or prune a move', function () {
    Queue::fake();
    cardMedia(2);
    $editor = User::factory()->create();
    $editor->assignRole('Editor');

    foreach (['planMigration', 'startMigration', 'resumeMigration', 'finishMigration', 'abortMigration', 'previewPrune', 'confirmPrune', 'cancelMigrationPlan'] as $method) {
        card($editor)->call($method)->assertForbidden();
    }

    expect(MediaMigrationState::current())->toBeNull();
    Queue::assertNothingPushed();
});

test('Health shows a move with its step, what runs it, and how long media changes have been paused', function () {
    Queue::fake();
    cardMedia(2);
    $job = cardStart();
    $state = MediaMigrationState::current();
    $state->set(['phase' => 'delta', 'frozen_at' => time() - 185])->save();
    app(MediaMigrationRunner::class)->beat($job->token, force: true);

    Livewire::actingAs($this->admin)->test(SystemHealth::class)
        ->assertSee('Media move')
        ->assertSee('Copying the last changes')
        ->assertSee('Running')
        ->assertSee('Media changes have been paused for 3 minutes')
        ->assertSee('Follow it under Settings → Media &amp; Storage', false);
});

test('the card and the job carry no bucket secret', function () {
    Queue::fake();
    cardMedia(2);
    $component = card()->call('planMigration');
    $snapshot = json_encode($component->snapshot);
    $html = $component->html();
    $job = cardStart();

    expect($snapshot)->not->toContain(CARD_CANARY)
        ->and($html)->not->toContain(CARD_CANARY)
        ->and(serialize($job))->not->toContain(CARD_CANARY)
        ->and(json_encode(MediaMigrationState::current()->toArray()))->not->toContain(CARD_CANARY)
        ->and(json_encode(app(MediaMigrationRunner::class)->status()))->not->toContain(CARD_CANARY);
});

/** The S3 test server's bucket saved in Settings, with real DNS and the real SDK. */
function cardServerBucket(): void
{
    // The test server's host name is a private network address.
    app()->forgetInstance(BucketAddress::class);
    Storage::extend('s3', fn ($app, array $config) => (new FilesystemManager($app))->createS3Driver($config));
    config(['filesystems.media_allow_http' => 'true']);
    $environment = Buckets::mediaEnvironment();
    cardBucketSaved([
        'media_s3_provider' => 'minio',
        'media_s3_endpoint' => $environment['MEDIA_S3_ENDPOINT'],
        'media_s3_region' => $environment['MEDIA_S3_REGION'],
        'media_s3_bucket' => $environment['MEDIA_S3_BUCKET'],
        'media_s3_prefix' => $environment['MEDIA_S3_PREFIX'],
        'media_s3_access_key_id' => $environment['MEDIA_S3_ACCESS_KEY_ID'],
        'media_s3_secret_access_key' => $environment['MEDIA_S3_SECRET_ACCESS_KEY'],
    ]);
}

/** @return array<string, string> cardMedia() and one larger page */
function cardServerMedia(): array
{
    $media = cardMedia(12);
    $media['pages/large/001.webp'] = random_bytes(3 * 1024 * 1024);
    Storage::disk('media')->put('pages/large/001.webp', $media['pages/large/001.webp']);
    ksort($media);

    return $media;
}

describe('on the S3 test server', function () {
    test('moves media into the bucket through the queued job on a synchronous queue, then removes the old copy', function () {
        cardServerBucket();
        $media = cardServerMedia();

        // The plan's estimate copies a real sample to the server and removes it.
        card()->call('planMigration')->assertHasNoErrors()->assertSee('From a sample of')->call('startMigration')->assertHasNoErrors();
        $state = MediaMigrationState::current();
        expect($state->phase())->toBe('copy');

        config(['queue.default' => 'sync']);
        app(MediaMigrationRunner::class)->dispatch(MigrateMediaStorage::RESUME, $state->id());

        expect(MediaMigrationState::current()->phase())->toBe('completed')
            ->and(app(Settings::class)->get('media_disk'))->toBe('s3')
            ->and(app(MediaStorage::class)->check()->ready)->toBeTrue()
            ->and(cardFiles('bucket'))->toBe($media)
            ->and(Storage::build(config('filesystems.media_bucket'))->allFiles('.koma'))->toBe([StorageMarker::PATH]);

        app(MediaMigrationRunner::class)->dispatch(MigrateMediaStorage::PRUNE, $state->id());
        expect(cardFiles('local'))->toBe([])
            ->and(MediaMigrationState::current()->get('pruned'))->toBe(count($media));
    });

    test('moves media into the bucket on the database queue, run by a queue worker process', function () {
        // The worker is another PHP process, as in production: it shares this
        // test's database file, cache folder, and storage folder.
        $database = $this->storageRoot.'/worker.sqlite';
        touch($database);
        foreach (['framework/cache/data', 'framework/views', 'logs'] as $folder) {
            File::ensureDirectoryExists($this->storageRoot.'/'.$folder);
        }
        config([
            'database.connections.worker' => ['database' => $database] + config('database.connections.sqlite'),
            'cache.default' => 'file',
            'cache.stores.file.path' => $this->storageRoot.'/framework/cache/data',
            'cache.stores.file.lock_path' => $this->storageRoot.'/framework/cache/data',
        ]);
        $priorConnection = DB::getDefaultConnection();
        DB::setDefaultConnection('worker');

        try {
            Artisan::call('migrate', ['--database' => 'worker', '--force' => true]);
            $this->seed(RolePermissionSeeder::class);
            $admin = User::factory()->create();
            $admin->assignRole('Administrator');
            app(Settings::class)->set('installed_at', now()->toIso8601String());
            cardServerBucket();
            $media = cardServerMedia();

            card($admin)->call('planMigration')->assertHasNoErrors()->call('startMigration')->assertHasNoErrors();
            expect(DB::table('jobs')->count())->toBe(2);

            $worker = Process::path(base_path())->timeout(300)->env([
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $database,
                'CACHE_STORE' => 'file',
                'QUEUE_CONNECTION' => 'database',
                'LARAVEL_STORAGE_PATH' => $this->storageRoot,
                'MEDIA_DISK_DRIVER' => 'local',
                'MEDIA_S3_ALLOW_HTTP' => 'true',
            ])->run([PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue=default', '--stop-when-empty', '--tries=3', '--timeout=600']);

            expect($worker->exitCode())->toBe(0, $worker->errorOutput().$worker->output())
                ->and($worker->output())->toContain('MigrateMediaStorage')
                ->and($worker->output())->not->toContain('FAIL')
                ->and(DB::table('jobs')->count())->toBe(0)
                ->and(DB::table('failed_jobs')->count())->toBe(0)
                ->and(MediaMigrationState::current()->phase())->toBe('completed')
                ->and(app(Settings::class)->get('media_disk'))->toBe('s3')
                ->and(app(MediaWriteFreeze::class)->active())->toBeFalse()
                ->and(cardFiles('bucket'))->toBe($media)
                ->and(cardFiles('local'))->toBe($media);

            card($admin)->assertSee('Last move: '.count($media).' files')->assertSee('Remove the old copy…');
        } finally {
            DB::setDefaultConnection($priorConnection);
        }
    });
})->group('s3');
