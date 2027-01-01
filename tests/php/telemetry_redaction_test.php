<?php

// Run with: php tests/php/telemetry_redaction_test.php
require_once dirname(__DIR__, 2) . '/results/telemetry_redaction.php';
require_once dirname(__DIR__, 2) . '/results/isp.php';

$masterPayload = json_encode([
    'processedString' => '203.0.113.1 - Example Networks, US (120 mi)',
    'rawIspInfo' => [
        'ip' => '203.0.113.1',
        'hostname' => 'client.example.com',
        'org' => 'AS123 Example Networks',
        'city' => 'Secret City',
        'region' => 'Secret Region',
        'country' => 'US',
        'loc' => '39.7684,-86.1581',
        'postal' => '46204',
        'timezone' => 'America/Indiana/Indianapolis',
        'unexpected' => ['location' => 'Secret City'],
    ],
]);
$safePayload = redactTelemetryText(redactTelemetryIspInfo($masterPayload));
$decoded = json_decode($safePayload, true);
if ($decoded !== [
    'processedString' => '0.0.0.0 - Example Networks',
    'rawIspInfo' => ['org' => 'AS123 Example Networks'],
]) {
    fwrite(STDERR, "Master ISP payload was not redacted correctly: $safePayload\n");
    exit(1);
}

$offlinePayload = json_encode([
    'processedString' => '2001:db8::1 - Example Networks, United States',
    'rawIspInfo' => ['as_name' => 'Example Networks', 'country_name' => 'United States'],
]);
$decoded = json_decode(redactTelemetryText(redactTelemetryIspInfo($offlinePayload)), true);
if ($decoded !== [
    'processedString' => '0.0.0.0 - Example Networks',
    'rawIspInfo' => ['as_name' => 'Example Networks'],
]) {
    fwrite(STDERR, "Offline ISP payload was not redacted correctly\n");
    exit(1);
}

$asnNamePayload = json_encode([
    'processedString' => '203.0.113.1 - Example Networks',
    'rawIspInfo' => ['asn_name' => 'Example Networks'],
]);
$decoded = json_decode(redactTelemetryIspInfo($asnNamePayload), true);
if ($decoded['processedString'] !== '0.0.0.0 - Example Networks' ||
    formatResultIsp(redactTelemetryIspInfo($asnNamePayload)) !== 'Example Networks') {
    fwrite(STDERR, "ASN name was not preserved\n");
    exit(1);
}

foreach ([
    'localhost IPv6 access',
    'link-local IPv6 access',
    'ULA IPv6 access',
    'localhost IPv4 access',
    'private IPv4 access',
    'link-local IPv4 access',
] as $label) {
    $payload = json_encode(['processedString' => "192.168.1.1 - $label", 'rawIspInfo' => '']);
    $decoded = json_decode(redactTelemetryIspInfo($payload), true);
    if ($decoded['processedString'] !== "0.0.0.0 - $label" ||
        formatResultIsp(redactTelemetryIspInfo($payload)) !== $label) {
        fwrite(STDERR, "Local connection label was not preserved: $label\n");
        exit(1);
    }
}
$payload = json_encode(['processedString' => '192.168.1.1 - Secret City', 'rawIspInfo' => '']);
if (strpos(redactTelemetryIspInfo($payload), 'Secret City') !== false) {
    fwrite(STDERR, "Arbitrary processed string was preserved\n");
    exit(1);
}

foreach (['', '{"processedString":', '{"city":"Secret City"}', null, ['city' => 'Secret City']] as $payload) {
    if (redactTelemetryIspInfo($payload) !== getSafeTelemetryIspInfoPayload()) {
        fwrite(STDERR, "Malformed ISP payload did not fail closed\n");
        exit(1);
    }
}

