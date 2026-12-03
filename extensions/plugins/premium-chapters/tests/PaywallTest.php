<?php

use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterAccess;
use App\Publishing\ChapterAccessDecision;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use KomaEngine\PremiumChapters\Paywall;
use KomaEngine\PremiumChapters\StripeCredentials;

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

function unlockFor(User $user, Chapter $chapter): void
{
    expect(app(Entitlements::class)->grantFromCheckout(paidSession($user, $chapter)))->not->toBeNull();
}

test('a paid chapter asks signed-out readers to sign in, with its price and no pages', function () {
    $this->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('Sign in to buy this chapter for USD 1.99.')
        ->assertSee('href="'.route('login').'"', false)
        ->assertDontSee('Sign in to read this chapter.')
        ->assertDontSee('premium-chapters-offer', false)
        ->assertDontSee('Buy for')
        ->assertDontSee('/pages/', false);

    expect(session('url.intended'))->toBe(premiumReaderUrl($this->site->paid));
    $this->get(premiumReaderUrl($this->site->free))->assertOk();
});

test('a signed-in reader without the chapter is offered Buy', function () {
    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertSee('Buy this chapter for USD 1.99 to read it.')
        ->assertSee('action="'.route('plugin.premium-chapters.buy', [$this->site->series, '1']).'"', false)
        ->assertSee('Buy for USD 1.99')
        ->assertSee('<a class="koma-link" href="'.route('plugin.premium-chapters.purchases').'">My purchases</a>', false)
        ->assertDontSee('This chapter is not available to you.')
        ->assertDontSee('Sign in to read this chapter.')
        ->assertDontSee('/pages/', false);
});

test('the locked page says how to get the chapter, in place of KomaEngine\'s line', function (string $who, Closure $setUp, string $message) {
    $setUp();
    $viewer = $who === 'guest' ? null : $this->site->{$who};
    $response = $viewer === null ? $this->get(premiumReaderUrl($this->site->paid)) : $this->actingAs($viewer)->get(premiumReaderUrl($this->site->paid));

    $response->assertForbidden()
        ->assertSeeText($message)
        ->assertDontSee('Sign in to read this chapter.')
        ->assertDontSee('This chapter is not available to you.');
    expect(substr_count($response->getContent(), e($message)))->toBe(1);

    // The denial carries it wherever KomaEngine asks, under the module's own reason.
    foreach ([ChapterAccess::READER, ChapterAccess::MEDIA, ChapterAccess::COMMENT] as $context) {
        $decision = app(ChapterAccess::class)->decide($this->site->paid, $viewer, $context);

        expect($decision->message())->toBe($message)
            ->and($decision->reason())->toBe($viewer === null ? ChapterAccessDecision::SIGN_IN_REQUIRED : Paywall::PURCHASE_REQUIRED)
            ->and($decision->deniedBy())->toBe('premium-chapters');
    }
})->with([
    'signed out' => ['guest', fn () => null, 'Sign in to buy this chapter for USD 1.99.'],
    'signed in' => ['reader', fn () => null, 'Buy this chapter for USD 1.99 to read it.'],
    'signed out, with a plan' => ['guest', fn () => savePremiumPlan(), 'Sign in to buy this chapter for USD 1.99, or to subscribe for USD 9.99 a month and read every paid chapter.'],
    'signed in, with a plan' => ['reader', fn () => savePremiumPlan(), 'Buy this chapter for USD 1.99, or subscribe for USD 9.99 a month to read every paid chapter.'],
    'signed out, only the plan on sale' => ['guest', function () {
        savePremiumPlan();
        ChapterPrice::query()->update(['currency' => 'eur']);
    }, 'Sign in to subscribe for USD 9.99 a month and read this and every other paid chapter.'],
    'signed in, only the plan on sale' => ['reader', function () {
        savePremiumPlan();
        ChapterPrice::query()->update(['currency' => 'eur']);
    }, 'Subscribe for USD 9.99 a month to read this and every other paid chapter.'],
    'nothing on sale' => ['reader', function () {
        savePremiumPlan();
        StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, '');
    }, 'This chapter is paid and not on sale right now.'],
    'the largest prices and a free date' => ['reader', function () {
        // The most Pricing and Settings accept: six digits before the point.
        savePremiumPlan();
        app(Settings::class)->set('plugin.premium-chapters.plan', [...app(Settings::class)->get('plugin.premium-chapters.plan'), 'amount' => 99999999, 'interval' => 'year']);
        ChapterPrice::query()->update(['price' => 99999999, 'free_from' => now()->addYears(5)->startOfDay()]);
    }, 'Buy this chapter for USD 999999.99, or subscribe for USD 999999.99 a year to read every paid chapter. It is free for everyone from '.now()->addYears(5)->format('j M Y').'.'],
]);

