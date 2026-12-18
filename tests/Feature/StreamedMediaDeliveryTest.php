<?php

use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Media\MediaDelivery;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Support\MatureContentAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Koma\Plugins\MembersOnly\MembersOnlyChapters;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\Buckets;
use Tests\Support\CountingDisk;

uses(RefreshDatabase::class);

// Media on a disk without local paths is streamed through MediaDelivery:
// a local-backed disk with no path and no local adapter, and a bucket on the
// S3 test server (group s3). MediaDeliveryTest keeps the local disk's exact
// contract. Each test counts the storage calls it causes.

describe('on a disk without local paths', function () {
    streamedMediaChecks(fn () => Buckets::pathless());
});

describe('on the S3 test server', function () {
    streamedMediaChecks(fn () => Buckets::disk());
})->group('s3');

test('a storage outage is a 503 whose log names no credential or endpoint', function () {
    $this->seed(RolePermissionSeeder::class);
    $canary = 'CANARY'.Str::random(24);
    $logo = 'logo-'.str_repeat('b', 32).'.png';
    $series = Series::create([
        'title' => 'Dark Bucket',
        'slug' => 'dark-bucket',
        'content_rating' => 'safe',
        'is_public' => true,
        'cover_path' => 'covers/cover.png',
    ]);
    $chapter = Chapter::create([
        'series_id' => $series->id,
        'number' => 1,
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subMinute(),
    ]);
    $page = Page::create(['chapter_id' => $chapter->id, 'sort_order' => 1, 'image_path' => 'pages/page.png']);

    // Nothing listens on port 9, so every call fails at once.
    Storage::set('media', Storage::build([
        'driver' => 's3',
        'key' => $canary.'-key',
        'secret' => $canary.'-secret',
        'region' => 'us-east-1',
        'bucket' => 'koma-outage',
        'endpoint' => 'http://127.0.0.1:9',
        'use_path_style_endpoint' => true,
        'retries' => 0,
        'throw' => false,
        'report' => false,
    ]));
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event;
    });

    foreach ([$page->url(), $series->coverUrl(), route('branding', ['file' => $logo])] as $url) {
        $this->get($url)
            ->assertStatus(503)
            ->assertDontSee($canary)
            ->assertDontSee('127.0.0.1');
    }

    $text = collect($logged)->map(fn (MessageLogged $event) => $event->message.' '.var_export(
        array_map(fn ($value) => $value instanceof Throwable ? (string) $value : $value, $event->context),
        true,
    ))->implode("\n");

    expect(collect($logged)->where('level', 'warning')->pluck('message')->unique()->all())
        ->toBe(['Media storage did not answer, so a media file was not sent.'])
        ->and(collect($logged)->where('level', 'warning'))->toHaveCount(3)
        ->and($text)->toContain('pages/page.png')
        ->not->toContain($canary)
        ->not->toContain('127.0.0.1');
});

