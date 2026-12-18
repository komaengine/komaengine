<?php

namespace App\Livewire\Install;

use App\Engine\Settings\SettingsSchema;
use App\Install\InstallationException;
use App\Install\InstalledState;
use App\Install\InstallerService;
use App\Install\InstallerSetupAuthority;
use App\Media\MediaStorage;
use App\Media\StorageMarker;
use App\Models\Series;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use PDOException;
use RuntimeException;
use Throwable;

#[Layout('components.layouts.installer')]
class Installer extends Component
{
    /** The bucket's secret access key, encrypted with APP_KEY, kept in this session only. */
    private const SECRET_SESSION = 'koma.installer.bucket_secret';

    /** A keyed hash of the bucket values that last passed Test connection. */
    private const TESTED_SESSION = 'koma.installer.bucket_tested';

    /** This installer session's storage binding (O13), so a retry knows its own marker. */
    private const BINDING_SESSION = 'koma.installer.bucket_binding';

    public string $setupToken = '';

    public ?string $setupError = null;

    public int $step = 0;

    public string $language = 'en';

    public string $dbConnection = 'sqlite';

    public string $dbHost = '127.0.0.1';

    public string $dbPort = '3306';

    public string $dbDatabase = '';

    public string $dbUsername = '';

    public string $dbPassword = '';

    public string $dbPrefix = '';

    /** local or s3, set only by chooseStorage(). */
    #[Locked]
    public string $storageDriver = 'local';

    /**
     * The bucket values, under the keys Settings → Media & Storage stores
     * them with. The secret is not one of them (bucketSecret).
     *
     * @var array<string, mixed>
     */
    public array $bucket = [];

    /**
     * The secret access key field. A typed secret moves into this session,
     * encrypted, as soon as it arrives, and the field is emptied, so the
     * secret is never sent back to the browser. Empty means "keep the one
     * already held".
     */
    public string $bucketSecret = '';

    /**
     * The last Test connection result: whether the bucket may be used, and
     * fixed messages only. Never a credential or a provider's answer.
     *
     * @var array{ready: bool, message: string, prefix: ?string, warnings: list<string>}|null
     */
    #[Locked]
    public ?array $storageTest = null;

    public string $siteTitle = 'My Manga Library';

    public string $appUrl = '';

    public string $adminName = 'admin';

    public string $adminEmail = '';

    public string $adminPassword = '';

    public string $adminPasswordConfirmation = '';

    public string $defaultDirection = 'rtl';

    public bool $matureGate = true;

    public bool $discourageIndexing = false;

    public bool $checkForUpdates = false;

    public bool $databaseOk = false;

    public ?string $databaseMessage = null;

    public ?string $installError = null;

    public bool $installed = false;

    public ?string $installedAdminEmail = null;

