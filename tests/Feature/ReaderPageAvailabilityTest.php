<?php

use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Media\PageAvailability;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use Aws\Command;
use Aws\Exception\AwsException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToListContents;
use Tests\Support\CountingDisk;

uses(RefreshDatabase::class);

beforeEach(function () {
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->disk = CountingDisk::wrap(Storage::fake('media'));
    Storage::set('media', $this->disk);

    $this->series = Series::create([
        'title' => 'Counted Pages',
        'slug' => 'counted-pages',
        'reading_direction' => 'ltr',
        'content_rating' => 'safe',
        'is_public' => true,
    ]);
    $this->chapter = Chapter::create([
        'series_id' => $this->series->id,
        'number' => 1,
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subHour(),
    ]);
    // Created out of order, so the reader's own ordering is checked too.
    foreach ([3, 1, 4, 2] as $order) {
        Page::create([
            'chapter_id' => $this->chapter->id,
            'sort_order' => $order,
            'image_path' => "pages/{$this->series->id}/{$this->chapter->id}/00{$order}.webp",
            'width' => 800,
            'height' => 1000 + $order,
            'file_size' => 10,
        ]);
    }
    $this->pages = $this->chapter->pages()->get();

    // Page 2's image is missing from storage.
    foreach ($this->pages as $page) {
        if ($page->sort_order !== 2) {
            $this->disk->put($page->image_path, 'page-bytes');
        }
    }

    $this->disk->calls = [];
});

test('the reader lists the chapter once instead of checking each page', function (string $theme) {
    app(Settings::class)->set('active_theme', $theme);
    app(ThemeManager::class)->registerViews();

    $response = $this->get(route('reader', [$this->series, $this->chapter->displayNumber()]))->assertOk();

    $response->assertSeeInOrder([
        $this->pages[0]->url(), 'width="800" height="1001"',
        'Page 2 is unavailable.',
        $this->pages[2]->url(), 'width="800" height="1003"',
        $this->pages[3]->url(), 'width="800" height="1004"',
    ], false);

    foreach ([1, 3, 4] as $number) {
        $response->assertDontSee("Page {$number} is unavailable.");
    }

    expect($this->disk->calls)->toBe(['files' => 1]);
})->with(['aozora', 'kasai', 'sumi', 'tankobon']);

test('pages kept in more than one folder cost one listing per folder', function () {
    $legacy = Page::create([
        'chapter_id' => $this->chapter->id,
        'sort_order' => 5,
        'image_path' => 'legacy/original.jpg',
    ]);
    $this->disk->put('legacy/original.jpg', 'legacy-bytes');
    $this->disk->calls = [];

    $availability = PageAvailability::of($this->chapter->pages()->get());

    expect($availability->has($legacy))->toBeTrue()
        ->and($availability->has($this->pages[1]))->toBeFalse()
        ->and($this->disk->calls)->toBe(['files' => 2]);
});

test('a listing that fails counts every page as present and logs a fixed warning', function (Throwable $failure) {
    Exceptions::fake();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event;
    });
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('files')->once()->andThrow($failure);

    $availability = PageAvailability::of($this->pages, $disk);

    expect($this->pages->every(fn (Page $page) => $availability->has($page)))->toBeTrue()
        ->and($logged)->toHaveCount(1)
        ->and($logged[0]->level)->toBe('warning')
        ->and($logged[0]->message)->toBe('Media storage could not list a page folder, so every page counts as present.')
        ->and($logged[0]->context)->toBe([
            'directory' => dirname($this->pages[0]->image_path),
            'error' => $failure::class,
            'storage_code' => null,
            'storage_status' => null,
        ])
        // The SDK's message can name the bucket's endpoint, so it is not logged.
        ->and(var_export($logged[0]->context, true))->not->toContain('did not answer');
    Exceptions::assertNothingReported();
})->with([
    'a local disk' => fn () => UnableToListContents::atLocation('pages', false, new RuntimeException('Unreadable folder.')),
    'a bucket' => fn () => new AwsException('The bucket did not answer at http://bucket.example.test.', new Command('ListObjectsV2')),
]);
