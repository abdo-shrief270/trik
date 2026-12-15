<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * SSRF protection for URLs sellers give Trik (store addresses, webhook endpoints).
 *
 *  - https only, no user:password@, port 443 (or `trik.outbound.ports`), a DNS name (no IP literals, no
 *    localhost / .local / .internal names);
 *  - every address the name resolves to must be public: private, loopback, link-local (cloud metadata at
 *    169.254.169.254 included), CGNAT, documentation, multicast, reserved, IPv4-mapped and NAT64 forms of those,
 *    unique-local and other non-global IPv6 ranges are refused;
 *  - send() pins the connection to the checked address (CURLOPT_RESOLVE), so a second DNS answer can't swap in an
 *    internal one (rebinding), and never lets the client follow a redirect: each hop is checked again, or not taken.
 */
final class SafeUrl
{
    /** @var list<string> CIDR ranges refused on top of PHP's private / reserved / non-global ranges */
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '100.100.100.200/32', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/96', '::1/128', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    private readonly HostResolver $resolver;

    public function __construct(?HostResolver $resolver = null)
    {
        $this->resolver = $resolver ?? new DnsHostResolver;
    }

    /** @throws UnsafeUrl */
    public function check(string $url): SafeTarget
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || strlen($url) > 2048) {
            throw new UnsafeUrl('invalid', 'Not a valid address.');
        }
        if (strtolower($parts['scheme']) !== 'https') {
            throw new UnsafeUrl('scheme', 'Only https addresses are allowed.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrl('credentials', 'Addresses with a user name or password are not allowed.');
        }
        $port = (int) ($parts['port'] ?? 443);
        if (! in_array($port, array_map('intval', (array) config('trik.outbound.ports', [443])), true)) {
            throw new UnsafeUrl('port', 'Only the standard https port is allowed.');
        }

        $host = rtrim(strtolower($parts['host']), '.');
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || ! str_contains($host, '.')
            || preg_match('/(^|\.)(localhost|local|internal|intranet|lan|home|corp|localdomain)$/', $host) === 1
            || preg_match('/^[a-z0-9.-]+$/', $host) !== 1 || str_contains($host, '..')
            // shorthand, octal and hex IPv4 forms (127.1, 0177.0.0.1, 0x7f.0.0.1): the resolver would read them as addresses
            || preg_match('/(^|\.)(\d+|0x[0-9a-f]*)$/', $host) === 1) {
            throw new UnsafeUrl('host', 'Use the site\'s public name, not an IP address or an internal name.');
        }

        $ips = $this->resolver->resolve($host);
        if ($ips === []) {
            throw new UnsafeUrl('unresolvable', 'That address does not exist (no DNS record).');
        }
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                throw new UnsafeUrl('private-address', 'That address points to a private network.');
            }
        }

        return new SafeTarget($url, $host, $port, $ips[0]);
    }

    /**
     * Sends a request to a checked address, pinned to it, without letting the client follow redirects. Up to
     * $maxRedirects redirects are followed by hand (GET and HEAD only), each new location checked again; a 3xx
     * beyond that comes back as it is (the caller treats it as a failure).
     *
     * @param  array<string, mixed>  $options  Guzzle request options (json, body, query)
     *
     * @throws UnsafeUrl
     * @throws ConnectionException the host did not answer in time
     */
    public function send(PendingRequest $http, string $method, string $url, array $options = [], int $maxRedirects = 0): Response
    {
        for ($hop = 0; ; $hop++) {
            $target = $this->check($url);
            $response = (clone $http)
                ->withOptions(['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => [$target->resolveEntry()]]])
                ->send($method, $url, $options);

            $location = $response->header('Location');
            if (! $response->redirect() || $location === '' || $hop >= $maxRedirects || ! in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
                return $response;
            }
            $url = self::absolute($url, $location);
        }
    }

    public static function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        // IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::a.b.c.d): judge the IPv4 address inside
        if (strlen($packed) === 16 && (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff") || str_starts_with($packed, "\x00\x64\xff\x9b".str_repeat("\0", 8)))) {
            return self::isPublic((string) inet_ntop(substr($packed, 12)));
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        foreach (self::BLOCKED as $cidr) {
            if (self::inRange($packed, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function inRange(string $packed, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $netPacked = (string) inet_pton($net);
        if (strlen($netPacked) !== strlen($packed)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($packed, 0, $bytes) !== substr($netPacked, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($netPacked[$bytes]) & $mask);
    }

    private static function absolute(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }
        $p = parse_url($base) ?: [];
        $origin = ($p['scheme'] ?? 'https').'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($p['scheme'] ?? 'https').':'.$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/') ?? '/';

        return $origin.$dir.$location;
    }
}
