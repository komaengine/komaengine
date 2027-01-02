<?php

// Helpers for tests/Release/media-migration-smoke.sh. The two sides come from
// the site's own environment: storage/app/media, and the MEDIA_S3_* bucket
// (config/filesystems.php's media_local and media_bucket), whichever
// MEDIA_DISK_DRIVER selects.
//
//   bucket                              create MEDIA_S3_BUCKET when it does not exist
//   seed PAGES SMALL LARGE LARGE_MIB    a published series whose pages, cover,
//                                       and logo are real images stored through
//                                       KomaEngine's own upload services, plus
//                                       SMALL files of 8 KiB and LARGE files of
//                                       LARGE_MIB MiB of random bytes that only a
//                                       plugin would know; prints their addresses
//   hashes local|bucket                 JSON: every object's SHA-256 on that side
//                                       (.koma/ left out), count, bytes, and the
//                                       bucket marker's binding
//   state                               JSON: the media_migration setting, the
//                                       site's binding, and whether media
//                                       changes are paused
//   wait-for-target local|bucket COUNT SECONDS
//                                       exit 0 once that side holds COUNT objects

use App\Branding\SiteBranding;
use App\Engine\Settings\Settings;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaWriteFreeze;
use App\Media\SeriesCoverService;
use App\Media\StorageMarker;
use App\Media\Watermark\Mark;
use App\Media\Watermark\Watermark;
use App\Models\Page;
use App\Models\Series;
use App\Publishing\ChapterUploadService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

$root = getenv('KOMA_APP_ROOT') ?: dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$action = $argv[1] ?? '';

function side(string $name): Illuminate\Contracts\Filesystem\Filesystem
{
    $config = config($name === 'bucket' ? 'filesystems.media_bucket' : 'filesystems.media_local');
    if (! is_array($config) || ! in_array($config['driver'] ?? null, ['local', 's3'], true)) {
        throw new RuntimeException("The {$name} side is not configured.");
    }

    return Storage::build(['throw' => true] + $config);
}

/** @return list<string> */
function sideKeys($disk): array
{
    $keys = array_values(array_filter($disk->allFiles(), fn (string $key) => ! str_starts_with($key, '.koma/')));
    sort($keys);

    return $keys;
}

/** A PNG of coloured noise, so every image is different and does not compress away. */
function noisyImage(int $width, int $height, string $name): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);
    for ($y = 0; $y < $height; $y += 4) {
        for ($x = 0; $x < $width; $x += 4) {
            imagefilledrectangle($image, $x, $y, $x + 3, $y + 3, random_int(0, 0xFFFFFF));
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'koma-image-');
    imagepng($image, $path);
    imagedestroy($image);

    return new UploadedFile($path, $name, 'image/png', null, true);
}

