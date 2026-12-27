<?php
declare(strict_types=1);

/**
 * Safe public HTTPS fetcher for untrusted search-result URLs.
 * Redirects are intentionally rejected: each destination must be discovered,
 * validated and pinned independently before it can be fetched.
 */

function bh_safe_fetch_ip_is_public(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return false;
    $packed = @inet_pton($ip);
    if ($packed === false) return false;

    // PHP's filter flags do not cover every IANA special-purpose allocation
    // (notably 192.0.2.0/24), so explicitly deny non-global-use networks.
    $blocked = str_contains($ip, ':') ? [
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b:1::/48',
        '100::/64', '2001::/23', '2001:db8::/32', '2002::/16',
        'fc00::/7', 'fe80::/10', 'ff00::/8',
    ] : [
        '0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24',
        '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24',
        '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];
    foreach ($blocked as $cidr) {
        [$network, $bits] = explode('/', $cidr, 2);
        $networkPacked = inet_pton($network);
        if ($networkPacked === false || strlen($networkPacked) !== strlen($packed)) continue;
        $bits = (int)$bits;
        $wholeBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;
        if (substr($packed, 0, $wholeBytes) !== substr($networkPacked, 0, $wholeBytes)) continue;
        if ($remainingBits === 0) return false;
        $mask = (0xff << (8 - $remainingBits)) & 0xff;
        if ((ord($packed[$wholeBytes]) & $mask) === (ord($networkPacked[$wholeBytes]) & $mask)) return false;
    }
    return true;
}

/** @return list<string> */
function bh_safe_fetch_public_ips(string $host): array
{
    $host = strtolower(rtrim($host, '.'));
    if ($host === '' || strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_IP)) return [];
    if (!preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host)
        || str_contains($host, '..')
        || in_array($host, ['localhost', 'localhost.localdomain'], true)
        || preg_match('/\.localhost$/', $host)
        || preg_match('/\.local$/', $host)
        || !function_exists('dns_get_record')) return [];

    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    if (!is_array($records) || $records === []) return [];
    $ips = [];
    foreach ($records as $record) {
        $ip = (string)($record['ip'] ?? $record['ipv6'] ?? '');
        if ($ip === '') continue;
        // Reject mixed public/private DNS answers rather than choosing the public one.
        if (!bh_safe_fetch_ip_is_public($ip)) return [];
        $ips[$ip] = true;
    }
    return array_keys($ips);
}

function bh_safe_fetch_url_is_allowed(string $url): bool
{
    $parts = parse_url(trim($url));
    if (!is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || (isset($parts['port']) && (int)$parts['port'] !== 443)) return false;
    return bh_safe_fetch_public_ips((string)$parts['host']) !== [];
}

/**
 * Fetch at most $maxBytes. Returns an empty string for rejected URLs, DNS
 * failures, redirects, HTTP errors, TLS failures, timeouts or oversized bodies.
 */
function bh_safe_https_fetch(string $url, int $maxBytes = 1048576): string
{
    if (!function_exists('curl_init') || $maxBytes < 1 || $maxBytes > 5242880) return '';
    $parts = parse_url(trim($url));
    if (!is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        || (isset($parts['port']) && (int)$parts['port'] !== 443)) return '';

    $host = strtolower(rtrim((string)$parts['host'], '.'));
    $ips = bh_safe_fetch_public_ips($host);
    if ($ips === []) return '';

    // Pin the validated address while retaining the hostname for TLS SNI/cert checks.
    $ip = $ips[0];
    $resolveIp = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
    $buffer = '';
    $tooLarge = false;
    $ch = curl_init(trim($url));
    if ($ch === false) return '';

    $options = [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_LOW_SPEED_LIMIT => 128,
        CURLOPT_LOW_SPEED_TIME => 8,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; BubbaHubListingResearch/1.0)',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
        CURLOPT_RESOLVE => [$host . ':443:' . $resolveIp],
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$buffer, &$tooLarge, $maxBytes): int {
            if (strlen($buffer) + strlen($chunk) > $maxBytes) {
                $tooLarge = true;
                return 0;
            }
            $buffer .= $chunk;
            return strlen($chunk);
        },
    ];
    if (defined('CURLOPT_IPRESOLVE')) {
        $options[CURLOPT_IPRESOLVE] = str_contains($ip, ':') ? CURL_IPRESOLVE_V6 : CURL_IPRESOLVE_V4;
    }

    try {
        if (!curl_setopt_array($ch, $options)) return '';
        $ok = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($ok !== true || $tooLarge || $status < 200 || $status >= 300) return '';
        return $buffer;
    } catch (Throwable $e) {
        return '';
    } finally {
        curl_close($ch);
    }
}
