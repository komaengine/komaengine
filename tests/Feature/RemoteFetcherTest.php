<?php

use App\Engine\Trust\RemoteFetcher;
use App\Engine\Trust\TrustException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const FETCH_BASE = 'https://komaengine.com/';

beforeEach(function () {
    config(['koma.trust.hosts' => [FETCH_BASE]]);
    Http::preventStrayRequests();
    $this->downloads = storage_path('framework/testing/fetch-'.Str::uuid());
    File::ensureDirectoryExists($this->downloads);
});

afterEach(function () {
    File::deleteDirectory($this->downloads);
});

function fetcher(): RemoteFetcher
{
    return app(RemoteFetcher::class);
}

test('a document and its signature are fetched with nothing about the site', function () {
    Http::fake([
        FETCH_BASE.'releases/update.json' => Http::response('{"schema":"koma-update-v1"}'),
        FETCH_BASE.'releases/update.json.sig' => Http::response('{"key_id":"x","signature":"y"}'),
    ]);

    expect(fetcher()->document(FETCH_BASE.'releases/update.json', 65536))->toBe([
        'body' => '{"schema":"koma-update-v1"}',
        'sig' => '{"key_id":"x","signature":"y"}',
    ]);

    Http::assertSentCount(2);
    Http::assertSent(function (Request $request) {
        $headers = array_change_key_case($request->headers());

        return $request->method() === 'GET'
            && $request->toPsrRequest()->getUri()->getQuery() === ''
            && $request->header('User-Agent') === ['KomaEngine']
            && ! isset($headers['cookie'], $headers['referer'], $headers['authorization'])
            && ! isset($headers['content-type'])
            && array_diff(array_keys($headers), ['user-agent', 'host']) === [];
    });
});

test('only HTTPS addresses under a trusted host prefix are fetched', function (string $url) {
    Http::fake();

    expect(fn () => fetcher()->document($url, 1024))
        ->toThrow(TrustException::class, 'only fetches HTTPS addresses on its own trusted hosts');

    Http::assertNothingSent();
})->with([
    'another host' => ['https://evil.example/releases/update.json'],
    'a look-alike host' => ['https://komaengine.com.evil.example/releases/update.json'],
    'a user before the host' => ['https://komaengine.com@evil.example/x.json'],
    'plain HTTP' => ['http://komaengine.com/releases/update.json'],
    'a query string' => [FETCH_BASE.'releases/update.json?site=example.org'],
    'a fragment' => [FETCH_BASE.'releases/update.json#x'],
    'a backslash' => ['https://komaengine.com\\@evil.example/x'],
    'whitespace' => [FETCH_BASE.'releases/update .json'],
]);

test('a host prefix that is not HTTPS or not a folder is ignored', function (string $prefix, string $url) {
    config(['koma.trust.hosts' => [$prefix]]);

    expect(fetcher()->allowed($url))->toBeFalse();
})->with([
    'plain HTTP prefix' => ['http://komaengine.com/', 'http://komaengine.com/x.json'],
    'no trailing slash' => ['https://komaengine.com', 'https://komaengine.com.evil.example/x.json'],
]);

test('a redirect is refused, not followed', function () {
    Http::fake([
        FETCH_BASE.'releases/update.json' => Http::response('', 302, ['Location' => 'https://evil.example/update.json']),
        '*' => Http::response('should never be fetched'),
    ]);

    expect(fn () => fetcher()->document(FETCH_BASE.'releases/update.json', 1024))
        ->toThrow(TrustException::class, 'redirect, which KomaEngine does not follow');

    Http::assertSentCount(1);
});

test('an answer other than 200 is refused', function () {
    Http::fake([FETCH_BASE.'*' => Http::response('gone', 404)]);

    fetcher()->document(FETCH_BASE.'releases/update.json', 1024);
})->throws(TrustException::class, 'answered with HTTP 404');

test('a response over the cap is refused by its Content-Length header', function () {
    Http::fake([FETCH_BASE.'*' => Http::response('small', 200, ['Content-Length' => '999999'])]);

    fetcher()->document(FETCH_BASE.'releases/update.json', 1024);
})->throws(TrustException::class, 'larger than 1024 bytes');

