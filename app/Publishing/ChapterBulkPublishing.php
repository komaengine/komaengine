<?php

namespace App\Publishing;

use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Models\Series;
use App\Support\Facades\Hook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ChapterBulkPublishing
{
    public function __construct(private readonly ChapterHistory $history) {}

    /**
     * Publish the selected chapters now. A scheduled chapter is published
     * immediately; an already published one keeps its date. For a chapter that
     * waits for review, this is the approval.
     *
     * @param  list<int>  $chapterIds
     * @return int the number of chapters that changed
     */
    public function publish(Series $series, array $chapterIds): int
    {
        $published = new Collection;
        $approved = new Collection;
        $editor = Auth::user();

        $changed = DB::transaction(function () use ($series, $chapterIds, $published, $approved, $editor): Collection {
            $changed = new Collection;

            foreach ($this->lockedChapters($series, $chapterIds) as $chapter) {
                if ($chapter->isPublished()) {
                    continue;
                }

                if ($editor && $chapter->review_state === Chapter::REVIEW_SUBMITTED) {
                    $this->history->record($chapter, ChapterHistoryEntry::APPROVED, $editor);
                    $approved->push($chapter);
                }

                $chapter->forceFill([
                    'status' => Chapter::STATUS_PUBLISHED,
                    'published_at' => now(),
                    ...Chapter::NOT_IN_REVIEW,
                ])->saveQuietly();
                $this->history->record($chapter, ChapterHistoryEntry::PUBLISHED, $editor);
                $changed->push($chapter);
                $published->push($chapter);
            }

            return $changed;
        });

        // Hooks run after commit, as the moderation actions do, so a plugin
        // never sees a state that was rolled back. The chapters are out by now,
        // so one that fails must not keep the rest, or the uploaders, from hearing.
        foreach ($changed as $chapter) {
            Hook::doActionSafely('chapter.saved', $chapter);
        }

        foreach ($published as $chapter) {
            Hook::doActionSafely('chapter.published', $chapter);
        }

        foreach ($approved as $chapter) {
            Hook::doActionSafely('chapter.reviewed', $chapter, ChapterReview::APPROVED, $editor);
        }

        return $changed->count();
    }

    /**
     * Return the selected chapters to draft, cancelling any schedule.
     *
     * @param  list<int>  $chapterIds
     * @return int the number of chapters that changed
     */
    public function unpublish(Series $series, array $chapterIds): int
    {
        $changed = DB::transaction(function () use ($series, $chapterIds): Collection {
            $changed = new Collection;

            foreach ($this->lockedChapters($series, $chapterIds) as $chapter) {
                if ($chapter->status === Chapter::STATUS_DRAFT && $chapter->published_at === null) {
                    continue;
                }

                $chapter->forceFill([
                    'status' => Chapter::STATUS_DRAFT,
                    'published_at' => null,
                    ...Chapter::NOT_IN_REVIEW,
                ])->saveQuietly();
                $this->history->record($chapter, ChapterHistoryEntry::UNPUBLISHED, Auth::user());
                $changed->push($chapter);
            }

            return $changed;
        });

        foreach ($changed as $chapter) {
            Hook::doActionSafely('chapter.saved', $chapter);
        }

        return $changed->count();
    }

    /**
     * @param  list<int>  $chapterIds
     * @return Collection<int, Chapter>
     */
    protected function lockedChapters(Series $series, array $chapterIds): Collection
    {
        $chapterIds = array_values(array_unique(array_map('intval', $chapterIds)));
        $chapters = Chapter::query()
            ->where('series_id', $series->getKey())
            ->whereIn('id', $chapterIds)
            ->lockForUpdate()
            ->get();

        if ($chapters->count() !== count($chapterIds)) {
            throw ValidationException::withMessages([
                'selectedChapters' => 'One or more selected chapters no longer belong to this series. Reload and try again.',
            ]);
        }

        return $chapters;
    }
}
