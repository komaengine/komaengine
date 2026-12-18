<?php

use App\Engine\Settings\Settings;
use App\Media\MediaCdn;
use App\Models\Page;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use Tests\Support\CountingDisk;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

/*
 * With a CDN in front of media (KomaEngine S12), tries to get a paid page
 * into the CDN or onto a CDN URL: a paid page is always linked on the site,
 * for every viewer, and its image is never shareable. KOMA_TEST_MEDIA=s3
 * runs the same tests on the S3 test server.
 */

const PREMIUM_CDN = 'https://cdn.premium.test';

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
    enablePremiumChapters();
    $this->site = seedPremiumSite();

    Storage::disk('media')->put('pages/tide-1.jpg', 'free-bytes');
    $this->freePage = Page::create(['chapter_id' => $this->site->free->id, 'sort_order' => 1, 'image_path' => 'pages/tide-1.jpg']);

    config(['filesystems.media_cdn_url' => PREMIUM_CDN, 'filesystems.media_cdn_from_environment' => false]);
});

/** A paid page's URL as the given viewer's pages would link it. */
function premiumCdnLinked(?User $viewer, Page $page): string
{
    $viewer ? test()->actingAs($viewer) : auth()->logout();
    app()->forgetScopedInstances();

    return $page->fresh()->url();
}

function premiumCdnPrivate(TestResponse $response): void
{
    $cacheControl = (string) $response->headers->get('Cache-Control');

    expect($cacheControl)->toContain('private')->toContain('no-store')->not->toContain('public');
}

test('a paid page is linked on the site for every viewer, never on the CDN', function () {
    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->buyer, $this->site->paid));
    $origin = pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]);

    foreach ([null, $this->site->reader, $this->site->buyer, $this->site->editor] as $viewer) {
        expect(premiumCdnLinked($viewer, $this->site->pages[0]))->toBe($origin);
    }

    // The free chapter and the cover are public to everyone.
    expect($this->freePage->url())->toStartWith(PREMIUM_CDN.'/media/')
        ->and($this->site->series->fresh()->coverUrl())->toBeNull();
});

test('the reader links a buyer\'s and an editor\'s paid pages on the site', function () {
    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->buyer, $this->site->paid));

    foreach ([$this->site->buyer, $this->site->editor] as $viewer) {
        app()->forgetScopedInstances();
        $html = $this->actingAs($viewer)->get(premiumReaderUrl($this->site->paid))->assertOk()->getContent();

        expect($html)->toContain(e(pageUrl($this->site->series, $this->site->paid, $this->site->pages[0])))
            ->not->toContain(PREMIUM_CDN.'/media/series/ink-harbor/chapters/'.$this->site->paid->id);
    }

    app()->forgetScopedInstances();
    auth()->logout();
    $locked = $this->get(premiumReaderUrl($this->site->paid))->assertForbidden()->getContent();
    expect($locked)->not->toContain(paidPagePath($this->site));
});

test('what a CDN gets for a paid page is a private 404 that asks storage nothing', function () {
    Storage::set('media', $disk = CountingDisk::wrap(Storage::disk('media')));
    $page = pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]);

    foreach ([$page, PREMIUM_CDN.parse_url($page, PHP_URL_PATH).'?v=0123456789ab'] as $url) {
        foreach (['GET', 'HEAD'] as $method) {
            premiumCdnPrivate($this->call($method, $url)->assertNotFound());
        }
    }

    // A CDN that forwards a reader's cookies gets nothing more.
    premiumCdnPrivate($this->actingAs($this->site->reader)->get($page)->assertNotFound());

    expect($disk->calls)->toBe([]);
});

test('a buyer\'s and an editor\'s paid page is private, no-store, without shared caching', function () {
    app(Entitlements::class)->grantFromCheckout(paidSession($this->site->buyer, $this->site->paid));
    $page = pageUrl($this->site->series, $this->site->paid, $this->site->pages[0]);

    foreach ([$this->site->buyer, $this->site->editor] as $viewer) {
        app()->forgetScopedInstances();
        $image = $this->actingAs($viewer)->get($page)->assertOk();

        expect($image->streamedContent())->toBe('page-bytes-1')
            ->and($image->headers->get('Cache-Control'))->toBe('max-age=0, no-store, private')
            ->and($image->headers->get('Pragma'))->toBe('no-cache');
    }
});

test('a free chapter\'s pages and the cover may be shared', function () {
    Storage::disk('media')->put('covers/ink.jpg', 'cover-bytes');
    $this->site->series->update(['cover_path' => 'covers/ink.jpg']);

    foreach ([$this->freePage->url(), $this->site->series->fresh()->coverUrl()] as $url) {
        expect($url)->toStartWith(PREMIUM_CDN.'/');

        $response = $this->get(parse_url($url, PHP_URL_PATH))->assertOk();
        expect($response->headers->get('Cache-Control'))->toBe('max-age='.MediaCdn::MAX_AGE.', public')
            ->and($response->headers->getCookies())->toBe([]);
    }
});

test('a paid chapter is shared only once its free date has passed', function () {
    ChapterPrice::query()->whereKey($this->site->paid->id)->update(['free_from' => now()->addMinute()]);
    app()->forgetScopedInstances();
    $page = $this->site->pages[0];

    expect($page->fresh()->url())->toBe(pageUrl($this->site->series, $this->site->paid, $page));
    premiumCdnPrivate($this->get(pageUrl($this->site->series, $this->site->paid, $page))->assertNotFound());

    $this->travel(2)->minutes();
    app()->forgetScopedInstances();

    expect($page->fresh()->url())->toStartWith(PREMIUM_CDN.'/');
    $open = $this->get(parse_url($page->fresh()->url(), PHP_URL_PATH))->assertOk();
    expect($open->headers->get('Cache-Control'))->toBe('max-age='.MediaCdn::MAX_AGE.', public');
});

test('a free chapter made paid is linked on the site at once, and its pages are a private 404 for guests', function () {
    $readerUrl = premiumReaderUrl($this->site->free);
    $cdnUrl = $this->freePage->url();
    expect($cdnUrl)->toStartWith(PREMIUM_CDN.'/')
        ->and($this->get($readerUrl)->assertOk()->getContent())->toContain(e($cdnUrl));

    ChapterPrice::create(['chapter_id' => $this->site->free->id, 'price' => 99, 'currency' => 'usd']);
    app()->forgetScopedInstances();

    $origin = pageUrl($this->site->series, $this->site->free, $this->freePage);
    expect($this->freePage->fresh()->url())->toBe($origin);

    $locked = $this->get($readerUrl)->assertForbidden()->getContent();
    expect($locked)->not->toContain('/chapters/'.$this->site->free->id.'/pages/')
        ->not->toContain(PREMIUM_CDN);

    // The CDN's next request, and a guest's, are refused and not cacheable.
    premiumCdnPrivate($this->get($origin)->assertNotFound());
    premiumCdnPrivate($this->get(PREMIUM_CDN.parse_url($cdnUrl, PHP_URL_PATH).'?'.parse_url($cdnUrl, PHP_URL_QUERY))->assertNotFound());
});

test('a crashed module keeps every page off the CDN', function () {
    Exceptions::fake();
    Schema::drop('plugin_premium_chapters_chapter_prices');
    app()->forgetScopedInstances();
    $origin = pageUrl($this->site->series, $this->site->free, $this->freePage);

    expect($this->freePage->fresh()->url())->toBe($origin);
    premiumCdnPrivate($this->get($origin)->assertNotFound());
    Exceptions::assertReported(QueryException::class);
});
