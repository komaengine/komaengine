<?php

// Release tooling for directory packages and the signed documents, run by
// package-extension.sh, write-update-manifest.sh, and write-directory-index.sh
// inside the pinned PHP CLI image with no network. That image has zlib but no
// zip extension, so ZIPs are written and read here directly: one root folder,
// sorted entries, a fixed timestamp, fixed permissions, and no extra fields,
// so the same tree always gives the same bytes.
//
//   php release-tool.php package TREE plugin|theme OUT_DIR MTIME
//   php release-tool.php update-manifest ZIP VERSION MIN_FROM RELEASE_URL SERIAL GENERATED_AT RELEASED OUT [DOWNLOADS_URL]
//   php release-tool.php directory-index SOURCE PACKAGES_DIR SERIAL GENERATED_AT OUT

declare(strict_types=1);

const DOWNLOADS = 'https://komaengine.com/downloads/';
const SLUG = '/\A[a-z0-9][a-z0-9-]{0,63}\z/D';
const VERSION = '/\A[0-9]+\.[0-9]+\.[0-9]+\z/D';
const SEGMENT = '/\A[A-Za-z0-9._@+~-]+\z/D';
const TIME = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D';
const VALID_DAYS = 30;

function fail(string $message): never
{
    fwrite(STDERR, "release-tool: {$message}\n");
    exit(1);
}

function writeJson(string $path, array $data): void
{
    if (file_exists($path)) {
        fail(basename($path).' already exists.');
    }

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

    if (file_put_contents($path, $json) === false) {
        fail('cannot write '.basename($path).'.');
    }
}

function timestamp(string $value): int
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));

    if (preg_match(TIME, $value) !== 1 || $parsed === false || $parsed->format('Y-m-d\TH:i:s\Z') !== $value) {
        fail("{$value} is not a UTC time such as 2026-11-20T00:00:00Z.");
    }

    return $parsed->getTimestamp();
}

function serial(string $value): int
{
    if (preg_match('/\A[1-9][0-9]{0,17}\z/D', $value) !== 1) {
        fail('the serial must be a positive whole number.');
    }

    return (int) $value;
}

function window(string $generatedAt): array
{
    $start = timestamp($generatedAt);

    return ['generated_at' => $generatedAt, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $start + VALID_DAYS * 86400)];
}

function safeRelative(string $path): bool
{
    foreach (explode('/', $path) as $segment) {
        if ($segment === '.' || $segment === '..' || preg_match(SEGMENT, $segment) !== 1) {
            return false;
        }
    }

    return $path !== '' && strlen($path) <= 1024;
}

/**
 * Check an extension manifest the way the directory publishes it.
 *
 * @param  callable(string): bool  $hasFile  whether a path relative to the extension root is a file
 */
function checkManifest(mixed $manifest, string $type, string $slug, callable $hasFile): array
{
    $file = "{$type}.json";

    if (! is_array($manifest) || array_is_list($manifest)) {
        fail("{$slug}/{$file} is not a JSON object.");
    }

    $require = function (bool $ok, string $what) use ($slug, $file): void {
        if (! $ok) {
            fail("{$slug}/{$file}: {$what}");
        }
    };
    $requires = $manifest['requires'] ?? null;

    $require(($manifest['slug'] ?? null) === $slug, "\"slug\" must be \"{$slug}\", the folder's name.");
    $require(preg_match(SLUG, $slug) === 1, 'the slug must be lower-case letters, digits, and hyphens, at most 64.');
    $require(is_string($manifest['name'] ?? null) && trim($manifest['name']) !== '', '"name" is required.');
    $require(is_string($manifest['version'] ?? null) && preg_match(VERSION, $manifest['version']) === 1, '"version" must be x.y.z.');
    $require(is_array($requires) && is_string($requires['koma'] ?? null) && preg_match(VERSION, $requires['koma']) === 1, '"requires.koma" must be x.y.z.');
    $require(! isset($requires['php']) || (is_string($requires['php']) && preg_match(VERSION, $requires['php']) === 1), '"requires.php" must be x.y.z when present.');

    foreach (['description', 'author'] as $key) {
        $require(! isset($manifest[$key]) || is_string($manifest[$key]), "\"{$key}\" must be text.");
    }

    if ($type === 'plugin') {
        $require(is_string($manifest['class'] ?? null) && $manifest['class'] !== '', '"class" is required.');
        $entry = $manifest['entry'] ?? null;
        $require(is_string($entry) && safeRelative($entry) && $hasFile($entry), '"entry" must name a file in the plugin.');
    } else {
        $preview = $manifest['preview'] ?? null;
        $require($preview === null || (is_string($preview) && safeRelative($preview) && $hasFile($preview)), '"preview" must name a file in the theme.');
    }

    return $manifest;
}

