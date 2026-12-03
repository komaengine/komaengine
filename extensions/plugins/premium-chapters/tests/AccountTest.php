<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Models\Chapter;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Http\PurchasesController;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Subscriptions;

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
});

function accountUnlock(User $user, Chapter $chapter, string $grantedAt, ?string $revokedAt = null): Entitlement
{
    return Entitlement::create([
        'user_id' => $user->id,
        'kind' => Entitlement::KIND_CHAPTER,
        'chapter_id' => $chapter->id,
        'source' => 'purchase',
        'granted_at' => $grantedAt,
        'revoked_at' => $revokedAt,
        'reason' => $revokedAt === null ? null : 'refunded',
    ]);
}

/** The account page's section titles, in order. */
function accountTitles(string $html): array
{
    preg_match_all('/<h2 id="account-section-\d+">([^<]+)<\/h2>/', $html, $matches);

    return array_map('html_entity_decode', $matches[1]);
}

test('Purchases lists the reader\'s five newest unlocks with View all to My purchases', function () {
    $chapters = collect(range(3, 7))->map(fn (int $number) => Chapter::create([
        'series_id' => $this->site->series->id,
        'number' => $number,
        'title' => "Tide {$number}",
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subMinutes(10 - $number),
    ]));
    accountUnlock($this->site->buyer, $this->site->paid, '2026-11-01 09:00:00');
    foreach ($chapters as $index => $chapter) {
        accountUnlock($this->site->buyer, $chapter, '2026-11-0'.($index + 2).' 09:00:00');
    }
    accountUnlock($this->site->reader, $this->site->free, '2026-11-08 09:00:00');

    $response = $this->actingAs($this->site->buyer)->get(route('account'))->assertOk();

    expect(accountTitles($response->getContent()))->toBe(['Your comments', 'Purchases']);
    $response->assertSeeInOrder([
        '>Purchases</h2>',
        'href="'.route('plugin.premium-chapters.purchases').'">View all</a>',
        '<a class="koma-link" href="'.route('reader', [$this->site->series, '7']).'">Ink Harbor · Chapter 7</a>',
        'Unlocked 6 Nov 2026',
        'Ink Harbor · Chapter 6',
        'Ink Harbor · Chapter 5',
        'Ink Harbor · Chapter 4',
        'Ink Harbor · Chapter 3',
        'Unlocked 2 Nov 2026',
    ], false)
        ->assertDontSee('Ink Harbor · Chapter 1')
        ->assertDontSee('Ink Harbor · Chapter 2')
        ->assertDontSee('Subscribed:');
    expect(substr_count($response->getContent(), 'Ink Harbor · Chapter '))->toBe(PurchasesController::ACCOUNT_ROWS);
});

test('a reader with no unlocks and no subscription gets no Purchases section', function () {
    accountUnlock($this->site->buyer, $this->site->paid, '2026-11-03 09:00:00');

    $response = $this->actingAs($this->site->reader)->get(route('account'))->assertOk();

    expect(accountTitles($response->getContent()))->toBe(['Your comments']);
    $response->assertDontSee('premium-chapters-account', false)
        ->assertDontSee('Ink Harbor · Chapter 1');
});

test('a refunded unlock still shows, as on My purchases', function () {
    accountUnlock($this->site->reader, $this->site->paid, '2026-11-03 09:00:00', '2026-11-04 09:00:00');

    $this->actingAs($this->site->reader)->get(route('account'))
        ->assertOk()
        ->assertSeeInOrder(['>Purchases</h2>', 'Ink Harbor · Chapter 1', 'Refunded or revoked'], false);
});

test('a subscriber sees the subscription, and it goes once the subscription ends', function () {
    savePremiumPlan();
    $reader = $this->site->reader;
    app(Subscriptions::class)->sync(stripeSubscription($reader));

    $this->actingAs($reader)->get(route('account'))
        ->assertOk()
        ->assertSeeInOrder(['>Purchases</h2>', 'Subscribed: every paid chapter is unlocked. The current period ends '.now()->addMonth()->format('j M Y').'.'], false)
        ->assertDontSee('<ul class="premium-chapters-purchases">', false);

    app(Subscriptions::class)->sync(stripeSubscription($reader, 'canceled'));

    $response = $this->actingAs($reader)->get(route('account'))->assertOk();
    expect(accountTitles($response->getContent()))->toBe(['Your comments']);

    // With an unlock the section is back, but the ended subscription is not.
    accountUnlock($reader, $this->site->paid, '2026-11-03 09:00:00');

    $this->actingAs($reader)->get(route('account'))
        ->assertOk()
        ->assertSeeInOrder(['>Purchases</h2>', 'Ink Harbor · Chapter 1', 'Unlocked 3 Nov 2026'], false)
        ->assertDontSee('Subscribed:');
});

test('Purchases is left out once the module is disabled', function () {
    accountUnlock($this->site->buyer, $this->site->paid, '2026-11-03 09:00:00');
    app(PluginManager::class)->disable('premium-chapters');

    $response = $this->actingAs($this->site->buyer)->get(route('account'))->assertOk();

    expect(accountTitles($response->getContent()))->toBe(['Your comments']);
    $response->assertDontSee('premium-chapters-account', false);
});

test('My purchases links back to the account page', function () {
    $this->actingAs($this->site->reader)->get(route('plugin.premium-chapters.purchases'))
        ->assertOk()
        ->assertSee('<a class="koma-link" href="'.route('account').'">Back to your account</a>', false);
});

test('Purchases shows under Account in every built-in theme', function (string $theme) {
    app(Settings::class)->set('active_theme', $theme);
    app(ThemeManager::class)->registerViews();
    accountUnlock($this->site->buyer, $this->site->paid, '2026-11-03 09:00:00');

    $response = $this->actingAs($this->site->buyer)->get(route('account'))->assertOk();

    expect(accountTitles($response->getContent()))->toBe(['Your comments', 'Purchases']);
    $response->assertSee('<a class="koma-link" href="'.premiumReaderUrl($this->site->paid).'">Ink Harbor · Chapter 1</a>', false)
        ->assertSee('href="'.route('plugin.premium-chapters.purchases').'">View all</a>', false);
})->with(['aozora', 'kasai', 'sumi', 'tankobon']);
