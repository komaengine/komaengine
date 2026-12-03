<?php

namespace App\Engine\Extensions;

/**
 * Rules every plugin and theme manifest must meet before the extension loads.
 * A folder that breaks one is listed as "Not loaded" with the reason instead
 * of being skipped silently.
 */
final class ManifestRules
{
    /** The slug rule site backups already require. */
    public const SLUG = '/\A[a-z0-9][a-z0-9-]{0,63}\z/D';

    /**
     * A theme accent goes into a <style> block as is, so only plain colours
     * made of digits are accepted: #rrggbb, or oklch(L C H) as the built-in
     * themes use.
     */
    private const ACCENTS = [
        '/\A#[0-9a-fA-F]{6}\z/D',
        '/\Aoklch\(\d{1,3}(?:\.\d{1,6})?%? \d{1,3}(?:\.\d{1,6})? \d{1,3}(?:\.\d{1,6})?\)\z/D',
    ];

    /** Why a slug is not allowed, or null when it is. */
    public static function slugProblem(mixed $slug): ?string
    {
        if (is_string($slug) && preg_match(self::SLUG, $slug) === 1) {
            return null;
        }

        $shown = is_string($slug) ? '"'.self::printable($slug).'"' : 'in the manifest, which is not text,';

        return "The slug {$shown} is not allowed. Use 1 to 64 lower-case letters, digits, and hyphens, starting with a letter or digit.";
    }

    public static function accent(mixed $accent, string $default): string
    {
        if (is_string($accent)) {
            foreach (self::ACCENTS as $pattern) {
                if (preg_match($pattern, $accent) === 1) {
                    return $accent;
                }
            }
        }

        return $default;
    }

    /**
     * @param  'plugin'|'theme'  $kind
     * @param  list<string>  $folders
     */
    public static function duplicateReason(string $kind, string $slug, array $folders): string
    {
        $count = count($folders) === 2 ? 'Two' : (string) count($folders);

        return "{$count} {$kind}s use the slug {$slug}: ".implode(', ', $folders).'. None of them loads until only one remains.';
    }

    /** Text from a manifest, safe to show: printable ASCII, at most 80 characters. */
    public static function printable(string $value): string
    {
        $value = preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '?';

        return strlen($value) > 80 ? substr($value, 0, 77).'...' : $value;
    }
}
