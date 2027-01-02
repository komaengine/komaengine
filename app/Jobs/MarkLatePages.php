<?php

namespace App\Jobs;

use App\Engine\Settings\SettingsConfigBridge;
use App\Media\Migration\MediaWritesFrozen;
use App\Media\Watermark\LibraryMarker;
use App\Media\Watermark\RunRefused;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/**
 * Adds the watermark to new pages that their upload or import had no time for.
 * Nothing depends on it: on a site without a queue worker they stay unmarked
 * until someone marks the pages already there.
 */
class MarkLatePages implements ShouldQueue
{
    use Queueable;

    private const RETRY_SECONDS = 60;

    /** Seconds after the upload when it gives up waiting for other work. */
    private const GIVE_UP_AFTER = 86400;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 1800;

    /** @param  list<int>  $pages */
    public function __construct(public array $pages, public int $since)
    {
        $this->onQueue('default');
    }

    /**
     * Once the pages are saved for good. An upload never fails over this.
     *
     * @param  iterable<int>  $pages  their IDs
     */
    public static function onceSaved(iterable $pages): void
    {
        $pages = [...$pages];

        // A synchronous queue would do it inside the request that ran out of time.
        if ($pages === [] || config('queue.connections.'.config('queue.default').'.driver') === 'sync') {
            return;
        }

        DB::afterCommit(fn () => rescue(fn () => Bus::dispatch(new self($pages, time()))));
    }

    public function handle(LibraryMarker $marker): void
    {
        app(SettingsConfigBridge::class)->apply();

        try {
            $left = $marker->markLate($this->pages, microtime(true) + (int) config('koma.watermark.batch_seconds', 60));
            $delay = 0;
        } catch (RunRefused|MediaWritesFrozen) {
            [$left, $delay] = [$this->pages, self::RETRY_SECONDS];
        }

        if ($left !== [] && time() - $this->since < self::GIVE_UP_AFTER) {
            self::dispatch($left, $this->since)->delay($delay);
        }
    }
}
