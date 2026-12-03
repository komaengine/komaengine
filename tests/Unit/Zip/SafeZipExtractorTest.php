<?php

use App\Support\Zip\SafeZipExtractor;
use App\Support\Zip\UnsafeZipException;
use App\Support\Zip\ZipLimits;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * A ZIP written byte by byte, for entries ZipArchive will not create:
 * duplicate or unusual names, flags, and sizes that disagree with the data.
 * Every entry is stored uncompressed.
 *
 * @param  list<array{name: string, data?: string, mode?: int, flags?: int, size?: int}>  $entries
 */
function rawZip(array $entries): string
{
    $local = '';
    $central = '';

    foreach ($entries as $entry) {
        $name = $entry['name'];
        $data = $entry['data'] ?? '';
        $flags = $entry['flags'] ?? 0;
        $size = $entry['size'] ?? strlen($data);
        $crc = crc32($data);
        $offset = strlen($local);
        $mode = $entry['mode'] ?? (str_ends_with($name, '/') ? 0040755 : 0100644);

        $local .= pack('VvvvvvVVVvv', 0x04034B50, 20, $flags, 0, 0, 0x21, $crc, strlen($data), $size, strlen($name), 0)
            .$name.$data;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, (3 << 8) | 20, 20, $flags, 0, 0, 0x21, $crc,
            strlen($data), $size, strlen($name), 0, 0, 0, 0, $mode << 16, $offset).$name;
    }

    return $local.$central.pack('VvvvvVVv', 0x06054B50, 0, 0, count($entries), count($entries),
        strlen($central), strlen($local), 0);
}

/** @param  array<string, string>  $files  name => contents; a name ending in / is a folder */
function builtZip(string $path, array $files, ?Closure $tweak = null): string
{
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    foreach ($files as $name => $contents) {
        str_ends_with($name, '/') ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $contents);
    }

    if ($tweak !== null) {
        $tweak($zip);
    }

    $zip->close();

    return $path;
}

function extractInto(string $zip, string $target, ?ZipLimits $limits = null, bool $singleRoot = false): array
{
    return (new SafeZipExtractor)->extract($zip, $target, $limits ?? ZipLimits::extension(), $singleRoot);
}

/** Every path under a directory, relative to it, sorted. */
function treeOf(string $directory): array
{
    $paths = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );

    foreach ($iterator as $file) {
        $paths[] = substr($file->getPathname(), strlen($directory) + 1).($file->isDir() ? '/' : '');
    }

    sort($paths);

    return $paths;
}

