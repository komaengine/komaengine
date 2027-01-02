<?php

namespace App\Media\Migration;

use App\Engine\Settings\Settings;
use App\Media\MediaStorage;
use App\Media\ReferencedMedia;
use App\Media\StorageMarker;
use App\Media\Watermark\LibraryMarker;
use App\Media\Watermark\WatermarkRun;
use App\Models\SeriesArchiveImport;
use App\Recovery\MediaKeys;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The engine behind koma:media:migrate (O7). It moves every media object
 * between the local media folder and a bucket prefix while readers keep
 * reading:
 *
 *   plan     list the source (KomaEngine's .koma/ left out, every name a
 *            plain relative path), count what the database refers to, and
 *            check that the target is empty or already this site's
 *   copy     stream each object to the target, read it back, compare
 *            SHA-256; a resumed run skips what is copied and unchanged
 *   freeze   pause media writes (MediaWriteFreeze), unless an archive
 *            import is running
 *   delta    copy what changed or appeared, remove target objects whose
 *            source is gone
 *   verify   the source unchanged since delta, the target holding exactly
 *            those objects, every one read back again and its hash equal
 *   switch   settings-managed: the driver and binding stored with the state
 *            in one statement; environment-managed: wait, with media writes
 *            still paused, until the operator has changed the environment
 *   restart  ask queue workers to restart, so none keeps the old disk
 *   unfreeze open media writes again
 *
 * Nothing switches unless verify passed. Progress is in the state
 * (MediaMigrationState) and the journal (MediaMigrationJournal), so a run
 * that stops for any reason continues with resume(), or ends with abort()
 * before the switch. The old copy stays until prune().
 *
 * $until bounds one run's time (a queued job's batch); between objects a run
 * past it saves its progress and returns.
 */
class MediaMigrator
{
    /** How often a running phase saves its counts, in seconds. */
    private const SAVE_EVERY = 2.0;

    /** Delta passes in one freeze before media that keeps changing stops the run. */
    private const MAX_DELTA_ROUNDS = 3;

    private ?float $until = null;

    /** @var (callable(string, MediaMigrationState, int, int): void)|null */
    private $progress = null;

    private float $savedAt = 0.0;

    private float $reportedAt = 0.0;

    private ?MediaMigrationJournal $journal = null;

    /** @var array<string, array{0: int, 1: string, 2: string, 3: int}> */
    private array $entries = [];

    public function __construct(
        protected MediaMigrationSides $sides,
        protected MediaStorage $storage,
        protected Settings $settings,
        protected StorageMarker $marker,
    ) {}

    /**
     * Called at most once a second while a phase runs, and when one starts,
     * with the phase, the state, and the objects and bytes done in it.
     *
     * @param  (callable(string, MediaMigrationState, int, int): void)|null  $callback
     */
    public function onProgress(?callable $callback): static
    {
        $this->progress = $callback;

        return $this;
    }

    /**
     * What a migration would do, without changing anything: the two sides,
     * object count and bytes, database references, the target's state, and
     * the bytes it would download from a bucket.
     *
     * @return array<string, mixed>
     */
    public function plan(string $direction): array
    {
        $this->refuseWhileMarking();
        $previous = MediaMigrationState::current();
        if ($previous !== null && ! $previous->finished()) {
            throw $this->unfinished($previous);
        }

        $survey = $this->survey($direction, $previous);
        unset($survey['marker']);

        return $survey;
    }

    /** Starts a migration and runs it as far as it goes. */
    public function start(string $direction, ?float $until = null): MediaMigrationState
    {
        return $this->locked(function () use ($direction, $until): MediaMigrationState {
            $this->refuseWhileMarking();
            $previous = MediaMigrationState::current();
            if ($previous !== null && ! $previous->finished()) {
                throw $this->unfinished($previous);
            }

            $survey = $this->survey($direction, $previous);
            $target = $this->sides->side($direction);
            $warnings = [];
            if ($target instanceof BucketMediaSide) {
                $status = $this->storage->probe($target->diskConfig());
                if (! $status->ready) {
                    throw new MediaMigrationFailed((string) $status->code, 'The target bucket ('.$target->summary().') failed its check ('
                        .$status->code.'): '.$status->problem().' Nothing was changed.');
                }
                $warnings = $status->warnings;
            }

            $current = $this->settings->get(StorageMarker::SETTING);
            $state = MediaMigrationState::begin([
                'direction' => $direction,
                'managed_by' => $this->sides->managedBy(),
                'source' => $survey['source'],
                'target' => $survey['target'],
                'objects' => $survey['objects'],
                'bytes' => $survey['bytes'],
                'references' => $survey['references'],
                'missing_references' => $survey['missing_references'],
                'target_reused' => $survey['target_state'] === 'reused',
                'warnings' => $warnings,
                'binding' => $direction === MediaSide::BUCKET ? ($survey['marker'] ?? StorageMarker::newBinding()) : null,
                'previous_binding' => is_string($current) ? $current : null,
            ]);
            $state->save();

            Log::info('Media migration started.', ['migration' => $state->id(), 'direction' => $direction,
                'objects' => $survey['objects'], 'bytes' => $survey['bytes']]);

            return $this->run($state, $until);
        });
    }

