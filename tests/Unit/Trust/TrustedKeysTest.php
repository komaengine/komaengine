<?php

use App\Engine\Trust\TrustedKeys;
use App\Engine\Trust\TrustException;
use Tests\TestCase;

uses(TestCase::class);

/** @return array{0: string, 1: string} key id and base64 public key */
function trustedKeyFixture(): array
{
    $public = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());

    return [TrustedKeys::idFor($public), base64_encode($public)];
}

test('the key id is the first 16 hex characters of the key\'s SHA-256', function () {
    $public = str_repeat("\x01", 32);

    expect(TrustedKeys::idFor($public))->toBe(substr(hash('sha256', $public), 0, 16))
        ->and(TrustedKeys::idFor($public))->toMatch('/\A[0-9a-f]{16}\z/');
});

test('pinned keys are trusted and nothing else is', function () {
    [$id, $encoded] = trustedKeyFixture();
    config(['koma.trust.keys' => [$id => $encoded], 'koma.trust.test_keys' => null]);
    $keys = app(TrustedKeys::class);

    expect($keys->find($id))->toBe(base64_decode($encoded))
        ->and($keys->find(str_repeat('0', 16)))->toBeNull()
        ->and($keys->usingTestKeys())->toBeFalse();
});

test('test keys are honored outside production', function () {
    [$pinnedId, $pinned] = trustedKeyFixture();
    [$testId, $test] = trustedKeyFixture();
    [$otherId, $other] = trustedKeyFixture();
    config([
        'koma.trust.keys' => [$pinnedId => $pinned],
        'koma.trust.test_keys' => " {$testId}:{$test} , {$otherId}:{$other},",
    ]);
    $keys = app(TrustedKeys::class);

    expect(app()->environment())->toBe('testing')
        ->and(array_keys($keys->all()))->toBe([$pinnedId, $testId, $otherId])
        ->and($keys->usingTestKeys())->toBeTrue();
});

test('test keys are ignored when APP_ENV is production', function () {
    [$testId, $test] = trustedKeyFixture();
    config(['koma.trust.keys' => [], 'koma.trust.test_keys' => "{$testId}:{$test}"]);
    $this->app['env'] = 'production';
    $keys = app(TrustedKeys::class);

    expect($keys->find($testId))->toBeNull()
        ->and($keys->all())->toBe([])
        ->and($keys->usingTestKeys())->toBeFalse();
});

test('an invalid key in the configuration is refused', function (Closure $keys) {
    config(['koma.trust.keys' => $keys(), 'koma.trust.test_keys' => null]);

    app(TrustedKeys::class)->all();
})->with([
    'not base64' => fn () => [str_repeat('a', 16) => '!!!'],
    'too short' => fn () => [TrustedKeys::idFor(str_repeat('a', 31)) => base64_encode(str_repeat('a', 31))],
    'the wrong key id' => fn () => [str_repeat('0', 16) => trustedKeyFixture()[1]],
    'not a string' => fn () => [trustedKeyFixture()[0] => 42],
])->throws(TrustException::class, 'configuration is invalid');

test('an invalid test key is refused', function () {
    [$id] = trustedKeyFixture();
    config(['koma.trust.keys' => [], 'koma.trust.test_keys' => "{$id}:not-a-key"]);

    app(TrustedKeys::class)->all();
})->throws(TrustException::class, 'configuration is invalid');

test('the production signing key is pinned and decodes under its key id', function () {
    $pinned = require base_path('config/koma.php');

    expect($pinned['trust']['keys'])->toBe(['c00c935ce583eb48' => 'HJhm9z4vbO2wEWA9R2gClK+wS/jkv974SlPRz/5SLLg=']);

    config(['koma.trust.keys' => $pinned['trust']['keys'], 'koma.trust.test_keys' => null]);
    $this->app['env'] = 'production';
    $key = app(TrustedKeys::class)->find('c00c935ce583eb48');

    expect($key)->not->toBeNull()
        ->and(strlen($key))->toBe(TrustedKeys::PUBLIC_KEY_BYTES)
        ->and(TrustedKeys::idFor($key))->toBe('c00c935ce583eb48')
        ->and(app(TrustedKeys::class)->all())->toHaveCount(1)
        ->and(app(TrustedKeys::class)->usingTestKeys())->toBeFalse();
});
