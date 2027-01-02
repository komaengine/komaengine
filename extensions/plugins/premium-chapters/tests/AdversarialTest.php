<?php

use App\Community\CommentSpamGuard;
use App\Engine\Hooks\HookManager;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use KomaEngine\PremiumChapters\Entitlements;
use Tests\Support\CountingDisk;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

/*
 * Tries to read a paid chapter without paying, one surface at a time. The
 * ledger's B5 matrix lists each surface with the test that covers it.
 */

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
    enablePremiumChapters();
    $this->site = seedPremiumSite();

    Storage::disk('media')->put('covers/ink.jpg', 'cover-bytes');
    $this->site->series->update(['cover_path' => 'covers/ink.jpg']);

    $this->other = Series::create(['title' => 'Salt Road', 'slug' => 'salt-road', 'content_rating' => 'safe', 'is_public' => true]);
    $this->otherChapter = Chapter::create(['series_id' => $this->other->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay()]);
    Storage::disk('media')->put('pages/salt-1.jpg', 'salt-bytes');
    $this->otherPage = Page::create(['chapter_id' => $this->otherChapter->id, 'sort_order' => 1, 'image_path' => 'pages/salt-1.jpg']);
});

/** The path every page image of the paid chapter starts with. */
function paidPagePath(stdClass $site): string
{
    return "/chapters/{$site->paid->id}/pages/";
}

function pageUrl(Series $series, Chapter $chapter, Page|int $page): string
{
    return route('media.page', [$series, $chapter, $page instanceof Page ? $page->id : $page]);
}

function assertNotShared(TestResponse $response): void
{
    $cacheControl = (string) $response->headers->get('Cache-Control');

    expect($cacheControl)->toContain('private')->not->toContain('public');
}

test('guessed page IDs, and pages addressed through another chapter or series, are 404', function () {
    $lastId = Page::query()->max('id');

    foreach ([null, $this->site->reader] as $viewer) {
        $viewer ? $this->actingAs($viewer) : auth()->logout();

        foreach (range(1, $lastId + 3) as $id) {
            $this->get(pageUrl($this->site->series, $this->site->paid, $id))->assertNotFound();
        }

        foreach ($this->site->pages as $page) {
            // The free chapter and the other series open, but never with this chapter's pages.
            $this->get(pageUrl($this->site->series, $this->site->free, $page))->assertNotFound();
            $this->get(pageUrl($this->other, $this->otherChapter, $page))->assertNotFound();
            $this->get(pageUrl($this->other, $this->site->paid, $page))->assertNotFound();
            $this->call('HEAD', pageUrl($this->site->series, $this->site->paid, $page))->assertNotFound();
        }

        $this->get(pageUrl($this->other, $this->otherChapter, $this->otherPage))->assertOk();
    }
});

test('a buyer reads only the chapter they bought, under its own address', function () {
    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->buyer, $this->site->paid));
    $this->actingAs($this->site->buyer);

    $this->get(pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]))->assertOk();
    $this->get(pageUrl($this->site->series, $this->site->free, $this->site->pages[0]))->assertNotFound();
    $this->get(pageUrl($this->other, $this->otherChapter, $this->site->pages[0]))->assertNotFound();
});

test('series covers and thumbnails are series art and stay public', function () {
    expect($this->get(route('media.series', [$this->site->series, 'cover']))->assertOk()->streamedContent())->toBe('cover-bytes')
        ->and($this->get(route('media.series', [$this->site->series, 'thumbnail']))->assertOk()->streamedContent())->toBe('cover-bytes');
});

test('meta tags, lists, and the neighbouring chapter never name a paid page', function () {
    $responses = [
        'locked page' => $this->get(premiumReaderUrl($this->site->paid))->assertForbidden(),
        'free neighbour' => $this->get(premiumReaderUrl($this->site->free))->assertOk(),
        'series page' => $this->get(route('series.show', $this->site->series))->assertOk(),
        'home' => $this->get(route('home'))->assertOk(),
        'browse' => $this->get(route('browse', ['q' => 'Low Tide']))->assertOk(),
    ];

    foreach ($responses as $response) {
        expect($response->getContent())->not->toContain(paidPagePath($this->site), 'pages/ink-');
    }

    // Open Graph images are the series cover, and the neighbour links to the reader, not to pages.
    $responses['series page']->assertSee('<meta property="og:image" content="'.route('media.series', [$this->site->series, 'cover']).'">', false);
    $responses['free neighbour']->assertSee(premiumReaderUrl($this->site->paid), false);
    expect($responses['locked page']->getContent())->not->toContain('og:image');
});

test('no sitemap, feed, search, or read API exists to list pages', function () {
    foreach (['/sitemap.xml', '/sitemap', '/feed', '/rss', '/atom.xml', '/search?q=Low+Tide'] as $path) {
        $this->get($path)->assertNotFound();
    }

    expect($this->get('/robots.txt')->getContent())->not->toContain('Sitemap');

    $api = collect(app('router')->getRoutes()->getRoutes())->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/'));
    expect($api->flatMap(fn (Route $route): array => $route->methods())->unique()->values()->all())->toBe(['POST']);
});

