<?php

// Removes every AWS SDK for PHP service except S3 from a vendor tree, as the
// SDK's own Composer script does for `"extra": {"aws/aws-sdk-php": ["S3"]}`
// (Aws\Script\Composer\Composer::removeUnusedServices). Release builds run
// Composer with --no-scripts, so that script never runs there: each build
// path runs this after `composer install` and before the autoloader is
// dumped. The installed SDK's own service list and its list of services it
// never removes (credential and encryption helpers S3 may load) decide what
// goes. LICENSE, NOTICE, the shared code, and the shared data files stay.
//
//   php scripts/release/trim-aws-sdk.php VENDOR_DIRECTORY
//   php scripts/release/trim-aws-sdk.php --check VENDOR_DIRECTORY
//
// --check removes nothing and fails unless the SDK is already trimmed. Both
// forms succeed without doing anything on a vendor tree that has no SDK (a
// release older than 1.4).

const KEEP = ['S3'];

$check = ($argv[1] ?? '') === '--check';
$vendor = rtrim((string) ($argv[$check ? 2 : 1] ?? ''), '/');

if ($vendor === '' || ! is_dir($vendor.'/composer')) {
    fwrite(STDERR, "Usage: php trim-aws-sdk.php [--check] VENDOR_DIRECTORY (with composer/)\n");
    exit(2);
}

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(1);
}

$sdk = $vendor.'/aws/aws-sdk-php';

if (! is_dir($sdk)) {
    $installed = json_decode((string) @file_get_contents($vendor.'/composer/installed.json'), true);
    $packages = is_array($installed) ? ($installed['packages'] ?? $installed) : [];

    foreach (is_array($packages) ? $packages : [] as $package) {
        if (($package['name'] ?? null) === 'aws/aws-sdk-php') {
            fail("Composer installed aws/aws-sdk-php, but {$sdk} is missing.");
        }
    }

    printf("No AWS SDK in %s; nothing to trim.\n", $vendor);
    exit(0);
}

require_once $sdk.'/src/Script/Composer/Composer.php';

$script = 'Aws\\Script\\Composer\\Composer';
// Service namespace (the folder under src/) => model folder under src/data/.
$services = $script::buildServiceMapping();
// The SDK keeps these whatever the list says; a renamed property fails the
// build here rather than trimming by a guess.
$neverRemoved = array_keys((new ReflectionProperty($script, 'unsafeForDeletion'))->getValue());
$kept = array_values(array_unique([...KEEP, ...$neverRemoved]));

foreach (KEEP as $service) {
    if (! isset($services[$service])) {
        fail("The AWS SDK has no {$service} service to keep.");
    }
}

$segment = '/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D';
$present = [];

foreach ($services as $namespace => $model) {
    if (in_array($namespace, $kept, true)) {
        continue;
    }

    if (! preg_match($segment, (string) $namespace) || ! preg_match($segment, (string) $model)) {
        fail("The AWS SDK manifest has an unexpected service name: {$namespace} ({$model}).");
    }

    foreach (['src/'.$namespace, 'src/data/'.$model] as $relative) {
        if (file_exists($sdk.'/'.$relative) || is_link($sdk.'/'.$relative)) {
            $present[] = $relative;
        }
    }
}

function remove(string $path): void
{
    if (is_link($path) || ! is_dir($path)) {
        unlink($path) || fail("Cannot remove {$path}.");

        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($items as $item) {
        $ok = $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        $ok || fail('Cannot remove '.$item->getPathname().'.');
    }

    rmdir($path) || fail("Cannot remove {$path}.");
}

if (! $check) {
    foreach ($present as $relative) {
        remove($sdk.'/'.$relative);
    }
} elseif ($present !== []) {
    fail("The AWS SDK is not trimmed; these services are still present:\n  ".implode("\n  ", array_slice($present, 0, 20))
        .(count($present) > 20 ? "\n  … and ".(count($present) - 20).' more' : ''));
}

foreach (['LICENSE', 'NOTICE', 'src/Sdk.php', 'src/S3/S3Client.php', 'src/data/'.$services['S3'], 'src/data/partitions.json.php', 'src/data/endpoints.json.php'] as $required) {
    if (! file_exists($sdk.'/'.$required)) {
        fail("The trimmed AWS SDK is missing {$required}.");
    }
}

printf(
    "%s the AWS SDK to S3: %d service folders %s; kept %s.\n",
    $check ? 'Checked' : 'Trimmed',
    count($present),
    $check ? 'left over' : 'removed',
    implode(', ', $kept),
);
