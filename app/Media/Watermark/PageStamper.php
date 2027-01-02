<?php

namespace App\Media\Watermark;

use App\Media\ImageProcessingException;
use App\Media\ImageProcessor;
use App\Media\ProcessedImage;
use GdImage;
use Illuminate\Support\Facades\Storage;

/**
 * Draws a mark on a copy of a page. It reads bytes and returns bytes; files and
 * rows are PageMarker's work. An ImageProcessingException means that this page,
 * or any page on this server, cannot be marked, and says why.
 */
class PageStamper extends ImageProcessor
{
    /** What a WebP image can hold, in either direction. */
    private const MAX_SIDE = 16383;

    /** Bytes for the mark and the finished file, besides the page's pixels. */
    private const MEMORY_BESIDES = 16 * 1024 * 1024;

    /** A code point that will never be a character, which a font draws as its empty box. */
    private const NO_CHARACTER = "\u{FFFF}";

    /** The logo's file, so a chapter reads it once. As pixels it would take memory from the next page. */
    private ?string $logoPath = null;

    private ?string $logo = null;

    /** Whether this server can draw text marks. Without FreeType, only a logo. */
    public function drawsText(): bool
    {
        return function_exists('imagettftext')
            && (gd_info()['FreeType Support'] ?? false)
            && is_file($this->font());
    }

    /** Why this server's PHP cannot draw a mark of this kind, or null when it can. */
    public function problemWith(string $kind): ?string
    {
        return match (true) {
            ! $this->webpAvailable() => 'This server\'s PHP cannot write WebP images, so it cannot add a watermark.',
            $kind === Mark::TEXT && ! $this->drawsText() => 'This server\'s PHP cannot draw text. Use a logo as the watermark.',
            default => null,
        };
    }

    /**
     * The characters of a text that the font has no shape for. They would be
     * drawn as empty boxes.
     *
     * @return list<string>
     */
    public function missingCharacters(string $text): array
    {
        $box = $this->shape(self::NO_CHARACTER);

        return array_values(array_filter(
            array_unique(mb_str_split($text)),
            // GD reads no further than U+FFFF.
            fn (string $character): bool => mb_ord($character) > 0xFFFF || $this->shape($character) === $box,
        ));
    }

    /** The page with its mark, in the same dimensions, as WebP. */
    public function stamp(string $original, Mark $mark): ProcessedImage
    {
        [$page, $mime] = $this->upright($original);
        $width = imagesx($page);
        $height = imagesy($page);

        if (max($width, $height) > self::MAX_SIDE) {
            throw new ImageProcessingException('The page is longer than the '.number_format(self::MAX_SIDE).' pixels a WebP image can hold.');
        }

        $this->draw($page, $mark);
        $stamped = $this->encode($page, $mime, ['webp', 'image/webp']);

        if ($stamped->width !== $width || $stamped->height !== $height) {
            throw new ImageProcessingException('The watermark changed the size of the page.', false);
        }

        return $stamped;
    }

    /** A small copy of the page with its mark. Of a long strip, only the part where the mark is. */
    public function preview(string $original, Mark $mark, int $width): ProcessedImage
    {
        [$page, $mime] = $this->upright($original);
        $page = $this->resizeWithin($page, $width, PHP_INT_MAX);
        $this->draw($page, $mark);

        $height = imagesy($page);
        $shown = min($height, (int) round(imagesx($page) * 1.5));

        if ($shown < $height) {
            $part = $this->canvas(imagesx($page), $shown);
            imagecopy($part, $page, 0, 0, 0, match (true) {
                str_starts_with($mark->position, 'top') => 0,
                $mark->position === 'center' => intdiv($height - $shown, 2),
                default => $height - $shown,
            }, imagesx($page), $shown);
            $page = $part;
        }

        return $this->encode($page, $mime, ['webp', 'image/webp']);
    }

    /** @return array{GdImage, string} the page the way a browser shows it, and the original's type */
    private function upright(string $original): array
    {
        if (($problem = $this->problemWith(Mark::LOGO)) !== null) {
            throw new ImageProcessingException($problem, false);
        }

        $this->assertMemoryFor($original);
        [$page, $mime] = $this->pixels($original);

        return [$this->turn($page, $this->orientationOf($original, $mime)), $mime];
    }