test('comments on a paid chapter cannot be posted or read without it', function () {
    $proof = fn (): string => app(CommentSpamGuard::class)->issueToken(now()->subSeconds((int) config('koma.comments.minimum_submit_seconds', 2) + 1));
    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->buyer, $this->site->paid));

    $this->actingAs($this->site->buyer)
        ->post(route('comments.chapter.store', [$this->site->series, $this->site->paid->number]), ['body' => 'The lighthouse goes dark on page two.', 'comment_proof' => $proof()])
        ->assertRedirect();
    $this->actingAs($this->site->reader)
        ->post(route('comments.chapter.store', [$this->site->series, $this->site->paid->number]), ['body' => 'Reader without the chapter.', 'comment_proof' => $proof()])
        ->assertNotFound();
    $this->actingAs($this->site->reader)
        ->post(route('comments.chapter.store', [$this->site->series, $this->site->free->number]), ['body' => 'On the free chapter.', 'comment_proof' => $proof()])
        ->assertRedirect();

    expect($this->site->paid->comments()->count())->toBe(1);
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertDontSee('The lighthouse goes dark');
});

test('archive export and the page manager are staff-only', function () {
    foreach ([$this->site->reader, $this->site->moderator] as $viewer) {
        $this->actingAs($viewer)->get(route('admin.series.export', $this->site->series))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.series.chapters.pages', [$this->site->series, $this->site->paid]))->assertForbidden();
    }

    auth()->logout();
    $this->get(route('admin.series.export', $this->site->series))->assertRedirect(route('login'));
});

test('whoever uploaded a paid chapter sees it while it is a draft, and pays like anyone once it is published', function () {
    $uploader = User::factory()->create();
    $uploader->assignRole('Uploader');
    $this->site->paid->forceFill(['uploaded_by' => $uploader->id])->save();
    $page = pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]);
    $preview = route('admin.series.chapters.preview', [$this->site->series, $this->site->paid]);
    $this->actingAs($uploader);

    $this->get(premiumReaderUrl($this->site->paid))->assertForbidden();
    $this->get($page)->assertNotFound();
    $this->get($preview)->assertForbidden();

    $this->site->paid->unpublish();
    $this->get($page)->assertOk();
    $this->get($preview)->assertOk()->assertSee($page, false);
    // Not even the draft of a chapter they bought, for anyone else.
    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->buyer, $this->site->paid));
    $this->actingAs($this->site->buyer)->get($page)->assertNotFound();
    $this->get($preview)->assertForbidden();

    $this->site->paid->publish();
    $this->actingAs($uploader)->get($page)->assertNotFound();
    $this->get($preview)->assertForbidden();
});

test('no paid response can be stored by a shared cache', function () {
    $page = pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]);

    assertNotShared($this->get(premiumReaderUrl($this->site->paid))->assertForbidden());
    assertNotShared($this->get($page)->assertNotFound());

    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->buyer, $this->site->paid));
    $this->actingAs($this->site->buyer);
    assertNotShared($this->get(premiumReaderUrl($this->site->paid))->assertOk());
    $image = $this->get($page)->assertOk();
    assertNotShared($image);
    expect($image->headers->get('Cache-Control'))->toContain('no-store');
});

test('a locked page image is a 404 that asks storage nothing', function () {
    Storage::set('media', $disk = CountingDisk::wrap(Storage::disk('media')));
    $page = pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]);

    foreach ([null, $this->site->reader, $this->site->buyer] as $viewer) {
        $viewer ? $this->actingAs($viewer) : auth()->logout();

        $this->get($page)->assertNotFound();
    }

    expect($disk->calls)->toBe([]);

    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->buyer, $this->site->paid));
    $image = $this->actingAs($this->site->buyer)->get($page)->assertOk();

    expect($image->streamedContent())->toBe('page-bytes-1')
        ->and($image->headers->get('Cache-Control'))->toBe('max-age=0, no-store, private');
});

test('asking for JSON gets the same locked page with no pages', function () {
    $response = $this->getJson(premiumReaderUrl($this->site->paid))->assertForbidden();

    expect($response->getContent())->not->toContain(paidPagePath($this->site))->not->toContain('readerConfig');
});

test('a crashed module locks every chapter it is asked about and says so on the Plugins screen', function () {
    Exceptions::fake();
    Schema::drop('plugin_premium_chapters_chapter_prices');

    foreach ([$this->site->paid, $this->site->free] as $chapter) {
        $this->get(premiumReaderUrl($chapter))
            ->assertForbidden()
            ->assertSee('This chapter cannot be opened right now. Please try again later.')
            ->assertDontSee('this chapter for USD')
            ->assertDontSee('premium-chapters-offer', false);
    }
    $this->get(pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]))->assertNotFound();
    $this->get(route('series.show', $this->site->series))->assertOk();

    expect(app(PluginManager::class)->failures()['premium-chapters']['stage'] ?? null)->toBe('chapter access');
    Exceptions::assertReported(QueryException::class);
});

test('disabling the module opens its chapters to everyone, as documented', function () {
    app(PluginManager::class)->disable('premium-chapters');
    // The next request boots without the module's hooks.
    app()->forgetInstance(HookManager::class);

    $this->get(premiumReaderUrl($this->site->paid))->assertOk()->assertSee(paidPagePath($this->site), false);
    $this->get(pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]))->assertOk();
});
