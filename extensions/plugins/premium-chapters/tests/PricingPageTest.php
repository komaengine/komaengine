<?php

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use KomaEngine\PremiumChapters\Admin\PricingPage;
use KomaEngine\PremiumChapters\Currencies;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use KomaEngine\PremiumChapters\Pricing;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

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
    $this->series = Series::create(['title' => 'Glass Harbor', 'slug' => 'glass-harbor', 'content_rating' => 'safe', 'is_public' => true]);
    $this->other = Series::create(['title' => 'Amber Line', 'slug' => 'amber-line', 'content_rating' => 'safe', 'is_public' => true]);
    $this->published = CarbonImmutable::parse('2026-11-02 12:00:00');
    $this->chapters = collect([1, 2, 3])->map(fn (int $number) => Chapter::create([
        'series_id' => $this->series->id,
        'number' => $number,
        'title' => "Tide {$number}",
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => $this->published,
    ]));
    $this->stray = Chapter::create(['series_id' => $this->other->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()]);
});

function pricingPage(User $user, Series $series): Testable
{
    return Livewire::actingAs($user)->withQueryParams(['series' => $series->id])->test(PricingPage::class);
}

function siteCurrency(string $currency): void
{
    app(Settings::class)->set('plugin.premium-chapters.currency', $currency);
}

test('amounts convert to minor units exactly, by the currency\'s decimal places', function () {
    expect(Currencies::toMinor('4.99', 'usd'))->toBe(499)
        ->and(Currencies::toMinor('4.9', 'usd'))->toBe(490)
        ->and(Currencies::toMinor('12', 'eur'))->toBe(1200)
        ->and(Currencies::toMinor('0.07', 'gbp'))->toBe(7)
        ->and(Currencies::toMinor('500', 'jpy'))->toBe(500)
        ->and(Currencies::toMinor('4.999', 'usd'))->toBeNull()
        ->and(Currencies::toMinor('4.99', 'jpy'))->toBeNull()
        ->and(Currencies::toMinor('-1', 'usd'))->toBeNull()
        ->and(Currencies::toMinor('1e3', 'usd'))->toBeNull()
        ->and(Currencies::toMinor('1,000', 'usd'))->toBeNull()
        ->and(Currencies::toAmount(499, 'usd'))->toBe('4.99')
        ->and(Currencies::toAmount(7, 'usd'))->toBe('0.07')
        ->and(Currencies::toAmount(500, 'jpy'))->toBe('500')
        ->and(Currencies::format(1200, 'eur'))->toBe('EUR 12.00');
});

test('series defaults and chapter prices are stored in minor units of the site currency', function () {
    siteCurrency('usd');
    [$first, $second, $third] = $this->chapters->all();

    pricingPage($this->admin, $this->series)
        ->set('seriesPrice', '4.99')
        ->set('earlyAccessDays', '7')
        ->call('saveSeries')
        ->assertHasNoErrors()
        ->set("chapters.{$first->id}.mode", 'price')
        ->set("chapters.{$first->id}.price", '2.5')
        ->call('saveChapter', $first->id)
        ->assertHasNoErrors()
        ->set("chapters.{$second->id}.mode", 'free')
        ->call('saveChapter', $second->id)
        ->set("chapters.{$third->id}.free_from", '2026-12-24')
        ->call('saveChapter', $third->id)
        ->assertHasNoErrors()
        ->assertSet("chapters.{$first->id}.price", '2.50')
        ->assertSet('seriesPrice', '4.99');

    $default = SeriesDefault::query()->findOrFail($this->series->id);
    expect([$default->price, $default->currency, $default->early_access_days])->toBe([499, 'usd', 7])
        ->and(ChapterPrice::query()->findOrFail($first->id)->only(['price', 'currency', 'free_from']))
        ->toBe(['price' => 250, 'currency' => 'usd', 'free_from' => null])
        ->and(ChapterPrice::query()->findOrFail($second->id)->only(['price', 'currency']))
        ->toBe(['price' => 0, 'currency' => null])
        ->and(ChapterPrice::query()->findOrFail($third->id)->price)->toBeNull()
        ->and(ChapterPrice::query()->findOrFail($third->id)->free_from->format('Y-m-d'))->toBe('2026-12-24');

    $effective = Pricing::forChapters(
        Chapter::query()->where('series_id', $this->series->id)->orderBy('number')->get(),
        'usd',
    );

    expect($effective[$first->id])->toMatchArray(['price' => 250, 'currency' => 'usd', 'sellable' => true, 'from' => 'chapter'])
        ->and($effective[$first->id]['free_from']->toDateString())->toBe('2026-11-09')
        ->and($effective[$second->id])->toMatchArray(['price' => null, 'from' => 'chapter', 'free_from' => null])
        ->and($effective[$third->id])->toMatchArray(['price' => 499, 'from' => 'series'])
        ->and($effective[$third->id]['free_from']->toDateString())->toBe('2026-12-24');

    $this->actingAs($this->admin)->get(route('admin.plugin.premium-chapters.pricing', ['series' => $this->series->id]))
        ->assertOk()
        ->assertSee('Premium Chapters pricing')
        ->assertSee('USD 2.50 · free from 9 Nov 2026')
        ->assertSee('USD 4.99 (series price) · free from 24 Dec 2026')
        ->assertSee('Tide 2');
});

test('zero-decimal currencies take whole amounts', function () {
    siteCurrency('jpy');

    pricingPage($this->admin, $this->series)
        ->set('seriesPrice', '4.99')->call('saveSeries')
        ->assertHasErrors('seriesPrice')
        ->assertSee('Enter a price above zero in JPY, like 500, or leave it empty.')
        ->set('seriesPrice', '500')->call('saveSeries')
        ->assertHasNoErrors();

    expect(SeriesDefault::query()->findOrFail($this->series->id)->only(['price', 'currency']))->toBe(['price' => 500, 'currency' => 'jpy']);
});

