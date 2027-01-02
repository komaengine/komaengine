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
use App\Models\User;
use App\Support\Facades\Hook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Changes the pages of a chapter that already exists. Each change takes `$by`,
 * the person making it: whether they may is checked again with the chapter
 * locked, since it may have been sent for review or published after they opened
 * it. Null is for code that acts for nobody.
 */
class ChapterPageService
{
    public function __construct(
        protected PageUploadRules $uploadRules,
        protected ImageProcessor $images,
        protected ChapterHistory $history,
        protected Watermark $watermark,
        protected PageMarker $marker,
    ) {}

    /**
     * @param  array<int, int>  $pageIds
     * @return Collection<int, Page>
     */
    public function reorder(Chapter $chapter, array $pageIds, ?User $by = null): Collection
    {
        $pageIds = array_values(array_map('intval', $pageIds));

        $pages = DB::transaction(function () use ($chapter, $pageIds, $by) {
            $this->authorizeLocked($chapter, $by);

            $lockedPages = Page::query()
                ->where('chapter_id', $chapter->id)
                ->lockForUpdate()
                ->get();

            $existingIds = $lockedPages->pluck('id')->map(fn (int $id) => $id)->all();

            if (
                $pageIds === []
                || count($pageIds) !== count(array_unique($pageIds))
                || count($pageIds) !== count($existingIds)
                || array_diff($pageIds, $existingIds) !== []
                || array_diff($existingIds, $pageIds) !== []
            ) {
                throw new InvalidArgumentException('The page order must contain every chapter page exactly once.');
            }

            $pagesById = $lockedPages->keyBy('id');
            $temporaryOffset = ((int) $lockedPages->max('sort_order')) + count($pageIds) + 1;

            foreach ($pageIds as $index => $pageId) {
                $pagesById[$pageId]->forceFill([
                    'sort_order' => $temporaryOffset + $index,
                ])->saveQuietly();
            }

            foreach ($pageIds as $index => $pageId) {
                $pagesById[$pageId]->forceFill([
                    'sort_order' => $index + 1,
                ])->saveQuietly();
            }

            return $chapter->pages()->get();
        });

        $this->recordChange($chapter);
        $this->emitSavedHooks($chapter, $pages);

        return $pages;
    }

