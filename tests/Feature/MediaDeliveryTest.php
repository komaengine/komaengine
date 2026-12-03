<?php

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

/** A 1×1 PNG, so the served content type is a real image type. */
const MEDIA_DELIVERY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    app(Settings::class)->set('mature_gate', true);

    $this->series = Series::create([
        'title' => 'Delivered Pages',
        'slug' => 'delivered-pages',
        'content_rating' => 'safe',
        'is_public' => true,
        'cover_path' => 'covers/cover.png',
        'cover_thumbnail_path' => 'covers/thumb.png',
    ]);
    $this->chapter = Chapter::create([
        'series_id' => $this->series->id,
        'number' => 1,
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subMinute(),
    ]);
    $this->page = Page::create([
        'chapter_id' => $this->chapter->id,
        'sort_order' => 1,
        'image_path' => 'pages/page.png',
    ]);
    $this->logo = 'branding/logo-'.str_repeat('b', 32).'.png';

    foreach (['covers/cover.png', 'covers/thumb.png', 'pages/page.png', $this->logo] as $file) {
        Storage::disk('media')->put($file, base64_decode(MEDIA_DELIVERY_PNG));
    }
});

/** Every header a media response's caching and content handling depends on. */
function mediaDeliveryHeaders(TestResponse $response): array
{
    return collect(['Cache-Control', 'Pragma', 'Expires', 'ETag', 'Last-Modified', 'Accept-Ranges', 'Content-Type', 'X-Content-Type-Options'])
        ->mapWithKeys(fn (string $name) => [$name => $response->headers->get($name)])
        ->all();
}

function mediaDeliveryLastModified(string $file): string
{
    return gmdate('D, d M Y H:i:s', filemtime(Storage::disk('media')->path($file))).' GMT';
}

/**
 * Links a media-disk path to a file outside the disk, as a stray symbolic
 * link on a real server would, and returns the outside file's path.
 */
function mediaDeliveryEscape(string $file): string
{
    $outside = storage_path('framework/testing/outside-'.str()->uuid().'.png');
    File::put($outside, 'outside-bytes');
    $link = Storage::disk('media')->path($file);
    File::ensureDirectoryExists(dirname($link));
    File::delete($link);
    symlink($outside, $link);

    return $outside;
}

test('pages, covers, and thumbnails keep their private no-store header set', function (string $route, string $file) {
    $url = match ($route) {
        'page' => $this->page->url(),
        'cover' => route('media.series', [$this->series, 'cover']),
        'thumbnail' => route('media.series', [$this->series, 'thumbnail']),
    };

    $response = $this->get($url)->assertOk();

    expect(mediaDeliveryHeaders($response))->toBe([
        'Cache-Control' => 'max-age=0, no-store, private',
        'Pragma' => 'no-cache',
        'Expires' => null,
        'ETag' => null,
        'Last-Modified' => mediaDeliveryLastModified($file),
        'Accept-Ranges' => 'bytes',
        'Content-Type' => 'image/png',
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->with([
    'page' => ['page', 'pages/page.png'],
    'cover' => ['cover', 'covers/cover.png'],
    'thumbnail' => ['thumbnail', 'covers/thumb.png'],
]);

test('a series without a thumbnail serves its cover as the thumbnail', function () {
    $this->series->update(['cover_thumbnail_path' => null]);
    Storage::disk('media')->delete('covers/thumb.png');

    $this->get(route('media.series', [$this->series, 'thumbnail']))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
});

test('branding files keep their public immutable header set', function () {
    $response = $this->get(route('branding', ['file' => basename($this->logo)]))->assertOk();

    expect(mediaDeliveryHeaders($response))->toBe([
        'Cache-Control' => 'immutable, max-age=31536000, public',
        'Pragma' => null,
        'Expires' => null,
        'ETag' => null,
        'Last-Modified' => mediaDeliveryLastModified($this->logo),
        'Accept-Ranges' => 'bytes',
        'Content-Type' => 'image/png',
        'X-Content-Type-Options' => 'nosniff',
    ]);
});

test('missing media files return 404', function () {
    Storage::disk('media')->delete(['pages/page.png', 'covers/cover.png', $this->logo]);

    $this->get($this->page->url())->assertNotFound();
    $this->get(route('media.series', [$this->series, 'cover']))->assertNotFound();
    $this->get(route('branding', ['file' => basename($this->logo)]))->assertNotFound();

    $this->series->update(['cover_path' => null, 'cover_thumbnail_path' => null]);
    $this->get(route('media.series', [$this->series, 'thumbnail']))->assertNotFound();

    $this->page->update(['image_path' => '']);
    $this->get($this->page->url())->assertNotFound();
});

test('a media path that escapes the disk returns 404 for pages and branding alike', function () {
    $outsidePage = mediaDeliveryEscape('pages/page.png');
    $outsideLogo = mediaDeliveryEscape($this->logo);

    try {
        $this->get($this->page->url())->assertNotFound();
        $this->get(route('branding', ['file' => basename($this->logo)]))->assertNotFound();
    } finally {
        File::delete([$outsidePage, $outsideLogo]);
    }
});

test('a stored page path that climbs out of the disk returns 404', function () {
    $this->page->update(['image_path' => '../outside.png']);

    $this->get($this->page->url())->assertNotFound();
});
