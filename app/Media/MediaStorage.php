<?php

namespace App\Media;

use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Which media storage this site uses, whether it is set up correctly, and
 * whether it answers. Media stays on the local disk unless the environment
 * sets MEDIA_DISK_DRIVER=s3 with the MEDIA_S3_* values, or, on a site whose
 * environment sets neither, Settings → Media & Storage switches to a bucket
 * (managedBy(), docs/storage.md).
 *
 * The bucket disk always gets its credentials from those values: never from
 * AWS_* variables, ~/.aws files, or an instance metadata address. Settings it
 * cannot use give a disk that refuses every call (UnavailableMediaAdapter),
 * so the app still boots and koma:doctor names the value to fix. A bucket
 * address typed in Settings is held to BucketAddress's rules before any
 * check connects to it.
 *
 * Nothing here returns or logs the secret, the access key, the endpoint's
 * answers, or a signed URL.
 */
final class MediaStorage
{
    public const LOCAL = 'local';

    public const S3 = 's3';

    /** The server environment chooses media storage; Settings show it read-only. */
    public const ENVIRONMENT = 'environment';

    /** The settings table chooses media storage (media_disk and the bucket values). */
    public const SETTINGS = 'settings';

    /** The setting that names the media disk on a Settings-managed site: local or s3. */
    public const DISK_SETTING = 'media_disk';

    /** Settings-managed bucket values: setting key => the variable it stands in for. */
    public const SETTING_KEYS = [
        'media_s3_bucket' => 'MEDIA_S3_BUCKET',
        'media_s3_region' => 'MEDIA_S3_REGION',
        'media_s3_endpoint' => 'MEDIA_S3_ENDPOINT',
        'media_s3_access_key_id' => 'MEDIA_S3_ACCESS_KEY_ID',
        'media_s3_secret_access_key' => 'MEDIA_S3_SECRET_ACCESS_KEY',
        'media_s3_path_style' => 'MEDIA_S3_PATH_STYLE',
        'media_s3_prefix' => 'MEDIA_S3_PREFIX',
    ];

    /** The provider preset, a hint for the form only. */
    public const PROVIDER_SETTING = 'media_s3_provider';

    /** The secret's setting, encrypted with APP_KEY like the SMTP password. */
    public const SECRET_SETTING = 'media_s3_secret_access_key';

    /** How the Settings form names each variable, in its messages. */
    public const FIELD_LABELS = [
        'MEDIA_S3_BUCKET' => 'Bucket',
        'MEDIA_S3_REGION' => 'Region',
        'MEDIA_S3_ENDPOINT' => 'Endpoint',
        'MEDIA_S3_ACCESS_KEY_ID' => 'Access key ID',
        'MEDIA_S3_SECRET_ACCESS_KEY' => 'Secret access key',
        'MEDIA_S3_PATH_STYLE' => 'Path-style addressing',
        'MEDIA_S3_PREFIX' => 'Prefix',
    ];

    /** Hints for each provider preset (O10); every value stays editable. */
    public const PROVIDER_HINTS = [
        'generic' => ['endpoint' => 'https://s3.example.com', 'region' => 'us-east-1',
            'note' => 'Use the provider\'s S3 address and region.'],
        'aws' => ['endpoint' => 'Leave empty for Amazon S3', 'region' => 'eu-west-1',
            'note' => 'Leave the endpoint empty. The region is the bucket\'s own.'],
        'r2' => ['endpoint' => 'https://<account-id>.r2.cloudflarestorage.com', 'region' => 'auto',
            'note' => 'The region is auto. Use the access key ID and secret of an R2 API token.'],
        'b2' => ['endpoint' => 'https://s3.<region>.backblazeb2.com', 'region' => 'us-west-004',
            'note' => 'The region is the one in the endpoint address.'],
        'minio' => ['endpoint' => 'https://minio.example.net', 'region' => 'us-east-1',
            'note' => 'MinIO needs path-style addressing.'],
    ];

    /**
     * Checks of typed bucket values (Test connection, a switch, a checked
     * save) one administrator, or one installer visitor, may run in a
     * minute: each makes this server connect to a typed address.
     */
    public const CHECKS_PER_MINUTE = 6;

    /** The disk driver for settings that cannot be used. */
    public const UNAVAILABLE_DRIVER = 'koma-media-unavailable';