test('a response over the cap is refused while it streams', function () {
    Http::fake([FETCH_BASE.'*' => Http::response(str_repeat('x', 2048))]);

    fetcher()->document(FETCH_BASE.'releases/update.json', 1024);
})->throws(TrustException::class, 'larger than 1024 bytes');

test('a signature file over 1 KB is refused', function () {
    Http::fake([
        FETCH_BASE.'releases/update.json' => Http::response('{}'),
        FETCH_BASE.'releases/update.json.sig' => Http::response(str_repeat(' ', 1025)),
    ]);

    fetcher()->document(FETCH_BASE.'releases/update.json', 1024);
})->throws(TrustException::class, 'larger than 1024 bytes');

test('a download lands under its name only once complete and matching', function () {
    $body = random_bytes(3 * 1024 * 1024 + 17);
    Http::fake([FETCH_BASE.'downloads/*' => Http::response($body)]);
    $target = $this->downloads.'/package.zip';

    $digest = fetcher()->download(FETCH_BASE.'downloads/package.zip', $target, 4 * 1024 * 1024, hash('sha256', $body));

    expect($digest)->toBe(hash('sha256', $body))
        ->and(File::get($target))->toBe($body)
        ->and(File::files($this->downloads))->toHaveCount(1)
        ->and(File::allFiles($this->downloads, true))->toHaveCount(1);
});

test('a download without an expected digest returns the one it saw', function () {
    Http::fake([FETCH_BASE.'downloads/*' => Http::response('bytes')]);

    expect(fetcher()->download(FETCH_BASE.'downloads/p.zip', $this->downloads.'/p.zip', 1024, null))
        ->toBe(hash('sha256', 'bytes'));
});

test('a download that fails leaves nothing behind', function (Closure $fake, ?string $sha256, string $message) {
    Http::fake([FETCH_BASE.'downloads/*' => $fake()]);
    $target = $this->downloads.'/package.zip';

    expect(fn () => fetcher()->download(FETCH_BASE.'downloads/package.zip', $target, 1024, $sha256))
        ->toThrow(TrustException::class, $message)
        ->and(file_exists($target))->toBeFalse()
        ->and(scandir($this->downloads))->toBe(['.', '..']);
})->with([
    'a SHA-256 mismatch' => [fn () => Http::response('tampered'), hash('sha256', 'original'), 'does not match its expected SHA-256'],
    'too large mid-stream' => [fn () => Http::response(str_repeat('x', 1025)), null, 'larger than 1024 bytes'],
    'too large by header' => [fn () => Http::response('x', 200, ['Content-Length' => '5000']), null, 'larger than 1024 bytes'],
    'an error answer' => [fn () => Http::response('no', 500), null, 'answered with HTTP 500'],
    'a connection failure' => [fn () => fn () => throw new \Illuminate\Http\Client\ConnectionException('down'), null, 'could not be reached'],
]);

test('a download never replaces an existing file or writes through a link', function () {
    Http::fake([FETCH_BASE.'downloads/*' => Http::response('new')]);
    File::put($this->downloads.'/existing.zip', 'old');
    symlink($this->downloads.'/existing.zip', $this->downloads.'/link.zip');

    foreach (['existing.zip', 'link.zip'] as $name) {
        expect(fn () => fetcher()->download(FETCH_BASE.'downloads/p.zip', $this->downloads.'/'.$name, 1024, null))
            ->toThrow(TrustException::class, 'must be a new file in an existing folder');
    }

    expect(File::get($this->downloads.'/existing.zip'))->toBe('old');
    Http::assertNothingSent();
});

test('an expected digest that is not lower-case hex is refused', function () {
    Http::fake();

    fetcher()->download(FETCH_BASE.'downloads/p.zip', $this->downloads.'/p.zip', 1024, strtoupper(hash('sha256', 'x')));
})->throws(TrustException::class, 'not 64 lower-case hex');
