<?php

use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsConfigBridge;
use App\Models\Chapter;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use App\Support\MatureContentAccess;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use KomaEngine\KomaAds\Ad;

/*
 * What readers get: which ads, in which spots, on which pages and days.
 */

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(fn () => komaAdsSite());

$reader = fn (Chapter $chapter): string => route('reader', [$chapter->series, $chapter->displayNumber()]);

test('an ad shows in the spots chosen for it, and in no other', function () use ($reader) {
    $chapter = komaAdsChapter(3);
    $pages = fn (): array => array_map(
        fn (string $url): array => array_column(komaAdsOn($url), 0),
        [route('home'), route('browse'), route('series.show', $chapter->series), $reader($chapter)],
    );

    expect($pages())->toBe([[], [], [], []]);

    $ad = komaAd();
    expect($pages())->toBe([
        ['header', 'home', 'footer'],
        ['header', 'browse', 'footer'],
        ['header', 'series', 'footer'],
        // The template of the first two comes after the page itself.
        ['reader-after', 'reader-before', 'reader-between'],
    ]);

    foreach (array_keys(Ad::SPOTS) as $spot) {
        $ad->update(['spots' => [$spot]]);
        expect(array_values(array_unique(array_merge(...$pages()))))->toBe([$spot]);
    }
});

test('its code reaches the page exactly as it was pasted', function () use ($reader) {
    $code = "<!-- Network \"A\" & sons -->\n<script async src=\"https://ads.example/x.js?a=1&b=2\"></script>\n<ins data-ad='{\"slot\":\"1\"}'></ins>\n<script>if (1 < 2 && !window.q) { window.q = \"</\" + \"p>\"; }</script>";
    komaAd(['code' => $code]);
    $chapter = komaAdsChapter(2);

    foreach ([route('home') => 3, route('browse') => 3, route('series.show', $chapter->series) => 3, $reader($chapter) => 3] as $url => $times) {
        expect(substr_count(komaAdsPage($url), "<div class=\"koma-ad\">$code</div>"))->toBe($times);
    }
});

test('the reserved height is kept free, and only then', function () {
    komaAd(['spots' => ['home'], 'height' => 250]);
    expect(komaAdsPage(route('home')))->toContain('<div class="koma-ad" style="min-height: 250px">');

    Ad::query()->update(['height' => null]);
    expect(komaAdsPage(route('home')))->toContain('<div class="koma-ad">');
});

test('between pages it shows after the chosen page, and then as often as chosen', function (int $after, ?int $every, array $expected) use ($reader) {
    komaAd(['spots' => ['reader-between'], 'after_page' => $after, 'every_pages' => $every]);
    $html = komaAdsPage($reader(komaAdsChapter(9)));

    preg_match_all('/<template data-after-page="(\d+)">/', $html, $found);
    expect(array_map(intval(...), $found[1]))->toBe($expected);
})->with([
    'once, after page 3' => [3, null, [3]],
    'after page 1, then every 3' => [1, 3, [1, 4, 7]],
    'after page 2, then every page' => [2, 1, [2, 3, 4, 5, 6, 7, 8]],
    'never below the last page' => [9, 1, []],
    'the chapter is shorter' => [12, 2, []],
]);

test('between pages, no ad comes again until the others had their turn', function () use ($reader) {
    foreach (['One', 'Two', 'Three'] as $name) {
        komaAd(['name' => $name, 'spots' => ['reader-between'], 'every_pages' => 1]);
    }
    // Joins in after page 5.
    komaAd(['name' => 'Late', 'spots' => ['reader-between'], 'after_page' => 5, 'every_pages' => 1]);
    $url = $reader(komaAdsChapter(13));

    foreach (range(1, 10) as $visit) {
        $shown = array_map(fn (array $spot): string => implode('+', $spot[1]), komaAdsOn($url));
        expect($shown)->toHaveCount(12)
            ->and(array_unique(array_slice($shown, 0, 3)))->toHaveCount(3)
            ->and($shown[3])->toBe($shown[0])
            ->and($shown[4])->toBe('Late')
            ->and(array_unique(array_slice($shown, 4, 4)))->toHaveCount(4)
            ->and(array_slice($shown, 8, 4))->toBe(array_slice($shown, 4, 4));
    }
});

