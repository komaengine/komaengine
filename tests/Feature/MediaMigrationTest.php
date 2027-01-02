<?php

use App\Engine\Health\ReadinessChecks;
use App\Engine\Settings\Settings;
use App\Jobs\ImportSeriesArchive;
use App\Livewire\Admin\Series\Edit as SeriesEdit;
use App\Livewire\Admin\Settings as SettingsScreen;
use App\Livewire\Admin\Uploader;
use App\Media\MediaStorage;
use App\Media\Migration\MediaMigrationJournal;
use App\Media\Migration\MediaMigrationSides;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaMigrator;
use App\Media\Migration\MediaWriteFreeze;
use App\Media\Migration\MediaWritesFrozen;
use App\Media\SeriesCoverService;
use App\Media\StorageMarker;
use App\Models\ApiToken;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\SeriesArchiveImport;
use App\Models\User;
use App\Recovery\SiteBackupCreator;
use App\Recovery\SiteBackupException;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\Buckets;
use Tests\Support\FakeBucket;

// koma:media:migrate (O7): every media object copied to the other storage and
// read back, media writes paused for the last pass, every copy hashed again,
// and only then the switch; the old copy stays until --prune-source. A
// FakeBucket stands in for the provider where a run must be stopped or a copy
// tampered with; group s3 moves media both ways on the S3 test server.

uses(RefreshDatabase::class);

const MIGRATION_ACCESS_KEY = 'koma-migration-test-access-key';

const MIGRATION_SECRET = 'koma-migration-test-secret-value';

beforeEach(function () {
    $this->priorStorage = app()->storagePath();
    $this->priorMigrationConfig = [
        'filesystems.disks.media' => config('filesystems.disks.media'),
        'filesystems.media_local' => config('filesystems.media_local'),
        'filesystems.media_bucket' => config('filesystems.media_bucket'),
        'filesystems.media_managed_by' => config('filesystems.media_managed_by'),
        'koma.media_migration.settle_seconds' => config('koma.media_migration.settle_seconds'),
    ];

    // A storage folder of its own, so the journal and lock never touch the real one.
    $this->storageRoot = sys_get_temp_dir().'/koma-media-migration-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->storageRoot.'/app/media');
    app()->useStoragePath($this->storageRoot);

    // The environment chooses storage unless a test hands it to Settings.
    $local = migrationLocalDisk();
    config([
        'filesystems.disks.media' => $local,
        'filesystems.media_local' => $local,
        'filesystems.media_managed_by' => MediaStorage::ENVIRONMENT,
        'koma.media_migration.settle_seconds' => 0,
    ]);
    Storage::forgetDisk('media');

    $this->bucket = new FakeBucket;
    config(['filesystems.media_bucket' => MediaStorage::diskConfig(migrationBucketEnvironment()) + ['handler' => $this->bucket->handler()]]);
});

afterEach(function () {
    app()->useStoragePath($this->priorStorage);
    config($this->priorMigrationConfig);
    Storage::forgetDisk('media');
    File::deleteDirectory($this->storageRoot);
});

/** @return array<string, mixed> */
function migrationLocalDisk(): array
{
    return ['driver' => 'local', 'root' => storage_path('app/media'), 'visibility' => 'private', 'throw' => false, 'report' => false];
}

/**
 * MEDIA_S3_* for a provider that only exists in tests.
 *
 * @return array<string, mixed>
 */
function migrationBucketEnvironment(): array
{
    return [
        'MEDIA_DISK_DRIVER' => 's3',
        'MEDIA_S3_BUCKET' => 'koma-media',
        'MEDIA_S3_REGION' => 'auto',
        'MEDIA_S3_ENDPOINT' => 'https://storage.example.test',
        'MEDIA_S3_ACCESS_KEY_ID' => MIGRATION_ACCESS_KEY,
        'MEDIA_S3_SECRET_ACCESS_KEY' => MIGRATION_SECRET,
        'MEDIA_S3_PATH_STYLE' => true,
        'MEDIA_S3_PREFIX' => 'sites/migration',
    ];
}

/** Makes the media disk the bucket or the local folder, as changing MEDIA_DISK_DRIVER and restarting does. */
function switchMigrationMedia(string $kind): void
{
    config(['filesystems.disks.media' => config($kind === 'bucket' ? 'filesystems.media_bucket' : 'filesystems.media_local')]);
    Storage::forgetDisk('media');
}

/**
 * A site's media on the media disk: pages, a cover and its thumbnail, a
 * logo, and a plugin's file, with the rows that name them.
 *
 * @return array<string, string> key => bytes
 */
