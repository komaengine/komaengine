<?php

namespace App\Media\Watermark;

/**
 * How long a web request may go on adding marks to new pages. Their originals
 * are stored first, so stopping in time costs a page its mark, never the upload.
 */
class MarkingTime
{
    /** Seconds; proxies commonly give up on a request after 60. */
    private const WEB_SECONDS = 45;

    /** When to stop, as microtime(true) counts. A worker has no end here; its jobs set their own. */
    public function deadline(): float
    {
        if (app()->runningInConsole()) {
            return INF;
        }

        $limit = (int) ini_get('max_execution_time');

        return (defined('LARAVEL_START') ? LARAVEL_START : microtime(true))
            + ($limit > 0 ? min(self::WEB_SECONDS, $limit * 0.75) : self::WEB_SECONDS);
    }
}
