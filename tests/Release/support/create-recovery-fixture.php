<?php

use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

$root = getenv('KOMA_APP_ROOT') ?: dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$series = Series::query()->create([
    'title' => 'Recovery Fixture',
    'slug' => 'recovery-fixture',
    'author' => 'KomaEngine',
    'status' => 'ongoing',
    'reading_direction' => 'vertical',
    'content_rating' => 'safe',
    'is_public' => true,
]);
$chapter = Chapter::query()->create([
    'series_id' => $series->id,
    'number' => 1,
    'title' => 'Recovered chapter',
    'status' => Chapter::STATUS_PUBLISHED,
    'published_at' => now()->subMinute(),
]);
Page::query()->create([
    'chapter_id' => $chapter->id,
    'sort_order' => 1,
    'image_path' => 'recovery/reader.txt',
    'width' => 1,
    'height' => 1,
    'file_size' => 12,
]);

// Through the disk API, so the fixture works on any media driver.
if (! Storage::disk('media')->put('recovery/reader.txt', 'reader-media')) {
    throw new RuntimeException('The recovery fixture media could not be written.');
}

// A page with a watermark has two files, and a backup needs both.
if (Schema::hasColumn('pages', 'clean_path')) {
    Page::query()->forceCreate([
        'chapter_id' => $chapter->id,
        'sort_order' => 2,
        'image_path' => 'recovery/marked/second.txt',
        'clean_path' => 'recovery/second.txt',
        'clean_size' => 12,
        'mark' => str_repeat('0', 16),
        'width' => 1,
        'height' => 1,
        'file_size' => 12,
    ]);
    Storage::disk('media')->put('recovery/second.txt', 'second-clean');
    Storage::disk('media')->put('recovery/marked/second.txt', 'second-stamp');
}

File::ensureDirectoryExists(storage_path('app/private/recovery'));
File::put(storage_path('app/private/recovery/input.txt'), 'private-media');
