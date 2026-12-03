<?php

namespace App\Engine\Updates;

/**
 * KOMA_TEST_UPDATE_FEED, for rehearsing one-click updates on a real host: an
 * HTTPS address that stands in for https://komaengine.com/ for the update
 * feed (releases/latest.json), the signed manifest (releases/update.json),
 * and the release ZIP the manifest names, which must be under it. Like
 * KOMA_TRUST_TEST_KEYS, which the test feed's signing key needs, it is
 * ignored when APP_ENV is production, and while it is honored the Updates
 * page and Health say so. The extension directory is not affected.
 */
final class TestUpdateFeed
{
    /** The honored test feed's address, ending in a slash, or null. */
    public static function url(): ?string
    {
        $url = trim((string) config('koma.updates.test_feed', ''));

        if ($url === '' || app()->environment('production')
            || preg_match('#\Ahttps://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~-]+)*/?\z#D', $url) !== 1) {
            return null;
        }

        return rtrim($url, '/').'/';
    }

    /** Point the update feed and manifest, and the trusted hosts, at the test feed when one is honored. */
    public static function apply(): void
    {
        $base = self::url();

        if ($base === null) {
            return;
        }

        config([
            'koma.updates.feed_url' => $base.'releases/latest.json',
            'koma.updates.manifest_url' => $base.'releases/update.json',
            'koma.trust.hosts' => array_values(array_unique([...(array) config('koma.trust.hosts', []), $base])),
        ]);
    }
}
