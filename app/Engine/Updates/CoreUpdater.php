<?php

namespace App\Engine\Updates;

use App\Engine\Health\BuildIdentity;
use App\Engine\Notifications\AdminNotifier;
use App\Engine\Trust\RemoteFetcher;
use App\Engine\Trust\TrustException;
use App\Support\Zip\SafeZipExtractor;
use App\Support\Zip\UnsafeZipException;
use App\Support\Zip\ZipLimits;
use Carbon\CarbonImmutable;
use Closure;
use FilesystemIterator;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;
use ZipArchive;

/**
 * The one-click core updater (D7). Each phase runs in its own process,
 * started by `koma:update:run` from cron, and journals every step in
 * UpdateState before moving on.
 *
 * Stage (`requested` → `staging` → `staged`, old code): check eligibility
 * and the signed manifest again, download the release ZIP with its signed
 * SHA-256, unpack it beside the site as `<app>.next-<version>`, verify every
 * file against that tree's KOMA-FILES.sha256, version, and build metadata,
 * and plan which of the site's own files to carry across. The live site is
 * not touched.
 *
 * Switch (`staged` → `switching`, old code): maintenance on, database
 * snapshot, carry the planned files, move storage/ and an in-tree SQLite
 * database into the new tree, rename `<app>` to `<app>.previous-<from>` and
 * the new tree to `<app>`, journal `switched`, and end the process. A failure
 * before `switched` undoes what was done and turns maintenance off.
 *
 * Finish (`finishing` → `done`, new code, the next run): clear caches, link
 * storage, migrate, protect media, and pass the operational doctor. A
 * failure rolls back (`rolling_back` → `rolled_back`): restore the snapshot
 * if migrations started, move storage/ and the database back, swap the
 * trees back, and end the process; the old code then reports it.
 *
 * Resume (C5): a run that finds a phase stopped part-way (its process died,
 * or held the lock for over 30 minutes) continues from the last journaled
 * step, judging each move by what is on disk. A step that stopped two runs
 * is not tried a third time: staging fails, the switch is undone, the finish
 * rolls back, and a rollback is left for recovery by hand. A new version
 * that cannot even start is rolled back by bootstrap/update-guard.php.
 */
class CoreUpdater
{
    public const NEXT = '.next-';

    public const PACKAGE_FILE = 'package.zip';

    private const PACKAGE_ROOT = 'komaengine';

    public const PREVIOUS = '.previous-';

    public const FAILED = '.failed-';

    /** The run that would try a stopped step a third time gives up instead. */
    private const GIVE_UP_AT = 3;

    // The order the switch, the finish, and a rollback journal their steps;
    // the Updates page's progress bar follows it too (UpdateProgress).
    public const SWITCH_STEPS = ['switching', 'checked_again', 'queue_restart', 'maintenance_on', 'snapshot', 'snapshot_taken',
        'carrying', 'carried', 'moving_storage', 'storage_moved', 'moving_database', 'database_moved', 'renaming_site',
        'renaming_new', 'switched'];

    public const FINISH_STEPS = ['finishing', 'clearing_caches', 'linking_storage', 'migrating', 'protecting_media', 'checking'];

    public const ROLLBACK_STEPS = ['rolling_back', 'restoring_database', 'database_restored', 'returning_storage',
        'returning_database', 'renaming_failed', 'renaming_previous', 'rolled_back'];

    private ?string $root = null;

    /** How the switch and the rollback end the process; tests replace it. */
    private ?Closure $exit = null;

    /** Runs an artisan command, returning [exit code, output]; tests replace it. */
    private ?Closure $commands = null;

    public function __construct(
        private UpdateState $state,
        private CoreUpdateEligibility $eligibility,
        private CoreUpdateFeed $feed,
        private RemoteFetcher $fetcher,
        private SafeZipExtractor $extractor,
        private UpdateSnapshot $snapshot,
        private UpdateSnapshotRestorer $restorer,
        private MaintenanceMode $maintenance,
        private AdminNotifier $notifier,
    ) {}

    /** Replace how the process ends after a switch or a rollback; for tests. */
    public function onProcessEnd(Closure $exit): static
    {
        $this->exit = $exit;

        return $this;
    }

    /** Replace how artisan commands run; for tests. fn (string, array): array{0: int, 1: string} */
    public function useCommands(Closure $commands): static
    {
        $this->commands = $commands;

        return $this;
    }

    /** Work on another application folder than base_path(); for tests. */
    public function useRoot(string $root): static
    {
        $this->root = rtrim($root, '/');

        return $this;
    }

    public function root(): string
    {
        return $this->root ?? base_path();
    }

    /**
     * Ask for an update to the newest verified release. The next
     * `koma:update:run` stages it. The state carries the maintenance bypass
     * secret the switch will use, so the administrator who asked can be
     * given its cookie now and keep watching through maintenance.
     *
     * @return array<string, mixed> the new state
     */
    public function request(string $requestedBy): array
    {
        if (! $this->state->lock()) {
            throw new CoreUpdateException('An update step is running. Try again in a minute.');
        }

        try {
            if (($current = $this->state->current()) !== null) {
                throw new CoreUpdateException('An update to '.($current['to'] ?? '?').' is already in progress.');
            }

            if (! $this->feed->allowed()) {
                throw new CoreUpdateException('Update checks are turned off on this server (KOMA_UPDATE_CHECK=false), so no release can be verified.');
            }

            $manifest = $this->feed->manifest();

            if ($manifest === null) {
                throw new CoreUpdateException('No newer verified release is known. Click Check now first.');
            }

            $this->assertEligible();

            return $this->state->start([
                'id' => CarbonImmutable::now('UTC')->format('Ymd-His').'-'.$manifest['version'],
                'from' => (string) config('koma.version'),
                'to' => $manifest['version'],
                'requested_by' => $requestedBy,
            ], ['bypass_secret' => bin2hex(random_bytes(16))]);
        } finally {
            $this->state->unlock();
        }
    }

