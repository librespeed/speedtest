<?php

// Run with: php tests/php/get-ip-provider-transport.php
if (!extension_loaded('curl') || !extension_loaded('openssl')) {
    throw new RuntimeException('The transport test requires PHP cURL and OpenSSL');
}
$config = tempnam(sys_get_temp_dir(), 'librespeed-openssl-');
if ($config === false || file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[v3]\nsubjectAltName=DNS:localhost\n") === false) {
    throw new RuntimeException('Could not write OpenSSL configuration');
}
$options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3'];
$key = openssl_pkey_new(['private_key_bits' => 2048]);
$csr = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
$certificate = openssl_csr_sign($csr, null, $key, 1, $options);
unlink($config);
if (!$key || !$csr || !$certificate || !openssl_pkey_export($key, $privateKey) ||
    !openssl_x509_export($certificate, $publicCertificate)) {
    throw new RuntimeException('Could not generate test certificate');
}
$pem = tempnam(sys_get_temp_dir(), 'librespeed-tls-');
if ($pem === false || file_put_contents($pem, $publicCertificate . $privateKey) === false) {
    throw new RuntimeException('Could not write test certificate');
}

$serverCode = <<<'PHP'
$context = stream_context_create(['ssl' => ['local_cert' => $argv[1], 'verify_peer' => false]]);
$server = stream_socket_server('tls://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if (!$server) { fwrite(STDERR, $error); exit(1); }
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1) . "\n";
flush();
$client = @stream_socket_accept($server, 10);
if ($client) {
    while (($line = fgets($client)) !== false && trim($line) !== '') {}
    if ($argv[2] === 'slow') {
        fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n");
        for ($i = 0; $i < 20; ++$i) {
            if (@fwrite($client, 'x') === false) break;
            usleep(300000);
        }
    } elseif ($argv[2] === 'large') {
        fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n" . str_repeat('x', 65537));
    } elseif ($argv[2] === 'redirect') {
        fwrite($client, "HTTP/1.1 302 Found\r\nLocation: https://example.com/\r\nContent-Length: 0\r\n\r\n");
    } else {
        fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nok");
    }
    fclose($client);
}
fclose($server);
PHP;
$clientCode = <<<'PHP'
putenv('NO_PROXY=localhost,127.0.0.1');
putenv('no_proxy=localhost,127.0.0.1');
require $argv[1];
$start = microtime(true);
$body = fetchProviderResponse('https://localhost:' . $argv[2] . '/');
echo json_encode(['body' => $body, 'elapsed' => microtime(true) - $start]);
PHP;
$failed = 0;
try {
    foreach (['success', 'slow', 'large', 'redirect', 'untrusted'] as $case) {
        $server = proc_open([PHP_BINARY, '-r', $serverCode, $pem, $case], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $serverPipes);
        if (!is_resource($server)) throw new RuntimeException('Could not start TLS server');
        fclose($serverPipes[0]);
        $port = trim(fgets($serverPipes[1]));
        if (!ctype_digit($port)) throw new RuntimeException('TLS server did not start');
        $command = [PHP_BINARY, '-d', 'curl.cainfo=' . ($case === 'untrusted' ? '' : $pem),
            '-d', 'openssl.cafile=' . ($case === 'untrusted' ? '' : $pem),
            '-r', $clientCode, dirname(__DIR__, 2) . '/backend/getIP_provider.php', $port];
        $client = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $clientPipes);
        if (!is_resource($client)) throw new RuntimeException('Could not start TLS client');
        fclose($clientPipes[0]);
        $output = stream_get_contents($clientPipes[1]);
        $error = stream_get_contents($clientPipes[2]);
        fclose($clientPipes[1]);
        fclose($clientPipes[2]);
        $status = proc_close($client);
        proc_terminate($server);
        fclose($serverPipes[1]);
        fclose($serverPipes[2]);
        proc_close($server);
        $result = json_decode($output, true);
        $expected = $case === 'success' ? 'ok' : null;
        if ($status !== 0 || !is_array($result) || !array_key_exists('body', $result) ||
            $result['body'] !== $expected || ($case === 'slow' && ($result['elapsed'] < 1.2 || $result['elapsed'] > 2.8))) {
            fwrite(STDERR, "FAIL $case: $output $error\n");
            ++$failed;
        }
    }
} finally {
    unlink($pem);
}
printf("%d passed, %d failed\n", 5 - $failed, $failed);
exit($failed === 0 ? 0 : 1);
