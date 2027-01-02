<?php

namespace App\Http\Controllers;

use App\Models\Chapter;
use App\Models\Series;
use App\Publishing\ChapterAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * A chapter in the site's own reader, for editors and, while it is a draft,
 * its uploader (ChapterPolicy::open on the route). Nothing is counted, and no
 * plugin is told it was read.
 */
class ChapterPreviewController extends Controller
{
    public function __invoke(Request $request, Series $series, Chapter $chapter, ChapterAccess $access): Response
    {
        // The page images ask the same question, and would all be missing.
        abort_if(
            $access->decide($chapter, $request->user(), ChapterAccess::MEDIA)->denied(),
            403,
            'A plugin has closed this chapter, so it cannot be previewed right now.',
        );

        $html = view('theme::reader', [
            'series' => $series,
            'chapter' => $chapter->load('pages'),
            'prev' => null,
            'next' => null,
            'readerMode' => $series->readerModeFor($request->user()),
            'comments' => new LengthAwarePaginator([], 0, 20),
            'preview' => true,
        ])->render();

        // Added here, not in the reader template, so every theme shows it.
        $bar = view('reader-preview-bar', compact('series', 'chapter'))->render();
        $html = preg_replace_callback('/<body\b[^>]*>/i', fn (array $body) => $body[0].$bar, $html, 1, $added);

        return response($added === 0 ? $bar.$html : $html, 200, [
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
