<?php

namespace App\Media;

use Aws\CommandInterface;
use Closure;
use GuzzleHttp\Promise\RejectedPromise;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

/**
 * Which bucket addresses an administrator may type in Settings, and the
 * addresses KomaEngine connects to for them.
 *
 * An endpoint typed in Settings makes this server send requests where an
 * administrator says, so it is held to two checks. When it is saved, its
 * host may not be localhost or an IP address outside the public internet
 * (refusal()). Before each check connects (pin()), the host the S3 client
 * will contact is looked up once, refused if any address is loopback,
 * link-local (cloud metadata included), unspecified, multicast, or
 * reserved, and pinned so the connection uses exactly the addresses that
 * were checked. A host name may point at a private network address, such as
 * a MinIO server on the same network.
 *
 * Endpoints from the server environment are the server owner's choice and
 * are not held to either check.
 */
class BucketAddress
{
    /** Ranges no bucket check connects to, whether typed or looked up. */
    private const NEVER = [
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '240.0.0.0/4',
        // Alibaba Cloud's metadata address sits in the shared range.
        '100.100.100.200/32',
        '::/128', '::1/128', 'fe80::/10', 'fec0::/10', 'ff00::/8',
        // Amazon EC2's IPv6 metadata address sits in the unique local range.
        'fd00:ec2::254/128',
    ];

    /** Ranges an endpoint may not name as an IP address. */
    private const NOT_TYPED = [
        '10.0.0.0/8', '100.64.0.0/10', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', 'fc00::/7',
    ];

    /** @var Closure(string): list<string> */
    private readonly Closure $resolver;

