<?php

namespace App\Media\Watermark;

use App\Engine\Updates\CliFacts;
use App\Engine\Updates\UpdateState;
use App\Media\MediaStorage;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaWritesFrozen;
use App\Models\Page;
use App\Models\SeriesArchiveImport;
use App\Support\Facades\Hook;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Sleep;
use RuntimeException;
use Throwable;

/**
 * Puts the saved mark on the pages already on the site, or takes every mark off:
 * for the Watermark panel, whose batches run on the queue (ApplyWatermark), and
 * for koma:watermark.
 *
 * What is left to do is what the pages say: those whose `mark` is not the
 * target's. The record (WatermarkRun) keeps only the place reached, so a run can
 * stop at any page, or be killed, and go on from there. Each page is changed by
 * PageMarker, which never touches an original.
 */
class LibraryMarker
{
    /** Bytes that always stay free on a local disk. */
    public const RESERVE = 256 * 1024 * 1024;

    /** Pages in a row that fail before it is the storage, not the pages. */
    private const FAILING = 3;

    /** @var list<array{string, float}> marked copies no page shows any more, and since when */
    private array $old = [];

    public function __construct(
        private readonly PageMarker $pages,
        private readonly PageStamper $stamper,
        private readonly Watermark $watermark,
        private readonly StrayCopies $strays,
        private readonly UpdateState $updates,
    ) {}

    /**
     * Whether page files may be changing now, for whoever must not run beside
     * that. A batch that was just paused is still at its last page, and late
     * pages of an upload have no run: the lock tells of both.
     */
    public static function atWork(): bool
    {
        if (WatermarkRun::active()) {
            return true;
        }
        if (! $handle = @fopen(self::lockFile(), 'r')) {
            return false;
        }

        $free = flock($handle, LOCK_SH | LOCK_NB);
        fclose($handle);

        return ! $free;
    }

    /**
     * What a run would do now.
     *
     * @return array{action: string, pages: int, bytes: int, free: ?int, problem: ?string} free is null when it is not known, as in a bucket
     */
    public function plan(string $action): array
    {
        $mark = $action === WatermarkRun::APPLY ? $this->watermark->mark() : null;
        $target = $mark?->fingerprint();
        $pages = $this->differing($target)->count();
        $bytes = $target === null ? 0 : $this->bytesFor($this->differing($target));
        $free = $this->freeBytes();

        return [
            'action' => $action,
            'pages' => $pages,
            'bytes' => $bytes,
            'free' => $free,
            'problem' => match (true) {
                WatermarkRun::active() => 'It is running already.',
                $action === WatermarkRun::APPLY && $mark === null => 'The watermark is off. Turn it on and save it first.',
                $pages === 0 => $action === WatermarkRun::APPLY ? 'Every page has the saved watermark.' : 'No page has a watermark.',
                default => $this->conflict(starting: true)
                    // Taking marks off frees space, so a full disk is no reason not to.
                    ?? ($mark === null ? null : $this->markProblem($mark) ?? $this->spaceProblem($bytes, $free)),
            },
        ];
    }

    /** @throws RunRefused */
    public function start(string $action): WatermarkRun
    {
        $plan = $this->plan($action);

        if ($plan['problem'] !== null) {
            throw new RunRefused($plan['problem']);
        }

        $run = WatermarkRun::begin([
            'action' => $action,
            'token' => $this->newToken(),
            'queued_at' => time(),
            ...$this->fromTheStart($action === WatermarkRun::APPLY ? $this->watermark->mark()?->fingerprint() : null),
        ]);

        // A backup that began meanwhile looks for a run once more after it said
        // so, and this looks for one: at least one of the two sees the other. A
        // move or an update is also seen by each batch before its first page.
        if ($problem = $this->conflict(starting: true)) {
            $this->end($run, WatermarkRun::CANCELLED, $problem);

            throw new RunRefused($problem);
        }

        $this->log('A watermark run started.', ['action' => $action, 'pages' => $plan['pages']]);

        return $run;
    }

    /**
     * Goes on with an unfinished run, also in place of a batch that is at work:
     * that one stops at its next page.
     *
     * @throws RunRefused
     */
    public function resume(): WatermarkRun
    {
        $run = WatermarkRun::current();

        if ($run === null || ! $run->unfinished()) {
            throw new RunRefused('There is nothing to resume.');
        }
        if ($problem = $this->conflict(starting: true)) {
            throw new RunRefused($problem);
        }

        return $run->change(fn (array $values): ?array => in_array($values['status'], [WatermarkRun::DONE, WatermarkRun::CANCELLED], true) ? null : [
            ...$values, 'status' => WatermarkRun::RUNNING, 'token' => $this->newToken(), 'queued_at' => time(), 'message' => null,
        ]) ?? throw new RunRefused('There is nothing to resume.');
    }

