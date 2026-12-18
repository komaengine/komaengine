<?php

// Media helpers for the bucket release smokes. The media disk comes from the
// site's own MEDIA_* environment, so the same actions work on a bucket prefix
// and on local media:
//
//   bucket                  create MEDIA_S3_BUCKET when it does not exist
//   seed PAGES KIB          a published series whose pages, cover, and
//                           thumbnail are random bytes in the media disk, plus
//                           one file nothing in the database names; prints the
//                           address and key of its second page
//   objects                 JSON: every media object's SHA-256 (the prefix's
//                           .koma/ folder left out), their count and bytes,
//                           the marker's binding, and the database's binding
//   tree DIR                JSON: every file's SHA-256 under a local folder,
//                           such as a backup's storage/public/media
//   damage                  delete every media object and the catalog rows
//   wait-for-object SECONDS exit 0 once the media disk holds any object

use App\Engine\Settings\Settings;
use App\Media\StorageMarker;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

$root = getenv('KOMA_APP_ROOT') ?: dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$disk = Storage::disk('media');
$action = $argv[1] ?? '';

/** @return list<string> */
function mediaKeys($disk): array
{
    $keys = array_values(array_filter($disk->allFiles(), fn (string $key) => ! str_starts_with($key, '.koma/')));
    sort($keys);

    return $keys;
}

switch ($action) {
    case 'bucket':
        $config = config('filesystems.disks.media');
        if (($config['driver'] ?? null) !== 's3') {
            throw new RuntimeException('The media disk is not a bucket.');
        }
        $client = Storage::build(['root' => ''] + $config)->getClient();
        if (! $client->doesBucketExistV2($config['bucket'], false)) {
            $client->createBucket(['Bucket' => $config['bucket']]);
        }
        echo "bucket ready\n";
        break;

    case 'seed':
        $pages = max(1, (int) ($argv[2] ?? 8));
        $kib = max(1, (int) ($argv[3] ?? 64));
        $series = Series::query()->create([
            'title' => 'Bucket Drill',
            'slug' => 'bucket-drill',
            'author' => 'KomaEngine',
            'status' => 'ongoing',
            'reading_direction' => 'rtl',
            'content_rating' => 'safe',
            'is_public' => true,
        ]);
        $chapter = Chapter::query()->create([
            'series_id' => $series->id,
            'number' => 1,
            'title' => 'Bucket chapter',
            'status' => Chapter::STATUS_PUBLISHED,
            'published_at' => now()->subMinute(),
        ]);
        $written = 0;
        $bytes = 0;
        $sample = null;
        $put = function (string $key, int $size) use ($disk, &$written, &$bytes): void {
            if (! $disk->put($key, random_bytes($size))) {
                throw new RuntimeException("Media object {$key} could not be written.");
            }
            $written++;
            $bytes += $size;
        };
        for ($number = 1; $number <= $pages; $number++) {
            // Sizes vary around KIB: a small first page, then up to 1.5 times KIB.
            $size = $number === 1 ? 3 * 1024 : (int) ($kib * 1024 * (0.5 + ($number % 5) / 4));
            $key = sprintf('pages/%d/%d/%03d.webp', $series->id, $chapter->id, $number);
            $page = Page::query()->create([
                'chapter_id' => $chapter->id,
                'sort_order' => $number,
                'image_path' => $key,
                'width' => 800,
                'height' => 1200,
                'file_size' => $size,
            ]);
            $put($key, $size);
            if ($number <= 2) {
                $sample = ['page_url' => route('media.page', [$series, $chapter, $page], false), 'page_key' => $key];
            }
        }
        $folder = 'covers/'.Str::uuid();
        $put("{$folder}/cover.webp", 48 * 1024);
        $put("{$folder}/thumbnail.webp", 6 * 1024);
        $series->update(['cover_path' => "{$folder}/cover.webp", 'cover_thumbnail_path' => "{$folder}/thumbnail.webp"]);
        // Nothing in the database names this one; a backup still keeps it.
        $put('plugins/keepsake/notes.txt', 512);
        echo json_encode(['series' => $series->slug, 'chapter' => 1, 'pages' => $pages, 'objects' => $written, 'bytes' => $bytes] + $sample, JSON_UNESCAPED_SLASHES), "\n";
        break;

    case 'objects':
        $objects = [];
        $bytes = 0;
        foreach (mediaKeys($disk) as $key) {
            $content = $disk->get($key);
            if (! is_string($content)) {
                throw new RuntimeException("Media object {$key} could not be read.");
            }
            $objects[$key] = hash('sha256', $content);
            $bytes += strlen($content);
        }
        $marker = $disk->exists(StorageMarker::PATH) ? json_decode((string) $disk->get(StorageMarker::PATH), true) : null;
        echo json_encode([
            'objects' => $objects,
            'count' => count($objects),
            'bytes' => $bytes,
            'marker' => is_array($marker) ? ($marker['binding'] ?? null) : null,
            'binding' => app(Settings::class)->get(StorageMarker::SETTING),
        ], JSON_UNESCAPED_SLASHES), "\n";
        break;

    case 'tree':
        $folder = rtrim((string) ($argv[2] ?? ''), '/');
        if ($folder === '' || ! is_dir($folder)) {
            throw new RuntimeException('tree needs an existing folder.');
        }
        $objects = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile()) {
                $objects[substr($file->getPathname(), strlen($folder) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($objects);
        echo json_encode(['objects' => $objects, 'count' => count($objects)], JSON_UNESCAPED_SLASHES), "\n";
        break;

    case 'damage':
        $keys = mediaKeys($disk);
        foreach ($keys as $key) {
            $disk->delete($key);
        }
        DB::table('pages')->delete();
        DB::table('chapters')->delete();
        DB::table('series')->delete();
        echo json_encode(['deleted_objects' => count($keys), 'left' => count(mediaKeys($disk)), 'series' => Series::query()->count()]), "\n";
        break;

    case 'wait-for-object':
        $until = microtime(true) + max(1, (int) ($argv[2] ?? 120));
        while (microtime(true) < $until) {
            if ($disk->files('', true) !== []) {
                exit(0);
            }
            usleep(20000);
        }
        fwrite(STDERR, "No media object appeared.\n");
        exit(1);

    default:
        fwrite(STDERR, "Usage: bucket-media.php bucket|seed PAGES KIB|objects|tree DIR|damage|wait-for-object SECONDS\n");
        exit(2);
}
