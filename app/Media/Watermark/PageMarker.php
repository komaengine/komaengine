<?php

namespace App\Media\Watermark;

use App\Media\ImageProcessingException;
use App\Media\Migration\MediaWriteFreeze;
use App\Media\Migration\MediaWritesFrozen;
use App\Models\Page;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Keeps a marked copy of a page beside its original. The original is never
 * changed, moved, or deleted here: the copy goes into a `marked` folder next to
 * it, under a new name each time, and the page's row says which file is which.
 *
 *     image_path   what readers get: the marked copy, or the original
 *     clean_path   the original, only while image_path is a marked copy
 *     mark         Mark::fingerprint() of that copy
 */
final class PageMarker
{
    /** The only folder this class writes to or deletes from. */
    public const FOLDER = 'marked';

    public function __construct(
        private readonly PageStamper $stamper,
        private readonly MediaWriteFreeze $freeze,
        private readonly MarkingTime $time,
    ) {}

    /**
     * The file columns of new pages whose originals are stored, with a marked
     * copy of each while there is time. This never throws: a page that cannot be
     * marked is kept without a mark.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, array{string, int, Closure(): string}>  $originals  path, size, and the bytes when they are needed
     * @param  float  $until  when to stop, as microtime(true) counts; a web request may have to stop sooner
     * @param  null|Closure(int): void  $progress  gets the number of the page it is on
     * @return array<TKey, array{image_path: string, file_size: int, clean_path?: string, clean_size?: int, mark?: string}>
     */
    public function newPages(array $originals, ?Mark $mark, float $until = INF, ?Closure $progress = null): array
    {
        $files = [];
        $late = 0;
        $until = $mark === null ? $until : min($until, $this->time->deadline());

        foreach ($originals as $key => [$original, $size, $bytes]) {
            $files[$key] = ['image_path' => $original, 'file_size' => $size];

            if ($mark === null || microtime(true) > $until) {
                $late++;

                continue;
            }

            try {
                $files[$key] = $this->marked($original, $size, $bytes(), $mark);
            } catch (ImageProcessingException|MediaWritesFrozen $exception) {
                $this->log('A new page was kept without the watermark.', ['page' => $original, 'reason' => $exception->getMessage()]);
            } catch (Throwable $exception) {
                $this->report($exception);
            }

            $progress === null ?: $progress(count($files));
        }

        if ($mark !== null && $late > 0) {
            $this->log('New pages were kept without the watermark, because adding it took too long.', ['pages' => $late]);
        }

        return $files;
    }

    /**
     * Put this mark on a page, in place of any other.
     *
     * @param  null|Closure(string): void  $old  gets the marked copy that the page no longer shows, to delete() it
     *                                           once nobody is reading it; it is deleted at once when left out
     *
     * @throws MediaWritesFrozen
     */
    public function apply(Page $page, Mark $mark, ?Closure $old = null): MarkResult
    {
        $this->freeze->assertWritable();

        if (! $seen = Page::query()->find($page->getKey())) {
            return new MarkResult(MarkOutcome::Superseded);
        }
        if ($seen->mark === $mark->fingerprint()) {
            return new MarkResult(MarkOutcome::Unchanged);
        }

        $original = (string) $seen->originalPath();

        if (! $this->disk()->exists($original)) {
            return new MarkResult(MarkOutcome::Skipped, 'The page\'s image is missing.');
        }

        $bytes = $this->disk()->get($original)
            ?? throw new RuntimeException("The page image could not be read: {$original}");

        try {
            $columns = $this->marked($original, $seen->clean_size ?? strlen($bytes), $bytes, $mark);
        } catch (ImageProcessingException $exception) {
            return new MarkResult(MarkOutcome::Skipped, $exception->getMessage());
        }

        return new MarkResult($this->swap($seen, $columns, $old) ? MarkOutcome::Marked : MarkOutcome::Superseded);
    }

