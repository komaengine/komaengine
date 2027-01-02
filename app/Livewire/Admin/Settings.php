<?php

namespace App\Livewire\Admin;

use App\Branding\SiteBranding;
use App\Engine\Health\Heartbeats;
use App\Engine\Settings\Settings as SettingsStore;
use App\Engine\Settings\SettingsConfigBridge;
use App\Engine\Settings\SettingsSchema;
use App\Install\RobotsFile;
use App\Jobs\MigrateMediaStorage;
use App\Media\ImageProcessingException;
use App\Media\MediaCdn;
use App\Media\MediaStorage;
use App\Media\MediaStorageStatus;
use App\Media\MediaStorageSwitcher;
use App\Media\Migration\MediaMigrationEstimate;
use App\Media\Migration\MediaMigrationFailed;
use App\Media\Migration\MediaMigrationRunner;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaMigrator;
use App\Media\Migration\MediaWritesFrozen;
use App\Media\StorageSwitchRefused;
use App\Media\Watermark\Mark;
use App\Media\Watermark\PageStamper;
use App\Media\Watermark\Watermark;
use App\Media\Watermark\WatermarkLogo;
use App\Media\Watermark\WatermarkPreview;
use App\Media\Watermark\WatermarkRun;
use App\Models\Page;
use App\Models\Series;
use App\Publishing\ChapterReview;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\WithFileUploads;
use Spatie\Permission\Models\Role;
use Throwable;

#[Layout('components.layouts.admin')]
class Settings extends Component
{
    use WithFileUploads;

    /**
     * Stand-in for a stored credential.
     *
     * A saved secret is never sent to the browser. The form shows this instead,
     * and posting it back unchanged means "keep what is stored".
     */
    public const SECRET_PLACEHOLDER = '••••••••';

    /**
     * Connection tests, switches, and checked saves of the bucket settings
     * each administrator may run in a minute: each one makes this server
     * connect to an address typed into the form.
     */
    public const STORAGE_CHECKS_PER_MINUTE = MediaStorage::CHECKS_PER_MINUTE;

    public string $tab = 'general';

    /** @var array<string, mixed> */
    public array $values = [];

    /** A logo chosen on the Branding tab; stored as soon as it is picked. */
    public $logoUpload;

    /** A site icon chosen on the Branding tab; stored as soon as it is picked. */
    public $iconUpload;

    /** A watermark logo chosen on the media tab; stored as soon as it is picked. */
    public $watermarkUpload;

    /**
     * The result of the last logo or icon change, shown on the Branding tab
     * and in the Watermark panel. A session flash would show again on the next
     * page load.
     */
    public ?string $brandingNotice = null;

    /**
     * The last Test connection result: whether it passed, and fixed
     * messages only. Never a credential or a provider's answer.
     *
     * @var array{ready: bool, message: string, prefix?: ?string, warnings?: list<string>}|null
     */
    public ?array $storageTest = null;

    /**
     * The Provider choice on the Storage panel. Empty is "Disabled (local
     * storage)": offered only while media is on the local disk and no bucket
     * is saved, and it hides the bucket form until a provider is picked.
     * A choice fills values.media_s3_provider, which only sets the hints.
     */
    public string $storageProvider = '';

    /**
     * The move reviewed before it starts: where from and to, counts, bytes,
     * the estimate, and when the queue was pinged. Locked, so only the
     * server sets it.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $migrationPlan = null;

    /**
     * What removing the old copy would remove, shown for confirmation.
     * Locked: the removal needs this preview of the same move first.
     *
     * @var array{migration: string, objects: int, bytes: int, source: string, target: string}|null
     */
    #[Locked]
    public ?array $prunePreview = null;

    /** A notice about the move that is not an error, such as an abort waiting for a batch. */
    public ?string $migrationNotice = null;

    public function mount(SettingsStore $settings, ?string $tab = null): void
    {
        $tabs = SettingsSchema::tabs();
        $this->tab = ($tab !== null && array_key_exists($tab, $tabs)) ? $tab : 'general';

        $defaults = SettingsSchema::defaults();
        $defaults['site_title'] = $defaults['site_title'] ?? config('app.name');

        $secrets = SettingsSchema::secretKeys();

        foreach (SettingsSchema::fields() as $key => $field) {
            if (in_array($key, $secrets, true)) {
                $this->values[$key] = $settings->hasSecret($key) ? self::SECRET_PLACEHOLDER : '';

                continue;
            }

            // A config-backed field that has never been saved shows whatever
            // the deployment's config/env already has, so opening the form and
            // saving it cannot silently overwrite a working .env value with a
            // schema default.
            $this->values[$key] = $this->savedValue($settings, $key, $field, $defaults);
        }

        if ($this->tab === 'media') {
            $this->storageProvider = $this->bucketOptional($settings)
                ? '' : (string) ($this->values[MediaStorage::PROVIDER_SETTING] ?? 'generic');
        }
    }

    /**
     * A field's value as saved, or what the deployment's config has for a
     * config-backed field that has never been saved.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $defaults
     */
    protected function savedValue(SettingsStore $settings, string $key, array $field, array $defaults): mixed
    {
        $fallback = $defaults[$key] ?? null;

        if (isset($field['config']) && ! $settings->has($key)) {
            $fallback = config($field['config'], $fallback) ?? $fallback;
        }

        return $settings->get($key, $fallback);
    }

    /**
     * Whether the Storage panel may offer "Disabled (local storage)": the
     * Settings choose storage, media is on the local disk, no move is
     * unfinished, and no bucket value has been saved.
     */
    protected function bucketOptional(SettingsStore $settings): bool
    {
        if (MediaStorage::managedBy() !== MediaStorage::SETTINGS || ! app(MediaStorage::class)->isLocal()) {
            return false;
        }

        $status = app(MediaMigrationRunner::class)->status();
        if ($status !== null && ! $status['finished']) {
            return false;
        }

        foreach (['media_s3_bucket', 'media_s3_endpoint', 'media_s3_access_key_id'] as $key) {
            if (trim((string) $settings->get($key, '')) !== '') {
                return false;
            }
        }

        return ! $settings->hasSecret('media_s3_secret_access_key');
    }

