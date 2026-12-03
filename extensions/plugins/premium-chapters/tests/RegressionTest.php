<?php

use App\Engine\Hooks\HookManager;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\SeriesDefault;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
});

test('free chapters, the mature gate, hidden series, and unpublished chapters behave as without the module', function () {
    enablePremiumChapters();
    $site = seedPremiumSite();
    $mature = Series::create(['title' => 'Red Lantern', 'slug' => 'red-lantern', 'content_rating' => 'mature', 'is_public' => true]);
    $hidden = Series::create(['title' => 'Back Room', 'slug' => 'back-room', 'content_rating' => 'safe', 'is_public' => false]);
    $chapters = [
        Chapter::create(['series_id' => $mature->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay()]),
        Chapter::create(['series_id' => $hidden->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay()]),
        $draft = Chapter::create(['series_id' => $site->series->id, 'number' => 3, 'status' => Chapter::STATUS_DRAFT]),
    ];
    Storage::disk('media')->put('pages/draft-1.jpg', 'draft-bytes');
    $draftPage = Page::create(['chapter_id' => $draft->id, 'sort_order' => 1, 'image_path' => 'pages/draft-1.jpg']);

    // Everything priced except the free chapter, and the buyer owns all of
    // it: owning a chapter never reaches past what core hides.
    foreach ([$mature, $hidden, $site->series] as $series) {
        SeriesDefault::create(['series_id' => $series->id, 'price' => 499, 'currency' => 'usd']);
    }
    ChapterPrice::create(['chapter_id' => $site->free->id, 'price' => 0]);
    foreach ($chapters as $chapter) {
        Entitlement::create([
            'user_id' => $site->buyer->id, 'kind' => Entitlement::KIND_CHAPTER, 'chapter_id' => $chapter->id,
            'source' => 'staff', 'granted_at' => now(),
        ]);
    }

    $requests = [
        'free chapter, signed out' => [null, premiumReaderUrl($site->free)],
        'free chapter, reader' => [$site->reader, premiumReaderUrl($site->free)],
        'mature series, signed out' => [null, route('reader', [$mature, '1'])],
        'mature series, buyer' => [$site->buyer, route('reader', [$mature, '1'])],
        'hidden series, buyer' => [$site->buyer, route('reader', [$hidden, '1'])],
        'unpublished chapter, buyer' => [$site->buyer, route('reader', [$site->series, '3'])],
        'unpublished page image, buyer' => [$site->buyer, route('media.page', [$site->series, $draft, $draftPage])],
    ];
    $responses = function () use ($requests): array {
        $seen = [];
        foreach ($requests as $name => [$user, $url]) {
            auth()->logout();
            $this->flushSession();
            $response = $user instanceof User ? $this->actingAs($user)->get($url) : $this->get($url);
            $seen[$name] = [$response->getStatusCode(), $response->headers->get('Location')];
        }

        return $seen;
    };

    $with = $responses();

    app(PluginManager::class)->disable('premium-chapters');
    // The next request boots without the module's hooks.
    app()->forgetInstance(HookManager::class);
    $without = $responses();

    expect($with)->toBe($without)
        ->and($without['free chapter, signed out'][0])->toBe(200)
        ->and($without['mature series, signed out'])->toBe([302, route('mature.confirmation')])
        ->and($without['hidden series, buyer'][0])->toBe(404)
        ->and($without['unpublished chapter, buyer'][0])->toBe(404)
        ->and($without['unpublished page image, buyer'][0])->toBe(404);
});