    /** Continues the unfinished migration from where it stopped. */
    public function resume(?float $until = null): MediaMigrationState
    {
        return $this->locked(fn (): MediaMigrationState => $this->run($this->unfinishedState(), $until));
    }

    /**
     * Completes an environment-managed switch once the media disk is the
     * target: workers restart and media writes open again.
     */
    public function finish(?float $until = null): MediaMigrationState
    {
        return $this->locked(function () use ($until): MediaMigrationState {
            $state = $this->unfinishedState();

            if (! in_array($state->phase(), ['switch', 'restart', 'unfreeze'], true)) {
                throw new MediaMigrationFailed('not_verified', 'The migration has not verified the target yet (step: '.$state->phase()
                    .'). Run php artisan koma:media:migrate --resume.');
            }
            if ($state->phase() === 'switch' && ! $this->same($this->sides->activeDescription(), (array) $state->get('target'))) {
                throw new MediaMigrationFailed('not_switched', 'This site does not use '.MediaStorage::summarize((array) $state->get('target'))
                    .' yet. '.implode(' ', $this->switchInstructions($state)));
            }

            return $this->run($state, $until);
        });
    }

    /**
     * Stops a migration that has not switched: media writes open again, the
     * source stays the media disk, and the binding goes back to what it was.
     * What was copied stays in the target; a new migration to it reuses it.
     */
    public function abort(): MediaMigrationState
    {
        return $this->locked(function (): MediaMigrationState {
            $state = $this->unfinishedState();
            $target = (array) $state->get('target');

            if (! in_array($state->phase(), MediaMigrationState::BEFORE_SWITCH, true)) {
                throw new MediaMigrationFailed('already_switched', 'This site has already switched to '.MediaStorage::summarize($target)
                    .'. Run php artisan koma:media:migrate --resume to finish.');
            }
            if ($this->same($this->sides->activeDescription(), $target)) {
                throw new MediaMigrationFailed('already_switched', 'This site already uses '.MediaStorage::summarize($target)
                    .', so the migration cannot be aborted. Run php artisan koma:media:migrate --finish, or set MEDIA_DISK_DRIVER back to '
                    .$this->driverName($state->sourceKind()).' and restart KomaEngine before --abort.');
            }

            $binding = $state->get('binding');
            $previous = $state->get('previous_binding');
            if (is_string($binding) && $binding !== $previous && $this->settings->get(StorageMarker::SETTING) === $binding) {
                is_string($previous) ? $this->settings->set(StorageMarker::SETTING, $previous) : $this->settings->forget(StorageMarker::SETTING);
            }

            $state->set(['phase' => 'aborted', 'frozen_at' => null, 'waiting' => false, 'finished_at' => time(), 'error' => null, 'error_message' => null])->save();
            Log::info('Media migration aborted.', ['migration' => $state->id()]);

            return $state;
        });
    }

    /**
     * The old copy a finished migration left: what would go, or, with
     * $confirm, removes it. Only objects in the verified set, each only
     * after its copy on the media disk is read back and matches.
     *
     * @return array{objects: int, bytes: int, sample: list<string>, removed: int, removed_bytes: int, skipped: list<string>, complete: bool}
     */
    public function prune(bool $confirm, ?float $until = null): array
    {
        return $this->locked(function () use ($confirm, $until): array {
            $state = MediaMigrationState::current();
            if ($state === null || $state->phase() !== 'completed') {
                throw new MediaMigrationFailed('not_switched', 'Only the old copy left by a finished migration can be pruned'
                    .($state === null || $state->finished() ? '.' : ', and the migration is at step '.$state->phase().'.'));
            }

            $source = $this->sides->side($state->sourceKind());
            $target = $this->sides->side($state->direction());
            $this->assertSame($state, $source, $target);
            if (! $this->same($this->sides->activeDescription(), $target->describe())) {
                throw new MediaMigrationFailed('not_switched', 'This site does not use '.$target->summary().', so its old copy is not pruned.');
            }

            $entries = MediaMigrationJournal::for($state->id())->load();
            $present = [];
            $bytes = 0;
            foreach ($this->listed($source, 'source') as $key => [$size]) {
                if (isset($entries[$key])) {
                    $present[] = $key;
                    $bytes += $entries[$key][0];
                }
            }

            $result = ['objects' => count($present), 'bytes' => $bytes, 'sample' => array_slice($present, 0, 5),
                'removed' => 0, 'removed_bytes' => 0, 'skipped' => [], 'complete' => true];
            if (! $confirm) {
                return $result;
            }

            // Deleted or marked anew since the move: there is no copy to compare.
            $there = [];
            foreach ($this->listed($target, 'media disk') as $key => $_) {
                $there[$key] = true;
            }

            $this->until = $until;
            $batch = [];
            $flush = function () use (&$batch, &$result, $source, $entries): void {
                if ($batch === []) {
                    return;
                }
                $this->storageCall(fn () => $source->delete($batch), $source, 'source', 'delete', $batch[0]);
                foreach ($batch as $key) {
                    $result['removed']++;
                    $result['removed_bytes'] += $entries[$key][0];
                }
                $batch = [];
            };

            foreach ($present as $key) {
                if ($this->outOfTime()) {
                    $result['complete'] = false;
                    break;
                }
                if (! isset($there[$key])) {
                    $result['skipped'][] = $key;

                    continue;
                }
                [$copyBytes, $copyHash] = $this->storageCall(fn () => $target->hash($key), $target, 'media disk', 'read', $key);
                if ($copyBytes !== $entries[$key][0] || ! hash_equals($entries[$key][1], $copyHash)) {
                    $result['skipped'][] = $key;

                    continue;
                }
                $batch[] = $key;
                if (count($batch) >= 500) {
                    $flush();
                }
            }
            $flush();

            $state->add(['pruned' => $result['removed'], 'pruned_bytes' => $result['removed_bytes']])
                ->set(['pruned_at' => time()])->save();
            Log::info('Media migration pruned its old copy.', ['migration' => $state->id(), 'removed' => $result['removed'],
                'skipped' => count($result['skipped'])]);

            return $result;
        });
    }