function seedMigrationMedia(int $pages = 6): array
{
    $series = Series::create([
        'title' => 'Migration Series', 'author' => 'Author', 'status' => 'ongoing',
        'reading_direction' => 'rtl', 'content_rating' => 'safe',
        'cover_path' => 'covers/0a1b2c/cover.webp', 'cover_thumbnail_path' => 'covers/0a1b2c/thumbnail.webp',
    ]);
    $chapter = $series->chapters()->create(['number' => 1, 'status' => 'published']);

    $media = [
        'covers/0a1b2c/cover.webp' => 'cover-'.random_bytes(64),
        'covers/0a1b2c/thumbnail.webp' => 'thumbnail-'.random_bytes(32),
        'branding/logo-'.str_repeat('a', 32).'.png' => 'logo-'.random_bytes(48),
        'plugins/hello-koma/note.txt' => 'a plugin file',
    ];
    for ($number = 1; $number <= $pages; $number++) {
        $key = sprintf('pages/%d/%d/%03d.webp', $series->id, $chapter->id, $number);
        $media[$key] = "page-{$number}-".random_bytes(100 + $number);
        $page = $chapter->pages()->create(['image_path' => $key, 'sort_order' => $number]);
    }
    // The last page carries a watermark, so it has two files.
    $marked = dirname($key).'/marked/'.basename($key, '.webp').'-abcdefghijkl.webp';
    $media[$marked] = 'marked-'.random_bytes(90);
    $page->forceFill(['image_path' => $marked, 'clean_path' => $key, 'clean_size' => strlen($media[$key]), 'mark' => str_repeat('0', 16)])->save();
    app(Settings::class)->set('branding_logo', ['path' => 'branding/logo-'.str_repeat('a', 32).'.png', 'width' => 10, 'height' => 10, 'mime' => 'image/png']);

    foreach ($media as $key => $bytes) {
        Storage::disk('media')->put($key, $bytes);
    }

    return $media;
}

/** @return array{0: int, 1: array<string, mixed>} */
function migrateMedia(array $options): array
{
    $status = Artisan::call('koma:media:migrate', $options + ['--json' => true]);

    return [$status, json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)];
}

/** @return array<string, string> key => SHA-256, KomaEngine's own .koma/ left out */
function migrationHashes(string $kind): array
{
    $disk = Storage::build(config($kind === 'bucket' ? 'filesystems.media_bucket' : 'filesystems.media_local'));
    $hashes = [];
    foreach ($disk->allFiles() as $key) {
        if (! str_starts_with($key, '.koma/')) {
            $hashes[$key] = hash('sha256', $disk->get($key));
        }
    }
    ksort($hashes);

    return $hashes;
}

/** @param  array<string, string>  $media */
function expectedHashes(array $media): array
{
    $hashes = array_map(fn (string $bytes) => hash('sha256', $bytes), $media);
    ksort($hashes);

    return $hashes;
}

/** A frozen migration, as one holding the freeze in its delta pass leaves it. */
function holdMediaFreeze(): MediaMigrationState
{
    $state = MediaMigrationState::begin([
        'direction' => 'bucket', 'managed_by' => 'environment',
        'source' => ['driver' => 'local'], 'target' => MediaStorage::describeBucket(config('filesystems.media_bucket')),
    ])->set(['phase' => 'delta', 'frozen_at' => time() - 125]);
    $state->save();

    return $state;
}

/** A migrator that stops or changes things at a chosen point. */
class CheckpointMigrator extends MediaMigrator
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