    /**
     * Advance the update by at most one phase. Returns what happened, or
     * null when there was nothing to do. The switch and the rollback end the
     * process instead of returning, so no class loads from the other tree.
     */
    public function run(): ?string
    {
        if (! is_file($this->state->path())) {
            $this->findMovedState();
        }

        if (! self::actionable($this->state->read())) {
            return null;
        }

        if (! $this->state->lock()) {
            return 'Another update run is working on this step.';
        }

        try {
            // Read again under the lock: the phase may have moved on.
            $state = $this->state->read();

            return match (true) {
                ! self::actionable($state) => null,
                $state['phase'] === 'requested' => $this->stage($state),
                $state['phase'] === 'staged' => $this->switchTrees($state),
                $state['phase'] === 'switching' && self::lastStep($state) === 'switched' => $this->finish($state),
                $state['phase'] === 'rolled_back' => $this->reportRollback($state),
                $state['phase'] === 'rolling_back' && self::lastStep($state) === 'rollback_stopped' => 'The update to '.$state['to']
                    .' stopped while rolling back. See "Finish or undo an update by hand" in the recovery guide.',
                // Any other step means the run working on it stopped.
                default => $this->resume($state),
            };
        } catch (UpdateInterruptedException $exception) {
            return $exception->getMessage();
        } finally {
            $this->state->unlock();
        }
    }

    /**
     * Continue an update whose last run stopped part-way, from the last
     * journaled step. A step that has stopped a run twice is not tried again.
     *
     * @param  array<string, mixed>  $state
     */
    private function resume(array $state): string
    {
        $phase = (string) $state['phase'];
        $step = self::lastStep($state) ?? $phase;
        $earlier = $state['resume'] ?? null;
        $attempt = is_array($earlier) && ($earlier['phase'] ?? null) === $phase && ($earlier['step'] ?? null) === $step
            ? (int) ($earlier['attempt'] ?? 2) + 1
            : 2;
        $giveUp = $attempt >= self::GIVE_UP_AT;
        $stray = $this->setAsideStrayStorage();

        $state = $this->state->record($state, 'resumed', changes: ['resume' => ['phase' => $phase, 'step' => $step, 'attempt' => $attempt]],
            note: 'The run working on '.$step.' '.($this->state->abandonedLockSince() === null ? 'stopped' : 'held its lock for over 30 minutes')
                .($giveUp ? '; that step has now stopped two runs, so it is not tried again.' : '; continuing from there.')
                .($stray === null ? '' : ' A storage folder made in the site meanwhile is set aside as '.$stray.'.'));

        if ($giveUp) {
            $reason = "The update stopped twice at {$step}.";

            return match ($phase) {
                'staging' => $this->failStaging($state, $reason),
                'switching' => $this->undoSwitch($state, new CoreUpdateException($reason)),
                'finishing' => $this->rollback($state, $reason),
                default => $this->stopRollback($state, $reason),
            };
        }

        return match ($phase) {
            'staging' => $this->stage($state),
            'switching' => $this->switchTrees($state, $step),
            'finishing' => $this->finish($state, $step),
            default => $this->rollback($state, (string) ($state['error'] ?? 'The update failed.'), $step),
        };
    }

    /**
     * Between moving storage/ into the other tree and swapping the trees (and
     * back again in a rollback) the journal is in that tree's storage/. A run
     * that starts in such a gap, because the one before it stopped there,
     * finds no storage/app/updates in the site and looks beside it.
     */
    private function findMovedState(): void
    {
        if (is_dir(dirname($this->state->path()))) {
            return;
        }

        $parent = dirname($this->root());
        $name = basename($this->root());
        $found = [];

        foreach (@scandir($parent) ?: [] as $entry) {
            $field = match (true) {
                str_starts_with($entry, $name.self::NEXT) => 'next',
                str_starts_with($entry, $name.self::PREVIOUS) => 'previous',
                default => null,
            };
            $tree = $parent.'/'.$entry;

            if ($field === null || ! $this->storageIsIn($tree) || ! is_file($tree.'/storage/app/updates/state.json')) {
                continue;
            }

            $this->state->useStorage($tree.'/storage');
            $state = $this->state->read();

            if ($state !== null && in_array($state['phase'] ?? null, UpdateState::IN_PROGRESS, true) && ($state[$field] ?? null) === $tree) {
                $found[] = $tree.'/storage';
            }
        }

        $this->state->useStorage(count($found) === 1 ? $found[0] : null);
    }

    /**
     * With the journal found in the other tree, a storage folder in the site
     * was made after the move (by a log write or a page view, say). Rename it
     * aside so the real one can come back.
     */
    private function setAsideStrayStorage(): ?string
    {
        $stray = $this->root().'/storage';

        if ($this->state->storageFolder() === null || (! file_exists($stray) && ! is_link($stray)) || $this->storageIsIn($this->root())) {
            return null;
        }

        $aside = $stray.'.recreated-'.CarbonImmutable::now('UTC')->format('Ymd-His');
        self::move($stray, $aside);

        return $aside;
    }

    /** Whether $tree holds the site's storage/ (the one with the updater's folder in it). */
    private function storageIsIn(string $tree): bool
    {
        return ! is_link($tree) && ! is_link($tree.'/storage') && is_dir($tree.'/storage/app/updates');
    }

    /**
     * Where $step comes in $steps; a step this version does not know cannot
     * be resumed from.
     *
     * @param  list<string>  $steps
     */
    private static function position(array $steps, string $step): int
    {
        $position = array_search($step, $steps, true);

        if ($position === false) {
            throw new CoreUpdateException("The journal stops at {$step}, which this version cannot continue from.");
        }

        return $position;
    }

    /** @param  array<string, mixed>|null  $state */
    private static function actionable(?array $state): bool
    {
        return $state !== null && (in_array($state['phase'] ?? null, ['requested', 'staging', 'staged', 'switching', 'finishing', 'rolling_back'], true)
            || (($state['phase'] ?? null) === 'rolled_back' && ($state['reported'] ?? true) === false));
    }

    /** The last step journaled, not counting `resumed`. @param  array<string, mixed>  $state */
    private static function lastStep(array $state): ?string
    {
        foreach (array_reverse($state['journal'] ?? []) as $entry) {
            if (($entry['step'] ?? null) !== 'resumed') {
                return $entry['step'] ?? null;
            }
        }

        return null;
    }

