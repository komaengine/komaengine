<?php

namespace KomaEngine\PremiumChapters\Admin;

use App\Models\Chapter;
use App\Models\Series;
use App\Support\Koma;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use KomaEngine\PremiumChapters\Currencies;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use KomaEngine\PremiumChapters\PremiumChaptersPlugin;
use KomaEngine\PremiumChapters\Pricing;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Premium Chapters → Pricing: a series' default price and early-access
 * days, and each chapter's own price or free date over them. Staff find a
 * series by title, as a site may have thousands, and its chapters come a
 * page at a time. Prices are typed in the site currency and stored in minor
 * units; a priced chapter is locked until it is bought or free. The route
 * already requires the capability; mount and each action check it again.
 */
#[Layout('components.layouts.admin')]
class PricingPage extends Component
{
    use WithPagination;

    public const MODES = ['series', 'free', 'price'];

    public const CHAPTERS_PER_PAGE = 25;

    public const SEARCH_RESULTS = 10;

    #[Url(as: 'series')]
    public ?int $seriesId = null;

    public string $seriesSearch = '';

    public string $seriesPrice = '';

    public string $earlyAccessDays = '';

    /** @var array<int, array{mode: string, price: string, free_from: string}> keyed by chapter ID, for the page shown */
    public array $chapters = [];

    /** @var array{target: string, message: string}|null what the last save did, shown beside its button */
    public ?array $saved = null;