describe('local to bucket', function () {
    test('copies and verifies everything, waits for the environment switch, then finishes and prunes on request', function () {
        $media = seedMigrationMedia();

        [$status, $result] = migrateMedia(['--to' => 'bucket']);

        $state = MediaMigrationState::current();
        $marker = json_decode($this->bucket->objects['sites/migration/.koma/site.json'], true);
        expect($status)->toBe(0)
            ->and($result['result'])->toBe('waiting_for_switch')
            ->and($result['next'][0])->toContain('MEDIA_DISK_DRIVER=s3')
            ->and($state->phase())->toBe('switch')
            ->and($state->get('waiting'))->toBeTrue()
            ->and($state->get('objects'))->toBe(count($media))
            ->and($state->get('references'))->toBe(10)
            ->and($state->get('missing_references'))->toBe(0)
            ->and(app(MediaWriteFreeze::class)->active())->toBeTrue()
            ->and(migrationHashes('bucket'))->toBe(expectedHashes($media))
            // The site names the bucket's binding before it starts on the bucket.
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBe($marker['binding'])
            ->and(app(MediaStorage::class)->isLocal())->toBeTrue();

        // --finish before the switch changes nothing.
        [$status, $result] = migrateMedia(['--finish' => true]);
        expect($status)->toBe(1)
            ->and($result['code'])->toBe('not_switched')
            ->and(app(MediaWriteFreeze::class)->active())->toBeTrue();

        // Nothing is pruned before the switch has finished.
        [$status, $result] = migrateMedia(['--prune-source' => true]);
        expect($status)->toBe(1)->and($result['code'])->toBe('not_switched');

        Cache::forget('illuminate:queue:restart');
        switchMigrationMedia('bucket');
        [$status, $result] = migrateMedia(['--finish' => true]);

        expect($status)->toBe(0)
            ->and($result['result'])->toBe('completed')
            ->and(MediaMigrationState::current()->phase())->toBe('completed')
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse()
            ->and(Cache::get('illuminate:queue:restart'))->toBeInt()
            ->and(app(MediaStorage::class)->check()->ready)->toBeTrue()
            ->and(Storage::disk('media')->get('covers/0a1b2c/cover.webp'))->toBe($media['covers/0a1b2c/cover.webp'])
            // The old copy stays until it is pruned.
            ->and(migrationHashes('local'))->toBe(expectedHashes($media));

        [$status, $result] = migrateMedia(['--prune-source' => true]);
        expect($status)->toBe(0)
            ->and($result['result'])->toBe('prune_preview')
            ->and($result['prune']['objects'])->toBe(count($media))
            ->and($result['prune']['removed'])->toBe(0)
            ->and(migrationHashes('local'))->toBe(expectedHashes($media));

        [$status, $result] = migrateMedia(['--prune-source' => true, '--confirm-prune' => true]);
        expect($status)->toBe(0)
            ->and($result['result'])->toBe('pruned')
            ->and($result['prune']['removed'])->toBe(count($media))
            ->and(migrationHashes('local'))->toBe([])
            ->and(is_dir(storage_path('app/media')))->toBeTrue()
            ->and(migrationHashes('bucket'))->toBe(expectedHashes($media))
            ->and(MediaMigrationState::current()->get('pruned'))->toBe(count($media));
    });

    test('a file deleted since the move does not stop the old copy from being pruned', function () {
        $media = seedMigrationMedia();
        migrateMedia(['--to' => 'bucket']);
        switchMigrationMedia('bucket');
        migrateMedia(['--finish' => true]);
        Storage::disk('media')->delete('covers/0a1b2c/cover.webp');

        [$status, $result] = migrateMedia(['--prune-source' => true, '--confirm-prune' => true]);
        expect($status)->toBe(0)
            ->and($result['prune']['removed'])->toBe(count($media) - 1)
            ->and($result['prune']['skipped'])->toBe(['covers/0a1b2c/cover.webp'])
            ->and(array_keys(migrationHashes('local')))->toBe(['covers/0a1b2c/cover.webp']);
    });

    test('prints the switch steps and the abort path for an operator', function () {
        seedMigrationMedia(2);

        $status = Artisan::call('koma:media:migrate', ['--to' => 'bucket']);
        $output = Artisan::output();

        expect($status)->toBe(0)
            ->and($output)->toContain('Every file is copied to')
            ->and($output)->toContain('MEDIA_DISK_DRIVER=s3')
            ->and($output)->toContain('KOMA_MEDIA_DISK_DRIVER=s3')
            ->and($output)->toContain('php artisan koma:media:migrate --finish')
            ->and($output)->toContain('php artisan koma:media:migrate --abort');
    });

    test('a dry run reports what would move and writes nothing', function () {
        $media = seedMigrationMedia();
        $bytes = array_sum(array_map('strlen', $media));

        [$status, $result] = migrateMedia(['--to' => 'bucket', '--dry-run' => true]);

        expect($status)->toBe(0)
            ->and($result['result'])->toBe('dry_run')
            ->and($result['plan']['objects'])->toBe(count($media))
            ->and($result['plan']['bytes'])->toBe($bytes)
            ->and($result['plan']['bucket_download_bytes'])->toBe(2 * $bytes)
            ->and($result['plan']['target_state'])->toBe('empty')
            ->and($result['plan']['references'])->toBe(10)
            ->and(MediaMigrationState::current())->toBeNull()
            ->and($this->bucket->objects)->toBe([])
            ->and(array_values(array_unique($this->bucket->operations)))->toBe(['ListObjectsV2', 'GetObject'])
            ->and(is_dir(MediaMigrationJournal::directory()))->toBeFalse();
    });

    test('a run that fails at object k resumes and copies only the rest', function () {
        $media = seedMigrationMedia(8);
        $migrator = app(CheckpointMigrator::class);
        $copied = 0;
        $migrator->at = function (string $phase, ?string $key) use (&$copied): void {
            if ($phase === 'copy' && $key !== null && ++$copied === 5) {
                throw new RuntimeException('injected failure');
            }
        };

        expect(fn () => $migrator->start('bucket'))->toThrow(fn (App\Media\Migration\MediaMigrationFailed $e) => expect($e->problem)->toBe('unexpected'));

        $state = MediaMigrationState::current();
        $journal = MediaMigrationJournal::for($state->id());
        expect($state->phase())->toBe('copy')
            ->and($state->get('error'))->toBe('unexpected')
            ->and($state->frozenAt())->toBeNull()
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse()
            ->and($journal->load())->toHaveCount(4)
            ->and(substr(sprintf('%o', fileperms($journal->path())), -4))->toBe('0600')
            ->and(substr(sprintf('%o', fileperms(MediaMigrationJournal::directory())), -4))->toBe('0700');

        $puts = count(array_keys($this->bucket->operations, 'PutObject', true));
        [$status, $result] = migrateMedia(['--resume' => true]);

        expect($status)->toBe(0)
            ->and($result['result'])->toBe('waiting_for_switch')
            ->and($result['migration']['error'])->toBeNull()
            // The marker is already there; only the objects not yet copied are written.
            ->and(count(array_keys($this->bucket->operations, 'PutObject', true)) - $puts)->toBe(count($media) - 4)
            ->and(migrationHashes('bucket'))->toBe(expectedHashes($media));
    });

    test('a tampered target copy fails verify, nothing switches, and a resumed run copies it again', function () {
        $media = seedMigrationMedia();
        $migrator = app(CheckpointMigrator::class);
        $migrator->at = function (string $phase, ?string $key): void {
            // The same size, so only the hash can tell.
            if ($phase === 'verify' && $key === null) {
                $object = &$this->bucket->objects['sites/migration/covers/0a1b2c/cover.webp'];
                $object = str_repeat('x', strlen($object));
            }
        };

        expect(fn () => $migrator->start('bucket'))->toThrow(
            fn (App\Media\Migration\MediaMigrationFailed $e) => expect($e->problem)->toBe('verify_mismatch')
                ->and($e->getMessage())->toContain('covers/0a1b2c/cover.webp'),
        );

        $state = MediaMigrationState::current();
        expect($state->phase())->toBe('delta')
            ->and($state->get('error'))->toBe('verify_mismatch')
            ->and(app(MediaWriteFreeze::class)->active())->toBeTrue()
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBeNull()
            ->and(app(MediaStorage::class)->isLocal())->toBeTrue();

        [$status, $result] = migrateMedia(['--resume' => true]);
        expect($status)->toBe(0)
            ->and($result['result'])->toBe('waiting_for_switch')
            ->and(migrationHashes('bucket'))->toBe(expectedHashes($media));
    });

    test('verify fails on a missing target object or one with the wrong size', function (Closure $damage) {
        seedMigrationMedia(3);
        $migrator = app(CheckpointMigrator::class);
        $migrator->at = function (string $phase, ?string $key) use ($damage): void {
            if ($phase === 'verify' && $key === null) {
                $damage($this->bucket);
            }
        };

        expect(fn () => $migrator->start('bucket'))->toThrow(fn (App\Media\Migration\MediaMigrationFailed $e) => expect($e->problem)->toBe('verify_mismatch'));
        expect(MediaMigrationState::current()->phase())->toBe('delta');
    })->with([
        'missing' => [function (FakeBucket $bucket) {
            unset($bucket->objects['sites/migration/plugins/hello-koma/note.txt']);
        }],
        'extra' => [function (FakeBucket $bucket) {
            $bucket->objects['sites/migration/pages/stray.webp'] = 'stray';
        }],
        'resized' => [function (FakeBucket $bucket) {
            $bucket->objects['sites/migration/plugins/hello-koma/note.txt'] .= '!';
        }],
    ]);

    test('a file added before the freeze and one deleted are carried over by delta', function () {
        $media = seedMigrationMedia();
        $migrator = app(CheckpointMigrator::class);
        $migrator->at = function (string $phase, ?string $key): void {
            if ($phase === 'freeze') {
                Storage::disk('media')->put('pages/late/001.webp', 'added after the copy pass');
                Storage::disk('media')->delete('plugins/hello-koma/note.txt');
            }
        };

        $state = $migrator->start('bucket');

        unset($media['plugins/hello-koma/note.txt']);
        $media['pages/late/001.webp'] = 'added after the copy pass';
        expect($state->phase())->toBe('switch')
            ->and($state->get('objects'))->toBe(count($media))
            ->and($state->get('removed'))->toBe(1)
            ->and(migrationHashes('bucket'))->toBe(expectedHashes($media));
    });

    test('a source that keeps changing under the freeze stops the run with media changes still paused', function () {
        seedMigrationMedia(2);
        $migrator = app(CheckpointMigrator::class);
        $migrator->at = function (string $phase, ?string $key): void {
            if ($phase === 'verify' && $key === null) {
                Storage::disk('media')->put('pages/racing/'.bin2hex(random_bytes(4)).'.webp', 'written past the freeze');
            }
        };

        expect(fn () => $migrator->start('bucket'))->toThrow(fn (App\Media\Migration\MediaMigrationFailed $e) => expect($e->problem)->toBe('source_changing'));
        expect(app(MediaWriteFreeze::class)->active())->toBeTrue();
    });

    test('--abort before the switch opens media changes again and keeps the local disk', function () {
        $media = seedMigrationMedia(3);
        $migrator = app(CheckpointMigrator::class);
        $migrator->at = function (string $phase, ?string $key): void {
            if ($phase === 'verify' && $key === null) {
                $this->bucket->objects['sites/migration/covers/0a1b2c/cover.webp'] = 'tampered';
            }
        };
        rescue(fn () => $migrator->start('bucket'), report: false);
        expect(app(MediaWriteFreeze::class)->active())->toBeTrue();

        [$status, $result] = migrateMedia(['--abort' => true]);

        expect($status)->toBe(0)
            ->and($result['result'])->toBe('aborted')
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse()
            ->and(app(MediaStorage::class)->isLocal())->toBeTrue()
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBeNull()
            ->and(migrationHashes('local'))->toBe(expectedHashes($media));

        // Writes work again, and a new migration reuses the prefix it marked.
        app(MediaWriteFreeze::class)->assertWritable();
        [$status, $result] = migrateMedia(['--to' => 'bucket', '--dry-run' => true]);
        expect($status)->toBe(0)->and($result['plan']['target_state'])->toBe('reused');

        [$status, $result] = migrateMedia(['--to' => 'bucket']);
        expect($status)->toBe(0)
            ->and($result['result'])->toBe('waiting_for_switch')
            ->and(migrationHashes('bucket'))->toBe(expectedHashes($media));
    });

    test('--abort is refused once the site uses the target, and --resume converges with --finish', function () {
        seedMigrationMedia(2);
        migrateMedia(['--to' => 'bucket']);
        switchMigrationMedia('bucket');

        [$status, $result] = migrateMedia(['--abort' => true]);
        expect($status)->toBe(1)
            ->and($result['code'])->toBe('already_switched')
            ->and(app(MediaWriteFreeze::class)->active())->toBeTrue();

        [$status, $result] = migrateMedia(['--resume' => true]);
        expect($status)->toBe(0)->and($result['result'])->toBe('completed');
    });

    test('an archive import that is running keeps media changes open until it ends', function () {
        $media = seedMigrationMedia(2);
        $admin = User::factory()->create();
        $import = SeriesArchiveImport::query()->create([
            'user_id' => $admin->id, 'source_name' => 'running.zip', 'status' => SeriesArchiveImport::STATUS_IMPORTING,
        ]);

        [$status, $result] = migrateMedia(['--to' => 'bucket']);

        expect($status)->toBe(1)
            ->and($result['code'])->toBe('import_running')
            ->and($result['migration']['phase'])->toBe('freeze')
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse();

        $import->forceFill(['status' => SeriesArchiveImport::STATUS_COMPLETED])->save();
        [$status, $result] = migrateMedia(['--resume' => true]);
        expect($status)->toBe(0)
            ->and($result['result'])->toBe('waiting_for_switch')
            ->and(migrationHashes('bucket'))->toBe(expectedHashes($media));
    });

    test('a settings-managed site moves into the bucket saved in Settings, switches in one step, and finishes in one run', function () {
        // The bucket comes from the settings table, as SettingsConfigBridge
        // builds it at boot; only the FakeBucket handler is added.
        $values = [];
        foreach (MediaStorage::SETTING_KEYS as $key => $name) {
            $values[$key] = migrationBucketEnvironment()[$name] ?? null;
        }
        unset($values[MediaStorage::SECRET_SETTING]);
        app(Settings::class)->setManyWithSecrets($values + ['media_disk' => 'local'], [MediaStorage::SECRET_SETTING => MIGRATION_SECRET]);
        config(['filesystems.media_managed_by' => MediaStorage::SETTINGS, 'filesystems.media_bucket' => null]);
        app(App\Engine\Settings\SettingsConfigBridge::class)->apply();
        $saved = config('filesystems.media_bucket');
        config(['filesystems.media_bucket' => $saved + ['handler' => $this->bucket->handler()]]);
        $media = seedMigrationMedia(3);

        expect(app(MediaMigrationSides::class)->managedBy())->toBe(MediaMigrationSides::SETTINGS)
            ->and(MediaStorage::describeBucket($saved))->toBe(MediaStorage::describeBucket(MediaStorage::diskConfig(migrationBucketEnvironment())));

        [$status, $result] = migrateMedia(['--to' => 'bucket']);

        $marker = json_decode($this->bucket->objects['sites/migration/.koma/site.json'], true);
        expect($status)->toBe(0)
            ->and($result['result'])->toBe('completed')
            ->and(app(Settings::class)->get('media_disk'))->toBe('s3')
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBe($marker['binding'])
            ->and(app(MediaStorage::class)->isLocal())->toBeFalse()
            ->and(Storage::disk('media')->get('covers/0a1b2c/cover.webp'))->toBe($media['covers/0a1b2c/cover.webp'])
            ->and(app(MediaWriteFreeze::class)->active())->toBeFalse()
            ->and(MediaMigrationState::current()->get('switched_at'))->toBeInt();

        // The next process builds its media disk from Settings: the bucket.
        app(App\Engine\Settings\SettingsConfigBridge::class)->apply();
        expect(config('filesystems.disks.media'))->toBe($saved);
    });
});