    /**
     * Cancel a requested or staged update: delete the unpacked tree and the
     * download, and record it.
     *
     * @return array<string, mixed> the cancelled state
     */
    public function cancel(string $by): array
    {
        if (! $this->state->lock()) {
            throw new CoreUpdateException('An update step is running. Try again in a minute.');
        }

        try {
            $state = $this->state->read();

            if ($state === null || ! in_array($state['phase'] ?? null, ['requested', 'staged'], true)) {
                throw new CoreUpdateException('Only a requested or staged update can be cancelled'
                    .($state === null ? '; none is.' : '; this one is '.($state['phase'] ?? 'unknown').'.'));
            }

            $this->removeStaged($state);

            return $this->state->record($state, 'cancelled', 'cancelled', note: "Cancelled by {$by}.");
        } finally {
            $this->state->unlock();
        }
    }

    /**
     * The live site's files that the new tree must receive: everything not
     * in KOMA-FILES.sha256 (`.env`, extensions you added, `public/robots.txt`,
     * a `.user.ini`) except storage/, vendor/, node_modules/, generated
     * bootstrap/cache/*.php, the public/storage link, and an in-tree SQLite
     * database (moved, not copied, with its journal files), plus cPanel's PHP
     * handler block from public/.htaccess.
     *
     * @return array{files: list<array{path: string, type: string, mode?: int, bytes?: int, target?: string}>,
     *     bytes: int, sqlite: ?string, htaccess_handler: ?string}
     */
    public function carryOverPlan(): array
    {
        $root = $this->root();
        $listed = array_fill_keys(array_keys(self::listedFiles($root.'/'.CliFacts::FILES_MANIFEST) ?? []), true);
        $sqlite = $this->inTreeSqlite();
        $skip = $sqlite === null ? [] : array_fill_keys([$sqlite, "{$sqlite}-wal", "{$sqlite}-shm", "{$sqlite}-journal"], true);
        $files = [];
        $bytes = 0;

        $filter = function (SplFileInfo $item) use ($root): bool {
            $relative = substr($item->getPathname(), strlen($root) + 1);

            return ! in_array($relative, ['storage', 'vendor', 'node_modules', 'public/storage', CliFacts::FILES_MANIFEST], true)
                && ! (str_starts_with($relative, 'bootstrap/cache/') && str_ends_with($relative, '.php'));
        };
        $items = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), fn (SplFileInfo $item) => $filter($item),
        ), RecursiveIteratorIterator::SELF_FIRST);

        foreach ($items as $item) {
            $relative = substr($item->getPathname(), strlen($root) + 1);

            if (isset($listed[$relative]) || isset($skip[$relative])) {
                continue;
            }

            if ($item->isLink()) {
                $files[] = ['path' => $relative, 'type' => 'link', 'target' => (string) readlink($item->getPathname())];
            } elseif ($item->isFile()) {
                $files[] = ['path' => $relative, 'type' => 'file', 'mode' => $item->getPerms() & 0777, 'bytes' => $item->getSize()];
                $bytes += $item->getSize();
            }
        }

        usort($files, fn (array $a, array $b) => strcmp($a['path'], $b['path']));
        $htaccess = $root.'/public/.htaccess';

        return [
            'files' => $files,
            'bytes' => $bytes,
            'sqlite' => $sqlite,
            'htaccess_handler' => is_file($htaccess) ? CliFacts::cpanelHandlerBlock((string) file_get_contents($htaccess)) : null,
        ];
    }

    /** `<parent>/<app>.next-<version>`, where the new version is unpacked. */
    public function nextTree(string $version): string
    {
        return dirname($this->root()).'/'.basename($this->root()).self::NEXT.$version;
    }

    /** `<parent>/<app>.previous-<version>`, where the replaced version is kept. */
    public function previousTree(string $version): string
    {
        return dirname($this->root()).'/'.basename($this->root()).self::PREVIOUS.$version;
    }

    /**
     * Every file KOMA-FILES.sha256 lists, by relative path, with its SHA-256;
     * null if the list is missing or malformed.
     *
     * @return array<string, string>|null
     */
    public static function listedFiles(string $list): ?array
    {
        if (! is_file($list) || is_link($list)) {
            return null;
        }

        $files = [];

        foreach (file($list, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            if (preg_match('/\A([0-9a-f]{64})  \.\/([^\x00]+)\z/D', $line, $match) !== 1
                || str_contains('/'.$match[2].'/', '/../') || str_contains('/'.$match[2].'/', '/./')) {
                return null;
            }

            $files[$match[2]] = $match[1];
        }

        return $files;
    }

    /** @param  array<string, mixed>  $state */
    private function stage(array $state): string
    {
        $state = $this->state->record($state, 'staging', 'staging');
        $to = (string) $state['to'];

        try {
            $manifest = $this->verifiedManifest($to);
            $this->assertEligible();
            $state = $this->state->record($state, 'checked', note: 'The site is still eligible and the manifest for '.$to.' verified again.');

            $directory = $this->state->directory((string) $state['id']);
            UpdateSnapshot::prepareDirectory($directory);
            $package = $directory.'/'.self::PACKAGE_FILE;
            File::delete($package);
            $this->fetcher->download($manifest['zip_url'], $package, $manifest['zip_bytes'], $manifest['zip_sha256']);

            if (filesize($package) !== $manifest['zip_bytes']) {
                throw new CoreUpdateException('The downloaded package is not the size the manifest gives.');
            }

            $state = $this->state->record($state, 'downloaded', changes: ['package' => [
                'url' => $manifest['zip_url'], 'sha256' => $manifest['zip_sha256'], 'bytes' => $manifest['zip_bytes'],
            ]], note: number_format($manifest['zip_bytes']).' bytes, SHA-256 as signed.');

            $next = $this->nextTree($to);
            $unpack = dirname($next).'/.'.basename($next).'.unpack';

            // Only folders this update made earlier may be cleared; anything
            // else by these names belongs to someone.
            if (self::journalHas($state, 'extracting')) {
                $this->removeTree($next);
                $this->removeTree($unpack);
            }

            foreach ([$next, $unpack] as $path) {
                if (file_exists($path) || is_link($path)) {
                    throw new CoreUpdateException("A folder named {$path} already exists beside the site. Remove it, then request the update again.");
                }
            }

            $state = $this->state->record($state, 'extracting', changes: ['next' => $next, 'unpack' => $unpack]);

            if (! @mkdir($unpack, 0755)) {
                throw new CoreUpdateException('The folder beside the site could not be created: '.dirname($next).' is not writable.');
            }

            $extracted = $this->extractor->extract($package, $unpack, ZipLimits::corePackage(), true);

            if ($extracted['root'] !== self::PACKAGE_ROOT) {
                throw new CoreUpdateException('The package does not hold one komaengine folder.');
            }

            self::restoreExecutableBits($package, $unpack);

            if (! @rename($unpack.'/'.self::PACKAGE_ROOT, $next) || ! @rmdir($unpack)) {
                throw new CoreUpdateException('The unpacked package could not be moved to '.$next.'.');
            }

            $state = $this->state->record($state, 'extracted', note: number_format($extracted['entries']).' entries, '.number_format($extracted['bytes']).' bytes.');
            $verified = self::verifyTree($next, $to);
            $state = $this->state->record($state, 'verified', note: 'All '.number_format($verified).' files match KOMA-FILES.sha256; version '.$to.', official build.');

            $plan = $this->carryOverPlan();
            $state = $this->state->record($state, 'planned', changes: ['plan' => $plan],
                note: count($plan['files']).' files to carry across ('.number_format($plan['bytes']).' bytes).');

            $this->state->record($state, 'staged', 'staged');

            return "Staged {$to} beside the site in {$next}.";
        } catch (Throwable $exception) {
            if ($exception instanceof UpdateInterruptedException) {
                throw $exception;
            }

            if (! $exception instanceof CoreUpdateException && ! $exception instanceof TrustException
                && ! $exception instanceof UnsafeZipException) {
                report($exception);
            }

            return $this->failStaging($state, $exception->getMessage() !== '' ? $exception->getMessage() : 'Staging failed.');
        }
    }

    /**
     * End a staging that failed: remove what it unpacked and downloaded.
     *
     * @param  array<string, mixed>  $state
     */
    private function failStaging(array $state, string $message): string
    {
        try {
            $this->removeStaged($state);
        } catch (Throwable $cleanup) {
            report($cleanup);
            $message .= ' Some staged files could not be removed: '.$cleanup->getMessage();
        }

        $this->state->record($state, 'failed', 'failed', ['error' => $message]);

        if (self::automatic($state)) {
            $this->notifier->automaticUpdateFailed((string) $state['from'], (string) $state['to'], $message);
        }

        return "The update to {$state['to']} failed: {$message}";
    }

    /**
     * Swap the site for the staged tree. Runs in the old code and ends the
     * process once the new tree is in place. A resumed switch ($resumeAt is
     * the last step journaled) skips what the journal shows was finished,
     * does the step it stopped at again, and judges each move by the disk.
     *
     * @param  array<string, mixed>  $state
     */
    private function switchTrees(array $state, ?string $resumeAt = null): string
    {
        if ($resumeAt === null) {
            $state = $this->state->record($state, 'switching', 'switching');
        }

        $from = (string) $state['from'];
        $to = (string) $state['to'];
        $root = $this->root();
        $next = $this->nextTree($to);
        $previous = $this->previousTree($from);

        try {
            $at = self::position(self::SWITCH_STEPS, $resumeAt ?? 'switching');
            $pending = fn (string $done): bool => $at < self::position(self::SWITCH_STEPS, $done);

            if ($pending('checked_again')) {
                self::verifyTree($next, $to);
                $this->assertEligible();

                if ($this->inTreeSqlite() !== ($state['plan']['sqlite'] ?? null)) {
                    throw new CoreUpdateException('The SQLite database moved since the update was staged. Request the update again.');
                }

                if (file_exists($previous) || is_link($previous)) {
                    throw new CoreUpdateException("A folder named {$previous} already exists beside the site. Move it elsewhere, then request the update again.");
                }

                if (is_link($root.'/storage') || ! is_dir($root.'/storage')) {
                    throw new CoreUpdateException('storage/ is not a plain folder inside the site, so the updater cannot move it.');
                }

                $state = $this->state->record($state, 'checked_again', changes: ['previous' => $previous],
                    note: 'Still eligible; the staged tree still verifies.');
            }

            if ($pending('maintenance_on')) {
                $state = $this->state->record($state, 'queue_restart');
                $this->command('queue:restart');
            }

            if ($pending('snapshot')) {
                // A stopped run's record says whether maintenance was on before.
                if ($resumeAt !== 'maintenance_on') {
                    $state = $this->state->record($state, 'maintenance_on', changes: [
                        'bypass_secret' => $state['bypass_secret'] ?? bin2hex(random_bytes(16)),
                        'maintenance_was_on' => $this->maintenance->active(),
                    ]);
                }

                if (! ($state['maintenance_was_on'] ?? false) && ! $this->maintenance->active()) {
                    $this->maintenance->activate(['except' => [], 'redirect' => null, 'retry' => 60, 'refresh' => null,
                        'secret' => $state['bypass_secret'] ?? null, 'status' => 503, 'template' => null]);
                }
            }

            if ($pending('snapshot_taken')) {
                $state = $this->state->record($state, 'snapshot');
                $snapshot = $this->snapshotFor((string) $state['id']);
                $state = $this->state->record($state, 'snapshot_taken', note: count($snapshot['tables']).' tables, '
                    .number_format(array_sum(array_column($snapshot['tables'], 'rows'))).' rows, by '.$snapshot['method'].'.');
            }

            if ($pending('carried')) {
                // Planned again now, so a file added since staging comes
                // along too; a stopped copy goes on with the same plan.
                if ($resumeAt !== 'carrying') {
                    $state = $this->state->record($state, 'carrying', changes: ['plan' => $this->carryOverPlan()]);
                }

                $kept = $this->carry($state['plan'], $root, $next);
                $state = $this->state->record($state, 'carried', note: count($state['plan']['files']).' files'
                    .($kept === [] ? '.' : '; the new version\'s own copy kept for '.implode(', ', $kept).'.'));
            }

            // The package's empty storage/ makes way for the site's.
            if ($pending('storage_moved') && $resumeAt !== 'moving_storage' && is_dir($next.'/storage')) {
                if ($this->storageIsIn($next) || ! File::deleteDirectory($next.'/storage')) {
                    throw new CoreUpdateException('The new version\'s empty storage folder could not be removed.');
                }
            }

            // From here the trees are rearranged: nothing may load a class
            // that is not loaded yet, since its file may be in another place.
            self::preload();
            DB::disconnect();

            if ($pending('storage_moved')) {
                $state = $this->state->record($state, 'moving_storage');

                if (! $this->storageIsIn($next)) {
                    self::move($root.'/storage', $next.'/storage');
                }

                $this->state->useStorage($next.'/storage');
                $state = $this->state->record($state, 'storage_moved');
            }

            $sqlite = $state['plan']['sqlite'] ?? null;

            if (is_string($sqlite) && $pending('database_moved')) {
                $state = $this->state->record($state, 'moving_database');
                self::moveDatabase($sqlite, $root, $next);
                $state = $this->state->record($state, 'database_moved');
            }

            if ($pending('renaming_new')) {
                $state = $this->state->record($state, 'renaming_site');

                if (file_exists($root) || is_link($root)) {
                    if (file_exists($previous) || is_link($previous)) {
                        throw new CoreUpdateException("Both {$root} and {$previous} exist, so the site cannot be renamed.");
                    }

                    self::move($root, $previous);
                } elseif (! is_dir($previous)) {
                    throw new CoreUpdateException("Neither {$root} nor {$previous} exists.");
                }
            }

            $state = $this->state->record($state, 'renaming_new');

            if (! file_exists($root) && ! is_link($root)) {
                self::move($next, $root);
            } elseif (file_exists($next) || self::versionIn($root) !== $to) {
                throw new CoreUpdateException("{$root} is in the way of the new version.");
            }

            $this->state->useStorage(null);
            $state = $this->state->record($state, 'switched', note: "The site folder holds {$to} now; {$from} is kept as {$previous}.");
        } catch (Throwable $exception) {
            if ($exception instanceof UpdateInterruptedException) {
                throw $exception;
            }

            return $this->undoSwitch($state, $exception);
        }

        return $this->endProcess("Switched to {$to}; the next run finishes the update.");
    }

    /** The update's database snapshot: one a stopped run finished, or a new one. @return array<string, mixed> */
    private function snapshotFor(string $id): array
    {
        $path = $this->state->directory($id).'/'.UpdateSnapshot::MANIFEST;

        if (! is_file($path) && ! is_link($path)) {
            return $this->snapshot->create($id);
        }

        $snapshot = is_link($path) ? null : json_decode((string) file_get_contents($path), true);

        if (! is_array($snapshot) || ($snapshot['format'] ?? null) !== UpdateSnapshot::FORMAT || ($snapshot['id'] ?? null) !== $id
            || ! is_array($snapshot['tables'] ?? null)) {
            throw new CoreUpdateException('The database snapshot a stopped run left is not readable.');
        }

        return $snapshot;
    }

    private static function versionIn(string $tree): string
    {
        return is_file($tree.'/VERSION') ? trim((string) file_get_contents($tree.'/VERSION')) : '';
    }

    /**
     * Put back what a failed switch changed, newest first, judged from the
     * journal and what is on disk, then turn maintenance off.
     *
     * @param  array<string, mixed>  $state
     */
    private function undoSwitch(array $state, Throwable $exception): string
    {
        $root = $this->root();
        $next = $this->nextTree((string) $state['to']);
        $previous = $this->previousTree((string) $state['from']);
        $sqlite = $state['plan']['sqlite'] ?? null;
        $message = $exception->getMessage() !== '' ? $exception->getMessage() : 'The switch failed.';
        $problems = [];

        $undo = function (bool $when, Closure $step) use (&$problems): void {
            if ($when) {
                try {
                    $step();
                } catch (Throwable $failure) {
                    $problems[] = $failure->getMessage();
                }
            }
        };

        $undo(self::journalHas($state, 'renaming_new') && is_dir($root) && ! file_exists($next) && is_dir($previous),
            fn () => self::move($root, $next));
        $undo(self::journalHas($state, 'renaming_site') && ! file_exists($root) && is_dir($previous),
            fn () => self::move($previous, $root));
        $undo(self::journalHas($state, 'moving_database') && is_string($sqlite) && is_dir($root),
            fn () => self::moveDatabase($sqlite, $next, $root));
        $undo(self::journalHas($state, 'moving_storage') && ! file_exists($root.'/storage') && is_dir($next.'/storage'),
            fn () => self::move($next.'/storage', $root.'/storage'));

        $this->state->useStorage(is_dir($root.'/storage') || ! is_dir($next.'/storage') ? null : $next.'/storage');

        if ($problems === []) {
            $undo(self::journalHas($state, 'maintenance_on') && ! ($state['maintenance_was_on'] ?? false) && $this->maintenance->active(),
                fn () => $this->maintenance->deactivate());
            $undo(true, fn () => $this->removeStaged($state));
        }

        if (! $exception instanceof CoreUpdateException && ! $exception instanceof UpdateSnapshotException) {
            report($exception);
        }

        $error = $problems === []
            ? $message
            : $message.' Undoing the switch also failed, so the site stays in maintenance: '.implode(' ', $problems);
        $this->state->record($state, 'failed', 'failed', ['error' => $error, 'bypass_secret' => null]);

        if (self::automatic($state)) {
            $this->notifier->automaticUpdateFailed((string) $state['from'], (string) $state['to'], $error);
        }

        return "The update to {$state['to']} failed before the switch: {$error}";
    }

    /**
     * Copy the planned files into the new tree, keeping each file's mode and
     * each link as a link, and add cPanel's handler block to its
     * public/.htaccess. A file or folder the new version ships itself is not
     * overwritten; a copy a stopped run made is made again.
     *
     * @param  array<string, mixed>  $plan
     * @return list<string> the paths kept from the new version
     */
    private function carry(array $plan, string $root, string $next): array
    {
        $kept = [];
        $shipped = self::listedFiles($next.'/'.CliFacts::FILES_MANIFEST) ?? [];

        foreach ($plan['files'] as $entry) {
            $from = $root.'/'.$entry['path'];
            $to = $next.'/'.$entry['path'];

            if (isset($shipped[$entry['path']]) || (is_dir($to) && ! is_link($to))) {
                $kept[] = $entry['path'];

                continue;
            }

            if ((is_file($to) || is_link($to)) && ! @unlink($to)) {
                throw new CoreUpdateException("The partial copy of {$entry['path']} in the new version could not be replaced.");
            }

            if (! is_dir(dirname($to)) && ! @mkdir(dirname($to), 0755, true) && ! is_dir(dirname($to))) {
                throw new CoreUpdateException("The folder for {$entry['path']} could not be created in the new version.");
            }

            $copied = $entry['type'] === 'link'
                ? @symlink((string) readlink($from), $to)
                : @copy($from, $to) && @chmod($to, fileperms($from) & 0777);

            if (! $copied) {
                throw new CoreUpdateException("{$entry['path']} could not be copied into the new version.");
            }
        }

        $handler = $plan['htaccess_handler'] ?? null;
        $htaccess = $next.'/public/.htaccess';

        if (is_string($handler) && is_file($htaccess) && ! str_contains((string) file_get_contents($htaccess), $handler)
            && file_put_contents($htaccess, rtrim((string) file_get_contents($htaccess), "\n")."\n\n".$handler) === false) {
            throw new CoreUpdateException('cPanel\'s PHP handler lines could not be added to the new public/.htaccess.');
        }

        return $kept;
    }

    /**
     * Finish an update in the new code: caches, storage link, migrations,
     * media, and the operational doctor. Any failure rolls back.
     *
     * @param  array<string, mixed>  $state
     */
    private function finish(array $state, ?string $resumeAt = null): string
    {
        if ($resumeAt === null) {
            $state = $this->state->record($state, 'finishing', 'finishing');
        }

        try {
            // A resumed finish runs again the command it stopped at; each is
            // safe to run twice.
            $at = self::position(self::FINISH_STEPS, $resumeAt ?? 'finishing');

            foreach ([
                'clearing_caches' => ['optimize:clear', []],
                'linking_storage' => ['storage:link', ['--force' => true]],
                'migrating' => ['migrate', ['--force' => true]],
                'protecting_media' => ['koma:media:protect', []],
                'checking' => ['koma:doctor', ['--mode' => 'operational', '--json' => true]],
            ] as $step => [$command, $parameters]) {
                if (self::position(self::FINISH_STEPS, $step) < $at) {
                    continue;
                }

                $state = $this->state->record($state, $step);
                [$code, $output] = $this->command($command, $parameters);

                if ($code !== 0) {
                    throw new CoreUpdateException(self::commandFailure($command, $code, $output));
                }
            }
        } catch (Throwable $exception) {
            if ($exception instanceof UpdateInterruptedException) {
                throw $exception;
            }

            if (! $exception instanceof CoreUpdateException) {
                report($exception);
            }

            return $this->rollback($state, $exception->getMessage() !== '' ? $exception->getMessage() : 'Finishing the update failed.');
        }

        if (! ($state['maintenance_was_on'] ?? false)) {
            $this->maintenance->deactivate();
        }

        $this->state->record($state, 'done', 'done', ['bypass_secret' => null], 'Maintenance is off; '.$state['to'].' is live.');
        $this->notifier->coreUpdated((string) $state['from'], (string) $state['to'], self::automatic($state));

        return "Updated to {$state['to']}.";
    }

    /**
     * Roll a failed finish back, in the new code: restore the database if
     * migrations started, move storage/ and the database back, swap the trees
     * back, and end the process. The old code reports it on its next run. A
     * resumed rollback ($resumeAt is the last step journaled) goes on from
     * there, judging each move by the disk.
     *
     * @param  array<string, mixed>  $state
     */
    private function rollback(array $state, string $reason, ?string $resumeAt = null): string
    {
        $root = $this->root();
        $previous = (string) ($state['previous'] ?? $this->previousTree((string) $state['from']));
        $sqlite = $state['plan']['sqlite'] ?? null;

        if ($resumeAt === null) {
            $failed = dirname($root).'/'.basename($root).self::FAILED.$state['to'];

            if (file_exists($failed) || is_link($failed)) {
                $failed .= '-'.CarbonImmutable::now('UTC')->format('Ymd-His');
            }

            $state = $this->state->record($state, 'rolling_back', 'rolling_back', ['error' => $reason, 'failed' => $failed]);
        }

        $failed = (string) ($state['failed'] ?? dirname($root).'/'.basename($root).self::FAILED.$state['to']);

        try {
            $at = self::position(self::ROLLBACK_STEPS, $resumeAt ?? 'rolling_back');
            $pending = fn (string $done): bool => $at < self::position(self::ROLLBACK_STEPS, $done);

            if (self::journalHas($state, 'migrating') && $pending('database_restored')) {
                $state = $this->state->record($state, 'restoring_database');
                $restored = $this->restorer->restore((string) $state['id']);
                $state = $this->state->record($state, 'database_restored',
                    note: $restored['tables'].' tables and '.number_format($restored['rows']).' rows match the snapshot.');
            }

            if ($pending('returning_database') && ! $this->storageIsIn($previous)
                && (! is_dir($previous) || is_link($previous) || file_exists($previous.'/storage') || ! $this->storageIsIn($root))) {
                throw new CoreUpdateException("The previous version is not intact at {$previous}.");
            }

            self::preload();
            DB::disconnect();

            if ($pending('returning_database')) {
                $state = $this->state->record($state, 'returning_storage', changes: ['failed' => $failed]);

                if (! $this->storageIsIn($previous)) {
                    self::move($root.'/storage', $previous.'/storage');
                }

                $this->state->useStorage($previous.'/storage');
            }

            if (is_string($sqlite) && $pending('renaming_failed')) {
                $state = $this->state->record($state, 'returning_database');
                self::moveDatabase($sqlite, $root, $previous);
            }

            if ($pending('renaming_previous')) {
                $state = $this->state->record($state, 'renaming_failed');

                if (file_exists($root) || is_link($root)) {
                    if (file_exists($failed) || is_link($failed)) {
                        throw new CoreUpdateException("Both {$root} and {$failed} exist, so the new version cannot be set aside.");
                    }

                    self::move($root, $failed);
                } elseif (! is_dir($failed)) {
                    throw new CoreUpdateException("Neither {$root} nor {$failed} exists.");
                }
            }

            $state = $this->state->record($state, 'renaming_previous');

            if (! file_exists($root) && ! is_link($root)) {
                self::move($previous, $root);
            } elseif (file_exists($previous) || self::versionIn($root) !== $state['from']) {
                throw new CoreUpdateException("{$root} is in the way of the previous version.");
            }

            $this->state->useStorage(null);
            $this->state->record($state, 'rolled_back', 'rolled_back', ['reported' => false],
                "The site folder holds {$state['from']} again; {$state['to']} is kept as {$failed}.");
        } catch (Throwable $exception) {
            if ($exception instanceof UpdateInterruptedException) {
                throw $exception;
            }

            // Never leave the site folder empty: finish putting the old
            // version back, or keep the new one there.
            if (! file_exists($root)) {
                foreach ([$previous, $failed] as $candidate) {
                    if (is_dir($candidate) && @rename($candidate, $root)) {
                        break;
                    }
                }
            }

            $this->state->useStorage($this->storageIsIn($root) ? null : ($this->storageIsIn($previous) ? $previous.'/storage' : null));

            return $this->stopRollback($state, $exception->getMessage(), $reason);
        }

        return $this->endProcess("The update to {$state['to']} failed and was rolled back: {$reason}");
    }

    /**
     * Leave a rollback that cannot go on for recovery by hand, in
     * maintenance.
     *
     * @param  array<string, mixed>  $state
     */
    private function stopRollback(array $state, string $why, ?string $reason = null): string
    {
        $reason ??= (string) ($state['error'] ?? 'The update failed.');
        $this->state->record($state, 'rollback_stopped', changes: [
            'error' => $reason.' Rolling back then stopped, so the site stays in maintenance: '.$why,
        ]);

        return "The update to {$state['to']} failed and rolling back stopped: {$why}"
            .' See "Finish or undo an update by hand" in the recovery guide.';
    }

    /**
     * In the old code again after a rollback: clear caches, check it, turn
     * maintenance off, and tell the administrators.
     *
     * @param  array<string, mixed>  $state
     */
    private function reportRollback(array $state): string
    {
        // The file cache may hold what the failed version wrote, such as
        // settings, which the restored database no longer has.
        $this->command('optimize:clear');
        [$code, $output] = $this->command('koma:doctor', ['--mode' => 'operational', '--json' => true]);

        if (! ($state['maintenance_was_on'] ?? false)) {
            $this->maintenance->deactivate();
        }

        $this->state->record($state, 'reported', changes: ['reported' => true, 'bypass_secret' => null], note: $code === 0
            ? "The operational doctor passes on {$state['from']}; maintenance is off."
            : self::commandFailure('koma:doctor', $code, $output).' Maintenance is off.');
        $this->notifier->coreUpdateRolledBack((string) $state['from'], (string) $state['to'], (string) $state['error'], self::automatic($state));

        return "The update to {$state['to']} failed and was rolled back: {$state['error']}";
    }

    /** @return array{0: int, 1: string} */
    private function command(string $command, array $parameters = []): array
    {
        if ($this->commands !== null) {
            return ($this->commands)($command, $parameters);
        }

        $code = Artisan::call($command, $parameters);

        return [$code, Artisan::output()];
    }

    private static function commandFailure(string $command, int $code, string $output): string
    {
        if ($command === 'koma:doctor' && is_array($payload = json_decode(trim($output), true))) {
            $failing = array_keys(array_filter($payload['checks'] ?? [], fn ($passed, $name) => $passed === false
                && ! in_array($name, $payload['pending'] ?? [], true), ARRAY_FILTER_USE_BOTH));

            return 'The operational doctor fails after the update: '.($failing === [] ? 'not ready' : implode(', ', $failing)).'.';
        }

        $last = trim((string) collect(preg_split('/\R/', trim($output)) ?: [])->filter()->last());

        return "php artisan {$command} failed (exit {$code})".($last === '' ? '.' : ": {$last}");
    }

    private function endProcess(string $message): string
    {
        if ($this->exit !== null) {
            ($this->exit)();

            return $message;
        }

        fwrite(STDOUT, $message."\n");

        exit(0);
    }

    /** Rename, or throw; both paths are on one filesystem (D6). */
    private static function move(string $from, string $to): void
    {
        if (! @rename($from, $to)) {
            throw new CoreUpdateException("{$from} could not be renamed to {$to}.");
        }
    }

    /** Move an in-tree SQLite database and its journal files between trees. */
    private static function moveDatabase(string $relative, string $fromRoot, string $toRoot): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            $from = $fromRoot.'/'.$relative.$suffix;
            $to = $toRoot.'/'.$relative.$suffix;

            if (! file_exists($from)) {
                continue;
            }

            if (file_exists($to)) {
                throw new CoreUpdateException("{$to} already exists, so the database cannot be moved there.");
            }

            if (! is_dir(dirname($to)) && ! @mkdir(dirname($to), 0755, true)) {
                throw new CoreUpdateException('The database folder could not be created in '.dirname($to).'.');
            }

            self::move($from, $to);
        }
    }

    /**
     * Load what the rename steps and their undo use, while every class file
     * is still where the autoloader expects it.
     */
    private static function preload(): void
    {
        foreach ([CoreUpdateException::class, UpdateSnapshotException::class, UpdateInterruptedException::class, UpdateState::class,
            UpdateSnapshot::class, CarbonImmutable::class, \Illuminate\Support\Collection::class, \Illuminate\Support\Arr::class] as $class) {
            class_exists($class);
        }
    }

    /** @return array<string, mixed> */
    private function verifiedManifest(string $to): array
    {
        if (! $this->feed->allowed()) {
            throw new CoreUpdateException('Update checks are turned off on this server (KOMA_UPDATE_CHECK=false), so the release could not be verified again.');
        }

        $feed = $this->feed->refresh();

        if ($feed['error'] !== null) {
            throw new CoreUpdateException($feed['error']);
        }

        if (($feed['manifest']['version'] ?? null) !== $to) {
            throw new CoreUpdateException('The verified manifest no longer offers '.$to
                .(isset($feed['manifest']['version']) ? '; it offers '.$feed['manifest']['version'].'. Request the update again.' : '.'));
        }

        return $feed['manifest'];
    }

    private function assertEligible(): void
    {
        $evaluation = $this->eligibility->evaluate($this->eligibility->storedWebFacts());

        if (! $evaluation['eligible']) {
            $failing = collect($evaluation['checks'])->where('ok', false)->pluck('message')->all();

            throw new CoreUpdateException('This site cannot update itself now: '.implode(' ', $failing ?: ['Docker installs update by pulling the new image or rebuilding it.']));
        }
    }

    /**
     * Check every file of an unpacked release against its KOMA-FILES.sha256,
     * that it holds nothing the list does not name, and that its VERSION and
     * build metadata make it the official flat-file release of $version.
     *
     * @return int the number of files checked
     */
    public static function verifyTree(string $tree, string $version): int
    {
        $listed = self::listedFiles($tree.'/'.CliFacts::FILES_MANIFEST);

        if ($listed === null || $listed === []) {
            throw new CoreUpdateException('The package has no valid KOMA-FILES.sha256.');
        }

        $wrong = [];

        foreach ($listed as $relative => $sha256) {
            $path = $tree.'/'.$relative;

            if (is_link($path) || ! is_file($path) || ! hash_equals($sha256, (string) hash_file('sha256', $path))) {
                $wrong[] = $relative;
            }
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $relative = substr($file->getPathname(), strlen($tree) + 1);

            if ($relative !== CliFacts::FILES_MANIFEST && ! isset($listed[$relative])) {
                $wrong[] = $relative;
            }
        }

        if ($wrong !== []) {
            throw new CoreUpdateException(count($wrong).' files in the package do not match its KOMA-FILES.sha256: '
                .implode(', ', array_slice($wrong, 0, 5)).(count($wrong) > 5 ? ', …' : '').'.');
        }

        $packaged = is_file($tree.'/VERSION') ? trim((string) file_get_contents($tree.'/VERSION')) : '';

        if ($packaged !== $version) {
            throw new CoreUpdateException("The package is version {$packaged}, not {$version}.");
        }

        $metadata = $tree.'/KOMA-BUILD-METADATA.txt';
        $identity = BuildIdentity::read($metadata, $version, ['commit' => '', 'build_id' => '', 'trusted' => false]);

        if (! $identity['official'] || $identity['source'] !== 'metadata'
            || ! str_contains("\n".(string) file_get_contents($metadata), "\nartifact=flatfile\n")) {
            throw new CoreUpdateException('The package is not an official release ZIP: '
                .($identity['reason'] ?? 'its build metadata is missing or is not for a flat-file release.'));
        }

        return count($listed);
    }

    /**
     * SafeZipExtractor writes plain files; give back the execute bits the
     * release ZIP records (its shell scripts), as unzip would.
     */
    private static function restoreExecutableBits(string $package, string $target): void
    {
        $zip = new ZipArchive;

        if ($zip->open($package, ZipArchive::RDONLY) !== true) {
            return;
        }

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);

                if (str_ends_with($name, '/') || ! $zip->getExternalAttributesIndex($index, $system, $attributes)
                    || $system !== ZipArchive::OPSYS_UNIX || (($attributes >> 16) & 0111) === 0) {
                    continue;
                }

                $path = $target.'/'.$name;

                if (is_file($path) && ! is_link($path)) {
                    $mode = fileperms($path) & 0777;
                    chmod($path, $mode | (($mode & 0444) >> 2));
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** The in-tree SQLite database, relative to the application folder, if there is one. */
    private function inTreeSqlite(): ?string
    {
        $connection = config('database.connections.'.config('database.default'));

        if (($connection['driver'] ?? null) !== 'sqlite' || ! is_string($connection['database'] ?? null)) {
            return null;
        }

        $database = realpath($connection['database']);
        $root = realpath($this->root());

        return $database !== false && $root !== false && str_starts_with($database, $root.'/')
            ? substr($database, strlen($root) + 1)
            : null;
    }

    /** Whether automatic patch updates asked for this update. @param  array<string, mixed>  $state */
    private static function automatic(array $state): bool
    {
        return ($state['requested_by'] ?? null) === AutoPatchUpdates::REQUESTED_BY;
    }

    /** @param  array<string, mixed>  $state */
    private static function journalHas(array $state, string $step): bool
    {
        return collect($state['journal'] ?? [])->contains(fn (array $entry) => ($entry['step'] ?? null) === $step);
    }

    /**
     * Delete what staging made for this update: the unpacked tree and the
     * download. A tree is removed only if the journal shows this update
     * created it.
     *
     * @param  array<string, mixed>  $state
     */
    private function removeStaged(array $state): void
    {
        if (self::journalHas($state, 'extracting')) {
            foreach ([$state['next'] ?? null, $state['unpack'] ?? null] as $path) {
                if (is_string($path) && $path !== '') {
                    $this->removeTree($path);
                }
            }
        }

        if (is_string($state['id'] ?? null) && UpdateState::validId($state['id'])) {
            File::delete($this->state->directory($state['id']).'/'.self::PACKAGE_FILE);
        }
    }

    /** Remove a staged folder; only ones named like this updater's. */
    private function removeTree(string $path): void
    {
        $parent = dirname($this->root());
        $name = basename($this->root());

        if (dirname($path) !== $parent
            || (! str_starts_with(basename($path), $name.self::NEXT) && ! str_starts_with(basename($path), '.'.$name.self::NEXT))) {
            throw new CoreUpdateException("Refusing to remove {$path}: it is not a folder this updater makes.");
        }

        if ($this->storageIsIn($path)) {
            throw new CoreUpdateException("Refusing to remove {$path}: the site's storage folder is in it.");
        }

        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path) && ! File::deleteDirectory($path)) {
            throw new CoreUpdateException("{$path} could not be removed.");
        }
    }
}
