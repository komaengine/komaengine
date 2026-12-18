<?php

namespace App\Media\Migration;

use App\Media\MediaStorage;
use Throwable;

/**
 * About how long a move would take, for the plan in Settings. The bucket's
 * check (MediaStorage::probe()) is timed as a round trip; then a short
 * sample of the real work, a few of the source's files copied, read back,
 * and hashed as the engine does it, goes to KomaEngine's own .koma/ folder
 * in the target and is removed again. A move's time is its files times the
 * round trips each needs, plus its bytes at the sample's rate, plus the
 * final check.
 */
class MediaMigrationEstimate
{
    /** Seconds of sampling at most, once the first file is copied. */
    private const SAMPLE_SECONDS = 2.0;

    /** Files sampled at most. */
    private const SAMPLE_FILES = 5;

    /** Files larger than this are not sampled, so the plan stays quick. */
    private const SAMPLE_MAX_BYTES = 8 * 1024 * 1024;

    /** Source files looked at for a sample before giving up. */
    private const SAMPLE_SCAN = 200;

    /** Requests in MediaStorage::probe(): write, read, read without a key, list, delete. */
    private const PROBE_REQUESTS = 5;

    public function __construct(
        protected MediaMigrationSides $sides,
        protected MediaStorage $storage,
    ) {}

    /**
     * For a plan from MediaMigrator::plan(). Checks the bucket first and
     * refuses, as the start would, when it fails.
     *
     * @param  array<string, mixed>  $plan
     * @return array{seconds: ?int, sampled: int, sampled_bytes: int}
     *
     * @throws MediaMigrationFailed when the bucket fails its check
     */
    public function estimate(array $plan): array
    {
        $direction = (string) $plan['direction'];
        $source = $this->sides->side($direction === MediaSide::BUCKET ? MediaSide::LOCAL : MediaSide::BUCKET);
        $target = $this->sides->side($direction);

        // The bucket's round trip, from its check, whichever side it is on.
        $bucket = $target instanceof BucketMediaSide ? $target : ($source instanceof BucketMediaSide ? $source : null);
        $latency = 0.0;
        if ($bucket !== null) {
            $started = microtime(true);
            $status = $this->storage->probe($bucket->diskConfig());
            if (! $status->ready) {
                throw new MediaMigrationFailed((string) $status->code, 'The '.($bucket === $target ? 'target' : 'source').' bucket ('
                    .$bucket->summary().') failed its check ('.$status->code.'): '.$status->problem().' Nothing was changed.');
            }
            $latency = (microtime(true) - $started) / self::PROBE_REQUESTS;
        }

        [$sampled, $sampledBytes, $elapsed] = $this->sample($source, $target);
        $objects = (int) $plan['objects'];
        $bytes = (int) $plan['bytes'];
        if ($objects === 0) {
            return ['seconds' => 0, 'sampled' => 0, 'sampled_bytes' => 0];
        }
        if ($sampled === 0) {
            return ['seconds' => null, 'sampled' => 0, 'sampled_bytes' => 0];
        }

        // Bucket requests for each file in the copy (a bucket target: write,
        // read back; a bucket source: read) and in the final check (a bucket
        // target is read again; a local one is hashed from the disk).
        $copyRequests = $target instanceof BucketMediaSide ? 2 : 1;
        $checkRequests = $target instanceof BucketMediaSide ? 1 : 0;

        $perByte = $sampledBytes > 0 ? max(0.0, $elapsed - $sampled * $copyRequests * $latency) / $sampledBytes : 0.0;
        $copy = $objects * $copyRequests * $latency + $bytes * $perByte;
        // The final check reads every byte once more: about half a copy's work.
        $check = $objects * $checkRequests * $latency + $bytes * $perByte / 2;
        // Pausing media changes waits a few seconds, and the last pass lists both sides again.
        $pause = 2 * (int) config('koma.media_migration.settle_seconds', 5);

        return ['seconds' => (int) ceil($copy + $check + $pause), 'sampled' => $sampled, 'sampled_bytes' => $sampledBytes];
    }

    /**
     * Copies up to SAMPLE_FILES of the source's files to sample names in the
     * target's .koma/ folder, as the engine copies (a bucket target is read
     * back and hashed), then removes them.
     *
     * @return array{0: int, 1: int, 2: float} files, bytes, seconds
     */
    private function sample(MediaSide $source, MediaSide $target): array
    {
        $folder = '.koma/estimate-'.bin2hex(random_bytes(6));
        $written = [];
        $files = 0;
        $bytes = 0;
        $elapsed = 0.0;
        $scanned = 0;
        $deadline = null;

        try {
            foreach ($source->objects() as $key => [$size]) {
                if (++$scanned > self::SAMPLE_SCAN || ($deadline !== null && microtime(true) >= $deadline)) {
                    break;
                }
                if ($size > self::SAMPLE_MAX_BYTES) {
                    continue;
                }

                $copy = $folder.'/'.$files;
                $started = microtime(true);
                if ($target instanceof LocalMediaSide) {
                    $target->writeStream($copy, $source->readStream($key));
                } else {
                    $source->hash($key);
                    $target->writeStream($copy, $source->readStream($key));
                }
                $written[] = $copy;
                $target->hash($copy);
                $elapsed += microtime(true) - $started;
                $bytes += $size;
                $deadline ??= microtime(true) + self::SAMPLE_SECONDS;

                if (++$files >= self::SAMPLE_FILES) {
                    break;
                }
            }
        } catch (MediaMigrationFailed $failure) {
            throw $failure;
        } catch (Throwable) {
            // No estimate is better than a failed plan; the start checks again.
            return [0, 0, 0.0];
        } finally {
            if ($written !== []) {
                try {
                    $target->delete($written);
                } catch (Throwable) {
                    // A sample left in .koma/ is never media and never listed as such.
                }
            }
        }

        return [$files, $bytes, $elapsed];
    }
}