describe('bucket to local', function () {
    test('copies into the local folder with the media protections, then finishes and prunes the bucket', function () {
        switchMigrationMedia('bucket');
        app(MediaStorage::class)->check();
        $binding = app(Settings::class)->get(StorageMarker::SETTING);
        $media = seedMigrationMedia();

        [$status, $result] = migrateMedia(['--to' => 'local', '--dry-run' => true]);
        $bytes = array_sum(array_map('strlen', $media));
        expect($status)->toBe(0)
            ->and($result['plan']['bucket_download_bytes'])->toBe($bytes);

        [$status, $result] = migrateMedia(['--to' => 'local']);
        expect($status)->toBe(0)
            ->and($result['result'])->toBe('waiting_for_switch')
            ->and($result['next'][0])->toContain('MEDIA_DISK_DRIVER=local')
            ->and(migrationHashes('local'))->toBe(expectedHashes($media));

        $root = storage_path('app/media');
        $files = File::allFiles($root, true);
        expect($files)->toHaveCount(count($media));
        foreach ($files as $file) {
            expect(substr(sprintf('%o', $file->getPerms()), -4))->toBe('0600')
                ->and($file->getFilename())->not->toStartWith('.koma-migrate-');
        }
        foreach (File::directories($root.'/pages') as $directory) {
            expect(substr(sprintf('%o', fileperms($directory)), -4))->toBe('0700');
        }

        switchMigrationMedia('local');
        [$status, $result] = migrateMedia(['--finish' => true]);
        expect($status)->toBe(0)->and($result['result'])->toBe('completed')
            ->and(app(Settings::class)->get(StorageMarker::SETTING))->toBe($binding);

        [$status, $result] = migrateMedia(['--prune-source' => true, '--confirm-prune' => true]);
        expect($status)->toBe(0)
            ->and($result['prune']['removed'])->toBe(count($media))
            ->and(array_keys($this->bucket->objects))->toBe(['sites/migration/.koma/site.json'])
            ->and(in_array('DeleteObjects', $this->bucket->operations, true))->toBeTrue()
            ->and(migrationHashes('local'))->toBe(expectedHashes($media));

        // Back to the bucket: the prefix is this site's, so it is reused.
        [$status, $result] = migrateMedia(['--to' => 'bucket']);
        expect($status)->toBe(0)->and($result['result'])->toBe('waiting_for_switch');
    });

    test('a local folder that already holds files is refused unless a migration left them', function () {
        switchMigrationMedia('bucket');
        app(MediaStorage::class)->check();
        seedMigrationMedia(2);
        File::ensureDirectoryExists(storage_path('app/media/pages'));
        File::put(storage_path('app/media/pages/old.webp'), 'old');

        [$status, $result] = migrateMedia(['--to' => 'local']);

        expect($status)->toBe(1)
            ->and($result['code'])->toBe('target_not_empty')
            ->and(MediaMigrationState::current())->toBeNull();
    });
});

