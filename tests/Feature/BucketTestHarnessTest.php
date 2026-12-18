<?php

use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\SkippedWithMessageException;
use Tests\Support\Buckets;

describe('a bucket disk on the test S3 server', function () {
    test('writes, reads, lists, streams, and deletes objects', function () {
        $disk = Buckets::disk();
        $page = random_bytes(300 * 1024);

        expect($disk->put('series/1/pages/001.webp', $page))->toBeTrue()
            ->and($disk->put('series/1/pages/002.webp', 'second'))->toBeTrue()
            ->and($disk->put('series/1/cover.webp', 'cover'))->toBeTrue();

        expect($disk->get('series/1/pages/001.webp'))->toBe($page)
            ->and($disk->size('series/1/pages/001.webp'))->toBe(strlen($page))
            ->and($disk->files('series/1/pages'))->toEqualCanonicalizing(['series/1/pages/001.webp', 'series/1/pages/002.webp'])
            ->and($disk->allFiles('series/1'))->toHaveCount(3);

        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, str_repeat('koma', 256 * 1024));
        rewind($stream);
        expect($disk->writeStream('series/1/archive.bin', $stream))->toBeTrue();
        fclose($stream);

        $read = $disk->readStream('series/1/archive.bin');
        expect(stream_get_contents($read))->toBe(str_repeat('koma', 256 * 1024));
        fclose($read);

        expect($disk->delete('series/1/pages/002.webp'))->toBeTrue()
            ->and($disk->exists('series/1/pages/002.webp'))->toBeFalse()
            ->and($disk->files('series/1/pages'))->toBe(['series/1/pages/001.webp']);
    });

    test('a missing object is missing and cannot be read', function () {
        $disk = Buckets::disk();

        expect($disk->exists('series/9/pages/404.webp'))->toBeFalse()
            ->and($disk->missing('series/9/pages/404.webp'))->toBeTrue()
            ->and(fn () => $disk->get('series/9/pages/404.webp'))->toThrow(UnableToReadFile::class)
            ->and(fn () => $disk->readStream('series/9/pages/404.webp'))->toThrow(UnableToReadFile::class);
    });

    test('each test works under its own prefix, emptied afterwards', function () {
        $first = Buckets::disk();
        $second = Buckets::disk();
        $first->put('page.webp', 'first');

        expect($second->exists('page.webp'))->toBeFalse();

        Buckets::cleanUp();

        expect($first->allFiles())->toBe([]);
    });
})->group('s3');

test('bucket tests are skipped with a reason when no test server is configured', function () {
    $endpoint = getenv('KOMA_TEST_S3_ENDPOINT');
    putenv('KOMA_TEST_S3_ENDPOINT');

    try {
        expect(fn () => Buckets::disk())
            ->toThrow(SkippedWithMessageException::class, Buckets::SKIP_REASON);
    } finally {
        if ($endpoint !== false) {
            putenv("KOMA_TEST_S3_ENDPOINT={$endpoint}");
        }
    }
});

test('a path-less disk stores files but has no local path', function () {
    $disk = Buckets::pathless();

    expect($disk->put('series/1/pages/001.webp', 'page'))->toBeTrue()
        ->and($disk->get('series/1/pages/001.webp'))->toBe('page')
        ->and($disk->files('series/1/pages'))->toBe(['series/1/pages/001.webp'])
        ->and(fn () => $disk->path('series/1/pages/001.webp'))
        ->toThrow(LogicException::class, 'This disk has no local path')
        ->and($disk->delete('series/1/pages/001.webp'))->toBeTrue()
        ->and($disk->exists('series/1/pages/001.webp'))->toBeFalse();
});