    /**
     * Show a page's original again.
     *
     * @param  null|Closure(string): void  $old  as apply() has it
     *
     * @throws MediaWritesFrozen
     */
    public function remove(Page $page, ?Closure $old = null): MarkResult
    {
        $this->freeze->assertWritable();

        if (! $seen = Page::query()->find($page->getKey())) {
            return new MarkResult(MarkOutcome::Superseded);
        }
        if ($seen->clean_path === null) {
            return new MarkResult(MarkOutcome::Unchanged);
        }
        if (! $this->disk()->exists($seen->clean_path)) {
            return new MarkResult(MarkOutcome::Skipped, 'The page\'s original image is missing, so the marked one stays.');
        }

        return new MarkResult($this->swap($seen, [
            'image_path' => $seen->clean_path, 'file_size' => $seen->clean_size, ...Page::UNMARKED,
        ], $old) ? MarkOutcome::Removed : MarkOutcome::Superseded);
    }

    /**
     * Write the marked copy, and return the columns that say so.
     *
     * @return array{image_path: string, file_size: int, clean_path: string, clean_size: int, mark: string}
     */
    private function marked(string $original, int $size, string $bytes, Mark $mark): array
    {
        $stamped = $this->stamper->stamp($bytes, $mark);
        $folder = dirname($original);
        $path = ($folder === '.' ? '' : $folder.'/').self::FOLDER.'/'
            .pathinfo($original, PATHINFO_FILENAME).'-'.Str::lower(Str::random(12)).'.'.$stamped->extension;

        // Drawing takes a moment, in which a move to other storage may have begun.
        $this->freeze->assertWritable();

        try {
            if (! $this->disk()->put($path, $stamped->bytes) || ! $this->disk()->exists($path)) {
                throw new RuntimeException("The marked page could not be stored: {$path}");
            }
        } catch (Throwable $exception) {
            $this->delete($path);

            throw $exception;
        }

        return [
            'image_path' => $path,
            'file_size' => $stamped->fileSize(),
            'clean_path' => $original,
            'clean_size' => $size,
            'mark' => $mark->fingerprint(),
        ];
    }

    /**
     * Point the row at its new file, unless the page changed since it was read;
     * then delete the marked copy that nothing points at any more.
     *
     * @param  array<string, string|int|null>  $columns
     * @param  null|Closure(string): void  $discard
     */
    private function swap(Page $seen, array $columns, ?Closure $discard): bool
    {
        $discard ??= $this->delete(...);
        $written = $columns['clean_path'] === null ? null : $columns['image_path'];
        $saved = false;

        try {
            $swapped = DB::transaction(function () use ($seen, $columns, $discard, &$saved): bool {
                $row = Page::query()->whereKey($seen->getKey())->lockForUpdate()->first();

                if (! $row || $row->image_path !== $seen->image_path || $row->clean_path !== $seen->clean_path) {
                    return false;
                }

                $old = $row->clean_path === null ? null : $row->image_path;

                // Its new date gives the page a CDN address never used before,
                // also when it shows its original again (MediaUrls).
                $row->forceFill($columns)->saveQuietly();
                $saved = true;

                // An outer transaction may still be rolled back, and the row with it.
                DB::afterCommit(fn () => $old === null || $old === $columns['clean_path'] ? null : $discard($old));

                return true;
            });
        } catch (Throwable $exception) {
            // After a failure at COMMIT the row may point at the new file, and
            // a file too many is better than a page without one.
            if ($written !== null && ! $saved) {
                $this->delete($written);
            }

            throw $exception;
        }

        if (! $swapped && $written !== null) {
            $this->delete($written);
        }

        return $swapped;
    }

    /** A marked copy only. A file that stays behind is reported; the page is fine without that. */
    public function delete(string $path): void
    {
        try {
            if (basename(dirname($path)) !== self::FOLDER) {
                throw new LogicException("Only marked copies may be deleted here, not {$path}");
            }
            if ($this->disk()->exists($path) && ! $this->disk()->delete($path)) {
                throw new RuntimeException("The old marked page could not be removed: {$path}");
            }
        } catch (Throwable $exception) {
            $this->report($exception);
        }
    }

    /**
     * A log that cannot be written, as on a full disk, must not cost an upload.
     *
     * @param  array<string, string|int>  $context
     */
    private function log(string $message, array $context): void
    {
        rescue(fn () => Log::warning($message, $context), report: false);
    }

    private function report(Throwable $exception): void
    {
        rescue(fn () => report($exception), report: false);
    }

    private function disk(): Filesystem
    {
        return Storage::disk('media');
    }
}