describe('refusals', function () {
    test('a bucket prefix with files of its own or another site\'s marker is refused and nothing is written', function (Closure $occupy, string $code) {
        seedMigrationMedia(2);
        $occupy($this->bucket);
        $before = $this->bucket->objects;

        [$status, $result] = migrateMedia(['--to' => 'bucket']);

        expect($status)->toBe(1)
            ->and($result['code'])->toBe($code)
            ->and(MediaMigrationState::current())->toBeNull()
            ->and($this->bucket->objects)->toBe($before);
    })->with([
        'foreign files' => [fn (FakeBucket $bucket) => $bucket->objects['sites/migration/pages/theirs.webp'] = 'x', 'target_not_empty'],
        'foreign marker' => [fn (FakeBucket $bucket) => $bucket->objects['sites/migration/.koma/site.json'] = json_encode(
            ['format' => StorageMarker::FORMAT, 'binding' => StorageMarker::newBinding(), 'created_at' => now()->toIso8601String()],
        ), 'foreign_marker'],
    ]);

    test('names that are not plain relative paths and symbolic links stop the plan', function (Closure $plant, string $code) {
        seedMigrationMedia(1);
        $plant(storage_path('app/media'));

        [$status, $result] = migrateMedia(['--to' => 'bucket']);

        expect($status)->toBe(1)
            ->and($result['code'])->toBe($code)
            ->and(MediaMigrationState::current())->toBeNull()
            ->and($this->bucket->objects)->toBe([]);
    })->with([
        'unsafe name' => [fn (string $root) => File::put($root.'/pages/bad name.webp', 'x'), 'unsafe_key'],
        'symlink' => [function (string $root) {
            File::put(storage_path('outside.txt'), 'outside the media folder');
            symlink(storage_path('outside.txt'), $root.'/pages/linked.webp');
        }, 'local_unsafe'],
    ]);

    test('one migration at a time, never to the storage in use, and options that make sense', function () {
        seedMigrationMedia(1);

        [$status, $result] = migrateMedia(['--to' => 'local']);
        expect($status)->toBe(1)->and($result['code'])->toBe('same_storage');

        expect(migrateMedia(['--to' => 'elsewhere'])[0])->toBe(2)
            ->and(migrateMedia([])[0])->toBe(2)
            ->and(migrateMedia(['--resume' => true, '--abort' => true])[0])->toBe(2)
            ->and(migrateMedia(['--confirm-prune' => true])[0])->toBe(2)
            ->and(migrateMedia(['--dry-run' => true])[0])->toBe(2);

        migrateMedia(['--to' => 'bucket']);
        [$status, $result] = migrateMedia(['--to' => 'bucket']);
        expect($status)->toBe(1)->and($result['code'])->toBe('unfinished');

        [$status, $result] = migrateMedia(['--to' => 'bucket', '--dry-run' => true]);
        expect($status)->toBe(1)->and($result['code'])->toBe('unfinished');
    });

    test('a bucket that fails its check is never written to', function () {
        seedMigrationMedia(1);
        $this->bucket->fail('PutObject', 'AccessDenied', 403);

        [$status, $result] = migrateMedia(['--to' => 'bucket']);

        expect($status)->toBe(1)
            ->and($result['code'])->toBe('denied_write')
            ->and(MediaMigrationState::current())->toBeNull();
    });

    test('incomplete bucket settings are named', function () {
        config(['filesystems.media_bucket' => MediaStorage::diskConfig(['MEDIA_DISK_DRIVER' => 's3'])]);

        [$status, $result] = migrateMedia(['--to' => 'bucket', '--dry-run' => true]);

        expect($status)->toBe(1)
            ->and($result['code'])->toBe('not_configured')
            ->and($result['message'])->toContain('MEDIA_S3_BUCKET');
    });
});

