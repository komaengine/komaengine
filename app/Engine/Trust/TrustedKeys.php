<?php

namespace App\Engine\Trust;

/**
 * The Ed25519 public keys this site accepts signatures from.
 *
 * Keys are pinned in `config('koma.trust.keys')` as key id => base64 raw
 * public key, where the key id is the first 16 hex characters of the
 * SHA-256 of the raw key. KOMA_TRUST_TEST_KEYS adds keys for tests and
 * rehearsals, and is ignored when APP_ENV is production.
 */
final class TrustedKeys
{
    /** Bytes in a raw Ed25519 public key (SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES). */
    public const PUBLIC_KEY_BYTES = 32;

    /**
     * @return array<string, string> key id => raw public key
     */
    public function all(): array
    {
        $keys = [];

        foreach ((array) config('koma.trust.keys', []) as $id => $encoded) {
            // An all-digit key id becomes an integer array key.
            $keys[(string) $id] = self::decode((string) $id, $encoded);
        }

        if ($this->testKeysAllowed()) {
            foreach ($this->testKeyPairs() as [$id, $encoded]) {
                $keys[$id] = self::decode($id, $encoded);
            }
        }

        return $keys;
    }

    public function find(string $id): ?string
    {
        return $this->all()[$id] ?? null;
    }

    /** True when test keys are configured and honored, so Health can say so. */
    public function usingTestKeys(): bool
    {
        return $this->testKeysAllowed() && $this->testKeyPairs() !== [];
    }

    public static function idFor(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    private function testKeysAllowed(): bool
    {
        return ! app()->environment('production');
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function testKeyPairs(): array
    {
        $pairs = [];

        foreach (explode(',', (string) config('koma.trust.test_keys', '')) as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            $parts = explode(':', $entry, 2);
            $pairs[] = [trim($parts[0]), trim($parts[1] ?? '')];
        }

        return $pairs;
    }

    private static function decode(string $id, mixed $encoded): string
    {
        $raw = is_string($encoded) ? base64_decode($encoded, true) : false;

        if ($raw === false || strlen($raw) !== self::PUBLIC_KEY_BYTES
            || ! hash_equals(self::idFor($raw), $id)) {
            throw new TrustException('A trusted signing key in the configuration is invalid. Each key must be a base64 Ed25519 public key under its own key id.');
        }

        return $raw;
    }
}
