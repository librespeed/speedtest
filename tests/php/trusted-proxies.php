<?php

// Run with: php tests/php/trusted-proxies.php
require dirname(__DIR__, 2) . '/backend/getIP_util.php';

$cases = [
    ['unset trust ignores public peer headers', null, ['REMOTE_ADDR' => '203.0.113.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1'], '203.0.113.1'],
    ['unset trust ignores private peer headers', null, ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1'], '10.0.0.1'],
    ['unmatched peer ignores all headers', '10.0.0.0/8', ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_CF_CONNECTING_IPV6' => '2001:db8::1', 'HTTP_CLIENT_IP' => '198.51.100.1', 'HTTP_X_REAL_IP' => '198.51.100.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.3'], '192.0.2.1'],
    ['unmatched peer ignores client IP', '10.0.0.0/8', ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_CLIENT_IP' => '198.51.100.1'], '192.0.2.1'],
    ['unmatched peer ignores real IP', '10.0.0.0/8', ['REMOTE_ADDR' => '192.0.2.1', 'HTTP_X_REAL_IP' => '198.51.100.1'], '192.0.2.1'],
    ['chain selects rightmost untrusted', '10.0.0.0/8,172.16.0.0/12', ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.10, 203.0.113.20, 172.18.0.5, 10.9.0.4'], '203.0.113.20'],
    ['all trusted hops fall back to peer', '10.0.0.0/8', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.0.0.2, 10.0.0.3'], '10.0.0.1'],
    ['malformed hop stops traversal', '10.0.0.0/8', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1, invalid, 10.0.0.2'], '10.0.0.1'],
    ['empty hop stops traversal', '10.0.0.0/8', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1,'], '10.0.0.1'],
    ['untrusted hop stops before malformed prefix', '10.0.0.0/8', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'invalid, 198.51.100.1, 10.0.0.2'], '198.51.100.1'],
    ['exact IPv6 peer', '2001:db8::ABCD', ['REMOTE_ADDR' => '2001:DB8:0:0:0:0:0:abcd', 'HTTP_X_FORWARDED_FOR' => '2001:db8::1234'], '2001:db8::1234'],
    ['IPv6 CIDR peer', '2001:db8:abcd::/48', ['REMOTE_ADDR' => '2001:db8:abcd::1', 'HTTP_X_FORWARDED_FOR' => '2001:db8:1::1, 2001:db8:abcd::2'], '2001:db8:1::1'],
    ['IPv6 non-octet prefix rejects', '2001:db8::/33', ['REMOTE_ADDR' => '2001:db8:8000::1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.2'], '2001:db8:8000::1'],
    ['mapped peer matches IPv4 network', '10.0.0.0/8', ['REMOTE_ADDR' => '::FFFF:10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '::ffff:198.51.100.2, ::ffff:a00:4'], '198.51.100.2'],
    ['IPv4 peer matches mapped network', '0:0:0:0:0:ffff:a00:0/104', ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.2'], '198.51.100.2'],
    ['mapped exact address', '::ffff:10.1.2.3', ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_REAL_IP' => '::ffff:c633:6402'], '198.51.100.2'],
    ['mapped prefix below 96 rejected', '::ffff:10.0.0.0/95', ['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_FOR' => '198.51.100.2'], '10.1.2.3'],
    ['invalid prefix rejected', '10.0.0.0/33', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.2'], '10.0.0.1'],
    ['invalid network rejected', '10.0.0.1/8/1', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.2'], '10.0.0.1'],
    ['IPv4 default route', '0.0.0.0/0', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.2'], '198.51.100.2'],
    ['non-octet prefix matches', '10.0.0.0/9', ['REMOTE_ADDR' => '10.127.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.2'], '198.51.100.2'],
    ['non-octet prefix rejects', '10.0.0.0/9', ['REMOTE_ADDR' => '10.128.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.2'], '10.128.0.1'],
    ['alternate header precedence', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_CF_CONNECTING_IPV6' => '2001:db8::2', 'HTTP_CLIENT_IP' => '198.51.100.1', 'HTTP_X_REAL_IP' => '198.51.100.2', 'HTTP_X_FORWARDED_FOR' => '198.51.100.3'], '2001:db8::2'],
    ['invalid alternate header falls through', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_CF_CONNECTING_IPV6' => '198.51.100.1', 'HTTP_CLIENT_IP' => 'invalid', 'HTTP_X_REAL_IP' => '198.51.100.2'], '198.51.100.2'],
    ['multi-value alternate headers fall through', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_CF_CONNECTING_IPV6' => '2001:db8::1, 2001:db8::2', 'HTTP_CLIENT_IP' => '198.51.100.1, 198.51.100.2', 'HTTP_X_REAL_IP' => '198.51.100.3, 198.51.100.4', 'HTTP_X_FORWARDED_FOR' => '203.0.113.1'], '203.0.113.1'],
    ['multi-value alternate header falls back to peer', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.1, 198.51.100.2'], '10.0.0.1'],
    ['invalid peer does not trust header', '0.0.0.0/0', ['REMOTE_ADDR' => 'invalid', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1'], 'invalid'],
];

$failed = 0;
foreach ($cases as $case) {
    list($name, $networks, $server, $expected) = $case;
    putenv($networks === null ? 'TRUSTED_PROXIES' : 'TRUSTED_PROXIES=' . $networks);
    putenv('TRUSTED_PROXY_IPS');
    unset($_ENV['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXY_IPS']);
    $_SERVER = $server;
    $actual = getClientIp();
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL $name: expected $expected, got $actual\n");
        ++$failed;
    }
}
putenv('TRUSTED_PROXIES');
putenv('TRUSTED_PROXY_IPS=10.0.0.1');
$_SERVER = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_REAL_IP' => '198.51.100.2'];
if (getClientIp() !== '198.51.100.2') {
    fwrite(STDERR, "FAIL TRUSTED_PROXY_IPS alias\n");
    ++$failed;
}
putenv('TRUSTED_PROXIES=192.0.2.1');
if (getClientIp() !== '10.0.0.1') {
    fwrite(STDERR, "FAIL primary setting takes precedence over alias\n");
    ++$failed;
}
putenv('TRUSTED_PROXIES');
putenv('TRUSTED_PROXY_IPS');
$_ENV['TRUSTED_PROXIES'] = '10.0.0.1';
if (getClientIp() !== '198.51.100.2') {
    fwrite(STDERR, "FAIL PHP environment fallback\n");
    ++$failed;
}
$_ENV['TRUSTED_PROXIES'] = '';
$_ENV['TRUSTED_PROXY_IPS'] = '10.0.0.1';
if (getClientIp() !== '198.51.100.2') {
    fwrite(STDERR, "FAIL PHP environment alias fallback\n");
    ++$failed;
}
unset($_ENV['TRUSTED_PROXIES'], $_ENV['TRUSTED_PROXY_IPS']);
define('TRUSTED_PROXIES', '10.0.0.1');
if (getClientIp() !== '10.0.0.1') {
    fwrite(STDERR, "FAIL PHP constant must not configure proxy trust\n");
    ++$failed;
}
printf("%d passed, %d failed\n", count($cases) + 5 - $failed, $failed);
exit($failed === 0 ? 0 : 1);
