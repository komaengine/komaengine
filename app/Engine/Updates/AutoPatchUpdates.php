<?php

namespace App\Engine\Updates;

use App\Engine\Settings\Settings;
use Illuminate\Support\Facades\Log;

/**
 * Automatic patch updates (C7; owner decision 1, O4). Off by default. When an
 * administrator turns them on, the scheduler requests an update at 03:00 in
 * the site's time zone to a newer patch release of the installed
 * major.minor (1.3.0 → 1.3.1, never 1.4.0 or 2.0.0), through the same
 * updater, checks, and rollback as Update now.
 *
 * It makes no request of its own: it reads the manifest the daily update
 * check verified. It runs only while update checks are on and one-click
 * updates are allowed (KOMA_SELF_UPDATE). Each version is tried once: after
 * an automatic attempt at a version, whatever its outcome, that version is
 * not requested automatically again until an administrator clicks Update
 * now for it.
 */
class AutoPatchUpdates
{
    public const SETTING = 'auto_update_patches';

    /** The id of the automatic update an administrator dismissed from the dashboard. */
    public const SEEN_SETTING = 'auto_update_seen';

    public const REQUESTED_BY = 'automatic';

    /** When the scheduler runs it, in config('app.timezone') (O4). */
    public const AT = '03:00';

    public function __construct(
        private Settings $settings,
        private UpdateCheck $checks,
        private CoreUpdateEligibility $eligibility,
        private CoreUpdateFeed $feed,
        private UpdateState $state,
        private CoreUpdater $updater,
    ) {}

    /** Whether the administrator turned them on. */
    public function on(): bool
    {
        return (bool) $this->settings->get(self::SETTING, false);
    }

    /** Whether they run: turned on, update checks on, and one-click updates allowed. */
    public function enabled(): bool
    {
        return $this->on() && $this->checks->enabled() && (bool) config('koma.updates.self_update_allowed', true);
    }

    /**
     * Whether the setting is offered: update checks are on and every
     * condition for a one-click update holds.
     *
     * @param  array<string, mixed>|null  $evaluation  CoreUpdateEligibility::evaluate()'s result, if already made
     */
    public function available(?array $evaluation = null): bool
    {
        $evaluation ??= $this->eligibility->evaluate($this->eligibility->storedWebFacts());

        return $this->checks->enabled() && $evaluation['mode'] === 'self' && $evaluation['eligible'];
    }

    public function turnOn(): void
    {
        $this->settings->set(self::SETTING, true);
    }

    public function turnOff(): void
    {
        $this->settings->set(self::SETTING, false);
    }

    /** Whether $candidate is a later patch of $installed's major.minor. */
    public static function isPatchOf(string $candidate, string $installed): bool
    {
        if (preg_match('/\A(\d+)\.(\d+)\.(\d+)\z/D', $candidate, $offer) !== 1
            || preg_match('/\A(\d+)\.(\d+)\.(\d+)/', $installed, $current) !== 1) {
            return false;
        }

        return (int) $offer[1] === (int) $current[1] && (int) $offer[2] === (int) $current[2] && (int) $offer[3] > (int) $current[3];
    }

    /** The patch release the verified manifest offers, if it is one. */
    public function patchOnOffer(): ?string
    {
        $version = $this->feed->manifest()['version'] ?? null;

        return is_string($version) && self::isPatchOf($version, (string) config('koma.version')) ? $version : null;
    }

    /**
     * Whether $version was already tried automatically since an
     * administrator last clicked Update now for it: the latest update to it
     * was automatic.
     */
    public function attempted(string $version): bool
    {
        foreach ($this->state->history(PHP_INT_MAX) as $record) {
            if (($record['to'] ?? null) === $version) {
                return ($record['requested_by'] ?? null) === self::REQUESTED_BY;
            }
        }

        return false;
    }

    /**
     * The scheduler's run at the O4 hour: request the update to the patch
     * release on offer if everything allows it. Returns why it did nothing,
     * or that it asked; null when it is off.
     */
    public function run(): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        $version = $this->patchOnOffer();
        $outcome = match (true) {
            $version === null => 'No newer patch release is on offer.',
            $this->attempted($version) => "{$version} was already tried automatically.",
            $this->state->read() !== null && ! UpdateState::ended($this->state->read()) => 'An update is already under way.',
            ! $this->eligibility->readyToUpdate($this->eligibility->storedWebFacts()) => 'This site cannot update itself now; see the checklist on Updates.',
            default => null,
        };

        if ($outcome === null) {
            try {
                $state = $this->updater->request(self::REQUESTED_BY);
                $outcome = "Requested the automatic update to {$state['to']}.";
            } catch (CoreUpdateException $exception) {
                $outcome = $exception->getMessage();
            }
        }

        Log::info('Automatic patch updates: '.$outcome);

        return $outcome;
    }

    /**
     * The last automatic update, once ended, unless an administrator
     * dismissed it from the dashboard. A cancelled one is not shown: an
     * administrator cancelled it.
     *
     * @return array<string, mixed>|null
     */
    public function unseenOutcome(): ?array
    {
        $last = $this->state->read();

        if ($last === null || ($last['requested_by'] ?? null) !== self::REQUESTED_BY || ! UpdateState::ended($last)
            || ($last['phase'] ?? null) === 'cancelled') {
            return null;
        }

        return $this->settings->get(self::SEEN_SETTING) === $last['id'] ? null : $last;
    }

    public function dismiss(string $id): void
    {
        $this->settings->set(self::SEEN_SETTING, $id);
    }
}