    public function save(SettingsStore $settings): void
    {
        Gate::authorize('manage_settings');

        $this->brandingNotice = null;
        $this->restoreHiddenValues($settings);
        $this->validate($this->rules(), [], $this->validationAttributes());

        if ($this->tab === 'permalinks' && ! $this->validatePermalinkBases()) {
            return;
        }

        $storageKeys = self::storageKeys();
        $storageChanges = $this->tab === 'media' ? $this->storageChanges($settings) : [];
        if ($storageChanges === null) {
            return;
        }

        if ($this->tab === 'media' && ! $this->cdnAddressAccepted($settings)) {
            return;
        }

        if ($this->tab === 'media' && ! $this->watermarkAccepted($settings)) {
            return;
        }
        $markBefore = app(Watermark::class)->mark();

        $store = [];
        $secrets = SettingsSchema::secretKeys();
        $secretChanges = [];

        foreach (SettingsSchema::keysForTab($this->tab) as $key) {
            // Bucket values are written only when they changed and passed
            // storageChanges(), so saving the upload limits stores none.
            if (in_array($key, $storageKeys, true) && ! in_array($key, $storageChanges, true)) {
                continue;
            }

            // MEDIA_CDN_URL sets the CDN, so the saved address stays as it is.
            if ($key === MediaCdn::SETTING && MediaCdn::fromEnvironment()) {
                continue;
            }

            $value = $this->values[$key] ?? null;

            if (in_array($key, $secrets, true)) {
                // An untouched mask means the operator did not change the
                // credential, so leave the encrypted row exactly as it is.
                if ($value !== self::SECRET_PLACEHOLDER) {
                    $secretChanges[$key] = is_string($value) ? trim($value) : null;
                    $this->values[$key] = filled($secretChanges[$key]) ? self::SECRET_PLACEHOLDER : '';
                }

                continue;
            }

            $store[$key] = $this->castValue($key, $value);
        }

        $settings->setManyWithSecrets($store, $secretChanges);

        // Config was bridged at boot, before this save. Re-apply so anything
        // done later in this request (the test email) uses the new values.
        app(SettingsConfigBridge::class)->apply();

        if ($storageChanges !== []) {
            // A remembered check is keyed by where the bucket is, not by its key.
            app(MediaStorage::class)->forgetCheck();
            $this->storageTest = null;
        }

        // Permalink bases are read at route registration. If the route table is
        // cached, drop the stale cache so the new bases take effect.
        if ($this->tab === 'permalinks' && app()->routesAreCached()) {
            Artisan::call('route:clear');
        }

        // A queue worker reads the settings once, when it starts. Ask it to
        // start again after its current job, so mail it sends uses the new ones.
        Artisan::call('queue:restart');

        if (array_key_exists('discourage_search_engines', $store)
            && ! app(RobotsFile::class)->follow((bool) $store['discourage_search_engines'])) {
            $this->addError('values.discourage_search_engines', 'The setting is saved, but public/robots.txt cannot be written and still says the opposite. Change or delete that file on the server.');
        }

        session()->flash('status', SettingsSchema::tabs()[$this->tab].' settings saved.'
            .$this->watermarkChange($markBefore));
        $this->dispatch('watermark-saved');
    }

    /**
     * A field the form hides cannot show an error, so a value its rules refuse
     * goes back to the saved one instead of holding up the save.
     */
    protected function restoreHiddenValues(SettingsStore $settings): void
    {
        $fields = SettingsSchema::fields();
        $rules = $this->rules();

        foreach (SettingsSchema::keysForTab($this->tab) as $key) {
            $depends = $fields[$key]['depends'] ?? [];
            $watched = (string) ($this->values[array_key_first($depends) ?? ''] ?? '');

            if ($depends === [] || in_array($watched, array_map('strval', (array) reset($depends)), true)
                || Validator::make(['values' => $this->values], ['values.'.$key => $rules['values.'.$key]])->passes()) {
                continue;
            }

            $this->values[$key] = ($fields[$key]['secret'] ?? false)
                ? ($settings->hasSecret($key) ? self::SECRET_PLACEHOLDER : '')
                : $this->savedValue($settings, $key, $fields[$key], SettingsSchema::defaults());
        }
    }

    /**
     * Test connection: MediaStorage's probe and the prefix's marker, on the
     * form's unsaved bucket values (a masked secret means the saved one), or
     * on the environment's bucket when the environment manages storage. The
     * active disk is not touched, and only fixed messages are shown.
     */
    public function testStorage(SettingsStore $settings, MediaStorage $media): void
    {
        Gate::authorize('manage_settings');
        $this->storageTest = null;

        if (! $this->storageCheckAllowed()) {
            return;
        }

        if (MediaStorage::managedBy() === MediaStorage::SETTINGS) {
            $this->validate($this->storageRules(), [], $this->validationAttributes());
            $config = $this->storageCandidate($settings);
            if (! $this->storageFieldsValid($config)) {
                return;
            }
        } else {
            $config = (array) config('filesystems.media_bucket');
            if (($config['driver'] ?? null) !== MediaStorage::S3) {
                $this->storageTest = ['ready' => false, 'message' => (new MediaStorageStatus(false, 'not_configured',
                    invalid: (array) ($config['invalid'] ?? [])))->problem()];

                return;
            }
        }

        [$status, $prefix] = $media->inspect($config);
        $this->storageTest = [
            'ready' => $status->ready && in_array($prefix, ['empty', 'this_site'], true),
            'message' => $status->ready
                ? MediaStorage::connectedText($config)
                : (string) $status->problem(),
            'prefix' => $status->ready ? MediaStorage::prefixText($prefix) : null,
            'warnings' => $status->warningMessages(),
        ];
    }

    /**
     * Switches a Settings-managed site with no media between the local disk
     * and the saved bucket (MediaStorageSwitcher).
     */
    public function switchStorage(string $to, MediaStorageSwitcher $switcher): void
    {
        Gate::authorize('manage_settings');
        $this->storageTest = null;

        if (! $this->storageCheckAllowed()) {
            return;
        }

        try {
            $message = $switcher->switchTo(match ($to) {
                'bucket' => MediaStorage::S3,
                'local' => MediaStorage::LOCAL,
                default => '',
            });
        } catch (StorageSwitchRefused|MediaMigrationFailed $refused) {
            $this->addError('storage', $refused->getMessage());

            return;
        }

        session()->flash('status', $message);
    }