function streamedMediaChecks(Closure $makeDisk): void
{
    beforeEach(function () use ($makeDisk) {
        $this->seed(RolePermissionSeeder::class);
        app(Settings::class)->setMany([
            'installed_at' => now()->toIso8601String(),
            'enabled_plugins' => [],
            'mature_gate' => true,
        ]);

        $this->series = Series::create([
            'title' => 'Streamed Pages',
            'slug' => 'streamed-pages',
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
        $this->icon = 'branding/icon-'.str_repeat('c', 32).'.webp';
        $this->files = [
            'pages/page.png' => 'page-bytes',
            'covers/cover.png' => 'cover-bytes',
            'covers/thumb.png' => 'thumbnail-bytes',
            $this->logo => 'logo-bytes',
            $this->icon => 'icon-bytes',
        ];

        $this->stored = $makeDisk();
        foreach ($this->files as $file => $bytes) {
            $this->stored->put($file, $bytes);
        }
        Storage::set('media', $this->disk = CountingDisk::wrap($this->stored));
    });

    test('pages, covers, and thumbnails stream with the private no-store header set', function (string $route, string $file) {
        $url = match ($route) {
            'page' => $this->page->url(),
            'cover' => route('media.series', [$this->series, 'cover']),
            'thumbnail' => route('media.series', [$this->series, 'thumbnail']),
        };

        $response = $this->get($url)->assertOk();

        expect(streamedMediaHeaders($response))->toBe([
            'Cache-Control' => 'max-age=0, no-store, private',
            'Pragma' => 'no-cache',
            'Expires' => null,
            'ETag' => null,
            'Last-Modified' => streamedMediaLastModified($this->stored, $file),
            'Accept-Ranges' => null,
            'Content-Type' => 'image/png',
            'Content-Length' => (string) strlen($this->files[$file]),
            'X-Content-Type-Options' => 'nosniff',
        ])
            ->and($response->streamedContent())->toBe($this->files[$file])
            ->and($this->disk->calls)->toBe(['size' => 1, 'lastModified' => 1, 'readStream' => 1]);
    })->with([
        'page' => ['page', 'pages/page.png'],
        'cover' => ['cover', 'covers/cover.png'],
        'thumbnail' => ['thumbnail', 'covers/thumb.png'],
    ]);

    test('a series without a thumbnail streams its cover as the thumbnail', function () {
        $this->series->update(['cover_thumbnail_path' => null]);
        $this->stored->delete('covers/thumb.png');

        $response = $this->get(route('media.series', [$this->series, 'thumbnail']))
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        expect($response->streamedContent())->toBe('cover-bytes');
    });

    test('the logo and icon stream with the public immutable header set', function (string $file, string $type) {
        $response = $this->get(route('branding', ['file' => basename($this->{$file})]))->assertOk();

        expect(streamedMediaHeaders($response))->toBe([
            'Cache-Control' => 'immutable, max-age=31536000, public',
            'Pragma' => null,
            'Expires' => null,
            'ETag' => null,
            'Last-Modified' => streamedMediaLastModified($this->stored, $this->{$file}),
            'Accept-Ranges' => null,
            'Content-Type' => $type,
            'Content-Length' => (string) strlen($this->files[$this->{$file}]),
            'X-Content-Type-Options' => 'nosniff',
        ])
            ->and($response->streamedContent())->toBe($this->files[$this->{$file}]);
    })->with([
        'logo' => ['logo', 'image/png'],
        'icon' => ['icon', 'image/webp'],
    ]);

    test('HEAD sends the headers without reading the file', function () {
        $response = $this->call('HEAD', $this->page->url())
            ->assertOk()
            ->assertHeader('Content-Length', (string) strlen('page-bytes'))
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        expect($response->streamedContent())->toBe('')
            ->and($this->disk->calls)->toBe(['size' => 1, 'lastModified' => 1]);
    });

    test('a missing file is a 404', function () {
        $this->stored->delete(['pages/page.png', 'covers/cover.png', $this->logo]);

        $this->get($this->page->url())->assertNotFound();
        $this->get(route('media.series', [$this->series, 'cover']))->assertNotFound();
        $this->get(route('branding', ['file' => basename($this->logo)]))->assertNotFound();

        $this->series->update(['cover_path' => null, 'cover_thumbnail_path' => null]);
        $this->disk->calls = [];
        $this->get(route('media.series', [$this->series, 'thumbnail']))->assertNotFound();

        expect($this->disk->calls)->toBe([]);
    });

    test('a key that is not plainly inside the disk is a 404 before any storage call', function (string $key) {
        $media = app(MediaDelivery::class);

        expect(fn () => $media->protectedFile($key))->toThrow(NotFoundHttpException::class)
            ->and(fn () => $media->immutableFile($key, 'image/png'))->toThrow(NotFoundHttpException::class)
            ->and($this->disk->calls)->toBe([]);
    })->with([
        'parent segment' => ['../x.png'],
        'parent segment inside' => ['pages/../../x.png'],
        'encoded parent segment' => ['%2e%2e/x.png'],
        'double-encoded parent segment' => ['%252e%252E/x.png'],
        'current segment' => ['pages/./page.png'],
        'absolute' => ['/abs.png'],
        'encoded absolute' => ['%2Fabs.png'],
        'backslash' => ['a\\b.png'],
        'NUL' => ["pages/a\0b.png"],
        'newline' => ["pages/a\nb.png"],
        'encoded NUL' => ['pages/a%00b.png'],
        'empty segment' => ['pages//page.png'],
        'trailing slash' => ['pages/page.png/'],
        'empty' => [''],
        'longer than 1,024 bytes' => [str_repeat('a', 2048).'.png'],
    ]);

    test('a stored page path that climbs out of the disk is a 404 before any storage call', function () {
        $this->page->update(['image_path' => '../outside.png']);

        $this->get($this->page->url())->assertNotFound();

        expect($this->disk->calls)->toBe([]);
    });

    test('a page or cover that is not a known image type is a 404 before any storage call', function () {
        $this->stored->put('pages/page.html', '<script>alert(1)</script>');
        $this->page->update(['image_path' => 'pages/page.html']);
        $this->series->update(['cover_path' => 'covers/cover']);
        $this->disk->calls = [];

        $this->get($this->page->url())->assertNotFound();
        $this->get(route('media.series', [$this->series, 'cover']))->assertNotFound();

        expect($this->disk->calls)->toBe([]);
    });

    test('a denied page image is a 404 that asks storage nothing', function () {
        $this->chapter->update(['status' => Chapter::STATUS_DRAFT, 'published_at' => null]);
        $this->get($this->page->url())->assertNotFound();

        $this->chapter->update(['status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute()]);
        streamedMediaMembersOnly($this->chapter);
        $this->get($this->page->url())->assertNotFound();

        $this->series->update(['is_public' => false]);
        $this->get($this->page->url())->assertNotFound();
        $this->get(route('media.series', [$this->series, 'cover']))->assertNotFound();

        $this->series->update(['is_public' => true, 'content_rating' => 'mature']);
        $this->get($this->page->url())->assertRedirect(route('mature.confirmation'));

        expect($this->disk->calls)->toBe([]);

        $member = User::factory()->create();
        $member->assignRole('Member');
        $response = $this->actingAs($member)
            ->withSession([MatureContentAccess::CONFIRMED_SESSION_KEY => true])
            ->get($this->page->url())
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

        expect($response->streamedContent())->toBe('page-bytes');
    });

    test('a large file streams in bounded memory', function () {
        $megabyte = str_repeat('k', 1024 * 1024);
        $source = tmpfile();
        $expected = hash_init('sha256');
        for ($i = 0; $i < 20; $i++) {
            fwrite($source, $megabyte);
            hash_update($expected, $megabyte);
        }
        rewind($source);
        $this->stored->writeStream('pages/large.webp', $source);
        fclose($source);
        unset($megabyte);
        $this->page->update(['image_path' => 'pages/large.webp']);

        $response = $this->get($this->page->url())
            ->assertOk()
            ->assertHeader('Content-Length', (string) (20 * 1024 * 1024));

        $sent = hash_init('sha256');
        $bytes = 0;
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        ob_start(function (string $chunk) use ($sent, &$bytes): string {
            hash_update($sent, $chunk);
            $bytes += strlen($chunk);

            return '';
        }, 65536);
        $response->baseResponse->sendContent();
        ob_end_flush();
        $growth = memory_get_peak_usage() - $before;

        expect($bytes)->toBe(20 * 1024 * 1024)
            ->and(hash_final($sent))->toBe(hash_final($expected))
            ->and($growth)->toBeLessThan(8 * 1024 * 1024);
    });
}

/** Every header a media response's caching and content handling depends on. */
function streamedMediaHeaders(TestResponse $response): array
{
    return collect(['Cache-Control', 'Pragma', 'Expires', 'ETag', 'Last-Modified', 'Accept-Ranges', 'Content-Type', 'Content-Length', 'X-Content-Type-Options'])
        ->mapWithKeys(fn (string $name) => [$name => $response->headers->get($name)])
        ->all();
}

function streamedMediaLastModified(FilesystemAdapter $disk, string $file): string
{
    return gmdate('D, d M Y H:i:s', $disk->lastModified($file)).' GMT';
}

/** Enables the bundled Members-only plugin and locks a chapter to members. */
function streamedMediaMembersOnly(Chapter $chapter): void
{
    config()->set('koma.paths.plugins', base_path('plugins'));
    app()->forgetInstance(PluginManager::class);
    expect(app(PluginManager::class)->enable('members-only'))->toBeTrue();

    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginCapabilities::class);
    app()->forgetInstance(PluginRoutes::class);
    app(PluginManager::class)->boot();

    app(MembersOnlyChapters::class)->set($chapter, true);
}
