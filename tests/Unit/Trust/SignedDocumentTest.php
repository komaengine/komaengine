<?php

use App\Engine\Settings\Settings;
use App\Engine\Trust\SignedDocument;
use App\Engine\Trust\TrustedKeys;
use App\Engine\Trust\TrustException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/** @return array{secret: string, public: string, id: string} */
function trustKeyPair(): array
{
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);

    return [
        'secret' => sodium_crypto_sign_secretkey($pair),
        'public' => $public,
        'id' => TrustedKeys::idFor($public),
    ];
}

function trustPin(array ...$keys): void
{
    config(['koma.trust.keys' => collect($keys)
        ->mapWithKeys(fn (array $key) => [$key['id'] => base64_encode($key['public'])])
        ->all()]);
}

function trustBody(array $overrides = []): string
{
    return json_encode(array_merge([
        'schema' => 'koma-update-v1',
        'serial' => 5,
        'generated_at' => '2026-11-22T00:00:00Z',
        'expires_at' => '2026-12-20T00:00:00Z',
        'latest' => ['version' => '1.3.1'],
    ], $overrides), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function trustSign(string $body, array $key, ?string $keyId = null): string
{
    return json_encode([
        'key_id' => $keyId ?? $key['id'],
        'signature' => base64_encode(sodium_crypto_sign_detached($body, $key['secret'])),
    ], JSON_THROW_ON_ERROR);
}

function trustVerify(string $body, string $sig, string $schema = 'koma-update-v1', int $maxBytes = 65536): array
{
    return app(SignedDocument::class)->verify($body, $sig, $schema, $maxBytes);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-22T12:00:00Z'));
    $this->key = trustKeyPair();
    trustPin($this->key);
});

test('a document signed by a pinned key verifies and decodes', function () {
    $body = trustBody();

    expect(trustVerify($body, trustSign($body, $this->key)))
        ->toMatchArray(['schema' => 'koma-update-v1', 'serial' => 5, 'latest' => ['version' => '1.3.1']]);
});

test('one flipped byte in the document is refused', function () {
    $body = trustBody();
    $sig = trustSign($body, $this->key);
    $body[20] = $body[20] === 'a' ? 'b' : 'a';

    trustVerify($body, $sig);
})->throws(TrustException::class, 'does not match its signature');

test('one flipped byte in the signature is refused', function () {
    $body = trustBody();
    $signature = sodium_crypto_sign_detached($body, $this->key['secret']);
    $signature[10] = chr(ord($signature[10]) ^ 1);
    $sig = json_encode(['key_id' => $this->key['id'], 'signature' => base64_encode($signature)]);

    trustVerify($body, $sig);
})->throws(TrustException::class, 'does not match its signature');

test('a signature by another key under the pinned key id is refused', function () {
    $body = trustBody();

    trustVerify($body, trustSign($body, trustKeyPair(), $this->key['id']));
})->throws(TrustException::class, 'does not match its signature');

test('a signature by a key this site does not pin is refused', function () {
    $body = trustBody();

    trustVerify($body, trustSign($body, trustKeyPair()));
})->throws(TrustException::class, 'a key this site does not trust');

test('a malformed signature file is refused', function (Closure $sig) {
    $body = trustBody();

    trustVerify($body, $sig($body, $this->key));
})->with([
    'not JSON' => fn () => 'not json',
    'a JSON string' => fn () => '"abc"',
    'no key id' => fn ($body, $key) => json_encode(['signature' => base64_encode(sodium_crypto_sign_detached($body, $key['secret']))]),
    'an extra field' => fn ($body, $key) => json_encode(json_decode(trustSign($body, $key), true) + ['note' => 'x']),
    'an upper-case key id' => fn ($body, $key) => trustSign($body, $key, strtoupper($key['id'])),
    'a short key id' => fn ($body, $key) => trustSign($body, $key, substr($key['id'], 0, 15)),
    'a non-string key id' => fn ($body, $key) => json_encode(['key_id' => 12, 'signature' => base64_encode(sodium_crypto_sign_detached($body, $key['secret']))]),
    'not base64' => fn ($body, $key) => json_encode(['key_id' => $key['id'], 'signature' => '!!!!']),
    'a short signature' => fn ($body, $key) => json_encode(['key_id' => $key['id'], 'signature' => base64_encode(str_repeat('a', 63))]),
    'nested values' => fn ($body, $key) => json_encode(['key_id' => ['x'], 'signature' => ['y']]),
])->throws(TrustException::class, 'not in the expected format');

test('a document over its size cap is refused before the signature is read', function () {
    $body = trustBody(['padding' => str_repeat('x', 600)]);

    trustVerify($body, 'not even a signature', maxBytes: 512);
})->throws(TrustException::class, 'larger than 512 bytes');

test('a signature file over 1 KB is refused', function () {
    $body = trustBody();

    trustVerify($body, str_repeat(' ', 1025));
})->throws(TrustException::class, 'signature file is larger than 1024 bytes');

test('a signed body that is not a JSON object is refused', function (string $body) {
    trustVerify($body, trustSign($body, $this->key));
})->with([
    'not JSON' => ['{"schema": '],
    'a list' => ['[1, 2, 3]'],
    'empty object' => ['{}'],
    'too deep' => [str_repeat('{"a":', 40).'1'.str_repeat('}', 40)],
])->throws(TrustException::class);

test('a document of another schema is refused', function () {
    $body = trustBody(['schema' => 'koma-directory-v1']);

    trustVerify($body, trustSign($body, $this->key));
})->throws(TrustException::class, 'not a koma-update-v1 document');

test('an expired document is refused and the message names this server\'s clock', function () {
    $body = trustBody(['generated_at' => '2026-11-01T00:00:00Z', 'expires_at' => '2026-11-22T11:59:59Z']);

    trustVerify($body, trustSign($body, $this->key));
})->throws(TrustException::class, "expired at 2026-11-22T11:59:59Z; this server's clock reads 2026-11-22T12:00:00Z");

test('a document issued more than five minutes ahead of this server is refused', function () {
    $body = trustBody(['generated_at' => '2026-11-22T12:06:00Z']);

    trustVerify($body, trustSign($body, $this->key));
})->throws(TrustException::class, "in the future; this server's clock reads");

test('a document issued within five minutes ahead of this server verifies', function () {
    $body = trustBody(['generated_at' => '2026-11-22T12:04:59Z']);

    expect(trustVerify($body, trustSign($body, $this->key))['serial'])->toBe(5);
});

test('a validity window longer than 45 days is refused', function () {
    $body = trustBody(['generated_at' => '2026-11-22T00:00:00Z', 'expires_at' => '2027-01-06T00:00:01Z']);

    trustVerify($body, trustSign($body, $this->key));
})->throws(TrustException::class, 'longer than 45 days');

test('a window of exactly 45 days verifies', function () {
    $body = trustBody(['generated_at' => '2026-11-22T00:00:00Z', 'expires_at' => '2027-01-06T00:00:00Z']);

    expect(trustVerify($body, trustSign($body, $this->key)))->toBeArray();
});

test('a window that ends before it starts is refused', function () {
    $body = trustBody(['generated_at' => '2026-11-22T00:00:00Z', 'expires_at' => '2026-11-22T00:00:00Z']);

    trustVerify($body, trustSign($body, $this->key));
})->throws(TrustException::class, 'expires before it was issued');

test('a time that is not a plain UTC timestamp is refused', function (mixed $value) {
    $body = trustBody(['expires_at' => $value]);

    trustVerify($body, trustSign($body, $this->key));
})->with([
    'an offset' => ['2026-12-20T00:00:00+00:00'],
    'fractions' => ['2026-12-20T00:00:00.000Z'],
    'an impossible date' => ['2026-02-30T00:00:00Z'],
    'a number' => [1797724800],
    'missing' => [null],
])->throws(TrustException::class, 'is not a UTC time');

test('a serial that is missing or not a positive integer is refused', function (mixed $serial) {
    $body = trustBody(['serial' => $serial]);

    trustVerify($body, trustSign($body, $this->key));
})->with([
    'missing' => [null],
    'zero' => [0],
    'a string' => ['6'],
    'a float' => [6.5],
    'too large' => [1e20],
])->throws(TrustException::class, 'no valid serial number');

test('a serial lower than the accepted one is refused and an equal one verifies', function () {
    $signed = app(SignedDocument::class);
    $current = trustBody(['serial' => 7]);
    $signed->accept(trustVerify($current, trustSign($current, $this->key)));

    expect($signed->highestSerial('koma-update-v1'))->toBe(7)
        ->and(trustVerify($current, trustSign($current, $this->key))['serial'])->toBe(7);

    $older = trustBody(['serial' => 6]);
    expect(fn () => trustVerify($older, trustSign($older, $this->key)))
        ->toThrow(TrustException::class, 'older than one this site has already accepted');
});

test('verifying alone never raises the stored serial', function () {
    $body = trustBody(['serial' => 9]);
    trustVerify($body, trustSign($body, $this->key));

    expect(app(SignedDocument::class)->highestSerial('koma-update-v1'))->toBe(0)
        ->and(app(Settings::class)->has(SignedDocument::SERIALS_SETTING))->toBeFalse();
});

test('accepting keeps the highest serial per schema', function () {
    $signed = app(SignedDocument::class);
    $signed->accept(['schema' => 'koma-update-v1', 'serial' => 4]);
    $signed->accept(['schema' => 'koma-directory-v1', 'serial' => 11]);
    $signed->accept(['schema' => 'koma-update-v1', 'serial' => 3]);

    expect(app(Settings::class)->get(SignedDocument::SERIALS_SETTING))
        ->toBe(['koma-update-v1' => 4, 'koma-directory-v1' => 11]);
});

test('refusals never quote the document', function () {
    $body = trustBody(['schema' => 'MARKER-SCHEMA', 'expires_at' => 'MARKER-TIME']);

    try {
        trustVerify($body, trustSign($body, $this->key));
    } catch (TrustException $e) {
        expect($e->getMessage())->not->toContain('MARKER');

        return;
    }

    $this->fail('The document was not refused.');
});

test('without the sodium extension nothing verifies', function () {
    $this->partialMock(SignedDocument::class, fn ($mock) => $mock->shouldReceive('available')->andReturn(false));
    $body = trustBody();

    trustVerify($body, trustSign($body, $this->key));
})->throws(TrustException::class, 'need the PHP sodium extension');
