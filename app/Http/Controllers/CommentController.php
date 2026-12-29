<?php

namespace App\Http\Controllers;

use App\Community\CommentService;
use App\Community\CommentsPage;
use App\Http\Requests\StoreCommentRequest;
use App\Http\Requests\UpdateCommentRequest;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CommentController extends Controller
{
    public function __construct(protected ChapterAccess $access) {}

    public function storeSeries(StoreCommentRequest $request, Series $series, CommentService $comments): RedirectResponse
    {
        $comment = $comments->create(
            $request->user(),
            $series,
            $request->validated('body'),
            $request->isSuspicious(),
        );

        return $this->redirectTo($series)->with('comment_status', $this->postedMessage($comment));
    }

    public function storeChapter(
        StoreCommentRequest $request,
        Series $series,
        Chapter $chapter,
        CommentService $comments,
    ): RedirectResponse {
        $this->ensureChapterAccess($series, $chapter, $request->user());
        $comment = $comments->create(
            $request->user(),
            $chapter,
            $request->validated('body'),
            $request->isSuspicious(),
        );

        return $this->redirectTo($series, $chapter)->with('comment_status', $this->postedMessage($comment));
    }

    public function update(
        UpdateCommentRequest $request,
        Series $series,
        Comment $comment,
        CommentService $comments,
    ): RedirectResponse {
        $chapter = $this->chapterForSeries($series, $comment, $request->user());
        $comments->update($request->user(), $comment, $request->validated('body'));

        return $this->redirectTo($series, $chapter, CommentsPage::from($request))->with('comment_status', 'Your comment was updated.');
    }

    public function destroy(Request $request, Series $series, Comment $comment, CommentService $comments): RedirectResponse
    {
        $chapter = $this->chapterForSeries($series, $comment, $request->user());
        $comments->delete($request->user(), $comment);

        return $this->redirectTo($series, $chapter, CommentsPage::from($request))->with('comment_status', 'The comment was deleted.');
    }

    protected function chapterForSeries(Series $series, Comment $comment, ?User $viewer): ?Chapter
    {
        $commentable = $comment->commentable;

        if ($commentable instanceof Series && $commentable->is($series)) {
            return null;
        }

        if ($commentable instanceof Chapter && (int) $commentable->series_id === (int) $series->getKey()) {
            $this->ensureChapterAccess($series, $commentable, $viewer);

            return $commentable;
        }

        abort(404);
    }

    /** A chapter outside the series, or one ChapterAccess denies, is a 404 as an unpublished chapter always was. */
    protected function ensureChapterAccess(Series $series, Chapter $chapter, ?User $viewer): void
    {
        abort_unless(
            (int) $chapter->series_id === (int) $series->getKey()
                && $this->access->decide($chapter, $viewer, ChapterAccess::COMMENT)->allowed(),
            404,
        );
    }

    /** A comment the spam check held is not announced as held: a bot would learn from it. */
    protected function postedMessage(Comment $comment): string
    {
        return $comment->status === Comment::STATUS_PENDING && (bool) config('koma.comments.hold_for_moderation')
            ? 'Thank you. A moderator will review your comment before others can see it.'
            : 'Your comment was posted.';
    }

    /** @param  array<string, int>  $page */
    protected function redirectTo(Series $series, ?Chapter $chapter = null, array $page = []): RedirectResponse
    {
        $url = $chapter === null
            ? route('series.show', [$series, ...$page])
            : route('reader', [$series, $chapter->displayNumber(), ...$page]);

        return redirect()->to($url.'#comments');
    }
}
