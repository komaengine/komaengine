<?php

namespace App\Media\Migration;

use App\Engine\Settings\Settings;
use App\Models\Setting;
use Throwable;

/**
 * The site's media migration, one at a time, kept in the settings table as
 * media_migration: its id, direction, phase, counts and bytes, start and
 * update times, whether it holds the write freeze, and the last error code
 * with its fixed message.
 * The two sides are recorded only as MediaStorage::describe() gives them,
 * never with a credential. Per-object progress is in the journal
 * (MediaMigrationJournal), not here.
 *
 * Reads go straight to the database, not through the settings cache, so a
 * writer in another process always sees the freeze as it is now.
 */
final class MediaMigrationState
{
    public const SETTING = 'media_migration';

    /** In order. A run stops early only at switch, to wait for the environment. */
    public const PHASES = ['plan', 'copy', 'freeze', 'delta', 'verify', 'switch', 'restart', 'unfreeze', 'completed'];

    /** Phases before the site uses the target; --abort is possible in these. */
    public const BEFORE_SWITCH = ['plan', 'copy', 'freeze', 'delta', 'verify', 'switch'];

    /** @param  array<string, mixed>  $values */
    private function __construct(private array $values) {}

    /** The recorded migration, or null when there is none (or no settings table yet). */
    public static function current(): ?self
    {
        try {
            $stored = Setting::query()->where('key', self::SETTING)->value('value');
        } catch (Throwable $exception) {
            // Before the migrations run there is no table, and so no freeze.
            if (! app(Settings::class)->available()) {
                return null;
            }

            throw $exception;
        }

        $values = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($values) && is_string($values['id'] ?? null) ? new self($values) : null;
    }

    /** @param  array<string, mixed>  $values */
    public static function begin(array $values): self
    {
        $now = time();

        return new self($values + [
            'id' => date('Ymd-His', $now).'-'.bin2hex(random_bytes(4)),
            'phase' => 'plan',
            'frozen_at' => null,
            'waiting' => false,
            'objects' => 0,
            'bytes' => 0,
            'copied' => 0,
            'copied_bytes' => 0,
            'removed' => 0,
            'verified' => 0,
            'verified_bytes' => 0,
            'references' => 0,
            'missing_references' => 0,
            'verify_round' => 0,
            'delta_rounds' => 0,
            'pruned' => 0,
            'pruned_bytes' => 0,
            'pruned_at' => null,
            'started_at' => $now,
            'updated_at' => $now,
            'switched_at' => null,
            'finished_at' => null,
            'error' => null,
            'error_message' => null,
        ]);
    }

    public function id(): string
    {
        return (string) $this->values['id'];
    }

    /** bucket or local: where media goes. */
    public function direction(): string
    {
        return (string) ($this->values['direction'] ?? '');
    }

    /** Where media comes from: the other kind. */
    public function sourceKind(): string
    {
        return $this->direction() === MediaSide::BUCKET ? MediaSide::LOCAL : MediaSide::BUCKET;
    }

    public function phase(): string
    {
        return (string) ($this->values['phase'] ?? 'plan');
    }

    public function finished(): bool
    {
        return in_array($this->phase(), ['completed', 'aborted'], true);
    }

    public function frozenAt(): ?int
    {
        return is_int($this->values['frozen_at'] ?? null) ? $this->values['frozen_at'] : null;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    /** @param  array<string, mixed>  $changes */
    public function set(array $changes): self
    {
        $this->values = array_replace($this->values, $changes, ['updated_at' => time()]);

        return $this;
    }

    /** Adds to counters. @param  array<string, int>  $amounts */
    public function add(array $amounts): self
    {
        foreach ($amounts as $key => $amount) {
            $amounts[$key] = (int) ($this->values[$key] ?? 0) + $amount;
        }

        return $this->set($amounts);
    }

    public function save(): void
    {
        app(Settings::class)->set(self::SETTING, $this->values);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->values;
    }
}
