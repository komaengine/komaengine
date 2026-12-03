<?php

namespace App\Engine\Trust;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Fetches signed documents and packages from the hosts in
 * `config('koma.trust.hosts')`, and nothing else.
 *
 * HTTPS only, no redirects, no query string, cookies, or identifying
 * headers; the user agent is "KomaEngine". Every body is read with a byte
 * cap whatever Content-Length says. Nothing fetched here is trusted: a
 * document goes to {@see SignedDocument}, a package is checked against the
 * SHA-256 a verified document names.
 */
final class RemoteFetcher
{
    public const CONNECT_TIMEOUT_SECONDS = 5;

    public const DOCUMENT_TIMEOUT_SECONDS = 10;

    public const DOWNLOAD_TIMEOUT_SECONDS = 120;

    private const CHUNK_BYTES = 1048576;

    /**
     * Fetch `<url>` and its detached signature `<url>.sig`.
     *
     * @return array{body: string, sig: string}
     *
     * @throws TrustException
     */
    public function document(string $url, int $maxBytes): array
    {
        $this->assertAllowed($url);

        return [
            'body' => $this->fetchString($url, $maxBytes),
            'sig' => $this->fetchString($url.'.sig', SignedDocument::MAX_SIGNATURE_BYTES),
        ];
    }

    /**
     * Stream `<url>` into `$target`, through a temporary file beside it that
     * is renamed only once the whole body arrived within the cap and, when
     * given, matched `$sha256`. Any failure deletes the temporary file.
     *
     * @return string the SHA-256 of what was saved
     *
     * @throws TrustException
     */
    public function download(string $url, string $target, int $maxBytes, ?string $sha256): string
    {
        $this->assertAllowed($url);

        if ($sha256 !== null && preg_match('/\A[0-9a-f]{64}\z/D', $sha256) !== 1) {
            throw new TrustException('The expected SHA-256 is not 64 lower-case hex characters.');
        }

        $directory = dirname($target);

        if (! is_dir($directory) || is_link($target) || file_exists($target)) {
            throw new TrustException('The download target must be a new file in an existing folder.');
        }

        $temporary = $directory.'/.'.basename($target).'.'.bin2hex(random_bytes(8)).'.part';
        $output = @fopen($temporary, 'xb');

        if (! is_resource($output)) {
            throw new TrustException('The download could not be saved: the folder is not writable.');
        }

        $hash = hash_init('sha256');

        try {
            $this->stream($url, $maxBytes, self::DOWNLOAD_TIMEOUT_SECONDS, function (string $chunk) use ($output, $hash): void {
                if (fwrite($output, $chunk) !== strlen($chunk)) {
                    throw new TrustException('The download could not be saved completely; check the free disk space.');
                }

                hash_update($hash, $chunk);
            });

            if (! fflush($output) || ! fclose($output)) {
                throw new TrustException('The download could not be saved completely; check the free disk space.');
            }

            $digest = hash_final($hash);

            if ($sha256 !== null && ! hash_equals($sha256, $digest)) {
                throw new TrustException('The download does not match its expected SHA-256.');
            }

            if (! @rename($temporary, $target)) {
                throw new TrustException('The download could not be moved into place.');
            }

            return $digest;
        } catch (Throwable $exception) {
            if (is_resource($output)) {
                fclose($output);
            }

            @unlink($temporary);

            throw $exception instanceof TrustException
                ? $exception
                : new TrustException('The download failed.', 0, $exception);
        }
    }

    /** True when `$url` is HTTPS under one of the configured host prefixes. */
    public function allowed(string $url): bool
    {
        if (preg_match('/[\x00-\x20\x7F\\\\?#]/', $url) === 1 || ! str_starts_with($url, 'https://')) {
            return false;
        }

        foreach ((array) config('koma.trust.hosts', []) as $prefix) {
            if (is_string($prefix) && str_starts_with($prefix, 'https://') && str_ends_with($prefix, '/')
                && substr_count($prefix, '/') >= 3 && str_starts_with($url, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function assertAllowed(string $url): void
    {
        if (! $this->allowed($url)) {
            throw new TrustException('KomaEngine only fetches HTTPS addresses on its own trusted hosts, without a query string.');
        }
    }

    private function fetchString(string $url, int $maxBytes): string
    {
        $body = '';

        $this->stream($url, $maxBytes, self::DOCUMENT_TIMEOUT_SECONDS, function (string $chunk) use (&$body): void {
            $body .= $chunk;
        });

        return $body;
    }

    /**
     * @param  callable(string): void  $write
     */
    private function stream(string $url, int $maxBytes, int $timeout, callable $write): void
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        try {
            $response = $this->request($timeout)->get($url);
        } catch (Throwable $exception) {
            throw new TrustException("{$host} could not be reached.", 0, $exception);
        }

        $this->assertResponse($response, $host, $maxBytes);
        $body = $response->toPsrResponse()->getBody();
        $bytes = 0;

        while (! $body->eof()) {
            $chunk = $body->read(self::CHUNK_BYTES);
            $bytes += strlen($chunk);

            if ($bytes > $maxBytes) {
                throw new TrustException("The response is larger than {$maxBytes} bytes.");
            }

            if ($chunk !== '') {
                $write($chunk);
            }
        }
    }

    private function assertResponse(Response $response, string $host, int $maxBytes): void
    {
        if ($response->redirect()) {
            throw new TrustException("{$host} answered with a redirect, which KomaEngine does not follow.");
        }

        if ($response->status() !== 200) {
            throw new TrustException("{$host} answered with HTTP {$response->status()}.");
        }

        $length = $response->header('Content-Length');

        if ($length !== '' && ctype_digit($length) && (int) $length > $maxBytes) {
            throw new TrustException("The response is larger than {$maxBytes} bytes.");
        }
    }

    private function request(int $timeout): PendingRequest
    {
        return Http::withUserAgent('KomaEngine')
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout($timeout)
            ->withoutRedirecting()
            ->withOptions(['stream' => true, 'cookies' => false])
            // The client adds a JSON content type to every request; a GET
            // sends no body, so it goes.
            ->withRequestMiddleware(fn (RequestInterface $request) => $request->withoutHeader('Content-Type'));
    }
}
