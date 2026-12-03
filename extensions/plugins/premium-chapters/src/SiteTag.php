<?php

namespace KomaEngine\PremiumChapters;

/**
 * Which KomaEngine site a Stripe object belongs to. One Stripe account can
 * serve several sites (a staging and a production site, or two sites of one
 * operator), and every webhook endpoint and every reconcile run sees the
 * whole account, so each Checkout Session and subscription this site starts
 * carries the site's tag, and nothing without it unlocks or locks anything
 * here. The tag is derived from the application key: a site restored from
 * its backup keeps it, and a key rotated through `APP_PREVIOUS_KEYS` still
 * recognises the sales made before.
 */
final class SiteTag
{
    public const KEY = 'koma_site';

    /**
     * The metadata every Stripe object this site creates carries.
     *
     * @return array{koma_plugin: string, koma_site: string}
     */
    public static function metadata(): array
    {
        return ['koma_plugin' => PremiumChaptersPlugin::SLUG, self::KEY => self::for((string) config('app.key'))];
    }

    /** Whether Stripe metadata names this module and this site. */
    public static function owns(mixed $metadata): bool
    {
        if (! is_array($metadata) || ($metadata['koma_plugin'] ?? null) !== PremiumChaptersPlugin::SLUG || ! is_string($metadata[self::KEY] ?? null)) {
            return false;
        }

        foreach ([config('app.key'), ...(array) config('app.previous_keys', [])] as $key) {
            if (is_string($key) && $key !== '' && hash_equals(self::for($key), $metadata[self::KEY])) {
                return true;
            }
        }

        return false;
    }

    /** Not the key itself, nor anything that reveals it. */
    private static function for(string $appKey): string
    {
        return substr(hash_hmac('sha256', 'premium-chapters:stripe-site', $appKey), 0, 32);
    }
}