    public function replace(Chapter $chapter, Page $page, UploadedFile $replacement, ?User $by = null): Page
    {
        app(MediaWriteFreeze::class)->assertWritable();

        $this->assertBelongsToChapter($chapter, $page);

        Validator::make(
            ['replacement' => $replacement],
            ['replacement' => array_merge(['required'], $this->uploadRules->get())],
        )->validate();

        $processed = $this->images->processPage($replacement);
        $mark = $this->watermark->mark();
        $directory = "pages/{$chapter->series_id}/{$chapter->id}";
        $filename = 'page-'.$page->id.'-'.Str::uuid().'.'.$processed->extension;
        $disk = Storage::disk('media');
        $storedPath = $directory.'/'.$filename;
        $stored = $disk->put($storedPath, $processed->bytes);

        if (! $stored || ! $disk->exists($storedPath)) {
            $disk->delete($storedPath);

            throw new RuntimeException('The replacement page could not be stored.');
        }

        [$files] = $this->marker->newPages([[$storedPath, $processed->fileSize(), fn () => $processed->bytes]], $mark);

        try {
            [$updatedPage, $oldPaths] = DB::transaction(function () use (
                $chapter,
                $page,
                $files,
                $processed,
                $by,
            ) {
                $this->authorizeLocked($chapter, $by);

                $lockedPage = Page::query()
                    ->where('chapter_id', $chapter->id)
                    ->whereKey($page->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $oldPaths = $lockedPage->files();

                $lockedPage->forceFill([
                    'width' => $processed->width,
                    'height' => $processed->height,
                    ...($lockedPage->clean_path === null ? [] : Page::UNMARKED),
                    ...$files,
                ])->save();

                return [$lockedPage->fresh(), $oldPaths];
            });
        } catch (Throwable $e) {
            try {
                $disk->delete(array_values(array_filter([$files['image_path'], $files['clean_path'] ?? null])));
            } catch (Throwable $cleanupError) {
                report($cleanupError);
            }

            throw $e;
        }

        if ($mark !== null && ! isset($files['mark'])) {
            MarkLatePages::onceSaved([$page->id]);
        }

        $this->deleteAfterCommit($oldPaths);
        $this->recordChange($chapter);
        $this->emitSavedHooks($chapter, new Collection([$updatedPage]));

        return $updatedPage;
    }

    /**
     * @return Collection<int, Page>
     */
    public function delete(Chapter $chapter, Page $page, ?User $by = null): Collection
    {
        app(MediaWriteFreeze::class)->assertWritable();

        $this->assertBelongsToChapter($chapter, $page);

        [$deletedPage, $remainingPages] = DB::transaction(function () use ($chapter, $page, $by) {
            $this->authorizeLocked($chapter, $by);

            $lockedPages = Page::query()
                ->where('chapter_id', $chapter->id)
                ->lockForUpdate()
                ->get();

            if ($lockedPages->count() <= 1) {
                throw new InvalidArgumentException('A chapter must retain at least one page.');
            }

            $lockedPage = $lockedPages->firstWhere('id', $page->id);

            if (! $lockedPage) {
                throw new InvalidArgumentException('That page does not belong to this chapter.');
            }

            $deletedPage = $lockedPage->replicate();
            $deletedPage->id = $lockedPage->id;
            $deletedPage->exists = false;
            $lockedPage->delete();

            $remainingIds = $lockedPages
                ->reject(fn (Page $candidate) => $candidate->is($lockedPage))
                ->sortBy('sort_order')
                ->pluck('id')
                ->values()
                ->all();

            $this->normalizeLockedPages($chapter, $remainingIds);

            return [$deletedPage, $chapter->pages()->get()];
        });

        $this->deleteAfterCommit($deletedPage->files());
        $this->recordChange($chapter);
        $this->emitAction('page.deleted', $deletedPage);
        $this->emitSavedHooks($chapter, $remainingPages);

        return $remainingPages;
    }

    /**
     * @param  array<int, int>  $pageIds
     */
    protected function normalizeLockedPages(Chapter $chapter, array $pageIds): void
    {
        $pages = Page::query()
            ->where('chapter_id', $chapter->id)
            ->whereIn('id', $pageIds)
            ->get()
            ->keyBy('id');

        $temporaryOffset = ((int) $pages->max('sort_order')) + count($pageIds) + 1;

        foreach ($pageIds as $index => $pageId) {
            $pages[$pageId]->forceFill([
                'sort_order' => $temporaryOffset + $index,
            ])->saveQuietly();
        }

        foreach ($pageIds as $index => $pageId) {
            $pages[$pageId]->forceFill([
                'sort_order' => $index + 1,
            ])->saveQuietly();
        }
    }

    /** A submission or an approval takes the same row, so neither can slip in before the commit. */
    protected function authorizeLocked(Chapter $chapter, ?User $by): void
    {
        if ($by !== null) {
            Gate::forUser($by)->authorize(
                'change',
                Chapter::query()->whereKey($chapter->getKey())->lockForUpdate()->firstOrFail(),
            );
        }
    }

    protected function assertBelongsToChapter(Chapter $chapter, Page $page): void
    {
        if ((int) $page->chapter_id !== (int) $chapter->id) {
            throw new InvalidArgumentException('That page does not belong to this chapter.');
        }
    }

    /** The change is already saved, so a failure here is reported, not thrown. */
    protected function recordChange(Chapter $chapter): void
    {
        try {
            $this->history->record($chapter, ChapterHistoryEntry::PAGES_CHANGED, Auth::user());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param  list<string>  $paths */
    protected function deleteAfterCommit(array $paths): void
    {
        foreach ($paths as $path) {
            try {
                if (! Storage::disk('media')->delete($path)) {
                    report(new RuntimeException("The old page file could not be removed: {$path}"));
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * @param  Collection<int, Page>  $pages
     */
    protected function emitSavedHooks(Chapter $chapter, Collection $pages): void
    {
        foreach ($pages as $page) {
            $this->emitAction('page.saved', $page);
        }

        $this->emitAction('chapter.saved', $chapter->fresh());
    }

    protected function emitAction(string $hook, mixed $payload): void
    {
        try {
            Hook::doAction($hook, $payload);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
