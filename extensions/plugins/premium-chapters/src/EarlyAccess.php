<?php

namespace KomaEngine\PremiumChapters;

use App\Models\Chapter;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use Throwable;

/**
 * Series early access, fixed when a chapter is published: a paid chapter in
 * a series with early-access days gets its own free date, that many days
 * after publication, unless staff already gave it one. Changing the series'
 * days later moves no date already set. Chapters that were published
 * without the hook (before the module, or by an import) keep using the
 * series' days from their publication date; see {@see Pricing}.
 */
final class EarlyAccess
{
    /** The `chapter.published` action. A failure is reported, never passed to the publisher. */
    public static function fix(Chapter $chapter): void
    {
        try {
            if ($chapter->published_at === null) {
                return;
            }

            $own = ChapterPrice::query()->find($chapter->getKey());
            $series = SeriesDefault::query()->find($chapter->series_id);
            $price = $own?->price ?? $series?->price;

            if ($own?->free_from !== null || $series?->early_access_days === null || $price === null || $price <= 0) {
                return;
            }

            ChapterPrice::query()->updateOrCreate(['chapter_id' => $chapter->getKey()], [
                'price' => $own?->price,
                'currency' => $own?->currency,
                'free_from' => $chapter->published_at->copy()->addDays($series->early_access_days),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
