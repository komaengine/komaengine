<?php

/*
 * Run from an unpacked release package with its ZIP as the argument:
 *
 *   cd komaengine && php check-core-package.php /path/to/komaengine.zip
 *
 * 1. Unpacks the ZIP with the package's own SafeZipExtractor and core update
 *    limits, as the one-click updater does, so a name, case collision, size,
 *    or entry count the updater refuses fails the build instead of a site's
 *    update. Prints the entries and expanded bytes against those limits, and
 *    the PHP file count against OPcache's max_accelerated_files (20000 in the
 *    Docker image; PHP's own default is 10000). More PHP files than 20000
 *    fail.
 * 2. When the package ships the AWS SDK, builds a signed S3 PutObject request
 *    and a presigned GetObject URL from explicit throwaway credentials and a
 *    local endpoint, without sending anything, so a trim that removed a file
 *    the S3 client needs fails here.
 *
 * Packages older than the core update limits skip step 1.
 */

use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

$archive = $argv[1] ?? '';

if (! is_file($archive) || ! is_file('vendor/autoload.php')) {
    fwrite(STDERR, "Usage: run from the unpacked package: php check-core-package.php ARCHIVE\n");
    exit(2);
}

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(1);
}

require 'vendor/autoload.php';

if (method_exists(App\Support\Zip\ZipLimits::class, 'corePackage')) {
    $app = require 'bootstrap/app.php';
    // Only the configuration: no database, cache, or service provider runs.
    $app->bootstrapWith([LoadEnvironmentVariables::class, LoadConfiguration::class]);

    $limits = App\Support\Zip\ZipLimits::corePackage();
    $target = sys_get_temp_dir().'/koma-core-limits-'.bin2hex(random_bytes(6));
    mkdir($target, 0700);

    $refused = null;

    try {
        $result = (new App\Support\Zip\SafeZipExtractor)->extract($archive, $target, $limits, true);
    } catch (App\Support\Zip\UnsafeZipException $exception) {
        $refused = $exception->getMessage();
    }

    exec('rm -rf '.escapeshellarg($target));
    $refused === null || fail('The core updater would refuse this package: '.$refused);

    $zip = new ZipArchive;
    $zip->open($archive, ZipArchive::RDONLY) === true || fail('Cannot read the archive.');
    $php = 0;

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $php += (int) str_ends_with((string) $zip->getNameIndex($index), '.php');
    }

    $zip->close();

    printf(
        "Core update limits passed: %d entries of %d, %d bytes expanded of %d; %d PHP files (OPcache max_accelerated_files 20000).\n",
        $result['entries'],
        $limits->maxEntries,
        $result['bytes'],
        $limits->maxExpandedBytes,
        $php,
    );

    if ($php > 20000) {
        fail('The package has more PHP files than OPcache caches in the Docker image (20000).');
    }
} else {
    echo "This package predates the core update limits; skipped.\n";
}

if (is_dir('vendor/aws/aws-sdk-php')) {
    $client = new Aws\S3\S3Client([
        'version' => 'latest',
        'region' => 'us-east-1',
        'endpoint' => 'http://127.0.0.1:9',
        'use_path_style_endpoint' => true,
        'use_aws_shared_config_files' => false,
        'credentials' => ['key' => 'release-check-key', 'secret' => 'release-check-secret'],
    ]);

    $put = Aws\serialize($client->getCommand('PutObject', ['Bucket' => 'release-check', 'Key' => 'pages/1.webp', 'Body' => 'x']));
    $get = $client->createPresignedRequest($client->getCommand('GetObject', ['Bucket' => 'release-check', 'Key' => 'pages/1.webp']), '+5 minutes');

    ($put->getMethod() === 'PUT'
        && (string) $put->getUri() === 'http://127.0.0.1:9/release-check/pages/1.webp'
        && str_starts_with($put->getHeaderLine('Authorization'), 'AWS4-HMAC-SHA256 Credential=release-check-key/')
        && str_contains($get->getUri()->getQuery(), 'X-Amz-Signature='))
        || fail('The packaged AWS SDK did not build a signed S3 request.');

    echo "The packaged AWS SDK builds signed S3 requests offline.\n";
}
