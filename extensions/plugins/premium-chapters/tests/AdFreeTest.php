<?php

use App\Engine\Hooks\HookManager;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Models\Page;
use App\Models\User;
use App\Support\Facades\Hook;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use KomaEngine\PremiumChapters\Admin\SettingsPage;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\Subscriptions;
use Livewire\Livewire;

/*
 * Subscribers see no ads, whichever plugin shows them. Readers who bought
 * single chapters do.
 */

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->setMany([
        'active_theme' => 'aozora',
        'installed_at' => now()->toIso8601String(),
        'enabled_plugins' => [],
        'community_ads_enabled' => true,
    ]);
    app(ThemeManager::class)->registerViews();
    config(['koma.version' => '1.5.0']);
    enablePremiumChapters();
    $this->site = seedPremiumSite();
    savePremiumPlan();
    Storage::disk('media')->put('pages/free.jpg', 'x');
    Page::create(['chapter_id' => $this->site->free->id, 'sort_order' => 1, 'image_path' => 'pages/free.jpg']);
    $this->site->manager = User::factory()->create();
    $this->site->manager->assignRole('Administrator');
    $this->turn = fn (bool $on) => app(Settings::class)->set('plugin.premium-chapters.ad_free', $on);
    // Stands for any plugin that shows ads.
    Hook::addFilter('monetization.slot', fn ($content, string $slot) => new HtmlString("{$content}<b>ad in {$slot}</b>"));
});

/** Whether the home page, a series, and a free chapter have ads, on which they must agree. */
function seesAds(Tests\TestCase $test): bool
{
    $seen = array_map(function (string $address) use ($test): bool {
        // A new visit asks again.
        app()->forgetScopedInstances();

        return str_contains($test->get($address)->assertOk()->getContent(), '<b>ad in ');
    }, [route('home'), route('series.show', $test->site->series), premiumReaderUrl($test->site->free)]);
    expect(array_unique($seen))->toHaveCount(1);

    return $seen[0];
}

test('only a reader with a live subscription sees no ads', function (Closure $become, bool $ads) {
    $become->call($this);

    expect(seesAds($this))->toBe($ads);
})->with([
    'a guest' => [fn () => null, true],
    'a member' => [function () {
        $this->actingAs($this->site->reader);
    }, true],
    'a subscriber' => [function () {
        app(Subscriptions::class)->sync(stripeSubscription($this->site->reader));
        $this->actingAs($this->site->reader);
    }, false],
    'a subscriber in a trial' => [function () {
        app(Subscriptions::class)->sync(stripeSubscription($this->site->reader, 'trialing'));
        $this->actingAs($this->site->reader);
    }, false],
    'one whose renewal failed' => [function () {
        app(Subscriptions::class)->sync(stripeSubscription($this->site->reader));
        app(Subscriptions::class)->sync(stripeSubscription($this->site->reader, 'past_due'));
        $this->actingAs($this->site->reader);
    }, true],
    'one whose subscription was cancelled at once' => [function () {
        app(Subscriptions::class)->sync(stripeSubscription($this->site->reader));
        app(Subscriptions::class)->sync(stripeSubscription($this->site->reader, 'canceled'));
        $this->actingAs($this->site->reader);
    }, true],
    'one who was refunded, which by itself ends nothing' => [function () {
        app(Subscriptions::class)->sync(stripeSubscription($this->site->reader));
        routedStripe(['GET /v1/checkout/sessions' => stripeList('/v1/checkout/sessions')]);
        postStripeEvent($this, stripeEvent('charge.refunded', ['id' => 'ch_fixture_invoice', 'object' => 'charge', 'amount' => 999, 'amount_refunded' => 999, 'refunded' => true, 'payment_intent' => 'pi_fixture_invoice']))->assertOk();
        $this->actingAs($this->site->reader);
    }, false],
    'a buyer of one chapter' => [function () {
        expect(app(Entitlements::class)->grantFromCheckout(paidSession($this->site->reader, $this->site->paid)))->not->toBeNull();
        $this->actingAs($this->site->reader);
    }, true],
    'a member while another subscribes' => [function () {
        app(Subscriptions::class)->sync(stripeSubscription($this->site->buyer));
        $this->actingAs($this->site->reader);
    }, true],
]);

test('with the box off, subscribers see ads and still read every paid chapter', function () {
    ($this->turn)(false);
    app(Subscriptions::class)->sync(stripeSubscription($this->site->reader));
    $this->actingAs($this->site->reader);

    expect(seesAds($this))->toBeTrue();
    $this->get(premiumReaderUrl($this->site->paid))->assertOk();
});

