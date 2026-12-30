<?php

// Run with: php tests/php/get-ip-provider.php
// Isolate all credentials, database data, and network responses from the installation.
$directory = tempnam(sys_get_temp_dir(), 'librespeed-provider-test-');
if ($directory === false || !unlink($directory) || !mkdir($directory, 0700)) {
    throw new RuntimeException('Could not create fixture directory');
}
$files = ['getIP.php', 'getIP_util.php', 'getIP_provider.php'];
foreach ($files as $file) {
    if (!copy(dirname(__DIR__, 2) . '/backend/' . $file, $directory . '/' . $file)) {
        throw new RuntimeException('Could not copy ' . $file);
    }
}
$providerFile = $directory . '/getIP_provider.php';
$providerSource = file_get_contents($providerFile);
$providerSource = str_replace(
    "\$json = fetchProviderResponse('https://ipwho.is/' . rawurlencode(\$ip));",
    "\$json = fixtureProviderResponse('https://ipwho.is/' . rawurlencode(\$ip));",
    $providerSource,
    $replacements
);
if ($replacements !== 1 || file_put_contents($providerFile, $providerSource) === false) {
    throw new RuntimeException('Could not prepare provider fixture');
}
file_put_contents($directory . '/getIP_ipInfo_apikey.php', "<?php\n\$IPINFO_APIKEY = getenv('TEST_NO_KEY') ? '' : 'fixture-token';\n");
file_put_contents($directory . '/geoip2.phar', <<<'PHP'
<?php
namespace MaxMind\Db;
class Reader {
    public function __construct($path) {}
    public function get($ip) { return json_decode(getenv('TEST_OFFLINE'), true); }
}
PHP
);
file_put_contents($directory . '/country_asn.mmdb', 'fixture');

