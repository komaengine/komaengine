<?php

use App\Engine\Hooks\HookManager;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\Chapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use KomaEngine\KomaAds\Ad;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\StripeCredentials;

/*
 * Koma Ads as a plugin: a directory package that is found, enabled, disabled,
 * and used beside Premium Chapters.
 */

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

test('it is found where a directory install puts it, disabled, and needs 1.5.0', function () {
    $plugins = app(PluginManager::class);
    $plugin = $plugins->all()['koma-ads'] ?? null;

    expect($plugin)->not->toBeNull()
        ->and($plugin['source'])->toBe('installed')
        ->and($plugin['compatible'])->toBeTrue()
        ->and($plugin['enabled'])->toBeFalse()
        ->and(File::isDirectory($plugins->path('koma-ads')))->toBeFalse();

    config(['koma.version' => '1.4.3']);
    app()->forgetInstance(PluginManager::class);
    expect(app(PluginManager::class)->all()['koma-ads']['compatible'])->toBeFalse()
        ->and(app(PluginManager::class)->enable('koma-ads'))->toBeFalse();
});

test('its manifest meets the directory\'s rules', function () {
    $root = app(PluginManager::class)->installedPath('koma-ads');
    $manifest = json_decode(File::get($root.'/plugin.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($manifest['slug'])->toBe(basename($root))
        ->and($manifest['version'])->toBe('1.0.0')
        ->and($manifest['requires'])->toBe(['koma' => '1.5.0', 'php' => '8.3.0'])
        ->and($manifest['author'])->toBe('KomaEngine')
        // It closes no chapter, so a failure must not lock any.
        ->and($manifest)->not->toHaveKey('guards_access')
        ->and(File::isFile($root.'/'.$manifest['entry']))->toBeTrue()
        ->and(File::exists($root.'/LICENSE'))->toBeTrue()
        ->and(File::exists($root.'/README.md'))->toBeTrue();
});

test('nothing changes until it is enabled', function () {
    app(Settings::class)->setMany(['installed_at' => now()->toIso8601String(), 'community_ads_enabled' => true]);

    $this->get(route('home'))->assertOk()->assertDontSee('community-slot', false);
    expect(Schema::hasTable('plugin_koma_ads_ads'))->toBeFalse()
        ->and(app(HookManager::class)->hasFilter('monetization.slot'))->toBeFalse();
});

test('disabling it keeps the ads, and enabling it again brings them back', function () {
    komaAdsSite();
    komaAd();
    app(PluginManager::class)->disable('koma-ads');
    expect(DB::table('plugin_koma_ads_ads')->count())->toBe(1);

    app()->forgetInstance(PluginManager::class);
    expect(app(PluginManager::class)->isEnabled('koma-ads'))->toBeFalse()
        ->and(app(PluginManager::class)->enable('koma-ads'))->toBeTrue()
        ->and(Ad::query()->count())->toBe(1);
});

test('the menu shows where you are on the pages it does not list', function () {
    komaAdsSite();
    $banner = komaBanner();
    $this->actingAs(komaAdsUser('Administrator'));

    foreach ([route('admin.plugin.koma-ads.edit', komaAd()->id), route('admin.plugin.koma-ads.edit-banner', $banner->id), route('admin.plugin.koma-ads.counts', $banner->id)] as $page) {
        expect($this->get($page)->assertOk()->getContent())->toMatch('/data-nav-submenu="ads"\s+data-nav-mode="inline"/')
            ->toMatch('#aria-current="page"[^>]*>\s*All ads#');
    }
});

test('all it uses of KomaEngine is in the plugin guide', function () {
    $used = [];
    foreach (['src', 'resources'] as $directory) {
        foreach (File::allFiles(app(PluginManager::class)->installedPath("koma-ads/$directory")) as $file) {
            preg_match_all('/App\\\\[\\\\\w]*\\\\(\w+)|Koma::(\w+)|->can\(\'([\w-]+)|@can\(\'([\w-]+)|CAPABILITY = \'(\w+)|route\(\'(admin\.settings)|config\(\'(koma\.\w+)|setting\(\'(\w+)|addFilter\(\'([\w.]+)/', $file->getContents(), $found);
            array_push($used, ...array_filter(array_merge(...array_slice($found, 1))));
        }
    }
    $used = array_values(array_unique($used));
    $guide = File::get(base_path('docs/plugin-development.md'));

    expect($used)->toContain('Hook', 'Koma', 'PluginSettings', 'plugins', 'access-admin', 'configure_monetization', 'manage_settings', 'admin.settings', 'koma.docs_url', 'community_ads_enabled', 'monetization.slot', 'admin.menu')
        ->and(array_values(array_filter($used, fn (string $name): bool => ! str_contains($guide, $name))))->toBe([]);
});

test('beside Premium Chapters, both work and a locked chapter has no ads', function () {
    komaAdsSite('premium-chapters');
    komaAd();
    $paid = komaAdsChapter(3);
    $free = Chapter::create(['series_id' => $paid->series_id, 'number' => 2, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute()]);
    $free->pages()->create(['sort_order' => 1, 'image_path' => 'pages/free.webp', 'width' => 8, 'height' => 12]);
    app(Settings::class)->set('plugin.premium-chapters.currency', 'usd');
    StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, 'plain-fixture-secret-wxyz');
    ChapterPrice::create(['chapter_id' => $paid->id, 'price' => 199, 'currency' => 'usd']);

    $locked = $this->actingAs(komaAdsUser('Member'))->get(route('reader', [$paid->series, 1]))->assertForbidden()->getContent();
    expect($locked)->toContain('Buy this chapter for USD 1.99')->not->toContain('koma-ad')->not->toContain('data-page-index')
        ->and(komaAdsOn(route('reader', [$free->series, 2])))->toBe([['reader-after', ['Banner']], ['reader-before', ['Banner']]])
        ->and(array_column(komaAdsOn(route('series.show', $paid->series)), 0))->toBe(['header', 'series', 'footer']);

    $this->actingAs(komaAdsUser('Administrator'));
    foreach ([route('admin.plugin.koma-ads.ads'), route('admin.plugin.premium-chapters.sales')] as $url) {
        $this->get($url)->assertOk();
    }
});
