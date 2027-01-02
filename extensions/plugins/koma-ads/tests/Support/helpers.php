<?php

use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginManager;
use App\Engine\Plugins\PluginRoutes;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\BannerImage;
use KomaEngine\KomaAds\Totals;
use Livewire\Livewire;

/** Enable the plugin as the Plugins screen does, then boot it as the next request would. */
function enableKomaAds(string ...$others): void
{
    foreach (['koma-ads', ...$others] as $slug) {
        expect(app(PluginManager::class)->enable($slug))->toBeTrue();
    }

    foreach ([PluginManager::class, PluginCapabilities::class, PluginRoutes::class] as $service) {
        app()->forgetInstance($service);
    }
    app(PluginManager::class)->boot();
    expect(app(PluginManager::class)->failures())->toBe([]);

    app()->call((new ReflectionProperty(RouteServiceProvider::class, 'alwaysLoadRoutesUsing'))->getValue());
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();
}

/** An installed site with advertising on, and the plugin enabled. */
function komaAdsSite(string ...$others): void
{
    // A Livewire page in an earlier test would add its assets to the next page fetched.
    Livewire::flushState();
    Storage::fake('media');
    test()->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'active_theme' => 'aozora',
        'installed_at' => now()->toIso8601String(),
        'community_ads_enabled' => true,
        'enabled_plugins' => [],
    ]);
    app(ThemeManager::class)->registerViews();
    enableKomaAds(...$others);
}

/** @param  array<string, mixed>  $with */
function komaAd(array $with = []): Ad
{
    $name = $with['name'] ?? 'Banner';

    return Ad::create($with + [
        'name' => $name, 'code' => "<b>ad:$name</b>", 'spots' => array_keys(Ad::SPOTS), 'after_page' => 1,
    ]);
}

/**
 * A sponsor's banner with an image of its own.
 *
 * @param  array<string, mixed>  $with
 */
function komaBanner(array $with = [], string $color = '#1e3a8a'): Ad
{
    $canvas = imagecreatetruecolor(728, 90);
    imagefill($canvas, 0, 0, (int) hexdec(ltrim($color, '#')));
    $file = tempnam(sys_get_temp_dir(), 'koma-banner');
    imagepng($canvas, $file);

    try {
        return Ad::create($with + BannerImage::store(new UploadedFile($file, 'banner.png', test: true)) + [
            'name' => 'Sponsor', 'link' => 'https://sponsor.example/books?from=koma&x=1', 'alt' => 'Harbor Books',
            'spots' => ['home'], 'after_page' => 1,
        ]);
    } finally {
        unlink($file);
    }
}

/** @return array<string, array{int, int}> day => [views, clicks] */
function komaBannerCounts(Ad $banner): array
{
    return Totals::days($banner)->mapWithKeys(fn (object $day): array => [$day->day => [(int) $day->views, (int) $day->clicks]])->all();
}

function komaAdsUser(string $role): User
{
    return tap(User::factory()->create(), fn (User $user) => $user->assignRole($role));
}

/** @param  array<string, mixed>  $with */
function komaAdsChapter(int $pages = 3, array $with = []): Chapter
{
    $series = Series::create($with + [
        'title' => 'Harbor Lights', 'slug' => 'harbor-lights', 'status' => 'ongoing',
        'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true,
    ]);
    $chapter = Chapter::create([
        'series_id' => $series->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute(),
    ]);
    foreach (range(1, $pages) as $order) {
        Page::create(['chapter_id' => $chapter->id, 'sort_order' => $order, 'image_path' => "pages/{$chapter->id}/$order.webp", 'width' => 8, 'height' => 12]);
    }

    return $chapter;
}

/** One visit to a page. Without the first line, visits within a test would share the ads chosen for the first. */
function komaAdsPage(string $url, int $answer = 200): string
{
    app()->forgetScopedInstances();

    return test()->get($url)->assertStatus($answer)->getContent();
}

/**
 * The filled spots of a page: [spot, the names of the ads in it], in order.
 *
 * @return list<array{string, list<string>}>
 */
function komaAdsOn(string $url): array
{
    preg_match_all('/<aside [^>]*data-community-slot="([a-z-]+)"(.*?)<\/aside>/s', komaAdsPage($url), $spots, PREG_SET_ORDER);

    return array_map(function (array $spot): array {
        preg_match_all('/<b>ad:(.*?)<\/b>/', $spot[2], $names);

        return [$spot[1], $names[1]];
    }, $spots);
}
