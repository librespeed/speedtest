<?php

// Run with: php tests/php/result-isp.php
require_once __DIR__ . '/../../results/isp.php';

$cases = [
    ['203.0.113.1 - Fiber (UK) Ltd, GB', 'Fiber (UK) Ltd, GB'],
    ['203.0.113.1 - Fiber (West)', 'Fiber (West)'],
    ['203.0.113.1 - Fiber (UK) Ltd, GB (<20 km)', 'Fiber (UK) Ltd, GB'],
    ['2001:db8::1 - Fiber, US (120 mi)', 'Fiber, US'],
    ['203.0.113.1', ''],
];
foreach ($cases as $case) {
    $actual = formatResultIsp(json_encode(['processedString' => $case[0]]));
    if ($actual !== $case[1]) {
        fwrite(STDERR, 'FAIL ' . $case[0] . ': ' . $actual . PHP_EOL);
        exit(1);
    }
}
printf("%d passed\n", count($cases));