    /** @param  (Closure(string): list<string>)|null  $resolver  host name => its IPv4 and IPv6 addresses */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::lookUp(...);
    }

    /**
     * Why an endpoint typed in Settings cannot be saved, or null. Checks the
     * text only; nothing is looked up.
     */
    public static function refusal(string $endpoint, bool $allowHttp): ?string
    {
        $parts = parse_url($endpoint);
        if (! is_array($parts)) {
            return 'must be an https:// address such as https://s3.example.com';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return 'must be an https:// address such as https://s3.example.com';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
            return 'must be only the provider\'s address, with no user name, password, path, query, or fragment';
        }
        if ($scheme === 'http' && ! $allowHttp) {
            return 'must start with https://. The server environment allows http:// only for a test server (MEDIA_S3_ALLOW_HTTP=true)';
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));
        $literal = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            return self::internal($literal) ? 'must not be a private, loopback, link-local, or reserved IP address' : null;
        }

        // Host names only: letters, digits, hyphens, and dots, as punycode.
        if (strlen($host) > 253 || preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\z/', $host) !== 1) {
            return 'must have a valid host name';
        }

        // A last label of digits or hex is an IP address in another form,
        // such as 2130706433 or 0x7f.1, which resolvers read as loopback.
        $last = substr($host, (int) strrpos('.'.$host, '.'));
        if (preg_match('/\A(\d+|0x[0-9a-f]*)\z/', $last) === 1) {
            return 'must be a host name or an IP address in the usual dotted form';
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return 'must not be localhost';
        }

        return null;
    }

    /**
     * Bucket disk settings for one check, pinned to addresses that passed.
     * Returns the settings unchanged when there is nothing to look up: an
     * empty endpoint (Amazon S3) or a test handler.
     *
     * @param  array<string, mixed>  $config  bucket disk settings from MediaStorage::diskConfig()
     * @return array<string, mixed>
     *
     * @throws BucketAddressRefused with code address_refused or unreachable
     */
    public function pin(array $config): array
    {
        if (! is_string($config['endpoint'] ?? null) || $config['endpoint'] === '' || isset($config['handler'])) {
            return $config;
        }

        $uri = self::requestUri($config);
        $host = strtolower(trim($uri->getHost(), '[]'));
        $port = $uri->getPort() ?? (strtolower($uri->getScheme()) === 'http' ? 80 : 443);

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (self::never($host)) {
                throw new BucketAddressRefused('address_refused');
            }

            return $config;
        }

        $addresses = array_values(array_unique(array_filter(($this->resolver)($host),
            fn ($address) => is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false)));
        if ($addresses === []) {
            throw new BucketAddressRefused('unreachable');
        }
        foreach ($addresses as $address) {
            if (self::never($address)) {
                throw new BucketAddressRefused('address_refused');
            }
        }

        $entry = $host.':'.$port.':'.implode(',', array_map(
            fn (string $address) => str_contains($address, ':') ? '['.$address.']' : $address, $addresses));
        $config['http'] = (array) ($config['http'] ?? []);
        $config['http']['curl'] = [CURLOPT_RESOLVE => [$entry]] + (array) ($config['http']['curl'] ?? []);

        return $config;
    }

    /** Whether an IP address is one no bucket check connects to. */
    public static function never(string $address): bool
    {
        return self::inRanges($address, self::NEVER);
    }

    /** Whether an IP address may not be typed as an endpoint. */
    public static function internal(string $address): bool
    {
        return self::inRanges($address, [...self::NEVER, ...self::NOT_TYPED])
            || filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false;
    }

    /**
     * The address the S3 client sends a request on this bucket to, from a
     * dry run that sends nothing: the endpoint itself (path style), or the
     * bucket's name in front of it.
     *
     * @param  array<string, mixed>  $config
     */
    private static function requestUri(array $config): UriInterface
    {
        $seen = null;
        $handler = function (CommandInterface $command, RequestInterface $request) use (&$seen) {
            $seen = $request->getUri();

            return new RejectedPromise(new RuntimeException('Dry run.'));
        };

        try {
            $disk = Storage::build(['handler' => $handler, 'retries' => 0] + $config);
            if ($disk instanceof AwsS3V3Adapter) {
                $disk->getClient()->headObject(['Bucket' => (string) ($config['bucket'] ?? ''), 'Key' => '.koma/site.json']);
            }
        } catch (Throwable) {
            // The dry run always ends here; only the address matters.
        }

        if (! $seen instanceof UriInterface) {
            throw new BucketAddressRefused('unreachable');
        }

        return $seen;
    }

    /** @param  list<string>  $ranges */
    private static function inRanges(string $address, array $ranges): bool
    {
        $bytes = @inet_pton($address);
        if ($bytes === false) {
            return true;
        }

        // An IPv6 address that carries an IPv4 one (mapped, compatible,
        // NAT64, or 6to4) is judged as that IPv4 address too.
        if (strlen($bytes) === 16 && ($embedded = self::embeddedIpv4($bytes)) !== null
            && self::inRanges(inet_ntop($embedded), $ranges)) {
            return true;
        }

        foreach ($ranges as $range) {
            [$network, $bits] = explode('/', $range);
            $prefix = inet_pton($network);
            if (strlen($prefix) !== strlen($bytes)) {
                continue;
            }

            $whole = intdiv((int) $bits, 8);
            $rest = (int) $bits % 8;
            if (strncmp($bytes, $prefix, $whole) !== 0) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }

            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bytes[$whole]) & $mask) === (ord($prefix[$whole]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    private static function embeddedIpv4(string $bytes): ?string
    {
        $mapped = str_repeat("\0", 10)."\xFF\xFF";
        if (str_starts_with($bytes, $mapped) || str_starts_with($bytes, str_repeat("\0", 12))
            || str_starts_with($bytes, "\x00\x64\xFF\x9B".str_repeat("\0", 8))) {
            return substr($bytes, 12, 4);
        }

        return str_starts_with($bytes, "\x20\x02") ? substr($bytes, 2, 4) : null;
    }

    /** @return list<string> */
    private static function lookUp(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        $records = @dns_get_record($host, DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }
}