    /**
     * What the operator does for an environment-managed switch.
     *
     * @return list<string>
     */
    public function switchInstructions(MediaMigrationState $state): array
    {
        $driver = $this->driverName($state->direction());

        return [
            "1. In the server environment, set MEDIA_DISK_DRIVER={$driver} (Docker: KOMA_MEDIA_DISK_DRIVER={$driver} in the Docker env file; otherwise in .env)"
                .($driver === MediaStorage::S3
                    ? ', and keep the MEDIA_S3_* values.'
                    : '. Keep the MEDIA_S3_* values until you have pruned the bucket copy.'),
            '2. Restart KomaEngine so the web server, queue worker, and scheduler use it (Docker: docker compose up -d). If you cached the configuration, run php artisan config:cache again.',
            '3. Run php artisan koma:media:migrate --finish.',
        ];
    }

    /** @return array<string, mixed> */
    private function survey(string $direction, ?MediaMigrationState $previous): array
    {
        if (! in_array($direction, [MediaSide::BUCKET, MediaSide::LOCAL], true)) {
            throw new MediaMigrationFailed('usage', 'Choose where media goes: --to=bucket or --to=local.');
        }

        $sourceKind = $direction === MediaSide::BUCKET ? MediaSide::LOCAL : MediaSide::BUCKET;
        $active = $this->sides->activeKind();
        if ($active === null) {
            throw new MediaMigrationFailed('unsupported_driver', MediaStorage::PROBLEMS['unsupported_driver']);
        }
        if ($active === $direction) {
            throw new MediaMigrationFailed('same_storage', 'Media is already on '.$this->storage->summary().'.');
        }

        $source = $this->sides->side($sourceKind);
        $target = $this->sides->side($direction);
        foreach ([$source, $target] as $side) {
            if ($side instanceof LocalMediaSide) {
                $side->assertSafe();
            }
        }

        $present = [];
        $bytes = 0;
        foreach ($this->listed($source, 'source') as $key => [$size]) {
            $present[$key] = true;
            $bytes += $size;
        }
        [$references, $missing, $sample] = $this->references($present);

        $existing = 0;
        $existingBytes = 0;
        foreach ($this->listed($target, 'target') as [$size]) {
            $existing++;
            $existingBytes += $size;
        }

        $marker = null;
        if ($target instanceof BucketMediaSide) {
            $found = $this->readMarker($target);
            if ($found !== null) {
                $own = array_filter([$this->settings->get(StorageMarker::SETTING), $previous?->get('binding')], 'is_string');
                if (! is_string($found['binding'] ?? null) || ! in_array($found['binding'], $own, true)) {
                    throw new MediaMigrationFailed('foreign_marker', 'The target bucket prefix belongs to another copy of the site: its .koma/site.json names a different site. Give this site a prefix of its own (MEDIA_S3_PREFIX). Nothing was changed.');
                }
                $marker = $found['binding'];
            }
        }

        // A non-empty target is only ever this site's own: its prefix, or the
        // local folder a recent migration left or was writing.
        $reused = $existing > 0 && ($marker !== null || ($target instanceof LocalMediaSide && $previous !== null
            && (($previous->direction() === MediaSide::BUCKET && $previous->phase() === 'completed' && $previous->get('pruned_at') === null)
                || ($previous->direction() === MediaSide::LOCAL && $previous->phase() === 'aborted'))));
        if ($existing > 0 && ! $reused) {
            throw new MediaMigrationFailed('target_not_empty', 'The target ('.$target->summary().') already holds '.$existing
                .($existing === 1 ? ' file' : ' files').'. A migration needs an empty target: an empty bucket prefix of its own (MEDIA_S3_PREFIX), or an empty storage/app/media. Nothing was changed.');
        }

        return [
            'direction' => $direction,
            'managed_by' => $this->sides->managedBy(),
            'source' => $source->describe(),
            'source_summary' => $source->summary(),
            'target' => $target->describe(),
            'target_summary' => $target->summary(),
            'objects' => count($present),
            'bytes' => $bytes,
            'references' => $references,
            'missing_references' => $missing,
            'missing_sample' => $sample,
            'target_state' => $existing === 0 ? 'empty' : 'reused',
            'target_objects' => $existing,
            'target_bytes' => $existingBytes,
            // Every byte is read from the bucket once in the copy; a bucket
            // target is also read back in the copy and again in verify.
            'bucket_download_bytes' => $direction === MediaSide::BUCKET ? 2 * $bytes : $bytes,
            'marker' => $marker,
        ];
    }

