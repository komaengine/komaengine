<?php

namespace App\Media\Watermark;

use App\Engine\Settings\Settings;

/** The mark that new pages get, as Settings → Media & Storage describes it. */
final class Watermark
{
    /** OFF, or one of Mark's kinds. */
    public const KIND = 'watermark_kind';

    public const OFF = 'off';

    public const TEXT = 'watermark_text';

    /** `['path' => …, 'width' => …, 'height' => …]`, written by WatermarkLogo. */
    public const LOGO = 'watermark_logo';

    public const POSITION = 'watermark_position';

    public const SIZE = 'watermark_size';

    public const OPACITY = 'watermark_opacity';

    /** Apart from the site logo, whose folder and names have a public address. */
    public const DIRECTORY = 'watermark';

    public const FILE_PATTERN = 'mark-[a-f0-9]{32}\.(webp|png|jpg)';

    public function __construct(private readonly Settings $settings) {}

    public function isOn(): bool
    {
        return in_array($this->settings->get(self::KIND), [Mark::LOGO, Mark::TEXT], true);
    }

    /** Null while it is off, or when its logo or text is missing. */
    public function mark(): ?Mark
    {
        return self::describedBy($this->settings->all());
    }

    /**
     * The mark that a set of settings stands for, saved or not.
     *
     * @param  array<string, mixed>  $values
     */
    public static function describedBy(array $values): ?Mark
    {
        $kind = $values[self::KIND] ?? self::OFF;
        $look = [
            (string) ($values[self::POSITION] ?? Mark::DEFAULT_POSITION),
            (int) ($values[self::SIZE] ?? Mark::DEFAULT_SIZE),
            (int) ($values[self::OPACITY] ?? Mark::DEFAULT_OPACITY),
        ];

        if ($kind === Mark::TEXT) {
            $text = self::tidyText((string) ($values[self::TEXT] ?? ''));

            return $text === '' || mb_strlen($text) > Mark::MAX_TEXT ? null : Mark::text($text, ...$look);
        }

        $path = $kind === Mark::LOGO ? self::logoPath($values[self::LOGO] ?? null) : null;

        return $path === null ? null : Mark::logo($path, ...$look);
    }

    /** One line, without the invisible characters that a paste can bring along. */
    public static function tidyText(string $text): string
    {
        // Control and format characters, and the variation selectors that follow a symbol from an emoji picker.
        $visible = (string) preg_replace('/(?!\s)[\p{C}\x{FE00}-\x{FE0F}]/u', '', mb_scrub($text));

        return trim((string) preg_replace('/\s+/u', ' ', $visible));
    }

    /** The logo's path in its stored setting, or null when it is not one this class would draw. */
    public static function logoPath(mixed $stored): ?string
    {
        $path = is_array($stored) ? ($stored['path'] ?? null) : null;

        return is_string($path) && preg_match('#\A'.self::DIRECTORY.'/'.self::FILE_PATTERN.'\z#', $path) === 1 ? $path : null;
    }
}