    /** It stops after the page it is on. */
    public function pause(): void
    {
        WatermarkRun::current()?->change(fn (array $values): ?array => $values['status'] === WatermarkRun::RUNNING
            ? ['status' => WatermarkRun::PAUSED] + $values : null);
    }

    /** It stops after the page it is on. The pages done so far stay as they are now. */
    public function cancel(): void
    {
        WatermarkRun::current()?->change(fn (array $values): ?array => in_array($values['status'], [WatermarkRun::DONE, WatermarkRun::CANCELLED], true)
            ? null : ['status' => WatermarkRun::CANCELLED, 'message' => null, 'finished_at' => time()] + $values);
    }

    /** A batch that could not go on, as its job says. */
    public function stop(string $token, string $message): void
    {
        $run = WatermarkRun::current();

        if ($run?->runs($token)) {
            $this->end($run, WatermarkRun::STOPPED, $message);
        }
    }

    /**
     * One batch: works until this time, as microtime(true) counts, and says
     * whether there is more to do.
     *
     * @throws RunRefused when another batch is still at work
     */
    public function work(string $token, float $until): bool
    {
        if (! WatermarkRun::current()?->runs($token)) {
            return false;
        }

        return $this->alone(function () use ($token, $until): bool {
            try {
                return $this->batch($token, $until);
            } catch (MediaWritesFrozen $frozen) {
                $this->stop($token, $frozen->getMessage());

                return false;
            } finally {
                $this->discardOld(all: true);
            }
        });
    }

    /**
     * Marks pages that an upload or import had no time for.
     *
     * @param  list<int>  $ids
     * @return list<int> those still to do
     *
     * @throws RunRefused when another batch is at work
     * @throws MediaWritesFrozen
     */
    public function markLate(array $ids, float $until): array
    {
        return $this->alone(function () use ($ids, $until): array {
            // Looked at with the lock held, which is what a backup looks at.
            if ($problem = $this->siteIsBusy()) {
                throw new RunRefused($problem, busy: true);
            }

            while ($ids !== [] && microtime(true) < $until) {
                $mark = $this->watermark->mark();

                if ($mark === null || $this->markProblem($mark) || $this->spaceProblem(0, $this->freeBytes())) {
                    return [];
                }
                if ($page = Page::query()->whereNull('mark')->find(array_shift($ids))) {
                    $this->attempt($page, $mark);
                }
            }

            return $ids;
        });
    }

    /**
     * The last run and what is left of it, for the panel and the command.
     *
     * @return array<string, mixed>|null
     */
    public function status(): ?array
    {
        if (! $run = WatermarkRun::current()) {
            return null;
        }

        $total = (int) $run->get('total');
        $left = $run->unfinished() ? min($total, $this->remaining($run)->count()) : 0;
        $queued = $run->is(WatermarkRun::RUNNING) && (int) $run->get('seen_at') < (int) $run->get('queued_at');

        return [
            'action' => $run->get('action'),
            'status' => match (true) {
                $run->stalled() => 'stalled',
                $queued => 'queued',
                default => $run->get('status'),
            },
            'unfinished' => $run->unfinished(),
            // Paused or cancelled, with the page at hand still to be counted.
            'finishing_page' => ! $run->is(WatermarkRun::RUNNING) && $run->get('at') !== null && time() - (int) $run->get('seen_at') < 60,
            'total' => $total,
            'left' => $left,
            'changed' => (int) $run->get('changed'),
            'skipped' => (int) $run->get('skipped'),
            'list' => (array) $run->get('list'),
            'message' => $run->get('message'),
            'queued_for' => $queued ? time() - (int) $run->get('queued_at') : 0,
            'finished_at' => $run->get('finished_at'),
        ];
    }

    /**
     * The pages in a run's list, by where a person finds them; those deleted since are left out.
     *
     * @param  list<array{page: int, reason: string}>  $list
     * @return list<array{label: string, reason: string}>
     */
    public static function named(array $list): array
    {
        $pages = Page::query()->with('chapter.series')->findMany(array_column($list, 'page'))->keyBy('id');

        return array_values(array_filter(array_map(function (array $entry) use ($pages): ?array {
            $page = $pages->get($entry['page']);

            return $page?->chapter?->series === null ? null : [
                'label' => $page->chapter->fullName().', page '.$page->sort_order,
                'reason' => $entry['reason'],
            ];
        }, $list)));
    }