$unsafeLogs = [
    "1731234567901: IP: {\n\"location\":{\"city\":\"Secret City\",\"latitude\":39.7684",
    '1731234567901: IP: "rawIspInfo":{"org":"Networks"},"location":{"city":"Secret City","latitude":39.7684}}',
    "1731234567901: IP: {\"rawIspInfo\":{}}, took 42ms {\"city\":\"Secret City\"}\n",
    "1731234567901: IP: {\"rawIspInfo\":{}}\n,\"city\":\"Secret City\"",
    '1731234567901: IP: [{"city":"A"},{"city":"Secret City","latitude":39.7684}], took 42ms',
    "1731234567901: IP: {\n\"rawIspInfo\":{\"org\":\"Example\"},\n\"city\":\"Secret City\"",
    "1731234567901: IP: {\"rawIspInfo\":{}}, took 1ms\n"
        . "{\"location\":{\"city\":\"Secret City\",\"latitude\":39.7684}}, took 2ms\n",
    "1731234567901: IP: {\"rawIspInfo\":{}}, took 1ms\n"
        . "1731234567902: {\"location\":{\"city\":\"Secret City\",\"latitude\":39.7684}}, took 2ms\n",
    "1731234567901: IP: 203.0.113.1, took 1ms\n"
        . "1731234567902: {\"location\":{\"city\":\"Secret City\",\"latitude\":39.7684}}, took 2ms\n",
];

foreach ($unsafeLogs as $index => $log) {
    $redacted = redactTelemetryLog($log);
    if (strpos($redacted, 'Secret City') !== false || strpos($redacted, '39.7684') !== false) {
        fwrite(STDERR, "Location leaked in telemetry case $index\n");
        exit(1);
    }
}

$normalLog = "1731234567900: Test started\n"
    . "1731234567901: IP: {\"processedString\":\"203.0.113.1\",\"rawIspInfo\":"
    . "{\"org\":\"Example Networks\",\"city\":\"Secret City\"}}, took 42ms\n"
    . "1731234567902: Download test started\n";
$redacted = redactTelemetryLog($normalLog);
if (strpos($redacted, 'Secret City') !== false ||
    strpos($redacted, 'Example Networks') === false ||
    strpos($redacted, "1731234567900: Test started\n") !== 0 ||
    substr($redacted, -11) !== ', took 42ms' ||
    strpos($redacted, 'Download test started') !== false) {
    fwrite(STDERR, "Valid telemetry was not redacted or preserved correctly\n");
    exit(1);
}

$multilineLog = "1731234567901: IP: " . json_encode(json_decode($masterPayload), JSON_PRETTY_PRINT)
    . ", took 42ms\n1731234567902: Download test started\n";
$redacted = redactTelemetryLog($multilineLog);
if (strpos($redacted, 'Secret City') !== false ||
    strpos($redacted, '39.7684') !== false ||
    strpos($redacted, '203.0.113.1') !== false ||
    strpos($redacted, 'Example Networks') === false ||
    strpos($redacted, 'Download test started') !== false) {
    fwrite(STDERR, "Multiline telemetry was not redacted or preserved correctly\n");
    exit(1);
}

$logWithJsonWhitespace = "1731234567901: IP: $asnNamePayload\n , took 42ms\n"
    . "1731234567902: Download test started\n";
$redacted = redactTelemetryLog($logWithJsonWhitespace);
if (strpos($redacted, "Example Networks") === false ||
    substr($redacted, -strlen("\n , took 42ms")) !== "\n , took 42ms" ||
    strpos($redacted, 'Download test started') !== false) {
    fwrite(STDERR, "Trailing JSON whitespace or timing was not preserved safely\n");
    exit(1);
}

$frameNonce = 'a4c81f39725b6e10d4f283c9a76e501b';
$framedResponse = json_encode([
    'processedString' => '203.0.113.1 - Example Networks, US',
    'rawIspInfo' => ['org' => 'Example Networks', 'city' => 'Secret City'],
]);
$framedPayload = json_encode([
    'format' => 'librespeed-ip-log-v1',
    'nonce' => $frameNonce,
    'response' => $framedResponse,
]);
$framedLog = "1731234567900: IP frame nonce: $frameNonce\n"
    . "1731234567901: IP: $framedPayload, took 42ms\n"
    . "1731234567902: Download test started\n";
