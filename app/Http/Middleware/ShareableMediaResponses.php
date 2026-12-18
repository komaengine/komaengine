<?php

namespace App\Http\Middleware;

use App\Media\MediaCdn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * With a CDN set (MediaCdn), keeps the media routes' answers right for
 * shared caches. An answer MediaDelivery marked as shareable (media public
 * to everyone, branding files) leaves without the session and XSRF cookies:
 * a CDN would refuse to keep it with them, or keep them and hand one
 * visitor's cookies to the next. Every answer of those routes that is not a
 * success (a 404, a 503, the mature-content redirect) is private, no-store.
 * Without a CDN nothing changes.
 *
 * Global, so that it runs after the session and CSRF middleware have added
 * their cookies.
 */
class ShareableMediaResponses
{
    /** The routes that send media. */
    public const ROUTES = ['media.series', 'media.page', 'branding'];

    public function __construct(protected MediaCdn $cdn) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->routeIs(...self::ROUTES) || ! $this->cdn->enabled()) {
            return $response;
        }

        if ($response->isSuccessful()) {
            if ($request->attributes->get(MediaCdn::SHARED) === true) {
                $response->headers->remove('Set-Cookie');
            }

            return $response;
        }

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
