<?php

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Models\Subscription;

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
    ]);
    enablePremiumChapters();

    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->url = route('admin.plugin.premium-chapters.sales');
});

test('an empty site says so', function () {
    $this->actingAs($this->admin)->get($this->url)
        ->assertOk()
        ->assertSee('Premium Chapters sales')
        ->assertSee('No unlocks yet.')
        ->assertSee('No subscriptions yet.');
});

test('the page lists unlocks and subscriptions with their state, read only', function () {
    $series = Series::create(['title' => 'Lantern Street', 'slug' => 'lantern-street', 'content_rating' => 'safe', 'is_public' => true]);
    $chapter = Chapter::create(['series_id' => $series->id, 'number' => 4, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()]);
    $gone = Chapter::create(['series_id' => $series->id, 'number' => 5, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()]);
    $reader = User::factory()->create(['name' => 'Rin Okabe', 'email' => 'rin@example.test']);
    $leaver = User::factory()->create(['name' => 'Left Reader']);

    Entitlement::create([
        'user_id' => $reader->id, 'kind' => Entitlement::KIND_CHAPTER, 'chapter_id' => $chapter->id,
        'source' => 'purchase', 'stripe_object_id' => 'cs_fixture_one', 'granted_at' => now()->subDay(),
    ]);
    Entitlement::create([
        'user_id' => $leaver->id, 'kind' => Entitlement::KIND_CHAPTER, 'chapter_id' => $gone->id,
        'source' => 'purchase', 'stripe_object_id' => 'cs_fixture_two', 'granted_at' => now()->subHours(2),
        'revoked_at' => now(), 'reason' => 'refunded',
    ]);
    $subscription = Subscription::create([
        'user_id' => $reader->id, 'stripe_customer_id' => 'cus_fixture', 'stripe_subscription_id' => 'sub_fixture_one',
        'status' => 'past_due', 'current_period_end' => now()->addDays(3),
    ]);
    Subscription::create([
        'user_id' => $leaver->id, 'stripe_customer_id' => 'cus_fixture_two', 'stripe_subscription_id' => 'sub_fixture_two',
        'status' => 'active', 'current_period_end' => now()->addMonth(),
    ]);
    Entitlement::create([
        'user_id' => $reader->id, 'kind' => Entitlement::KIND_SUBSCRIPTION, 'subscription_id' => $subscription->id,
        'source' => 'subscription', 'stripe_object_id' => 'sub_fixture_one', 'granted_at' => now(),
    ]);
    $gone->delete();
    $leaver->delete();

    $this->actingAs($this->admin)->get($this->url)
        ->assertOk()
        ->assertSeeInOrder(['Rin Okabe', 'Every paid chapter', 'Active'])
        ->assertSeeInOrder(['Deleted account', 'Deleted chapter', 'Revoked: refunded'])
        ->assertSeeInOrder(['Rin Okabe', 'Lantern Street · Chapter 4', 'cs_fixture_one'])
        ->assertSee('rin@example.test')
        ->assertSee('sub_fixture_two')
        ->assertSee('Past due')
        // Only a live subscription shows when its period ends.
        ->assertSee('Until '.now()->addMonth()->format('j M Y'))
        ->assertDontSee('Until '.now()->addDays(3)->format('j M Y'))
        ->assertSee('<div class="mt-1 font-display text-[22px] font-extrabold">1</div>', false);
});