    private function run(MediaMigrationState $state, ?float $until): MediaMigrationState
    {
        $this->until = $until;
        $this->savedAt = microtime(true);
        $this->journal = MediaMigrationJournal::for($state->id());

        try {
            $this->entries = $this->journal->load();
            $source = $this->sides->side($state->sourceKind());
            $target = $this->sides->side($state->direction());
            $this->assertSame($state, $source, $target);
            $this->assertActive($state, $source, $target);
            if ($state->get('error') !== null) {
                $state->set(['error' => null, 'error_message' => null])->save();
            }

            while (! $state->finished()) {
                $phase = $state->phase();
                $this->checkpoint($phase);
                $this->report($phase, $state, 0, 0, true);

                $done = match ($phase) {
                    'plan' => $this->prepareTarget($state, $target),
                    'copy' => $this->copy($state, $source, $target),
                    'freeze' => $this->freeze($state),
                    'delta' => $this->delta($state, $source, $target),
                    'verify' => $this->verify($state, $source, $target),
                    'switch' => $this->switchStorage($state, $target),
                    'restart' => $this->restart($state),
                    'unfreeze' => $this->unfreeze($state),
                    default => throw new RuntimeException('Unknown media migration phase.'),
                };

                if (! $done) {
                    $state->save();

                    return $state;
                }
            }

            return $state;
        } catch (MediaMigrationFailed $failure) {
            $this->fail($state, $failure);

            throw $failure;
        } catch (Throwable $exception) {
            Log::warning('Media migration stopped unexpectedly.', ['migration' => $state->id(), 'phase' => $state->phase(),
                'error' => $exception::class]);
            $failure = new MediaMigrationFailed('unexpected', 'The migration stopped unexpectedly at step '.$state->phase()
                .'. Run php artisan koma:media:migrate --resume to try again, or --abort to cancel.');
            $this->fail($state, $failure);

            throw $failure;
        } finally {
            $this->journal->close();
            $this->until = null;
        }
    }

    /** Marks a new bucket prefix as this migration's before the first object, so a resumed run knows it. */
    private function prepareTarget(MediaMigrationState $state, MediaSide $target): bool
    {
        if ($target instanceof BucketMediaSide) {
            $binding = (string) $state->get('binding');
            $found = $this->readMarker($target);
            if ($found === null) {
                $this->storageCall(fn () => StorageMarker::write($target->operator(), $binding), $target, 'target', 'write', StorageMarker::PATH);
            } elseif (($found['binding'] ?? null) !== $binding) {
                throw new MediaMigrationFailed('foreign_marker', 'The target bucket prefix belongs to another copy of the site: its .koma/site.json names a different site. Run php artisan koma:media:migrate --abort, and give this site a prefix of its own.');
            }
        }

        $state->set(['phase' => 'copy'])->save();

        return true;
    }

    private function copy(MediaMigrationState $state, MediaSide $source, MediaSide $target): bool
    {
        $done = 0;
        $bytes = 0;

        foreach ($this->listed($source, 'source') as $key => [$size, $fingerprint]) {
            $this->checkpoint('copy', $key);
            if (($this->entries[$key][2] ?? null) === $fingerprint) {
                continue;
            }
            if ($this->outOfTime()) {
                return false;
            }

            $bytes += $this->copyObject($state, $source, $target, $key, $size, $fingerprint);
            $done++;
            $this->tick('copy', $state, $done, $bytes);
        }

        $state->set(['phase' => 'freeze'])->save();

        return true;
    }

    private function freeze(MediaMigrationState $state): bool
    {
        $busy = new MediaMigrationFailed('import_running', 'An archive import is running, so media changes are not paused yet. Run php artisan koma:media:migrate --resume when the import has finished.');

        if ($state->frozenAt() === null) {
            if ($this->importRunning()) {
                throw $busy;
            }
            $state->set(['frozen_at' => time()])->save();
            Log::info('Media changes paused for a media migration.', ['migration' => $state->id()]);
        }

        // An import marks itself running before it checks the freeze, so one
        // that started meanwhile is seen here, after the uploads in flight
        // have had time to land.
        $this->settle();
        if ($this->importRunning()) {
            $state->set(['frozen_at' => null])->save();

            throw $busy;
        }

        $state->set(['phase' => 'delta'])->save();

        return true;
    }

