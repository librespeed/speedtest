<?php

// Run with: php tests/php/get-ip-location.php
require dirname(__DIR__, 2) . '/backend/getIP_util.php';

$cases = [
    ['missing', [], null],
    ['invalid types', ['city' => [], 'region' => 42, 'country' => 'USA', 'country_name' => false, 'loc' => []], null],
    ['invalid text', ['city' => "\xff", 'region' => "North\nSouth", 'country_name' => '  '], null],
    ['partial', ['city' => ' London ', 'loc' => '51.5,'], ['city' => 'London', 'approximate' => true, 'source' => 'ipinfo']],
    ['country code', ['country' => ' us '], ['country' => 'US', 'countryCode' => 'US', 'approximate' => true, 'source' => 'ipinfo']],
    ['country name and code', ['country' => 'au', 'country_name' => ' Australia '], ['country' => 'Australia', 'countryName' => 'Australia', 'countryCode' => 'AU', 'approximate' => true, 'source' => 'ipinfo']],
    ['country name only', ['country' => '123', 'country_name' => 'Australia'], ['country' => 'Australia', 'countryName' => 'Australia', 'approximate' => true, 'source' => 'ipinfo']],
    ['coordinates', ['loc' => ' -33.86884, 151.20929 '], ['latitude' => -33.869, 'longitude' => 151.209, 'lat' => -33.869, 'lon' => 151.209, 'approximate' => true, 'source' => 'ipinfo']],
    ['coordinate bounds', ['loc' => '90,-180'], ['latitude' => 90.0, 'longitude' => -180.0, 'lat' => 90.0, 'lon' => -180.0, 'approximate' => true, 'source' => 'ipinfo']],
    ['latitude out of range', ['loc' => '90.1,0'], null],
    ['longitude out of range', ['loc' => '0,180.1'], null],
    ['infinite coordinates', ['loc' => '1e999,0'], null],
    ['extra coordinate', ['loc' => '1,2,3'], null],
    ['numeric coordinates required', ['loc' => 'north,2'], null],
];
$failed = 0;
foreach ($cases as list($label, $input, $expected)) {
    $actual = getApproximateIpLocation($input, 'ipinfo');
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL $label: " . var_export($actual, true) . PHP_EOL);
        ++$failed;
    }
}

$data = ['org' => 'Example ISP', 'country' => 'GB', 'city' => 'London', 'region' => 'England', 'loc' => '51.5074,-0.1278'];
$response = json_decode(encodeIpInfoResponse('203.0.113.1 - Example ISP, GB', $data, 'ipinfo'), true);
if ($response['processedString'] !== '203.0.113.1 - Example ISP, GB' || $response['rawIspInfo'] !== $data ||
    $response['location']['city'] !== 'London' || $response['location']['region'] !== 'England' ||
    $response['location']['latitude'] !== 51.507 || $response['location']['longitude'] !== -0.128) {
    fwrite(STDERR, "FAIL API response encoding\n");
    ++$failed;
}
$response = json_decode(encodeIpInfoResponse('203.0.113.1 - Example ISP', ['org' => 'Example ISP'], 'ipinfo'), true);
if ($response !== ['processedString' => '203.0.113.1 - Example ISP', 'rawIspInfo' => ['org' => 'Example ISP']]) {
    fwrite(STDERR, "FAIL response without location\n");
    ++$failed;
}

// Run each endpoint in an isolated directory without a real API key.
$backend = dirname(__DIR__, 2) . '/backend';
$directory = sys_get_temp_dir() . '/librespeed-location-' . bin2hex(random_bytes(8));
if (!mkdir($directory) ||
    !symlink($backend . '/geoip2.phar', $directory . '/geoip2.phar') ||
    !symlink($backend . '/country_asn.mmdb', $directory . '/country_asn.mmdb')) {
    throw new RuntimeException('Could not prepare offline fixture');
}
$runner = <<<'PHP'
$_SERVER = ['REMOTE_ADDR' => '1.1.1.1'];
$_GET = ['isp' => 'true'];
require $argv[1];
PHP;
$runEndpoint = function ($runner) use ($directory, $backend) {
    $process = proc_open([PHP_BINARY, '-r', $runner, $backend . '/getIP.php'], [
    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, $directory);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start PHP');
    }
    fclose($pipes[0]);
    $body = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $body, $error];
};
list($status, $body, $error) = $runEndpoint($runner);
$response = json_decode($body, true);
if ($status !== 0 || !is_array($response) ||
    (PHP_VERSION_ID < 80100
        ? $response !== ['processedString' => '1.1.1.1', 'rawIspInfo' => '']
        : (!isset($response['rawIspInfo']['country'], $response['location']) ||
            $response['location'] !== getApproximateIpLocation($response['rawIspInfo'], 'ipinfo_mmdb') ||
            $response['processedString'] !== '1.1.1.1 - ' . $response['rawIspInfo']['as_name'] . ', ' . $response['rawIspInfo']['country_name']))) {
    fwrite(STDERR, "FAIL offline endpoint: $body $error\n");
    ++$failed;
}

file_put_contents($directory . '/getIP_ipInfo_apikey.php', '<?php $IPINFO_APIKEY = "test";');
$runner = <<<'PHP'
class FakeHttps {
    public $context;
    private $offset = 0;
    private $body = '{"org":"Example ISP","country":"GB","city":"London","loc":"51.5074,-0.1278"}';
    public function stream_open($path, $mode, $options, &$openedPath) { return true; }
    public function stream_read($count) { $s = substr($this->body, $this->offset, $count); $this->offset += strlen($s); return $s; }
    public function stream_eof() { return $this->offset >= strlen($this->body); }
    public function stream_stat() { return []; }
}
stream_wrapper_unregister('https');
stream_wrapper_register('https', 'FakeHttps');
$_SERVER = ['REMOTE_ADDR' => '203.0.113.1'];
$_GET = ['isp' => 'true'];
require $argv[1];
PHP;
list($status, $body, $error) = $runEndpoint($runner);
$response = json_decode($body, true);
if ($status !== 0 || !is_array($response) || $response['processedString'] !== '203.0.113.1 - Example ISP, GB' ||
    $response['location'] !== getApproximateIpLocation($response['rawIspInfo'], 'ipinfo') ||
    $response['location']['city'] !== 'London' || $response['location']['longitude'] !== -0.128) {
    fwrite(STDERR, "FAIL API endpoint: $body $error\n");
    ++$failed;
}
unlink($directory . '/getIP_ipInfo_apikey.php');
unlink($directory . '/geoip2.phar');
unlink($directory . '/country_asn.mmdb');
rmdir($directory);
printf("%d passed, %d failed\n", count($cases) + 4 - $failed, $failed);
exit($failed === 0 ? 0 : 1);
