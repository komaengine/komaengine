<?php

namespace App\Engine\Updates;

use Carbon\CarbonImmutable;

/**
 * Plain words for an update's state on the Updates page: a headline for its
 * phase, a line on what happens next, and a sentence for each journal step.
 */
final class UpdateProgress
{
    private const STEPS = [
        'requested' => 'Update requested',
        'resumed' => 'Carried on after a run was cut off',
        'staging' => 'Started getting the new version ready',
        'checked' => 'Checked again that this site can update and that the release is verified',
        'downloaded' => 'Downloaded the release and checked its signed fingerprint',
        'extracting' => 'Unpacking it beside the site',
        'extracted' => 'Unpacked',
        'verified' => 'Checked every file of the new version',
        'planned' => 'Listed your own files to copy across',
        'staged' => 'Ready to switch',
        'cancelled' => 'Cancelled',
        'failed' => 'Stopped, and everything was put back',
        'switching' => 'Started switching to the new version',
        'checked_again' => 'Checked everything again',
        'queue_restart' => 'Asked queue workers to restart',
        'maintenance_on' => 'Put the site into maintenance',
        'snapshot' => 'Copying the database',
        'snapshot_taken' => 'Copied the database',
        'carrying' => 'Copying your own files into the new version',
        'carried' => 'Copied your own files',
        'moving_storage' => 'Moving uploads and storage to the new version',
        'storage_moved' => 'Moved uploads and storage',
        'moving_database' => 'Moving the database file',
        'database_moved' => 'Moved the database file',
        'renaming_site' => 'Setting the old version aside',
        'renaming_new' => 'Putting the new version in place',
        'switched' => 'The new version is in place',
        'finishing' => 'Started finishing in the new version',
        'clearing_caches' => 'Clearing caches',
        'linking_storage' => 'Linking public files',
        'migrating' => 'Updating the database',
        'protecting_media' => 'Checking that media stays protected',
        'checking' => 'Running the health check',
        'done' => 'Done, and maintenance is off',
        'rolling_back' => 'Rolling back',
        'restoring_database' => 'Putting the database copy back',
        'database_restored' => 'Put the database copy back',
        'returning_storage' => 'Moving uploads and storage back',
        'returning_database' => 'Moving the database file back',
        'renaming_failed' => 'Setting the new version aside',
        'renaming_previous' => 'Putting the previous version back',
        'rolled_back' => 'The previous version is back',
        'rolled_back_by_guard' => 'The previous version is back: the new one could not start',
        'reported' => 'Maintenance is off; the previous version runs again',
        'rollback_stopped' => 'Rolling back stopped; the site stays in maintenance',
    ];

    /** Staging's steps in the order it journals them; the switch and the finish follow. */
    private const STAGE_STEPS = ['requested', 'staging', 'checked', 'downloaded', 'extracting', 'extracted', 'verified', 'planned', 'staged'];

    /**
     * How far an update under way is, for the progress bar: the furthest
     * step it has reached along its path, as a percentage. A rollback has a
     * path of its own and starts again from zero.
     *
     * @param  array<string, mixed>  $state
     * @return array{percent: int, rolling_back: bool}
     */
    public static function progress(array $state): array
    {
        $back = in_array($state['phase'] ?? null, ['rolling_back', 'rolled_back'], true);
        $path = $back
            ? [...CoreUpdater::ROLLBACK_STEPS, 'reported']
            : [...self::STAGE_STEPS, ...CoreUpdater::SWITCH_STEPS, ...CoreUpdater::FINISH_STEPS, 'done'];
        $reached = collect($state['journal'] ?? [])
            ->map(fn ($entry) => ($entry['step'] ?? null) === 'rolled_back_by_guard' ? 'rolled_back' : ($entry['step'] ?? null))
            ->map(fn ($step) => array_search($step, $path, true))
            ->reject(fn ($position) => $position === false)
            ->max();

        return ['percent' => $reached === null ? 0 : (int) round($reached / (count($path) - 1) * 100), 'rolling_back' => $back];
    }