    private function delta(MediaMigrationState $state, MediaSide $source, MediaSide $target): bool
    {
        if ((int) $state->get('delta_rounds', 0) > 0) {
            $this->settle();
        }

        $sourceObjects = [];
        $count = 0;
        $total = 0;
        $done = 0;
        $bytes = 0;
        foreach ($this->listed($source, 'source') as $key => [$size, $fingerprint]) {
            $this->checkpoint('delta', $key);
            $sourceObjects[$key] = true;
            $count++;
            $total += $size;
            if (($this->entries[$key][2] ?? null) === $fingerprint) {
                continue;
            }
            if ($this->outOfTime()) {
                return false;
            }

            $bytes += $this->copyObject($state, $source, $target, $key, $size, $fingerprint);
            $done++;
            $this->tick('delta', $state, $done, $bytes);
        }

        // Whatever the source no longer has goes from the target too.
        $extra = [];
        foreach ($this->listed($target, 'target') as $key => $listed) {
            if (! isset($sourceObjects[$key])) {
                $extra[] = $key;
            }
        }
        foreach (array_chunk($extra, 500) as $batch) {
            $this->storageCall(fn () => $target->delete($batch), $target, 'target', 'delete', $batch[0]);
            foreach ($batch as $key) {
                $this->journal?->removed($key);
                unset($this->entries[$key]);
            }
            $state->add(['removed' => count($batch)]);
        }
        foreach (array_keys(array_diff_key($this->entries, $sourceObjects)) as $key) {
            $this->journal?->removed($key);
            unset($this->entries[$key]);
        }

        $state->set(['phase' => 'verify', 'objects' => $count, 'bytes' => $total,
            'verify_round' => (int) $state->get('verify_round', 0) + 1, 'verified' => 0, 'verified_bytes' => 0])->save();

        return true;
    }

    private function verify(MediaMigrationState $state, MediaSide $source, MediaSide $target): bool
    {
        $round = (int) $state->get('verify_round', 1);

        // Media changes are paused, so the source must be as delta left it.
        $sourceObjects = [];
        $changed = 0;
        foreach ($this->listed($source, 'source') as $key => [$size, $fingerprint]) {
            $sourceObjects[$key] = true;
            if (($this->entries[$key][2] ?? null) !== $fingerprint) {
                $changed++;
            }
        }
        $changed += count(array_diff_key($this->entries, $sourceObjects));
        if ($changed > 0) {
            $rounds = (int) $state->get('delta_rounds', 0) + 1;
            $state->set(['phase' => 'delta', 'delta_rounds' => $rounds])->save();
            if ($rounds >= self::MAX_DELTA_ROUNDS) {
                throw new MediaMigrationFailed('source_changing', 'Media kept changing after media changes were paused ('.$changed
                    .' changed). Media changes stay paused; run php artisan koma:media:migrate --resume to try again, or --abort to cancel.');
            }

            return true;
        }

        // The target holds exactly the copied objects, at their sizes.
        $wrong = [];
        $onTarget = [];
        foreach ($this->listed($target, 'target') as $key => [$size]) {
            $onTarget[$key] = true;
            if (! isset($this->entries[$key]) || $this->entries[$key][0] !== $size) {
                $wrong[$key] = true;
            }
        }
        foreach (array_keys(array_diff_key($this->entries, $onTarget)) as $key) {
            $wrong[$key] = true;
        }
        if ($wrong !== []) {
            $this->rejectCopies($state, array_keys($wrong), 'on the target are missing, extra, or the wrong size');
        }

        // Every object read back again; a local source is cheap to re-read too.
        $mismatched = [];
        $done = (int) $state->get('verified', 0);
        $bytes = (int) $state->get('verified_bytes', 0);
        foreach (array_keys($this->entries) as $key) {
            if ($this->entries[$key][3] === $round) {
                continue;
            }
            $this->checkpoint('verify', $key);
            if ($this->outOfTime()) {
                $state->set(['verified' => $done, 'verified_bytes' => $bytes]);

                return false;
            }

            [$expectedBytes, $expectedHash] = $this->entries[$key];
            [$copyBytes, $copyHash] = $this->storageCall(fn () => $target->hash($key), $target, 'target', 'read', $key);
            $matches = $copyBytes === $expectedBytes && hash_equals($expectedHash, $copyHash);
            if ($matches && $source instanceof LocalMediaSide) {
                [$sourceBytes, $sourceHash] = $this->storageCall(fn () => $source->hash($key), $source, 'source', 'read', $key);
                $matches = $sourceBytes === $expectedBytes && hash_equals($expectedHash, $sourceHash);
            }
            if (! $matches) {
                $mismatched[] = $key;

                continue;
            }

            $this->journal?->verified($key, $round);
            $this->entries[$key][3] = $round;
            $done++;
            $bytes += $expectedBytes;
            $state->set(['verified' => $done, 'verified_bytes' => $bytes]);
            $this->tick('verify', $state, $done, $bytes);
        }
        if ($mismatched !== []) {
            $this->rejectCopies($state, $mismatched, 'do not match the source when read back');
        }

        // Everything the database names and the source has is verified on
        // the target. What the source lacks was missing before; it is counted.
        $references = 0;
        $missing = 0;
        foreach (ReferencedMedia::paths(DB::connection()) as $path) {
            $references++;
            if (! isset($sourceObjects[$path])) {
                $missing++;
            } elseif (($this->entries[$path][3] ?? 0) !== $round) {
                $this->rejectCopies($state, [$path], 'that the database names are not verified on the target');
            }
        }

        $state->set(['phase' => 'switch', 'references' => $references, 'missing_references' => $missing])->save();

        return true;
    }

