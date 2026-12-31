<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/lib/safe-fetch.php';

$ipCases = [
    'public IPv4' => ['1.1.1.1', true],
    'public IPv6' => ['2606:4700:4700::1111', true],
    'public Google IPv6' => ['2001:4860:4860::8888', true],
    'loopback IPv4' => ['127.0.0.1', false],
    'private IPv4' => ['10.0.0.1', false],
    'link-local IPv4' => ['169.254.1.1', false],
    'documentation IPv4' => ['192.0.2.1', false],
    'carrier-grade NAT' => ['100.64.0.1', false],
    'carrier-grade NAT upper boundary' => ['100.127.255.255', false],
    'multicast IPv4' => ['224.0.0.1', false],
    'reserved high IPv4' => ['240.0.0.1', false],
    'loopback IPv6' => ['::1', false],
    'unique-local IPv6' => ['fd00::1', false],
    'link-local IPv6' => ['fe80::1', false],
    'documentation IPv6' => ['2001:db8::1', false],
    'IPv4-mapped IPv6' => ['::ffff:8.8.8.8', false],
];

$urlCases = [
    'HTTP is rejected' => ['http://example.com/', false],
    'URL credentials are rejected' => ['https://user:pass@example.com/', false],
    'URL fragments are rejected' => ['https://example.com/path#fragment', false],
    'non-standard port is rejected' => ['https://example.com:8443/', false],
    'localhost is rejected' => ['https://localhost/', false],
    'local domain is rejected' => ['https://printer.local/', false],
    'private IPv4 literal is rejected' => ['https://127.0.0.1/', false],
    'public IPv4 literal is rejected' => ['https://1.1.1.1/', false],
    'malformed hostname is rejected' => ['https://bad..example.com/', false],
    'empty URL is rejected' => ['', false],
];

$failed = 0;
foreach ($ipCases as $label => [$ip, $expected]) {
    $actual = bh_safe_fetch_ip_is_public($ip);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: expected " . ($expected ? 'public' : 'blocked') . "\n");
        $failed++;
    } else {
        echo "PASS {$label}\n";
    }
}
foreach ($urlCases as $label => [$url, $expected]) {
    $actual = bh_safe_fetch_url_is_allowed($url);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: unexpected URL validation result\n");
        $failed++;
    } else {
        echo "PASS {$label}\n";
    }
}

foreach ([0, -1, 5242881] as $invalidLimit) {
    if (bh_safe_https_fetch('https://example.com/', $invalidLimit) !== '') {
        fwrite(STDERR, "FAIL invalid response-size limit {$invalidLimit} was accepted\n");
        $failed++;
    } else {
        echo "PASS invalid response-size limit {$invalidLimit} rejected\n";
    }
}

exit($failed === 0 ? 0 : 1);