    /**
     * The migration card's plan: koma:media:migrate's dry run for the other
     * storage, the bucket checked, an estimate from a short sample, and a
     * ping so the card can say whether a queue worker answers.
     */
    public function planMigration(MediaMigrator $migrator, MediaMigrationEstimate $estimate, MediaMigrationRunner $runner): void
    {
        Gate::authorize('manage_settings');
        $this->resetMigrationMessages();

        if (! $this->storageCheckAllowed()) {
            return;
        }

        $to = app(MediaStorage::class)->isLocal() ? 'bucket' : 'local';
        try {
            $plan = $migrator->plan($to);
            $guess = $estimate->estimate($plan);
        } catch (MediaMigrationFailed $failure) {
            $this->addError('migration', $failure->getMessage());

            return;
        }

        $this->migrationPlan = [
            'direction' => $to,
            'managed_by' => $plan['managed_by'],
            'source' => $plan['source_summary'],
            'target' => $plan['target_summary'],
            'objects' => $plan['objects'],
            'bytes' => $plan['bytes'],
            'references' => $plan['references'],
            'missing_references' => $plan['missing_references'],
            'target_state' => $plan['target_state'],
            'target_objects' => $plan['target_objects'],
            'bucket_download_bytes' => $plan['bucket_download_bytes'],
            'estimate_seconds' => $guess['seconds'],
            'sampled' => $guess['sampled'],
            'ping_at' => $this->queueRunsInRequest() ? null : $runner->ping(),
        ];
    }

    public function cancelMigrationPlan(): void
    {
        Gate::authorize('manage_settings');
        $this->migrationPlan = null;
        $this->resetMigrationMessages();
    }

    /**
     * Starts the planned move: the engine prepares the target and records
     * the migration here, then queued batches (MigrateMediaStorage) copy,
     * pause media changes, verify, and switch.
     */
    public function startMigration(MediaMigrator $migrator, MediaMigrationRunner $runner): void
    {
        Gate::authorize('manage_settings');
        $this->resetMigrationMessages();

        if ($this->migrationPlan === null) {
            $this->addError('migration', 'Review the plan first: choose Plan a move.');

            return;
        }
        if ($this->queueRunsInRequest()) {
            $this->addError('migration', $this->syncQueueText('--to='.$this->migrationPlan['direction']));

            return;
        }
        if (! $this->storageCheckAllowed()) {
            return;
        }

        try {
            // No time for copying here: the first batch does that on the queue.
            $state = $migrator->start((string) $this->migrationPlan['direction'], microtime(true));
        } catch (MediaMigrationFailed $failure) {
            $this->addError('migration', $failure->getMessage());

            return;
        }

        if (! $state->finished()) {
            $runner->dispatch(MigrateMediaStorage::RESUME, $state->id());
        }
        $this->migrationPlan = null;
    }

    /** Queues the stopped or stalled move again from where it is. */
    public function resumeMigration(MediaMigrationRunner $runner): void
    {
        Gate::authorize('manage_settings');
        $this->resetMigrationMessages();

        $state = MediaMigrationState::current();
        if ($state === null || $state->finished()) {
            $this->addError('migration', 'There is no unfinished media move.');

            return;
        }
        if ($this->queueRunsInRequest()) {
            $this->addError('migration', $this->syncQueueText('--resume'));

            return;
        }

        $runner->dispatch(MigrateMediaStorage::RESUME, $state->id());
    }

    /** An environment-managed move, once MEDIA_DISK_DRIVER is changed: koma:media:migrate --finish, queued. */
    public function finishMigration(MediaMigrationRunner $runner): void
    {
        Gate::authorize('manage_settings');
        $this->resetMigrationMessages();

        $state = MediaMigrationState::current();
        if ($state === null || $state->finished()) {
            $this->addError('migration', 'There is no unfinished media move.');

            return;
        }
        if ($this->queueRunsInRequest()) {
            $this->addError('migration', $this->syncQueueText('--finish'));

            return;
        }

        $runner->dispatch(MigrateMediaStorage::FINISH, $state->id());
    }

    /**
     * koma:media:migrate --abort. While a batch holds the migration lock,
     * the abort is left for the chain, which stops after that batch.
     */
    public function abortMigration(MediaMigrator $migrator, MediaMigrationRunner $runner): void
    {
        Gate::authorize('manage_settings');
        $this->resetMigrationMessages();

        try {
            $state = $migrator->abort();
        } catch (MediaMigrationFailed $failure) {
            $current = MediaMigrationState::current();
            if ($failure->problem === 'busy' && $current !== null && ! $current->finished()) {
                $runner->requestAbort($current->id());
                $minutes = (int) ceil(max(1, (int) config('koma.media_migration.batch_seconds', 60)) / 60);
                $this->migrationNotice = 'Cancelling: the move stops after the batch it is working on, within about '
                    .($minutes === 1 ? 'a minute' : $minutes.' minutes').'. Media stays on '
                    .MediaStorage::summarize((array) $current->get('source')).'.';

                return;
            }

            $this->addError('migration', $failure->getMessage());

            return;
        }

        $this->migrationNotice = 'Move cancelled. Media stays on '.MediaStorage::summarize((array) $state->get('source'))
            .', and media changes are open again. What was copied stays on '.MediaStorage::summarize((array) $state->get('target'))
            .'; a later move there reuses the place.';
    }

    /** koma:media:migrate --prune-source: what removing the old copy would remove, for confirmation. */
    public function previewPrune(MediaMigrator $migrator): void
    {
        Gate::authorize('manage_settings');
        $this->resetMigrationMessages();

        try {
            $preview = $migrator->prune(false);
        } catch (MediaMigrationFailed $failure) {
            $this->addError('migration', $failure->getMessage());

            return;
        }

        $state = MediaMigrationState::current();
        if ($state === null) {
            return;
        }
        if ($preview['objects'] === 0) {
            $this->migrationNotice = 'The old copy on '.MediaStorage::summarize((array) $state->get('source')).' holds none of the moved files: nothing to remove.';

            return;
        }

        $this->prunePreview = [
            'migration' => $state->id(),
            'objects' => $preview['objects'],
            'bytes' => $preview['bytes'],
            'source' => MediaStorage::summarize((array) $state->get('source')),
            'target' => MediaStorage::summarize((array) $state->get('target')),
        ];
    }