/** @return list<string> every path under $root, folders ending in /, in byte order */
function treePaths(string $root, string $prefix = ''): array
{
    $paths = [];

    foreach (scandir($root.'/'.$prefix) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }

        $relative = $prefix === '' ? $name : $prefix.'/'.$name;
        $full = $root.'/'.$relative;

        if (! safeRelative($relative)) {
            fail("{$relative} is not a name the extractor accepts.");
        }

        if (is_link($full) || (! is_file($full) && ! is_dir($full))) {
            fail("{$relative} is a link or a special file.");
        }

        if (is_dir($full)) {
            $paths[] = $relative.'/';
            array_push($paths, ...treePaths($root, $relative));
        } else {
            $paths[] = $relative;
        }
    }

    sort($paths, SORT_STRING);

    return $paths;
}

/** @param  array<string, ?string>  $entries  name => contents, or null for a folder */
function writeZip(string $path, array $entries, int $mtime): void
{
    $time = getdate($mtime);
    $dosTime = ($time['hours'] << 11) | ($time['minutes'] << 5) | intdiv($time['seconds'], 2);
    $dosDate = (max(0, $time['year'] - 1980) << 9) | ($time['mon'] << 5) | $time['mday'];
    $local = '';
    $central = '';

    foreach ($entries as $name => $contents) {
        $folder = $contents === null;
        $data = $folder ? '' : gzdeflate($contents, 9);
        $method = $folder ? 0 : 8;
        $crc = $folder ? 0 : crc32($contents);
        $size = $folder ? 0 : strlen($contents);
        $mode = $folder ? 0040755 : 0100644;
        $offset = strlen($local);

        $local .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, $method, $dosTime, $dosDate, $crc, strlen($data), $size, strlen($name), 0)
            .$name.$data;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, (3 << 8) | 20, 20, 0, $method, $dosTime, $dosDate, $crc,
            strlen($data), $size, strlen($name), 0, 0, 0, 0, $mode << 16, $offset).$name;
    }

    if (strlen($local) + strlen($central) > 0xFFFFFFFF || count($entries) > 0xFFFF) {
        fail('the package is too large for a plain ZIP.');
    }

    $zip = $local.$central.pack('VvvvvVVv', 0x06054B50, 0, 0, count($entries), count($entries), strlen($central), strlen($local), 0);

    if (file_exists($path) || file_put_contents($path, $zip) === false) {
        fail(basename($path).' already exists or cannot be written.');
    }
}

/** @return array<string, array{method: int, crc: int, compressed: int, size: int, offset: int, flags: int}> */
function readZipDirectory(string $bytes): array
{
    // The end record is the last of its kind; these archives carry no comment.
    $end = strrpos($bytes, pack('V', 0x06054B50));

    if ($end === false || strlen($bytes) < $end + 22) {
        fail('not a ZIP archive.');
    }

    $eocd = unpack('Vsig/vdisk/vstart/vcount/vtotal/Vsize/Voffset/vcomment', substr($bytes, $end, 22));
    $entries = [];
    $at = $eocd['offset'];

    for ($index = 0; $index < $eocd['total']; $index++) {
        $head = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset', substr($bytes, $at, 46));

        if (($head['sig'] ?? 0) !== 0x02014B50) {
            fail('the ZIP central directory is damaged.');
        }

        $name = substr($bytes, $at + 46, $head['name']);
        $entries[$name] = ['method' => $head['method'], 'crc' => $head['crc'], 'compressed' => $head['compressed'],
            'size' => $head['size'], 'offset' => $head['offset'], 'flags' => $head['flags']];
        $at += 46 + $head['name'] + $head['extra'] + $head['comment'];
    }

    return $entries;
}

function readZipEntry(string $bytes, array $entry, string $name): string
{
    $head = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra', substr($bytes, $entry['offset'], 30));

    if (($head['sig'] ?? 0) !== 0x04034B50 || ($entry['flags'] & 1) === 1) {
        fail("{$name} in the ZIP is damaged or encrypted.");
    }

    $data = substr($bytes, $entry['offset'] + 30 + $head['name'] + $head['extra'], $entry['compressed']);
    $contents = match ($entry['method']) {
        0 => $data,
        8 => @gzinflate($data),
        default => false,
    };

    if (! is_string($contents) || strlen($contents) !== $entry['size'] || crc32($contents) !== $entry['crc']) {
        fail("{$name} in the ZIP cannot be read.");
    }

    return $contents;
}