    /** Seconds allowed to connect to the bucket. */
    public const CONNECT_TIMEOUT = 5;

    /**
     * Seconds allowed for one whole request, so a provider that hangs holds
     * a reader's image request for at most two of these.
     */
    public const REQUEST_TIMEOUT = 15;

    /** Attempts per request: one retry, for a provider's passing error. */
    public const MAX_ATTEMPTS = 2;

    /**
     * Seconds one request may take while a full-site backup or restore
     * copies media, where one slow upload of a large file would otherwise
     * fail the whole run.
     */
    public const TRANSFER_TIMEOUT = 300;

    /** Seconds Health and Settings reuse a full check. */
    public const CHECK_CACHE_SECONDS = 300;

    /** What each failure code means and how to fix it. */
    public const PROBLEMS = [
        'unsupported_driver' => 'MEDIA_DISK_DRIVER must be local or s3.',
        'not_configured' => 'The bucket settings are incomplete. See docs/storage.md.',
        'unreachable' => 'KomaEngine could not connect to the bucket. Check MEDIA_S3_ENDPOINT and MEDIA_S3_REGION, and that this server can reach the provider.',
        'tls' => 'The bucket address\'s TLS certificate could not be verified. Check that MEDIA_S3_ENDPOINT is the provider\'s https:// address.',
        'auth' => 'The provider rejected the access key. Check MEDIA_S3_ACCESS_KEY_ID, MEDIA_S3_SECRET_ACCESS_KEY, and MEDIA_S3_REGION.',
        'no_bucket' => 'The bucket does not exist at this address. Check MEDIA_S3_BUCKET, MEDIA_S3_REGION, and MEDIA_S3_ENDPOINT, and create the bucket first.',
        'denied_write' => 'The access key may not write to the bucket. Its policy needs s3:PutObject on the bucket\'s objects.',
        'denied_read' => 'The access key may not read from the bucket. Its policy needs s3:GetObject on the bucket\'s objects.',
        'denied_list' => 'The access key may not list the bucket. Its policy needs s3:ListBucket on the bucket.',
        'denied_delete' => 'The access key may not delete from the bucket. Its policy needs s3:DeleteObject on the bucket\'s objects.',
        'clock_skew' => 'The provider refused the request because this server\'s clock is wrong. Set the clock from a time server (NTP).',
        'marker_mismatch' => 'This bucket prefix belongs to another copy of the site: its .koma/site.json names a different site. Give this site a prefix of its own (MEDIA_S3_PREFIX).',
        'foreign_objects' => 'The bucket prefix already holds files that KomaEngine did not put there. Use an empty prefix of its own (MEDIA_S3_PREFIX).',
        'settings_bucket_ignored' => 'Settings → Media & Storage keep media in a bucket, but MEDIA_S3_* values in the server environment now choose media storage, and MEDIA_DISK_DRIVER=local selects the local disk, where that media is not. Set MEDIA_DISK_DRIVER=s3 with that bucket\'s values, or remove the MEDIA_S3_* values so Settings choose again.',
        'address_refused' => 'The bucket address leads to a loopback, link-local, cloud metadata, or reserved network address, which KomaEngine does not contact. Use the provider\'s public address in MEDIA_S3_ENDPOINT.',
        'unexpected' => 'The bucket did not answer the :step step as expected. Check the provider\'s status and docs/storage.md.',
    ];

    /** Warnings never make a site unready. */
    public const WARNINGS = [
        'public_read' => 'Anyone can read files in the media bucket without a key, which exposes paid and private pages. Make the bucket private.',
    ];

    private const CHECK_CACHE_KEY = 'koma.media_storage.check.';

    private const PROBE_FOLDER = '.koma';

