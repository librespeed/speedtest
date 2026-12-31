<?php

// Run with: php tests/php/ip-normalization.php
require dirname(dirname(__DIR__)) . '/backend/getIP_util.php';

$cases = [
    ['IPv4', ' 192.0.2.1 ', 0, '192.0.2.1'],
    ['forwarded chain', ' 192.0.2.1, 198.51.100.1 ', 0, '192.0.2.1'],
    ['empty first address', ', 192.0.2.1', 0, false],
    ['invalid first address', 'invalid, 192.0.2.1', 0, false],
    ['IPv6 canonicalization', '2001:0DB8:0:0:0:0:0:1', 0, '2001:db8::1'],
    ['mapped dotted IPv4', '::ffff:192.0.2.1', 0, '192.0.2.1'],
    ['mapped hexadecimal IPv4', '0:0:0:0:0:FFFF:C000:0201', 0, '192.0.2.1'],
    ['IPv6 flag accepts mapped IPv6', '::FFFF:C000:0201', FILTER_FLAG_IPV6, '192.0.2.1'],
    ['IPv6 flag rejects IPv4', '192.0.2.1', FILTER_FLAG_IPV6, false],
    ['IPv4 flag rejects mapped IPv6', '::ffff:192.0.2.1', FILTER_FLAG_IPV4, false],
];
$failed = 0;
foreach ($cases as $case) {
    list($name, $value, $flags, $expected) = $case;
    $actual = normalizeCandidateIp($value, $flags);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL $name: " . var_export($actual, true) . PHP_EOL);
        ++$failed;
    }
}

$clientCases = [
    ['mapped header', ['HTTP_X_REAL_IP' => '::ffff:c000:201', 'REMOTE_ADDR' => '198.51.100.1'], '192.0.2.1'],
    ['mapped remote', ['REMOTE_ADDR' => '::FFFF:C000:0201'], '192.0.2.1'],
    ['IPv6 header fallback', ['HTTP_CF_CONNECTING_IPV6' => '192.0.2.1', 'REMOTE_ADDR' => '2001:0DB8::1'], '2001:db8::1'],
    ['invalid remote fallback', ['REMOTE_ADDR' => 'invalid'], 'invalid'],
];
putenv('TRUSTED_PROXIES=198.51.100.1');
foreach ($clientCases as $case) {
    list($name, $server, $expected) = $case;
    $_SERVER = $server;
    $actual = getClientIp();
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL $name: " . var_export($actual, true) . PHP_EOL);
        ++$failed;
    }
}
printf("%d passed, %d failed\n", count($cases) + count($clientCases) - $failed, $failed);
exit($failed === 0 ? 0 : 1);