    /**
     * Settings-managed: the driver, the binding, and the state in one
     * statement. Environment-managed: wait until the operator has changed
     * the environment, then check the bucket as the site now sees it.
     */
    private function switchStorage(MediaMigrationState $state, MediaSide $target): bool
    {
        $binding = $state->get('binding');

        if ($state->get('managed_by') === MediaMigrationSides::SETTINGS) {
            $values = ['media_disk' => $this->driverName($target->kind())];
            if (is_string($binding)) {
                $values[StorageMarker::SETTING] = $binding;
            }
            $state->set(['phase' => 'restart', 'waiting' => false, 'switched_at' => time()]);
            $this->settings->setMany($values + [MediaMigrationState::SETTING => $state->toArray()]);
            $this->sides->useInThisProcess($target);
            Log::info('Media migration switched storage.', ['migration' => $state->id(), 'to' => $target->kind()]);

            return true;
        }

        // The bucket's marker names this binding; the site must too before
        // it starts on the bucket. On local storage nothing reads it.
        if (is_string($binding) && $this->settings->get(StorageMarker::SETTING) !== $binding) {
            $this->settings->set(StorageMarker::SETTING, $binding);
        }

        if (! $this->same($this->sides->activeDescription(), $target->describe())) {
            if (! $state->get('waiting')) {
                $state->set(['waiting' => true])->save();
                Log::info('Media migration verified the target and waits for the environment to switch.', ['migration' => $state->id()]);
            }

            return false;
        }

        if ($target instanceof BucketMediaSide) {
            $status = $this->storage->check(full: true);
            if (! $status->ready) {
                throw new MediaMigrationFailed('target_not_ready', 'This site now uses '.$target->summary().', but its check failed ('
                    .$status->code.'): '.$status->problem().' Media changes stay paused. Fix it, then run php artisan koma:media:migrate --finish.');
            }
        }

        $state->set(['phase' => 'restart', 'waiting' => false, 'switched_at' => time()])->save();
        Log::info('Media migration switched storage.', ['migration' => $state->id(), 'to' => $target->kind()]);

        return true;
    }

    private function restart(MediaMigrationState $state): bool
    {
        $this->restartWorkers();
        $state->set(['phase' => 'unfreeze'])->save();

        return true;
    }

    private function unfreeze(MediaMigrationState $state): bool
    {
        $state->set(['phase' => 'completed', 'frozen_at' => null, 'waiting' => false, 'finished_at' => time(), 'error' => null, 'error_message' => null])->save();
        Log::info('Media migration finished; media changes are open again.', ['migration' => $state->id(),
            'objects' => $state->get('objects'), 'bytes' => $state->get('bytes')]);

        return true;
    }

    /**
     * Copies one object, reads it back, and records it. Returns its bytes.
     * A mismatch is tried once more, for a source that changed meanwhile.
     * From a bucket, the bytes downloaded must also be the size it listed,
     * so a download cut short is never taken for the object.
     */
    private function copyObject(MediaMigrationState $state, MediaSide $source, MediaSide $target, string $key, int $size, string $fingerprint): int
    {
        for ($attempt = 1; ; $attempt++) {
            if ($target instanceof LocalMediaSide) {
                $input = $this->storageCall(fn () => $source->readStream($key), $source, 'source', 'read', $key);
                [$bytes, $hash] = $this->storageCall(fn () => $target->writeStream($key, $input), $target, 'target', 'write', $key);
            } else {
                [$bytes, $hash] = $this->storageCall(fn () => $source->hash($key), $source, 'source', 'read', $key);
                $input = $this->storageCall(fn () => $source->readStream($key), $source, 'source', 'read', $key);
                $this->storageCall(fn () => $target->writeStream($key, $input), $target, 'target', 'write', $key);
            }
            [$copyBytes, $copyHash] = $this->storageCall(fn () => $target->hash($key), $target, 'target', 'read', $key);

            if ($copyBytes === $bytes && hash_equals($hash, $copyHash) && ($source instanceof LocalMediaSide || $bytes === $size)) {
                break;
            }
            if ($attempt >= 2) {
                throw new MediaMigrationFailed('copy_mismatch', 'A copied file read back from the target does not match the source: "'
                    .MediaKeys::printable($key).'". Run php artisan koma:media:migrate --resume to try again.');
            }
        }

        $this->journal?->copied($key, $bytes, $hash, $fingerprint);
        $this->entries[$key] = [$bytes, $hash, $fingerprint, 0];
        $state->add(['copied' => 1, 'copied_bytes' => $bytes]);

        return $bytes;
    }

