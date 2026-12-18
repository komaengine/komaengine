<?php

namespace App\Media;

/**
 * The CDN that media public to everyone may be linked on (docs/storage.md,
 * "A CDN in front of media"): MEDIA_CDN_URL in the server environment, or
 * else the address saved in Settings → Media & Storage, which
 * SettingsConfigBridge puts in filesystems.media_cdn_url at boot.
 *
 * The CDN pulls /media/ and /branding/ from this site; KomaEngine never
 * contacts it. Without one, or with an address that cannot be used, every
 * media URL and header stays exactly as it was.
 */
final class MediaCdn
{
    /** The setting that holds the address on a site whose environment sets none. */
    public const SETTING = 'media_cdn_url';

    /**
     * O5's N: seconds a CDN or browser may keep a page or cover that is
     * public to everyone. Hashed branding files keep their year.
     */
    public const MAX_AGE = 3600;

    /** The request attribute MediaDelivery sets on an answer a CDN may keep. */
    public const SHARED = 'koma.media.shared';

    /** The query parameter that changes when a page or cover changes. */
    public const VERSION = 'v';

    /** Whether MEDIA_CDN_URL chooses the CDN, so Settings show it read-only. */
    public static function fromEnvironment(): bool
    {
        return (bool) config('filesystems.media_cdn_from_environment');
    }

    /** The CDN's base address (https, host, and port), or null for none. */
    public function url(): ?string
    {
        $value = config('filesystems.media_cdn_url');

        return is_string($value) && self::problem($value) === null ? self::normalize($value) : null;
    }

    public function enabled(): bool
    {
        return $this->url() !== null;
    }

    /**
     * Why an address cannot be the CDN's, or null when it can or is empty:
     * https:// and a host name (and port) only.
     */
    public static function problem(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $parts = preg_match('/[\x00-\x20\x7F]/', $value) === 1 ? false : parse_url($value);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])
            || filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return 'CDN address must be an https:// address with a host name, such as https://cdn.example.com.';
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return 'CDN address must be the host name alone, with no path, query, or user name.';
        }

        return null;
    }

    /** An address that passes problem() in one spelling: lower-case host, no trailing slash. */
    public static function normalize(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || self::problem($value) !== null) {
            return null;
        }

        $parts = parse_url($value);

        return 'https://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
