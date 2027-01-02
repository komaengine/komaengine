<?php

use App\Branding\SiteBranding;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Media\MediaStorage;
use App\Media\StorageMarker;
use App\Media\Watermark\WatermarkRun;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Recovery\BucketMediaTarget;
use App\Recovery\SiteBackupCreator;
use App\Recovery\SiteBackupException;
use App\Recovery\SiteBackupRestorer;
use App\Recovery\SiteBackupVerifier;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemOperator;
use Tests\Support\Buckets;
use Tests\Support\FakeBucket;

// Full-site backup and restore of a site whose media is in a bucket (O6):
// the backup holds every object as ordinary v1 media records and nothing
// about the bucket; a restore puts media into a new local root, as before,
// or uploads it into a new, empty bucket prefix with a new marker (O13). A
// FakeBucket stands in for providers where a failure must be staged; the S3
// test server runs the round trips for real in group s3.

const BUCKET_BACKUP_KEY = 'koma-backup-test-access-key';

const BUCKET_BACKUP_SECRET = 'koma-backup-test-secret-value';

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/koma-bucket-backup-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->root.'/private/archive-imports');
    File::ensureDirectoryExists($this->root.'/themes/aozora');
    File::ensureDirectoryExists($this->root.'/plugins');
    File::put($this->root.'/private/archive-imports/retry.txt', 'private input');
    File::put($this->root.'/themes/aozora/theme.json', json_encode(['slug' => 'aozora', 'name' => 'Aozora', 'version' => '1.0.0'], JSON_THROW_ON_ERROR));
    File::put($this->root.'/secrets.age', 'age-encrypted-'.bin2hex(random_bytes(6)));

    $this->priorBucketConfig = [
        'database.default' => config('database.default'),
        'database.connections.sqlite.database' => config('database.connections.sqlite.database'),
        'filesystems.disks.media' => config('filesystems.disks.media'),
        'filesystems.disks.local.root' => config('filesystems.disks.local.root'),
        'koma.paths.themes' => config('koma.paths.themes'),
        'koma.paths.plugins' => config('koma.paths.plugins'),
        'koma.paths.installed_themes' => config('koma.paths.installed_themes'),
        'koma.paths.installed_plugins' => config('koma.paths.installed_plugins'),
    ];

    bucketSiteDatabase($this->root.'/source.sqlite');
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $this->root.'/source.sqlite',
        'filesystems.disks.local.root' => $this->root.'/private',
        'koma.paths.themes' => $this->root.'/themes',
        'koma.paths.plugins' => $this->root.'/plugins',
        'koma.paths.installed_themes' => $this->root.'/installed/themes',
        'koma.paths.installed_plugins' => $this->root.'/installed/plugins',
    ]);
    DB::purge('sqlite');
    app(Settings::class)->flush();
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(ThemeManager::class);
});

afterEach(function () {
    DB::disconnect('sqlite');
    config($this->priorBucketConfig);
    DB::purge('sqlite');
    Storage::forgetDisk('media');
    File::deleteDirectory($this->root);
});

/** A SQLite file with the application's tables, copied from one migrated template per test run. */
function bucketSiteDatabase(string $path): void
{
    static $template = null;

    if ($template === null || ! is_file($template)) {
        $template = sys_get_temp_dir().'/koma-bucket-backup-template-'.bin2hex(random_bytes(6)).'.sqlite';
        touch($template);
        register_shutdown_function(fn () => @unlink($template));
        $prior = [config('database.default'), config('database.connections.sqlite.database')];
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $template]);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
        DB::disconnect('sqlite');
        config(['database.default' => $prior[0], 'database.connections.sqlite.database' => $prior[1]]);
        DB::purge('sqlite');
    }

    copy($template, $path);
}

/** @return array<string, mixed> */
function bucketSourceEnvironment(array $overrides = []): array
{
    return array_merge([
        'MEDIA_DISK_DRIVER' => 's3',
        'MEDIA_S3_BUCKET' => 'koma-media',
        'MEDIA_S3_REGION' => 'auto',
        'MEDIA_S3_ENDPOINT' => 'https://storage.example.test',
        'MEDIA_S3_ACCESS_KEY_ID' => BUCKET_BACKUP_KEY,
        'MEDIA_S3_SECRET_ACCESS_KEY' => BUCKET_BACKUP_SECRET,
        'MEDIA_S3_PATH_STYLE' => true,
        'MEDIA_S3_PREFIX' => 'sites/koma',
    ], $overrides);
}

/** @return array<string, mixed> */
function bucketTargetEnvironment(array $overrides = []): array
{
    return bucketSourceEnvironment(array_merge([
        'MEDIA_S3_BUCKET' => 'koma-restore',
        'MEDIA_S3_ENDPOINT' => 'https://restore.example.test',
        'MEDIA_S3_PREFIX' => 'restored/site',
    ], $overrides));
}

/** Writes MEDIA_S3_* values as a restore's credentials file. */
function bucketCredentialsFile(string $root, array $environment, int $mode = 0600, array $extraLines = []): string
{
    $file = $root.'/media-target-'.bin2hex(random_bytes(4)).'.env';
    $lines = ['# Restore target'];
    foreach ($environment as $name => $value) {
        if ($name !== 'MEDIA_DISK_DRIVER') {
            $lines[] = $name.'='.(is_bool($value) ? ($value ? 'true' : 'false') : $value);
        }
    }
    File::put($file, implode("\n", [...$lines, ...$extraLines])."\n");
    chmod($file, $mode);

    return $file;
}