test('prices that are not plain amounts above zero are refused', function (string $amount) {
    siteCurrency('usd');
    $chapter = $this->chapters->first();

    pricingPage($this->admin, $this->series)
        ->set("chapters.{$chapter->id}.mode", 'price')
        ->set("chapters.{$chapter->id}.price", $amount)
        ->call('saveChapter', $chapter->id)
        ->assertHasErrors("chapters.{$chapter->id}.price");

    expect(ChapterPrice::count())->toBe(0);
})->with(['', '0', '0.00', '4.999', '-2', 'abc', '1e3', '1000000']);

test('prices need a site currency; early-access days do not', function () {
    pricingPage($this->admin, $this->series)
        ->assertSee('Choose the site currency in')
        ->set('seriesPrice', '3')->call('saveSeries')
        ->assertHasErrors('seriesPrice')
        ->set('seriesPrice', '')->set('earlyAccessDays', '14')->call('saveSeries')
        ->assertHasNoErrors()
        ->set('earlyAccessDays', '-1')->call('saveSeries')
        ->assertHasErrors('earlyAccessDays');

    expect(SeriesDefault::query()->findOrFail($this->series->id)->only(['price', 'currency', 'early_access_days']))
        ->toBe(['price' => null, 'currency' => null, 'early_access_days' => 14]);
});

test('going back to the series price with no date removes the chapter\'s row', function () {
    siteCurrency('usd');
    $chapter = $this->chapters->first();
    ChapterPrice::create(['chapter_id' => $chapter->id, 'price' => 199, 'currency' => 'usd']);
    SeriesDefault::create(['series_id' => $this->series->id, 'price' => 299, 'currency' => 'usd']);

    pricingPage($this->admin, $this->series)
        ->assertSet("chapters.{$chapter->id}.mode", 'price')
        ->assertSet("chapters.{$chapter->id}.price", '1.99')
        ->set("chapters.{$chapter->id}.mode", 'series')
        ->call('saveChapter', $chapter->id)
        ->set('seriesPrice', '')
        ->call('saveSeries')
        ->assertHasNoErrors();

    expect(ChapterPrice::count())->toBe(0)->and(SeriesDefault::count())->toBe(0);
});

test('staff find a series by title rather than in a list of every series', function () {
    foreach (range(1, 11) as $number) {
        Series::create(['title' => "Harbor Lights {$number}", 'slug' => "harbor-lights-{$number}", 'content_rating' => 'safe', 'is_public' => true]);
    }

    pricingPage($this->admin, $this->series)
        ->assertDontSee('Amber Line')
        ->assertDontSee('Harbor Lights 1')
        ->set('seriesSearch', 'amber')
        ->assertSee('Amber Line')
        ->assertDontSee('Harbor Lights 1')
        ->set('seriesSearch', 'harbor lights')
        ->assertSee('Showing the first 10 titles. Type more to narrow it down.')
        ->set('seriesSearch', '%')
        ->assertSee('No series title contains “%”.')
        ->set('seriesSearch', 'amber')
        ->call('selectSeries', $this->other->id)
        ->assertSet('seriesId', $this->other->id)
        ->assertSet('seriesSearch', '')
        ->assertSet('chapters', [$this->stray->id => ['mode' => 'series', 'price' => '', 'free_from' => '']]);
});

test('a long series shows its chapters a page at a time', function () {
    $long = Series::create(['title' => 'Long Tide', 'slug' => 'long-tide', 'content_rating' => 'safe', 'is_public' => true]);
    foreach (range(1, PricingPage::CHAPTERS_PER_PAGE + 5) as $number) {
        Chapter::create(['series_id' => $long->id, 'number' => $number, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()]);
    }

    $page = pricingPage($this->admin, $long)->assertSee('Chapter 25')->assertDontSee('Chapter 26');
    expect($page->get('chapters'))->toHaveCount(PricingPage::CHAPTERS_PER_PAGE);

    $page->call('setPage', 2, 'chapters')->assertSee('Chapter 30')->assertDontSee('Chapter 25 ');
    expect($page->get('chapters'))->toHaveCount(5);
});

test('each save says so beside its button, and the chapter fields are labelled', function () {
    siteCurrency('usd');
    $chapter = $this->chapters->first();

    pricingPage($this->admin, $this->series)
        ->assertSeeHtml('<label for="premium-chapters-free-from-'.$chapter->id.'" class="mb-1 block text-[11.5px] font-bold">Free from</label>')
        ->assertSeeHtml('<label for="premium-chapters-mode-'.$chapter->id.'" class="mb-1 block text-[11.5px] font-bold">Price</label>')
        ->assertSee('is the day the chapter opens to every reader')
        ->call('saveChapter', $chapter->id)
        ->assertSee('Chapter 1 saved.')
        ->set('seriesPrice', '1.50')
        ->call('saveSeries')
        ->assertSee('Defaults for Glass Harbor saved.')
        ->assertDontSee('Chapter 1 saved.');
});

test('a chapter of another series cannot be priced from this one', function () {
    siteCurrency('usd');

    pricingPage($this->admin, $this->series)
        ->set("chapters.{$this->stray->id}", ['mode' => 'free', 'price' => '', 'free_from' => ''])
        ->call('saveChapter', $this->stray->id)
        ->assertNotFound();

    expect(ChapterPrice::count())->toBe(0);
});