    private function draw(GdImage $page, Mark $mark): void
    {
        $width = imagesx($page);
        $height = imagesy($page);
        $layer = $this->layer($mark, $width, $height);
        [$x, $y] = $this->place($mark->position, $width, $height, imagesx($layer), imagesy($layer));

        imagealphablending($page, true);

        if (! imagecopy($page, $layer, $x, $y, 0, 0, imagesx($layer), imagesy($layer))) {
            throw new ImageProcessingException('The watermark could not be drawn.', false);
        }
    }

    protected function font(): string
    {
        return resource_path('fonts/NotoSans-Bold.ttf');
    }

    /** Running out of memory ends the request, and with it the upload, so it is checked first. */
    private function assertMemoryFor(string $original): void
    {
        $limit = $this->memoryLimit();
        [$width, $height] = @getimagesizefromstring($original) ?: [0, 0];

        // Four bytes a pixel, twice: GD copies the page to read, turn, or write it.
        if ($limit > 0 && memory_get_usage() + 8 * $width * $height + self::MEMORY_BESIDES > $limit) {
            throw new ImageProcessingException('PHP\'s memory limit is too low to add a watermark to a page this large. Raise memory_limit.', false);
        }
    }

    /** @return array{GdImage, string} the image and its type */
    private function pixels(string $bytes): array
    {
        [$image, $mime] = $this->decodeBytes($bytes);

        // A PNG may name one colour that stands for nothing. Copying leaves it out.
        if (imagecolortransparent($image) >= 0) {
            $copy = $this->canvas(imagesx($image), imagesy($image));
            imagecopy($copy, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            $image = $copy;
        }

        return [$image, $mime];
    }

    /** In bytes; 0 or less is no limit. */
    protected function memoryLimit(): int
    {
        return ini_parse_quantity((string) ini_get('memory_limit'));
    }

    /** The mark at the size this page needs, faded to its opacity. */
    private function layer(Mark $mark, int $pageWidth, int $pageHeight): GdImage
    {
        $maxWidth = max(1, (int) round($pageWidth * $mark->size / 100));
        // A tall logo, or two letters, would else cover the page.
        $maxHeight = max(1, (int) floor($pageHeight / 2));
        $layer = $mark->kind === Mark::TEXT
            ? $this->drawText($mark->content, $maxWidth, min($maxHeight, max(1, (int) round($maxWidth * 0.4))))
            : $this->drawLogo($mark->content, $maxWidth, $maxHeight);
        $this->fade($layer, $mark->opacity);

        return $layer;
    }

    private function drawLogo(string $path, int $maxWidth, int $maxHeight): GdImage
    {
        if ($this->logo === null || $this->logoPath !== $path) {
            $disk = Storage::disk('media');
            $bytes = $disk->exists($path) ? $disk->get($path) : null;

            if (! is_string($bytes)) {
                throw new ImageProcessingException('The watermark logo is missing. Upload it again.', false);
            }

            [$this->logo, $this->logoPath] = [$bytes, $path];
        }

        [$logo] = $this->pixels($this->logo);
        $width = imagesx($logo);
        $height = imagesy($logo);
        $scale = min($maxWidth / $width, $maxHeight / $height);
        $layer = $this->canvas(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));

        if (! imagecopyresampled($layer, $logo, 0, 0, 0, 0, imagesx($layer), imagesy($layer), $width, $height)) {
            throw new ImageProcessingException('The watermark logo could not be resized.', false);
        }

        return $layer;
    }

