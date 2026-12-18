<?php

namespace App\Livewire\Admin;

use App\Engine\Extensions\ExtensionDirectory;
use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Engine\Themes\ThemeManager;
use App\Engine\Trust\TrustedKeys;
use App\Engine\Updates\AutoPatchUpdates;
use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\CoreUpdateException;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\CoreUpdater;
use App\Engine\Updates\TestUpdateFeed;
use App\Engine\Updates\UpdateCheck;
use App\Engine\Updates\UpdateProgress;
use App\Engine\Updates\UpdateState;
use App\Media\MediaStorage;
use App\Models\User;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.admin')]
class Updates extends Component
{
    /** The id of the finished update whose notice an administrator dismissed. */
    public const DISMISSED_SETTING = 'update_outcome_dismissed';

    /** The result of the last action, shown on the screen. */
    public ?array $notice = null;

    /** Whether the Update now confirmation is open. */
    public bool $confirming = false;

    public function enableChecks(UpdateCheck $updates): void
    {
        Gate::authorize('manage_settings');

        if ($updates->allowedByServer()) {
            $updates->enable();
        }
    }

    public function disableChecks(UpdateCheck $updates, AutoPatchUpdates $automatic): void
    {
        Gate::authorize('manage_settings');

        $updates->disable();
        // Automatic patch updates read what the checks fetch, so they stop too.
        $automatic->turnOff();
    }

    public function enableAutoPatches(AutoPatchUpdates $automatic): void
    {
        $this->authorizeCoreUpdate();

        if (! $automatic->available()) {
            $this->notice = ['type' => 'error', 'message' => 'Automatic patch updates need update checks on and every condition on the checklist to pass.'];

            return;
        }

        $automatic->turnOn();
        $this->notice = ['type' => 'status', 'message' => 'Automatic patch updates are on.'];
    }

    public function disableAutoPatches(AutoPatchUpdates $automatic): void
    {
        $this->authorizeCoreUpdate();

        $automatic->turnOff();
        $this->notice = ['type' => 'status', 'message' => 'Automatic patch updates are off.'];
    }

    /**
     * Fetch the signed update manifest now, whether or not daily checks are
     * on, and the extension directory when extensions from it are installed.
     */
    public function checkNow(CoreUpdateFeed $feed, ExtensionDirectory $directory): void
    {
        Gate::authorize('manage_settings');
        $extensions = self::directoryExtensionsInstalled();

        if (! $feed->allowed() && ! $extensions) {
            $this->notice = ['type' => 'error', 'message' => 'Update checks are turned off on this server (KOMA_UPDATE_CHECK=false).'];

            return;
        }

        $messages = [];
        $failed = false;

        if ($feed->allowed()) {
            $state = $feed->refresh();
            $failed = $state['error'] !== null;
            $messages[] = match (true) {
                $state['error'] !== null && $state['checked_at'] === null => $state['error'],
                $state['error'] !== null => $state['error'].' The last verified answer is kept.',
                $state['manifest'] !== null => "Version {$state['manifest']['version']} is available and its manifest is verified.",
                default => 'This site runs the newest version the verified manifest lists.',
            };
        }

        if ($extensions) {
            try {
                $directory->index(refresh: true);
            } catch (ExtensionOperationException $exception) {
                $failed = true;
                $messages[] = $exception->getMessage();
            }
        }

        $this->notice = ['type' => $failed ? 'error' : 'status', 'message' => implode(' ', $messages) ?: 'Plugins and themes are checked.'];
    }

    /** Hide the notice of the finished update until another one ends. */
    public function dismissOutcome(UpdateState $updateState, Settings $settings): void
    {
        $this->authorizeCoreUpdate();

        $current = $updateState->read();

        if ($current !== null && UpdateState::ended($current)) {
            $settings->set(self::DISMISSED_SETTING, (string) $current['id']);
        }
    }

    public function confirmUpdate(): void
    {
        $this->authorizeCoreUpdate();
        $this->notice = null;
        $this->confirming = true;
    }

    public function closeConfirmation(): void
    {
        $this->confirming = false;
    }

    /**
     * Request the update. CoreUpdater checks again that the site is eligible
     * and the release verified; the scheduler then runs it one step a minute.
     */
    public function updateNow(CoreUpdater $updater): void
    {
        $this->authorizeCoreUpdate();
        $this->confirming = false;

        try {
            $state = $updater->request(self::requester());
        } catch (CoreUpdateException $exception) {
            $this->notice = ['type' => 'error', 'message' => $exception->getMessage()];

            return;
        }

        // Lets this administrator keep using the site, and this page, while
        // the update has it in maintenance.
        Cookie::queue(MaintenanceModeBypassCookie::create($state['bypass_secret']));
        $this->notice = ['type' => 'status', 'message' => "The update to {$state['to']} is requested. This page follows it."];
    }

    public function cancelUpdate(CoreUpdater $updater): void
    {
        $this->authorizeCoreUpdate();

        try {
            $state = $updater->cancel(self::requester());
        } catch (CoreUpdateException $exception) {
            $this->notice = ['type' => 'error', 'message' => $exception->getMessage()];

            return;
        }

        $this->notice = ['type' => 'status', 'message' => "The update to {$state['to']} is cancelled; what it downloaded and unpacked is deleted."];
    }

