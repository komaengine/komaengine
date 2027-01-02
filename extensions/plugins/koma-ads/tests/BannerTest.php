<?php

use App\Media\MediaStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\KomaAdsPlugin;
use KomaEngine\KomaAds\Totals;
use Tests\Support\Buckets;

/*
 * Sponsor banners as readers get them: the banner, its image, the way to the
 * sponsor, and what is counted.
 */

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(fn () => komaAdsSite());

$go = fn (Ad $banner): string => route('plugin.koma-ads.go', $banner->id);
$seen = fn (Ad $banner): string => route('plugin.koma-ads.seen', $banner->id);

test('a banner says Sponsored and links through the site, marked as paid for', function () use ($go, $seen) {
    $banner = komaBanner(['alt' => 'Books "&" <b>more</b>']);
    $html = komaAdsPage(route('home'));

    expect(preg_match('/<koma-banner.*?<\/koma-banner>/s', $html, $found))->toBe(1);
    $shown = komaAdsDom($found[0]);
    $link = $shown->getElementsByTagName('a')->item(0);
    $image = $link->getElementsByTagName('img')->item(0);

    expect($shown->getElementsByTagName('small')->item(0)->textContent)->toBe('Sponsored')
        ->and($link->getAttribute('href'))->toBe($go($banner))
        ->and($link->getAttribute('rel'))->toBe('sponsored nofollow noopener')
        ->and($link->getAttribute('target'))->toBe('_blank')
        ->and($image->getAttribute('src'))->toBe($banner->imageUrl())
        ->and($image->getAttribute('alt'))->toBe('Books "&" <b>more</b>')
        ->and([$image->getAttribute('width'), $image->getAttribute('height')])->toBe(['728', '90'])
        ->and($found[0])->toContain('data-seen="'.$seen($banner).'"')
        ->and($html)->not->toContain('sponsor.example');
});

test('the script that counts views is there once for the page and once for the spots placed later', function () {
    komaBanner(['spots' => array_keys(Ad::SPOTS), 'every_pages' => 1]);
    $chapter = komaAdsChapter(5);
    $reader = komaAdsPage(route('reader', [$chapter->series, $chapter->displayNumber()]));
    [$loaded, $later] = explode('<template data-after-page', $reader, 2);

    expect(substr_count(komaAdsPage(route('home')), 'customElements.define'))->toBe(1)
        ->and(substr_count($reader, '<koma-banner'))->toBe(6)
        ->and(substr_count($loaded, 'customElements.define'))->toBe(1)
        ->and(substr_count($later, 'customElements.define'))->toBe(1);
});

test('staff who chose to see ads get the banner without the counting', function () use ($go, $seen) {
    $banner = komaBanner();
    $this->actingAs(komaAdsUser('Uploader'));
    expect(komaAdsPage(route('home')))->not->toContain('<koma-banner');

    App\Support\Koma::plugins()->context(KomaAdsPlugin::SLUG)->settings()->set(KomaAdsPlugin::SHOW_TO_STAFF, true);
    expect(komaAdsPage(route('home')))->toContain('<koma-banner')->not->toContain('data-seen')->not->toContain('customElements');

    $this->post($seen($banner))->assertNoContent();
    $this->get($go($banner))->assertRedirect($banner->link);
    expect(komaBannerCounts($banner))->toBe([]);

    $this->actingAs(komaAdsUser('Member'));
    expect(komaAdsPage(route('home')))->toContain('data-seen')->toContain('customElements');
    $this->post($seen($banner))->assertNoContent();
    expect(array_values(komaBannerCounts($banner)))->toBe([[1, 0]]);
});

test('banners and pasted code take turns', function () {
    komaBanner();
    komaAd(['name' => 'Code', 'spots' => ['home']]);
    $kinds = [];

    // One of the two would be missing from 40 visits once in 500 billion runs.
    foreach (range(1, 40) as $visit) {
        $html = komaAdsPage(route('home'));
        $kinds[] = [str_contains($html, '<koma-banner'), str_contains($html, 'ad:Code')];
    }
    expect(array_unique($kinds, SORT_REGULAR))->toHaveCount(2)->each->toBeIn([[true, false], [false, true]]);
});

