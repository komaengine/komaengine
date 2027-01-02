<?php

namespace KomaEngine\KomaAds;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How often each banner was seen and clicked, per day in the site's time zone.
 */
final class Totals
{
    public const TABLE = 'plugin_koma_ads_totals';

    /** @param  'views'|'clicks'  $what */
    public static function add(Ad $ad, string $what): void
    {
        $day = ['ad_id' => $ad->id, 'day' => now(config('app.timezone'))->toDateString()];

        // The day's first makes the row, and any other request that was just as early finds it.
        if (DB::table(self::TABLE)->where($day)->increment($what) === 0) {
            DB::table(self::TABLE)->insertOrIgnore($day);
            DB::table(self::TABLE)->where($day)->increment($what);
        }
    }

    /**
     * The days on which a banner was seen or clicked, the latest first.
     *
     * @return Collection<int, object{day: string, views: int, clicks: int}>
     */
    public static function days(Ad $ad): Collection
    {
        return DB::table(self::TABLE)->where('ad_id', $ad->id)->orderByDesc('day')->get(['day', 'views', 'clicks']);
    }

    /**
     * The totals of every banner that has any.
     *
     * @return Collection<int, object{views: int, clicks: int}> by ad
     */
    public static function all(): Collection
    {
        return DB::table(self::TABLE)->groupBy('ad_id')
            ->selectRaw('ad_id, sum(views) as views, sum(clicks) as clicks')->get()->keyBy('ad_id');
    }
}
