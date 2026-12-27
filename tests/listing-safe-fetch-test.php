<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/lib/safe-fetch.php';

$cases = [
    'public IPv4' => ['1.1.1.1', true],
    'public IPv6' => ['2606:4700:4700::1111', true],
    'loopback IPv4' => ['127.0.0.1', false],
    'private IPv4' => ['10.0.0.1', false],
    'link-local IPv4' => ['169.254.1.1', false],
    'documentation IPv4' => ['192.0.2.1', false],
    'carrier-grade NAT' => ['100.64.0.1', false],
    'multicast IPv4' => ['224.0.0.1', false],
    'reserved high IPv4' => ['240.0.0.1', false],
    'loopback IPv6' => ['::1', false],
    'unique-local IPv6' => ['fd00::1', false],
    'link-local IPv6' => ['fe80::1', false],
    'documentation IPv6' => ['2001:db8::1', false],
];
$failed = 0;
foreach ($cases as $label => [$ip, $expected]) {
    $actual = bh_safe_fetch_ip_is_public($ip);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}\n");
        $failed++;
    } else {
        echo "PASS {$label}\n";
    }
}
exit($failed === 0 ? 0 : 1);
