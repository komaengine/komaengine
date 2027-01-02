<?php

namespace App\Livewire\Admin;

use App\Media\Migration\MediaWritesFrozen;
use App\Models\Chapter;
use App\Publishing\ChapterDeletionService;
use App\Publishing\ChapterReview;
use App\Support\Koma;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithPagination;

/** The chapters the signed-in person uploaded, and nobody else's. */
#[Layout('components.layouts.admin')]
class MyUploads extends Component
{
    use WithPagination;

    protected const PER_PAGE = 25;

    public string $notice = '';

    public bool $noticeIsError = false;

    /** Publish a draft now, where nobody has to approve it first. */
    public function publish(int $chapterId, ChapterReview $review): void
    {
        if (! $chapter = $this->ownUpload($chapterId)) {
            return;
        }

        try {
            $review->publishDraft($chapter, Auth::user());
        } catch (ValidationException $e) {
            $this->notify($e->validator->errors()->first(), true);

            return;
        }

        $this->notify($chapter->label().' was published.');
    }

    /** Send a draft to an editor, or one they returned back to them. */
    public function submitForReview(int $chapterId, ChapterReview $review): void
    {
        if (! $chapter = $this->ownUpload($chapterId)) {
            return;
        }

        if (! $review->maySubmit($chapter, Auth::user())) {
            $this->notify($chapter->label().' cannot be sent for review now.', true);

            return;
        }

        // Returned or withdrawn, it still wants the time its uploader first asked for.
        $publishAt = $chapter->review_publish_at?->isFuture() ? $chapter->review_publish_at : null;

        try {
            $review->submit($chapter, Auth::user(), $publishAt);
        } catch (ValidationException $e) {
            $this->notify($e->validator->errors()->first(), true);

            return;
        }

        $this->notify($chapter->label().' was sent for review'
            .($publishAt ? ', to be published on '.Koma::formatDateTime($publishAt) : '').'.');
    }

    public function withdraw(int $chapterId, ChapterReview $review): void
    {
        if (! $chapter = $this->ownUpload($chapterId)) {
            return;
        }

        try {
            $review->withdraw($chapter, Auth::user());
        } catch (ValidationException $e) {
            $this->notify($e->validator->errors()->first(), true);

            return;
        }

        $this->notify($chapter->label().' is a draft again. Submit it when it is ready.');
    }

    /** Drafts only, for editors too: they delete the rest from the series editor. */
    public function deleteDraft(int $chapterId, ChapterDeletionService $deletion): void
    {
        if (! $chapter = $this->ownUpload($chapterId)) {
            return;
        }

        try {
            if (! $chapter->isDraftOf(Auth::user())) {
                throw new AuthorizationException;
            }

            $cleanedUp = $deletion->delete($chapter, Auth::user());
        } catch (AuthorizationException) {
            $this->notify($chapter->label().' was not deleted, because it is no longer yours to delete.', true);

            return;
        } catch (MediaWritesFrozen $e) {
            $this->notify($e->getMessage(), true);

            return;
        }

        $this->notify($cleanedUp
            ? $chapter->label().' was deleted.'
            : $chapter->label().' was deleted, but some page files could not be removed. Ask an administrator to check the application log.', ! $cleanedUp);

        if ($this->getPage() > 1 && Auth::user()->uploadedChapters()->count() <= ($this->getPage() - 1) * self::PER_PAGE) {
            $this->previousPage();
        }
    }

    public function render(ChapterReview $review)
    {
        return view('livewire.admin.my-uploads', [
            'review' => $review,
            'chapters' => Auth::user()->uploadedChapters()
                ->with('series', 'lastReturn', 'lastRelease')
                ->withCount('pages')
                ->latest('id')
                ->paginate(self::PER_PAGE),
        ]);
    }

    protected function ownUpload(int $chapterId): ?Chapter
    {
        Gate::authorize('upload_chapters');
        $chapter = Auth::user()->uploadedChapters()->find($chapterId);

        if (! $chapter) {
            $this->notify('That chapter is no longer in your uploads.', true);
        }

        return $chapter;
    }

    protected function notify(string $message, bool $error = false): void
    {
        $this->notice = $message;
        $this->noticeIsError = $error;
    }
}
