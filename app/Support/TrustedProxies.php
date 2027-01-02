<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The proxies and CDNs in front of this site that the operator named in
 * TRUSTED_PROXIES (docs/install/reverse-proxy.md). Laravel's TrustProxies
 * middleware reads them from config/trustedproxy.php on every request.
 *
 * With nobody named, no forwarded header counts, whoever sends it.
 */
final class TrustedProxies
{
    /**
     * What a named proxy is believed about: the visitor's address, and
     * whether the visitor came over HTTPS. Never the host name or the folder:
     * many proxies pass those two headers on just as the visitor sent them,
     * and a visitor could then put another site's address into our links.
     */
    public const HEADERS = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;

    /**
     * Addresses and CIDR ranges, with commas or spaces between them. Anything
     * else is refused and the rest still counts. `*` and a range of every
     * address are refused too: each visitor could make up an address then.
     *
     * @return array{proxies: list<string>|null, refused: list<string>} null proxies when nothing is set
     */
    public static function parse(mixed $value): array
    {
        $entries = preg_split('/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $named = $refused = [];

        foreach ($entries as $entry) {
            $proxy = self::normalize($entry);
            $proxy === null ? $refused[] = $entry : $named[] = $proxy;
        }

        return [
            'proxies' => $entries === [] ? null : array_values(array_unique($named)),
            'refused' => array_values(array_unique($refused)),
        ];
    }

    /** What to tell the operator about entries that are not used, or null. */
    public static function problem(): ?string
    {
        $refused = (array) config('trustedproxy.refused');

        if ($refused === []) {
            return null;
        }

        return 'TRUSTED_PROXIES: '.implode(', ', array_map(fn ($entry) => '"'.$entry.'"', $refused))
            .(count($refused) === 1 ? ' is' : ' are').' not used. Write the addresses of your own proxies, such as 203.0.113.7,'
            .' or ranges, such as 10.0.0.0/8, with commas between them. Names and values that mean every address are refused.';
    }

    /**
     * How this request reached the site, for System health.
     *
     * @return array{visitor: string, sender: string, state: 'direct'|'named'|'silent'|'unnamed'}
     */
    public static function seen(Request $request): array
    {
        $sender = (string) $request->server('REMOTE_ADDR');
        $forwarded = array_map(trim(...), explode(',', implode(',', $request->headers->all('X-Forwarded-For'))));
        $passedOn = $forwarded !== [''];

        return [
            'visitor' => (string) $request->ip(),
            'sender' => $sender,
            'state' => match (true) {
                $request->isFromTrustedProxy() => $passedOn ? 'named' : 'silent',
                // A web server that already put the visitor's address in place
                // (mod_remoteip, real_ip) leaves that same address in the header.
                $passedOn && ! in_array($sender, $forwarded, true) => 'unnamed',
                default => 'direct',
            },
        ];
    }

    private static function normalize(string $entry): ?string
    {
        [$address, $bits] = explode('/', $entry, 2) + [1 => null];

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if ($bits === null) {
            return $address;
        }

        $most = str_contains($address, ':') ? 128 : 32;

        return preg_match('/\A\d{1,3}\z/', $bits) === 1 && (int) $bits >= 1 && (int) $bits <= $most
            ? $address.'/'.(int) $bits
            : null;
    }
}