test('ads that share a place take turns there, wherever else they show', function (array $spots, string $shared) use ($reader) {
    komaAd(['name' => 'Everywhere', 'spots' => $spots]);
    komaAd(['name' => 'Here', 'spots' => [$shared]]);
    $url = str_starts_with($shared, 'reader-') ? $reader(komaAdsChapter(2)) : route('home');
    $seen = [];

    // One of the two would be missing from 40 visits once in 500 billion runs.
    foreach (range(1, 40) as $visit) {
        $seen[] = array_column(komaAdsOn($url), 1, 0)[$shared][0];
    }
    expect(array_unique($seen))->toHaveCount(2);
})->with([
    [['header', 'home', 'footer'], 'header'],
    [['header', 'home', 'footer'], 'home'],
    [['header', 'home', 'footer'], 'footer'],
    [['reader-after', 'reader-before', 'reader-between'], 'reader-between'],
]);

test('pages that may not have ads have none', function (string $url) {
    komaAd();
    $this->actingAs(komaAdsUser('Member'));

    expect(komaAdsOn($url))->toBe([]);
})->with([
    'account' => fn () => route('account'),
    'age check' => fn () => route('mature.confirmation'),
]);

test('sign-in, sign-up, and missing pages have none', function () {
    komaAd();

    foreach ([route('login') => 200, route('register') => 200, '/nothing-here' => 404] as $url => $answer) {
        expect(komaAdsPage($url, $answer))->not->toContain('koma-ad');
    }
});

test('the locked-chapter page has none, and the open chapter beside it does', function () use ($reader) {
    komaAd();
    $locked = komaAdsChapter(2);
    $open = Chapter::create(['series_id' => $locked->series_id, 'number' => 2, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute()]);
    $open->pages()->create(['sort_order' => 1, 'image_path' => 'pages/open.webp', 'width' => 8, 'height' => 12]);
    Hook::addFilter('chapter.access', fn (ChapterAccessDecision $decision, Chapter $chapter) => $chapter->is($locked) ? $decision->deny('members_only', 'Members only.') : $decision);

    $html = komaAdsPage($reader($locked), 403);
    expect($html)->toContain('Members only.')->not->toContain('koma-ad')
        ->and(komaAdsOn($reader($open)))->not->toBe([]);
});

test('a chapter preview has none, even with ads on for the team', function () {
    komaAd();
    app(Settings::class)->set('plugin.koma-ads.show_to_staff', true);
    $chapter = komaAdsChapter(2);
    $chapter->update(['status' => Chapter::STATUS_DRAFT, 'published_at' => null]);

    $html = $this->actingAs(komaAdsUser('Administrator'))->get(route('admin.series.chapters.preview', [$chapter->series, $chapter]))->assertOk()->getContent();
    expect($html)->not->toContain('koma-ad');
});

test('anyone who can open the admin sees none until that is turned on; members always do', function (string $role, bool $staff) use ($reader) {
    komaAd();
    $chapter = komaAdsChapter(2);
    $urls = [route('home'), route('browse'), route('series.show', $chapter->series), $reader($chapter)];
    $this->actingAs(komaAdsUser($role));

    foreach ($urls as $url) {
        expect(komaAdsOn($url) === [])->toBe($staff);
    }

    app(Settings::class)->set('plugin.koma-ads.show_to_staff', true);
    foreach ($urls as $url) {
        expect(komaAdsOn($url))->not->toBe([]);
    }
})->with([
    ['Administrator', true], ['Editor', true], ['Uploader', true], ['Moderator', true], ['Member', false],
]);

test('mature series have none unless the ad allows it, and so do lists that may name them', function () use ($reader) {
    $mature = komaAdsChapter(2, ['title' => 'Night Harbor', 'slug' => 'night-harbor', 'content_rating' => 'mature']);
    $safe = komaAdsChapter(2);
    $ad = komaAd();
    $lists = [route('home'), route('browse')];
    $ofMature = [route('series.show', $mature->series), $reader($mature)];
    $ofSafe = [route('series.show', $safe->series), $reader($safe)];
    $filled = fn (array $urls): array => array_map(fn (string $url): bool => komaAdsOn($url) !== [], $urls);

    // Before the age check, the lists leave mature series out.
    expect($filled($lists))->toBe([true, true])->and($filled($ofSafe))->toBe([true, true]);

    $this->withSession([MatureContentAccess::CONFIRMED_SESSION_KEY => true]);
    expect($filled($lists))->toBe([false, false])
        ->and($filled($ofMature))->toBe([false, false])
        ->and($filled($ofSafe))->toBe([true, true]);

    $ad->update(['on_mature' => true]);
    expect($filled([...$lists, ...$ofMature, ...$ofSafe]))->toBe(array_fill(0, 6, true));
});

