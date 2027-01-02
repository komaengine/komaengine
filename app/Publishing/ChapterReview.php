<?php

namespace App\Publishing;

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Models\User;
use App\Support\Facades\Hook;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Every rule for chapters that wait for an editor. A chapter in review keeps
 * the status `draft`, so nothing else publishes or shows it.
 */
class ChapterReview
{
    public const SETTING = 'review_before_publish';

    public const APPROVED = 'approved';

    public const RETURNED = 'returned';

    public const MAX_NOTE = 1000;

    public function __construct(
        protected Settings $settings,
        protected ChapterHistory $history,
    ) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get(self::SETTING, false);
    }

    /** Whether this person's chapters go out without an editor. */
    public function mayPublish(User $user): bool
    {
        return ! $this->enabled() || $user->can('edit_series');
    }

    /**
     * Whether this person may publish a draft of their own without an editor.
     * Not one that an editor ever returned or took back, which would undo that.
     */
    public function mayPublishDraft(Chapter $chapter, User $user): bool
    {
        return $chapter->isDraftOf($user)
            && $chapter->review_state === null
            && $this->mayPublish($user)
            && ($user->can('edit_series') || (! $chapter->wasReleased() && $chapter->lastReturn === null));
    }

    /**
     * Whether to offer this person to send their draft to an editor: when
     * they need one to publish it, or when an editor sent it back.
     */
    public function maySubmit(Chapter $chapter, User $user): bool
    {
        return $chapter->isDraftOf($user)
            && ($chapter->review_state === Chapter::REVIEW_RETURNED
                || ($chapter->review_state === null && ! $this->mayPublishDraft($chapter, $user)));
    }

    public function waitingCount(): int
    {
        return Chapter::query()->where('review_state', Chapter::REVIEW_SUBMITTED)->count();
    }

    /**
     * How many chapters wait for this person to decide, or null when they have
     * no queue to look at: they cannot decide, or review is off and nothing waits.
     */
    public function queueCount(?User $user): ?int
    {
        if (! $user?->can('edit_series')) {
            return null;
        }

        $waiting = $this->waitingCount();

        return $waiting > 0 || $this->enabled() ? $waiting : null;
    }

    /** @param  CarbonInterface|null  $publishAt  when the uploader would like it published */
    public function submit(Chapter $chapter, User $by, ?CarbonInterface $publishAt = null): Chapter
    {
        return $this->change($chapter, function (Chapter $chapter) use ($by, $publishAt): void {
            $this->authorizeUploader($chapter, $by);

            if ($chapter->review_state === Chapter::REVIEW_SUBMITTED) {
                $this->refuse('This chapter is already waiting for review.');
            }
            if ($chapter->status !== Chapter::STATUS_DRAFT) {
                $this->refuse('Only a draft can be sent for review.');
            }

            $chapter->forceFill([
                'review_state' => Chapter::REVIEW_SUBMITTED,
                'review_submitted_at' => now(),
                // Stored as the site's own clock time, as in Chapter::scheduleFor().
                'review_publish_at' => $publishAt ? CarbonImmutable::instance($publishAt)->setTimezone(config('app.timezone')) : null,
            ])->saveQuietly();
            $this->history->record($chapter, ChapterHistoryEntry::SUBMITTED, $by);

            $this->emitAction('chapter.saved', $chapter);
            $this->emitAction('chapter.submitted', $chapter);
        });
    }

    /**
     * Take it back before an editor decides, as a plain draft. It keeps the
     * time asked for, so sending it again does not turn Friday into now.
     */
    public function withdraw(Chapter $chapter, User $by): Chapter
    {
        return $this->change($chapter, function (Chapter $chapter) use ($by): void {
            $this->authorizeUploader($chapter, $by);
            $this->requireSubmitted($chapter);

            $chapter->forceFill(['review_state' => null, 'review_submitted_at' => null])->saveQuietly();
            $this->history->record($chapter, ChapterHistoryEntry::WITHDRAWN, $by);

            $this->emitAction('chapter.saved', $chapter);
        });
    }

    /** Publish a draft now, for an uploader who needs no editor. */
    public function publishDraft(Chapter $chapter, User $by): Chapter
    {
        return $this->change($chapter, function (Chapter $chapter) use ($by): void {
            if (! $this->mayPublishDraft($chapter, $by)) {
                $this->refuse('You cannot publish this chapter now. Reload the page to see what changed.');
            }

            $this->release($chapter, $by, null);
        });
    }

    /**
     * Approve and publish. The decision, the publication, and their history are
     * saved together or not at all; plugins hear of it afterwards.
     *
     * @param  CarbonInterface|null  $publishAt  null, or a time that has passed, publishes now
     */
    public function approve(Chapter $chapter, User $editor, ?CarbonInterface $publishAt): Chapter
    {
        Gate::forUser($editor)->authorize('edit_series');
        // Stored as the site's own clock time, as in Chapter::scheduleFor().
        $publishAt = $publishAt?->greaterThan(now())
            ? CarbonImmutable::instance($publishAt)->setTimezone(config('app.timezone'))
            : null;

        return $this->change($chapter, function (Chapter $chapter) use ($editor, $publishAt): void {
            $this->requireSubmitted($chapter);
            $this->history->record($chapter, ChapterHistoryEntry::APPROVED, $editor);
            $this->release($chapter, $editor, $publishAt);
            $this->emitAction('chapter.reviewed', $chapter, self::APPROVED, $editor);
        });
    }

    /** Publish or schedule in the series editor, which approves a chapter that waits. */
    public function publishOrApprove(Chapter $chapter, User $editor, ?CarbonInterface $publishAt = null): Chapter
    {
        if ($chapter->review_state === Chapter::REVIEW_SUBMITTED) {
            return $this->approve($chapter, $editor, $publishAt);
        }

        $publishAt === null ? $chapter->publish() : $chapter->scheduleFor($publishAt);

        return $chapter;
    }

    /** Approve and leave it unpublished, for an editor to publish later. */
    public function approveAsDraft(Chapter $chapter, User $editor): Chapter
    {
        Gate::forUser($editor)->authorize('edit_series');

        return $this->change($chapter, function (Chapter $chapter) use ($editor): void {
            $this->requireSubmitted($chapter);

            $chapter->forceFill(Chapter::NOT_IN_REVIEW)->saveQuietly();
            $this->history->record($chapter, ChapterHistoryEntry::APPROVED, $editor);

            $this->emitAction('chapter.saved', $chapter);
            $this->emitAction('chapter.reviewed', $chapter, self::APPROVED, $editor);
        });
    }

    /** Send it back to its uploader, saying what to fix. */
    public function returnWithNote(Chapter $chapter, User $editor, string $note): Chapter
    {
        Gate::forUser($editor)->authorize('edit_series');
        $note = trim($note);

        if ($note === '') {
            $this->refuse('Say what needs fixing before you return a chapter.', 'note');
        }
        if (mb_strlen($note) > self::MAX_NOTE) {
            $this->refuse('Keep the note under '.self::MAX_NOTE.' characters.', 'note');
        }

        return $this->change($chapter, function (Chapter $chapter) use ($editor, $note): void {
            $this->requireSubmitted($chapter);

            $chapter->forceFill(['review_state' => Chapter::REVIEW_RETURNED])->saveQuietly();
            $this->history->record($chapter, ChapterHistoryEntry::RETURNED, $editor, $note);

            $this->emitAction('chapter.saved', $chapter);
            $this->emitAction('chapter.reviewed', $chapter, self::RETURNED, $editor);
        });
    }

    /** Publish or schedule the locked row. Plugins hear of it once it is saved. */
    protected function release(Chapter $chapter, User $by, ?CarbonInterface $publishAt): void
    {
        $chapter->forceFill([
            'status' => $publishAt ? Chapter::STATUS_SCHEDULED : Chapter::STATUS_PUBLISHED,
            'published_at' => $publishAt ?? now(),
            ...Chapter::NOT_IN_REVIEW,
        ])->saveQuietly();
        $this->history->record($chapter, $publishAt ? ChapterHistoryEntry::SCHEDULED : ChapterHistoryEntry::PUBLISHED, $by);

        $this->emitAction('chapter.saved', $chapter);
        $this->emitAction($publishAt ? 'chapter.scheduled' : 'chapter.published', $chapter);
    }

    /** @param  Closure(Chapter): void  $change  given the row as it is now, locked */
    protected function change(Chapter $chapter, Closure $change): Chapter
    {
        return DB::transaction(function () use ($chapter, $change): Chapter {
            $current = Chapter::query()->whereKey($chapter->getKey())->lockForUpdate()->first();

            if (! $current) {
                $this->refuse('This chapter no longer exists.');
            }

            $change($current);

            return $current;
        });
    }

    protected function authorizeUploader(Chapter $chapter, User $by): void
    {
        if (! $chapter->isUploadOf($by) && ! $by->can('edit_series')) {
            throw new AuthorizationException;
        }
    }

    protected function requireSubmitted(Chapter $chapter): void
    {
        if ($chapter->review_state !== Chapter::REVIEW_SUBMITTED) {
            $this->refuse('This chapter is no longer waiting for review. Someone may have just handled it.');
        }
    }

    protected function refuse(string $message, string $key = 'review'): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }

    /**
     * Runs once the outermost transaction commits. An upload submits inside
     * its own, and an exception there would delete the pages it just saved.
     */
    protected function emitAction(string $hook, mixed ...$payload): void
    {
        DB::afterCommit(fn () => Hook::doActionSafely($hook, ...$payload));
    }
}