/**
 * A site with two pages, a cover and its thumbnail, a logo, and a plugin's
 * file on the media disk, in a prefix the check claimed (so it holds
 * .koma/site.json). Returns the media by key.
 *
 * @return array<string, string>
 */
function bucketSiteMedia(): array
{
    $series = Series::create([
        'title' => 'Bucket Backup',
        'slug' => 'bucket-backup-'.Str::lower(Str::random(6)),
        'status' => 'ongoing',
        'reading_direction' => 'rtl',
        'content_rating' => 'safe',
        'is_public' => true,
    ]);
    $chapter = Chapter::create(['series_id' => $series->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()]);
    $uuid = (string) Str::uuid();
    $media = [
        "pages/{$series->id}/{$chapter->id}/001.webp" => random_bytes(3000),
        "pages/{$series->id}/{$chapter->id}/002.webp" => random_bytes(70000),
        // A page with a watermark has two files.
        "pages/{$series->id}/{$chapter->id}/003.webp" => random_bytes(900),
        "pages/{$series->id}/{$chapter->id}/marked/003-abcdefghijkl.webp" => random_bytes(950),
        "covers/{$uuid}/cover.webp" => random_bytes(2000),
        "covers/{$uuid}/thumbnail.webp" => random_bytes(500),
        'branding/logo-'.str_repeat('a', 32).'.webp' => random_bytes(400),
        'plugins/keepsake/note.txt' => 'a plugin file nothing in core refers to',
    ];
    Page::create(['chapter_id' => $chapter->id, 'sort_order' => 1, 'image_path' => "pages/{$series->id}/{$chapter->id}/001.webp"]);
    Page::create(['chapter_id' => $chapter->id, 'sort_order' => 2, 'image_path' => "pages/{$series->id}/{$chapter->id}/002.webp"]);
    Page::query()->forceCreate([
        'chapter_id' => $chapter->id, 'sort_order' => 3, 'image_path' => "pages/{$series->id}/{$chapter->id}/marked/003-abcdefghijkl.webp",
        'clean_path' => "pages/{$series->id}/{$chapter->id}/003.webp", 'clean_size' => 900, 'mark' => str_repeat('0', 16),
    ]);
    $series->update(['cover_path' => "covers/{$uuid}/cover.webp", 'cover_thumbnail_path' => "covers/{$uuid}/thumbnail.webp"]);
    app(Settings::class)->set(SiteBranding::LOGO, ['path' => 'branding/logo-'.str_repeat('a', 32).'.webp', 'width' => 10, 'height' => 10, 'mime' => 'image/webp']);

    // The check claims an empty prefix only.
    expect(app(MediaStorage::class)->check()->ready)->toBeTrue();
    foreach ($media as $key => $bytes) {
        expect(Storage::disk('media')->put($key, $bytes))->toBeTrue();
    }

    return $media;
}

/** @return array<string, array{bytes: int, sha256: string}> */
function bucketBackupMedia(App\Recovery\SiteBackup $backup): array
{
    $media = [];
    foreach ($backup->manifest['files'] as $file) {
        if ($file['role'] === 'public_media') {
            $media[substr($file['path'], strlen('storage/public/media/'))] = ['bytes' => $file['bytes'], 'sha256' => $file['sha256']];
        }
    }
    ksort($media);

    return $media;
}

/** @param  array<string, string>  $media */
function bucketExpectedRecords(array $media): array
{
    $records = array_map(fn (string $bytes) => ['bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)], $media);
    ksort($records);

    return $records;
}

/** A restorer whose bucket target is a FakeBucket, optionally behind another handler. */
function bucketRestorer(?FakeBucket $target = null, ?Closure $handler = null): SiteBackupRestorer
{
    return new class(app(SiteBackupVerifier::class), $target, $handler) extends SiteBackupRestorer
    {
        public function __construct(SiteBackupVerifier $verifier, private readonly ?FakeBucket $target, private readonly ?Closure $handler)
        {
            parent::__construct($verifier);
        }

        protected function mediaBucket(BucketMediaTarget $bucket): FilesystemOperator
        {
            return $this->target === null
                ? parent::mediaBucket($bucket)
                : $bucket->disk(['handler' => $this->handler ?? $this->target->handler()]);
        }
    };
}

/** The FakeBucket's objects under a prefix, by key below it. */
function bucketObjects(FakeBucket $bucket, string $prefix): array
{
    $objects = [];
    foreach ($bucket->objects as $key => $bytes) {
        if (str_starts_with($key, $prefix.'/')) {
            $objects[substr($key, strlen($prefix) + 1)] = $bytes;
        }
    }
    ksort($objects);

    return $objects;
}

function bucketRestoredBinding(string $targetRoot): ?string
{
    $database = new PDO('sqlite:'.$targetRoot.'/database/database.sqlite');
    $value = $database->query("select value from settings where \"key\" = 'media_storage_binding'")->fetchColumn();

    return $value === false ? null : json_decode($value, true);
}

/** The restored SQLite database's media settings, by key. */
function bucketRestoredMediaSettings(string $targetRoot): array
{
    $database = new PDO('sqlite:'.$targetRoot.'/database/database.sqlite');
    $rows = $database->query("select \"key\", value from settings where \"key\" like 'media%' order by \"key\"")->fetchAll(PDO::FETCH_KEY_PAIR);

    return array_map(fn ($value) => json_decode($value, true), $rows);
}

function bucketLogged(Closure $callback): string
{
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
    });
    $callback();

    return implode("\n", $logged);
}

