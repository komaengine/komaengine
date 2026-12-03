<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use KomaEngine\PremiumChapters\Models\Subscription;
use KomaEngine\PremiumChapters\Models\WebhookEvent;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
});

function premiumChaptersMigrations(): string
{
    return app(PluginManager::class)->installedPath('premium-chapters/database/migrations');
}

test('enabling the module creates its tables and rolling back removes them', function () {
    expect(collect(PREMIUM_CHAPTERS_TABLES)->filter(fn (string $table) => Schema::hasTable($table)))->toBeEmpty();

    enablePremiumChapters();

    foreach (PREMIUM_CHAPTERS_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeTrue("{$table} was not created");
    }
    expect(app(PluginManager::class)->failures())->toBe([])
        ->and(app(PluginManager::class)->pendingMigrations('premium-chapters'))->toBe([]);

    // Enabling ran the module's migrations as one batch of their own.
    app('migrator')->rollback([premiumChaptersMigrations()]);

    foreach (PREMIUM_CHAPTERS_TABLES as $table) {
        expect(Schema::hasTable($table))->toBeFalse("{$table} was not dropped");
    }
    expect(DB::table('migrations')->where('migration', 'like', '%plugin_premium_chapters%')->count())->toBe(0)
        ->and(Schema::hasTable('chapters'))->toBeTrue();

    app('migrator')->run([premiumChaptersMigrations()]);

    expect(collect(PREMIUM_CHAPTERS_TABLES)->every(fn (string $table) => Schema::hasTable($table)))->toBeTrue();
});

test('deleting series and chapters drops their prices but keeps sales records', function () {
    enablePremiumChapters();
    $reader = User::factory()->create();
    $series = Series::create(['title' => 'Night Market', 'slug' => 'night-market', 'content_rating' => 'safe', 'is_public' => true]);
    $chapter = Chapter::create(['series_id' => $series->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()]);

    SeriesDefault::create(['series_id' => $series->id, 'price' => 299, 'currency' => 'usd', 'early_access_days' => 7]);
    ChapterPrice::create(['chapter_id' => $chapter->id, 'price' => 0]);
    $subscription = Subscription::create([
        'user_id' => $reader->id,
        'stripe_customer_id' => 'cus_fixture',
        'stripe_subscription_id' => 'sub_fixture',
        'status' => 'active',
        'current_period_end' => now()->addMonth(),
    ]);
    Entitlement::create([
        'user_id' => $reader->id, 'kind' => Entitlement::KIND_CHAPTER, 'chapter_id' => $chapter->id,
        'source' => 'purchase', 'stripe_object_id' => 'cs_fixture', 'granted_at' => now(),
    ]);
    Entitlement::create([
        'user_id' => $reader->id, 'kind' => Entitlement::KIND_SUBSCRIPTION, 'subscription_id' => $subscription->id,
        'source' => 'subscription', 'stripe_object_id' => 'sub_fixture', 'granted_at' => now(),
    ]);
    WebhookEvent::create(['stripe_event_id' => 'evt_fixture', 'type' => 'checkout.session.completed', 'received_at' => now()]);

    $chapter->delete();
    $reader->delete();

    expect(ChapterPrice::count())->toBe(0)
        ->and(Entitlement::count())->toBe(2)
        ->and(Entitlement::query()->whereNotNull('user_id')->orWhereNotNull('chapter_id')->count())->toBe(0)
        ->and(Subscription::query()->sole()->user_id)->toBeNull()
        ->and(Entitlement::query()->where('kind', Entitlement::KIND_SUBSCRIPTION)->sole()->subscription_id)->toBe($subscription->id);

    $series->delete();

    expect(SeriesDefault::count())->toBe(0)
        ->and(WebhookEvent::count())->toBe(1);
});

test('a Stripe event is recorded only once', function () {
    enablePremiumChapters();
    WebhookEvent::create(['stripe_event_id' => 'evt_fixture', 'type' => 'invoice.paid', 'received_at' => now()]);

    expect(fn () => WebhookEvent::create(['stripe_event_id' => 'evt_fixture', 'type' => 'invoice.paid', 'received_at' => now()]))
        ->toThrow(Illuminate\Database\UniqueConstraintViolationException::class);
});