    /**
     * Marks copies as wrong so the next delta copies them again, and stops
     * with media writes still paused.
     *
     * @param  list<string>  $keys
     */
    private function rejectCopies(MediaMigrationState $state, array $keys, string $why): never
    {
        foreach ($keys as $key) {
            $this->journal?->invalid($key);
            unset($this->entries[$key]);
        }
        $state->set(['phase' => 'delta'])->save();

        $shown = array_map(fn (string $key) => '"'.MediaKeys::printable($key).'"', array_slice($keys, 0, 5));
        $count = count($keys);

        throw new MediaMigrationFailed('verify_mismatch', $count.($count === 1 ? ' file ' : ' files ').$why.': '.implode(', ', $shown)
            .($count > 5 ? ', and '.($count - 5).' more' : '').'. Nothing was switched, and media changes stay paused. Run php artisan koma:media:migrate --resume to copy them again, or --abort to cancel.');
    }

    /**
     * @param  array<string, mixed>  $present
     * @return array{0: int, 1: int, 2: list<string>}
     */
    private function references(array $present): array
    {
        $count = 0;
        $missing = [];
        foreach (ReferencedMedia::paths(DB::connection()) as $path) {
            $count++;
            if (! isset($present[$path])) {
                $missing[$path] = true;
            }
        }

        return [$count, count($missing), array_slice(array_keys($missing), 0, 5)];
    }

    /** @return array<string, mixed>|null */
    private function readMarker(BucketMediaSide $target): ?array
    {
        return $this->storageCall(fn () => $this->marker->read($target->operator()), $target, 'target', 'read', StorageMarker::PATH);
    }