test('the image may be kept by browsers for a year, and carries no cookie', function () {
    $banner = komaBanner();
    $answer = $this->get($banner->imageUrl())->assertOk()
        ->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($answer->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=31536000')->toContain('immutable')
        ->and($answer->headers->getCookies())->toBe([])
        ->and(file_get_contents($answer->baseResponse->getFile()->getPathname()))->toBe(Storage::disk('media')->get($banner->image));
});

test('nothing else on the media disk can be fetched that way', function (string $name) {
    Storage::disk('media')->put('plugins/koma-ads/notes.txt', 'x');
    Storage::disk('media')->put('plugins/koma-ads/'.str_repeat('a', 32).'.svg', '<svg/>');
    Storage::disk('media')->put('pages/1/1/001.webp', 'x');

    $this->get("/plugins/koma-ads/image/$name")->assertNotFound();
})->with([
    'notes.txt', '../../pages/1/1/001.webp', '..%2F..%2Fpages%2F1%2F1%2F001.webp', str_repeat('a', 32).'.svg',
    str_repeat('b', 32).'.webp', str_repeat('b', 32).'.webp%0A', '',
]);

test('a click goes to the stored address, whatever the request says', function () use ($go) {
    $banner = komaBanner();

    foreach (['', '?url=https://evil.example', '?link=https://evil.example&to=//evil.example', '?next=javascript:alert(1)'] as $extra) {
        $this->withHeaders(['Sec-Fetch-Dest' => 'document', 'Referer' => 'https://evil.example/', 'X-Forwarded-Host' => 'evil.example'])
            ->get($go($banner).$extra)->assertStatus(302)
            ->assertHeader('Location', 'https://sponsor.example/books?from=koma&x=1')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Cache-Control', 'no-store, private');
    }
    expect(array_values(komaBannerCounts($banner)))->toBe([[0, 4]]);
});

test('what a browser fetches without anybody clicking is not a click', function (string $method, array $headers) use ($go) {
    $banner = komaBanner();
    $this->withHeaders($headers)->call($method, $go($banner), server: $this->transformHeadersToServerVars($headers))->assertRedirect($banner->link);

    expect(komaBannerCounts($banner))->toBe([]);
})->with([
    ['HEAD', []],
    ['GET', ['Sec-Purpose' => 'prefetch;prerender']],
    ['GET', ['Purpose' => 'prefetch']],
    'a picture on another site' => ['GET', ['Sec-Fetch-Dest' => 'image']],
]);

test('views and clicks add up by day of the site, for each banner on its own', function (string $zone, string $first, string $second) use ($go, $seen) {
    config(['app.timezone' => $zone]);
    [$one, $two] = [komaBanner(), komaBanner(['name' => 'Other'])];

    // 23:30 and 00:30 in the site's time zone.
    foreach ([$first => 2, $second => 3] as $time => $times) {
        $this->travelTo(Carbon\CarbonImmutable::parse($time, 'UTC'));
        foreach (range(1, $times) as $time) {
            $this->post($seen($one))->assertNoContent();
        }
        $this->get($go($one));
    }
    $this->post($seen($two))->assertNoContent();

    expect(komaBannerCounts($one))->toBe(['2027-06-02' => [3, 1], '2027-06-01' => [2, 1]])
        ->and(komaBannerCounts($two))->toBe(['2027-06-02' => [1, 0]]);
    $all = Totals::all();
    expect([(int) $all[$one->id]->views, (int) $all[$one->id]->clicks, (int) $all[$two->id]->views])->toBe([5, 2, 1]);
})->with([
    ['UTC', '2027-06-01 23:30', '2027-06-02 00:30'],
    ['Asia/Tokyo', '2027-06-01 14:30', '2027-06-01 15:30'],
    ['America/Los_Angeles', '2027-06-02 06:30', '2027-06-02 07:30'],
]);

test('a banner that is off, not started, or gone does not answer', function (Closure $change) use ($go, $seen) {
    $banner = $change(komaBanner());

    $this->get($go($banner))->assertNotFound();
    $this->post($seen($banner))->assertNotFound();
    expect(Illuminate\Support\Facades\DB::table(Totals::TABLE)->count())->toBe(0);
})->with([
    'off' => [fn (Ad $banner) => tap($banner)->update(['enabled' => false])],
    'not started' => [fn (Ad $banner) => tap($banner)->update(['starts_on' => now()->addDay()->toDateString()])],
    'deleted' => [fn (Ad $banner) => tap($banner)->discard()],
    'pasted code' => [fn () => komaAd()],
]);

test('a page that was open when the last day ended still leads to the sponsor, but adds nothing', function () use ($go, $seen) {
    $banner = komaBanner(['ends_on' => '2027-06-30']);
    $this->travelTo(Carbon\CarbonImmutable::parse('2027-07-01 00:00', config('app.timezone')));

    $this->get($go($banner))->assertRedirect($banner->link);
    $this->post($seen($banner))->assertNoContent();
    expect(komaBannerCounts($banner))->toBe([]);
});

test('the way to the sponsor works even when the click cannot be counted', function () use ($go, $seen) {
    $banner = komaBanner();
    Schema::drop(Totals::TABLE);
    $reports = Illuminate\Support\Facades\Exceptions::fake();

    $this->get($go($banner))->assertRedirect($banner->link);
    $this->post($seen($banner))->assertNoContent();
    $reports->assertReportedCount(2);
});

test('the way to the sponsor is not a page that a reader is sent back to', function () use ($go) {
    $this->get(route('browse'))->assertOk();
    $this->get($go(komaBanner()))->assertRedirect();

    expect(session()->previousUrl())->toBe(route('browse'));
});

test('a banner shows on its days only', function () {
    komaBanner(['starts_on' => '2027-06-01', 'ends_on' => '2027-06-30']);
    $shown = [];
    foreach (['2027-05-31 23:59', '2027-06-01 00:00', '2027-06-30 23:59', '2027-07-01 00:00'] as $time) {
        $this->travelTo(Carbon\CarbonImmutable::parse($time, config('app.timezone')));
        $shown[] = str_contains(komaAdsPage(route('home')), '<koma-banner');
    }
    expect($shown)->toBe([false, true, true, false]);
});

test('one address can only add so much in a minute', function () use ($go, $seen) {
    $banner = komaBanner();
    $answers = ['views' => [], 'clicks' => []];

    foreach (range(1, 62) as $time) {
        $answers['views'][] = $this->post($seen($banner))->getStatusCode();
    }
    // Clicks have a limit of their own, so many views do not use it up.
    foreach (range(1, 31) as $time) {
        $answers['clicks'][] = $this->get($go($banner))->getStatusCode();
    }
    // Over the limit, nobody is kept from the sponsor.
    expect(array_count_values($answers['views']))->toBe([204 => 62])
        ->and(array_count_values($answers['clicks']))->toBe([302 => 31])
        ->and(array_values(komaBannerCounts($banner)))->toBe([[60, 30]]);

    $this->travel(61)->seconds();
    foreach (range(1, 61) as $time) {
        $this->post($seen($banner));
    }
    // One of five other addresses could be in the group that is full, but hardly all.
    foreach (range(1, 5) as $address) {
        $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.$address"])->post($seen($banner))->assertNoContent();
    }
    expect(collect(komaBannerCounts($banner))->sum(0))->toBeGreaterThan(120);
});

test('the limit notes nothing that tells whose address it was', function () use ($go, $seen) {
    $banner = komaBanner();
    $keys = [];
    Illuminate\Support\Facades\Event::listen(Illuminate\Cache\Events\KeyWritten::class, function ($event) use (&$keys): void {
        $keys[] = $event->key;
    });
    $this->post($seen($banner));
    $this->get($go($banner));

    expect(preg_grep('/koma-ads/', $keys))->not->toBeEmpty()->each->toMatch('/\Akoma-ads-(views|clicks)-[0-9a-f]{2}(:timer)?\z/');
});

test('only totals are kept', function () {
    expect(Schema::getColumnListing(Totals::TABLE))->toEqualCanonicalizing(['ad_id', 'day', 'views', 'clicks']);
});

test('a view needs a page of this site: the route has the session and its token check', function () {
    $route = app('router')->getRoutes()->getByName('plugin.koma-ads.seen');

    expect($route->methods())->toBe(['POST'])
        ->and(app('router')->gatherRouteMiddleware($route))->toContain(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
});

test('a banner works from a bucket: stored, sent, and deleted', function () {
    Buckets::useMedia(Buckets::mediaEnvironment());
    $banner = komaBanner();
    $bytes = Storage::disk('media')->get($banner->image);

    expect($banner->image)->toMatch('#\Aplugins/koma-ads/[a-f0-9]{32}\.webp\z#')
        ->and($this->get($banner->imageUrl())->assertOk()->assertHeader('Content-Type', 'image/webp')->streamedContent())->toBe($bytes);

    $banner->discard();
    expect(Storage::disk('media')->exists($banner->image))->toBeFalse();
    $this->get($banner->imageUrl())->assertNotFound();
})->group('s3');

test('a banner survives the move to a bucket', function () {
    $root = sys_get_temp_dir().'/koma-ads-move-'.bin2hex(random_bytes(6));
    $prior = [app()->storagePath(), config()->all()];
    File::ensureDirectoryExists("$root/app/media");
    app()->useStoragePath($root);
    $local = ['driver' => 'local', 'root' => "$root/app/media", 'visibility' => 'private', 'throw' => false];

    try {
        config([
            'filesystems.disks.media' => $local, 'filesystems.media_local' => $local,
            'filesystems.media_managed_by' => MediaStorage::ENVIRONMENT, 'koma.media_migration.settle_seconds' => 0,
            'filesystems.media_bucket' => MediaStorage::diskConfig(Buckets::mediaEnvironment()),
        ]);
        Storage::forgetDisk('media');
        $banner = komaBanner();
        $bytes = Storage::disk('media')->get($banner->image);

        expect(Artisan::call('koma:media:migrate', ['--to' => 'bucket', '--json' => true]))->toBe(0);
        config(['filesystems.disks.media' => config('filesystems.media_bucket')]);
        Storage::forgetDisk('media');
        expect(Artisan::call('koma:media:migrate', ['--finish' => true, '--json' => true]))->toBe(0);
        File::deleteDirectory("$root/app/media");

        expect($this->get($banner->imageUrl())->assertOk()->streamedContent())->toBe($bytes)
            ->and(strlen($bytes))->toBeGreaterThan(50);
    } finally {
        app()->useStoragePath($prior[0]);
        config($prior[1]);
        Storage::forgetDisk('media');
        File::deleteDirectory($root);
    }
})->group('s3');

/** The parsed form of a piece of a page. */
function komaAdsDom(string $html): DOMDocument
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);

    return $document;
}