/** @return array{0: string, 1: array<string, mixed>} the root folder and the decoded manifest */
function packageManifest(string $zipPath, string $type, string $slug): array
{
    $bytes = (string) file_get_contents($zipPath);
    $entries = readZipDirectory($bytes);
    $file = "{$slug}/{$type}.json";

    foreach (array_keys($entries) as $name) {
        if (! str_starts_with($name, "{$slug}/") || ! safeRelative(rtrim($name, '/'))) {
            fail(basename($zipPath)." holds {$name}, outside the single root {$slug}/ or with an unsafe name.");
        }
    }

    if (! isset($entries[$file]) || isset($entries["{$slug}/".($type === 'plugin' ? 'theme' : 'plugin').'.json'])) {
        fail(basename($zipPath)." must hold {$file} and not the other manifest.");
    }

    try {
        $manifest = json_decode(readZipEntry($bytes, $entries[$file], $file), true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fail("{$file} is not valid JSON.");
    }

    return [$bytes, checkManifest($manifest, $type, $slug, fn (string $path) => isset($entries["{$slug}/{$path}"]))];
}

/**
 * What a package must not carry: an environment file or a key-shaped
 * secret. A bundled Composer vendor/ must
 * match composer.lock exactly, with no development packages. Messages name
 * the file, never what matched.
 *
 * @param  list<string>  $paths  from treePaths()
 */
function checkPackageContents(string $tree, string $slug, array $paths): void
{
    foreach ($paths as $path) {
        if (preg_match('/\A\.env(\..*)?\z/D', basename(rtrim($path, '/'))) === 1) {
            fail("{$slug}/{$path} is an environment file.");
        }

        if (str_ends_with($path, '/')) {
            continue;
        }

        $contents = (string) file_get_contents("{$tree}/{$path}");

        // Live keys and webhook signing secrets anywhere. Test keys only in a
        // vendored package's documentation, where Stripe prints a published
        // sample.
        if (preg_match('/\b(?:sk|rk)_live_[A-Za-z0-9]{10,}|\bwhsec_[A-Za-z0-9]{10,}/', $contents) === 1
            || (preg_match('/\b(?:sk|rk)_test_[A-Za-z0-9]{10,}/', $contents) === 1
                && ! (str_starts_with($path, 'vendor/') && str_ends_with($path, '.md')))) {
            fail("{$slug}/{$path} holds something shaped like a secret key.");
        }
    }

    if (! is_file("{$tree}/composer.lock")) {
        if (is_dir("{$tree}/vendor")) {
            fail("{$slug} ships vendor/ without the composer.lock it was installed from.");
        }

        return;
    }

    $json = function (string $file) use ($tree, $slug): array {
        try {
            $data = json_decode((string) @file_get_contents("{$tree}/{$file}"), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            fail("{$slug}/{$file} is missing or not valid JSON.");
        }

        return is_array($data) ? $data : fail("{$slug}/{$file} is not a JSON object.");
    };
    $versions = function (array $packages): array {
        $found = [];
        foreach ($packages as $package) {
            $found[(string) ($package['name'] ?? '')] = (string) ($package['version'] ?? '');
        }
        ksort($found, SORT_STRING);

        return $found;
    };
    $lock = $json('composer.lock');
    $installed = $json('vendor/composer/installed.json');

    if ($versions($installed['packages'] ?? []) !== $versions($lock['packages'] ?? [])) {
        fail("{$slug}/vendor does not match composer.lock.");
    }

    if (($installed['dev'] ?? true) !== false || ($installed['dev-package-names'] ?? []) !== []) {
        fail("{$slug}/vendor holds development packages; install with --no-dev.");
    }
}

function package(array $args): void
{
    [$tree, $type, $outDir, $mtime] = $args + [null, null, null, null];

    if (! in_array($type, ['plugin', 'theme'], true) || ! is_dir((string) $tree) || ! is_dir((string) $outDir)
        || preg_match('/\A[0-9]{1,12}\z/D', (string) $mtime) !== 1) {
        fail('usage: package TREE plugin|theme OUT_DIR MTIME');
    }

    $slug = basename((string) $tree);
    $other = $type === 'plugin' ? 'theme' : 'plugin';

    if (! is_file("{$tree}/{$type}.json") || file_exists("{$tree}/{$other}.json")) {
        fail("{$slug} must hold {$type}.json and not {$other}.json.");
    }

    try {
        $manifest = json_decode((string) file_get_contents("{$tree}/{$type}.json"), true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fail("{$slug}/{$type}.json is not valid JSON.");
    }

    $manifest = checkManifest($manifest, $type, $slug, fn (string $path) => is_file("{$tree}/{$path}") && ! is_link("{$tree}/{$path}"));
    // A package never ships its tests: they run in Community's suite, and
    // they stay in the repository and in source archives.
    $paths = array_values(array_filter(treePaths((string) $tree), fn (string $path) => ! str_starts_with($path, 'tests/')));
    checkPackageContents((string) $tree, $slug, $paths);
    $entries = ["{$slug}/" => null];

    foreach ($paths as $path) {
        $entries["{$slug}/{$path}"] = str_ends_with($path, '/') ? null : (string) file_get_contents("{$tree}/{$path}");
    }

    $name = "{$slug}-{$manifest['version']}.zip";
    $target = "{$outDir}/{$name}";
    writeZip($target, $entries, (int) $mtime);

    echo json_encode(['file' => $name, 'type' => $type, 'slug' => $slug, 'version' => $manifest['version'],
        'sha256' => hash_file('sha256', $target), 'bytes' => filesize($target), 'entries' => count($entries)], JSON_UNESCAPED_SLASHES)."\n";
}

function updateManifest(array $args): void
{
    [$zip, $version, $minFrom, $releaseUrl, $serial, $generatedAt, $released, $out, $downloads] = $args + array_fill(0, 9, null);

    if ($out === null || ! is_file((string) $zip)) {
        fail('usage: update-manifest ZIP VERSION MIN_FROM RELEASE_URL SERIAL GENERATED_AT RELEASED OUT [DOWNLOADS_URL]');
    }

    // A rehearsal's test feed (KOMA_TEST_UPDATE_FEED) serves the ZIP itself.
    $downloads ??= DOWNLOADS;

    if (preg_match('#\Ahttps://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~-]+)*/downloads/\z#D', $downloads) !== 1) {
        fail('--downloads-url must be an https:// address ending in /downloads/.');
    }

    $file = basename($zip);

    if (preg_match('/\Akomaengine-\d{8}-\d{6}\.zip\z/D', $file) !== 1) {
        fail("{$file} is not named like a release ZIP (komaengine-YYYYMMDD-HHMMSS.zip).");
    }

    if (preg_match(VERSION, $version) !== 1 || preg_match(VERSION, $minFrom) !== 1 || version_compare($minFrom, $version, '>')) {
        fail('the version and --min-from must be x.y.z, with --min-from not above the version.');
    }

    if ($releaseUrl !== "https://github.com/komaengine/komaengine/releases/tag/v{$version}") {
        fail("--release-url must be https://github.com/komaengine/komaengine/releases/tag/v{$version}.");
    }

    if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $released) !== 1) {
        fail('--released must be YYYY-MM-DD.');
    }

    $bytes = (string) file_get_contents($zip);
    $entries = readZipDirectory($bytes);

    foreach (array_keys($entries) as $name) {
        if (! str_starts_with($name, 'komaengine/')) {
            fail("{$file} holds {$name}, outside komaengine/.");
        }
    }

    foreach (['komaengine/VERSION', 'komaengine/composer.json', 'komaengine/KOMA-BUILD-METADATA.txt'] as $required) {
        if (! isset($entries[$required])) {
            fail("{$file} has no {$required}; only an official release ZIP can be published.");
        }
    }

    if (trim(readZipEntry($bytes, $entries['komaengine/VERSION'], 'VERSION')) !== $version) {
        fail("{$file} is not version {$version}.");
    }

    if (! str_contains("\n".readZipEntry($bytes, $entries['komaengine/KOMA-BUILD-METADATA.txt'], 'KOMA-BUILD-METADATA.txt')."\n", "\nrelease_version={$version}\n")) {
        fail("{$file}'s build metadata is not for version {$version}.");
    }

    $composer = json_decode(readZipEntry($bytes, $entries['komaengine/composer.json'], 'composer.json'), true);
    $php = is_array($composer) ? ($composer['require']['php'] ?? null) : null;

    if (! is_string($php) || preg_match('/\A>=\s*([0-9]+)\.([0-9]+)(?:\.([0-9]+))?(?:\s|\z)/', $php, $match) !== 1) {
        fail("{$file}'s composer.json has no PHP requirement starting with >=x.y.");
    }

    $document = ['schema' => 'koma-update-v1', 'version' => $version, 'released' => $released,
        'zip_url' => $downloads.$file, 'zip_sha256' => hash('sha256', $bytes), 'zip_bytes' => strlen($bytes),
        'min_from' => $minFrom, 'requires' => ['php' => "{$match[1]}.{$match[2]}.".($match[3] ?? '0')],
        'release_url' => $releaseUrl, 'serial' => serial($serial)] + window($generatedAt);

    writeJson($out, $document);
    echo 'Wrote '.basename($out)." for {$version} ({$file}, sha256 {$document['zip_sha256']}).\n";
}

function directoryIndex(array $args): void
{
    [$source, $packagesDir, $serial, $generatedAt, $out] = $args + array_fill(0, 5, null);

    if ($out === null || ! is_file((string) $source) || ! is_dir((string) $packagesDir)) {
        fail('usage: directory-index SOURCE PACKAGES_DIR SERIAL GENERATED_AT OUT');
    }

    try {
        $list = json_decode((string) file_get_contents($source), true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        fail('the source list is not valid JSON.');
    }

    if (! is_array($list) || array_keys($list) !== ['packages'] || ! is_array($list['packages']) || ! array_is_list($list['packages'])) {
        fail('the source list must be {"packages": [...]}.');
    }

    $packages = [];

    foreach ($list['packages'] as $item) {
        $keys = is_array($item) ? array_keys($item) : [];
        sort($keys);
        $allowed = (($item['type'] ?? null) === 'theme') ? [['homepage', 'slug', 'type', 'version'], ['homepage', 'preview', 'slug', 'type', 'version']] : [['homepage', 'slug', 'type', 'version']];

        if (! in_array($keys, $allowed, true) || ! in_array($item['type'], ['plugin', 'theme'], true)
            || ! is_string($item['slug']) || preg_match(SLUG, $item['slug']) !== 1
            || ! is_string($item['version']) || preg_match(VERSION, $item['version']) !== 1
            || ! is_string($item['homepage']) || ! str_starts_with($item['homepage'], 'https://')) {
            fail('each source entry needs type (plugin or theme), slug, version x.y.z, an https homepage, and for a theme an optional preview.');
        }

        $key = "{$item['type']}:{$item['slug']}";

        if (isset($packages[$key])) {
            fail("{$key} is listed twice.");
        }

        $file = "{$item['slug']}-{$item['version']}.zip";
        $zip = "{$packagesDir}/{$file}";

        if (! is_file($zip)) {
            fail("{$file} is not in the packages folder.");
        }

        [$bytes, $manifest] = packageManifest($zip, $item['type'], $item['slug']);

        if ($manifest['version'] !== $item['version']) {
            fail("{$file} holds version {$manifest['version']}.");
        }

        $entry = ['type' => $item['type'], 'slug' => $item['slug'], 'name' => $manifest['name'],
            'version' => $manifest['version'], 'description' => $manifest['description'] ?? '',
            'author' => $manifest['author'] ?? '',
            'requires' => array_filter(['koma' => $manifest['requires']['koma'], 'php' => $manifest['requires']['php'] ?? null]),
            'zip_url' => DOWNLOADS.$file, 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes),
            'homepage' => $item['homepage']];

        if (isset($item['preview'])) {
            if (! is_string($item['preview']) || preg_match('/\A[a-z0-9][a-z0-9.-]*\.(png|jpg|webp)\z/D', $item['preview']) !== 1
                || ! is_file("{$packagesDir}/{$item['preview']}")) {
                fail("the preview for {$key} must be a .png, .jpg, or .webp file in the packages folder.");
            }

            $entry += ['preview_url' => DOWNLOADS.$item['preview'], 'preview_sha256' => hash_file('sha256', "{$packagesDir}/{$item['preview']}")];
        }

        $packages[$key] = $entry;
    }

    ksort($packages, SORT_STRING);
    writeJson($out, ['schema' => 'koma-directory-v1', 'serial' => serial($serial)] + window($generatedAt)
        + ['packages' => array_values($packages)]);
    echo 'Wrote '.basename($out).' with '.count($packages)." package(s).\n";
}

date_default_timezone_set('UTC');

match ($argv[1] ?? '') {
    'package' => package(array_slice($argv, 2)),
    'update-manifest' => updateManifest(array_slice($argv, 2)),
    'directory-index' => directoryIndex(array_slice($argv, 2)),
    default => fail('unknown command.'),
};