    /** The sentence for one journal step. */
    public static function step(string $step): string
    {
        return self::STEPS[$step] ?? str_replace('_', ' ', ucfirst($step));
    }

    /**
     * The headline and the line under it for an update's state.
     *
     * @param  array<string, mixed>  $state
     * @return array{title: string, detail: string}
     */
    public static function summary(array $state): array
    {
        $from = (string) ($state['from'] ?? '?');
        $to = (string) ($state['to'] ?? '?');
        $phase = $state['phase'] ?? null;
        $last = collect($state['journal'] ?? [])->pluck('step')->reject(fn ($step) => $step === 'resumed')->last();

        return match (true) {
            $phase === 'requested' => ['title' => "Update to {$to} requested",
                'detail' => 'The scheduler starts it within a minute. Each step runs about a minute after the one before.'],
            $phase === 'staging' => ['title' => "Getting {$to} ready",
                'detail' => 'Downloading the release and checking every file beside the site. The site keeps running.'],
            $phase === 'staged' => ['title' => "{$to} is ready",
                'detail' => 'On the next scheduler run, within a minute, the site goes into maintenance and switches to it. You can still cancel.'],
            $phase === 'switching' && $last === 'switched' => ['title' => "Finishing the update to {$to}",
                'detail' => 'The new version is in place. Next it updates the database and checks the site, then maintenance ends.'],
            $phase === 'switching' => ['title' => "Switching to {$to}",
                'detail' => 'The site is in maintenance; you can still see it. This usually takes a minute or two.'],
            $phase === 'finishing' => ['title' => "Finishing the update to {$to}",
                'detail' => 'Updating the database and checking the site in the new version. Maintenance ends when it passes.'],
            $phase === 'rolling_back' && $last === 'rollback_stopped' => ['title' => 'Rolling back stopped',
                'detail' => 'The site stays in maintenance until it is finished by hand. See "Finish or undo an update by hand" in the recovery guide.'],
            $phase === 'rolling_back' => ['title' => "Rolling back to {$from}",
                'detail' => "{$to} did not pass its checks, so the previous version is being put back."],
            $phase === 'rolled_back' && ($state['reported'] ?? true) === false => ['title' => "Back on {$from}",
                'detail' => 'The previous version is back. On its next run it checks the site and ends maintenance.'],
            $phase === 'rolled_back' => ['title' => "The update to {$to} was rolled back",
                'detail' => "This site runs {$from} again."],
            $phase === 'done' => ['title' => "Updated to {$to}", 'detail' => "This site was updated from {$from}."],
            $phase === 'cancelled' => ['title' => "The update to {$to} was cancelled", 'detail' => 'Nothing on the site changed.'],
            $phase === 'failed' => ['title' => "The update to {$to} did not go ahead",
                'detail' => 'Everything it had done was put back, and the site runs '.$from.'.'],
            default => ['title' => "Update to {$to}", 'detail' => ''],
        };
    }

    /** A one-word outcome for the history list. @param  array<string, mixed>  $state */
    public static function outcome(array $state): string
    {
        return match ($state['phase'] ?? null) {
            'done' => 'Updated',
            'rolled_back' => 'Rolled back',
            'failed' => 'Did not go ahead',
            'cancelled' => 'Cancelled',
            default => 'In progress',
        };
    }

    /** When an update's last step was journaled. @param  array<string, mixed>  $state */
    public static function lastAt(array $state): ?CarbonImmutable
    {
        $at = collect($state['journal'] ?? [])->last()['at'] ?? null;

        return is_string($at) ? CarbonImmutable::parse($at) : null;
    }

    /**
     * How long the previous version of a finished update is kept at least:
     * 14 days from the day it finished (D8, O5).
     *
     * @param  array<string, mixed>  $state
     */
    public static function previousKeptUntil(array $state): ?CarbonImmutable
    {
        return ($state['phase'] ?? null) === 'done' ? self::lastAt($state)?->addDays(UpdateRetention::DAYS) : null;
    }
}