describe('creating', function () {
    test('a bucket site backs up every object as ordinary v1 media records, and nothing about the bucket', function () {
        $source = new FakeBucket;
        Buckets::useMedia(bucketSourceEnvironment(), ['handler' => $source->handler()]);
        $media = bucketSiteMedia();
        $source->operations = [];

        $backup = app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age');

        $manifest = File::get($this->root.'/backup/manifest.json');
        expect(bucketBackupMedia($backup))->toBe(bucketExpectedRecords($media))
            ->and(app(SiteBackupVerifier::class)->verify($this->root.'/backup')->path)->toBe($this->root.'/backup')
            ->and(File::exists($this->root.'/backup/storage/public/media/.koma'))->toBeFalse()
            ->and(array_keys($backup->manifest))->toBe(['format', 'schema_version', 'created_at', 'backup_tool', 'database', 'release', 'secrets', 'files'])
            ->and(app()->maintenanceMode()->active())->toBeFalse()
            // The bucket is only read.
            ->and(array_values(array_unique($source->operations)))->toBe(['ListObjectsV2', 'GetObject']);
        foreach ($media as $key => $bytes) {
            expect(File::get($this->root.'/backup/storage/public/media/'.$key))->toBe($bytes);
        }
        foreach ([BUCKET_BACKUP_KEY, BUCKET_BACKUP_SECRET, 'storage.example.test', 'koma-media', 'sites/koma'] as $detail) {
            expect($manifest)->not->toContain($detail);
        }

        $this->artisan('koma:site-backup:verify', ['backup' => $this->root.'/backup'])->assertExitCode(0);
    });

    test('a local site keeps today\'s backup, with no reference check and an empty media set when its folder is missing', function () {
        config(['filesystems.disks.media' => [
            'driver' => 'local',
            'root' => $this->root.'/no-media-folder',
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
        ]]);
        Storage::forgetDisk('media');
        $series = Series::create(['title' => 'Local', 'slug' => 'local', 'status' => 'ongoing', 'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true]);
        $series->update(['cover_path' => 'covers/missing/cover.webp']);

        $backup = app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age');

        expect(bucketBackupMedia($backup))->toBe([])
            ->and(is_dir($this->root.'/backup/storage/public/media'))->toBeTrue();
    });

    test('a watermark run that starts just before the site goes down stops the backup', function () {
        config(['filesystems.disks.media' => ['driver' => 'local', 'root' => $this->root.'/none', 'throw' => false]]);
        Storage::forgetDisk('media');
        app()->instance(MaintenanceMode::class, new class(app(MaintenanceMode::class)) implements MaintenanceMode
        {
            public function __construct(private readonly MaintenanceMode $mode) {}

            public function activate(array $payload): void
            {
                WatermarkRun::begin(['action' => 'remove', 'token' => 'a', 'queued_at' => time(), 'mark' => null, 'total' => 1, 'last_id' => 1]);
                $this->mode->activate($payload);
            }

            public function deactivate(): void
            {
                $this->mode->deactivate();
            }

            public function active(): bool
            {
                return $this->mode->active();
            }

            public function data(): array
            {
                return $this->mode->data();
            }
        });

        expect(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, WatermarkRun::REFUSAL)
            ->and(is_dir($this->root.'/backup'))->toBeFalse()
            ->and(app()->maintenanceMode()->active())->toBeFalse();
    });

    test('a media file the database names but the bucket lacks fails the backup, with a count and the first names', function () {
        $source = new FakeBucket;
        Buckets::useMedia(bucketSourceEnvironment(), ['handler' => $source->handler()]);
        $media = bucketSiteMedia();
        $page = Page::query()->orderBy('sort_order')->first();
        unset($source->objects['sites/koma/'.$page->image_path], $source->objects['sites/koma/branding/logo-'.str_repeat('a', 32).'.webp']);

        expect(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, '2 media files the database refers to are not in the media bucket, so the backup would be incomplete: "'
                .$page->image_path.'", "branding/logo-'.str_repeat('a', 32).'.webp". Restore or remove them, then back up again. Nothing was published.')
            ->and(File::exists($this->root.'/backup'))->toBeFalse()
            ->and(glob($this->root.'/.backup.staging-*'))->toBe([])
            ->and(app()->maintenanceMode()->active())->toBeFalse();

        // Past five, the rest are counted.
        $chapter = Chapter::query()->sole();
        foreach (range(3, 9) as $number) {
            Page::create(['chapter_id' => $chapter->id, 'sort_order' => $number, 'image_path' => "pages/gone/{$number}.webp"]);
        }
        expect(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, '9 media files the database refers to are not in the media bucket')
            ->and(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, '"pages/gone/6.webp", and 4 more.');
    });

    test('an object name that is not a plain relative path fails the whole backup', function (string $key, string $shown) {
        $source = new FakeBucket;
        Buckets::useMedia(bucketSourceEnvironment(), ['handler' => $source->handler()]);
        bucketSiteMedia();
        $source->objects['sites/koma/'.$key] = 'odd';

        expect(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, 'The media bucket holds an object whose name is not a plain relative path, so the backup stopped: "'.$shown.'".')
            ->and(File::exists($this->root.'/backup'))->toBeFalse()
            ->and(glob($this->root.'/.backup.staging-*'))->toBe([])
            ->and(File::exists($this->root.'/escape.webp'))->toBeFalse();
    })->with([
        'parent segment' => ['pages/../../escape.webp', 'pages/../../escape.webp'],
        'dot segment' => ['pages/./a.webp', 'pages/./a.webp'],
        'empty segment' => ['pages//a.webp', 'pages//a.webp'],
        'space' => ['pages/a b.webp', 'pages/a b.webp'],
        'newline' => ["pages/a\nb.webp", 'pages/a?b.webp'],
        'not ASCII' => ['pages/é.webp', 'pages/??.webp'],
        'backslash' => ['pages\\a.webp', 'pages\\a.webp'],
        'long segment' => ['pages/'.str_repeat('a', 256), 'pages/'.str_repeat('a', 111).'...'],
    ]);

    test('a listing or read failure fails closed, and the log names no endpoint, key, or secret', function (string $operation, string $message) {
        $source = new FakeBucket;
        Buckets::useMedia(bucketSourceEnvironment(), ['handler' => $source->handler()]);
        bucketSiteMedia();
        $source->fail($operation, $operation === 'GetObject' ? 'AccessDenied' : null, $operation === 'GetObject' ? 403 : null);

        $logged = bucketLogged(fn () => expect(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, $message));

        expect(File::exists($this->root.'/backup'))->toBeFalse()
            ->and(glob($this->root.'/.backup.staging-*'))->toBe([])
            ->and(app()->maintenanceMode()->active())->toBeFalse()
            ->and($logged)->toContain('A full-site backup could not read the media bucket.');
        foreach ([BUCKET_BACKUP_KEY, BUCKET_BACKUP_SECRET, 'storage.example.test'] as $detail) {
            expect($logged)->not->toContain($detail);
        }
    })->with([
        'no answer to the listing' => ['ListObjectsV2', 'The media bucket could not be listed. Run php artisan koma:doctor, then back up again. Nothing was published.'],
        'a read error' => ['GetObject', 'A media object could not be read from the bucket: "branding/logo-'.str_repeat('a', 32).'.webp".'],
    ]);

    test('an object that changes while it is copied fails the backup', function () {
        $source = new FakeBucket;
        $inner = $source->handler();
        Buckets::useMedia(bucketSourceEnvironment(), ['handler' => function ($command, $request) use ($source, $inner) {
            if ($command->getName() === 'GetObject' && str_ends_with((string) $command['Key'], '002.webp')) {
                $source->objects[$command['Key']] .= 'grown';
            }

            return $inner($command, $request);
        }]);
        bucketSiteMedia();

        expect(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, '002.webp" changed or was cut short while it was copied.')
            ->and(File::exists($this->root.'/backup'))->toBeFalse();
    });
});

describe('restoring', function () {
    beforeEach(function () {
        $this->source = new FakeBucket;
        Buckets::useMedia(bucketSourceEnvironment(), ['handler' => $this->source->handler()]);
        $this->media = bucketSiteMedia();
        $this->sourceBinding = app(Settings::class)->get(StorageMarker::SETTING);
        app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age');
    });

    test('into a new local root: media byte for byte, and the source\'s bucket binding removed', function () {
        $this->artisan('koma:site-backup:restore', ['backup' => $this->root.'/backup', '--target-root' => $this->root.'/restored'])
            ->expectsOutputToContain("Media target: local (the target's storage/app/media); any bucket binding and bucket settings in the restored database are removed")
            ->assertExitCode(0);

        $plan = bucketRestorer()->restore($this->root.'/backup', $this->root.'/restored', true);

        expect($this->sourceBinding)->toBeString()
            ->and($plan->mediaBucket)->toBeNull()
            ->and(collect($plan->actions)->pluck('action')->unique()->values()->all())->toBe(['copy', 'rebuild', 'link'])
            ->and(bucketRestoredBinding($this->root.'/restored'))->toBeNull()
            ->and(File::exists($this->root.'/restored/storage/app/media/.koma'))->toBeFalse();
        foreach ($this->media as $key => $bytes) {
            expect(File::get($this->root.'/restored/storage/app/media/'.$key))->toBe($bytes);
        }
    });

    test('into an empty bucket prefix: uploaded, read back, a new marker, and the restored database bound to it', function () {
        $target = new FakeBucket;
        $credentials = bucketCredentialsFile($this->root, bucketTargetEnvironment());

        $plan = bucketRestorer($target)->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'bucket', mediaCredentials: $credentials);
        expect($target->objects)->toBe([])
            ->and($plan->mediaBucket?->summary())->toBe('Bucket "koma-restore" at https://restore.example.test, region auto, prefix "restored/site"')
            ->and($plan->actions)->toContain(['action' => 'upload', 'source' => 'storage/public/media/plugins/keepsake/note.txt', 'target' => 'media bucket: plugins/keepsake/note.txt'])
            ->and($plan->actions)->toContain(['action' => 'mark', 'source' => null, 'target' => 'media bucket: .koma/site.json (a new binding)'])
            ->and($plan->actions)->toContain(['action' => 'bind', 'source' => null, 'target' => 'restored database: media_storage_binding, media_disk = s3, the source\'s bucket settings removed']);

        bucketRestorer($target)->restore($this->root.'/backup', $this->root.'/restored', true, mediaTarget: 'bucket', mediaCredentials: $credentials);

        $objects = bucketObjects($target, 'restored/site');
        $marker = json_decode($objects['.koma/site.json'], true);
        unset($objects['.koma/site.json']);
        ksort($this->media);
        expect($objects)->toBe($this->media)
            ->and($marker['format'])->toBe(StorageMarker::FORMAT)
            ->and($marker['binding'])->toMatch('/\A[a-f0-9]{32}\z/')
            ->and($marker['binding'])->not->toBe($this->sourceBinding)
            ->and(bucketRestoredBinding($this->root.'/restored'))->toBe($marker['binding'])
            ->and(File::files($this->root.'/restored/storage/app/media'))->toBe([])
            ->and(File::get($this->root.'/restored/storage/app/private/archive-imports/retry.txt'))->toBe('private input')
            // Each object was uploaded, then read back.
            ->and(array_count_values($target->operations)['PutObject'])->toBe(count($this->media) + 1)
            ->and(array_count_values($target->operations)['GetObject'])->toBe(count($this->media));
    });

    test('never hands a copy the source\'s Settings bucket: a local copy keeps local media, a bucket copy waits for its own values', function () {
        app(Settings::class)->setManyWithSecrets([
            'media_disk' => 's3', 'media_s3_provider' => 'minio', 'media_s3_bucket' => 'live-bucket', 'media_s3_region' => 'us-east-1',
            'media_s3_endpoint' => 'https://live.example.test', 'media_s3_access_key_id' => 'live-key', 'media_s3_prefix' => 'live',
            'media_s3_path_style' => true,
        ], ['media_s3_secret_access_key' => 'live-secret-canary']);
        app(SiteBackupCreator::class)->create($this->root.'/backup-settings', $this->root.'/secrets.age');

        bucketRestorer()->restore($this->root.'/backup-settings', $this->root.'/restored-local', true);
        $target = new FakeBucket;
        bucketRestorer($target)->restore($this->root.'/backup-settings', $this->root.'/restored-bucket', true, mediaTarget: 'bucket',
            mediaCredentials: bucketCredentialsFile($this->root, bucketTargetEnvironment()));
        $marker = json_decode($target->objects['restored/site/.koma/site.json'], true);

        expect(bucketRestoredMediaSettings($this->root.'/restored-local'))->toBe(['media_disk' => 'local'])
            ->and(bucketRestoredMediaSettings($this->root.'/restored-bucket'))->toBe(['media_disk' => 's3', 'media_storage_binding' => $marker['binding']]);
    });

    test('the command shows the bucket target and says how to start the copy, never the credentials', function () {
        $target = new FakeBucket;
        app()->instance(SiteBackupRestorer::class, bucketRestorer($target));
        $credentials = bucketCredentialsFile($this->root, bucketTargetEnvironment());
        $arguments = ['backup' => $this->root.'/backup', '--target-root' => $this->root.'/restored', '--media-target' => 'bucket', '--media-credentials' => $credentials];

        $logged = bucketLogged(function () use ($arguments, &$outputs) {
            Artisan::call('koma:site-backup:restore', $arguments);
            $outputs[] = Artisan::output();
            Artisan::call('koma:site-backup:restore', $arguments + ['--force' => true]);
            $outputs[] = Artisan::output();
        });

        expect($outputs[0])->toContain('Media target: Bucket "koma-restore" at https://restore.example.test, region auto, prefix "restored/site", empty')
            ->and($outputs[0])->toContain('Inspection only.')
            ->and($outputs[1])->toContain('Media: uploaded to Bucket "koma-restore" at https://restore.example.test, region auto, prefix "restored/site" with a new marker')
            ->and($outputs[1])->toContain('set its MEDIA_DISK_DRIVER=s3 and MEDIA_S3_* values to this bucket and prefix, never the source site\'s;')
            ->and($outputs[1])->toContain('enter them under Settings → Media & Storage');
        foreach ([...$outputs, $logged, File::get($this->root.'/backup/manifest.json')] as $text) {
            expect($text)->not->toContain(BUCKET_BACKUP_KEY)
                ->and($text)->not->toContain(BUCKET_BACKUP_SECRET);
        }
    });

    test('refuses a credentials file that is unsafe or unusable, before anything is written', function (Closure $file, string $message) {
        $target = new FakeBucket;
        $credentials = $file($this->root);

        expect(fn () => bucketRestorer($target)->restore($this->root.'/backup', $this->root.'/restored', true, mediaTarget: 'bucket', mediaCredentials: $credentials))
            ->toThrow(SiteBackupException::class, $message)
            ->and(File::exists($this->root.'/restored'))->toBeFalse()
            ->and($target->operations)->toBe([]);

        try {
            bucketRestorer($target)->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'bucket', mediaCredentials: $credentials);
        } catch (SiteBackupException $exception) {
            expect($exception->getMessage())->not->toContain(BUCKET_BACKUP_SECRET)
                ->and($exception->getMessage())->not->toContain(BUCKET_BACKUP_KEY);
        }
    })->with([
        'no file' => [fn () => null, 'A bucket media target needs --media-credentials'],
        'a relative path' => [fn () => 'media.env', 'A bucket media target needs --media-credentials'],
        'readable by others (0644)' => [fn ($root) => bucketCredentialsFile($root, bucketTargetEnvironment(), 0644), 'must not be accessible to group or other users (chmod 600)'],
        'readable by the group (0640)' => [fn ($root) => bucketCredentialsFile($root, bucketTargetEnvironment(), 0640), 'must not be accessible to group or other users'],
        'a symbolic link' => [function ($root) {
            symlink(bucketCredentialsFile($root, bucketTargetEnvironment()), $root.'/linked.env');

            return $root.'/linked.env';
        }, 'A bucket media target needs --media-credentials'],
        'a missing secret' => [fn ($root) => bucketCredentialsFile($root, bucketTargetEnvironment(['MEDIA_S3_SECRET_ACCESS_KEY' => ''])), 'The media credentials file cannot be used: MEDIA_S3_SECRET_ACCESS_KEY is not set.'],
        'a missing key and bucket' => [fn ($root) => bucketCredentialsFile($root, array_diff_key(bucketTargetEnvironment(), ['MEDIA_S3_ACCESS_KEY_ID' => 1, 'MEDIA_S3_BUCKET' => 1])), 'MEDIA_S3_BUCKET is not set; MEDIA_S3_ACCESS_KEY_ID is not set'],
        'http without the allowance' => [fn ($root) => bucketCredentialsFile($root, bucketTargetEnvironment(['MEDIA_S3_ENDPOINT' => 'http://restore.example.test'])), 'MEDIA_S3_ENDPOINT uses http://'],
        'another setting' => [fn ($root) => bucketCredentialsFile($root, bucketTargetEnvironment(), extraLines: ['APP_KEY=base64:x']), 'sets APP_KEY, which is not a bucket media setting'],
        'a line without a name' => [fn ($root) => bucketCredentialsFile($root, bucketTargetEnvironment(), extraLines: [BUCKET_BACKUP_SECRET]), 'Line 9 of the media credentials file is not NAME=value.'],
        'a name twice' => [fn ($root) => bucketCredentialsFile($root, bucketTargetEnvironment(), extraLines: ['MEDIA_S3_REGION=us-east-1']), 'sets MEDIA_S3_REGION twice'],
        'a local driver' => [fn ($root) => bucketCredentialsFile($root, bucketTargetEnvironment(), extraLines: ['MEDIA_DISK_DRIVER=local']), 'MEDIA_DISK_DRIVER in the media credentials file must be s3, or left out.'],
    ]);

    test('refuses a credentials file that belongs to another user', function () {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            $this->markTestSkipped('changing a file\'s owner needs root');
        }
        $credentials = bucketCredentialsFile($this->root, bucketTargetEnvironment());
        chown($credentials, 65534);

        expect(fn () => bucketRestorer(new FakeBucket)->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'bucket', mediaCredentials: $credentials))
            ->toThrow(SiteBackupException::class, 'The media credentials file must belong to the user running the restore.');
    });

    test('refuses a prefix that holds any file, and this site\'s own prefix or one that holds it or sits inside it', function () {
        $target = new FakeBucket;
        $target->objects['restored/site/.koma/site.json'] = '{}';

        expect(fn () => bucketRestorer($target)->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'bucket', mediaCredentials: bucketCredentialsFile($this->root, bucketTargetEnvironment())))
            ->toThrow(SiteBackupException::class, 'The bucket media target already holds files. A restore needs a new, empty prefix: set another MEDIA_S3_PREFIX in the media credentials file.');

        foreach (['sites/koma', 'sites/koma/restore', 'sites', ''] as $prefix) {
            $own = bucketCredentialsFile($this->root, bucketSourceEnvironment(['MEDIA_S3_PREFIX' => $prefix]));
            expect(fn () => bucketRestorer(new FakeBucket)->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'bucket', mediaCredentials: $own))
                ->toThrow(SiteBackupException::class, 'The bucket media target is this site\'s own media bucket and prefix, or a folder that holds it or sits inside it.');
        }

        // The same bucket name and prefix at another provider is a different bucket.
        $elsewhere = bucketCredentialsFile($this->root, bucketSourceEnvironment(['MEDIA_S3_ENDPOINT' => 'https://other.example.test']));
        expect(bucketRestorer(new FakeBucket)->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'bucket', mediaCredentials: $elsewhere)->mediaBucket)
            ->not->toBeNull()
            ->and(File::exists($this->root.'/restored'))->toBeFalse();
    });

    test('refuses an unknown media target and credentials without a bucket target', function () {
        expect(fn () => bucketRestorer()->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'ftp'))
            ->toThrow(SiteBackupException::class, 'The media target must be local or bucket.')
            ->and(fn () => bucketRestorer()->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'local', mediaCredentials: bucketCredentialsFile($this->root, bucketTargetEnvironment())))
            ->toThrow(SiteBackupException::class, '--media-credentials is only used with --media-target=bucket.');
    });

    test('a bucket target that cannot be listed is named by its failure code', function () {
        $target = (new FakeBucket)->fail('ListObjectsV2', 'InvalidAccessKeyId', 403);

        $logged = bucketLogged(fn () => expect(fn () => bucketRestorer($target)->inspect($this->root.'/backup', $this->root.'/restored', mediaTarget: 'bucket', mediaCredentials: bucketCredentialsFile($this->root, bucketTargetEnvironment())))
            ->toThrow(SiteBackupException::class, 'The bucket media target could not be listed (auth). The provider rejected the access key.'));

        expect($logged)->toContain('"code":"auth"')
            ->and($logged)->not->toContain(BUCKET_BACKUP_SECRET)
            ->and($logged)->not->toContain('restore.example.test');
    });

    test('a failed upload or a read-back that differs stops with the partial-write message, and the prefix is not reused', function (string $failure) {
        $target = new FakeBucket;
        $inner = $target->handler();
        $puts = 0;
        $handler = function ($command, $request) use ($target, $inner, $failure, &$puts) {
            if ($command->getName() === 'PutObject' && ++$puts === 2 && $failure === 'refused') {
                $target->objects[$command['Key']] = 'half';
                $target->fail('PutObject', 'AccessDenied', 403);
            }
            $answer = $inner($command, $request);
            if ($command->getName() === 'PutObject' && $puts === 2 && $failure === 'changed') {
                $target->objects[$command['Key']] .= 'tampered';
            }

            return $answer;
        };
        $credentials = bucketCredentialsFile($this->root, bucketTargetEnvironment());

        expect(fn () => bucketRestorer($target, $handler)->restore($this->root.'/backup', $this->root.'/restored', true, mediaTarget: 'bucket', mediaCredentials: $credentials))
            ->toThrow(SiteBackupException::class, $failure === 'changed'
                ? 'read back from the bucket target does not match the backup. 1 of 8 media files were uploaded and checked. Nothing was published and the backup is unchanged. That prefix is partly written: do not reuse it. Use a new, empty prefix and run the restore again.'
                : 'could not be uploaded to the bucket target (denied_write). 1 of 8 media files were uploaded and checked. Nothing was published')
            ->and(File::exists($this->root.'/restored'))->toBeFalse()
            ->and(glob($this->root.'/.restored.restore-staging-*'))->toBe([])
            ->and(bucketObjects($target, 'restored/site'))->not->toHaveKey('.koma/site.json')
            ->and(app(SiteBackupVerifier::class)->verify($this->root.'/backup')->path)->toBe($this->root.'/backup');

        $target->failures = [];
        expect(fn () => bucketRestorer($target)->restore($this->root.'/backup', $this->root.'/restored', true, mediaTarget: 'bucket', mediaCredentials: $credentials))
            ->toThrow(SiteBackupException::class, 'The bucket media target already holds files.');
    })->with(['changed', 'refused']);

    test('a failure after the media is uploaded says the prefix was written', function () {
        $target = new FakeBucket;
        $restorer = new class(app(SiteBackupVerifier::class), $target) extends SiteBackupRestorer
        {
            public function __construct(SiteBackupVerifier $verifier, private readonly FakeBucket $target)
            {
                parent::__construct($verifier);
            }

            protected function mediaBucket(BucketMediaTarget $bucket): FilesystemOperator
            {
                return $bucket->disk(['handler' => $this->target->handler()]);
            }

            protected function beforePublish(string $stage): void
            {
                throw new SiteBackupException('simulated interruption.');
            }
        };

        expect(fn () => $restorer->restore($this->root.'/backup', $this->root.'/restored', true, mediaTarget: 'bucket', mediaCredentials: bucketCredentialsFile($this->root, bucketTargetEnvironment())))
            ->toThrow(SiteBackupException::class, 'Site restore stopped after it began writing media to the bucket target (Bucket "koma-restore" at https://restore.example.test, region auto, prefix "restored/site"). simulated interruption. 8 of 8 media files were uploaded and checked.')
            ->and(File::exists($this->root.'/restored'))->toBeFalse()
            ->and(bucketObjects($target, 'restored/site'))->toHaveKey('.koma/site.json');
    });
});

