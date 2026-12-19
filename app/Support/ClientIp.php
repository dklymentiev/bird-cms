<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Whose request is this, really.
 *
 * Forwarding headers (CF-Connecting-IP, X-Real-IP) are honoured ONLY when the
 * TCP peer is a configured trusted proxy. Behind nginx or Cloudflare that peer
 * is the proxy and the header is the truth; reached directly, the header is
 * whatever the caller typed.
 *
 * This lives in Support rather than in Admin\Auth, where the logic started,
 * because anything that rate-limits has the same problem and a limiter keyed
 * on a spoofable header is decoration. App\Admin\Auth delegates here so the
 * admin lockout and the public endpoints cannot drift apart on the question
 * of who the client is.
 *
 * Configure with TRUSTED_PROXIES (comma-separated IPs and CIDRs, v4 and v6).
 * Default: loopback only, which is fail-secure -- an unconfigured site sees
 * the proxy's own address and rate-limits the whole site as one bucket,
 * rather than believing a header and rate-limiting nobody.
 */
final class ClientIp
{
    /**
     * The client address to attribute this request to.
     */
    public static function resolve(): string
    {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        if (self::isTrustedProxy($remoteAddr)) {
            foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP'] as $header) {
                if (empty($_SERVER[$header])) {
                    continue;
                }
                $ip = filter_var($_SERVER[$header], FILTER_VALIDATE_IP);
                if ($ip !== false) {
                    return $ip;
                }
            }
        }

        return $remoteAddr;
    }

    /**
     * The address with its host part zeroed, for anything that is stored: the
     * rough origin is enough there, the exact address identifies a person.
     * IPv4 keeps /24, IPv6 /48. Null when the input is not an address.
     */
    public static function shorten(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $bytes = inet_pton($ip);
        $keep = strlen($bytes) === 4 ? 3 : 6;

        return inet_ntop(str_pad(substr($bytes, 0, $keep), strlen($bytes), "\0"));
    }

    /**
     * A non-empty key for the rate limiter, never the empty string: an empty
     * client key collapses every caller into one bucket, which reads as an
     * aggressive limit rather than as the misconfiguration it is.
     */
    public static function limiterKey(): string
    {
        $ip = self::resolve();
        return $ip !== '' ? $ip : 'unknown';
    }

    /**
     * Whether the given address is a reverse proxy whose forwarding headers
     * we are willing to believe. Default = loopback only.
     */
    public static function isTrustedProxy(string $remoteAddr): bool
    {
        foreach (self::trustedProxies() as $entry) {
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '/')) {
                if (str_contains($entry, ':')) {
                    if (self::inCidr6($remoteAddr, $entry)) {
                        return true;
                    }
                } elseif (self::inCidr($remoteAddr, $entry)) {
                    return true;
                }
            } elseif ($remoteAddr === $entry) {
                return true;
            }
        }
        return false;
    }

    /**
     * Trusted proxy list from the environment. Falls back to loopback only.
     *
     * @return list<string>
     */
    public static function trustedProxies(): array
    {
        $raw = $_ENV['TRUSTED_PROXIES'] ?? getenv('TRUSTED_PROXIES');
        if ($raw === false || $raw === '') {
            return ['127.0.0.1', '::1'];
        }
        return array_map('trim', explode(',', (string) $raw));
    }

    /**
     * IPv4 CIDR membership.
     */
    public static function inCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, '32');
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        if ($ipLong === false || $subnetLong === false) {
            return false;
        }
        $mask = -1 << (32 - (int) $bits);
        return ($ipLong & $mask) === ($subnetLong & $mask);
    }

    /**
     * IPv6 CIDR membership (binary compare on inet_pton output).
     */
    public static function inCidr6(string $ip, string $cidr): bool
    {
        [$subnet, $bitsStr] = array_pad(explode('/', $cidr, 2), 2, '128');
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $bits = (int) $bitsStr;
        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if ($bytes > 0 && strncmp($ipBin, $subnetBin, $bytes) !== 0) {
            return false;
        }
        if ($remainder === 0) {
            return true;
        }
        $mask = chr(0xFF << (8 - $remainder) & 0xFF);
        return (($ipBin[$bytes] ?? "\0") & $mask) === (($subnetBin[$bytes] ?? "\0") & $mask);
    }
}
