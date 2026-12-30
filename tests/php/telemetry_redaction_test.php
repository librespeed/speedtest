<?php

require_once dirname(__DIR__, 2) . '/results/telemetry_redaction.php';

$unsafeLogs = [
    "1731234567901: IP: {\n\"location\":{\"city\":\"Secret City\",\"latitude\":39.7684",
    '1731234567901: IP: "rawIspInfo":{"org":"Networks"},"location":{"city":"Secret City","latitude":39.7684}}',
    "1731234567901: IP: {\"rawIspInfo\":{}}, took 42ms {\"city\":\"Secret City\"}\n",
    "1731234567901: IP: {\"rawIspInfo\":{}}\n,\"city\":\"Secret City\"",
    '1731234567901: IP: [{"city":"A"},{"city":"Secret City","latitude":39.7684}], took 42ms',
];

foreach ($unsafeLogs as $index => $log) {
    $redacted = redactTelemetryLog($log);
    if (strpos($redacted, 'Secret City') !== false || strpos($redacted, '39.7684') !== false) {
        fwrite(STDERR, "Location leaked in telemetry case $index\n");
        exit(1);
    }
}

$normalLog = "1731234567901: IP: {\"processedString\":\"203.0.113.1\",\"rawIspInfo\":"
    . "{\"org\":\"Example Networks\",\"city\":\"Secret City\"}}, took 42ms\n"
    . "1731234567902: Download test started\n";
$redacted = redactTelemetryLog($normalLog);
if (strpos($redacted, 'Secret City') !== false ||
    strpos($redacted, 'Example Networks') === false ||
    strpos($redacted, ", took 42ms\n1731234567902: Download test started") === false) {
    fwrite(STDERR, "Valid telemetry was not redacted or preserved correctly\n");
    exit(1);
}

echo "Telemetry redaction tests passed\n";