    private function batch(string $token, float $until): bool
    {
        if (! $run = $this->enter($token)) {
            return false;
        }

        $mark = $run->get('mark') === null ? null : $this->watermark->mark();
        $cursor = (int) $run->get('cursor');
        $settle = fn (array $values): array => $values;

        for ($done = 0; ; $done++) {
            // At least one page, however long it took to begin.
            $late = $done > 0 && microtime(true) >= $until;
            $page = $late ? null : $this->remaining($run, $cursor)->orderBy('id')->first();

            // One write for each page: what became of the last one, and which is
            // next. A worker killed now leaves `at` behind, and enter() finds it.
            // Taken over meanwhile, its last page counts all the same: the next batch
            // waits for this one to let go of the lock.
            $run = $run->change(function (array $values) use ($token, $settle, $page): array {
                $values = $settle($values);
                $goesOn = $values['token'] === $token && $values['status'] === WatermarkRun::RUNNING;

                return ['at' => $goesOn ? $page?->getKey() : null, 'seen_at' => time()] + $values;
            });

            if ($run?->get('token') !== $token) {
                return false;
            }
            // With no page left there is nothing to pause.
            if ($page === null && ! $late && $run->is(WatermarkRun::RUNNING, WatermarkRun::PAUSED)) {
                break;
            }
            if (! $run->runs($token)) {
                return false;
            }
            if ($late || $this->watermarkChanged($run)) {
                return true;
            }
            if ($run->get('mark') !== null && $problem = $this->spaceProblem(0, $this->freeBytes())) {
                $this->stop($token, $problem);

                return false;
            }

            $settle = $this->settling($page, $this->attempt($page, $mark));
            $cursor = $page->getKey();
            $this->discardOld();
        }

        $this->finish($run, $token);

        return false;
    }

    /** The run, if this batch may work on it, after a look at what has changed since the last one. */
    private function enter(string $token): ?WatermarkRun
    {
        $run = WatermarkRun::current();

        if (! $run?->runs($token)) {
            return null;
        }

        $mark = $this->watermark->mark();

        if ($run->get('action') === WatermarkRun::APPLY && $mark === null) {
            $this->end($run, WatermarkRun::CANCELLED, 'The watermark was turned off, so no more pages are marked. Those marked so far stay marked.');

            return null;
        }
        if ($this->watermarkChanged($run)) {
            $start = $this->fromTheStart($mark?->fingerprint());
            $run = $run->change(fn (array $values): array => $start + ['at' => null, 'died' => 0, 'changed' => 0, 'skipped' => 0, 'list' => [], 'failing' => 0] + $values);
        }
        // The last batch was killed at this page. Once can be a restart; twice is the page.
        if ($run?->get('at') !== null) {
            $at = (int) $run->get('at');
            $saved = ! $this->remaining($run)->whereKey($at)->exists();
            $counts = $saved && Page::query()->whereKey($at)->exists() ? 1 : 0;
            $run = $run->change(fn (array $values): array => match (true) {
                // It was saved, or deleted, and only not counted yet.
                $saved => ['at' => null, 'died' => 0, 'cursor' => $at, 'changed' => $values['changed'] + $counts] + $values,
                $values['died'] === 0 => ['at' => null, 'died' => 1] + $values,
                default => ['died' => 0] + $this->listed(['at' => null, 'cursor' => $at] + $values, $at, 'The server stopped twice at this page.'),
            });
        }
        if ($run === null) {
            return null;
        }

        $problem = $this->conflict(starting: false);

        if ($problem === null && $run->get('mark') !== null) {
            $problem = $this->markProblem($mark) ?? $this->spaceProblem($this->bytesFor($this->remaining($run)), $this->freeBytes());
        }
        if ($problem !== null) {
            $this->end($run, WatermarkRun::STOPPED, $problem);

            return null;
        }

        return $run;
    }

    private function attempt(Page $page, ?Mark $mark): MarkResult
    {
        $old = function (string $path): void {
            $this->old[] = [$path, microtime(true)];
        };

        for ($attempt = 1; ; $attempt++) {
            try {
                $result = $mark === null ? $this->pages->remove($page, $old) : $this->pages->apply($page, $mark, $old);

                // Changed at that very moment: its new image needs the same.
                if ($result->outcome !== MarkOutcome::Superseded || $attempt === 3 || ! Page::query()->whereKey($page->getKey())->exists()) {
                    return $result;
                }
            } catch (MediaWritesFrozen $frozen) {
                throw $frozen;
            } catch (Throwable $exception) {
                if ($attempt === 3) {
                    rescue(fn () => report($exception), report: false);

                    return new MarkResult(MarkOutcome::Failed, 'Its files could not be read or stored. The log says more.');
                }

                Sleep::for($attempt)->seconds();
            }
        }
    }

