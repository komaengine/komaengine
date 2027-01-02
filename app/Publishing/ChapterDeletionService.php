<?php

namespace App\Publishing;

use App\Media\Migration\MediaWriteFreeze;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Series;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class ChapterDeletionService
{
    /**
     * Delete one chapter with its pages and comments, then remove its media.
     *
     * Returns false only when the database deletion committed but one or more
     * media files could not be removed.
     *
     * @param  User|null  $by  see deleteMany()
     */
    public function delete(Chapter $chapter, ?User $by = null): bool
    {
        return $this->deleteMany($chapter->series, [$chapter->getKey()], $by) !== false;
    }

    /**
     * Delete several chapters of one series in a single transaction.
     *
     * @param  list<int>  $chapterIds
     * @param  User|null  $by  checked against each chapter once it is locked, in case it was
     *                         sent for review or published meanwhile; null checks nobody
     * @return int|false the number of chapters deleted, or false when they were
     *                   deleted but some media files could not be removed
     *
     * @throws ValidationException when an id does not belong to the series
     * @throws AuthorizationException when `$by` may not delete one of them
     */
    public function deleteMany(Series $series, array $chapterIds, ?User $by = null): int|false
    {
        app(MediaWriteFreeze::class)->assertWritable();

        $chapterIds = array_values(array_unique(array_map('intval', $chapterIds)));

        [$count, $mediaPaths] = DB::transaction(function () use ($series, $chapterIds, $by): array {
            $chapters = Chapter::query()
                ->where('series_id', $series->getKey())
                ->whereIn('id', $chapterIds)
                ->lockForUpdate()
                // Locked too, or a page marked meanwhile would leave a file behind.
                ->with(['pages' => fn (HasMany $pages) => $pages->lockForUpdate()])
                ->get();

            if ($chapters->count() !== count($chapterIds)) {
                throw ValidationException::withMessages([
                    'selectedChapters' => 'One or more selected chapters no longer belong to this series. Reload and try again.',
                ]);
            }

            if ($by !== null) {
                $chapters->each(fn (Chapter $chapter) => Gate::forUser($by)->authorize('delete', $chapter));
            }

            $mediaPaths = $chapters
                ->flatMap(fn (Chapter $chapter) => $chapter->pages->flatMap->files())
                ->unique()
                ->values()
                ->all();

            // Comments are polymorphic with no foreign key, so they would
            // otherwise outlive the chapter.
            Comment::withTrashed()
                ->where('commentable_type', Chapter::class)
                ->whereIn('commentable_id', $chapterIds)
                ->forceDelete();

            foreach ($chapters as $chapter) {
                $chapter->delete();
            }

            return [$chapters->count(), $mediaPaths];
        });

        if ($mediaPaths === []) {
            return $count;
        }

        try {
            if (Storage::disk('media')->delete($mediaPaths)) {
                return $count;
            }

            report(new RuntimeException('One or more deleted-chapter media files could not be removed.'));
        } catch (Throwable $exception) {
            report($exception);
        }

        return false;
    }
}
