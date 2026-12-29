<?php

namespace App\Http\Controllers;

use App\Community\CommentReportService;
use App\Community\CommentsPage;
use App\Http\Requests\StoreCommentReportRequest;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterAccess;
use Illuminate\Http\RedirectResponse;

class CommentReportController extends Controller
{
    public function __construct(protected ChapterAccess $access) {}

    public function store(
        StoreCommentReportRequest $request,
        Series $series,
        Comment $comment,
        CommentReportService $reports,
    ): RedirectResponse {
        $chapter = $this->chapterForSeries($series, $comment, $request->user());

        $reports->report(
            $request->user(),
            $comment,
            $request->validated('report_reason'),
            $request->validated('report_details'),
        );

        return $this->redirectTo($series, $chapter, $comment, CommentsPage::from($request))
            ->with('comment_status', 'Thank you. The moderation team will review this report.');
    }

    protected function chapterForSeries(Series $series, Comment $comment, ?User $viewer): ?Chapter
    {
        $commentable = $comment->commentable;

        if ($commentable instanceof Series && $commentable->is($series)) {
            return null;
        }

        if ($commentable instanceof Chapter
            && (int) $commentable->series_id === (int) $series->getKey()
            && $this->access->decide($commentable, $viewer, ChapterAccess::COMMENT)->allowed()) {
            return $commentable;
        }

        abort(404);
    }

    /** @param  array<string, int>  $page */
    protected function redirectTo(Series $series, ?Chapter $chapter, Comment $comment, array $page): RedirectResponse
    {
        $url = $chapter === null
            ? route('series.show', [$series, ...$page])
            : route('reader', [$series, $chapter->displayNumber(), ...$page]);

        return redirect()->to($url.'#comment-'.$comment->getKey());
    }
}