    public function cancelPrune(): void
    {
        Gate::authorize('manage_settings');
        $this->prunePreview = null;
    }

    /** koma:media:migrate --prune-source --confirm-prune, queued; only after previewPrune() for this move. */
    public function confirmPrune(MediaMigrationRunner $runner): void
    {
        Gate::authorize('manage_settings');
        $this->resetMigrationMessages();

        $state = MediaMigrationState::current();
        $preview = $this->prunePreview;
        $this->prunePreview = null;
        if ($preview === null || $state === null || $state->id() !== $preview['migration'] || $state->phase() !== 'completed') {
            $this->addError('migration', 'Review what would be removed first: choose Remove the old copy.');

            return;
        }
        if ($this->queueRunsInRequest()) {
            $this->addError('migration', 'This site runs queued work inside the web request (QUEUE_CONNECTION=sync), where removing many files could be cut off. Remove the old copy with php artisan koma:media:migrate --prune-source --confirm-prune instead.');

            return;
        }

        $runner->dispatch(MigrateMediaStorage::PRUNE, $state->id());
    }

    private function resetMigrationMessages(): void
    {
        $this->resetErrorBag('migration');
        $this->migrationNotice = null;
    }

    /** A synchronous queue runs a job inside the request that dispatches it. */
    private function queueRunsInRequest(): bool
    {
        return config('queue.connections.'.config('queue.default').'.driver') === 'sync';
    }

    private function syncQueueText(string $option): string
    {
        return 'This site runs queued work inside the web request (QUEUE_CONNECTION=sync), where a long move would be cut off. Use php artisan koma:media:migrate '
            .$option.' instead.';
    }

    /**
     * Picking a provider opens the bucket form with its preset; picking
     * "Disabled (local storage)" closes it and drops the bucket values typed
     * since the last save, so saving the tab stores none of them.
     */
    public function updatedStorageProvider(mixed $value): void
    {
        $settings = app(SettingsStore::class);
        if (MediaStorage::managedBy() !== MediaStorage::SETTINGS) {
            return;
        }

        $value = (string) $value;
        $providers = array_keys((array) SettingsSchema::fields()[MediaStorage::PROVIDER_SETTING]['options']);

        if ($value === '' && $this->bucketOptional($settings)) {
            $defaults = SettingsSchema::defaults();
            foreach (self::storageKeys() as $key) {
                $this->values[$key] = in_array($key, SettingsSchema::secretKeys(), true)
                    ? ($settings->hasSecret($key) ? self::SECRET_PLACEHOLDER : '')
                    : $this->savedValue($settings, $key, SettingsSchema::fields()[$key], $defaults);
            }
            $this->resetErrorBag(array_map(fn (string $key) => 'values.'.$key, self::storageKeys()));
            $this->storageTest = null;

            return;
        }

        if (! in_array($value, $providers, true)) {
            $this->storageProvider = (string) ($this->values[MediaStorage::PROVIDER_SETTING] ?? 'generic');

            return;
        }

        $this->values[MediaStorage::PROVIDER_SETTING] = $value;
        $this->values = MediaStorage::applyPreset($value, $this->values);
    }

    /**
     * A provider preset fills in what it knows: path-style addressing, and
     * R2's region when none is typed yet.
     */
    public function updatedValues(mixed $value, string $key): void
    {
        if ($key !== MediaStorage::PROVIDER_SETTING || MediaStorage::managedBy() !== MediaStorage::SETTINGS) {
            return;
        }

        $this->values = MediaStorage::applyPreset((string) $value, $this->values);
    }

