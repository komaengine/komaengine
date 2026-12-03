<?php

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use KomaEngine\PremiumChapters\Paywall;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
    enablePremiumChapters();
    $this->site = seedPremiumSite();
    SeriesDefault::create(['series_id' => $this->site->series->id, 'price' => 299, 'currency' => 'usd', 'early_access_days' => 7]);
    $this->draft = Chapter::create(['series_id' => $this->site->series->id, 'number' => 3, 'title' => 'Slack Water', 'status' => Chapter::STATUS_DRAFT]);
});

function freeFrom(Chapter $chapter): ?string
{
    return ChapterPrice::query()->find($chapter->id)?->free_from?->toIso8601String();
}

test('publishing a paid chapter fixes its free date from the series early-access days', function () {
    $this->freezeTime();
    $this->draft->publish();

    expect(ChapterPrice::query()->find($this->draft->id)->only(['price', 'currency']))->toBe(['price' => null, 'currency' => null])
        ->and(freeFrom($this->draft))->toBe(now()->addDays(7)->toIso8601String());

    // The series price still applies until then.
    expect(app(Paywall::class)->offer($this->draft->fresh())['price'])->toBe(299);
});

test('changing the series days later moves no date already fixed', function () {
    $this->freezeTime();
    $this->draft->publish();
    SeriesDefault::query()->update(['early_access_days' => 30]);

    expect(freeFrom($this->draft))->toBe(now()->addDays(7)->toIso8601String());

    $this->travel(8)->days();
    expect(app(Paywall::class)->offer($this->draft->fresh()))->toBeNull();
});

test('a chapter\'s own free date and its own price are kept', function () {
    ChapterPrice::create(['chapter_id' => $this->draft->id, 'price' => 499, 'currency' => 'usd', 'free_from' => now()->addYear()]);
    $own = freeFrom($this->draft);

    $this->draft->publish();

    expect(freeFrom($this->draft))->toBe($own)
        ->and(ChapterPrice::query()->find($this->draft->id)->price)->toBe(499);
});

test('an own price with no own date gets the series date and keeps its price', function () {
    $this->freezeTime();
    ChapterPrice::create(['chapter_id' => $this->draft->id, 'price' => 499, 'currency' => 'usd']);

    $this->draft->publish();

    expect(ChapterPrice::query()->find($this->draft->id)->only(['price', 'currency']))->toBe(['price' => 499, 'currency' => 'usd'])
        ->and(freeFrom($this->draft))->toBe(now()->addDays(7)->toIso8601String());
});

test('free chapters and series without early access get no date', function (Closure $setUp) {
    $setUp($this->draft);

    $this->draft->publish();

    expect(freeFrom($this->draft))->toBeNull();
})->with([
    'a free chapter' => [fn (Chapter $chapter) => ChapterPrice::create(['chapter_id' => $chapter->id, 'price' => 0, 'currency' => 'usd'])],
    'no early access' => [fn () => SeriesDefault::query()->update(['early_access_days' => null])],
    'no series price' => [fn () => SeriesDefault::query()->update(['price' => null])],
]);

test('a scheduled chapter gets its date when the scheduler publishes it', function () {
    $this->draft->scheduleFor(now()->addHour());
    expect(freeFrom($this->draft))->toBeNull();

    $this->travel(2)->hours();
    $this->artisan('koma:publish-scheduled')->assertExitCode(0);

    expect(freeFrom($this->draft))->toBe($this->draft->fresh()->published_at->copy()->addDays(7)->toIso8601String());
});

test('a failure while fixing the date never stops the chapter publishing', function () {
    Exceptions::fake();
    Schema::drop('plugin_premium_chapters_chapter_prices');

    $this->draft->publish();

    expect($this->draft->fresh()->status)->toBe(Chapter::STATUS_PUBLISHED);
    Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), 'plugin_premium_chapters_chapter_prices'));
});