test('a local site\'s backup restores into an empty bucket prefix, and a local restore leaves its database byte for byte', function () {
    File::ensureDirectoryExists($this->root.'/media/pages/1/1');
    File::put($this->root.'/media/pages/1/1/001.webp', 'local page');
    config(['filesystems.disks.media.root' => $this->root.'/media']);
    Storage::forgetDisk('media');
    app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age');

    bucketRestorer()->restore($this->root.'/backup', $this->root.'/restored-local', true);
    expect(hash_file('sha256', $this->root.'/restored-local/database/database.sqlite'))
        ->toBe(hash_file('sha256', $this->root.'/backup/database/database.sqlite'))
        ->and(glob($this->root.'/restored-local/database/*'))->toBe([$this->root.'/restored-local/database/database.sqlite']);

    $target = new FakeBucket;
    bucketRestorer($target)->restore($this->root.'/backup', $this->root.'/restored-bucket', true, mediaTarget: 'bucket', mediaCredentials: bucketCredentialsFile($this->root, bucketTargetEnvironment()));

    $objects = bucketObjects($target, 'restored/site');
    expect($objects['pages/1/1/001.webp'])->toBe('local page')
        ->and(json_decode($objects['.koma/site.json'], true)['binding'])->toBe(bucketRestoredBinding($this->root.'/restored-bucket'))
        ->and(glob($this->root.'/restored-bucket/database/*'))->toBe([$this->root.'/restored-bucket/database/database.sqlite']);
});

