<?php

namespace App\Media\Watermark;

use App\Engine\Settings\Settings;
use App\Models\Setting;
use Closure;
use RuntimeException;
use Throwable;

/**
 * The run that marks, or unmarks, the pages already on the site: one at a time,
 * kept in the settings table as `watermark_run`.
 *
 * A batch and the administrator write to it at the same moment, so it changes
 * only by comparing with what was read (change()): a Pause is never lost to a
 * batch that saves its progress. Reads and writes go straight to the database,
 * because a write for each page would otherwise empty the settings cache that
 * every visitor's request uses.
 */
final class WatermarkRun
{
    public const SETTING = 'watermark_run';

    public const APPLY = 'apply';

    public const REMOVE = 'remove';

    public const RUNNING = 'running';

    public const PAUSED = 'paused';

    /** It met a problem that the administrator has to solve. */
    public const STOPPED = 'stopped';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    /** Seconds without a sign of life before a run counts as stalled. */
    public const STALL_AFTER = 180;

    /** Pages named in the list of those that could not be done; all are counted. */
    public const LISTED = 50;

    /** For a media move, an update, and a site backup. */
    public const REFUSAL = 'The watermark is being added to or removed from the pages on this site. Wait until it is finished, or pause it under Settings → Media & Storage → Watermark, then try again.';

    /** @param  array<string, mixed>  $values */
    private function __construct(private readonly array $values, private readonly string $stored) {}

    public static function current(): ?self
    {
        try {
            $stored = Setting::query()->where('key', self::SETTING)->value('value');
        } catch (Throwable $exception) {
            // Before the migrations have run there is no table, and so no run.
            if (! app(Settings::class)->available()) {
                return null;
            }

            throw $exception;
        }

        $values = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($values) && is_string($values['id'] ?? null) ? new self($values, $stored) : null;
    }

    /** Whether one is at work now. A stalled one is not; its batches look around before they go on. */
    public static function active(): bool
    {
        return self::current()?->isActive() ?? false;
    }

    private function isActive(): bool
    {
        return $this->is(self::RUNNING) && ! $this->stalled();
    }

    /**
     * Records a new run in place of the last one.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws RunRefused when somebody else did at the same moment
     */
    public static function begin(array $values): self
    {
        $previous = self::current();

        if ($previous?->isActive()) {
            throw new RunRefused('It is running already.');
        }

        $values += [
            'id' => bin2hex(random_bytes(8)),
            'status' => self::RUNNING,
            'cursor' => 0,
            'at' => null,
            'died' => 0,
            'changed' => 0,
            'skipped' => 0,
            'list' => [],
            'failing' => 0,
            'failing_from' => 0,
            'message' => null,
            'started_at' => time(),
            'seen_at' => null,
            'finished_at' => null,
        ];
        $stored = self::encode($values);
        $now = now();

        $saved = $previous === null
            ? Setting::query()->insertOrIgnore(['key' => self::SETTING, 'value' => $stored, 'created_at' => $now, 'updated_at' => $now])
            : self::replace($previous->stored, $stored);

        return $saved === 1 ? new self($values, $stored) : throw new RunRefused('Someone else has just started this.');
    }

    /**
     * Changes the record as it is now, not as it was read. The callback may be
     * asked again when somebody else was faster; null leaves the record alone.
     *
     * @param  Closure(array<string, mixed>): ?array<string, mixed>  $change
     */
    public function change(Closure $change): ?self
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $now = self::current();

            if ($now === null || $now->values['id'] !== $this->values['id'] || ! $values = $change($now->values)) {
                return null;
            }

            $stored = self::encode($values);

            if ($stored === $now->stored || self::replace($now->stored, $stored) === 1) {
                return new self($values, $stored);
            }

            usleep(random_int(1000, 10000));
        }

        throw new RuntimeException('The progress of the watermark run could not be saved.');
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function is(string ...$statuses): bool
    {
        return in_array($this->values['status'] ?? null, $statuses, true);
    }

    /** Still to be finished, though it may be waiting for someone. */
    public function unfinished(): bool
    {
        return $this->is(self::RUNNING, self::PAUSED, self::STOPPED);
    }

    /** Whether a batch with this token may work on it. */
    public function runs(string $token): bool
    {
        return $this->is(self::RUNNING) && $this->get('token') === $token;
    }

    public function stalled(): bool
    {
        return $this->is(self::RUNNING) && time() - max((int) $this->get('seen_at'), (int) $this->get('queued_at')) > self::STALL_AFTER;
    }

    private static function replace(string $from, string $to): int
    {
        return Setting::query()->where('key', self::SETTING)->where('value', $from)
            ->update(['value' => $to, 'updated_at' => now()]);
    }

    /** @param  array<string, mixed>  $values */
    private static function encode(array $values): string
    {
        return json_encode($values, JSON_THROW_ON_ERROR);
    }
}