switch ($action) {
    case 'bucket':
        $config = config('filesystems.media_bucket');
        if (($config['driver'] ?? null) !== 's3') {
            throw new RuntimeException('The MEDIA_S3_* values do not describe a usable bucket.');
        }
        $client = Storage::build(['root' => ''] + $config)->getClient();
        if (! $client->doesBucketExistV2($config['bucket'], false)) {
            $client->createBucket(['Bucket' => $config['bucket']]);
        }
        echo "bucket ready\n";
        break;

    case 'seed':
        $pages = max(1, (int) ($argv[2] ?? 12));
        $small = max(0, (int) ($argv[3] ?? 0));
        $large = max(0, (int) ($argv[4] ?? 0));
        $largeMib = max(1, (int) ($argv[5] ?? 8));

        $series = Series::query()->create([
            'title' => 'Migration Drill', 'slug' => 'migration-drill', 'author' => 'KomaEngine', 'status' => 'ongoing',
            'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true,
        ]);
        $cover = app(SeriesCoverService::class)->prepare(noisyImage(900, 1350, 'cover.png'), 0.5, 0.5, 1.0);
        $series->forceFill($cover->attributes())->save();

        // With a watermark, so each page has two files to move.
        $logo = Watermark::DIRECTORY.'/mark-'.str_repeat('a', 32).'.png';
        Storage::disk('media')->put($logo, (string) noisyImage(300, 100, 'mark.png')->getContent());
        app(Settings::class)->setMany([Watermark::KIND => Mark::LOGO, Watermark::LOGO => ['path' => $logo]]);

        $files = [];
        for ($number = 1; $number <= $pages; $number++) {
            $files[] = noisyImage(800, 1200, sprintf('%03d.png', $number));
        }
        $chapter = app(ChapterUploadService::class)->store($series, ['number' => 1, 'title' => 'Migration chapter'], $files, true);
        if (Page::query()->whereNull('clean_path')->exists()) {
            throw new RuntimeException('A page was stored without its watermark.');
        }
        app(SiteBranding::class)->storeLogo(noisyImage(400, 160, 'logo.png'));

        $disk = Storage::disk('media');
        for ($number = 1; $number <= $small; $number++) {
            $disk->put(sprintf('plugins/migration-drill/small/%04d.bin', $number), random_bytes(8 * 1024));
        }
        for ($number = 1; $number <= $large; $number++) {
            $path = tempnam(sys_get_temp_dir(), 'koma-large-');
            $handle = fopen($path, 'wb');
            for ($mib = 0; $mib < $largeMib; $mib++) {
                fwrite($handle, random_bytes(1024 * 1024));
            }
            fclose($handle);
            $stream = fopen($path, 'rb');
            $disk->writeStream("plugins/migration-drill/large/{$number}.bin", $stream);
            is_resource($stream) && fclose($stream);
            unlink($path);
        }

        $page = $chapter->pages()->orderBy('sort_order')->skip(1)->first() ?? $chapter->pages()->first();
        echo json_encode([
            'series' => $series->slug,
            'reader_url' => "/series/{$series->slug}/chapter/1",
            'page_url' => route('media.page', [$series, $chapter, $page], false),
            'page_key' => $page->image_path,
            'cover_url' => "/media/series/{$series->slug}/cover",
            'cover_key' => $series->cover_path,
            'logo_url' => parse_url((string) (app(SiteBranding::class)->logo()['url'] ?? ''), PHP_URL_PATH),
            'pages' => $pages,
        ], JSON_UNESCAPED_SLASHES), "\n";
        break;

    case 'hashes':
        $disk = side($argv[2] ?? '');
        $objects = [];
        $bytes = 0;
        foreach (sideKeys($disk) as $key) {
            $stream = $disk->readStream($key);
            $hash = hash_init('sha256');
            $bytes += hash_update_stream($hash, $stream);
            fclose($stream);
            $objects[$key] = hash_final($hash);
        }
        $marker = $disk->exists(StorageMarker::PATH) ? json_decode((string) $disk->get(StorageMarker::PATH), true) : null;
        echo json_encode([
            'objects' => $objects,
            'count' => count($objects),
            'bytes' => $bytes,
            'marker' => is_array($marker) ? ($marker['binding'] ?? null) : null,
        ], JSON_UNESCAPED_SLASHES), "\n";
        break;

    case 'state':
        echo json_encode([
            'migration' => MediaMigrationState::current()?->toArray(),
            'binding' => app(Settings::class)->get(StorageMarker::SETTING),
            'frozen' => app(MediaWriteFreeze::class)->active(),
            'driver' => config('filesystems.disks.media.driver'),
        ], JSON_UNESCAPED_SLASHES), "\n";
        break;

    case 'wait-for-target':
        $disk = side($argv[2] ?? '');
        $count = max(1, (int) ($argv[3] ?? 1));
        $until = microtime(true) + max(1, (int) ($argv[4] ?? 120));
        while (microtime(true) < $until) {
            if (count(sideKeys($disk)) >= $count) {
                exit(0);
            }
            usleep(50000);
        }
        fwrite(STDERR, "The {$argv[2]} side did not reach {$count} objects.\n");
        exit(1);

    default:
        fwrite(STDERR, "Usage: media-migration.php bucket|seed PAGES SMALL LARGE LARGE_MIB|hashes local|bucket|state|wait-for-target local|bucket COUNT SECONDS\n");
        exit(2);
}
