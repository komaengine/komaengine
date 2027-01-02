<?php

namespace App\Publishing;

use App\Jobs\MarkLatePages;
use App\Media\ImageProcessor;
use App\Media\Migration\MediaWriteFreeze;
use App\Media\Watermark\PageMarker;
use App\Media\Watermark\Watermark;
use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ChapterUploadService
{
    public function __construct(
        protected ImageProcessor $images,
        protected ChapterHistory $history,
        protected ChapterReview $review,
        protected Watermark $watermark,
        protected PageMarker $marker,
    ) {}

    /**
     * Create a chapter with its pages, then publish or schedule it. When the
     * site reviews this uploader's work, it is submitted for review instead.
     *
     * @param  array{number: string|int|float, title?: ?string, scanlation_group?: ?string, language?: ?string}  $attributes
     * @param  array<int, UploadedFile>  $files
     * @param  User|null  $uploader  the signed-in person when left out
     * @param  bool  $watermark  false when the caller adds it once a whole batch is stored
     */
    public function store(
        Series $series,
        array $attributes,
        array $files,
        bool $publish,
        ?CarbonInterface $publishAt = null,
        ?User $uploader = null,
        bool $watermark = true,
    ): Chapter {
        app(MediaWriteFreeze::class)->assertWritable();

        $uploader ??= Auth::user();
        $attemptedPaths = [];
        $directories = [];

        try {
            return DB::transaction(function () use (
                $series,
                $attributes,
                $files,
                $publish,
                $publishAt,
                $uploader,
                $watermark,
                &$attemptedPaths,
                &$directories,
            ) {
                $chapter = $series->chapters()->make([
                    'number' => $attributes['number'],
                    'title' => $attributes['title'] ?? null,
                    'scanlation_group' => $attributes['scanlation_group'] ?? null,
                    'language' => $attributes['language'] ?? null,
                    'status' => 'draft',
                ]);
                $chapter->forceFill(['uploaded_by' => $uploader?->getKey()])->save();
                $this->history->record($chapter, ChapterHistoryEntry::UPLOADED, $uploader);

                $directory = "pages/{$series->id}/{$chapter->id}";
                $directories[] = $directory;

                foreach (array_values($files) as $index => $file) {
                    $sortOrder = $index + 1;
                    $processed = $this->images->processPage($file);
                    $filename = str_pad((string) $sortOrder, 3, '0', STR_PAD_LEFT).'.'.$processed->extension;
                    $expectedPath = $directory.'/'.$filename;

                    $attemptedPaths[] = $expectedPath;
                    $stored = Storage::disk('media')->put($expectedPath, $processed->bytes);

                    if (! $stored || ! Storage::disk('media')->exists($expectedPath)) {
                        throw new RuntimeException("Page {$sortOrder} could not be stored.");
                    }

                    Page::create([
                        'chapter_id' => $chapter->id,
                        'sort_order' => $sortOrder,
                        'image_path' => $expectedPath,
                        'width' => $processed->width,
                        'height' => $processed->height,
                        'file_size' => $processed->fileSize(),
                    ]);
                }

                if ($watermark) {
                    $this->addWatermark([$chapter]);
                }

                return $this->publishOrSubmit($chapter, $publish, $publishAt, $uploader);
            });
        } catch (Throwable $e) {
            try {
                $this->cleanUp($attemptedPaths, $directories);
            } catch (Throwable $cleanupError) {
                report($cleanupError);
            }

            throw $e;
        }
    }

    /**
     * Put the site's mark on the pages of chapters just stored. It comes after
     * all of their originals, so running out of time costs marks and no upload.
     *
     * @param  list<Chapter>  $chapters
     */
    public function addWatermark(array $chapters): void
    {
        if (! $mark = $this->watermark->mark()) {
            return;
        }

        $pages = Page::query()
            ->whereIn('chapter_id', array_map(fn (Chapter $chapter) => $chapter->getKey(), $chapters))
            ->orderBy('id')->get()->keyBy('id');
        $files = $this->marker->newPages($pages->map(fn (Page $page) => [
            $page->image_path,
            $page->file_size,
            fn (): string => (string) Storage::disk('media')->get($page->image_path),
        ])->all(), $mark);

        foreach ($pages as $id => $page) {
            $page->forceFill($files[$id])->saveQuietly();
        }

        MarkLatePages::onceSaved($pages->whereNull('mark')->keys());
    }

    /**
     * Publish or schedule a chapter just uploaded. When the site reviews this
     * uploader's work, it is submitted for review instead.
     *
     * @param  User|null  $uploader  the signed-in person when left out
     */
    public function publishOrSubmit(Chapter $chapter, bool $publish, ?CarbonInterface $publishAt = null, ?User $uploader = null): Chapter
    {
        // Code written before 1.5 names nobody; it must not skip the review.
        $uploader ??= Auth::user();

        if (($publish || $publishAt !== null) && $uploader && ! $this->review->mayPublish($uploader)) {
            $this->review->submit($chapter, $uploader, $publishAt);
        } elseif ($publishAt !== null) {
            $chapter->scheduleFor($publishAt);
        } elseif ($publish) {
            $chapter->publish();
        }

        return $chapter->fresh('pages');
    }

    /**
     * @param  array<int, string>  $paths
     * @param  array<int, string>  $directories
     */
    protected function cleanUp(array $paths, array $directories): void
    {
        $disk = Storage::disk('media');

        if ($paths !== []) {
            $disk->delete(array_values(array_unique($paths)));
        }

        foreach (array_unique($directories) as $directory) {
            $disk->deleteDirectory($directory);
        }
    }
}
