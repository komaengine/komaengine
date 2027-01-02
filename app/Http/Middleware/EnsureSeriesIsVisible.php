<?php

namespace App\Http\Middleware;

use App\Models\Chapter;
use App\Models\Series;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSeriesIsVisible
{
    /** Middleware argument: also let an uploader through to a page of their own draft. */
    public const OR_OWN_DRAFT = 'or-own-draft';

    /**
     * Keep private series and their metadata out of public responses while
     * allowing editorial staff to preview exactly what will be published.
     */
    public function handle(Request $request, Closure $next, ?string $allow = null): Response
    {
        $series = $request->route('series');

        if ($series instanceof Series
            && ! $series->is_public
            && ! $request->user()?->can('edit_series')
            && ! ($allow === self::OR_OWN_DRAFT && $this->isOwnDraft($request))) {
            abort(404);
        }

        return $next($request);
    }

    protected function isOwnDraft(Request $request): bool
    {
        $chapter = $request->route('chapter');

        return $chapter instanceof Chapter && $chapter->isDraftOf($request->user());
    }
}
