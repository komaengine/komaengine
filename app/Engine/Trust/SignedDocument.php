<?php

namespace App\Engine\Trust;

use App\Engine\Settings\Settings;
use Carbon\CarbonImmutable;
use JsonException;

/**
 * Checks a signed JSON document from komaengine.com (the core update
 * manifest or the directory index) before anything uses it.
 *
 * Each document comes with a detached `<name>.sig` holding
 * {"key_id": "...", "signature": "<base64>"}: an Ed25519 signature over the
 * document's exact bytes by a key in {@see TrustedKeys}. The document names
 * its schema, a serial that rises with every publication, and a validity
 * window of at most 45 days. Callers verify(), use the document, and only
 * then accept() it, so a document that fails later cannot raise the stored
 * serial and lock out the real one.
 */
class SignedDocument
{
    /** Settings key holding the highest accepted serial per schema. */
    public const SERIALS_SETTING = 'trust_serials';

    public const MAX_SIGNATURE_BYTES = 1024;

    public const MAX_WINDOW_DAYS = 45;

    /** How far ahead of this server's clock a document may be issued. */
    public const CLOCK_ALLOWANCE_SECONDS = 300;

    /** Bytes in an Ed25519 signature (SODIUM_CRYPTO_SIGN_BYTES). */
    private const SIGNATURE_BYTES = 64;

    private const JSON_DEPTH = 32;

    private const TIMESTAMP_FORMAT = 'Y-m-d\TH:i:s\Z';

    public function __construct(
        private readonly TrustedKeys $keys,
        private readonly Settings $settings,
    ) {}

    /** False when PHP lacks the sodium extension, so nothing can be checked. */
    public function available(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached');
    }

    /**
     * @return array<string, mixed> the decoded document
     *
     * @throws TrustException
     */
    public function verify(string $body, string $sigBody, string $schema, int $maxBytes): array
    {
        if (! $this->available()) {
            throw new TrustException('Signed documents need the PHP sodium extension.');
        }

        if (strlen($body) > $maxBytes) {
            throw new TrustException("The document is larger than {$maxBytes} bytes.");
        }

        if (strlen($sigBody) > self::MAX_SIGNATURE_BYTES) {
            throw new TrustException('The signature file is larger than '.self::MAX_SIGNATURE_BYTES.' bytes.');
        }

        [$keyId, $signature] = $this->parseSignature($sigBody);
        $publicKey = $this->keys->find($keyId);

        if ($publicKey === null) {
            throw new TrustException('The document is signed with a key this site does not trust.');
        }

        if (! sodium_crypto_sign_verify_detached($signature, $body, $publicKey)) {
            throw new TrustException('The document does not match its signature.');
        }

        try {
            $document = json_decode($body, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new TrustException('The document is not valid JSON.');
        }

        if (! is_array($document) || array_is_list($document)) {
            throw new TrustException('The document is not a JSON object.');
        }

        if (($document['schema'] ?? null) !== $schema) {
            throw new TrustException("The document is not a {$schema} document.");
        }

        $this->checkWindow($document);
        $serial = $document['serial'] ?? null;

        if (! is_int($serial) || $serial < 1) {
            throw new TrustException('The document has no valid serial number.');
        }

        if ($serial < $this->highestSerial($schema)) {
            throw new TrustException('The document is older than one this site has already accepted.');
        }

        return $document;
    }

    /**
     * Record a verified document's serial, once the caller has finished
     * using the document successfully.
     *
     * @param  array<string, mixed>  $document
     */
    public function accept(array $document): void
    {
        $schema = $document['schema'] ?? null;
        $serial = $document['serial'] ?? null;

        if (! is_string($schema) || ! is_int($serial)) {
            throw new TrustException('Only a verified document can be accepted.');
        }

        $serials = $this->serials();

        if ($serial <= ($serials[$schema] ?? 0)) {
            return;
        }

        $serials[$schema] = $serial;
        $this->settings->set(self::SERIALS_SETTING, $serials);
    }

    public function highestSerial(string $schema): int
    {
        return $this->serials()[$schema] ?? 0;
    }

    /**
     * @return array{0: string, 1: string} key id and raw signature
     */
    private function parseSignature(string $sigBody): array
    {
        try {
            $parsed = json_decode($sigBody, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $parsed = null;
        }

        $keyId = is_array($parsed) && count($parsed) === 2 ? ($parsed['key_id'] ?? null) : null;
        $encoded = is_array($parsed) && count($parsed) === 2 ? ($parsed['signature'] ?? null) : null;
        $signature = is_string($encoded) ? base64_decode($encoded, true) : false;

        if (! is_string($keyId) || preg_match('/\A[0-9a-f]{16}\z/D', $keyId) !== 1
            || $signature === false || strlen($signature) !== self::SIGNATURE_BYTES) {
            throw new TrustException('The signature file is not in the expected format.');
        }

        return [$keyId, $signature];
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function checkWindow(array $document): void
    {
        $generated = $this->timestamp($document['generated_at'] ?? null, 'generated_at');
        $expires = $this->timestamp($document['expires_at'] ?? null, 'expires_at');
        $now = CarbonImmutable::now('UTC');
        $clock = "this server's clock reads ".$now->format(self::TIMESTAMP_FORMAT);

        if ($expires->lessThanOrEqualTo($generated)) {
            throw new TrustException('The document expires before it was issued.');
        }

        if ($generated->addDays(self::MAX_WINDOW_DAYS)->lessThan($expires)) {
            throw new TrustException('The document is valid for longer than '.self::MAX_WINDOW_DAYS.' days.');
        }

        if ($generated->greaterThan($now->addSeconds(self::CLOCK_ALLOWANCE_SECONDS))) {
            throw new TrustException('The document was issued at '.$generated->format(self::TIMESTAMP_FORMAT).", in the future; {$clock}.");
        }

        if ($now->greaterThanOrEqualTo($expires)) {
            throw new TrustException('The document expired at '.$expires->format(self::TIMESTAMP_FORMAT)."; {$clock}.");
        }
    }

    private function timestamp(mixed $value, string $field): CarbonImmutable
    {
        $parsed = is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $value) === 1
            ? CarbonImmutable::createFromFormat(self::TIMESTAMP_FORMAT, $value, 'UTC')
            : null;

        // createFromFormat rolls impossible dates over; a round trip catches them.
        if (! $parsed instanceof CarbonImmutable || $parsed->format(self::TIMESTAMP_FORMAT) !== $value) {
            throw new TrustException("The document's {$field} is not a UTC time such as 2026-11-20T00:00:00Z.");
        }

        return $parsed;
    }

    /**
     * @return array<string, int>
     */
    private function serials(): array
    {
        $stored = $this->settings->get(self::SERIALS_SETTING, []);

        return is_array($stored)
            ? array_filter($stored, fn (mixed $serial, mixed $schema) => is_string($schema) && is_int($serial), ARRAY_FILTER_USE_BOTH)
            : [];
    }
}