beforeEach(function () {
    $this->root = storage_path('framework/testing/zip-'.Str::uuid());
    $this->target = $this->root.'/target';
    File::ensureDirectoryExists($this->target);
    $this->zip = $this->root.'/package.zip';
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

test('a plugin ZIP made by zip -r unpacks with its folder entries', function () {
    $result = extractInto(base_path('tests/Fixtures/zips/margin-note-zip-r.zip'), $this->target, singleRoot: true);

    expect($result)->toBe(['entries' => 6, 'bytes' => 899, 'root' => 'margin-note'])
        ->and(treeOf($this->target))->toBe([
            'margin-note/',
            'margin-note/margin-note.php',
            'margin-note/plugin.json',
            'margin-note/resources/',
            'margin-note/resources/views/',
            'margin-note/resources/views/note.blade.php',
        ])
        ->and(File::get($this->target.'/margin-note/plugin.json'))
        ->toBe(File::get(base_path('tests/Fixtures/plugins/margin-note/plugin.json')));
});

test('names with @, +, and ~ unpack', function () {
    builtZip($this->zip, [
        'theme/assets/@scope/pkg/index.js' => 'export {}',
        'theme/assets/c++/notes~1.txt' => 'notes',
    ]);

    expect(extractInto($this->zip, $this->target, singleRoot: true)['root'])->toBe('theme')
        ->and(File::get($this->target.'/theme/assets/@scope/pkg/index.js'))->toBe('export {}')
        ->and(File::get($this->target.'/theme/assets/c++/notes~1.txt'))->toBe('notes');
});

test('an unsafe entry name is refused before anything is written', function (string $name) {
    File::put($this->zip, rawZip([
        ['name' => 'plugin/ok.php', 'data' => '<?php'],
        ['name' => $name, 'data' => 'escaped'],
    ]));

    expect(fn () => extractInto($this->zip, $this->target))
        ->toThrow(UnsafeZipException::class, 'unsafe entry name')
        ->and(treeOf($this->target))->toBe([])
        ->and(file_exists($this->root.'/x'))->toBeFalse();
})->with([
    'parent' => ['../x'],
    'parent inside' => ['plugin/../../x'],
    'current folder' => ['plugin/./x'],
    'absolute' => ['/etc/x'],
    'backslash' => ['plugin\\..\\..\\x'],
    'NUL' => ["plugin/a.php\0../../x"],
    'empty segment' => ['plugin//x'],
    'a space' => ['plugin/a b.php'],
    'a colon' => ['plugin/c:x'],
    'non-ASCII' => ["plugin/caf\u{e9}.php"],
]);

test('a symbolic link entry is refused', function () {
    builtZip($this->zip, ['plugin/plugin.json' => '{}', 'plugin/link' => '/etc/passwd'], function (ZipArchive $zip) {
        $zip->setExternalAttributesName('plugin/link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
    });

    expect(fn () => extractInto($this->zip, $this->target))
        ->toThrow(UnsafeZipException::class, 'link or special file')
        ->and(treeOf($this->target))->toBe([]);
});

test('a special file entry is refused', function () {
    File::put($this->zip, rawZip([['name' => 'plugin/fifo', 'mode' => 0010644]]));

    extractInto($this->zip, $this->target);
})->throws(UnsafeZipException::class, 'link or special file');

test('an encrypted entry is refused', function () {
    File::put($this->zip, rawZip([['name' => 'plugin/secret.php', 'data' => 'xxxxxxxxxxxx', 'flags' => 1]]));

    extractInto($this->zip, $this->target);
})->throws(UnsafeZipException::class, 'encrypted');

test('two entries with one name are refused', function () {
    File::put($this->zip, rawZip([
        ['name' => 'plugin/a.php', 'data' => 'first'],
        ['name' => 'plugin/a.php', 'data' => 'second'],
    ]));

    extractInto($this->zip, $this->target);
})->throws(UnsafeZipException::class, 'two entries named plugin/a.php');

test('two entries whose names differ only in case are refused', function () {
    builtZip($this->zip, ['plugin/A.php' => 'upper', 'plugin/a.php' => 'lower']);

    extractInto($this->zip, $this->target);
})->throws(UnsafeZipException::class, 'differ only in case');

test('a file used as a folder by another entry is refused', function () {
    builtZip($this->zip, ['plugin/a' => 'file', 'plugin/a/b.php' => 'inside']);

    extractInto($this->zip, $this->target);
})->throws(UnsafeZipException::class, 'uses a file as a folder');

test('more entries than the limit are refused', function () {
    builtZip($this->zip, ['p/a' => '1', 'p/b' => '2', 'p/c' => '3']);

    extractInto($this->zip, $this->target, new ZipLimits(2, 1000, 1000, 200));
})->throws(UnsafeZipException::class, 'more than 2 entries');

test('an entry over the per-entry limit is refused', function () {
    builtZip($this->zip, ['p/big.txt' => '01234567890']);

    extractInto($this->zip, $this->target, new ZipLimits(10, 1000, 10, 200));
})->throws(UnsafeZipException::class, 'larger than 10 bytes');

test('entries over the total expanded limit are refused', function () {
    builtZip($this->zip, ['p/a.txt' => '0123456789', 'p/b.txt' => '0123456789']);

    extractInto($this->zip, $this->target, new ZipLimits(10, 15, 10, 200));
})->throws(UnsafeZipException::class, 'expands to more than 15 bytes');

test('a compression-ratio bomb is refused', function () {
    builtZip($this->zip, ['plugin/bomb.txt' => str_repeat('a', 4 * 1024 * 1024)]);

    expect(fn () => extractInto($this->zip, $this->target))
        ->toThrow(UnsafeZipException::class, 'compressed more than 200 to 1')
        ->and(treeOf($this->target))->toBe([]);
});

test('a single root is required when asked for', function (array $files, string $message) {
    builtZip($this->zip, $files);

    expect(fn () => extractInto($this->zip, $this->target, singleRoot: true))
        ->toThrow(UnsafeZipException::class, $message);

    // Without the requirement the same archive unpacks.
    expect(extractInto($this->zip, $this->target)['root'])->toBeNull();
})->with([
    'a file at the top' => [['plugin.json' => '{}', 'plugin/a.php' => '<?php'], 'outside its top-level folder'],
    'two folders' => [['one/plugin.json' => '{}', 'two/theme.json' => '{}'], 'exactly one top-level folder'],
]);

test('an entry that holds more than its header says is refused and the target emptied', function () {
    File::put($this->zip, rawZip([
        ['name' => 'plugin/'],
        ['name' => 'plugin/good.php', 'data' => '<?php // fine'],
        ['name' => 'plugin/liar.php', 'data' => str_repeat('x', 20), 'size' => 5],
    ]));

    expect(fn () => extractInto($this->zip, $this->target))->toThrow(UnsafeZipException::class)
        ->and(is_dir($this->target))->toBeTrue()
        ->and(treeOf($this->target))->toBe([]);
});

test('the target must be an existing empty folder that is not a link', function (Closure $prepare) {
    builtZip($this->zip, ['plugin/plugin.json' => '{}']);

    extractInto($this->zip, $prepare($this));
})->with([
    'not empty' => function ($test) {
        File::put($test->target.'/already-here', 'x');

        return $test->target;
    },
    'missing' => fn ($test) => $test->root.'/missing',
    'a link' => function ($test) {
        symlink($test->target, $test->root.'/link');

        return $test->root.'/link';
    },
])->throws(UnsafeZipException::class, 'must be an empty folder');

test('a file that is not a ZIP is refused', function () {
    File::put($this->zip, 'not a zip at all');

    extractInto($this->zip, $this->target);
})->throws(UnsafeZipException::class, 'not a readable ZIP');

test('an empty archive is refused', function () {
    File::put($this->zip, rawZip([]));

    extractInto($this->zip, $this->target);
})->throws(UnsafeZipException::class);

test('the presets read their limits from config', function () {
    config(['koma.packages.extension.max_entries' => 7, 'koma.packages.core.max_expanded_bytes' => 123]);

    expect(ZipLimits::extension()->maxEntries)->toBe(7)
        ->and(ZipLimits::extension()->maxExpandedBytes)->toBe(52428800)
        ->and(ZipLimits::corePackage()->maxExpandedBytes)->toBe(123)
        ->and(ZipLimits::corePackage()->maxEntries)->toBe(30000);
});
