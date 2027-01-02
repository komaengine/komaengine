<?php

namespace App\Jobs;

use App\Engine\Settings\SettingsConfigBridge;
use App\Media\Watermark\LibraryMarker;
use App\Media\Watermark\RunRefused;
use App\Media\Watermark\WatermarkRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One batch of a watermark run started from Settings → Media & Storage. It works
 * for koma.watermark.batch_seconds and queues the next, so none comes near a
 * worker's timeout. The batches of one start or resume share its token; after
 * another resume, a batch that a killed worker hands back does nothing.
 */
class ApplyWatermark implements ShouldQueue
{
    use Queueable;

    private const BUSY_RETRY_SECONDS = 15;

    /** Ten minutes: longer than any batch, so the lock itself does not work there. */
    private const BUSY_RETRIES = 40;

    /** A batch that a stopped worker hands back goes on where it was. */
    public int $tries = 3;

    public int $backoff = 30;

    /** A batch, and one page on storage that is slow to fail. */
    public int $timeout = 1800;

    /** @param  int  $busy  how often in a row another batch was still at work */
    public function __construct(public string $token, public int $busy = 0)
    {
        $this->onQueue('default');
    }

    public static function workOn(WatermarkRun $run): void
    {
        self::dispatch((string) $run->get('token'));
    }

    public function handle(LibraryMarker $marker): void
    {
        // A worker applies Settings once, when it starts, and media may have moved since.
        app(SettingsConfigBridge::class)->apply();

        try {
            if ($marker->work($this->token, microtime(true) + (int) config('koma.watermark.batch_seconds', 60))) {
                self::dispatch($this->token);
            }
        } catch (RunRefused $refused) {
            if ($this->busy < self::BUSY_RETRIES) {
                self::dispatch($this->token, $this->busy + 1)->delay(self::BUSY_RETRY_SECONDS);
            } else {
                $marker->stop($this->token, $refused->getMessage());
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(LibraryMarker::class)->stop($this->token, 'The queue worker stopped before it was finished. Resume goes on from there.');
    }
}