    /**
     * Send a throwaway message to the administration email using the saved
     * delivery settings, so an operator can prove mail works before switching
     * any notice on.
     */
    public function sendTestEmail(SettingsStore $settings): void
    {
        Gate::authorize('manage_settings');

        $recipient = trim((string) $settings->get('admin_email', ''));

        if ($recipient === '') {
            $this->addError('values.mail_from_address', 'Set an administration email under General first — that is where test mail goes.');

            return;
        }

        app(SettingsConfigBridge::class)->apply();

        try {
            Mail::raw(
                "This is a test message from {$this->siteTitle()}.\n\n"
                .'If it reached you, the mail settings work and the notices you switch on will be delivered.',
                fn ($message) => $message->to($recipient)->subject('['.$this->siteTitle().'] Test message'),
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->addError('values.mail_host', 'The test message could not be sent: '.$exception->getMessage());

            return;
        }

        $mailer = (string) config('mail.default');
        session()->flash('status', $mailer === 'log'
            ? 'Mail is set to write to the log, so the test message was written to storage/logs rather than sent to '.$recipient.'.'
            : 'A test message was sent to '.$recipient.'.');
    }

    public function updatedLogoUpload(): void
    {
        $this->storeBranding('logoUpload', 'logo', 16, fn (SiteBranding $branding) => $branding->storeLogo($this->logoUpload));
    }

    public function updatedIconUpload(): void
    {
        $this->storeBranding('iconUpload', 'site icon', 32, fn (SiteBranding $branding) => $branding->storeIcon($this->iconUpload));
    }

    public function removeLogo(SiteBranding $branding): void
    {
        Gate::authorize('manage_settings');

        try {
            $branding->removeLogo();
        } catch (MediaWritesFrozen $e) {
            $this->addError('logoUpload', $e->getMessage());

            return;
        }
        $this->brandingNotice = 'Logo removed. The theme shows its own mark again.';
    }

    public function removeIcon(SiteBranding $branding): void
    {
        Gate::authorize('manage_settings');

        try {
            $branding->removeIcon();
        } catch (MediaWritesFrozen $e) {
            $this->addError('iconUpload', $e->getMessage());

            return;
        }
        $this->brandingNotice = 'Site icon removed. Browsers use the default icon again.';
    }

    public function updatedWatermarkUpload(): void
    {
        $this->storeBranding('watermarkUpload', 'watermark logo', 16, fn () => app(WatermarkLogo::class)->store($this->watermarkUpload));
        $this->dispatch('watermark-logo-changed');
    }

    /** A mark without its logo is no mark, so removing it also turns a logo watermark off. */
    public function removeWatermarkLogo(SettingsStore $settings, WatermarkLogo $logo): void
    {
        Gate::authorize('manage_settings');

        $this->brandingNotice = null;
        $this->resetErrorBag('watermarkUpload');
        $on = $settings->get(Watermark::KIND) === Mark::LOGO;

        try {
            $logo->remove();
        } catch (MediaWritesFrozen $e) {
            $this->addError('watermarkUpload', $e->getMessage());

            return;
        }

        if ($on) {
            $settings->set(Watermark::KIND, Watermark::OFF);
            $this->values[Watermark::KIND] = Watermark::OFF;
        }

        $this->brandingNotice = 'Watermark logo removed.'.($on ? ' The watermark is off.' : '');
        $this->dispatch('watermark-logo-changed');
    }

    /**
     * The mark in the form, saved or not, on one of the site's pages.
     *
     * @return array{image: string, caption: string}|array{problem: string}
     */
    #[Renderless]
    public function previewWatermark(SettingsStore $settings, WatermarkPreview $preview): array
    {
        Gate::authorize('manage_settings');

        $keys = array_flip(array_map(fn (string $key) => 'values.'.$key, self::watermarkKeys()));
        $validator = Validator::make(
            ['values' => $this->values], array_intersect_key($this->rules(), $keys), [], $this->validationAttributes(),
        );
        $problem = $validator->errors()->first() ?: (string) (array_values($this->watermarkProblems($settings))[0] ?? '');

        if ($problem !== '') {
            return ['problem' => $problem];
        }

        try {
            $mark = $this->watermarkInForm($settings);

            return $mark === null ? ['problem' => 'The watermark is off.'] : $preview->of($mark, auth()->user());
        } catch (ImageProcessingException $exception) {
            return ['problem' => $exception->getMessage()];
        } catch (Throwable $exception) {
            report($exception);

            return ['problem' => 'The preview could not be made.'];
        }
    }

    /** @param  callable(SiteBranding): void  $store */
    protected function storeBranding(string $property, string $label, int $minSide, callable $store): void
    {
        Gate::authorize('manage_settings');
        $this->brandingNotice = null;

        $this->validate([
            $property => [
                'required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096',
                "dimensions:min_width={$minSide},min_height={$minSide},max_width=8000,max_height=8000",
            ],
        ], [
            $property.'.image' => 'Upload a PNG, JPEG, or WebP image.',
            $property.'.mimes' => 'Upload a PNG, JPEG, or WebP image.',
            // Also what a renamed non-image gets: its size cannot be read.
            $property.'.dimensions' => "Upload a PNG, JPEG, or WebP image between {$minSide} and 8,000 pixels on each side.",
        ], [$property => $label]);

        try {
            $store(app(SiteBranding::class));
        } catch (ImageProcessingException|MediaWritesFrozen $exception) {
            $this->addError($property, $exception->getMessage());

            return;
        } catch (Throwable $exception) {
            report($exception);
            $this->addError($property, 'The '.$label.' could not be stored. Nothing was changed.');

            return;
        } finally {
            $this->reset($property);
        }

        $this->brandingNotice = ucfirst($label).' saved.';
    }

    protected function siteTitle(): string
    {
        return (string) ($this->values['site_title'] ?? config('app.name'));
    }

    /** Reject bases that would shadow existing top-level or nested routes. */
    protected function validatePermalinkBases(): bool
    {
        $ok = true;
        if (in_array($this->values['permalink_series_base'] ?? '', SettingsSchema::RESERVED_SERIES_BASES, true)) {
            $this->addError('values.permalink_series_base', 'That base is reserved by another route. Choose a different word.');
            $ok = false;
        }
        if (in_array($this->values['permalink_chapter_base'] ?? '', SettingsSchema::RESERVED_CHAPTER_BASES, true)) {
            $this->addError('values.permalink_chapter_base', 'That base is reserved. Choose a different word.');
            $ok = false;
        }

        return $ok;
    }

    /**
     * The bucket values that changed, or null when the change is refused
     * (with the reason in the error bag). The environment's bucket cannot be
     * changed here. While media is in the bucket, new values must pass the
     * check and reach this site's own prefix, such as a rotated key, so a
     * save can never move the site away from its media.
     *
     * @return list<string>|null
     */
    protected function storageChanges(SettingsStore $settings): ?array
    {
        $changed = [];
        foreach (self::storageKeys() as $key) {
            $value = $this->values[$key] ?? null;
            $before = $settings->get($key, SettingsSchema::fields()[$key]['default'] ?? null);
            $differs = $key === MediaStorage::SECRET_SETTING
                ? $value !== self::SECRET_PLACEHOLDER && (filled($value) || $settings->hasSecret($key))
                : $this->castValue($key, $value) !== $this->castValue($key, $before);
            if ($differs) {
                $changed[] = $key;
            }
        }

        if ($changed === []) {
            return [];
        }

        if (MediaStorage::managedBy() !== MediaStorage::SETTINGS) {
            $this->addError('storage', 'Bucket storage is set by the server environment, so it cannot be changed here. Nothing was saved.');

            return null;
        }

        // The provider only chooses the form's hints.
        if (array_diff($changed, [MediaStorage::PROVIDER_SETTING]) === []) {
            return $changed;
        }

        $migration = MediaMigrationState::current();
        if ($migration !== null && ! $migration->finished()) {
            $this->addError('storage', 'A media migration is unfinished, so the bucket settings stay as they are until it is finished or aborted (php artisan koma:media:migrate). Nothing was saved.');

            return null;
        }

        $config = $this->storageCandidate($settings);
        if (! $this->storageEmpty($settings) && ! $this->storageFieldsValid($config)) {
            return null;
        }

        if ($settings->get(MediaStorage::DISK_SETTING) === MediaStorage::S3) {
            if (! $this->storageCheckAllowed()) {
                return null;
            }

            [$status, $prefix] = ($config['driver'] ?? null) === MediaStorage::S3
                ? app(MediaStorage::class)->inspect($config)
                : [new MediaStorageStatus(false, 'not_configured', invalid: (array) ($config['invalid'] ?? [])), null];
            if (! $status->ready || $prefix !== 'this_site') {
                $this->addError('storage', 'Media is kept in the bucket now, so these settings may change only to values that pass the check and reach this site\'s own prefix. '
                    .match (true) {
                        ! $status->ready => $status->problem(),
                        $prefix === 'empty' => 'The prefix these values reach is empty: it does not hold this site\'s media.',
                        default => MediaStorage::prefixText($prefix),
                    }
                    .' To move media somewhere else, use php artisan koma:media:migrate. Nothing was saved.');

                return null;
            }
        }

        return $changed;
    }

    /**
     * The CDN address: an https:// host name, kept in one spelling, or
     * empty for none. While MEDIA_CDN_URL sets the CDN it cannot change
     * here.
     */
    protected function cdnAddressAccepted(SettingsStore $settings): bool
    {
        $field = 'values.'.MediaCdn::SETTING;
        $value = trim((string) ($this->values[MediaCdn::SETTING] ?? ''));

        if (MediaCdn::fromEnvironment()) {
            if ($value !== trim((string) $settings->get(MediaCdn::SETTING, ''))) {
                $this->addError($field, 'The CDN address is set by the server environment (MEDIA_CDN_URL), so it cannot be changed here. Nothing was saved.');

                return false;
            }

            return true;
        }

        if (($problem = MediaCdn::problem($value)) !== null) {
            $this->addError($field, $problem);

            return false;
        }

        $this->values[MediaCdn::SETTING] = MediaCdn::normalize($value) ?? '';

        return true;
    }

    /**
     * Bucket disk settings from the form, with the saved secret behind the
     * mask.
     *
     * @return array<string, mixed>
     */
    protected function storageCandidate(SettingsStore $settings): array
    {
        $values = [];
        foreach (array_keys(MediaStorage::SETTING_KEYS) as $key) {
            $values[$key] = $this->castValue($key, $this->values[$key] ?? null);
        }

        $unreadable = false;
        if (($this->values[MediaStorage::SECRET_SETTING] ?? null) === self::SECRET_PLACEHOLDER) {
            $values[MediaStorage::SECRET_SETTING] = $settings->getSecret(MediaStorage::SECRET_SETTING);
            $unreadable = $values[MediaStorage::SECRET_SETTING] === '' && $settings->hasSecret(MediaStorage::SECRET_SETTING);
        }

        return MediaStorage::settingsDiskConfig($values, $unreadable);
    }

    /** Whether every bucket value in the form is empty, which clears them. */
    protected function storageEmpty(SettingsStore $settings): bool
    {
        foreach (array_keys(MediaStorage::SETTING_KEYS) as $key) {
            $value = $this->values[$key] ?? null;
            if ($key === MediaStorage::SECRET_SETTING && $value === self::SECRET_PLACEHOLDER) {
                $value = $settings->hasSecret($key) ? 'saved' : '';
            }
            if (is_string($value) && trim($value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Puts each problem of a bucket disk built from the form on its field.
     * Messages name the field and the rule, never the value.
     *
     * @param  array<string, mixed>  $config
     */
    protected function storageFieldsValid(array $config): bool
    {
        foreach (MediaStorage::fieldProblems($config) as $key => $messages) {
            foreach ($messages as $message) {
                $this->addError('values.'.$key, $message);
            }
        }

        return ($config['driver'] ?? null) === MediaStorage::S3;
    }

    /** @return list<string> the fields the Watermark panel renders */
    protected static function watermarkKeys(): array
    {
        return array_keys(array_filter(SettingsSchema::fields(), fn ($field) => ($field['panel'] ?? null) === 'watermark'));
    }

    /** The mark the form describes, with the logo that is stored. */
    protected function watermarkInForm(SettingsStore $settings): ?Mark
    {
        return Watermark::describedBy([Watermark::LOGO => $settings->get(Watermark::LOGO)] + $this->values);
    }

    /**
     * Why the watermark in the form cannot be used, by field.
     *
     * @return array<string, string>
     */
    protected function watermarkProblems(SettingsStore $settings): array
    {
        $kind = $this->values[Watermark::KIND] ?? Watermark::OFF;

        if ($kind === Watermark::OFF) {
            return [];
        }

        $mark = $this->watermarkInForm($settings);

        if ($mark === null) {
            return $kind === Mark::LOGO
                ? ['watermarkUpload' => 'Upload a logo for the watermark first.']
                : ['values.'.Watermark::TEXT => 'Enter the text for the watermark.'];
        }

        $stamper = app(PageStamper::class);

        if (($problem = $stamper->problemWith($kind)) !== null) {
            return ['values.'.Watermark::KIND => $problem];
        }

        $missing = $kind === Mark::TEXT ? $stamper->missingCharacters($mark->content) : [];

        return $missing === [] ? [] : [
            'values.'.Watermark::TEXT => 'The watermark font does not have '.implode(' ', $missing).'. Use other characters, or a logo.',
        ];
    }

    /**
     * Whether the watermark in the form can be used, with the reason in the
     * error bag when it cannot. One that did not change is not checked, so a
     * server that has lost an extension can still save its upload limits.
     */
    protected function watermarkAccepted(SettingsStore $settings): bool
    {
        $this->values[Watermark::TEXT] = Watermark::tidyText((string) ($this->values[Watermark::TEXT] ?? ''));

        if ($settings->get(Watermark::KIND, Watermark::OFF) === $this->values[Watermark::KIND]
            && app(Watermark::class)->mark()?->fingerprint() === $this->watermarkInForm($settings)?->fingerprint()) {
            return true;
        }

        $problems = $this->watermarkProblems($settings);
        foreach ($problems as $field => $message) {
            $this->addError($field, $message);
        }

        return $problems === [];
    }

    /** What a save that changed the watermark means for new and existing pages. */
    protected function watermarkChange(?Mark $before): string
    {
        $after = app(Watermark::class)->mark();

        if ($before?->fingerprint() === $after?->fingerprint()) {
            return '';
        }

        $pages = Page::query()->count();
        $run = WatermarkRun::current();
        $existing = match (true) {
            $pages === 0 => '',
            $after !== null && $run?->unfinished() && $run->get('action') === WatermarkRun::APPLY => ' Adding it to the pages already on this site starts again with this one'
                .($run->is(WatermarkRun::RUNNING) && ! $run->stalled() ? '.' : ', once you resume it.'),
            $pages === 1 => ' The page already on this site stays as it is until you change it below.',
            default => ' The '.number_format($pages).' pages already on this site stay as they are until you change them below.',
        };

        return match (true) {
            $after === null => ' New pages no longer get a watermark.',
            $before === null => ' New pages now get the watermark.',
            default => ' New pages now get the changed watermark.',
        }.$existing;
    }

    /**
     * The Watermark panel: what this server can draw, and the stored logo.
     *
     * @return array<string, mixed>
     */
    protected function watermarkInfo(): array
    {
        return [
            'problem' => app(PageStamper::class)->problemWith(Mark::LOGO),
            'text_problem' => app(PageStamper::class)->problemWith(Mark::TEXT),
            'logo' => app(WatermarkLogo::class)->stored(),
        ];
    }

    /** Counts one storage check against the administrator's minute. */
    protected function storageCheckAllowed(): bool
    {
        $limit = 'koma-storage-check:'.(string) auth()->id();
        if (RateLimiter::tooManyAttempts($limit, self::STORAGE_CHECKS_PER_MINUTE)) {
            $this->addError('storage', 'Too many storage checks in a minute. Wait '.RateLimiter::availableIn($limit).' seconds, then try again.');

            return false;
        }

        RateLimiter::hit($limit, 60);

        return true;
    }

    /** @return list<string> the media tab's bucket fields, which the Storage panel renders */
    protected static function storageKeys(): array
    {
        return array_keys(array_filter(SettingsSchema::fields(), fn ($field) => ($field['panel'] ?? null) === 'storage'));
    }

    /** @return array<string, array<int, mixed>> */
    protected function storageRules(): array
    {
        return array_intersect_key($this->rules(), array_flip(array_map(fn ($key) => 'values.'.$key, self::storageKeys())));
    }

    /** @return array<string, array<int, mixed>> */
    protected function rules(): array
    {
        $rules = [];
        foreach (SettingsSchema::keysForTab($this->tab) as $key) {
            $rules['values.'.$key] = SettingsSchema::fields()[$key]['rules'] ?? ['nullable'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    protected function validationAttributes(): array
    {
        $attributes = [];
        foreach (SettingsSchema::fields() as $key => $field) {
            $attributes['values.'.$key] = strtolower($field['label']);
        }

        return $attributes;
    }

    protected function castValue(string $key, mixed $value): mixed
    {
        $type = SettingsSchema::fields()[$key]['type'] ?? 'text';

        return match ($type) {
            'toggle' => (bool) $value,
            'number' => $value === '' || $value === null ? null : (int) $value,
            default => $key === 'front_page_series'
                ? ($value === '' || $value === null ? null : (int) $value)
                : (is_string($value) ? trim($value) : $value),
        };
    }

    /**
     * Resolve a field's dynamic option list.
     *
     * @return array<string|int, string>
     */
    public function optionsFor(array $field): array
    {
        $options = $field['options'] ?? [];

        if (is_array($options)) {
            return $options;
        }

        return match ($options) {
            'roles' => Role::query()->orderBy('name')->pluck('name', 'name')->all(),
            'series' => ['' => '— Select a series —'] + Series::query()->orderBy('title')->pluck('title', 'id')->all(),
            'locales' => [
                'en' => 'English', 'ja' => '日本語 (Japanese)', 'es' => 'Español', 'fr' => 'Français',
                'de' => 'Deutsch', 'pt-BR' => 'Português (Brasil)', 'it' => 'Italiano', 'ko' => '한국어',
                'zh-CN' => '简体中文', 'ru' => 'Русский', 'id' => 'Bahasa Indonesia',
            ],
            'timezones' => $this->groupedTimezones(),
            default => [],
        };
    }

    /**
     * Time zones grouped by region for <optgroup> rendering.
     *
     * @return array<string, array<string, string>>
     */
    protected function groupedTimezones(): array
    {
        $groups = [];

        foreach (timezone_identifiers_list() as $tz) {
            $region = str_contains($tz, '/') ? explode('/', $tz, 2)[0] : 'Other';
            $groups[$region][$tz] = $tz;
        }

        return $groups;
    }

    public function render()
    {
        $fields = array_filter(
            SettingsSchema::fields(),
            fn ($field) => $field['tab'] === $this->tab && ! isset($field['panel']),
        );

        // Group by section, preserving declaration order.
        $sections = [];
        foreach ($fields as $key => $field) {
            $sections[$field['section'] ?? ''][$key] = $field;
        }

        return view('livewire.admin.settings', [
            'tabs' => SettingsSchema::tabs(),
            'sections' => $sections,
            'dependencyKeys' => SettingsSchema::dependencyKeys(),
            'waitingForReview' => $this->tab === 'publishing' ? app(ChapterReview::class)->waitingCount() : 0,
            'storage' => $this->tab === 'media' ? $this->storageInfo() : null,
            'watermark' => $this->tab === 'media' ? $this->watermarkInfo() : null,
            'branding' => $this->tab === 'branding' ? [
                'logo' => app(SiteBranding::class)->logo(cdn: false),
                'icon' => app(SiteBranding::class)->icon(cdn: false),
            ] : null,
        ]);
    }

    /**
     * The Storage panel: where media is kept and its last check, the
     * environment's bucket read-only (never a key or secret), or the form
     * and switch on a Settings-managed site.
     *
     * @return array<string, mixed>
     */
    protected function storageInfo(): array
    {
        $used = (int) Page::query()->sum('file_size')
            // The originals of pages with a watermark.
            + (int) Page::query()->sum('clean_size')
            + (int) Series::query()->sum('cover_file_size')
            + (int) Series::query()->sum('cover_thumbnail_file_size');

        $media = app(MediaStorage::class);
        $managedBy = MediaStorage::managedBy();
        $status = null;

        // The last few minutes' check of the bucket in use.
        if (! $media->isLocal()) {
            $check = $media->check(cached: true);
            $status = [
                'ready' => $check->ready,
                'problem' => $check->problem(),
                'warnings' => $check->warningMessages(),
                'checked_at' => $check->checkedAt,
            ];
        }

        $saved = (array) config('filesystems.media_bucket');
        $environment = null;
        if ($managedBy === MediaStorage::ENVIRONMENT) {
            $environment = ($saved['driver'] ?? null) === MediaStorage::S3
                ? ['rows' => $this->environmentRows($saved), 'problem' => null]
                : ['rows' => [], 'problem' => (new MediaStorageStatus(false, 'not_configured', invalid: (array) ($saved['invalid'] ?? [])))->problem()];
        }

        $to = $media->isLocal() ? 'bucket' : 'local';
        $hasMedia = app(MediaStorageSwitcher::class)->hasMedia();
        $migration = $this->migrationCard($to, $hasMedia, $to === 'local' || ($saved['driver'] ?? null) === MediaStorage::S3, $managedBy);

        // The switch is for a site with no media; with media, the migration card moves it.
        $switch = null;
        if ($managedBy === MediaStorage::SETTINGS && ! $hasMedia && ! $migration['unfinished']) {
            $switch = [
                'to' => $to,
                'ready' => $to === 'local' || ($saved['driver'] ?? null) === MediaStorage::S3,
            ];
        }

        // "Disabled (local storage)" while no bucket is saved; the form opens once a provider is picked.
        $optional = $managedBy === MediaStorage::SETTINGS && $this->bucketOptional(app(SettingsStore::class));

        $cdn = null;
        if (MediaCdn::fromEnvironment()) {
            $address = trim((string) config('filesystems.media_cdn_url'));
            $cdn = ['address' => $address, 'problem' => MediaCdn::problem($address)];
        }

        return [
            'cdn' => $cdn,
            'managed_by' => $managedBy,
            'local' => $media->isLocal(),
            'summary' => $media->summary(),
            'status' => $status,
            'environment' => $environment,
            'switch' => $switch,
            'migration' => $migration,
            'hints' => MediaStorage::PROVIDER_HINTS[$this->values[MediaStorage::PROVIDER_SETTING] ?? 'generic'] ?? MediaStorage::PROVIDER_HINTS['generic'],
            'bucket_optional' => $optional,
            'bucket_open' => ! $optional || $this->storageProvider !== '',
            'used_bytes' => $used,
        ];
    }

    /**
     * The migration card: the move on record and what runs it, or the way
     * to plan one for a site with media.
     *
     * @return array<string, mixed>
     */
    protected function migrationCard(string $to, bool $hasMedia, bool $targetReady, string $managedBy): array
    {
        $status = app(MediaMigrationRunner::class)->status();
        $unfinished = $status !== null && ! $status['finished'];
        if ($this->prunePreview !== null && ($status === null || $status['id'] !== $this->prunePreview['migration'] || $status['phase'] !== 'completed')) {
            $this->prunePreview = null;
        }

        // Whether a queue worker answered the plan's ping: null while one
        // still may (the scheduler starts one only once a minute).
        $worker = null;
        $waited = null;
        if ($this->migrationPlan !== null && $this->migrationPlan['ping_at'] !== null) {
            $waited = now()->getTimestamp() - $this->migrationPlan['ping_at'];
            $worker = app(Heartbeats::class)->answeredSince($this->migrationPlan['ping_at']);
        }

        $active = $status !== null && in_array($status['activity'], ['queued', 'running', 'stalled'], true);
        $pruning = $active && $status['phase'] === 'completed';

        return [
            'status' => $status,
            'unfinished' => $unfinished,
            'show' => $hasMedia || $unfinished || $pruning || $this->migrationPlan !== null
                || ($status !== null && $status['phase'] === 'completed' && $status['pruned_at'] === null),
            'has_media' => $hasMedia,
            'to' => $to,
            'target_ready' => $targetReady,
            'target_hint' => $managedBy === MediaStorage::SETTINGS
                ? 'The button will enable after you test and save your bucket settings. It will move your current local media to the new provider.'
                : 'Set the MEDIA_S3_* values in the server environment while MEDIA_DISK_DRIVER is still local, and restart KomaEngine. See docs/storage.md.',
            'sync_queue' => $this->queueRunsInRequest(),
            'worker' => $worker,
            'worker_mode' => match (true) {
                config('koma.runtime') === 'docker-compose' => 'docker',
                (bool) config('koma.queue.via_scheduler') => 'scheduler',
                default => 'separate',
            },
            'instructions' => $this->switchSteps($status),
            'pruning' => $pruning,
            'poll' => $active || ($waited !== null && $worker !== true && $waited < 120),
        ];
    }

    /**
     * The command's steps for an environment-managed switch, with Finish
     * here as the last.
     *
     * @param  array<string, mixed>|null  $status
     * @return list<string>
     */
    protected function switchSteps(?array $status): array
    {
        $state = $status !== null && $status['waiting_for_switch'] ? MediaMigrationState::current() : null;
        if ($state === null) {
            return [];
        }

        $steps = app(MediaMigrator::class)->switchInstructions($state);
        $steps[array_key_last($steps)] = '3. Choose Finish below, or run php artisan koma:media:migrate --finish.';

        return $steps;
    }

    /**
     * The environment's bucket, as Settings may show it: where it is, and
     * only whether each credential is set.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    protected function environmentRows(array $config): array
    {
        $where = MediaStorage::describeBucket($config);

        return [
            'Bucket' => $where['bucket'],
            'Endpoint' => $where['endpoint'],
            'Region' => $where['region'],
            'Prefix' => $where['prefix'] === '' ? 'None (the whole bucket)' : $where['prefix'],
            'Path-style addressing' => ($config['use_path_style_endpoint'] ?? false) ? 'On' : 'Off',
            'Access key ID' => filled($config['credentials']['key'] ?? null) ? 'Set' : 'Not set',
            'Secret access key' => filled($config['credentials']['secret'] ?? null) ? 'Set' : 'Not set',
        ];
    }
}
