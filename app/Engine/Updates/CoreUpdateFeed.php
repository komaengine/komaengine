<?php

namespace App\Engine\Updates;

use App\Engine\Trust\RemoteFetcher;
use App\Engine\Trust\SignedDocument;
use App\Engine\Trust\TrustException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Throwable;

/**
 * The signed core update manifest, komaengine.com/releases/update.json.
 *
 * Fetched only in the daily update check (after an administrator turned
 * checks on) or when an administrator clicks Check now, and never while
 * KOMA_UPDATE_CHECK=false. Only a verified manifest for a version newer than
 * this site's is kept; the cache holds it until the next fetch.
 */
class CoreUpdateFeed
{
    public const CACHE_KEY = 'koma:core-update-feed';

    public const MAX_BYTES = 65536;

    public const SCHEMA = 'koma-update-v1';

    private const VERSION = '/\A[0-9]+\.[0-9]+\.[0-9]+\z/D';

    private const RELEASE_URL_PREFIXES = [
        'https://github.com/komaengine/komaengine/releases/',
        'https://komaengine.com/',
    ];

    public function __construct(
        private readonly RemoteFetcher $fetcher,
        private readonly SignedDocument $signed,
        private readonly Repository $cache,
    ) {}

    public function allowed(): bool
    {
        return (bool) config('koma.updates.allowed', true);
    }

    /**
     * Fetch and verify the manifest now. Never throws: what went wrong is
     * kept as the state's error for the Updates page.
     *
     * @return array{attempted_at: ?CarbonImmutable, checked_at: ?CarbonImmutable, error: ?string, manifest: ?array<string, mixed>}
     */
    public function refresh(): array
    {
        if (! $this->allowed()) {
            return $this->state();
        }

        $state = $this->stored();
        $state['attempted_at'] = CarbonImmutable::now();

        try {
            $fetched = $this->fetcher->document((string) config('koma.updates.manifest_url'), self::MAX_BYTES);
            $document = $this->signed->verify($fetched['body'], $fetched['sig'], self::SCHEMA, self::MAX_BYTES);
            $manifest = self::manifestFrom($document);
            // A manifest for this version or an older one is authentic but
            // offers nothing; it is not kept.
            $newer = version_compare($manifest['version'], (string) config('koma.version'), '>');
            $state = ['manifest' => $newer ? $manifest : null, 'checked_at' => $state['attempted_at'], 'error' => null] + $state;
            $this->write($state);
            $this->signed->accept($document);
        } catch (TrustException $exception) {
            $state['error'] = 'The update manifest could not be loaded: '.$exception->getMessage();
            $this->write($state);
        } catch (Throwable $exception) {
            report($exception);
            $state['error'] = 'The update manifest could not be loaded.';
            $this->write($state);
        }

        return $this->state();
    }

    /**
     * What the last fetch found; never makes a request. A kept manifest is
     * dropped once this site runs its version or it has expired.
     *
     * @return array{attempted_at: ?CarbonImmutable, checked_at: ?CarbonImmutable, error: ?string, manifest: ?array<string, mixed>}
     */
    public function state(): array
    {
        $state = $this->stored();
        $manifest = $state['manifest'];

        if ($manifest !== null && (! version_compare($manifest['version'], (string) config('koma.version'), '>')
            || CarbonImmutable::parse($manifest['expires_at'])->isPast())) {
            $state['manifest'] = null;
        }

        return $state;
    }

    /** @return array<string, mixed>|null the verified manifest of a newer release, if one is known */
    public function manifest(): ?array
    {
        return $this->state()['manifest'];
    }

    /**
     * The fields C3 relies on, each checked; anything else is ignored.
     *
     * @param  array<string, mixed>  $document  a verified koma-update-v1 document
     * @return array<string, mixed>
     *
     * @throws TrustException
     */
    public static function manifestFrom(array $document): array
    {
        $fetcher = app(RemoteFetcher::class);
        $version = $document['version'] ?? null;
        $zipUrl = $document['zip_url'] ?? null;
        $releaseUrl = $document['release_url'] ?? null;
        $php = $document['requires']['php'] ?? null;
        $bytes = $document['zip_bytes'] ?? null;
        $maxBytes = (int) config('koma.packages.core.max_expanded_bytes', 209715200);

        $problem = match (true) {
            ! is_string($version) || preg_match(self::VERSION, $version) !== 1 => 'its version is not x.y.z',
            ! is_string($document['released'] ?? null) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $document['released']) !== 1 => 'its release date is not YYYY-MM-DD',
            ! is_string($zipUrl) || ! $fetcher->allowed($zipUrl) || preg_match('/\/komaengine-[0-9]{8}-[0-9]{6}\.zip\z/D', $zipUrl) !== 1 => 'its package address is not a release ZIP on a trusted host',
            ! is_string($document['zip_sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/D', $document['zip_sha256']) !== 1 => 'its package SHA-256 is not 64 lower-case hex characters',
            ! is_int($bytes) || $bytes < 1 || $bytes > $maxBytes => 'its package size is missing or too large',
            ! is_string($document['min_from'] ?? null) || preg_match(self::VERSION, $document['min_from']) !== 1 => 'its min_from is not x.y.z',
            ! is_string($php) || preg_match(self::VERSION, $php) !== 1 => 'its PHP requirement is not x.y.z',
            ! is_string($releaseUrl) || ! collect(self::RELEASE_URL_PREFIXES)->contains(fn (string $prefix) => str_starts_with($releaseUrl, $prefix)) => 'its release notes address is not on GitHub or komaengine.com',
            default => null,
        };

        if ($problem !== null) {
            throw new TrustException("The update manifest is malformed: {$problem}.");
        }

        return [
            'version' => $version,
            'released' => $document['released'],
            'zip_url' => $zipUrl,
            'zip_sha256' => $document['zip_sha256'],
            'zip_bytes' => $bytes,
            'min_from' => $document['min_from'],
            'requires_php' => $php,
            'release_url' => $releaseUrl,
            'serial' => $document['serial'],
            'expires_at' => $document['expires_at'],
        ];
    }

    /** @return array{attempted_at: ?CarbonImmutable, checked_at: ?CarbonImmutable, error: ?string, manifest: ?array<string, mixed>} */
    private function stored(): array
    {
        $stored = $this->cache->get(self::CACHE_KEY);
        $stored = is_array($stored) ? $stored : [];
        $time = fn (mixed $value): ?CarbonImmutable => is_string($value) ? rescue(fn () => CarbonImmutable::parse($value), null, false) : null;
        $manifest = $stored['manifest'] ?? null;

        return [
            'attempted_at' => $time($stored['attempted_at'] ?? null),
            'checked_at' => $time($stored['checked_at'] ?? null),
            'error' => is_string($stored['error'] ?? null) ? $stored['error'] : null,
            'manifest' => is_array($manifest) && is_string($manifest['version'] ?? null) && is_string($manifest['expires_at'] ?? null) ? $manifest : null,
        ];
    }

    /** @param  array{attempted_at: ?CarbonImmutable, checked_at: ?CarbonImmutable, error: ?string, manifest: ?array<string, mixed>}  $state */
    private function write(array $state): void
    {
        $this->cache->forever(self::CACHE_KEY, [
            'attempted_at' => $state['attempted_at']?->toIso8601String(),
            'checked_at' => $state['checked_at']?->toIso8601String(),
            'error' => $state['error'],
            'manifest' => $state['manifest'],
        ]);
    }
}
