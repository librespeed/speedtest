<?php

// Run with: php tests/php/get-ip-proxy.php
// Each request gets a separate PHP process, as it would under a web server.
$backend = dirname(__DIR__, 2) . '/backend';
$cases = [
    ['unset', null, ['REMOTE_ADDR' => '10.0.0.1'], false, '10.0.0.1'],
    ['empty', '', ['REMOTE_ADDR' => '10.0.0.1'], false, '10.0.0.1'],
    ['proxy fallback', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.1'], false, ''],
    ['proxy ISP request', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.1'], true, ''],
    ['direct LAN client', '10.0.0.1', ['REMOTE_ADDR' => '192.168.1.2'], false, '192.168.1.2'],
    ['direct LAN ISP request', '10.0.0.1', ['REMOTE_ADDR' => '192.168.1.2'], true, '192.168.1.2 - private IPv4 access'],
    ['public client', '10.0.0.1', ['REMOTE_ADDR' => '203.0.113.2'], false, '203.0.113.2'],
    ['forwarded client', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.2'], false, '203.0.113.2'],
    ['forwarded proxy', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_FOR' => '10.0.0.1, 10.0.0.2'], false, ''],
    ['real IP proxy', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_REAL_IP' => '10.0.0.1'], false, ''],
    ['mapped IPv4 proxy', '10.0.0.1', ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_REAL_IP' => '::ffff:10.0.0.1'], false, ''],
    ['equivalent IPv6 proxy', 'fd00::1', ['REMOTE_ADDR' => 'FD00:0:0:0:0:0:0:1'], false, ''],
    ['other IPv6 client', 'fd00::1', ['REMOTE_ADDR' => 'fd00::2'], false, 'fd00::2'],
    ['Cloudflare IPv6 proxy', 'fd00::1', ['REMOTE_ADDR' => '10.0.0.2', 'HTTP_CF_CONNECTING_IPV6' => 'fd00::1'], false, ''],
    ['mapped private client', null, ['REMOTE_ADDR' => '::ffff:0a00:0001'], true, '10.0.0.1 - private IPv4 access'],
    ['canonical IPv6 localhost', null, ['REMOTE_ADDR' => '0:0:0:0:0:0:0:1'], true, '::1 - localhost IPv6 access'],
    ['canonical ULA', null, ['REMOTE_ADDR' => 'fd00:0:0:0:0:0:0:0'], true, 'fd00:: - ULA IPv6 access'],
    ['invalid configuration', 'true', ['REMOTE_ADDR' => '10.0.0.1'], false, '10.0.0.1'],
    ['invalid address list', '10.0.0.1,10.0.0.2', ['REMOTE_ADDR' => '10.0.0.1'], false, '10.0.0.1'],
];
$runner = <<<'PHP'
$case = json_decode($argv[1], true);
putenv($case[1] === null ? 'HIDE_PROXY_IP' : 'HIDE_PROXY_IP=' . $case[1]);
$_SERVER = $case[2];
$_GET = $case[3] ? ['isp' => 'true', 'distance' => 'km'] : [];
require 'getIP.php';
PHP;
$failed = 0;
foreach ($cases as $case) {
    $process = proc_open([PHP_BINARY, '-r', $runner, json_encode($case)], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, $backend);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start PHP for ' . $case[0]);
    }
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $expected = ['processedString' => $case[4], 'rawIspInfo' => ''];
    if ($status !== 0 || json_decode($body, true) !== $expected) {
        fwrite(STDERR, 'FAIL ' . $case[0] . ': ' . $body . $error . PHP_EOL);
        ++$failed;
    }
}
printf("%d passed, %d failed\n", count($cases) - $failed, $failed);
exit($failed === 0 ? 0 : 1);