describe('on the S3 test server', function () {
    test('a bucket site backs up, verifies, and restores into a new local root and into an empty second prefix', function () {
        $sourceEnvironment = Buckets::mediaEnvironment();
        Buckets::useMedia($sourceEnvironment);
        $media = bucketSiteMedia();
        $sourceBinding = app(Settings::class)->get(StorageMarker::SETTING);

        $backup = app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age');
        expect(bucketBackupMedia($backup))->toBe(bucketExpectedRecords($media))
            ->and(File::get($this->root.'/backup/manifest.json'))->not->toContain($sourceEnvironment['MEDIA_S3_SECRET_ACCESS_KEY'])
            ->and(File::get($this->root.'/backup/manifest.json'))->not->toContain($sourceEnvironment['MEDIA_S3_PREFIX']);
        $this->artisan('koma:site-backup:verify', ['backup' => $this->root.'/backup'])->assertExitCode(0);

        // A new local root.
        $this->artisan('koma:site-backup:restore', ['backup' => $this->root.'/backup', '--target-root' => $this->root.'/restored-local', '--force' => true])
            ->assertExitCode(0);
        foreach ($media as $key => $bytes) {
            expect(File::get($this->root.'/restored-local/storage/app/media/'.$key))->toBe($bytes);
        }
        expect(bucketRestoredBinding($this->root.'/restored-local'))->toBeNull();

        // An empty second prefix.
        $targetEnvironment = Buckets::mediaEnvironment();
        $credentials = bucketCredentialsFile($this->root, $targetEnvironment);
        $this->artisan('koma:site-backup:restore', [
            'backup' => $this->root.'/backup',
            '--target-root' => $this->root.'/restored-bucket',
            '--media-target' => 'bucket',
            '--media-credentials' => $credentials,
            '--force' => true,
        ])->assertExitCode(0);

        $targetDisk = Storage::build(MediaStorage::diskConfig($targetEnvironment));
        foreach ($media as $key => $bytes) {
            expect($targetDisk->get($key))->toBe($bytes);
        }
        $marker = json_decode($targetDisk->get(StorageMarker::PATH), true);
        $restoredBinding = bucketRestoredBinding($this->root.'/restored-bucket');
        expect($marker['binding'])->toBe($restoredBinding)
            ->and($restoredBinding)->not->toBe($sourceBinding)
            ->and(collect($targetDisk->allFiles())->sort()->values()->all())
            ->toBe(collect(array_keys($media))->push(StorageMarker::PATH)->sort()->values()->all());

        // The restored copy passes the marker check on its own prefix, and
        // fails it on the source's.
        DB::disconnect('sqlite');
        config(['database.connections.sqlite.database' => $this->root.'/restored-bucket/database/database.sqlite']);
        DB::purge('sqlite');
        app(Settings::class)->flush();
        Buckets::useMedia($targetEnvironment);
        expect(app(MediaStorage::class)->check()->ready)->toBeTrue();
        Buckets::useMedia($sourceEnvironment);
        expect(app(MediaStorage::class)->check()->code)->toBe('marker_mismatch');
    });

    test('a missing referenced object or an unsafe object name fails the backup, and an unsafe credentials file is refused', function () {
        $environment = Buckets::mediaEnvironment();
        Buckets::useMedia($environment);
        bucketSiteMedia();
        $cover = Series::query()->sole()->cover_path;
        Storage::disk('media')->delete($cover);

        expect(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, '1 media file the database refers to is not in the media bucket, so the backup would be incomplete: "'.$cover.'".');

        Storage::disk('media')->put($cover, 'cover');
        Storage::disk('media')->put('pages/a b.webp', 'odd');
        expect(fn () => app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age'))
            ->toThrow(SiteBackupException::class, 'not a plain relative path, so the backup stopped: "pages/a b.webp"')
            ->and(File::exists($this->root.'/backup'))->toBeFalse()
            ->and(glob($this->root.'/.backup.staging-*'))->toBe([]);

        Storage::disk('media')->delete('pages/a b.webp');
        app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age');
        $target = Buckets::mediaEnvironment();
        foreach ([
            [bucketCredentialsFile($this->root, $target, 0644), 'must not be accessible to group or other users'],
            [bucketCredentialsFile($this->root, array_diff_key($target, ['MEDIA_S3_ACCESS_KEY_ID' => 1])), 'MEDIA_S3_ACCESS_KEY_ID is not set'],
        ] as [$credentials, $message]) {
            expect(fn () => app(SiteBackupRestorer::class)->restore($this->root.'/backup', $this->root.'/restored', true, mediaTarget: 'bucket', mediaCredentials: $credentials))
                ->toThrow(SiteBackupException::class, $message);
        }
        expect(Storage::build(MediaStorage::diskConfig($target))->allFiles())->toBe([])
            ->and(File::exists($this->root.'/restored'))->toBeFalse();
    });

    test('a local site\'s backup restores into an empty prefix, and a used or own prefix is refused', function () {
        File::ensureDirectoryExists($this->root.'/media/covers/a');
        File::put($this->root.'/media/covers/a/cover.webp', 'local cover');
        config(['filesystems.disks.media.root' => $this->root.'/media']);
        app(SiteBackupCreator::class)->create($this->root.'/backup', $this->root.'/secrets.age');

        $targetEnvironment = Buckets::mediaEnvironment();
        app(SiteBackupRestorer::class)->restore($this->root.'/backup', $this->root.'/restored', true,
            mediaTarget: 'bucket', mediaCredentials: bucketCredentialsFile($this->root, $targetEnvironment));
        expect(Storage::build(MediaStorage::diskConfig($targetEnvironment))->get('covers/a/cover.webp'))->toBe('local cover');

        // That prefix now holds files.
        expect(fn () => app(SiteBackupRestorer::class)->inspect($this->root.'/backup', $this->root.'/again',
            mediaTarget: 'bucket', mediaCredentials: bucketCredentialsFile($this->root, $targetEnvironment)))
            ->toThrow(SiteBackupException::class, 'The bucket media target already holds files.');

        // A bucket site's own prefix.
        $own = Buckets::mediaEnvironment();
        Buckets::useMedia($own);
        expect(fn () => app(SiteBackupRestorer::class)->inspect($this->root.'/backup', $this->root.'/again',
            mediaTarget: 'bucket', mediaCredentials: bucketCredentialsFile($this->root, $own)))
            ->toThrow(SiteBackupException::class, 'this site\'s own media bucket and prefix');
    });
})->group('s3');
