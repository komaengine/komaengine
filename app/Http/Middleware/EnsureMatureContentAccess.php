<?php

namespace App\Http\Middleware;

use App\Models\Series;
use App\Support\MatureContentAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMatureContentAccess
{
    public function __construct(protected MatureContentAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $series = $request->route('series');

        if (! $series instanceof Series || ! $this->access->requiresConfirmation($series, $request)) {
            return $next($request);
        }

        // The page manager and the covers in the admin show an editor their own
        // work. Reading the series still asks for the confirmation.
        if ($request->routeIs('media.*') && $request->user()?->can('edit_series')) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Age confirmation is required to access this series.',
                'confirmation_url' => route('mature.confirmation'),
            ], 403);
        }

        // A blocked form post cannot be opened again, so its series is.
        $this->access->rememberIntended($request, $request->isMethodSafe()
            ? $request->getRequestUri()
            : parse_url(route('series.show', $series), PHP_URL_PATH));

        return redirect()->route('mature.confirmation');
    }
}
