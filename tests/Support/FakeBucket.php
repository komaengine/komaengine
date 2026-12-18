<?php

namespace Tests\Support;

use Aws\Api\DateTimeResult;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;

/**
 * An in-memory bucket behind the AWS SDK's `handler` option. It answers the
 * few S3 operations the media checks use, so a test can make a provider
 * refuse in ways the S3 test server will not: a denied operation, a wrong
 * clock, a TLS failure, a bucket anyone can read. Requests are signed as
 * usual before they arrive here; one without a signature is anonymous.
 */
final class FakeBucket
{
    /** @var array<string, string> object key => bytes */
    public array $objects = [];

    /** @var array<string, int> object key => when it was last written (a Unix time) */
    public array $modified = [];

    /** @var array<string, array{0: ?string, 1: ?int, 2?: int}> operation => [error code, HTTP status, cURL errno] */
    public array $failures = [];

    /** @var array<string, array{0: string, 1: int}> object key => [error code, HTTP status] for a write of that key alone */
    public array $writeFailures = [];

    /** Whether an unsigned request may read objects. */
    public bool $public = false;

    /** @var list<string> every operation asked for, signed or not */
    public array $operations = [];

    public function handler(): callable
    {
        return fn (CommandInterface $command, RequestInterface $request): PromiseInterface => $this->answer($command, $request);
    }

    /** Fails one operation: by error code and status, or with no answer (status null) and a cURL error number. */
    public function fail(string $operation, ?string $code, ?int $status, int $errno = 7): self
    {
        $this->failures[$operation] = [$code, $status, $errno];

        return $this;
    }

    /** Fails writes of one object only, such as the marker, while the probe still passes. */
    public function failWrite(string $key, string $code, int $status): self
    {
        $this->writeFailures[$key] = [$code, $status];

        return $this;
    }

    private function answer(CommandInterface $command, RequestInterface $request): PromiseInterface
    {
        $name = $command->getName();
        $this->operations[] = $name;
        $key = (string) ($command['Key'] ?? '');

        if (isset($this->failures[$name])) {
            [$code, $status, $errno] = $this->failures[$name] + [2 => 7];

            return Create::rejectionFor($status === null
                ? $this->unanswered($command, $request, $errno)
                : $this->error($command, $code, $status));
        }

        if ($name === 'PutObject' && isset($this->writeFailures[$key])) {
            return Create::rejectionFor($this->error($command, ...$this->writeFailures[$key]));
        }

        if (! $request->hasHeader('Authorization') && ! ($this->public && in_array($name, ['GetObject', 'HeadObject'], true))) {
            return Create::rejectionFor($this->error($command, 'AccessDenied', 403));
        }

        return match ($name) {
            'PutObject' => $this->put($key, $command['Body']),
            'GetObject', 'HeadObject' => isset($this->objects[$key])
                ? Create::promiseFor(new Result([
                    'Body' => Utils::streamFor($name === 'GetObject' ? $this->objects[$key] : ''),
                    'ContentLength' => strlen($this->objects[$key]),
                    'LastModified' => $this->lastModified($key),
                    'ETag' => $this->etag($key),
                ]))
                : Create::rejectionFor($this->error($command, $name === 'GetObject' ? 'NoSuchKey' : null, 404)),
            'ListObjectsV2' => Create::promiseFor($this->listing((string) ($command['Prefix'] ?? ''), $command['Delimiter'] ?? null)),
            'DeleteObject' => $this->delete($key),
            'DeleteObjects' => $this->deleteMany($command['Delete']['Objects'] ?? []),
            default => Create::rejectionFor($this->error($command, 'NotImplemented', 501)),
        };
    }

    private function put(string $key, mixed $body): PromiseInterface
    {
        $this->objects[$key] = is_string($body) ? $body : (string) $body;
        $this->modified[$key] = time();

        return Create::promiseFor(new Result(['ETag' => $this->etag($key)]));
    }

    /** @param  list<array{Key: string}>  $objects */
    private function deleteMany(array $objects): PromiseInterface
    {
        $deleted = [];
        foreach ($objects as $object) {
            unset($this->objects[$object['Key']], $this->modified[$object['Key']]);
            $deleted[] = ['Key' => $object['Key']];
        }

        return Create::promiseFor(new Result(['Deleted' => $deleted, 'Errors' => []]));
    }

    private function etag(string $key): string
    {
        return '"'.md5($this->objects[$key]).'"';
    }

    private function lastModified(string $key): DateTimeResult
    {
        return new DateTimeResult('@'.($this->modified[$key] ?? time()));
    }

    private function delete(string $key): PromiseInterface
    {
        unset($this->objects[$key], $this->modified[$key]);

        return Create::promiseFor(new Result([]));
    }

    private function listing(string $prefix, ?string $delimiter): Result
    {
        $contents = [];
        $folders = [];
        ksort($this->objects);

        foreach ($this->objects as $key => $bytes) {
            if (! str_starts_with($key, $prefix)) {
                continue;
            }

            $rest = substr($key, strlen($prefix));
            if ($delimiter !== null && ($at = strpos($rest, $delimiter)) !== false) {
                $folders[$prefix.substr($rest, 0, $at + 1)] = true;

                continue;
            }

            $contents[] = ['Key' => $key, 'Size' => strlen($bytes), 'LastModified' => $this->lastModified($key), 'ETag' => $this->etag($key)];
        }

        return new Result([
            'Contents' => $contents,
            'CommonPrefixes' => array_map(fn (string $folder) => ['Prefix' => $folder], array_keys($folders)),
            'IsTruncated' => false,
            'KeyCount' => count($contents) + count($folders),
        ]);
    }

    private function error(CommandInterface $command, ?string $code, int $status): S3Exception
    {
        return new S3Exception("Fake bucket error {$code}", $command, [
            'code' => $code,
            'response' => new Response($status),
        ]);
    }

    private function unanswered(CommandInterface $command, RequestInterface $request, int $errno): S3Exception
    {
        $cause = $errno === 7
            ? new ConnectException("cURL error {$errno}", $request, null, ['errno' => $errno])
            : new RequestException("cURL error {$errno}", $request, null, null, ['errno' => $errno]);

        return new S3Exception('Fake bucket did not answer', $command, ['connection_error' => $errno === 7], $cause);
    }
}
