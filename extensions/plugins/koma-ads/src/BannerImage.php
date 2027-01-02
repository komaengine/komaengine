<?php

namespace KomaEngine\KomaAds;

use App\Media\ImageProcessor;
use App\Media\Migration\MediaWriteFreeze;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The images of banners, on the media disk. A file is named after what is in
 * it, so its address never shows another image, and two banners with the same
 * image share one file.
 */
final class BannerImage
{
    public const DIRECTORY = 'plugins/koma-ads';

    /** The names it gives. The public route accepts no other. */
    public const NAME = '[a-f0-9]{32}\.(?:webp|png|jpg)';

    /** A larger image is made smaller: this is wider than any common banner. */
    public const MAX_WIDTH = 1940;

    public const MAX_HEIGHT = 1200;

    public const BUSY = 'Another banner is being saved or deleted. Try again in a minute.';

    /**
     * Makes one change at a time: another banner may be about to use the very
     * file that this one lets go of.
     *
     * @throws LockTimeoutException when another change takes too long
     */
    public static function alone(Closure $change): void
    {
        Cache::lock('koma-ads-images', 60)->block(10, $change);
    }

    /**
     * Saves a new image, without anything else the file carries, such as where
     * a photo was taken.
     *
     * @return array{image: string, image_width: int, image_height: int}
     */
    public static function store(UploadedFile $file): array
    {
        app(MediaWriteFreeze::class)->assertWritable();

        $image = app(ImageProcessor::class)->processLogo($file, self::MAX_WIDTH, self::MAX_HEIGHT);
        $path = self::DIRECTORY.'/'.substr(hash('sha256', $image->bytes), 0, 32).'.'.$image->extension;

        if (! Storage::disk('media')->put($path, $image->bytes)) {
            throw new RuntimeException('A banner image could not be stored.');
        }

        return ['image' => $path, 'image_width' => $image->width, 'image_height' => $image->height];
    }

    /** Deletes an image that no banner has any more. */
    public static function forget(string $path): void
    {
        if (Ad::query()->where('image', $path)->exists()) {
            return;
        }

        try {
            if (! Storage::disk('media')->delete($path)) {
                report(new RuntimeException("The banner image $path could not be deleted."));
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