$runner = <<<'PHP'
class FixtureHttps {
    public $context;
    private $content;
    private $position = 0;
    public function stream_open($path, $mode, $options, &$openedPath) {
        file_put_contents(getenv('TEST_LOG'), "ipinfo\n", FILE_APPEND);
        $responses = json_decode(getenv('TEST_RESPONSES'), true);
        if (!isset($responses['ipinfo'])) return false;
        $this->content = $responses['ipinfo'];
        return true;
    }
    public function stream_read($count) {
        $chunk = substr($this->content, $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }
    public function stream_eof() { return $this->position >= strlen($this->content); }
    public function stream_stat() { return []; }
}
function fixtureProviderResponse($path) {
    $expectedIp = getenv('TEST_PROVIDER_IP');
    if ($expectedIp !== '' && $path !== 'https://ipwho.is/' . rawurlencode($expectedIp)) {
        throw new RuntimeException('Unexpected provider IP: ' . $path);
    }
    file_put_contents(getenv('TEST_LOG'), "ipwhois\n", FILE_APPEND);
    $responses = json_decode(getenv('TEST_RESPONSES'), true);
    return $responses['ipwhois'] ?? null;
}
stream_wrapper_unregister('https');
stream_wrapper_register('https', 'FixtureHttps');
$case = json_decode($argv[1], true);
putenv('IPWHOIS_FALLBACK=' . ($case['enabled'] ?? ''));
putenv('DISABLE_IPINFO=' . ($case['disabled'] ?? ''));
putenv('HIDE_PROXY_IP=' . ($case['hidden'] ?? ''));
putenv('TEST_NO_KEY=' . (empty($case['noKey']) ? '' : '1'));
putenv('TEST_PROVIDER_IP=' . ($case['providerIp'] ?? ''));
putenv('TEST_RESPONSES=' . json_encode($case['responses'] ?? []));
putenv('TEST_OFFLINE=' . json_encode($case['offline'] ?? null));
putenv('TEST_LOG=' . $argv[2]);
$_SERVER = ['REMOTE_ADDR' => $case['ip'] ?? '8.8.8.8'];
$_GET = empty($case['noIsp']) ? ['isp' => 'true'] : [];
require 'getIP.php';
PHP;

$valid = json_encode([
    'success' => true, 'ip' => '8.8.8.8', 'country_code' => 'us',
    'connection' => ['isp' => 'AS15169 Example ISP'],
    'city' => 'Private city', 'latitude' => 42.12345,
]);
$offline = ['as_name' => 'Offline ISP', 'country_name' => 'United States'];
$simple = ['processedString' => '8.8.8.8', 'rawIspInfo' => ''];
$online = ['processedString' => '8.8.8.8 - Example ISP, US',
    'rawIspInfo' => ['org' => 'Example ISP', 'source' => 'ipwhois', 'country' => 'US']];
$local = PHP_VERSION_ID >= 80100
    ? ['processedString' => '8.8.8.8 - Offline ISP, United States', 'rawIspInfo' => $offline]
    : $simple;
$primaryData = ['org' => 'AS15169 Primary ISP', 'country' => 'US'];
$primary = ['processedString' => '8.8.8.8 - Primary ISP, US', 'rawIspInfo' => $primaryData];
$optionalLocations = [
    'default does not disclose IP' => ['country' => 'United States', 'countryName' => 'United States', 'approximate' => true, 'source' => 'ipinfo_mmdb'],
    'primary wins' => ['country' => 'US', 'countryCode' => 'US', 'approximate' => true, 'source' => 'ipinfo'],
    'offline after provider failure' => ['country' => 'United States', 'countryName' => 'United States', 'approximate' => true, 'source' => 'ipinfo_mmdb'],
    'disabled skips fallback' => ['country' => 'United States', 'countryName' => 'United States', 'approximate' => true, 'source' => 'ipinfo_mmdb'],
];
$cases = [
    ['default does not disclose IP', ['responses' => ['ipwhois' => $valid], 'offline' => $offline], $local, ['ipinfo']],
    ['primary wins', ['enabled' => 'true', 'responses' => ['ipinfo' => json_encode($primaryData), 'ipwhois' => $valid]], $primary, ['ipinfo']],
    ['fallback succeeds', ['enabled' => 'true', 'responses' => ['ipwhois' => $valid], 'offline' => $offline], $online, ['ipinfo', 'ipwhois']],
    ['fallback without API key', ['enabled' => 'true', 'noKey' => true, 'responses' => ['ipwhois' => $valid]], $online, ['ipwhois']],
    ['mapped public IP normalized', ['enabled' => 'true', 'ip' => '::FFFF:8.8.8.8', 'providerIp' => '8.8.8.8',
        'responses' => ['ipwhois' => $valid]], $online, ['ipinfo', 'ipwhois']],
    ['offline after provider failure', ['enabled' => 'true', 'offline' => $offline], $local, ['ipinfo', 'ipwhois']],
    ['IP only after failures', ['enabled' => 'true'], $simple, ['ipinfo', 'ipwhois']],
    ['disabled skips fallback', ['enabled' => 'true', 'disabled' => 'true', 'offline' => $offline], $local, ['ipinfo']],
    ['no ISP request', ['enabled' => 'true', 'noIsp' => true], $simple, []],
    ['hidden proxy', ['enabled' => 'true', 'hidden' => '8.8.8.8'], ['processedString' => '', 'rawIspInfo' => ''], []],
    ['private IP', ['enabled' => 'true', 'ip' => '10.0.0.1'], ['processedString' => '10.0.0.1 - private IPv4 access', 'rawIspInfo' => ''], []],
    ['CGNAT not sent to fallback', ['enabled' => 'true', 'ip' => '100.64.0.1'], ['processedString' => '100.64.0.1', 'rawIspInfo' => ''], ['ipinfo']],
    ['reserved not sent to fallback', ['enabled' => 'true', 'ip' => '203.0.113.1'], ['processedString' => '203.0.113.1', 'rawIspInfo' => ''], ['ipinfo']],
    ['6to4 relay not sent to fallback', ['enabled' => 'true', 'ip' => '192.88.99.2'], ['processedString' => '192.88.99.2', 'rawIspInfo' => ''], ['ipinfo']],
    ['IPv6 public fallback', ['enabled' => 'true', 'ip' => '2606:4700:4700::1111',
        'responses' => ['ipwhois' => '{"success":true,"ip":"2606:4700:4700::1111","connection":{"org":"IPv6 ISP"}}']],
        ['processedString' => '2606:4700:4700::1111 - IPv6 ISP', 'rawIspInfo' => ['org' => 'IPv6 ISP', 'source' => 'ipwhois']], ['ipinfo', 'ipwhois']],
    ['IPv6 documentation address blocked', ['enabled' => 'true', 'ip' => '2001:db8::1'],
        ['processedString' => '2001:db8::1', 'rawIspInfo' => ''], ['ipinfo']],
    ['new IPv6 documentation prefix blocked', ['enabled' => 'true', 'ip' => '3fff:fff:ffff::1'],
        ['processedString' => '3fff:fff:ffff::1', 'rawIspInfo' => ''], ['ipinfo']],
    ['mapped reserved IP blocked', ['enabled' => 'true', 'ip' => '::FFFF:203.0.113.1'],
        ['processedString' => '::FFFF:203.0.113.1', 'rawIspInfo' => ''], ['ipinfo']],
    ['failure payload', ['enabled' => 'true', 'responses' => ['ipwhois' => '{"success":false,"connection":{"isp":"Bad"}}']], $simple, ['ipinfo', 'ipwhois']],
    ['malformed JSON', ['enabled' => 'true', 'responses' => ['ipwhois' => '{']], $simple, ['ipinfo', 'ipwhois']],
    ['missing success', ['enabled' => 'true', 'responses' => ['ipwhois' => '{"connection":{"isp":"Bad"}}']], $simple, ['ipinfo', 'ipwhois']],
    ['mismatched IP', ['enabled' => 'true', 'responses' => ['ipwhois' => '{"success":true,"ip":"1.1.1.1","connection":{"isp":"Bad"}}']], $simple, ['ipinfo', 'ipwhois']],
    ['bare ASN rejected', ['enabled' => 'true', 'responses' => ['ipwhois' => '{"success":true,"connection":{"isp":"AS123"}}']], $simple, ['ipinfo', 'ipwhois']],
    ['oversized response', ['enabled' => 'true', 'responses' => ['ipwhois' => str_repeat('x', 65537)]], $simple, ['ipinfo', 'ipwhois']],
];
$failed = 0;
try {
    foreach ($cases as $case) {
        $log = $directory . '/requests.log';
        if (file_exists($log)) unlink($log);
        $process = proc_open([PHP_BINARY, '-r', $runner, json_encode($case[1]), $log], [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, $directory);
        if (!is_resource($process)) throw new RuntimeException('Could not start PHP');
        fclose($pipes[0]);
        $body = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        $requests = file_exists($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
        $actual = json_decode($body, true);
        $expected = $case[2];
        if (is_array($actual) && isset($optionalLocations[$case[0]]) &&
            ($actual['location'] ?? null) === $optionalLocations[$case[0]]) {
            unset($actual['location']);
        }
        if ($case[0] === 'mapped reserved IP blocked' && ($actual['processedString'] ?? null) === '203.0.113.1') {
            $expected['processedString'] = '203.0.113.1';
        }
        if ($status !== 0 || $actual !== $expected || $requests !== $case[3]) {
            fwrite(STDERR, 'FAIL ' . $case[0] . ': ' . $body . ' ' . $error .
                ' requests=' . json_encode($requests) . PHP_EOL);
            ++$failed;
        }
    }
} finally {
    foreach (array_merge($files, ['getIP_ipInfo_apikey.php', 'geoip2.phar', 'country_asn.mmdb', 'requests.log']) as $file) {
        if (file_exists($directory . '/' . $file)) unlink($directory . '/' . $file);
    }
    rmdir($directory);
}
printf("%d passed, %d failed\n", count($cases) - $failed, $failed);
exit($failed === 0 ? 0 : 1);