describe('the write freeze', function () {
    beforeEach(function () {
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Administrator');
        $this->series = Series::create([
            'title' => 'Frozen Series', 'author' => 'Author', 'status' => 'ongoing',
            'reading_direction' => 'rtl', 'content_rating' => 'safe',
        ]);
    });

    test('is off with no migration and after one finishes', function () {
        expect(app(MediaWriteFreeze::class)->active())->toBeFalse();

        holdMediaFreeze()->set(['phase' => 'completed', 'frozen_at' => null])->save();

        expect(app(MediaWriteFreeze::class)->active())->toBeFalse();
        app(MediaWriteFreeze::class)->assertWritable();
    });

    test('refuses an upload in the admin with a clear message and keeps the pages', function () {
        holdMediaFreeze();

        Livewire::actingAs($this->admin)
            ->test(Uploader::class)
            ->set('seriesId', $this->series->id)
            ->set('number', '1')
            ->set('incoming', [UploadedFile::fake()->image('first.jpg', 800, 1200)])
            ->call('publish')
            ->assertHasErrors('pages')
            ->assertSee('Media changes are paused while media moves to new storage.')
            ->assertCount('pages', 1)
            ->assertSet('finalizing', false);

        expect(Chapter::query()->count())->toBe(0)
            ->and(Storage::disk('media')->allFiles())->toBe([]);
    });

    test('refuses the bulk API with 503 and Retry-After', function () {
        holdMediaFreeze();
        $uploader = User::factory()->create();
        $uploader->assignRole('Uploader');
        $token = ApiToken::issue($uploader, 'Frozen')['plain_text_token'];

        $this->withToken($token)
            ->post(route('api.v1.series.chapters.bulk', $this->series), ['chapters' => [[
                'number' => '1',
                'pages' => [UploadedFile::fake()->image('first.jpg', 800, 1200)],
            ]]], ['Accept' => 'application/json'])
            ->assertStatus(503)
            ->assertHeader('Retry-After', (string) MediaWriteFreeze::RETRY_AFTER)
            ->assertJsonPath('message', MediaWriteFreeze::MESSAGE.' No chapters or page files were kept.');

        expect(Chapter::query()->count())->toBe(0);
    });

    test('refuses deletions and branding changes in the admin, and covers', function () {
        $chapter = $this->series->chapters()->create(['number' => 1, 'status' => 'draft']);
        holdMediaFreeze();

        Livewire::actingAs($this->admin)
            ->test(SeriesEdit::class, ['series' => $this->series])
            ->call('deleteChapter', $chapter->id)
            ->assertSet('chapterNotice', MediaWriteFreeze::MESSAGE)
            ->assertSet('chapterNoticeIsError', true);

        Livewire::actingAs($this->admin)
            ->test(SettingsScreen::class)
            ->call('removeLogo')
            ->assertHasErrors('logoUpload');

        expect(Chapter::query()->count())->toBe(1)
            ->and(fn () => app(SeriesCoverService::class)->prepare(UploadedFile::fake()->image('cover.jpg', 600, 900), 0.5, 0.5, 1.0))
            ->toThrow(MediaWritesFrozen::class);
    });

    test('a write no screen handles answers 503, never 500', function () {
        $handler = app(Illuminate\Contracts\Debug\ExceptionHandler::class);
        $json = $handler->render(Illuminate\Http\Request::create('/', server: ['HTTP_ACCEPT' => 'application/json']), new MediaWritesFrozen);
        $plain = $handler->render(Illuminate\Http\Request::create('/'), new MediaWritesFrozen);

        expect($json->getStatusCode())->toBe(503)
            ->and($json->headers->get('Retry-After'))->toBe((string) MediaWriteFreeze::RETRY_AFTER)
            ->and(json_decode($json->getContent(), true)['message'])->toBe(MediaWriteFreeze::MESSAGE)
            ->and($plain->getStatusCode())->toBe(503)
            ->and($plain->getContent())->toBe(MediaWriteFreeze::MESSAGE)
            ->and($handler->shouldReport(new MediaWritesFrozen))->toBeFalse();
    });

    test('a queued import waits and is queued again; on a synchronous queue it fails to be retried', function () {
        holdMediaFreeze();
        Storage::fake('local');
        Storage::disk('local')->put('archive-imports/waiting.zip', 'zip bytes');
        $import = SeriesArchiveImport::query()->create([
            'user_id' => $this->admin->id, 'source_name' => 'waiting.zip', 'source_path' => 'archive-imports/waiting.zip',
        ]);
        $importer = Mockery::mock(App\Archives\SeriesArchiveImporter::class);
        $importer->shouldNotReceive('import');

        Bus::fake();
        $job = new ImportSeriesArchive($import->id);
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('getConnectionName')->andReturn('database');
        $job->setJob($queueJob);
        config(['queue.connections.database.driver' => 'database']);
        $job->handle($importer);

        Bus::assertDispatched(ImportSeriesArchive::class, fn (ImportSeriesArchive $again) => $again->importId === $import->id
            && $again->delay !== null && $again->connection === 'database');
        expect($import->fresh()->status)->toBe(SeriesArchiveImport::STATUS_QUEUED)
            ->and($import->fresh()->message)->toContain('The import starts when the move has finished.');

        (new ImportSeriesArchive($import->id))->handle($importer);

        expect($import->fresh()->status)->toBe(SeriesArchiveImport::STATUS_FAILED)
            ->and($import->fresh()->error)->toContain('Retry the import when the move has finished.');
    });

    test('refuses a full-site backup', function () {
        holdMediaFreeze();

        expect(fn () => app(SiteBackupCreator::class)->create(storage_path('backups/frozen'), null))
            ->toThrow(SiteBackupException::class, 'Media changes are paused while media moves to new storage');
        expect(file_exists(storage_path('backups/frozen')))->toBeFalse();
    });

    test('Health and koma:doctor show a held freeze with its age', function () {
        holdMediaFreeze();

        $warnings = app(ReadinessChecks::class)->run('operational')['warnings'] ?? [];

        expect(implode("\n", $warnings))
            ->toContain('Media changes (uploads and deletions) have been paused for 2 minutes while media moves to')
            ->toContain('step: delta')
            ->toContain('--abort');
    });
});

