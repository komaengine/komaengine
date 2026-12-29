<?php

namespace KomaEngine\PremiumChapters;

use App\Models\Chapter;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\SeriesDefault;

/**
 * What each chapter costs once its own price and its series' defaults are
 * combined. A chapter's own price wins over the series price, and 0 makes
 * it free; its own free date (set by staff, or fixed at publication by
 * {@see EarlyAccess}) wins over the series' early-access days, counted from
 * publication, and so does staff's choice of no date at all. A price in another currency than the site's
 * still counts as a price, so the chapter stays paid, but it is not
 * `sellable`: Koma never charges in a currency staff did not choose.
 */
final class Pricing
{
    /**
     * Keyed by chapter ID, in two queries for any number of chapters and
     * series. `price` null means free; `from` says where the price came
     * from: `chapter`, `series`, or `none`.
     *
     * @param  Collection<int, Chapter>  $chapters
     * @return array<int, array{price: ?int, currency: ?string, sellable: bool, from: string, free_from: ?CarbonInterface}>
     */
    public static function forChapters(Collection $chapters, ?string $currency): array
    {
        $own = ChapterPrice::query()->whereIn('chapter_id', $chapters->pluck('id')->all())->get()->keyBy('chapter_id');
        $defaults = SeriesDefault::query()->whereIn('series_id', $chapters->pluck('series_id')->unique()->values()->all())->get()->keyBy('series_id');
        $result = [];

        foreach ($chapters as $chapter) {
            /** @var ?ChapterPrice $price */
            $price = $own->get($chapter->id);
            /** @var ?SeriesDefault $series */
            $series = $defaults->get($chapter->series_id);
            [$amount, $stored, $from] = match (true) {
                $price?->price !== null => [$price->price, $price->currency, 'chapter'],
                $series?->price !== null => [$series->price, $series->currency, 'series'],
                default => [null, null, 'none'],
            };
            $paid = $amount !== null && $amount > 0;

            $freeFrom = $paid ? $price?->freeDate() : null;
            if ($paid && $price?->free_from === null && $series?->early_access_days !== null && $chapter->published_at !== null) {
                $freeFrom = $chapter->published_at->copy()->addDays($series->early_access_days);
            }

            $result[$chapter->id] = [
                'price' => $paid ? $amount : null,
                'currency' => $paid ? $stored : null,
                'sellable' => $paid && $currency !== null && $stored === $currency,
                'from' => $from,
                'free_from' => $freeFrom,
            ];
        }

        return $result;
    }
}