    /**
     * What a page adds to the record. After several failures in a row it looks
     * at the storage. If that works, the trouble is with those pages, and the
     * run goes on. If not, it stops, with its place set back to the first.
     *
     * @return Closure(array<string, mixed>): array<string, mixed>
     */
    private function settling(Page $page, MarkResult $result): Closure
    {
        $works = null;

        return function (array $values) use ($page, $result, &$works): array {
            $before = $values['cursor'];
            $values = ['cursor' => $page->getKey(), 'died' => 0] + $values;

            if ($result->outcome === MarkOutcome::Skipped) {
                $values = $this->listed($values, $page->getKey(), (string) $result->reason);
            }
            if ($result->outcome !== MarkOutcome::Failed) {
                $done = in_array($result->outcome, [MarkOutcome::Marked, MarkOutcome::Removed], true);

                return ['failing' => 0, 'changed' => $values['changed'] + ($done ? 1 : 0)] + $values;
            }

            $values = $this->listed($values, $page->getKey(), (string) $result->reason);
            $values = ['failing' => $values['failing'] + 1, 'failing_from' => $values['failing'] === 0 ? $before : $values['failing_from']] + $values;

            if ($values['failing'] < self::FAILING || $values['status'] !== WatermarkRun::RUNNING) {
                return $values;
            }
            if ($works ??= $this->storageWorks()) {
                return ['failing' => 0] + $values;
            }

            return [
                'status' => WatermarkRun::STOPPED,
                'message' => 'The media storage could not be read or written, so this stopped. Check the storage and the log, then resume.',
                'cursor' => $values['failing_from'],
                'skipped' => $values['skipped'] - self::FAILING,
                'list' => array_values(array_filter($values['list'], fn (array $entry): bool => $entry['page'] <= $values['failing_from'])),
                'failing' => 0,
            ] + $values;
        };
    }