test('every page image of a locked chapter is 404 until it is bought', function () {
    $images = $this->site->pages->map(fn ($page) => route('media.page', [$this->site->series, $this->site->paid, $page]));

    foreach ($images as $image) {
        $this->get($image)->assertNotFound();
        $this->actingAs($this->site->reader)->get($image)->assertNotFound();
        auth()->logout();
    }

    unlockFor($this->site->buyer, $this->site->paid);

    $this->actingAs($this->site->buyer)->get(premiumReaderUrl($this->site->paid))->assertOk()->assertSee('readerConfig', false);
    foreach ($images as $index => $image) {
        expect($this->actingAs($this->site->buyer)->get($image)->assertOk()->streamedContent())->toBe('page-bytes-'.($index + 1));
    }
    $this->actingAs($this->site->reader)->get($images[0])->assertNotFound();
});

test('staff who edit series or manage Premium Chapters read paid chapters', function () {
    $image = route('media.page', [$this->site->series, $this->site->paid, $this->site->pages[0]]);
    $manager = User::factory()->create();
    $manager->assignRole('Member');
    $manager->givePermissionTo('premium-chapters.manage');

    foreach ([$this->site->editor, $manager] as $staff) {
        $this->actingAs($staff)->get(premiumReaderUrl($this->site->paid))->assertOk();
        $this->actingAs($staff)->get($image)->assertOk();
    }
    $this->actingAs($this->site->moderator)->get(premiumReaderUrl($this->site->paid))->assertForbidden();
});

test('a chapter is open to everyone once its free date has passed', function () {
    ChapterPrice::query()->whereKey($this->site->paid->id)->update(['free_from' => now()->subMinute()]);

    $this->get(premiumReaderUrl($this->site->paid))->assertOk();
    $this->get(route('series.show', $this->site->series))->assertDontSee('chapter-badge', false);
});

test('series early access opens a chapter the given days after it is published', function () {
    ChapterPrice::query()->delete();
    SeriesDefault::create(['series_id' => $this->site->series->id, 'price' => 299, 'currency' => 'usd', 'early_access_days' => 7]);
    $this->site->free->update(['published_at' => now()->subDays(8)]);

    $this->get(premiumReaderUrl($this->site->free))->assertOk();
    $this->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertSee('Sign in to buy this chapter for USD 2.99. It is free for everyone from '.$this->site->paid->published_at->copy()->addDays(7)->format('j M Y').'.');
});

test('chapter lists show the price on locked chapters, and Unlocked to their buyer', function () {
    $html = $this->get(route('series.show', $this->site->series))->assertOk()->getContent();

    expect(substr_count($html, '<span class="chapter-badge">USD 1.99</span>'))->toBe(1)
        ->and(substr_count($html, 'chapter-badge"'))->toBe(1);

    unlockFor($this->site->buyer, $this->site->paid);

    $this->actingAs($this->site->buyer)->get(route('series.show', $this->site->series))
        ->assertSee('<span class="chapter-badge">Unlocked</span>', false)
        ->assertDontSee('<span class="chapter-badge">USD 1.99</span>', false);
});

test('a chapter that cannot be sold stays locked and says so', function (Closure $breakSale, string $badge) {
    $breakSale();

    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertSee('This chapter is paid and not on sale right now.')
        ->assertDontSee('premium-chapters-offer', false)
        ->assertDontSee('Buy for');
    $this->get(route('series.show', $this->site->series))->assertSee('<span class="chapter-badge">'.$badge.'</span>', false);
})->with([
    'price in another currency' => [fn () => ChapterPrice::query()->update(['currency' => 'eur']), 'Premium'],
    'no secret key' => [fn () => StripeCredentials::forSite()->store(StripeCredentials::SECRET_KEY, ''), 'USD 1.99'],
]);

test('the locked page, Buy, and My purchases work in every built-in theme', function (string $theme) {
    app(Settings::class)->set('active_theme', $theme);
    app(ThemeManager::class)->registerViews();
    unlockFor($this->site->buyer, $this->site->free);

    $this->actingAs($this->site->reader)->get(premiumReaderUrl($this->site->paid))
        ->assertForbidden()
        ->assertSee('chapter-locked-card', false)
        ->assertSeeInOrder(['Buy this chapter for USD 1.99 to read it.', '<button type="submit" class="koma-button">Buy for USD 1.99</button>'], false)
        ->assertDontSee('This chapter is not available to you.');

    $this->actingAs($this->site->buyer)->get(route('plugin.premium-chapters.purchases'))
        ->assertOk()
        ->assertSee('My purchases')
        ->assertSee('Ink Harbor · Chapter 2');
})->with(['aozora', 'kasai', 'sumi', 'tankobon']);