    /** Error codes that mean the provider did not accept the credentials. */
    private const AUTH_ERRORS = ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'InvalidToken', 'ExpiredToken',
        'AuthorizationHeaderMalformed', 'InvalidSecurity'];

    /** cURL errors of a TLS connection, as numbers so no extension is needed. */
    private const TLS_ERRORS = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    public function __construct(
        private readonly StorageMarker $marker,
        private readonly BucketAddress $address,
    ) {}

    /**
     * Every setting that describes a Settings-managed bucket, the provider
     * hint included. A restored copy of the site never keeps the source's
     * (SiteBackupRestorer).
     *
     * @return list<string>
     */
    public static function bucketSettingKeys(): array
    {
        return [...array_keys(self::SETTING_KEYS), self::PROVIDER_SETTING];
    }

    /**
     * ENVIRONMENT or SETTINGS, as config/filesystems.php decided from the
     * environment. Without that value the environment decides, so Settings
     * never take over a site by accident.
     */
    public static function managedBy(): string
    {
        return config('filesystems.media_managed_by') === self::SETTINGS ? self::SETTINGS : self::ENVIRONMENT;
    }

    /**
     * The bucket disk for Settings-managed values (setting key => value,
     * the secret already decrypted), held to diskConfig()'s rules and
     * settingsProblems(). Problems name the form's fields, not variables.
     * $secretUnreadable: a secret is stored but this APP_KEY cannot decrypt
     * it, as after a restore onto a new key.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function settingsDiskConfig(array $values, bool $secretUnreadable = false): array
    {
        $environment = ['MEDIA_DISK_DRIVER' => self::S3, 'MEDIA_S3_ALLOW_HTTP' => config('filesystems.media_allow_http')];
        foreach (self::SETTING_KEYS as $key => $name) {
            $environment[$name] = $values[$key] ?? null;
        }

        $config = self::diskConfig($environment);
        $invalid = ($config['driver'] ?? null) === self::UNAVAILABLE_DRIVER ? (array) $config['invalid'] : [];
        $invalid = self::settingsProblems($environment) + $invalid;
        if ($secretUnreadable) {
            $invalid['MEDIA_S3_SECRET_ACCESS_KEY'] = 'cannot be decrypted with this site\'s APP_KEY; enter it again';
        }

        if ($invalid === []) {
            return $config;
        }

        $labelled = [];
        foreach ($invalid as $name => $reason) {
            $labelled[self::FIELD_LABELS[$name] ?? $name] = $reason;
        }

        return self::unavailable(self::S3, $labelled);
    }

    /**
     * Settings' rules on top of diskConfig()'s, for values an administrator
     * types: a bucket name as S3 defines it, an endpoint that BucketAddress
     * accepts, and a prefix that does not start with /.
     *
     * @param  array<string, mixed>  $environment  variable name => value
     * @return array<string, string> variable name => what is wrong
     */
    public static function settingsProblems(array $environment): array
    {
        $text = fn (string $name): string => is_string($environment[$name] ?? null) ? trim($environment[$name]) : '';
        $problems = [];

        $bucket = $text('MEDIA_S3_BUCKET');
        if ($bucket !== '' && preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $bucket) !== 1) {
            $problems['MEDIA_S3_BUCKET'] = 'must be 3 to 63 lowercase letters, digits, dots, or hyphens, starting and ending with a letter or digit';
        }

        $endpoint = $text('MEDIA_S3_ENDPOINT');
        if ($endpoint !== '' && ($refusal = BucketAddress::refusal($endpoint, self::flag($environment['MEDIA_S3_ALLOW_HTTP'] ?? null) === true)) !== null) {
            $problems['MEDIA_S3_ENDPOINT'] = $refusal;
        }

        if (str_starts_with($text('MEDIA_S3_PREFIX'), '/')) {
            $problems['MEDIA_S3_PREFIX'] = 'must not start with /';
        }

        return $problems;
    }

    /**
     * Each problem of a bucket disk built from typed values, as messages
     * for the form field (setting key) it belongs to. They name the field
     * and the rule, never the value.
     *
     * @param  array<string, mixed>  $config  from settingsDiskConfig()
     * @return array<string, list<string>>
     */
    public static function fieldProblems(array $config): array
    {
        if (($config['driver'] ?? null) === self::S3) {
            return [];
        }

        $keys = [];
        foreach (self::SETTING_KEYS as $key => $name) {
            $keys[self::FIELD_LABELS[$name]] = $key;
        }

        $problems = [];
        foreach ((array) ($config['invalid'] ?? []) as $label => $reason) {
            $problems[$keys[$label] ?? 'media_s3_endpoint'][] = $label.' '.$reason.'.';
        }

        return $problems;
    }

    /**
     * What a provider preset fills in: path-style addressing, and R2's
     * region when none is typed yet. Hints only; the driver is the same.
     *
     * @param  array<string, mixed>  $values  setting key => value
     * @return array<string, mixed>
     */
    public static function applyPreset(string $provider, array $values): array
    {
        $pathStyle = ['aws' => false, 'r2' => false, 'b2' => false, 'minio' => true][$provider] ?? null;
        if ($pathStyle !== null) {
            $values['media_s3_path_style'] = $pathStyle;
        }
        if ($provider === 'r2' && trim((string) ($values['media_s3_region'] ?? '')) === '') {
            $values['media_s3_region'] = 'auto';
        }

        return $values;
    }

    /**
     * Test connection's text for a bucket that passed the probe.
     *
     * @param  array<string, mixed>  $config  bucket disk settings from diskConfig()
     */
    public static function connectedText(array $config): string
    {
        return 'Connected. KomaEngine wrote, read, listed, and deleted a test file in '.self::summarize(self::describeBucket($config)).'.';
    }

    /** What a prefix state from inspect() means. */
    public static function prefixText(?string $prefix): string
    {
        return match ($prefix) {
            'empty' => 'The prefix is empty, so this site can use it.',
            'this_site' => 'The prefix is this site\'s: its marker names this site.',
            'other_site' => self::problemText('marker_mismatch'),
            'foreign' => self::problemText('foreign_objects'),
            default => self::problemText('unexpected', 'marker'),
        };
    }

    /**
     * A failure code's text. On a Settings-managed site it names the form's
     * fields instead of the MEDIA_S3_* variables.
     */
    public static function problemText(?string $code, ?string $step = null): string
    {
        $text = str_replace(':step', $step ?? 'check', self::PROBLEMS[$code] ?? self::PROBLEMS['unexpected']);

        return self::managedBy() === self::SETTINGS
            ? strtr(str_replace('in MEDIA_S3_ENDPOINT', 'as the Endpoint', $text), self::FIELD_LABELS)
            : $text;
    }

    /**
     * The media disk for a MEDIA_DISK_DRIVER other than local, from the
     * environment values by variable name. Called from config/filesystems.php,
     * so the result is plain data that config:cache can store.
     *
     * @param  array<string, mixed>  $environment
     * @return array<string, mixed>
     */
    public static function diskConfig(array $environment): array
    {
        if (($environment['MEDIA_DISK_DRIVER'] ?? null) !== self::S3) {
            return self::unavailable('unsupported', ['MEDIA_DISK_DRIVER' => 'must be local or s3']);
        }

        $text = fn (string $name): string => is_string($environment[$name] ?? null) ? trim($environment[$name]) : '';
        $invalid = [];

        foreach (['MEDIA_S3_BUCKET', 'MEDIA_S3_REGION', 'MEDIA_S3_ACCESS_KEY_ID', 'MEDIA_S3_SECRET_ACCESS_KEY'] as $name) {
            if ($text($name) === '') {
                $invalid[$name] = 'is not set';
            }
        }

        $bucket = $text('MEDIA_S3_BUCKET');
        if ($bucket !== '' && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $bucket) !== 1) {
            $invalid['MEDIA_S3_BUCKET'] = 'must be a bucket name, without slashes or spaces';
        }

        $region = $text('MEDIA_S3_REGION');
        if ($region !== '' && preg_match('/\A[A-Za-z0-9-]{1,64}\z/', $region) !== 1) {
            $invalid['MEDIA_S3_REGION'] = 'must be a region name such as us-east-1 or auto';
        }

        $pathStyle = self::flag($environment['MEDIA_S3_PATH_STYLE'] ?? null);
        $allowHttp = self::flag($environment['MEDIA_S3_ALLOW_HTTP'] ?? null);
        foreach (['MEDIA_S3_PATH_STYLE' => $pathStyle, 'MEDIA_S3_ALLOW_HTTP' => $allowHttp] as $name => $value) {
            if ($value === null) {
                $invalid[$name] = 'must be true or false';
            }
        }

        $endpoint = $text('MEDIA_S3_ENDPOINT');
        if ($endpoint !== '') {
            $parts = parse_url($endpoint);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));

            if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === ''
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                $invalid['MEDIA_S3_ENDPOINT'] = 'must be an https:// address with no user name, password, query, or fragment';
            } elseif ($scheme === 'http' && $allowHttp !== true) {
                $invalid['MEDIA_S3_ENDPOINT'] = 'uses http://, which needs MEDIA_S3_ALLOW_HTTP=true (only for a test server on a private network)';
            }
        }

        $prefix = trim($text('MEDIA_S3_PREFIX'), '/');
        if ($prefix !== '' && (strlen($prefix) > 512 || preg_match('/[\x00-\x1F\x7F\\\\]/', $prefix) === 1
            || array_intersect(explode('/', $prefix), ['', '.', '..']) !== [])) {
            $invalid['MEDIA_S3_PREFIX'] = 'must be a plain folder path such as komaengine or sites/komaengine';
        }

        if ($invalid !== []) {
            return self::unavailable(self::S3, $invalid);
        }

        return array_filter([
            'driver' => self::S3,
            // Explicit credentials, so the SDK never looks for others.
            'credentials' => ['key' => $text('MEDIA_S3_ACCESS_KEY_ID'), 'secret' => $text('MEDIA_S3_SECRET_ACCESS_KEY')],
            'region' => $region,
            'bucket' => $bucket,
            'endpoint' => $endpoint === '' ? null : $endpoint,
            'use_path_style_endpoint' => $pathStyle,
            'root' => $prefix,
            // Laravel's S3 driver defaults to public objects; media never is.
            'visibility' => 'private',
            'throw' => false,
            'report' => false,
            // Settings from the environment and ~/.aws are not read, and an
            // empty endpoint means Amazon S3, not an AWS_ENDPOINT_URL.
            'use_aws_shared_config_files' => false,
            'ignore_configured_endpoint_urls' => true,
            'use_fips_endpoint' => false,
            'use_dual_stack_endpoint' => false,
            'csm' => false,
            // Since early 2025 the SDK adds checksums that R2, B2, and MinIO
            // may reject; send and check them only where S3 requires them.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'retries' => ['mode' => 'standard', 'max_attempts' => self::MAX_ATTEMPTS],
            'http' => ['connect_timeout' => self::CONNECT_TIMEOUT, 'timeout' => self::REQUEST_TIMEOUT],
        ], fn ($value) => $value !== null);
    }

    /** local, s3, or unsupported. */
    public function driver(): string
    {
        $config = $this->config();

        return match ($config['driver'] ?? null) {
            self::LOCAL => self::LOCAL,
            self::S3 => self::S3,
            self::UNAVAILABLE_DRIVER => ($config['selected'] ?? null) === self::S3 ? self::S3 : 'unsupported',
            default => 'unsupported',
        };
    }

    /** Whether media is on the local disk, as before 1.4. */
    public function isLocal(): bool
    {
        return ($this->config()['driver'] ?? null) === self::LOCAL;
    }

    /**
     * The variables that need fixing, each with what is wrong. Never a value.
     *
     * @return array<string, string>
     */
    public function configured(): array
    {
        $config = $this->config();

        return match ($config['driver'] ?? null) {
            self::LOCAL, self::S3 => [],
            self::UNAVAILABLE_DRIVER => (array) ($config['invalid'] ?? []),
            default => ['MEDIA_DISK_DRIVER' => 'must be local or s3'],
        };
    }

    /**
     * Where media is kept: the driver and, for a bucket, its name, the
     * endpoint's scheme and host, the region, and the prefix. Never a
     * credential.
     *
     * @return array{driver: string, bucket?: string, endpoint?: string, region?: string, prefix?: string}
     */
    public function describe(): array
    {
        $config = $this->config();

        if (($config['driver'] ?? null) !== self::S3) {
            return ['driver' => $this->driver()];
        }

        return self::describeBucket($config);
    }

    /**
     * describe() for any bucket disk settings, such as a restore target's.
     *
     * @param  array<string, mixed>  $config
     * @return array{driver: string, bucket: string, endpoint: string, region: string, prefix: string}
     */
    public static function describeBucket(array $config): array
    {
        $endpoint = 'Amazon S3';
        if (is_string($config['endpoint'] ?? null) && ($parts = parse_url($config['endpoint'])) !== false) {
            $endpoint = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        }

        return [
            'driver' => self::S3,
            'bucket' => (string) ($config['bucket'] ?? ''),
            'endpoint' => $endpoint,
            'region' => (string) ($config['region'] ?? ''),
            'prefix' => (string) ($config['root'] ?? ''),
        ];
    }

    /** describe() as one line for an administrator. */
    public function summary(): string
    {
        return self::summarize($this->describe());
    }

    /**
     * A describe() result as one line.
     *
     * @param  array<string, string>  $where
     */
    public static function summarize(array $where): string
    {
        return match ($where['driver']) {
            self::LOCAL => 'Local disk (storage/app/media)',
            self::S3 => isset($where['bucket'])
                ? sprintf('Bucket "%s" at %s, region %s, %s', $where['bucket'], $where['endpoint'], $where['region'],
                    $where['prefix'] === '' ? 'whole bucket' : 'prefix "'.$where['prefix'].'"')
                : 'Bucket (settings incomplete)',
            default => 'Unsupported MEDIA_DISK_DRIVER',
        };
    }

    /**
     * Whether media storage is ready. A local disk always is. A bucket must
     * be configured, then answer.
     *
     * The full check writes, reads, lists, and deletes a probe object under
     * .koma/, asks whether the probe can be read without a key, and checks or
     * claims the prefix's marker (StorageMarker). The quick check, for the
     * container healthcheck that runs every few seconds, only reads the
     * marker. With no marker yet it reuses the last full check, or runs one,
     * so a bucket that cannot be claimed is not written to every few seconds.
     *
     * A cached result is at most CHECK_CACHE_SECONDS old; every full check
     * refreshes it.
     */
    public function check(bool $full = true, bool $cached = false): MediaStorageStatus
    {
        if (($settled = $this->withoutBucket()) !== null) {
            return $settled;
        }

        if (! $full) {
            return $this->quickCheck();
        }

        if ($cached && ($remembered = $this->remembered()) !== null) {
            return $remembered;
        }

        $status = $this->fullCheck();
        $this->remember($status);

        return $status;
    }

    /**
     * The probe alone: write, read back, try without a key, list, delete.
     * With $config, it probes that bucket instead of the media disk, such as
     * the bucket a migration is about to move media into.
     *
     * @param  array<string, mixed>|null  $config  bucket disk settings from diskConfig()
     */
    public function probe(?array $config = null): MediaStorageStatus
    {
        if ($config === null && ($settled = $this->withoutBucket()) !== null) {
            return $settled;
        }

        $config = $this->probeConfig($config);
        if ($config instanceof MediaStorageStatus) {
            return $config;
        }
        $operator = Storage::build($config)->getDriver();
        $key = self::PROBE_FOLDER.'/probe-'.bin2hex(random_bytes(8));
        $bytes = 'koma media probe '.bin2hex(random_bytes(16));
        $step = 'write';
        $written = false;
        $warnings = [];

        try {
            $operator->write($key, $bytes);
            $written = true;

            $step = 'read';
            if (! hash_equals($bytes, $operator->read($key))) {
                return $this->failure(null, 'read');
            }

            if ($this->readableWithoutKey($key, $config)) {
                $warnings[] = 'public_read';
            }

            $step = 'list';
            $listed = false;
            foreach ($operator->listContents(self::PROBE_FOLDER, false) as $item) {
                if ($item->path() === $key) {
                    $listed = true;
                    break;
                }
            }
            if (! $listed) {
                return $this->failure(null, 'list');
            }

            $step = 'delete';
            $operator->delete($key);
            $written = false;
        } catch (Throwable $exception) {
            return $this->failure($exception, $step);
        } finally {
            if ($written) {
                try {
                    $operator->delete($key);
                } catch (Throwable) {
                    // The failure is already reported; a probe object is tiny.
                }
            }
        }

        return new MediaStorageStatus(true, warnings: $warnings, checkedAt: time());
    }

    /**
     * The probe on any bucket disk settings, then what its prefix holds:
     * empty (nothing but KomaEngine's .koma/ files), this_site (its marker
     * names this site), other_site (its marker names another copy of the
     * site), or foreign (files KomaEngine did not put there). Reads only;
     * nothing is claimed. The prefix state is null when the probe failed.
     * $binding stands in for this site's stored one, for the installer,
     * whose site has no settings yet.
     *
     * @param  array<string, mixed>  $config  bucket disk settings from diskConfig()
     * @return array{0: MediaStorageStatus, 1: ?string}
     */
    public function inspect(array $config, ?string $binding = null): array
    {
        $status = $this->probe($config);
        if (! $status->ready) {
            return [$status, null];
        }

        $config = $this->probeConfig($config);
        if ($config instanceof MediaStorageStatus) {
            return [$config, null];
        }

        try {
            $operator = Storage::build($config)->getDriver();
            $marker = $this->marker->read($operator);
            if ($marker !== null) {
                return [$status, $this->marker->verify($marker, $binding) === null ? 'this_site' : 'other_site'];
            }

            foreach ($operator->listContents('', true) as $item) {
                if ($item->isFile() && ! str_starts_with($item->path(), self::PROBE_FOLDER.'/')) {
                    return [$status, 'foreign'];
                }
            }
        } catch (Throwable $exception) {
            return [$this->failure($exception, 'marker'), null];
        }

        return [$status, 'empty'];
    }

    /**
     * The bucket disk settings a check connects with: on a Settings-managed
     * site, pinned to addresses BucketAddress accepted. Public for the
     * Settings switch, which claims a prefix with them.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>|MediaStorageStatus the failure when the address is refused
     */
    public function connectConfig(array $config): array|MediaStorageStatus
    {
        if (self::managedBy() !== self::SETTINGS) {
            return $config;
        }

        try {
            return $this->address->pin($config);
        } catch (BucketAddressRefused $refused) {
            return $this->failure(null, 'connect', $refused->problem);
        }
    }

    /** Drops the remembered full check, after the bucket settings changed. */
    public function forgetCheck(): void
    {
        try {
            Cache::forget($this->cacheKey());
        } catch (Throwable) {
            // Nothing remembered, or no cache to remember in.
        }
    }

    /**
     * Bucket disk settings for copying media in a full-site backup or
     * restore: the same bucket and credentials, with TRANSFER_TIMEOUT for
     * each request.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function transferConfig(array $config): array
    {
        $config['http'] = ['connect_timeout' => self::CONNECT_TIMEOUT, 'timeout' => self::TRANSFER_TIMEOUT];

        return $config;
    }

    /**
     * Log fields for a failed media storage call: the error's class and the
     * provider's error code and HTTP status. Never a message, which can name
     * the endpoint or a key.
     *
     * @return array{error: class-string, storage_code: ?string, storage_status: ?int}
     */
    public static function failureContext(Throwable $failure): array
    {
        $aws = self::awsCause($failure);

        return [
            'error' => $failure::class,
            'storage_code' => $aws?->getAwsErrorCode(),
            'storage_status' => $aws?->getStatusCode(),
        ];
    }

    /** The AWS SDK error behind a failure, if any. */
    public static function awsCause(?Throwable $failure): ?AwsException
    {
        while ($failure !== null && ! $failure instanceof AwsException) {
            $failure = $failure->getPrevious();
        }

        return $failure;
    }

    /**
     * The answer when there is no usable bucket to ask: ready on the local
     * disk, otherwise the settings to fix. Null for a configured bucket.
     */
    private function withoutBucket(): ?MediaStorageStatus
    {
        if ($this->isLocal()) {
            return new MediaStorageStatus(true, checkedAt: time());
        }

        if (($invalid = $this->configured()) !== []) {
            return new MediaStorageStatus(false, $this->driver() === self::S3 ? 'not_configured' : 'unsupported_driver',
                invalid: $invalid, checkedAt: time());
        }

        return null;
    }

    private function quickCheck(): MediaStorageStatus
    {
        $config = $this->probeConfig();
        if ($config instanceof MediaStorageStatus) {
            return $config;
        }
        $operator = Storage::build($config)->getDriver();

        try {
            $marker = $this->marker->read($operator);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'read');
        }

        if ($marker === null) {
            return $this->check(cached: true);
        }

        $code = $this->marker->verify($marker);

        return $code === null ? new MediaStorageStatus(true, checkedAt: time()) : $this->failure(null, 'marker', $code);
    }

    private function fullCheck(): MediaStorageStatus
    {
        $probe = $this->probe();

        if (! $probe->ready) {
            return $probe;
        }

        $config = $this->probeConfig();
        if ($config instanceof MediaStorageStatus) {
            return $config;
        }
        $operator = Storage::build($config)->getDriver();

        try {
            $marker = $this->marker->read($operator);
            $code = $marker === null ? $this->marker->claim($operator) : $this->marker->verify($marker);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'marker');
        }

        if ($code !== null) {
            return $this->failure(null, 'marker', $code);
        }

        return $probe;
    }

    /**
     * Whether an unsigned request can read an object: a public bucket would
     * hand paid pages to anyone who guesses a key.
     *
     * @param  array<string, mixed>  $config
     */
    private function readableWithoutKey(string $key, array $config): bool
    {
        try {
            return Storage::build(['credentials' => false] + $config)->getDriver()->fileExists($key);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The media disk's settings, or the given bucket's, for a check: the
     * same bucket, credentials, and timeouts, one attempt, errors thrown,
     * and the address held to connectConfig().
     *
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>|MediaStorageStatus
     */
    private function probeConfig(?array $config = null): array|MediaStorageStatus
    {
        $config ??= $this->config();
        $config['retries'] = ['mode' => 'standard', 'max_attempts' => 1];
        $config['throw'] = true;

        return $this->connectConfig($config);
    }

    private function failure(?Throwable $exception, string $step, ?string $code = null): MediaStorageStatus
    {
        $code ??= $exception === null ? 'unexpected' : self::failureCode($exception, $step);

        Log::warning('Media storage check failed.', ['code' => $code, 'step' => $step]
            + ($exception === null ? [] : self::failureContext($exception)));

        return MediaStorageStatus::failed($code, $step);
    }

    /**
     * The fixed code for a failed bucket call at a step (write, read, list,
     * delete, or another name), as the checks report it.
     */
    public static function failureCode(Throwable $exception, string $step): string
    {
        $aws = self::awsCause($exception);

        if ($aws === null) {
            return 'unexpected';
        }

        // No answer at all: a TLS failure, or nothing to connect to.
        if ($aws->getResponse() === null) {
            return self::tlsFailure($aws) ? 'tls' : 'unreachable';
        }

        $code = $aws->getAwsErrorCode();

        return match (true) {
            in_array($code, self::AUTH_ERRORS, true) => 'auth',
            $code === 'NoSuchBucket' => 'no_bucket',
            in_array($code, ['RequestTimeTooSkewed', 'RequestExpired'], true) => 'clock_skew',
            $code === 'AccessDenied' || $code === 'AllAccessDisabled' || $aws->getStatusCode() === 403 => match ($step) {
                'write', 'read', 'list', 'delete' => 'denied_'.$step,
                default => 'unexpected',
            },
            default => 'unexpected',
        };
    }

    private static function tlsFailure(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (method_exists($cause, 'getHandlerContext')
                && in_array((int) ($cause->getHandlerContext()['errno'] ?? 0), self::TLS_ERRORS, true)) {
                return true;
            }
        }

        return false;
    }

    private function remembered(): ?MediaStorageStatus
    {
        try {
            $values = Cache::get($this->cacheKey());
        } catch (Throwable) {
            return null;
        }

        return is_array($values) ? MediaStorageStatus::fromArray($values) : null;
    }

    private function remember(MediaStorageStatus $status): void
    {
        try {
            Cache::put($this->cacheKey(), $status->toArray(), self::CHECK_CACHE_SECONDS);
        } catch (Throwable) {
            // Without a cache, Health checks again next time.
        }
    }

    /** One cache entry per bucket, so a changed setting is checked afresh. */
    private function cacheKey(): string
    {
        return self::CHECK_CACHE_KEY.hash('sha256', json_encode($this->describe(), JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return (array) config('filesystems.disks.media', []);
    }

    /**
     * @param  array<string, string>  $invalid
     * @return array<string, mixed>
     */
    private static function unavailable(string $selected, array $invalid): array
    {
        return [
            'driver' => self::UNAVAILABLE_DRIVER,
            'selected' => $selected,
            'invalid' => $invalid,
            'throw' => false,
            'report' => false,
        ];
    }

    /** true, false, or null when the value is neither. Unset is false. */
    private static function flag(mixed $value): ?bool
    {
        if ($value === null || $value === '' || is_bool($value)) {
            return (bool) $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }
}
