<?php

// Run by tests/Release/release-tooling-smoke.sh inside the PHP test container:
// verify the documents the release tooling wrote and a throwaway key signed,
// with the application's own SignedDocument, and unpack every package with
// SafeZipExtractor. The payload is JSON: {"key_id", "public_key",
// "update": {"body", "sig"}, "index": {"body", "sig"}, "packages": {name: bytes}},
// every value base64 except the key id.

use App\Engine\Trust\SignedDocument;
use App\Support\Zip\SafeZipExtractor;
use App\Support\Zip\ZipLimits;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$payload = json_decode((string) file_get_contents($argv[1]), true, 16, JSON_THROW_ON_ERROR);
config([
    'koma.trust.keys' => [],
    'koma.trust.test_keys' => $payload['key_id'].':'.$payload['public_key'],
]);

$signed = app(SignedDocument::class);
$failures = 0;
$check = function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'ok    ' : 'FAIL  ').$label."\n";
    $failures += $ok ? 0 : 1;
};

$update = $signed->verify(base64_decode($payload['update']['body']), base64_decode($payload['update']['sig']), 'koma-update-v1', 65536);
$check($update['schema'] === 'koma-update-v1' && is_int($update['serial']), 'update.json verifies with SignedDocument (serial '.$update['serial'].')');

$index = $signed->verify(base64_decode($payload['index']['body']), base64_decode($payload['index']['sig']), 'koma-directory-v1', 1048576);
$check(count($index['packages']) === count($payload['packages']), 'index.json verifies with SignedDocument ('.count($index['packages']).' packages)');

$tamperedBody = base64_decode($payload['index']['body']);
$tamperedBody[20] = $tamperedBody[20] === 'a' ? 'b' : 'a';

try {
    $signed->verify($tamperedBody, base64_decode($payload['index']['sig']), 'koma-directory-v1', 1048576);
    $check(false, 'a tampered index is refused');
} catch (App\Engine\Trust\TrustException) {
    $check(true, 'a tampered index is refused');
}

foreach ($index['packages'] as $entry) {
    $name = basename($entry['zip_url']);
    $bytes = base64_decode($payload['packages'][$name] ?? '');
    $check(hash('sha256', $bytes) === $entry['sha256'] && strlen($bytes) === $entry['bytes'], "{$name} matches its index entry");

    $root = sys_get_temp_dir().'/verify-'.bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents("{$root}/package.zip", $bytes);
    mkdir("{$root}/out");
    $result = (new SafeZipExtractor)->extract("{$root}/package.zip", "{$root}/out", ZipLimits::extension(), true);
    $check($result['root'] === $entry['slug'] && is_file("{$root}/out/{$entry['slug']}/{$entry['type']}.json"),
        "{$name} unpacks with SafeZipExtractor ({$result['entries']} entries, root {$result['root']})");
}

exit($failures === 0 ? 0 : 1);