    /** White letters with a dark edge, so they show on white paper and on black panels. */
    private function drawText(string $text, int $maxWidth, int $maxHeight): GdImage
    {
        if (($problem = $this->problemWith(Mark::TEXT)) !== null) {
            throw new ImageProcessingException($problem, false);
        }

        $text = $this->literal($text);
        $measure = fn (float $size): array => $this->textBox($text, $size);

        [$width, $height] = $measure(100);
        // The edge is a twentieth of the letters' size, on every side.
        $size = 100 * min($maxWidth / ($width + 10), $maxHeight / ($height + 10));
        $edge = max(1, (int) round($size / 20));
        [$width, $height, $left, $top] = $measure($size);

        $layer = $this->canvas($width + 2 * $edge, $height + 2 * $edge);
        imagealphablending($layer, true);
        $dark = imagecolorallocate($layer, 0, 0, 0);
        $light = imagecolorallocate($layer, 255, 255, 255);

        for ($step = 0; $step < 16; $step++) {
            $angle = $step * M_PI / 8;
            imagettftext(
                $layer, $size, 0,
                $edge - $left + (int) round($edge * cos($angle)),
                $edge - $top + (int) round($edge * sin($angle)),
                $dark, $this->font(), $text,
            );
        }

        imagettftext($layer, $size, 0, $edge - $left, $edge - $top, $light, $this->font(), $text);

        return $layer;
    }

    /** GD reads "&#38;" and "&amp;" in a text as the character they stand for. */
    private function literal(string $text): string
    {
        return str_replace('&', '&#38;', $text);
    }

    /** How the font draws one character, for comparing it with another. */
    private function shape(string $character): string
    {
        $image = imagecreatetruecolor(64, 64);
        imagettftext($image, 24, 0, 16, 44, 0xFFFFFF, $this->font(), $this->literal($character));

        return $this->captureEncoding(fn (): bool => imagepng($image, null, 1));
    }

    /** @return array{int, int, int, int} width, height, and where it starts from the pen's position */
    private function textBox(string $text, float $size): array
    {
        $box = imagettfbbox($size, 0, $this->font(), $text);

        if (! is_array($box)) {
            throw new ImageProcessingException('The watermark text could not be measured.', false);
        }

        $left = min($box[0], $box[6]);
        $top = min($box[5], $box[7]);

        return [max(1, max($box[2], $box[4]) - $left), max(1, max($box[1], $box[3]) - $top), $left, $top];
    }

    /** Multiplies the opacity into each pixel, which GD has no function for. */
    private function fade(GdImage $layer, int $opacity): void
    {
        if ($opacity >= 100) {
            return;
        }

        // GD counts transparency: 0 is solid, 127 is nothing.
        $faded = array_map(fn (int $alpha): int => (127 - (int) round((127 - $alpha) * $opacity / 100)) << 24, range(0, 127));
        imagealphablending($layer, false);

        for ($y = 0, $height = imagesy($layer); $y < $height; $y++) {
            for ($x = 0, $width = imagesx($layer); $x < $width; $x++) {
                $color = imagecolorat($layer, $x, $y);
                imagesetpixel($layer, $x, $y, $faded[$color >> 24 & 0x7F] | $color & 0xFFFFFF);
            }
        }
    }

    /** @return array{int, int} */
    private function place(string $position, int $pageWidth, int $pageHeight, int $width, int $height): array
    {
        $margin = (int) round(min($pageWidth, $pageHeight) * 0.02);
        $right = max(0, $pageWidth - $width - $margin);
        $bottom = max(0, $pageHeight - $height - $margin);
        $middle = intdiv(max(0, $pageWidth - $width), 2);

        return match ($position) {
            'top-left' => [min($margin, $right), min($margin, $bottom)],
            'top-right' => [$right, min($margin, $bottom)],
            'bottom-left' => [min($margin, $right), $bottom],
            'bottom-center' => [$middle, $bottom],
            'center' => [$middle, intdiv(max(0, $pageHeight - $height), 2)],
            default => [$right, $bottom],
        };
    }

    /**
     * Which way round a browser shows the original. An imported page keeps its
     * own bytes, so its rotation is still only a note in the file.
     */
    private function orientationOf(string $bytes, string $mime): int
    {
        if ($mime !== 'image/jpeg' || ! str_contains(substr($bytes, 0, 131072), "Exif\0\0")) {
            return 1;
        }

        if (! $this->exifAvailable()) {
            throw new ImageProcessingException('The page may be stored sideways, and this server cannot tell without the PHP EXIF extension.', false);
        }

        $stream = fopen('php://memory', 'r+b');
        fwrite($stream, $bytes);
        rewind($stream);

        try {
            return $this->orientationIn($stream);
        } finally {
            fclose($stream);
        }
    }
}