    /** Whether the storage takes a file the size of a page and gives it back. */
    private function storageWorks(): bool
    {
        $path = Watermark::DIRECTORY.'/check-'.$this->newToken().'.tmp';
        $bytes = random_bytes(256 * 1024);

        return (bool) rescue(function () use ($path, $bytes): bool {
            $disk = Storage::disk('media');

            try {
                return $disk->put($path, $bytes) && $disk->get($path) === $bytes;
            } finally {
                $disk->delete($path);
            }
        }, false, report: false);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function listed(array $values, int $page, string $reason): array
    {
        return [
            'skipped' => $values['skipped'] + 1,
            'list' => count($values['list']) < WatermarkRun::LISTED ? [...$values['list'], ['page' => $page, 'reason' => $reason]] : $values['list'],
        ] + $values;
    }

    private function finish(WatermarkRun $run, string $token): void
    {
        $this->discardOld(all: true);

        try {
            $this->strays->delete(fn () => $run->change(fn (array $values): ?array => $values['token'] === $token ? ['seen_at' => time()] + $values : null));
        } catch (Throwable $exception) {
            // Files too many are no reason to call the pages unfinished.
            rescue(fn () => report($exception), report: false);
        }

        if ($run = $this->end($run, WatermarkRun::DONE)) {
            Hook::doActionSafely('watermark.finished', $run->get('action'), (int) $run->get('changed'), (int) $run->get('skipped'));
        }
    }

    /** Only for the batch, or the start, that the run belongs to: somebody may have taken it over. */
    private function end(WatermarkRun $run, string $status, ?string $message = null): ?WatermarkRun
    {
        $from = $status === WatermarkRun::DONE ? [WatermarkRun::RUNNING, WatermarkRun::PAUSED] : [WatermarkRun::RUNNING];
        $ended = $run->change(fn (array $values): ?array => $values['token'] === $run->get('token') && in_array($values['status'], $from, true) ? [
            'status' => $status, 'message' => $message, 'at' => null, 'finished_at' => $status === WatermarkRun::STOPPED ? null : time(),
        ] + $values : null);

        if ($ended !== null) {
            $this->log('A watermark run ended.', ['action' => $run->get('action'), 'status' => $status, 'message' => $message,
                'changed' => $ended->get('changed'), 'skipped' => $ended->get('skipped')]);
        }

        return $ended;
    }

    /** @return array{mark: ?string, total: int, cursor: int, last_id: int} */
    private function fromTheStart(?string $target): array
    {
        return [
            'mark' => $target,
            'total' => $this->differing($target)->count(),
            'cursor' => 0,
            // Later pages come with the mark as it is set, or without one.
            'last_id' => (int) Page::query()->max('id'),
        ];
    }

    private function watermarkChanged(WatermarkRun $run): bool
    {
        return $run->get('action') === WatermarkRun::APPLY && $run->get('mark') !== $this->watermark->mark()?->fingerprint();
    }

    /** @return Builder<Page> */
    private function remaining(WatermarkRun $run, ?int $after = null): Builder
    {
        return $this->differing($run->get('mark'))
            ->where('id', '>', $after ?? (int) $run->get('cursor'))
            ->where('id', '<=', (int) $run->get('last_id'));
    }

    /** @return Builder<Page> the pages that do not carry this mark, or that carry any when it is null */
    private function differing(?string $target): Builder
    {
        return $target === null
            ? Page::query()->whereNotNull('mark')
            : Page::query()->where(fn (Builder $query) => $query->whereNull('mark')->orWhere('mark', '!=', $target));
    }

    /**
     * About what the marked copies will take: as much as the originals. A page
     * with an earlier mark already has its two files.
     *
     * @param  Builder<Page>  $pages
     */
    private function bytesFor(Builder $pages): int
    {
        return (int) $pages->whereNull('mark')->sum('file_size');
    }

    private function markProblem(Mark $mark): ?string
    {
        return $this->stamper->problemWith($mark->kind) ?? match (true) {
            $mark->kind !== Mark::LOGO => null,
            rescue(fn (): bool => Storage::disk('media')->exists($mark->content), report: false) === true => null,
            default => 'The watermark logo cannot be read. Check the storage, or upload it again.',
        };
    }

    private function spaceProblem(int $bytes, ?int $free): ?string
    {
        return $free === null || $free >= $bytes + self::RESERVE ? null : sprintf(
            'There is not enough free disk space: about %s is needed, and %s is free.',
            Number::fileSize($bytes + self::RESERVE, 1), Number::fileSize($free, 1),
        );
    }

    /** Null in a bucket, and where PHP cannot tell. */
    protected function freeBytes(): ?int
    {
        $media = app(MediaStorage::class);

        return $media->isLocal() ? CliFacts::freeBytes(Storage::disk('media')->path('')) : null;
    }

    /** Other work on the whole site, which this never runs beside. */
    private function conflict(bool $starting): ?string
    {
        $move = MediaMigrationState::current();

        return match (true) {
            $move !== null && ! $move->finished() => 'Media is moving to new storage. Finish or cancel the move first (Settings → Media & Storage).',
            ($problem = $this->siteIsBusy()) !== null => $problem,
            $starting && SeriesArchiveImport::anyRunning() => 'An archive import is running. Try again when it has finished.',
            default => null,
        };
    }

    private function siteIsBusy(): ?string
    {
        return match (true) {
            $this->updates->current() !== null => 'KomaEngine is being updated. Try again when the update has finished.',
            app()->isDownForMaintenance() => 'The site is in maintenance mode, as it is during a backup. Try again when it is back.',
            default => null,
        };
    }

    /**
     * Marked copies that no page shows any more go a few seconds later: a reader
     * may have been told of one just before.
     */
    private function discardOld(bool $all = false): void
    {
        $grace = (int) config('koma.watermark.grace_seconds', 5);

        while ($this->old !== []) {
            [$path, $since] = $this->old[0];
            $wait = $since + $grace - microtime(true);

            if ($wait > 0) {
                if (! $all) {
                    return;
                }

                Sleep::for((int) ceil($wait * 1000))->milliseconds();
            }

            array_shift($this->old);
            $this->pages->delete($path);
        }
    }

    /**
     * One batch at a time. The lock is the operating system's, so a killed
     * worker never leaves it held.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function alone(Closure $work): mixed
    {
        $file = self::lockFile();
        // Reading is enough to lock it, for when another user's command made it.
        $handle = @fopen($file, 'c') ?: @fopen($file, 'r')
            ?: throw new RuntimeException('storage/app/watermark.lock could not be opened.');

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                throw new RunRefused('Another batch is still at work. Try again in a moment.', busy: true);
            }

            return $work();
        } finally {
            fclose($handle);
        }
    }

    private static function lockFile(): string
    {
        return storage_path('app/watermark.lock');
    }

    /** @param  array<string, mixed>  $context */
    private function log(string $message, array $context): void
    {
        rescue(fn () => Log::info($message, $context), report: false);
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(8));
    }
}