    public function render(CoreUpdateEligibility $eligibility, CoreUpdateFeed $feed, TrustedKeys $keys, UpdateState $updateState, AutoPatchUpdates $automatic)
    {
        $updates = app(UpdateCheck::class);
        $current = $updateState->read();
        $underWay = $current !== null && ! UpdateState::ended($current);
        // While an update runs, the facts recorded when it was requested
        // stand; this page refreshes every few seconds.
        $result = $eligibility->evaluate($underWay ? $eligibility->storedWebFacts() : $eligibility->recordWebFacts());
        $user = auth()->user();
        $status = $updates->status();
        $feedState = $feed->state();
        $hasExtensions = self::directoryExtensionsInstalled();
        $outcome = $current !== null && ! $underWay && in_array($current['phase'] ?? null, ['done', 'rolled_back', 'failed'], true)
            && app(Settings::class)->get(self::DISMISSED_SETTING) !== ($current['id'] ?? null) ? $current : null;
        $failing = array_values(array_filter($result['checks'], fn (array $check) => ! $check['ok']));
        // Checks that cannot be judged until cron reports are one problem, not several.
        $unknown = array_filter($failing, fn (array $check) => str_starts_with($check['message'], 'Not known yet:'));
        $known = array_values(array_diff_key($failing, $unknown));
        // An update's finish clears the cache that holds cron's report and
        // the scheduler's heartbeat; cron records both again on its next run.
        $ended = $current !== null && ! $underWay ? UpdateProgress::lastAt($current) : null;
        $waitingForCron = $ended !== null && $ended->greaterThan(now()->subMinutes(15))
            && ($result['cli'] === null || collect($failing)->pluck('key')->intersect(['cron', 'scheduler'])->isNotEmpty());

        return view('livewire.admin.updates', [
            'update' => $status,
            'lastChecked' => collect([$feedState['checked_at'], $status['checked_at']])->filter()->max(),
            'failing' => $failing,
            'failingShown' => $known === [] ? $failing : $known,
            'unknownCount' => $known === [] ? 0 : count($unknown),
            'waitingForCron' => $waitingForCron,
            'sinceUpdate' => $current !== null && ! $underWay,
            'passing' => array_values(array_filter($result['checks'], fn (array $check) => $check['ok'])),
            'outcome' => $outcome,
            'hasExtensions' => $hasExtensions,
            'extensions' => $hasExtensions ? self::extensionUpdates() : null,
            'feedUrl' => (string) config('koma.updates.feed_url'),
            'manifestUrl' => (string) config('koma.updates.manifest_url'),
            'updateGuideUrl' => $updates->updateGuideUrl(),
            'backupGuideUrl' => CoreUpdateEligibility::guideUrl('shared-hosting.md#update-and-rollback'),
            // The update leaves bucket media alone; the backup copies all of it.
            'mediaInBucket' => app(MediaStorage::class)->driver() === MediaStorage::S3,
            'recoveryGuideUrl' => CoreUpdateEligibility::guideUrl('recovery.md#finish-or-undo-an-update-by-hand'),
            'eligibility' => $result,
            'feed' => $feedState,
            'feedAllowed' => $feed->allowed(),
            'testKeys' => $keys->usingTestKeys(),
            'testFeed' => TestUpdateFeed::url(),
            'current' => $current,
            'underWay' => $underWay,
            'history' => $updateState->history(10),
            'isAdministrator' => $user instanceof User && $user->isAdmin(),
            'canUpdate' => ! $underWay && $user instanceof User && $user->isAdmin() && $result['mode'] === 'self'
                && $result['eligible'] && $result['manifest'] !== null,
            'autoAvailable' => $automatic->available($result),
            'autoOn' => $automatic->on(),
            'autoAt' => AutoPatchUpdates::AT.' ('.config('app.timezone').')',
            'autoSeries' => self::series((string) config('koma.version')),
        ]);
    }

    /** Core updates need manage_settings and the Administrator role (D12). */
    private function authorizeCoreUpdate(): void
    {
        Gate::authorize('manage_settings');

        $user = auth()->user();
        abort_unless($user instanceof User && $user->isAdmin(), 403);
    }

    /** The major.minor of $version, whose patch releases install automatically (1.3.0 gives 1.3). */
    private static function series(string $version): string
    {
        return preg_match('/\A(\d+)\.(\d+)\./', $version, $parts) === 1 ? "{$parts[1]}.{$parts[2]}" : 'this version';
    }

    /** Whether any plugin or theme was installed from the directory or uploaded, and installs are allowed. */
    private static function directoryExtensionsInstalled(): bool
    {
        if (! ExtensionInstaller::allowed()) {
            return false;
        }

        foreach ([...app(PluginManager::class)->discover(), ...app(ThemeManager::class)->discover()] as $extension) {
            if (($extension['source'] ?? null) === 'installed') {
                return true;
            }
        }

        return false;
    }

    /**
     * Newer directory versions of installed plugins and themes, from the
     * index fetched in the last hour; null when it was not fetched since.
     * Never makes a request.
     *
     * @return list<array{type: string, name: string, from: string, to: string, url: string}>|null
     */
    private static function extensionUpdates(): ?array
    {
        $index = app(ExtensionDirectory::class)->cached();

        if ($index === null) {
            return null;
        }

        $installed = ['plugin' => app(PluginManager::class)->discover(), 'theme' => app(ThemeManager::class)->discover()];
        $updates = [];

        foreach ($index as $entry) {
            $extension = $installed[$entry['type']][$entry['slug']] ?? null;

            if (($extension['source'] ?? null) === 'installed' && version_compare($entry['version'], (string) $extension['version'], '>')) {
                $updates[] = [
                    'type' => $entry['type'],
                    'name' => (string) ($extension['name'] ?? $entry['slug']),
                    'from' => (string) $extension['version'],
                    'to' => $entry['version'],
                    'url' => route($entry['type'] === 'theme' ? 'admin.themes' : 'admin.plugins'),
                ];
            }
        }

        return $updates;
    }

    private static function requester(): string
    {
        $user = auth()->user();

        return "{$user->name} (user {$user->id})";
    }
}