test('subscribers of a plan that is no longer sold see no ads either', function () {
    app(Subscriptions::class)->sync(stripeSubscription($this->site->reader));
    app(Settings::class)->set('plugin.premium-chapters.plan', null);

    expect(seesAds($this->actingAs($this->site->reader)))->toBeFalse();
});

test('it leaves the answer of another plugin alone', function () {
    expect(app(HookManager::class)->applyFilters('monetization.ad_free', true, null))->toBeTrue();

    Hook::addFilter('monetization.ad_free', fn (): bool => true);
    expect(seesAds($this))->toBeFalse();
});

test('chapters stay readable when nobody can say who subscribes', function () {
    $reports = Exceptions::fake();
    $this->actingAs($this->site->reader);
    Schema::drop('plugin_premium_chapters_entitlements');

    expect(seesAds($this))->toBeFalse()
        ->and(app(PluginManager::class)->failures())->toBe([]);
    $reports->assertReported(QueryException::class);
});

test('readers are told where they can subscribe, while there are ads to be without', function () {
    $offers = function (): array {
        $said = [];
        foreach (['guest' => null, 'member' => $this->site->reader] as $who => $reader) {
            $reader === null ? auth()->logout() : $this->actingAs($reader);
            app()->forgetScopedInstances();
            $said[$who] = str_contains($this->get(premiumReaderUrl($this->site->paid))->assertForbidden()->getContent(), 'see no ads');
        }
        $said['purchases'] = str_contains($this->get(route('plugin.premium-chapters.purchases'))->assertOk()->getContent(), 'see no ads');

        return array_keys(array_filter($said));
    };
    expect($offers())->toBe(['guest', 'member', 'purchases']);
    $this->get(premiumReaderUrl($this->site->paid))->assertSee('or subscribe for USD 9.99 a month to read every paid chapter. Subscribers see no ads.');
    $this->get(route('plugin.premium-chapters.purchases'))->assertSee('Subscribers read every paid chapter and see no ads.');

    ($this->turn)(false);
    expect($offers())->toBe([]);
    ($this->turn)(true);
    app(Settings::class)->set('community_ads_enabled', false);
    expect($offers())->toBe([]);
    app(Settings::class)->set('community_ads_enabled', true);
    config(['koma.version' => '1.4.3']);
    expect($offers())->toBe([]);
    config(['koma.version' => '1.5.0']);
    app(Settings::class)->set('plugin.premium-chapters.plan', null);
    expect($offers())->toBe([]);
});

test('one who owes a payment is asked for it, and promised nothing new', function () {
    app(Subscriptions::class)->sync(stripeSubscription($this->site->reader, 'past_due'));
    $this->actingAs($this->site->reader);

    $this->get(premiumReaderUrl($this->site->paid))->assertSee('waiting for a payment')->assertDontSee('see no ads');
    $this->get(route('plugin.premium-chapters.purchases'))->assertSee('Pay for your subscription')->assertDontSee('see no ads');
});

test('the box is on by default, is saved at once, and leaves the plan alone', function () {
    $stripe = routedStripe();
    $page = Livewire::actingAs($this->site->manager)->test(SettingsPage::class)
        ->assertSee('Subscribers see no ads')->assertSee('wire:model.live="adFree"', false)->assertSet('adFree', true)
        ->set('adFree', false)->assertSee('Saved. Subscribers see ads like everyone else.');
    expect(app(Settings::class)->get('plugin.premium-chapters.ad_free'))->toBeFalse();
    Livewire::test(SettingsPage::class)->assertSet('adFree', false);

    $page->set('adFree', true)->assertSee('Saved. Subscribers see no ads.');
    expect(app(Settings::class)->get('plugin.premium-chapters.ad_free'))->toBeTrue()
        ->and($stripe->sent())->toBe([]);
});

test('only those who manage Premium Chapters can change it', function () {
    $page = Livewire::actingAs($this->site->manager)->test(SettingsPage::class);
    $this->actingAs($this->site->editor);

    $page->set('adFree', false)->assertForbidden();
    expect(app(Settings::class)->get('plugin.premium-chapters.ad_free', true))->toBeTrue();
});

test('KomaEngine before 1.5.0 never asks, so there is no box', function () {
    config(['koma.version' => '1.4.3']);

    Livewire::actingAs($this->site->manager)->test(SettingsPage::class)->assertSee('Subscription plan')->assertDontSee('Subscribers see no ads');
});
