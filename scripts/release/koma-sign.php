<?php

// Ed25519 keys and detached signatures for KomaEngine's signed documents.
// Run through scripts/release/koma-sign.sh, which starts it in a pinned PHP
// container with no network. Nothing here prints a private key.
//
// A key file holds one line: the base64 64-byte sodium secret key. A
// signature file is {"key_id": "...", "signature": "<base64>"}, signing
// the exact bytes of the document; the key id is the first 16 hex
// characters of the SHA-256 of the raw public key.

declare(strict_types=1);

function fail(string $message): never
{
    fwrite(STDERR, "koma-sign: {$message}\n");
    exit(1);
}

function keyId(string $publicKey): string
{
    return substr(hash('sha256', $publicKey), 0, 16);
}

function readSecretKey(string $path): string
{
    if (! is_file($path)) {
        fail('the private key file does not exist.');
    }

    if ((fileperms($path) & 0o077) !== 0) {
        fail('the private key file is readable by other users; run chmod 600 on it.');
    }

    $secret = base64_decode(trim((string) file_get_contents($path)), true);

    if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        fail('the private key file is not a KomaEngine signing key.');
    }

    return $secret;
}

if (! function_exists('sodium_crypto_sign_detached')) {
    fail('this PHP has no sodium extension.');
}

$command = $argv[1] ?? '';

switch ($command) {
    case 'keygen':
        $target = $argv[2] ?? fail('keygen needs a private key path.');

        if (file_exists($target) || is_link($target)) {
            fail('refusing to overwrite an existing file.');
        }

        umask(0o077);
        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);
        $handle = @fopen($target, 'x');

        if ($handle === false) {
            fail('cannot create the private key file.');
        }

        chmod($target, 0o600);
        $written = fwrite($handle, base64_encode($secret)."\n");
        fclose($handle);
        sodium_memzero($secret);
        sodium_memzero($keypair);

        if ($written === false) {
            fail('cannot write the private key file.');
        }

        fwrite(STDOUT, 'key_id: '.keyId($public)."\npublic_key: ".base64_encode($public)."\n");
        break;

    case 'sign':
        $keyPath = $argv[2] ?? fail('sign needs a private key path.');
        $file = $argv[3] ?? fail('sign needs a file to sign.');
        $secret = readSecretKey($keyPath);
        $public = sodium_crypto_sign_publickey_from_secretkey($secret);
        $body = @file_get_contents($file);

        if (! is_file($file) || $body === false) {
            fail('cannot read the file to sign.');
        }

        $signature = sodium_crypto_sign_detached($body, $secret);
        sodium_memzero($secret);
        $sig = json_encode(
            ['key_id' => keyId($public), 'signature' => base64_encode($signature)],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        )."\n";
        $temporary = $file.'.sig.tmp';

        if (file_put_contents($temporary, $sig) === false || ! rename($temporary, $file.'.sig')) {
            @unlink($temporary);
            fail('cannot write the signature file.');
        }

        fwrite(STDOUT, 'signed: '.basename($file).'.sig with key_id '.keyId($public)."\n");
        break;

    case 'verify':
        $public = base64_decode($argv[2] ?? '', true);
        $file = $argv[3] ?? fail('verify needs a file.');

        if ($public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            fail('the public key must be a base64 Ed25519 public key.');
        }

        $body = is_file($file) ? @file_get_contents($file) : false;
        $sigBody = is_file($file.'.sig') ? @file_get_contents($file.'.sig') : false;

        if ($body === false || $sigBody === false) {
            fail('cannot read the file or its .sig.');
        }

        try {
            $sig = json_decode($sigBody, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $sig = null;
        }

        $signature = is_array($sig) && is_string($sig['signature'] ?? null)
            ? base64_decode($sig['signature'], true)
            : false;

        if (! is_array($sig) || ($sig['key_id'] ?? null) !== keyId($public)
            || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $body, $public)) {
            fwrite(STDOUT, 'FAILED: '.basename($file)." does not match its signature and this public key.\n");
            exit(1);
        }

        fwrite(STDOUT, 'OK: '.basename($file).' is signed by key_id '.keyId($public)."\n");
        break;

    default:
        fail('unknown command; run koma-sign.sh help.');
}