    public function mount(): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        $this->seriesId ??= Series::query()->orderBy('title')->value('id');
        $this->load();
    }

    public function updatedSeriesId(): void
    {
        $this->resetPage('chapters');
        $this->load();
    }

    public function updatedPaginators(): void
    {
        $this->load();
    }

    public function selectSeries(int $seriesId): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        $this->seriesId = Series::query()->findOrFail($seriesId)->id;
        $this->seriesSearch = '';
        $this->resetPage('chapters');
        $this->load();
    }

    public function saveSeries(): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        $series = Series::query()->findOrFail($this->seriesId);
        $this->validate(['earlyAccessDays' => ['nullable', 'integer', 'min:0', 'max:3650']], [
            'earlyAccessDays.*' => 'Enter a whole number of days from 0 to 3650, or leave it empty.',
        ]);

        $price = null;
        if (trim($this->seriesPrice) !== '') {
            if (($currency = $this->currency()) === null) {
                $this->addError('seriesPrice', 'Choose the site currency in Premium Chapters → Settings first.');

                return;
            }
            if (($price = $this->parsePrice($this->seriesPrice, $currency)) === null) {
                $this->addError('seriesPrice', $this->priceError($currency, allowEmpty: true));

                return;
            }
        }

        $days = $this->earlyAccessDays === '' ? null : (int) $this->earlyAccessDays;

        if ($price === null && $days === null) {
            SeriesDefault::query()->whereKey($series->id)->delete();
        } else {
            SeriesDefault::query()->updateOrCreate(['series_id' => $series->id], [
                'price' => $price,
                'currency' => $price === null ? null : $this->currency(),
                'early_access_days' => $days,
            ]);
        }

        $this->load();
        $this->saved = ['target' => 'series', 'message' => 'Defaults for '.$series->title.' saved.'];
    }

    public function saveChapter(int $chapterId): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        $chapter = Chapter::query()->where('series_id', $this->seriesId)->findOrFail($chapterId);
        $row = $this->chapters[$chapterId] ?? null;
        abort_if(! is_array($row), 404);
        $this->saved = null;

        $field = "chapters.{$chapterId}";
        $this->validate([
            "{$field}.mode" => ['required', 'in:'.implode(',', self::MODES)],
            "{$field}.free_from" => ['nullable', 'date_format:Y-m-d'],
        ], [
            "{$field}.free_from.*" => 'Enter a date, or leave it empty.',
        ]);

        $price = match ($row['mode']) {
            'series' => null,
            'free' => 0,
            'price' => $this->chapterPrice($field, (string) ($row['price'] ?? '')),
        };
        if ($row['mode'] === 'price' && $price === null) {
            return;
        }

        $freeFrom = ($row['free_from'] ?? '') === ''
            ? null
            : CarbonImmutable::createFromFormat('!Y-m-d', $row['free_from'], config('app.timezone'));

        if ($price === null && $freeFrom === null) {
            ChapterPrice::query()->whereKey($chapter->id)->delete();
        } else {
            ChapterPrice::query()->updateOrCreate(['chapter_id' => $chapter->id], [
                'price' => $price,
                'currency' => $price ? $this->currency() : null,
                'free_from' => $freeFrom,
            ]);
        }

        $this->load();
        $this->saved = ['target' => 'chapter-'.$chapter->id, 'message' => 'Chapter '.$chapter->displayNumber().' saved.'];
    }

    public function render(): View
    {
        $currency = $this->currency();
        $chapters = $this->seriesChapters();
        $summaries = [];

        foreach (Pricing::forChapters($chapters->getCollection(), $currency) as $id => $price) {
            $summaries[$id] = $price['price'] === null
                ? 'Free'
                : Currencies::format($price['price'], (string) $price['currency'])
                    .($price['from'] === 'series' ? ' (series price)' : '')
                    .($price['sellable'] ? '' : ', not on sale: not the site currency')
                    .($price['free_from'] ? ' · free from '.$price['free_from']->format('j M Y') : '');
        }

        return view('premium-chapters::pricing-page', [
            'hasSeries' => $this->seriesId !== null || Series::query()->exists(),
            'selected' => $this->seriesId === null ? null : Series::query()->find($this->seriesId, ['id', 'title']),
            'matches' => $this->seriesMatches(),
            'list' => $chapters,
            'summaries' => $summaries,
            'currency' => $currency,
            'decimals' => $currency === null ? 2 : Currencies::decimals($currency),
        ]);
    }

    /** Fill the form from what is stored for the selected series and the page of chapters shown. */
    private function load(): void
    {
        $this->resetValidation();
        $this->saved = null;
        $currency = $this->currency();
        $default = $this->seriesDefault();

        $this->seriesPrice = $this->amount($default?->price, $default?->currency, $currency);
        $this->earlyAccessDays = $default?->early_access_days === null ? '' : (string) $default->early_access_days;

        $chapters = $this->seriesChapters()->getCollection();
        $own = ChapterPrice::query()->whereIn('chapter_id', $chapters->modelKeys())->get()->keyBy('chapter_id');
        $this->chapters = [];

        foreach ($chapters as $chapter) {
            $price = $own->get($chapter->id);
            $this->chapters[$chapter->id] = [
                'mode' => match (true) {
                    $price?->price === null => 'series',
                    $price->price === 0 => 'free',
                    default => 'price',
                },
                'price' => $this->amount($price?->price ?: null, $price?->currency, $currency),
                'free_from' => $price?->free_from?->format('Y-m-d') ?? '',
            ];
        }
    }

    /**
     * Series whose title contains the search, a few at a time.
     *
     * @return Collection<int, Series>
     */
    private function seriesMatches(): Collection
    {
        $term = trim($this->seriesSearch);
        if ($term === '') {
            return new Collection;
        }

        return Series::query()
            ->where('title', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%')
            ->orderBy('title')
            ->limit(self::SEARCH_RESULTS)
            ->get(['id', 'title']);
    }

    private function chapterPrice(string $field, string $amount): ?int
    {
        if (($currency = $this->currency()) === null) {
            $this->addError("{$field}.price", 'Choose the site currency in Premium Chapters → Settings first.');

            return null;
        }

        $price = $this->parsePrice($amount, $currency);
        if ($price === null) {
            $this->addError("{$field}.price", $this->priceError($currency, allowEmpty: false));
        }

        return $price;
    }

    /** A price above zero in minor units, or null when the amount is not one. */
    private function parsePrice(string $amount, string $currency): ?int
    {
        $price = Currencies::toMinor($amount, $currency);

        return $price !== null && $price > 0 ? $price : null;
    }

    private function priceError(string $currency, bool $allowEmpty): string
    {
        $example = Currencies::decimals($currency) === 0 ? '500' : '4.99';

        return 'Enter a price above zero in '.strtoupper($currency).', like '.$example.($allowEmpty ? ', or leave it empty.' : '.');
    }

    /** A stored price as staff type it, or '' when there is none in the site currency. */
    private function amount(?int $price, ?string $storedCurrency, ?string $currency): string
    {
        return $price !== null && $currency !== null && $storedCurrency === $currency
            ? Currencies::toAmount($price, $currency)
            : '';
    }

    private function currency(): ?string
    {
        $currency = Koma::plugins()->context(PremiumChaptersPlugin::SLUG)->settings()->get('currency');

        return is_string($currency) && Currencies::has($currency) ? $currency : null;
    }

    private function seriesDefault(): ?SeriesDefault
    {
        return $this->seriesId === null ? null : SeriesDefault::query()->find($this->seriesId);
    }

    /** @return LengthAwarePaginator<int, Chapter> */
    private function seriesChapters(): LengthAwarePaginator
    {
        return Chapter::query()
            ->where('series_id', $this->seriesId ?? 0)
            ->orderBy('number')
            ->paginate(self::CHAPTERS_PER_PAGE, pageName: 'chapters');
    }
}