    /** @return iterable<string, array{0: int, 1: string}> */
    private function listed(MediaSide $side, string $role): iterable
    {
        try {
            yield from $side->objects();
        } catch (MediaMigrationFailed $failure) {
            throw $failure;
        } catch (Throwable $exception) {
            throw $this->storageFailure($exception, $side, $role, 'list', null);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function storageCall(callable $call, MediaSide $side, string $role, string $step, ?string $key): mixed
    {
        try {
            return $call();
        } catch (MediaMigrationFailed $failure) {
            throw $failure;
        } catch (Throwable $exception) {
            throw $this->storageFailure($exception, $side, $role, $step, $key);
        }
    }

    /** A fixed message and log line for a failed call; never the error's own message, which can name the endpoint. */
    private function storageFailure(Throwable $exception, MediaSide $side, string $role, string $step, ?string $key): MediaMigrationFailed
    {
        $where = $key === null ? '' : ' at "'.MediaKeys::printable($key).'"';

        if ($side instanceof LocalMediaSide) {
            $code = 'local_io';
            $message = "The local media folder ({$role}) failed to {$step}{$where}. Check that storage/app/media belongs to the PHP user and that the disk has room.";
        } else {
            $code = MediaStorage::failureCode($exception, $step);
            $message = "The {$role} bucket failed to {$step}{$where} ({$code}). "
                .str_replace(':step', $step, MediaStorage::PROBLEMS[$code] ?? MediaStorage::PROBLEMS['unexpected']);
        }

        Log::warning('A media migration could not use its '.$role.'.', ['code' => $code, 'step' => $step, 'key' => $key]
            + MediaStorage::failureContext($exception));

        return new MediaMigrationFailed($code, $message.' Run php artisan koma:media:migrate --resume to try again.');
    }

    private function assertSame(MediaMigrationState $state, MediaSide $source, MediaSide $target): void
    {
        if (! $this->same($source->describe(), (array) $state->get('source')) || ! $this->same($target->describe(), (array) $state->get('target'))) {
            throw new MediaMigrationFailed('settings_changed', 'The storage settings changed since this migration started: it moves media from '
                .MediaStorage::summarize((array) $state->get('source')).' to '.MediaStorage::summarize((array) $state->get('target'))
                .'. Set them back, or run php artisan koma:media:migrate --abort.');
        }
    }

    /** Before the switch the site must still use the source; after it, the target. */
    private function assertActive(MediaMigrationState $state, MediaSide $source, MediaSide $target): void
    {
        $active = $this->sides->activeDescription();

        if (in_array($state->phase(), ['plan', 'copy', 'freeze', 'delta', 'verify'], true) && ! $this->same($active, $source->describe())) {
            throw new MediaMigrationFailed('switched_early', 'This site no longer uses '.$source->summary().', but the migration has not verified '
                .$target->summary().' yet. Set MEDIA_DISK_DRIVER back to '.$this->driverName($source->kind())
                .', restart KomaEngine, then run php artisan koma:media:migrate --resume.');
        }
        if (in_array($state->phase(), ['restart', 'unfreeze'], true) && ! $this->same($active, $target->describe())) {
            throw new MediaMigrationFailed('not_switched', 'This site does not use '.$target->summary().' yet. '.implode(' ', $this->switchInstructions($state)));
        }
    }

    private function unfinishedState(): MediaMigrationState
    {
        $state = MediaMigrationState::current();
        if ($state === null || $state->finished()) {
            throw new MediaMigrationFailed('nothing', 'There is no unfinished media migration.');
        }

        return $state;
    }

    private function unfinished(MediaMigrationState $state): MediaMigrationFailed
    {
        return new MediaMigrationFailed('unfinished', 'A media migration to '.MediaStorage::summarize((array) $state->get('target'))
            .' is unfinished (step: '.$state->phase().'). Run php artisan koma:media:migrate --resume to continue it, or --abort to cancel it.');
    }

    private function fail(MediaMigrationState $state, MediaMigrationFailed $failure): void
    {
        try {
            // The message too, for Settings, which shows the stop to whoever
            // opens it later; it is one of the fixed messages above.
            $state->set(['error' => $failure->problem, 'error_message' => $failure->getMessage()])->save();
        } catch (Throwable) {
            // The failure itself is what the operator needs to see.
        }

        Log::warning('Media migration stopped.', ['migration' => $state->id(), 'phase' => $state->phase(), 'code' => $failure->problem]);
    }

    /**
     * Runs $callback under the migration lock while no migration is
     * unfinished and no archive import is running: for Settings' switch of
     * a site that has no media yet (MediaStorageSwitcher).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws MediaMigrationFailed busy, unfinished, or import_running
     */
    public function whileIdle(callable $callback): mixed
    {
        return $this->locked(function () use ($callback): mixed {
            $this->refuseWhileMarking();
            $previous = MediaMigrationState::current();
            if ($previous !== null && ! $previous->finished()) {
                throw $this->unfinished($previous);
            }
            if ($this->importRunning()) {
                throw new MediaMigrationFailed('import_running', 'An archive import is running. Wait for it to finish, then switch.');
            }

            return $callback();
        });
    }

    /** Only a new move waits for it: one already begun keeps a watermark run from starting. */
    private function refuseWhileMarking(): void
    {
        if (LibraryMarker::atWork()) {
            throw new MediaMigrationFailed('watermark_running', WatermarkRun::REFUSAL);
        }
    }

    /**
     * One migration command at a time. The lock is the operating system's,
     * so a killed run never leaves it held.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function locked(callable $callback): mixed
    {
        $file = MediaMigrationJournal::ensureDirectory().DIRECTORY_SEPARATOR.'.lock';
        $handle = fopen($file, 'c');
        if ($handle === false) {
            throw new RuntimeException('The media migration lock could not be opened.');
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new MediaMigrationFailed('busy', 'Another koma:media:migrate command is running. Wait for it to finish.');
            }

            try {
                return $callback();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    private function tick(string $phase, MediaMigrationState $state, int $done, int $bytes): void
    {
        $now = microtime(true);
        if ($now - $this->savedAt >= self::SAVE_EVERY) {
            $state->save();
            $this->savedAt = $now;
        }

        $this->report($phase, $state, $done, $bytes);
    }

    private function report(string $phase, MediaMigrationState $state, int $done, int $bytes, bool $always = false): void
    {
        $now = microtime(true);
        if ($this->progress !== null && ($always || $now - $this->reportedAt >= 1.0)) {
            $this->reportedAt = $now;
            ($this->progress)($phase, $state, $done, $bytes);
        }
    }

    private function outOfTime(): bool
    {
        return $this->until !== null && microtime(true) >= $this->until;
    }

    /** @param  array<string, mixed>  $left  @param  array<string, mixed>  $right */
    private function same(array $left, array $right): bool
    {
        ksort($left);
        ksort($right);

        return $left === $right;
    }

    private function driverName(string $kind): string
    {
        return $kind === MediaSide::BUCKET ? MediaStorage::S3 : MediaStorage::LOCAL;
    }

    /** Waits for media writes that began just before the freeze. */
    protected function settle(): void
    {
        $seconds = (int) config('koma.media_migration.settle_seconds', 5);
        if ($seconds > 0) {
            sleep($seconds);
        }
    }

    protected function importRunning(): bool
    {
        return SeriesArchiveImport::anyRunning();
    }

    /** Asks every queue worker to exit after its job; Docker, systemd, and cron start fresh ones. */
    protected function restartWorkers(): void
    {
        app(Repository::class)->forever('illuminate:queue:restart', now()->getTimestamp());
    }

    /** A seam for tests: called as each phase starts, and before each object. */
    protected function checkpoint(string $phase, ?string $key = null): void {}
}
