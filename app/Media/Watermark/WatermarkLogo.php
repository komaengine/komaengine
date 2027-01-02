<?php

namespace App\Media\Watermark;

use App\Engine\Settings\Settings;
use App\Media\ImageProcessor;
use App\Media\Migration\MediaWriteFreeze;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The logo that Settings → Media & Storage keeps for the watermark. It is a
 * file on the media disk, so backups carry it, but it has no address: someone
 * with the clean logo could cover or remove the mark more easily.
 */
class WatermarkLogo
{
    /** It is decoded for every page, and drawn at half of the widest page or less. */
    private const MAX_SIDE = 1200;

    public function __construct(
        private readonly ImageProcessor $images,
        private readonly Settings $settings,
    ) {}

    /** @return array{path: string, width: int, height: int}|null */
    public function stored(): ?array
    {
        $value = $this->settings->get(Watermark::LOGO);
        $path = Watermark::logoPath($value);

        return $path === null ? null : [
            'path' => $path,
            'width' => (int) ($value['width'] ?? 0),
            'height' => (int) ($value['height'] ?? 0),
        ];
    }

    public function store(UploadedFile $file): void
    {
        app(MediaWriteFreeze::class)->assertWritable();

        $image = $this->images->processLogo($file, self::MAX_SIDE, self::MAX_SIDE);
        // Named by its content, so that a new logo is a new mark.
        $path = Watermark::DIRECTORY.'/mark-'.substr(hash('sha256', $image->bytes), 0, 32).'.'.$image->extension;
        $previous = $this->stored()['path'] ?? null;
        $disk = Storage::disk('media');

        if (! $disk->put($path, $image->bytes) || ! $disk->exists($path)) {
            throw new RuntimeException('The watermark logo could not be stored.');
        }

        // If this fails, the new file stays: the row may be saved already, and a
        // file that no setting names does less harm than a setting without its file.
        $this->settings->set(Watermark::LOGO, ['path' => $path, 'width' => $image->width, 'height' => $image->height]);

        if ($previous !== null && $previous !== $path) {
            $this->delete($previous);
        }
    }

    public function remove(): void
    {
        app(MediaWriteFreeze::class)->assertWritable();

        $previous = $this->stored()['path'] ?? null;
        $this->settings->forget(Watermark::LOGO);

        if ($previous !== null) {
            $this->delete($previous);
        }
    }

    private function delete(string $path): void
    {
        try {
            if (! Storage::disk('media')->delete($path)) {
                report(new RuntimeException('A replaced watermark logo could not be removed.'));
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
