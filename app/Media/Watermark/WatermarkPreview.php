<?php

namespace App\Media\Watermark;

use App\Media\ImageProcessingException;
use App\Media\MediaStorage;
use App\Media\ProcessedImage;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\User;
use App\Publishing\ChapterAccess;
use Illuminate\Support\Facades\Storage;

/** A mark on one of the site's own pages, for the settings screen. Nothing is stored. */
class WatermarkPreview
{
    /** Pixels; enough to judge a mark by, and quick to draw. */
    private const WIDTH = 720;

    /** Published chapters to look through for a page that can be shown. */
    private const CHAPTERS = 5;

    /** Seconds after which the sample is used instead of looking further. */
    private const PATIENCE = 3;

    public function __construct(
        private readonly PageStamper $stamper,
        private readonly ChapterAccess $access,
        private readonly MediaStorage $media,
    ) {}

    /**
     * @return array{image: string, caption: string} the image as a data: address
     *
     * @throws ImageProcessingException when the mark cannot be drawn, with the reason
     */
    public function of(Mark $mark, ?User $viewer): array
    {
        // The settings screen has just checked a bucket. One that does not answer would hold up every action on it.
        if (! $this->media->isLocal() && ! $this->media->check(cached: true)->ready) {
            throw new ImageProcessingException('There is no preview, because media storage cannot be reached.', false);
        }

        $chapters = Chapter::query()->published()
            ->whereHas('series', fn ($series) => $series->where('is_public', true))
            ->with('series')
            ->latest('published_at')->latest('id')
            ->limit(self::CHAPTERS)->get();
        $until = microtime(true) + self::PATIENCE;

        foreach ($chapters as $chapter) {
            if (microtime(true) > $until) {
                break;
            }

            if ($this->access->decide($chapter, $viewer, ChapterAccess::READER)->denied()) {
                continue;
            }

            // The first page is often a cover or credits.
            $page = $chapter->pages()->limit(2)->get()->last();
            $image = $page === null ? null : $this->onPage($page, $mark);

            if ($image !== null) {
                return $this->answer($image, "On page {$page->sort_order} of {$chapter->series->title}, chapter {$chapter->displayNumber()}.");
            }
        }

        return $this->answer(
            $this->stamper->preview(file_get_contents(resource_path('images/watermark-sample.png')), $mark, self::WIDTH),
            $chapters->isEmpty()
                ? 'On a sample page. Once a chapter is published, one of its pages is shown here.'
                : 'On a sample page, because none of your newest chapters could be shown.',
        );
    }

    /** Null for a page that cannot be shown: its file is missing, or this server cannot open it. */
    private function onPage(Page $page, Mark $mark): ?ProcessedImage
    {
        $bytes = rescue(fn () => Storage::disk('media')->get($page->originalPath()), report: false);

        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        try {
            return $this->stamper->preview($bytes, $mark, self::WIDTH);
        } catch (ImageProcessingException) {
            // If it is the mark that cannot be drawn, the sample will say so.
            return null;
        }
    }

    /** @return array{image: string, caption: string} */
    private function answer(ProcessedImage $image, string $caption): array
    {
        return ['image' => 'data:'.$image->mimeType.';base64,'.base64_encode($image->bytes), 'caption' => $caption];
    }
}
