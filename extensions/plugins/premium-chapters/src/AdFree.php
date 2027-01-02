<?php

namespace KomaEngine\PremiumChapters;

use App\Engine\Plugins\PluginSettings;
use App\Models\User;
use App\Support\Koma;

/**
 * Subscribers see no ads, whichever plugin shows them, unless staff turn that
 * off. Buying single chapters does not count. KomaEngine asks about it from
 * version 1.5.0 on; before that nothing here is offered.
 */
final class AdFree
{
    private const SETTING = 'ad_free';

    public static function isAvailable(): bool
    {
        return PremiumChaptersPlugin::runsOn('1.5.0');
    }

    public static function isOn(): bool
    {
        return (bool) self::settings()->get(self::SETTING, true);
    }

    public static function turn(bool $on): void
    {
        self::settings()->set(self::SETTING, $on);
    }

    public static function for(?User $viewer): bool
    {
        return $viewer !== null && self::isOn() && app(Entitlements::class)->subscribes($viewer);
    }

    /** Whether to tell readers: not on a site that has no ads anyway. */
    public static function isWorthSaying(): bool
    {
        return self::isAvailable() && self::isOn() && (bool) Koma::setting('community_ads_enabled', false);
    }

    private static function settings(): PluginSettings
    {
        return Koma::plugins()->context(PremiumChaptersPlugin::SLUG)->settings();
    }
}
