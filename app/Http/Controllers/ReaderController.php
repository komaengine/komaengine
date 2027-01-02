<?php

namespace App\Http\Controllers;

use App\Engine\Analytics\CommunityAnalyticsDispatcher;
use App\Engine\Monetization\CommunitySlotRenderer;
use App\Models\Chapter;
use App\Models\Series;
use App\Publishing\ChapterAccess;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Response;

class ReaderController extends Controller
{
    public function show(Series $series, string $number, CommunityAnalyticsDispatcher $analytics, ChapterAccess $access)
    {
        $chapter = $series->chapters()
            ->published()
            ->where('number', $number)
            ->firstOrFail();

        // Decide before the view is counted or reaches the theme: every theme
        // ships all page URLs at once, so a denied chapter must not render.
        $decision = $access->decide($chapter, request()->user(), ChapterAccess::READER);
        if ($decision->deniedByCore()) {
            throw (new ModelNotFoundException)->setModel(Chapter::class);
        }

        $prev = $series->chapters()->published()
            ->where('number', '<', $chapter->number)
            ->orderByDesc('number')
            ->first();

        $next = $series->chapters()->published()
            ->where('number', '>', $chapter->number)
            ->orderBy('number')
            ->first();

        if ($decision->denied()) {
            return $this->locked($series, $chapter, $prev, $next, $decision);
        }

        $chapter->load('pages');

        // Best-effort view counters (no need to block the response on failure).
        $chapter->incrementQuietly('views');
        $series->incrementQuietly('views');

        Hook::doAction('reader.view', $chapter);

        if ($series->is_public) {
            $analytics->recordReaderView($series, $chapter, request()->user() !== null);
        }

        $readerMode = $series->readerModeFor(request()->user());

        $comments = $chapter->comments()
            ->withTrashed()
            ->visibleTo(request()->user())
            ->when(request()->user(), fn ($query, $viewer) => $query->withExists([
                'reports as viewer_has_reported' => fn ($reports) => $reports->where('user_id', $viewer->getKey()),
            ]))
            ->with('user')
            ->latest('created_at')
            ->latest('id')
            ->paginate((int) config('koma.comments.per_page', 20), ['*'], 'comments_page')
            ->withQueryString()
            ->fragment('comments');

        return view('theme::reader', compact('series', 'chapter', 'prev', 'next', 'readerMode', 'comments'));
    }

    /**
     * The theme's locked-chapter page for a plugin denial: titles and
     * neighbouring chapters, never pages. HTTP 403 and noindex, and nothing is
     * counted as a read.
     */
    protected function locked(Series $series, Chapter $chapter, ?Chapter $prev, ?Chapter $next, ChapterAccessDecision $decision): Response
    {
        request()->attributes->set(CommunitySlotRenderer::LOCKED, true);

        // The template gets no pages even if it asks for them.
        $chapter->setRelation('pages', $chapter->newCollection());

        $signIn = $decision->reason() === ChapterAccessDecision::SIGN_IN_REQUIRED && request()->user() === null;
        if ($signIn) {
            // Login sends the reader back here through redirect()->intended().
            session()->put('url.intended', request()->fullUrl());
        }

        return response()
            ->view('theme::chapter-locked', [
                'series' => $series,
                'chapter' => $chapter,
                'prev' => $prev,
                'next' => $next,
                'decision' => $decision,
                'message' => $this->lockedMessage($decision, $signIn),
                'signInUrl' => $signIn ? route('login') : null,
            ], 403)
            ->header('X-Robots-Tag', 'noindex');
    }

    /** The denying plugin's own message, else core's line for the reason. */
    protected function lockedMessage(ChapterAccessDecision $decision, bool $signIn): string
    {
        return match (true) {
            $decision->reason() === ChapterAccessDecision::PLUGIN_ERROR => 'This chapter cannot be opened right now. Please try again later.',
            $decision->message() !== null => $decision->message(),
            $signIn => 'Sign in to read this chapter.',
            default => 'This chapter is not available to you.',
        };
    }
}
