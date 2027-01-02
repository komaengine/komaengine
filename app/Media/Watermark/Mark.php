<?php

namespace App\Media\Watermark;

/** One way of marking a page: what is drawn, where, how large, and how strong. */
final readonly class Mark
{
    public const LOGO = 'logo';

    public const TEXT = 'text';

    public const POSITIONS = ['top-left', 'top-right', 'bottom-left', 'bottom-right', 'bottom-center', 'center'];

    public const DEFAULT_POSITION = 'bottom-right';

    /** Percent of the page's width. */
    public const DEFAULT_SIZE = 20;

    public const MIN_SIZE = 5;

    public const MAX_SIZE = 50;

    /** Percent. */
    public const DEFAULT_OPACITY = 60;

    public const MIN_OPACITY = 10;

    public const MAX_TEXT = 60;

    /** Raise it when PageStamper draws the same mark differently, so older pages count as out of date. */
    private const DRAWING = 1;

    public string $position;

    public int $size;

    public int $opacity;

    /**
     * @param  string  $kind  LOGO or TEXT
     * @param  string  $content  the logo's path on the media disk, which changes with the logo, or the text
     */
    private function __construct(public string $kind, public string $content, string $position, int $size, int $opacity)
    {
        $this->position = in_array($position, self::POSITIONS, true) ? $position : self::DEFAULT_POSITION;
        $this->size = max(self::MIN_SIZE, min(self::MAX_SIZE, $size));
        $this->opacity = max(self::MIN_OPACITY, min(100, $opacity));
    }

    public static function logo(
        string $path,
        string $position = self::DEFAULT_POSITION,
        int $size = self::DEFAULT_SIZE,
        int $opacity = self::DEFAULT_OPACITY,
    ): self {
        return new self(self::LOGO, $path, $position, $size, $opacity);
    }

    public static function text(
        string $text,
        string $position = self::DEFAULT_POSITION,
        int $size = self::DEFAULT_SIZE,
        int $opacity = self::DEFAULT_OPACITY,
    ): self {
        return new self(self::TEXT, $text, $position, $size, $opacity);
    }

    /** What `pages.mark` holds: the same for two pages only when their marks look the same. */
    public function fingerprint(): string
    {
        return substr(hash('sha256', json_encode(
            [self::DRAWING, $this->kind, $this->content, $this->position, $this->size, $this->opacity],
            JSON_THROW_ON_ERROR,
        )), 0, 16);
    }
}
