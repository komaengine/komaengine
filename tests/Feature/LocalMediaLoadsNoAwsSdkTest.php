<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

// Bucket storage is optional, so a site on local media never loads the AWS
// SDK. A fresh PHP process boots the application, resolves the media disk,
// serves a request, and runs a command, then lists every declared Aws\ class:
// a separate process because other tests in this run may load the SDK.

beforeEach(function () {
    $this->probe = storage_path('framework/testing/aws-probe-'.str()->uuid().'.php');
    File::ensureDirectoryExists(dirname($this->probe));
    File::put($this->probe, <<<'PHP'
        <?php
        $base = $argv[1];
        require $base.'/vendor/autoload.php';
        $app = require $base.'/bootstrap/app.php';

        $console = $app->make(Illuminate\Contracts\Console\Kernel::class);
        $console->call('migrate', ['--force' => true]);
        $app['filesystem']->disk('media')->exists('probe.webp');

        $http = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $request = Illuminate\Http\Request::create('/');
        $response = $http->handle($request);
        $http->terminate($request, $response);

        $console->call('koma:doctor', ['--mode' => 'bootstrap', '--json' => true]);

        if (($argv[2] ?? '') === 'load-sdk') {
            class_exists(Aws\S3\S3Client::class);
        }

        echo json_encode([
            'http' => $response->getStatusCode(),
            'aws' => array_values(preg_grep('/^Aws\\\\/', get_declared_classes())),
        ]);
        PHP);
});

afterEach(function () {
    File::delete($this->probe);
});

function runAwsProbe(string $probe, string $mode = ''): array
{
    $result = Process::env([
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'MAIL_MAILER' => 'array',
        'MEDIA_DISK_DRIVER' => 'local',
    ])->run(array_values(array_filter([PHP_BINARY, $probe, base_path(), $mode])));

    expect($result->exitCode())->toBe(0, $result->errorOutput());

    return json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
}

test('a local-media site loads no AWS SDK class to serve a request or run a command', function () {
    $probe = runAwsProbe($this->probe);

    expect($probe['http'])->toBeLessThan(500)
        ->and($probe['aws'])->toBe([]);
});

test('the probe sees an AWS SDK class once one is loaded', function () {
    expect(runAwsProbe($this->probe, 'load-sdk')['aws'])->toContain('Aws\S3\S3Client');
});