test('the first and last day are days of the site, wherever its clock is', function (string $zone, string $before, string $first, string $last, string $after) {
    app(Settings::class)->set('timezone', $zone);
    app(SettingsConfigBridge::class)->apply();
    komaAd(['spots' => ['home'], 'starts_on' => '2027-03-10', 'ends_on' => '2027-03-12']);

    foreach ([[$before, false, 'scheduled'], [$first, true, 'running'], [$last, true, 'running'], [$after, false, 'ended']] as [$time, $shows, $state]) {
        $this->travelTo(new DateTimeImmutable($time));
        expect(komaAdsOn(route('home')) !== [])->toBe($shows, $time)
            ->and(Ad::query()->sole()->state())->toBe($state);
    }
})->with([
    'UTC' => ['UTC', '2027-03-09T23:59:59Z', '2027-03-10T00:00:00Z', '2027-03-12T23:59:59Z', '2027-03-13T00:00:00Z'],
    'Tokyo, nine hours ahead' => ['Asia/Tokyo', '2027-03-09T14:59:59Z', '2027-03-09T15:00:00Z', '2027-03-12T14:59:59Z', '2027-03-12T15:00:00Z'],
    'Los Angeles, eight hours behind' => ['America/Los_Angeles', '2027-03-10T07:59:59Z', '2027-03-10T08:00:00Z', '2027-03-13T07:59:59Z', '2027-03-13T08:00:00Z'],
]);

test('one open end is enough', function (array $days, bool $shows) {
    $this->travelTo(new DateTimeImmutable('2027-03-10T12:00:00Z'));
    komaAd($days + ['spots' => ['home']]);

    expect(komaAdsOn(route('home')) !== [])->toBe($shows);
})->with([
    [['starts_on' => '2027-03-10'], true], [['starts_on' => '2027-03-11'], false],
    [['ends_on' => '2027-03-10'], true], [['ends_on' => '2027-03-09'], false],
]);

test('an ad that is off or deleted is gone from the next page', function () {
    $ad = komaAd(['spots' => ['home']]);
    $shows = fn (): bool => komaAdsOn(route('home')) !== [];

    expect($shows())->toBeTrue();
    $ad->update(['enabled' => false]);
    expect($shows())->toBeFalse();
    $ad->update(['enabled' => true]);
    expect($shows())->toBeTrue();
    $ad->delete();
    expect($shows())->toBeFalse();
});

test('nothing shows while advertising is off in Settings', function () use ($reader) {
    komaAd();
    $chapter = komaAdsChapter(2);
    app(Settings::class)->set('community_ads_enabled', false);

    foreach ([route('home'), route('browse'), route('series.show', $chapter->series), $reader($chapter)] as $url) {
        expect(komaAdsPage($url))->not->toContain('koma-ad')->not->toContain('community-slot');
    }
});

test('another plugin\'s ads in the same spot stay', function () {
    komaAd(['spots' => ['home']]);
    Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot): Htmlable => $slot === 'home' ? new HtmlString('<b>ad:Earlier</b>'.$content->toHtml()) : $content, 1);
    Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot): Htmlable => $slot === 'home' ? new HtmlString($content->toHtml().'<b>ad:Later</b>') : $content, 99);

    expect(komaAdsOn(route('home')))->toBe([['home', ['Earlier', 'Banner', 'Later']]]);
});

test('a long chapter costs one query for the ads, and an ad-free one none', function () use ($reader) {
    komaAd(['every_pages' => 1]);
    $url = $reader(komaAdsChapter(60));
    $asked = function () use ($url): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($url)->assertOk();

        return count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'koma_ads')));
    };

    expect($asked())->toBe(1);
    $this->actingAs(komaAdsUser('Editor'));
    expect($asked())->toBe(0);
});