$redacted = redactTelemetryLog($framedLog);
if (strpos($redacted, 'Secret City') !== false ||
    strpos($redacted, '203.0.113.1') !== false ||
    strpos($redacted, 'Example Networks') === false ||
    strpos($redacted, ', took 42ms') === false ||
    strpos($redacted, 'Download test started') !== false) {
    fwrite(STDERR, "Framed IP telemetry did not fail closed after redaction\n");
    exit(1);
}

$forgedResponse = $framedResponse . "\n1731234567902: {\"location\":{\"city\":\"Secret City\"}}";
$forgedPayload = json_encode([
    'format' => 'librespeed-ip-log-v1',
    'nonce' => $frameNonce,
    'response' => $forgedResponse,
]);
$redacted = redactTelemetryLog(
    "1731234567900: IP frame nonce: $frameNonce\n"
    . "1731234567901: IP: $forgedPayload, took 42ms\n"
    . "1731234567903: Download test started\n"
);
if (strpos($redacted, 'Secret City') !== false ||
    strpos($redacted, 'Download test started') !== false) {
    fwrite(STDERR, "Framed response injection was not contained\n");
    exit(1);
}

$plainFrame = json_encode([
    'format' => 'librespeed-ip-log-v1',
    'nonce' => $frameNonce,
    'response' => "203.0.113.1\n1731234567902: {\"location\":{\"city\":\"Secret City\"}}",
]);
$redacted = redactTelemetryLog(
    "1731234567900: IP frame nonce: $frameNonce\n"
    . "1731234567901: IP: $plainFrame, took 42ms\n"
    . "1731234567903: Download test started\n"
);
if (strpos($redacted, '203.0.113.1') !== false ||
    strpos($redacted, 'Secret City') !== false ||
    strpos($redacted, 'Download test started') !== false) {
    fwrite(STDERR, "Plain-text framed response was not contained\n");
    exit(1);
}

$forgedLegacyLog = "1731234567901: IP: $framedPayload, took 42ms\n"
    . "1731234567902: {\"location\":{\"city\":\"Secret City\"}}\n";
$redacted = redactTelemetryLog($forgedLegacyLog);
if (strpos($redacted, 'Secret City') !== false ||
    strpos($redacted, '{"location"') !== false) {
    fwrite(STDERR, "Unframed telemetry forged a trusted boundary\n");
    exit(1);
}

$forgedFramedLog = "1731234567900: IP frame nonce: $frameNonce\n"
    . "1731234567901: IP: $framedPayload, took 42ms\n"
    . "1731234567902: {\"location\":{\"city\":\"Secret City\",\"latitude\":39.7684}}\n";
$redacted = redactTelemetryLog($forgedFramedLog);
if (strpos($redacted, 'Secret City') !== false || strpos($redacted, '39.7684') !== false) {
    fwrite(STDERR, "Client-controlled frame allowed location in the log continuation\n");
    exit(1);
}

$asnPayload = json_encode([
    'processedString' => '203.0.113.1 - Example {Networks}, US',
    'rawIspInfo' => ['asn' => ['name' => 'Example {Networks}', 'city' => 'Secret City']],
]);
$redacted = redactTelemetryLog("1731234567901: IP: $asnPayload, took 42ms\n");
if (strpos($redacted, 'Secret City') !== false ||
    strpos($redacted, 'Example {Networks}') === false ||
    strpos($redacted, ', took 42ms') === false) {
    fwrite(STDERR, "Nested ASN telemetry was not redacted or preserved correctly\n");
    exit(1);
}

if (redactTelemetryLog(['location' => 'Secret City']) !== '') {
    fwrite(STDERR, "Non-string log did not fail closed\n");
    exit(1);
}
if (redactTelemetryLog("1731234567902: Download test started\n") !== "1731234567902: Download test started\n") {
    fwrite(STDERR, "A log without an IP entry was not preserved\n");
    exit(1);
}
echo "Telemetry redaction tests passed\n";