test('the state, the journal, the JSON output, and the logs carry no secret', function () {
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs) {
        $logs[] = $event->message.' '.json_encode($event->context);
    });
    seedMigrationMedia(3);

    $outputs = [];
    $this->bucket->fail('PutObject', 'AccessDenied', 403);
    $outputs[] = migrateMedia(['--to' => 'bucket'])[1];
    $this->bucket->failures = [];
    $outputs[] = migrateMedia(['--to' => 'bucket', '--dry-run' => true])[1];
    $outputs[] = migrateMedia(['--to' => 'bucket'])[1];
    switchMigrationMedia('bucket');
    $outputs[] = migrateMedia(['--finish' => true])[1];
    $outputs[] = migrateMedia(['--prune-source' => true, '--confirm-prune' => true])[1];

    $journals = implode("\n", array_map('file_get_contents', glob(MediaMigrationJournal::directory().'/*.jsonl')));
    $everything = json_encode($outputs).json_encode(MediaMigrationState::current()->toArray()).$journals.implode("\n", $logs);

    expect($logs)->not->toBe([])
        ->and($journals)->not->toBe('')
        ->and($everything)->not->toContain(MIGRATION_SECRET)
        ->and($everything)->not->toContain(MIGRATION_ACCESS_KEY);
});

describe('on the S3 test server', function () {
    test('moves media from the local folder to a bucket and back with every hash equal', function () {
        config(['filesystems.media_bucket' => MediaStorage::diskConfig(Buckets::mediaEnvironment())]);
        $media = seedMigrationMedia(12);
        $media['pages/large/001.webp'] = random_bytes(3 * 1024 * 1024);
        Storage::disk('media')->put('pages/large/001.webp', $media['pages/large/001.webp']);

        [$status, $result] = migrateMedia(['--to' => 'bucket']);
        expect($status)->toBe(0)->and($result['result'])->toBe('waiting_for_switch')
            ->and(migrationHashes('bucket'))->toBe(expectedHashes($media));

        switchMigrationMedia('bucket');
        [$status, $result] = migrateMedia(['--finish' => true]);
        expect($status)->toBe(0)->and($result['result'])->toBe('completed')
            ->and(app(MediaStorage::class)->check()->ready)->toBeTrue();
        [$status] = migrateMedia(['--prune-source' => true, '--confirm-prune' => true]);
        expect($status)->toBe(0)->and(migrationHashes('local'))->toBe([]);

        [$status, $result] = migrateMedia(['--to' => 'local']);
        expect($status)->toBe(0)->and($result['result'])->toBe('waiting_for_switch')
            ->and(migrationHashes('local'))->toBe(expectedHashes($media));

        switchMigrationMedia('local');
        [$status, $result] = migrateMedia(['--finish' => true]);
        expect($status)->toBe(0)->and($result['result'])->toBe('completed');
        [$status, $result] = migrateMedia(['--prune-source' => true, '--confirm-prune' => true]);
        expect($status)->toBe(0)
            ->and($result['prune']['removed'])->toBe(count($media))
            ->and(migrationHashes('bucket'))->toBe([])
            ->and(Storage::build(config('filesystems.media_bucket'))->allFiles())->toBe([StorageMarker::PATH]);
    });

    test('a tampered object in the bucket fails verify and nothing switches', function () {
        config(['filesystems.media_bucket' => MediaStorage::diskConfig(Buckets::mediaEnvironment())]);
        $media = seedMigrationMedia(3);
        $migrator = app(CheckpointMigrator::class);
        $migrator->at = function (string $phase, ?string $key): void {
            if ($phase === 'verify' && $key === null) {
                Storage::build(config('filesystems.media_bucket'))->put('covers/0a1b2c/cover.webp', 'tamper');
            }
        };

        expect(fn () => $migrator->start('bucket'))->toThrow(fn (App\Media\Migration\MediaMigrationFailed $e) => expect($e->problem)->toBe('verify_mismatch'));
        expect(MediaMigrationState::current()->phase())->toBe('delta')
            ->and(app(MediaStorage::class)->isLocal())->toBeTrue();

        [$status, $result] = migrateMedia(['--resume' => true]);
        expect($status)->toBe(0)->and(migrationHashes('bucket'))->toBe(expectedHashes($media));
    });
})->group('s3');
