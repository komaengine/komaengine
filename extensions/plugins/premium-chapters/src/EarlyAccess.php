<?php

namespace KomaEngine\PremiumChapters;

use App\Models\Chapter;
use Carbon\CarbonInterface;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use Throwable;

/**
 * Series early access, fixed when a chapter is published: a paid chapter in
 * a series with early-access days gets its own free date, that many days
 * after publication, unless staff already gave it one or emptied it.
 * Publishing it again after a take-down sets the date again, from the new
 * publication; the old one would open the chapter at once. Changing the
 * series' days later moves no date already set. Chapters that were published
 * without the hook (before the module, or by an import) keep using the
 * series' days from their publication date; see {@see Pricing}.
 */
final class EarlyAccess
{
    /**
     * The `chapter.saved` action: a chapter that is no longer published loses
     * the date its publication set, so nothing but a new publication, or
     * staff, decides when it opens.
     */
    public static function clear(Chapter $chapter): void
    {
        if ($chapter->isPublished()) {
            return;
        }

        try {
            $own = ChapterPrice::query()->find($chapter->getKey());
            if ($own?->free_from === null || $own->freeDateIsStaffs()) {
                return;
            }

            $own->price === null ? $own->delete() : $own->forceFill(['free_from' => null])->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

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

            if ($own?->freeDateIsStaffs()) {
                return;
            }

            $freeFrom = $series?->early_access_days !== null && $price > 0
                ? self::freeFrom($chapter->published_at, $series->early_access_days)
                : null;

            if ($freeFrom === null && $own?->free_from === null) {
                return;
            }

            if ($freeFrom === null && $own?->price === null) {
                $own->delete();

                return;
            }

            ChapterPrice::query()->updateOrCreate(['chapter_id' => $chapter->getKey()], [
                'price' => $own?->price,
                'currency' => $own?->currency,
                'free_from' => $freeFrom,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Midnight marks a day staff chose (see {@see ChapterPrice}), so early access never ends exactly then. */
    private static function freeFrom(CarbonInterface $publishedAt, int $days): CarbonInterface
    {
        $date = $publishedAt->copy()->addDays($days);

        return $date->equalTo($date->copy()->startOfDay()) ? $date->addSecond() : $date;
    }
}
