<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->vendor = storage_path('framework/testing/aws-trim-'.str()->uuid());
    File::ensureDirectoryExists($this->vendor.'/composer');
    File::put($this->vendor.'/composer/installed.json', json_encode(['packages' => [], 'dev' => false]));
});

afterEach(function () {
    File::deleteDirectory($this->vendor);
});

function trimAwsSdk(string $vendor, bool $check = false): Illuminate\Contracts\Process\ProcessResult
{
    return Process::run(array_values(array_filter([
        PHP_BINARY, base_path('scripts/release/trim-aws-sdk.php'), $check ? '--check' : null, $vendor,
    ])));
}

test('the installed AWS SDK is trimmed to S3 and the services it never removes', function () {
    File::copyDirectory(base_path('vendor/aws/aws-sdk-php'), $this->vendor.'/aws/aws-sdk-php');
    $sdk = $this->vendor.'/aws/aws-sdk-php';

    $before = trimAwsSdk($this->vendor, check: true);
    expect($before->exitCode())->toBe(1)
        ->and($before->errorOutput())->toContain('The AWS SDK is not trimmed');

    $trim = trimAwsSdk($this->vendor);
    expect($trim->exitCode())->toBe(0, $trim->errorOutput())
        ->and($trim->output())->toContain('Trimmed the AWS SDK to S3')
        ->and($trim->output())->toContain('kept S3, Kms, SSO, SSOOIDC, Sts');

    $after = trimAwsSdk($this->vendor, check: true);
    expect($after->exitCode())->toBe(0, $after->errorOutput())
        ->and($after->output())->toContain('0 service folders left over');

    foreach (['LICENSE', 'NOTICE', 'src/Sdk.php', 'src/S3/S3Client.php', 'src/data/s3', 'src/Sts', 'src/Credentials', 'src/data/partitions.json.php'] as $kept) {
        expect(file_exists($sdk.'/'.$kept))->toBeTrue($kept);
    }

    foreach (['src/DynamoDb', 'src/data/dynamodb', 'src/Ec2', 'src/data/ec2'] as $removed) {
        expect(file_exists($sdk.'/'.$removed))->toBeFalse($removed);
    }
});

test('a vendor tree without the AWS SDK has nothing to trim', function () {
    foreach ([false, true] as $check) {
        $result = trimAwsSdk($this->vendor, $check);

        expect($result->exitCode())->toBe(0)
            ->and($result->output())->toContain('nothing to trim');
    }
});

test('an SDK Composer installed but that is missing fails', function () {
    File::put($this->vendor.'/composer/installed.json', json_encode(['packages' => [['name' => 'aws/aws-sdk-php']]]));

    $result = trimAwsSdk($this->vendor, check: true);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('Composer installed aws/aws-sdk-php, but');
});