    public function mount(InstalledState $installed): void
    {
        if ($installed->installed()) {
            $this->redirectRoute('admin.dashboard');

            return;
        }

        $this->dbConnection = config('database.default', 'sqlite');
        $this->dbDatabase = config('database.connections.'.$this->dbConnection.'.database', database_path('database.sqlite'));
        $this->dbHost = config('database.connections.mysql.host', '127.0.0.1');
        $this->dbPort = (string) config('database.connections.mysql.port', '3306');
        $this->dbUsername = config('database.connections.mysql.username', '');
        $this->dbPrefix = config('database.connections.'.$this->dbConnection.'.prefix', '');
        $this->appUrl = request()->getSchemeAndHttpHost();

        foreach (self::bucketKeys() as $key) {
            $this->bucket[$key] = SettingsSchema::fields()[$key]['default'];
        }
        // A fresh page starts a fresh form; the binding stays for retries.
        session()->forget([self::SECRET_SESSION, self::TESTED_SESSION]);
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'db')) {
            $this->databaseOk = false;
            $this->databaseMessage = null;
        }

        if ($property === 'bucket.'.MediaStorage::PROVIDER_SETTING) {
            $this->bucket = MediaStorage::applyPreset($this->provider(), $this->bucket);
        }

        if (str_starts_with($property, 'bucket.')) {
            $this->forgetStaleTest();
        }
    }

    /**
     * Moves a typed secret into this session, encrypted, and empties the
     * field, so no response carries it back.
     */
    public function updatedBucketSecret(): void
    {
        $typed = trim($this->bucketSecret);
        $this->bucketSecret = '';

        if ($typed === '' || ! app(InstallerSetupAuthority::class)->authorized(request())) {
            return;
        }

        if (mb_strlen($typed) > 400) {
            $this->addError('bucketSecret', 'The secret access key may not be greater than 400 characters.');

            return;
        }

        session()->put(self::SECRET_SESSION, Crypt::encryptString($typed));
        $this->forgetStaleTest();
    }

    /** A result stays only while the values are the ones it tested. */
    protected function forgetStaleTest(): void
    {
        if (! $this->bucketTested()) {
            $this->storageTest = null;
        }
    }

    protected function provider(): string
    {
        $provider = $this->bucket[MediaStorage::PROVIDER_SETTING] ?? null;

        return is_string($provider) && isset(MediaStorage::PROVIDER_HINTS[$provider]) ? $provider : 'generic';
    }

    public function unlock(InstallerSetupAuthority $authority): void
    {
        $this->setupError = null;

        try {
            if (! $authority->grant(request(), $this->setupToken)) {
                $this->setupError = 'That setup token is invalid. Generate the value from the server console.';

                return;
            }

            $this->setupToken = '';
        } catch (InstallationException $exception) {
            $this->setupError = $exception->publicMessage();
        }
    }

    public function chooseLanguage(string $language): void
    {
        if (! $this->authorizeAction()) {
            return;
        }

        if (array_key_exists($language, $this->languages())) {
            $this->language = $language;
        }
    }

    public function chooseStorage(string $driver): void
    {
        if (! $this->authorizeAction()) {
            return;
        }

        if (in_array($driver, $this->storageChoices(), true)) {
            $this->storageDriver = $driver;
        }
    }

    /**
     * Test connection for the bucket values as typed: S9's checks (field
     * rules, BucketAddress's address vetting, the probe), then the prefix,
     * which must be empty, or hold this installer's own marker from an
     * earlier attempt. Behind the setup token and throttled, because it
     * makes this server connect to a typed address.
     */
    public function testStorage(MediaStorage $media): void
    {
        if (! $this->authorizeAction()) {
            return;
        }

        $this->storageTest = null;
        session()->forget(self::TESTED_SESSION);

        if ($this->storageDriver !== MediaStorage::S3 || $this->bucketUnavailable() !== null || ! $this->storageCheckAllowed()) {
            return;
        }

        $this->validate($this->bucketRules(), [], $this->bucketAttributes());
        $config = $this->bucketConfig();
        if (($problems = MediaStorage::fieldProblems($config)) !== []) {
            foreach ($problems as $key => $messages) {
                foreach ($messages as $message) {
                    $this->addError($key === MediaStorage::SECRET_SETTING ? 'bucketSecret' : 'bucket.'.$key, $message);
                }
            }

            return;
        }

        [$status, $prefix] = $media->inspect($config, $this->binding());
        $ready = $status->ready && in_array($prefix, ['empty', 'this_site'], true);
        $this->storageTest = [
            'ready' => $ready,
            'message' => $status->ready ? MediaStorage::connectedText($config) : (string) $status->problem(),
            'prefix' => $status->ready ? MediaStorage::prefixText($prefix) : null,
            'warnings' => $status->warningMessages(),
        ];

        if ($ready) {
            session()->put(self::TESTED_SESSION, $this->fingerprint($config));
        }
    }

    public function next(): void
    {
        if (! $this->authorizeAction()) {
            return;
        }

        if ($this->step === 1 && ! $this->requirementsPass()) {
            $this->addError('requirements', 'Fix the server requirements before continuing.');

            return;
        }

        if ($this->step === 2 && ! $this->databaseOk) {
            $this->testDatabase();

            if (! $this->databaseOk) {
                return;
            }
        }

        if ($this->step === 3 && ! $this->storageReady()) {
            $this->addError('storage', 'Choose Test connection and wait for it to pass with these bucket values before you continue.');

            return;
        }

        if ($this->step === 4) {
            $this->validateSite();
        }

        $this->step = min(5, $this->step + 1);
    }

    public function back(): void
    {
        if (! $this->authorizeAction()) {
            return;
        }

        $this->step = max(0, $this->step - 1);
    }

    public function testDatabase(): void
    {
        if (! $this->authorizeAction()) {
            return;
        }

        $this->validate($this->databaseRules());

        try {
            app(InstallerService::class)->testDatabase($this->payload());
            $this->databaseOk = true;
            $this->databaseMessage = 'Connection successful.';
        } catch (Throwable $e) {
            report($e);
            $this->databaseOk = false;
            $this->databaseMessage = $this->databaseFailureMessage($e);
        }
    }

    public function install(): void
    {
        if (! $this->authorizeAction()) {
            return;
        }

        $this->installError = null;
        $this->validate($this->rules());

        if (! $this->storageReady()) {
            $this->installError = '[STORAGE_NOT_TESTED] The bucket values changed after their last test. Go back to Storage and choose Test connection.';

            return;
        }

        try {
            $user = app(InstallerService::class)->install($this->payload() + $this->bucketPayload());

            Auth::login($user);
            session()->regenerate();
            app(InstallerSetupAuthority::class)->revoke(request());
            session()->forget([self::SECRET_SESSION, self::TESTED_SESSION, self::BINDING_SESSION]);

            $this->installed = true;
            $this->installedAdminEmail = $user->email;
            $this->step = 5;
        } catch (InstallationException $e) {
            report($e);
            $this->installError = $e->publicMessage();
        } catch (Throwable $e) {
            report($e);
            $this->installError = '[INSTALL_FAILED] Installation did not complete. Review the application log, correct the problem, and retry.';
        }
    }

    /**
     * @return array<string, string>
     */
    protected function languages(): array
    {
        return [
            'en' => 'English',
            'ja' => 'Japanese',
            'es' => 'Spanish',
            'fr' => 'French',
            'de' => 'German',
            'pt_BR' => 'Portuguese (Brazil)',
        ];
    }

    /**
     * @return array<int, array{label:string,value:string,ok:bool,required:bool}>
     */
    public function requirements(): array
    {
        if (! app(InstallerSetupAuthority::class)->authorized(request())) {
            return [];
        }

        $databaseExtensionAvailable = $this->databaseExtensionAvailable();
        $documentRoot = $this->documentRootRequirement();
        $runtimePaths = $this->runtimePathRequirement();
        $environment = $this->environmentRequirement();
        $validApplicationKey = $this->validApplicationKey();
        $missingBucketExtensions = $this->missingBucketExtensions();

        return [
            [
                'label' => 'PHP version',
                'value' => PHP_VERSION.' (requires 8.3–8.5)',
                'ok' => version_compare(PHP_VERSION, '8.3.0', '>=')
                    && version_compare(PHP_VERSION, '8.6.0', '<'),
                'required' => true,
            ],
            [
                'label' => 'Web document root',
                ...$documentRoot,
                'required' => true,
            ],
            [
                'label' => $this->dbConnection === 'sqlite' ? 'SQLite support' : 'MySQL/MariaDB support',
                'value' => $databaseExtensionAvailable ? 'available' : 'missing',
                'ok' => $databaseExtensionAvailable,
                'required' => true,
            ],
            [
                'label' => 'GD image processing',
                'value' => extension_loaded('gd') ? 'available' : 'missing',
                'ok' => extension_loaded('gd'),
                'required' => true,
            ],
            [
                'label' => 'ZIP archive support',
                'value' => extension_loaded('zip') ? 'available' : 'missing',
                'ok' => extension_loaded('zip'),
                'required' => true,
            ],
            [
                'label' => 'WebP optimization',
                'value' => function_exists('imagewebp') ? 'available' : 'source-format fallback',
                'ok' => function_exists('imagewebp'),
                'required' => false,
            ],
            [
                // Never a blocker: only the bucket choice needs them.
                'label' => 'Bucket storage extensions',
                'value' => $missingBucketExtensions === []
                    ? implode(' and ', $this->bucketExtensions()).' available'
                    : implode(' and ', $missingBucketExtensions).' missing; needed only for bucket storage',
                'ok' => $missingBucketExtensions === [],
                'required' => false,
            ],
            [
                'label' => 'Storage directory',
                'value' => is_writable(storage_path()) ? 'writable' : 'not writable',
                'ok' => is_writable(storage_path()),
                'required' => true,
            ],
            [
                'label' => 'Bootstrap cache',
                'value' => is_writable(base_path('bootstrap/cache')) ? 'writable' : 'not writable',
                'ok' => is_writable(base_path('bootstrap/cache')),
                'required' => true,
            ],
            [
                'label' => 'Runtime paths',
                ...$runtimePaths,
                'required' => true,
            ],
            [
                'label' => 'Environment file',
                ...$environment,
                'required' => ! app()->environment('testing')
                    && config('installer.environment_mode') !== 'process',
            ],
            [
                'label' => 'Application key',
                'value' => $validApplicationKey ? 'valid' : 'missing or invalid',
                'ok' => $validApplicationKey,
                'required' => true,
            ],
            [
                'label' => 'Archive upload limit',
                'value' => sprintf(
                    'PHP %s / post %s; Koma %s MB',
                    ini_get('upload_max_filesize') ?: 'unknown',
                    ini_get('post_max_size') ?: 'unknown',
                    (int) ceil((int) config('koma.archives.imports.max_archive_kb') / 1024),
                ),
                'ok' => true,
                'required' => false,
            ],
            [
                'label' => 'Public storage link',
                ...$this->storageLinkRequirement(),
                'required' => true,
            ],
        ];
    }

    protected function requirementsPass(): bool
    {
        return collect($this->requirements())
            ->every(fn (array $requirement) => ! $requirement['required'] || $requirement['ok']);
    }

    /**
     * @return array<int, array{id:string,name:string,description:string,enabled:bool,badge:string|null}>
     */
    protected function storageOptions(): array
    {
        $unavailable = $this->bucketUnavailable();

        return [
            [
                'id' => 'local',
                'name' => 'Local disk',
                'description' => 'A private folder on this server (storage/app/media). The default; most sites start here.',
                'enabled' => true,
                'badge' => null,
            ],
            [
                'id' => MediaStorage::S3,
                'name' => 'S3-compatible bucket',
                'description' => $unavailable ?? 'A private bucket at Amazon S3, Cloudflare R2, Backblaze B2, MinIO, or another S3-compatible provider. Readers still get every image through this site, and full-site backups include the bucket\'s media.',
                'enabled' => $unavailable === null,
                'badge' => $unavailable === null ? null : 'Unavailable',
            ],
        ];
    }

    /** @return list<string> */
    protected function storageChoices(): array
    {
        return $this->bucketUnavailable() === null ? ['local', MediaStorage::S3] : ['local'];
    }

    /**
     * Why the bucket cannot be chosen here, or null: the server environment
     * chooses media storage (O2), or PHP lacks an extension a bucket needs.
     */
    protected function bucketUnavailable(): ?string
    {
        if (MediaStorage::managedBy() !== MediaStorage::SETTINGS) {
            return 'Set by the server environment (MEDIA_DISK_DRIVER and the MEDIA_S3_* values), so it is chosen there.';
        }

        $missing = $this->missingBucketExtensions();

        return $missing === [] ? null : sprintf(
            'Needs the PHP %s %s, which this server does not have. Ask your host to enable %s, or keep the local disk.',
            implode(' and ', $missing),
            count($missing) === 1 ? 'extension' : 'extensions',
            count($missing) === 1 ? 'it' : 'them',
        );
    }

    /** @return array<string, string> extension => label */
    protected function bucketExtensions(): array
    {
        return (array) config('installer.bucket_extensions', []);
    }

    /** @return list<string> labels of the bucket extensions PHP lacks */
    protected function missingBucketExtensions(): array
    {
        return array_values(array_filter($this->bucketExtensions(), fn (string $label, string $extension) => ! extension_loaded($extension), ARRAY_FILTER_USE_BOTH));
    }

    /** Whether step 3 may be left: always for the local disk; for a bucket, once these values passed Test connection. */
    protected function storageReady(): bool
    {
        return $this->storageDriver !== MediaStorage::S3
            || ($this->bucketUnavailable() === null && $this->bucketTested());
    }

    protected function bucketTested(): bool
    {
        $tested = session()->get(self::TESTED_SESSION);
        $config = $this->bucketConfig();

        return is_string($tested) && ($config['driver'] ?? null) === MediaStorage::S3
            && hash_equals($tested, $this->fingerprint($config));
    }

    /**
     * The bucket disk the typed values and the held secret describe, by
     * Settings' rules (MediaStorage::settingsDiskConfig()).
     *
     * @return array<string, mixed>
     */
    protected function bucketConfig(): array
    {
        return MediaStorage::settingsDiskConfig($this->bucketValues() + [MediaStorage::SECRET_SETTING => $this->heldSecret()]);
    }

    /**
     * The typed bucket values as Settings would store them.
     *
     * @return array<string, mixed>
     */
    protected function bucketValues(): array
    {
        $values = [];
        foreach (self::bucketKeys() as $key) {
            $value = $this->bucket[$key] ?? null;
            $values[$key] = SettingsSchema::fields()[$key]['type'] === 'toggle' ? (bool) $value : trim(is_string($value) ? $value : '');
        }

        return $values;
    }

    /**
     * What the installer adds to the payload for a bucket: nothing for the
     * local disk, so a local install is exactly what it was.
     *
     * @return array<string, mixed>
     */
    protected function bucketPayload(): array
    {
        if ($this->storageDriver !== MediaStorage::S3) {
            return [];
        }

        return [
            'storage_bucket' => $this->bucketValues() + [MediaStorage::SECRET_SETTING => $this->heldSecret()],
            'storage_binding' => $this->binding(),
        ];
    }

    protected function heldSecret(): string
    {
        $held = session()->get(self::SECRET_SESSION);

        try {
            return is_string($held) ? Crypt::decryptString($held) : '';
        } catch (DecryptException) {
            return '';
        }
    }

    protected function binding(): string
    {
        $binding = session()->get(self::BINDING_SESSION);
        if (! is_string($binding) || $binding === '') {
            session()->put(self::BINDING_SESSION, $binding = StorageMarker::newBinding());
        }

        return $binding;
    }

    /**
     * A keyed hash of a bucket disk's settings, the secret included, so a
     * changed value needs a new test. It stays in this session.
     *
     * @param  array<string, mixed>  $config
     */
    protected function fingerprint(array $config): string
    {
        return hash_hmac('sha256', json_encode($config, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** Counts one bucket check against this visitor's minute. */
    protected function storageCheckAllowed(): bool
    {
        $limit = 'koma-installer-storage-check:'.request()->ip();
        if (RateLimiter::tooManyAttempts($limit, MediaStorage::CHECKS_PER_MINUTE)) {
            $this->addError('storage', 'Too many storage checks in a minute. Wait '.RateLimiter::availableIn($limit).' seconds, then try again.');

            return false;
        }

        RateLimiter::hit($limit, 60);

        return true;
    }

    /** @return list<string> the bucket fields of Settings → Media & Storage, but the secret */
    protected static function bucketKeys(): array
    {
        return array_values(array_filter(
            array_keys(array_filter(SettingsSchema::fields(), fn ($field) => ($field['panel'] ?? null) === 'storage')),
            fn (string $key) => $key !== MediaStorage::SECRET_SETTING,
        ));
    }

    /** @return array<string, array<int, mixed>> */
    protected function bucketRules(): array
    {
        $rules = [];
        foreach (self::bucketKeys() as $key) {
            $rules['bucket.'.$key] = SettingsSchema::fields()[$key]['rules'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    protected function bucketAttributes(): array
    {
        $attributes = [];
        foreach (self::bucketKeys() as $key) {
            $attributes['bucket.'.$key] = strtolower(SettingsSchema::fields()[$key]['label']);
        }

        return $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(): array
    {
        return [
            'language' => $this->language,
            'db_connection' => $this->dbConnection,
            'db_host' => $this->dbHost,
            'db_port' => $this->dbPort,
            'db_database' => $this->dbDatabase,
            'db_username' => $this->dbUsername,
            'db_password' => $this->dbPassword,
            'db_prefix' => $this->dbPrefix,
            'storage_driver' => $this->storageDriver,
            'site_title' => $this->siteTitle,
            'app_url' => $this->appUrl,
            'admin_name' => $this->adminName,
            'admin_email' => $this->adminEmail,
            'admin_password' => $this->adminPassword,
            'default_direction' => $this->defaultDirection,
            'mature_gate' => $this->matureGate,
            'discourage_indexing' => $this->discourageIndexing,
            'check_for_updates' => $this->checkForUpdates,
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function databaseRules(): array
    {
        $connections = $this->composeRuntime() ? ['mysql', 'mariadb'] : ['sqlite', 'mysql', 'mariadb'];

        $rules = [
            'dbConnection' => ['required', Rule::in($connections)],
            'dbDatabase' => ['required', 'string', 'max:255'],
            'dbPrefix' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9_]*$/'],
        ];

        if ($this->dbConnection !== 'sqlite') {
            $rules += [
                'dbHost' => ['required', 'string', 'max:255'],
                'dbPort' => ['required', 'integer', 'min:1', 'max:65535'],
                'dbUsername' => ['required', 'string', 'max:255'],
                'dbPassword' => ['nullable', 'string', 'max:255'],
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function messages(): array
    {
        return [
            'dbConnection.in' => $this->composeRuntime()
                ? 'Docker Compose installs use the bundled MariaDB service. SQLite is not supported here.'
                : 'Choose SQLite, MySQL, or MariaDB.',
        ];
    }

    protected function composeRuntime(): bool
    {
        return config('koma.runtime') === 'docker-compose';
    }

    protected function sqliteProblem(): ?string
    {
        $database = InstallerService::sqliteDatabasePath($this->dbDatabase);

        if ($database === ':memory:') {
            return null;
        }

        $directory = dirname($database);

        return is_dir($directory) && is_writable($directory)
            ? null
            : "The web server cannot write to {$directory}. Choose a writable location or use MySQL or MariaDB.";
    }

    protected function databaseFailureMessage(Throwable $exception): string
    {
        if ($exception instanceof InstallationException) {
            return $exception->publicMessage();
        }

        $compose = $this->composeRuntime();

        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RuntimeException && str_starts_with($cause->getMessage(), 'SQLite directory is not writable')) {
                return $this->sqliteProblem() ?? $cause->getMessage();
            }

            if (! $cause instanceof PDOException) {
                continue;
            }

            $code = is_int($cause->getCode()) && $cause->getCode() > 0
                ? $cause->getCode()
                : (int) ($cause->errorInfo[1] ?? 0);

            return match ($code) {
                1045 => 'The database server rejected the username or password.'
                    .($compose ? ' With Docker Compose, the password is the KOMA_DB_PASSWORD value in the Docker env file you started Compose with.' : ''),
                1044 => "That user is not allowed to use the database {$this->dbDatabase}.",
                1049 => "The database {$this->dbDatabase} does not exist on that server.",
                2002, 2005 => "Koma could not reach a database server at {$this->dbHost}:{$this->dbPort}."
                    .($compose ? ' Inside Docker Compose the database host is db.' : ''),
                default => 'Database connection failed. Verify the database details and server availability.',
            };
        }

        return 'Database connection failed. Verify the database details and server availability.';
    }

    protected function rules(): array
    {
        return $this->databaseRules() + [
            'language' => ['required', Rule::in(array_keys($this->languages()))],
            'storageDriver' => ['required', Rule::in($this->storageChoices())],
            'siteTitle' => ['required', 'string', 'max:120'],
            'appUrl' => ['required', 'url', 'max:255'],
            'adminName' => ['required', 'string', 'max:80'],
            'adminEmail' => ['required', 'email', 'max:255'],
            'adminPassword' => ['required', 'same:adminPasswordConfirmation', 'min:8', 'max:255'],
            'defaultDirection' => ['required', Rule::in(Series::DIRECTIONS)],
            'matureGate' => ['boolean'],
            'discourageIndexing' => ['boolean'],
            'checkForUpdates' => ['boolean'],
        ];
    }

    protected function validateSite(): void
    {
        $this->validate([
            'siteTitle' => ['required', 'string', 'max:120'],
            'appUrl' => ['required', 'url', 'max:255'],
            'adminName' => ['required', 'string', 'max:80'],
            'adminEmail' => ['required', 'email', 'max:255'],
            'adminPassword' => ['required', 'same:adminPasswordConfirmation', 'min:8', 'max:255'],
            'defaultDirection' => ['required', Rule::in(Series::DIRECTIONS)],
        ]);
    }

    /**
     * @return array{value:string,ok:bool}
     */
    protected function documentRootRequirement(): array
    {
        $expected = realpath(public_path());
        $reported = request()->server('DOCUMENT_ROOT');
        $actual = is_string($reported) && $reported !== '' ? realpath($reported) : false;

        if (is_string($expected) && is_string($actual) && $actual === $expected) {
            return ['value' => 'public/ directory ready', 'ok' => true];
        }

        return [
            'value' => 'must point to the package public/ directory',
            'ok' => false,
        ];
    }

    /**
     * @return array{value:string,ok:bool}
     */
    protected function environmentRequirement(): array
    {
        if (config('installer.environment_mode') === 'process') {
            return ['value' => 'managed by process environment', 'ok' => true];
        }

        if (app()->environment('testing') && ! config('installer.verify_environment_in_tests')) {
            return ['value' => 'not checked in the test environment', 'ok' => true];
        }

        $path = (string) config('installer.environment_path', base_path('.env'));

        if (! file_exists($path)) {
            return is_writable(dirname($path))
                ? ['value' => 'will be created with mode 0600', 'ok' => true]
                : ['value' => 'directory is not writable', 'ok' => false];
        }

        if (! is_file($path)) {
            return ['value' => 'path is occupied by a non-file', 'ok' => false];
        }

        if (! is_readable($path) || ! is_writable($path)) {
            return ['value' => 'must be readable and writable by PHP', 'ok' => false];
        }

        $mode = fileperms($path) & 0777;
        if ($mode !== 0600) {
            return [
                'value' => sprintf('mode %04o is unsafe; run chmod 600 .env', $mode),
                'ok' => false,
            ];
        }

        return ['value' => 'read/write ready with mode 0600', 'ok' => true];
    }

    protected function databaseExtensionAvailable(): bool
    {
        return $this->dbConnection === 'sqlite'
            ? extension_loaded('pdo_sqlite')
            : extension_loaded('pdo_mysql');
    }

    protected function validApplicationKey(): bool
    {
        $key = (string) config('app.key', '');

        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);

            return $decoded !== false && strlen($decoded) === 32;
        }

        return strlen($key) === 32;
    }

    /**
     * @return array{value:string,ok:bool}
     */
    protected function runtimePathRequirement(): array
    {
        $paths = (array) config('installer.runtime_paths', []);

        foreach ($paths as $label => $path) {
            $probe = null;

            try {
                if (! is_string($path) || $path === '') {
                    throw new \RuntimeException('Invalid runtime path.');
                }
                File::ensureDirectoryExists($path);
                $probe = $path.'/.koma-write-probe-'.str()->uuid();

                if (File::put($probe, 'ready') === false
                    || File::get($probe) !== 'ready'
                    || ! File::delete($probe)) {
                    throw new \RuntimeException('Runtime path probe failed.');
                }
            } catch (Throwable) {
                return [
                    'value' => sprintf('%s is not create/read/delete ready', (string) $label),
                    'ok' => false,
                ];
            } finally {
                if (is_string($probe) && is_file($probe)) {
                    @unlink($probe);
                }
            }
        }

        return ['value' => 'all create/read/delete probes passed', 'ok' => true];
    }

    /**
     * @return array{value:string,ok:bool}
     */
    protected function storageLinkRequirement(): array
    {
        $link = public_path('storage');
        $target = storage_path('app/public');

        if (is_link($link)) {
            return realpath($link) === realpath($target)
                ? ['value' => 'ready', 'ok' => true]
                : ['value' => 'invalid target; installer will repair', 'ok' => true];
        }

        if (file_exists($link)) {
            return ['value' => 'occupied by a file or directory', 'ok' => false];
        }

        return ['value' => 'will create', 'ok' => is_writable(public_path())];
    }

    protected function authorizeAction(): bool
    {
        if (app(InstallerSetupAuthority::class)->authorized(request())) {
            return true;
        }

        $this->setupError = 'Enter the setup token generated on the server before continuing.';

        return false;
    }

    public function render()
    {
        $setupAuthorized = app(InstallerSetupAuthority::class)->authorized(request());

        return view('livewire.install.installer', [
            'setupAuthorized' => $setupAuthorized,
            'languages' => $setupAuthorized ? $this->languages() : [],
            'requirements' => $setupAuthorized ? $this->requirements() : [],
            'requirementsPass' => $setupAuthorized && $this->requirementsPass(),
            'storageOptions' => $setupAuthorized ? $this->storageOptions() : [],
            'storageEnvironment' => $setupAuthorized && MediaStorage::managedBy() !== MediaStorage::SETTINGS
                ? app(MediaStorage::class)->summary() : null,
            'storageReady' => $setupAuthorized && $this->storageReady(),
            'storageHints' => MediaStorage::PROVIDER_HINTS[$this->provider()],
            'secretHeld' => $setupAuthorized && $this->heldSecret() !== '',
            'composeRuntime' => $setupAuthorized && $this->composeRuntime(),
            'sqliteProblem' => $setupAuthorized && $this->dbConnection === 'sqlite' ? $this->sqliteProblem() : null,
        ]);
    }
}
