<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once dirname(__DIR__, 2) . '/backend/getIP.php';
require_once dirname(__DIR__, 2) . '/results/telemetry_redaction.php';

$failures = [];

function testGetIpInfo($name, $condition)
{
    global $failures;
    if (!$condition) {
        $failures[] = $name;
    }
}

function restoreGetIpTestFile($path, $existed, $contents, $mode)
{
    if (!is_string($path) || $path === '') {
        return;
    }
    if (!$existed) {
        @unlink($path);
        return;
    }
    if (!is_string($contents)) {
        return;
    }
    @file_put_contents($path, $contents);
    if (is_int($mode)) {
        @chmod($path, $mode);
    }
}

$keyFile = dirname(__DIR__, 2) . '/backend/getIP_ipInfo_apikey.php';
$originalKeyFile = file_exists($keyFile) ? file_get_contents($keyFile) : null;
$originalKeyFileMode = file_exists($keyFile) ? (fileperms($keyFile) & 0777) : null;
$providerCacheFile = IP_PROVIDER_CACHE_FILE;
$providerCacheAvailable = is_string($providerCacheFile) && $providerCacheFile !== '';
$originalProviderCache = $providerCacheAvailable && is_file($providerCacheFile)
    ? file_get_contents($providerCacheFile)
    : null;
$providerRegistryFixtureFile = IP_PROVIDER_REGISTRY_FILE;
$originalProviderRegistryExists = is_file($providerRegistryFixtureFile);
$originalProviderRegistry = $originalProviderRegistryExists
    ? file_get_contents($providerRegistryFixtureFile)
    : null;
$originalProviderRegistryMode = $originalProviderRegistryExists
    ? (fileperms($providerRegistryFixtureFile) & 0777)
    : null;
$serverLocationFixtureFile = SERVER_LOCATION_CACHE_FILE;
$originalServerLocationExists = is_file($serverLocationFixtureFile);
$originalServerLocation = $originalServerLocationExists
    ? file_get_contents($serverLocationFixtureFile)
    : null;
$originalServerLocationMode = $originalServerLocationExists
    ? (fileperms($serverLocationFixtureFile) & 0777)
    : null;
$clearProviderCache = function () use ($providerCacheAvailable, $providerCacheFile) {
    if ($providerCacheAvailable) {
        @unlink($providerCacheFile);
    }
};
$testStateRestored = false;
$restoreGetIpTestState = function () use (
    &$testStateRestored,
    $keyFile,
    $originalKeyFile,
    $originalKeyFileMode,
    $providerCacheAvailable,
    $providerCacheFile,
    $originalProviderCache,
    $providerRegistryFixtureFile,
    $originalProviderRegistryExists,
    $originalProviderRegistry,
    $originalProviderRegistryMode,
    $serverLocationFixtureFile,
    $originalServerLocationExists,
    $originalServerLocation,
    $originalServerLocationMode
) {
    if ($testStateRestored) {
        return;
    }
    if ($originalKeyFile !== null) {
        @file_put_contents($keyFile, $originalKeyFile);
        if ($originalKeyFileMode !== null) {
            @chmod($keyFile, $originalKeyFileMode);
        }
    } else {
        @unlink($keyFile);
    }
    if ($providerCacheAvailable) {
        @unlink($providerCacheFile);
        if ($originalProviderCache !== null) {
            $originalProviderCacheData = json_decode($originalProviderCache, true);
            if (is_array($originalProviderCacheData)) {
                writeIpProviderJson(
                    $providerCacheFile,
                    $originalProviderCacheData
                );
            }
        }
    }
    restoreGetIpTestFile(
        $providerRegistryFixtureFile,
        $originalProviderRegistryExists,
        $originalProviderRegistry,
        $originalProviderRegistryMode
    );
    restoreGetIpTestFile(
        $serverLocationFixtureFile,
        $originalServerLocationExists,
        $originalServerLocation,
        $originalServerLocationMode
    );
    $testStateRestored = true;
};
register_shutdown_function($restoreGetIpTestState);
@unlink($keyFile);
$ipinfoProvider = [
    'id' => 'ipinfo',
    'name' => 'IPinfo',
    'url_template' => 'https://ipinfo.io/{ip}/json',
    'normalizer' => 'ipinfo',
    'api_key_env' => 'IPINFO_APIKEY',
    'enabled' => true,
];
putenv('IPINFO_APIKEY=');
if (!$providerCacheAvailable) {
    testGetIpInfo(
        'provider cache paths are disabled without an effective UID',
        IP_PROVIDER_CACHE_DIR === ''
        && IP_PROVIDER_CACHE_FILE === ''
        && IP_PROVIDER_CACHE_LOCK_FILE === ''
        && getIpProviderCacheDirectoryForOwner(null) === ''
        && getIpProviderCacheDirectoryForOwner('script-owner') === ''
        && !isSecureIpProviderCachePath('', false, 0600)
    );
    $disabledCacheResponse = [
        'rawIspInfo' => [
            'ip' => '203.0.113.60',
            'org' => 'Cache Disabled Network',
        ],
    ];
    testGetIpInfo(
        'provider cache functions fail closed without an effective UID',
        setPositiveProviderCache(
            '203.0.113.60',
            $disabledCacheResponse
        ) === false
        && getPositiveProviderCache('203.0.113.60') === null
        && setNegativeProviderCache('198.51.100.60') === false
        && !getNegativeProviderCache('198.51.100.60')
        && setProviderCooldown('disabled-cache') === false
        && !isProviderCoolingDown('disabled-cache')
    );
}

testGetIpInfo(
    'unauthenticated IPinfo URL omits token',
    providerUrlFor($ipinfoProvider, '128.94.2.134') ===
        'https://ipinfo.io/128.94.2.134/json'
);
putenv('IPINFO_APIKEY=test-secret');
testGetIpInfo(
    'authenticated IPinfo URL includes token',
    providerUrlFor($ipinfoProvider, '128.94.2.134') ===
        'https://ipinfo.io/128.94.2.134/json?token=test-secret'
);

putenv('IPINFO_APIKEY=environment-secret');
testGetIpInfo(
    'IPINFO_APIKEY environment variable supplies provider token',
    getIpInfoApiKey() === 'environment-secret'
);
$environmentProviderUrl = providerUrlFor([
    'id' => 'ipinfo',
    'url_template' => 'https://ipinfo.io/{ip}/json',
    'api_key_env' => 'IPINFO_APIKEY',
], '128.94.2.134');
testGetIpInfo(
    'provider registry API key environment variable is applied',
    strpos($environmentProviderUrl, 'token=environment-secret') !== false
);
putenv('IPINFO_APIKEY=');

testGetIpInfo(
    'malformed loc has no coordinates',
    normalizeIpInfoCoordinates(['loc' => 'not-a-location']) === null
);

$apiShapeLocation = normalizeApproximateLocation([
    'city' => 'Indianapolis',
    'region' => 'Indiana',
    'country' => 'US',
    'loc' => '39.7684,-86.1580',
], 'ipinfo_api');
testGetIpInfo(
    'IPinfo API shape normalizes city region country coordinates',
    $apiShapeLocation !== null
    && $apiShapeLocation['city'] === 'Indianapolis'
    && $apiShapeLocation['region'] === 'Indiana'
    && $apiShapeLocation['country'] === 'US'
    && $apiShapeLocation['countryCode'] === 'US'
    && !isset($apiShapeLocation['countryName'])
    && $apiShapeLocation['latitude'] === 39.768
    && $apiShapeLocation['longitude'] === -86.1580
);

$ipInfoMmdbLocation = normalizeApproximateLocation([
    'city' => 'Indianapolis',
    'region' => 'Indiana',
    'country_code' => 'us',
    'loc' => '39.7684,-86.1580',
], 'ipinfo_mmdb');
testGetIpInfo(
    'flat IPinfo MMDB city fields normalize',
    $ipInfoMmdbLocation !== null
    && $ipInfoMmdbLocation['city'] === 'Indianapolis'
    && $ipInfoMmdbLocation['region'] === 'Indiana'
    && $ipInfoMmdbLocation['countryCode'] === 'US'
);

$maxMindLocation = normalizeApproximateLocation([
    'city' => ['names' => ['en' => 'Indianapolis']],
    'subdivisions' => [['iso_code' => 'IN', 'names' => ['en' => 'Indiana']]],
    'country' => ['iso_code' => 'US', 'names' => ['en' => 'United States']],
    'location' => ['latitude' => 39.7684, 'longitude' => -86.1580],
], 'maxmind_mmdb');
testGetIpInfo(
    'nested MaxMind MMDB city fields normalize',
    $maxMindLocation !== null
    && $maxMindLocation['city'] === 'Indianapolis'
    && $maxMindLocation['region'] === 'Indiana'
    && $maxMindLocation['country'] === 'United States'
    && $maxMindLocation['countryCode'] === 'US'
    && $maxMindLocation['countryName'] === 'United States'
);

$mergedLocation = mergeApproximateLocations(
    [
        'country' => 'US',
        'countryCode' => 'US',
        'approximate' => true,
        'source' => 'ipinfo_api',
    ],
    [
        'city' => 'London',
        'region' => 'England',
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'approximate' => true,
        'source' => 'maxmind_mmdb',
    ]
);
testGetIpInfo(
    'country conflict preserves primary API country',
    !array_key_exists('city', $mergedLocation)
    && $mergedLocation['country'] === 'US'
    && $mergedLocation['countryCode'] === 'US'
);

$mergedCountryLocation = mergeApproximateLocations(
    [
        'country' => 'US',
        'countryCode' => 'US',
        'approximate' => true,
        'source' => 'ipinfo_api',
    ],
    [
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
        'approximate' => true,
        'source' => 'ipinfo_country_mmdb',
    ]
);
testGetIpInfo(
    'country-only fallback does not replace primary API country',
    $mergedCountryLocation['country'] === 'US'
    && $mergedCountryLocation['countryCode'] === 'US'
);

$nameOnlyCountryConflict = mergeApproximateLocations(
    [
        'city' => 'London',
        'country' => 'United Kingdom',
        'approximate' => true,
        'source' => 'provider-one',
    ],
    [
        'city' => 'Washington',
        'country' => 'United States',
        'approximate' => true,
        'source' => 'provider-two',
    ]
);
testGetIpInfo(
    'name-only country conflict preserves the primary location',
    $nameOnlyCountryConflict['city'] === 'London'
    && $nameOnlyCountryConflict['country'] === 'United Kingdom'
    && !isset($nameOnlyCountryConflict['countryCode'])
);

$detailedApiLocation = mergeApproximateLocations(
    [
        'city' => 'London',
        'region' => 'England',
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'approximate' => true,
        'source' => 'ipinfo_api',
    ],
    [
        'country' => 'United States',
        'countryCode' => 'US',
        'approximate' => true,
        'source' => 'ipinfo_country_mmdb',
    ]
);
testGetIpInfo(
    'country-only MMDB does not replace detailed API location country',
    $detailedApiLocation['city'] === 'London'
    && $detailedApiLocation['country'] === 'United Kingdom'
    && $detailedApiLocation['countryCode'] === 'GB'
);

$providerPlaceLocation = mergeApproximateLocations(
    [
        'city' => 'Boydton',
        'region' => 'Virginia',
        'country' => 'United States',
        'countryCode' => 'US',
        'latitude' => 36.6676,
        'longitude' => -78.3875,
        'approximate' => true,
        'source' => 'ipwhois',
    ],
    [
        'city' => 'London',
        'region' => 'England',
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
        'approximate' => true,
        'source' => 'maxmind_mmdb',
    ]
);
testGetIpInfo(
    'conflicting country MMDB does not replace a complete provider place',
    $providerPlaceLocation['city'] === 'Boydton'
    && $providerPlaceLocation['region'] === 'Virginia'
    && $providerPlaceLocation['country'] === 'United States'
    && $providerPlaceLocation['countryCode'] === 'US'
);

$sameCodePlaceConflict = mergeApproximateLocations(
    [
        'city' => 'Boydton',
        'region' => 'Virginia',
        'country' => 'United States',
        'countryCode' => 'US',
        'latitude' => 36.6676,
        'longitude' => -78.3875,
        'approximate' => true,
        'source' => 'ipwhois',
    ],
    [
        'city' => 'Washington',
        'region' => 'District of Columbia',
        'country' => 'United States',
        'countryCode' => 'US',
        'latitude' => 38.9072,
        'longitude' => -77.0369,
        'approximate' => true,
        'source' => 'maxmind_mmdb',
    ]
);
testGetIpInfo(
    'same-country MMDB place conflict keeps provider place',
    $sameCodePlaceConflict['city'] === 'Boydton'
    && $sameCodePlaceConflict['region'] === 'Virginia'
    && $sameCodePlaceConflict['countryCode'] === 'US'
    && abs($sameCodePlaceConflict['latitude'] - 36.6676) < 0.0001
);

$partialCityLocation = supplementLocationCountry(
    [
        'city' => 'London',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'approximate' => true,
        'source' => 'maxmind_mmdb',
    ],
    [
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
    ]
);
testGetIpInfo(
    'city MMDB keeps coordinates and receives country database name/code',
    $partialCityLocation['city'] === 'London'
    && $partialCityLocation['latitude'] === 51.5074
    && $partialCityLocation['country'] === 'United Kingdom'
    && $partialCityLocation['countryCode'] === 'GB'
);

$partialCityWithAsnCountry = supplementLocationCountry(
    [
        'city' => 'London',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'approximate' => true,
        'source' => 'maxmind_mmdb',
    ],
    null
);
$partialCityWithAsnCountry = supplementLocationCountry(
    $partialCityWithAsnCountry,
    [
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
    ]
);
testGetIpInfo(
    'city MMDB can receive paired ASN country fallback',
    $partialCityWithAsnCountry['country'] === 'United Kingdom'
    && $partialCityWithAsnCountry['countryCode'] === 'GB'
);

$earlierProviderLocation = [
    'city' => 'London',
    'region' => 'England',
    'country' => 'United Kingdom',
    'countryCode' => 'GB',
    'latitude' => 51.5074,
    'longitude' => -0.1278,
    'approximate' => true,
    'source' => 'iplocate',
];
$laterProviderLocation = [
    'country' => 'United States',
    'countryCode' => 'US',
    'approximate' => true,
    'source' => 'ipwhois',
];
$earlierPreservedLocation = mergeEarlierProviderLocation(
    $laterProviderLocation,
    $earlierProviderLocation
);
testGetIpInfo(
    'later ISP-only provider does not replace earlier detailed location',
    $earlierPreservedLocation['city'] === 'London'
    && $earlierPreservedLocation['country'] === 'United Kingdom'
    && $earlierPreservedLocation['countryCode'] === 'GB'
    && $earlierPreservedLocation['latitude'] === 51.5074
);

$nameOnlyEarlierProviderLocation = mergeEarlierProviderLocation(
    [
        'country' => 'United States',
        'approximate' => true,
        'source' => 'later-provider',
    ],
    [
        'city' => 'London',
        'country' => 'United Kingdom',
        'approximate' => true,
        'source' => 'earlier-provider',
    ]
);
testGetIpInfo(
    'name-only country conflict preserves earlier provider place',
    $nameOnlyEarlierProviderLocation['city'] === 'London'
    && $nameOnlyEarlierProviderLocation['country'] === 'United Kingdom'
    && !isset($nameOnlyEarlierProviderLocation['countryCode'])
);

$providerWithoutLocalMmdb = mergeProviderResponseWithLocal(null, [
    'processedString' => '128.94.2.134 - Example Networks, US',
    'rawIspInfo' => [
        'ip' => '128.94.2.134',
        'org' => 'Example Networks',
        'as_name' => 'Example Networks',
        'country' => 'US',
        'country_code' => 'US',
        'source' => 'provider',
    ],
    'location' => [
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
        'approximate' => true,
        'source' => 'provider',
    ],
]);
testGetIpInfo(
    'provider formatting is rebuilt when MMDB data is unavailable',
    is_array($providerWithoutLocalMmdb)
    && $providerWithoutLocalMmdb['processedString'] ===
        '128.94.2.134 - Example Networks, GB'
);

$localLondonResponse = [
    'rawIspInfo' => [
        'ip' => '128.94.2.134',
        'city' => 'London',
        'region' => 'England',
        'country' => 'GB',
        'country_name' => 'United Kingdom',
        'org' => 'Local Networks',
        'as_name' => 'Local Networks',
        'source' => 'offline_mmdb',
    ],
    'location' => [
        'city' => 'London',
        'region' => 'England',
        'country' => 'United Kingdom',
        'countryName' => 'United Kingdom',
        'countryCode' => 'GB',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'approximate' => true,
        'source' => 'offline_mmdb',
    ],
];
$liveUsIspWithLocalLondon = normalizeProviderResult('ipwhois', [
    'success' => true,
    'country' => 'United States',
    'country_code' => 'US',
    'connection' => ['org' => 'Example Networks'],
], '128.94.2.134');
$mergedLiveIspWithLocalLondon = mergeProviderResponseWithLocal(
    json_encode($localLondonResponse),
    $liveUsIspWithLocalLondon
);
testGetIpInfo(
    'provider ISP-only response preserves an incompatible detailed local place',
    $mergedLiveIspWithLocalLondon['location']['city'] === 'London'
    && $mergedLiveIspWithLocalLondon['location']['countryCode'] === 'GB'
    && $mergedLiveIspWithLocalLondon['rawIspInfo']['city'] === 'London'
    && $mergedLiveIspWithLocalLondon['rawIspInfo']['country'] === 'GB'
    && $mergedLiveIspWithLocalLondon['rawIspInfo']['org'] === 'Example Networks'
);

$sameCodeProviderLocation = mergeEarlierProviderLocation(
    [
        'city' => 'Washington',
        'region' => 'District of Columbia',
        'country' => 'United States',
        'countryCode' => 'US',
        'latitude' => 38.9072,
        'longitude' => -77.0369,
        'approximate' => true,
        'source' => 'provider-two',
    ],
    [
        'city' => 'Boydton',
        'region' => 'Virginia',
        'country' => 'United States',
        'countryCode' => 'US',
        'latitude' => 36.6676,
        'longitude' => -78.3875,
        'approximate' => true,
        'source' => 'provider-one',
    ]
);
testGetIpInfo(
    'same-country provider place conflict keeps later coherent place',
    $sameCodeProviderLocation['city'] === 'Washington'
    && $sameCodeProviderLocation['region'] === 'District of Columbia'
    && $sameCodeProviderLocation['countryCode'] === 'US'
);

$existingUkLocation = supplementLocationCountry(
    [
        'city' => 'London',
        'country' => 'United Kingdom',
        'approximate' => true,
        'source' => 'maxmind_mmdb',
    ],
    [
        'country' => 'United States',
        'countryCode' => 'US',
    ]
);
testGetIpInfo(
    'partial country name is not paired with unrelated US fallback code',
    $existingUkLocation['country'] === 'United Kingdom'
    && !isset($existingUkLocation['countryCode'])
);

$existingUkLocation = supplementLocationCountry(
    $existingUkLocation,
    [
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
    ]
);
testGetIpInfo(
    'matching partial country name receives matching fallback code',
    $existingUkLocation['country'] === 'United Kingdom'
    && $existingUkLocation['countryCode'] === 'GB'
    && $existingUkLocation['countryName'] === 'United Kingdom'
);

$countryFallback = [
    'as_name' => 'Example Networks',
    'country_name' => 'United States',
    'country_code' => 'US',
];
testGetIpInfo(
    'offline country ASN fallback retains ISP and country',
    normalizeIspName($countryFallback) === 'Example Networks'
    && normalizeApproximateLocation($countryFallback, 'ipinfo_mmdb')['country'] === 'United States'
);

if (class_exists('MaxMind\\Db\\Reader') && is_readable(dirname(__DIR__, 2) . '/backend/country_asn.mmdb')) {
    $offlineFallback = json_decode(
        getIspInfo_ipinfoOfflineDb('128.94.2.134'),
        true
    );
    testGetIpInfo(
        'actual offline country ASN database fallback returns structured metadata',
        is_array($offlineFallback)
        && isset($offlineFallback['processedString'])
        && isset($offlineFallback['rawIspInfo'])
        && isset($offlineFallback['location'])
    );
}

testGetIpInfo(
    'out-of-range loc is rejected',
    normalizeIpInfoCoordinates(['loc' => '91.0,-86.1580']) === null
);

testGetIpInfo(
    'CGNAT and deprecated site-local IPv6 bypass providers',
    !isPublicIpAddress('100.64.0.1')
    && !isPublicIpAddress('fec0::1')
);

testGetIpInfo(
    'public IP remains provider eligible',
    isPublicIpAddress('128.94.2.134')
);

$ipv6Candidate = normalizeCandidateIp('2001:4860:4860::ABCD');
testGetIpInfo(
    'IPv6 candidates are canonicalized',
    $ipv6Candidate === '2001:4860:4860::abcd'
);
testGetIpInfo(
    'exact IPv6 trusted addresses compare by packed value',
    isIpInCidr('2001:4860:4860::abcd', '2001:4860:4860::ABCD')
);

$trustedProxyBackup = [
    'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? null,
    'HTTP_X_FORWARDED_FOR' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
    'HTTP_CLIENT_IP' => $_SERVER['HTTP_CLIENT_IP'] ?? null,
    'HTTP_X_REAL_IP' => $_SERVER['HTTP_X_REAL_IP'] ?? null,
    'HTTP_CF_CONNECTING_IPV6' => $_SERVER['HTTP_CF_CONNECTING_IPV6'] ?? null,
    'TRUSTED_PROXIES' => getenv('TRUSTED_PROXIES'),
    'TRUSTED_PROXY_IPS' => getenv('TRUSTED_PROXY_IPS'),
];
putenv('TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12');
unset(
    $_SERVER['HTTP_CLIENT_IP'],
    $_SERVER['HTTP_X_REAL_IP'],
    $_SERVER['HTTP_CF_CONNECTING_IPV6']
);
$_SERVER['REMOTE_ADDR'] = '10.1.2.3';
$_SERVER['HTTP_X_FORWARDED_FOR'] =
    '198.51.100.10, 203.0.113.20, 172.18.0.5, 10.9.0.4';
testGetIpInfo(
    'trusted proxy chain selects the first untrusted hop from the right',
    getClientIp() === '203.0.113.20'
);
putenv('TRUSTED_PROXIES=2001:4860:4860::ABCD');
$_SERVER['REMOTE_ADDR'] = '2001:4860:4860::abcd';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8::1234';
testGetIpInfo(
    'canonical IPv6 exact trusted proxy forwarding is honored',
    getClientIp() === '2001:db8::1234'
);
putenv('TRUSTED_PROXIES=');
putenv('TRUSTED_PROXY_IPS=');
$_SERVER['REMOTE_ADDR'] = '10.1.2.3';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.30, 203.0.113.31';
testGetIpInfo(
    'unset trust accepts XFF from an implicit private peer',
    getClientIp() === '203.0.113.31'
);
$_SERVER['REMOTE_ADDR'] = '::ffff:10.1.2.3';
$_SERVER['HTTP_X_FORWARDED_FOR'] =
    '::ffff:198.51.100.32, ::ffff:203.0.113.33';
testGetIpInfo(
    'IPv4-mapped proxy and XFF addresses are normalized right-to-left',
    getClientIp() === '203.0.113.33'
);
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
$_SERVER['HTTP_CLIENT_IP'] = '198.51.100.33';
$_SERVER['HTTP_X_REAL_IP'] = '198.51.100.34';
$_SERVER['HTTP_CF_CONNECTING_IPV6'] = '2001:db8::35';
testGetIpInfo(
    'implicit private peer does not authorize alternate forwarding headers',
    getClientIp() === '10.1.2.3'
);
unset(
    $_SERVER['HTTP_CLIENT_IP'],
    $_SERVER['HTTP_X_REAL_IP'],
    $_SERVER['HTTP_CF_CONNECTING_IPV6']
);
putenv('TRUSTED_PROXIES=');
$_SERVER['REMOTE_ADDR'] = '203.0.113.40';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.41';
testGetIpInfo(
    'public direct peer does not authorize forwarding without explicit trust',
    getClientIp() === '203.0.113.40'
);
putenv('TRUSTED_PROXIES=203.0.113.40');
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
$_SERVER['HTTP_X_REAL_IP'] = '198.51.100.42';
testGetIpInfo(
    'explicit public trusted peer authorizes alternate forwarding headers',
    getClientIp() === '198.51.100.42'
);
foreach ($trustedProxyBackup as $key => $value) {
    if ($key === 'TRUSTED_PROXIES' || $key === 'TRUSTED_PROXY_IPS') {
        if ($value === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $value);
        }
        continue;
    }
    if ($value === null) {
        unset($_SERVER[$key]);
    } else {
        $_SERVER[$key] = $value;
    }
}

$providerResult = normalizeProviderResult('ipwhois', [
    'success' => true,
    'city' => 'Boydton',
    'region' => 'Virginia',
    'country' => 'United States',
    'country_code' => 'US',
    'latitude' => 36.66764,
    'longitude' => -78.38754,
    'connection' => ['org' => 'Microsoft Corporation'],
], '128.94.2.134');
testGetIpInfo(
    'provider result is normalized and coordinates are rounded',
    is_array($providerResult)
    && $providerResult['location']['city'] === 'Boydton'
    && $providerResult['location']['latitude'] === 36.668
    && $providerResult['location']['longitude'] === -78.388
    && $providerResult['location']['source'] === 'ipwhois'
);
testGetIpInfo(
    'provider result does not retain raw provider payload',
    is_array($providerResult)
    && !isset($providerResult['rawIspInfo']['success'])
    && isset($providerResult['rawIspInfo']['source'])
);

$iplocateProviderResult = normalizeProviderResult('iplocate', [
    'asn' => ['name' => 'Microsoft Corporation'],
    'city' => 'Boydton',
    'subdivision' => 'Virginia',
    'country_name' => 'United States',
    'country_code' => 'US',
    'latitude' => 36.66764,
    'longitude' => -78.38754,
], '128.94.2.134');
testGetIpInfo(
    'IPLocate asn.name is retained as ISP',
    is_array($iplocateProviderResult)
    && $iplocateProviderResult['rawIspInfo']['org'] === 'Microsoft Corporation'
    && $iplocateProviderResult['rawIspInfo']['as_name'] === 'Microsoft Corporation'
);

testGetIpInfo(
    'bare ASN values are rejected as ISP names',
    normalizeIspName(['asn' => '8075']) === null
    && normalizeIspName(['asn' => 'AS8075']) === null
    && normalizeIspName(['organization' => 'ASN 8075']) === null
);
$bareAsnProviderResult = normalizeProviderResult('freeipapi', [
    'asn' => 8075,
    'cityName' => 'Redmond',
    'regionName' => 'Washington',
    'countryName' => 'United States',
    'countryCode' => 'US',
    'latitude' => 47.6740,
    'longitude' => -122.1215,
], '128.94.2.134');
testGetIpInfo(
    'bare ASN provider identifier preserves location without ISP',
    is_array($bareAsnProviderResult)
    && $bareAsnProviderResult['location']['city'] === 'Redmond'
    && $bareAsnProviderResult['location']['countryCode'] === 'US'
    && !isset($bareAsnProviderResult['rawIspInfo']['org'])
    && !isset($bareAsnProviderResult['rawIspInfo']['as_name'])
);

$builtInRegistry = getBuiltInIpProviderRegistry();
$builtInIpinfo = array_values(array_filter(
    $builtInRegistry['providers'],
    function ($provider) {
        return ($provider['id'] ?? '') === 'ipinfo' &&
            ($provider['enabled'] ?? false) === true;
    }
));
testGetIpInfo(
    'missing provider registry has built-in IPinfo fallback',
    is_array($builtInIpinfo)
    && count($builtInIpinfo) === 1
);
putenv('IP_PROVIDER_REGISTRY_FILE=/definitely/missing/librespeed-ip-providers.json');
$installedRegistry = loadIpProviderRegistry();
testGetIpInfo(
    'explicit missing provider registry fails closed',
    is_array($installedRegistry)
    && isset($installedRegistry['providers'])
    && count($installedRegistry['providers']) === 0
);
putenv('IP_PROVIDER_REGISTRY_FILE=');
$automaticRegistry = loadIpProviderRegistry();
testGetIpInfo(
    'unset provider registry keeps backend install fallback',
    is_array($automaticRegistry)
    && is_readable(dirname(__DIR__, 2) . '/backend/ip-providers.json')
    && count(array_filter(
        $automaticRegistry['providers'],
        function ($provider) {
            return ($provider['enabled'] ?? false) === true;
        }
    )) >= 1
);

$invalidRegistryPaths = [];
$malformedRegistryPath = tempnam(
    sys_get_temp_dir(),
    'librespeed-malformed-registry-'
);
file_put_contents($malformedRegistryPath, '{"providers":');
$invalidRegistryPaths['malformed'] = $malformedRegistryPath;
$missingProvidersRegistryPath = tempnam(
    sys_get_temp_dir(),
    'librespeed-incomplete-registry-'
);
file_put_contents($missingProvidersRegistryPath, json_encode(['enabled' => true]));
$invalidRegistryPaths['missing providers'] = $missingProvidersRegistryPath;
$unreadableRegistryPath = tempnam(
    sys_get_temp_dir(),
    'librespeed-unreadable-registry-'
);
file_put_contents($unreadableRegistryPath, json_encode([
    'providers' => [[
        'id' => 'must-not-run',
        'name' => 'Must Not Run',
        'url_template' => 'https://unreadable.invalid/{ip}',
        'normalizer' => 'ipinfo',
        'enabled' => true,
    ]],
]));
chmod($unreadableRegistryPath, 0000);
$invalidRegistryPaths['unreadable'] = $unreadableRegistryPath;
$invalidRegistryPaths['missing'] =
    '/definitely/missing/librespeed-ip-providers.json';
$explicitRegistryHttpCalls = 0;
$GLOBALS['getIP_provider_http_get'] = function () use (&$explicitRegistryHttpCalls) {
    $explicitRegistryHttpCalls++;
    return null;
};
$GLOBALS['getIP_offline_lookup'] = function () {
    return null;
};
$explicitRegistryOffset = 0;
foreach ($invalidRegistryPaths as $label => $registryPath) {
    putenv('IP_PROVIDER_REGISTRY_FILE=' . $registryPath);
    $clearProviderCache();
    $explicitRegistry = loadIpProviderRegistry();
    getIspInfoProviderFallback(
        '128.94.3.' . (10 + $explicitRegistryOffset)
    );
    testGetIpInfo(
        'explicit ' . $label . ' registry disables external providers',
        count($explicitRegistry['providers'] ?? []) === 0
    );
    $explicitRegistryOffset++;
}
testGetIpInfo(
    'explicit invalid registry paths never make provider HTTP calls',
    $explicitRegistryHttpCalls === 0
);
unset($GLOBALS['getIP_provider_http_get'], $GLOBALS['getIP_offline_lookup']);
chmod($unreadableRegistryPath, 0600);
@unlink($malformedRegistryPath);
@unlink($missingProvidersRegistryPath);
@unlink($unreadableRegistryPath);
putenv('IP_PROVIDER_REGISTRY_FILE=');
$clearProviderCache();

$automaticRegistryMissing = tempnam(
    sys_get_temp_dir(),
    'librespeed-missing-automatic-registry-'
);
@unlink($automaticRegistryMissing);
$automaticRegistryFile = tempnam(
    sys_get_temp_dir(),
    'librespeed-automatic-registry-'
);
$automaticRegistryWritten = file_put_contents(
    $automaticRegistryFile,
    json_encode([
        'provider_timeout_seconds' => 3.25,
        'max_attempts' => 1,
        'providers' => [
            [
                'id' => 'automatic-first',
                'name' => 'Automatic First',
                'url_template' => 'https://root-first.invalid/{ip}',
                'normalizer' => 'ipinfo',
                'enabled' => false,
            ],
            [
                'id' => 'automatic-second',
                'name' => 'Automatic Second',
                'url_template' => 'https://root-second.invalid/{ip}',
                'normalizer' => 'ipwhois',
                'enabled' => true,
            ],
        ],
    ])
) !== false;
$automaticPreferredRegistry = loadIpProviderRegistry([
    $automaticRegistryMissing,
    $automaticRegistryFile,
]);
testGetIpInfo(
    'automatic registry skips a missing candidate and uses the next file',
    $automaticRegistryWritten
    && is_array($automaticPreferredRegistry)
    && $automaticPreferredRegistry['provider_timeout_seconds'] === 3.25
    && $automaticPreferredRegistry['max_attempts'] === 1
    && $automaticPreferredRegistry['providers'][0]['id'] ===
        'automatic-first'
    && $automaticPreferredRegistry['providers'][0]['enabled'] === false
);
@unlink($automaticRegistryFile);

$missingOriginalRegistryTest = tempnam(
    sys_get_temp_dir(),
    'librespeed-missing-original-registry-'
);
@unlink($missingOriginalRegistryTest);
file_put_contents($missingOriginalRegistryTest, '{}');
restoreGetIpTestFile(
    $missingOriginalRegistryTest,
    false,
    null,
    null
);
testGetIpInfo(
    'missing original provider registry restores to absent, not empty',
    !file_exists($missingOriginalRegistryTest)
);

$serverLocationRestoreTest = tempnam(
    sys_get_temp_dir(),
    'librespeed-server-location-restore-'
);
$serverLocationOriginalContents =
    "<?php\n\n\$serverLoc = '39.7684,-86.1580';\n";
file_put_contents(
    $serverLocationRestoreTest,
    $serverLocationOriginalContents
);
chmod($serverLocationRestoreTest, 0640);
file_put_contents(
    $serverLocationRestoreTest,
    "<?php\n\n\$serverLoc = '0,0';\n"
);
chmod($serverLocationRestoreTest, 0600);
restoreGetIpTestFile(
    $serverLocationRestoreTest,
    true,
    $serverLocationOriginalContents,
    0640
);
testGetIpInfo(
    'server-location fixture content and mode restore correctly',
    file_get_contents($serverLocationRestoreTest) ===
        $serverLocationOriginalContents
    && (fileperms($serverLocationRestoreTest) & 0777) === 0640
);
@unlink($serverLocationRestoreTest);

$validRegistryProvider = [
    'id' => 'validator',
    'name' => 'Validator Provider',
    'url_template' => 'https://validator.invalid/{ip}',
    'normalizer' => 'ipwhois',
    'enabled' => true,
];
$validRegistry = [
    'provider_timeout_seconds' => 1.5,
    'max_attempts' => 2,
    'positive_cache_ttl_seconds' => 60,
    'negative_cache_ttl_seconds' => 30,
    'cooldown_seconds' => 10,
    'providers' => [$validRegistryProvider],
];
testGetIpInfo(
    'valid provider registry passes shared validation',
    is_array(validateIpProviderRegistry($validRegistry))
    && is_array(validateIpProviderRegistry(array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['server_location_url' =>
                'https://validator.invalid/server-location']
        )]]
    )))
);
$invalidProviderRegistries = [
    'provider id array' => array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['id' => []]
        )]]
    ),
    'invalid enabled value' => array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['enabled' => 'true']
        )]]
    ),
    'non-HTTPS provider URL' => array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['url_template' => 'http://validator.invalid/{ip}']
        )]]
    ),
    'provider URL without IP placeholder' => array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['url_template' => 'https://validator.invalid/lookup']
        )]]
    ),
    'provider URL whitespace' => array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['url_template' => 'https://validator.invalid/{ip} now']
        )]]
    ),
    'non-HTTPS server location URL' => array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['server_location_url' =>
                'http://validator.invalid/server-location']
        )]]
    ),
    'server location URL whitespace' => array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['server_location_url' =>
                'https://validator.invalid/server location']
        )]]
    ),
    'duplicate provider IDs' => array_replace(
        $validRegistry,
        ['providers' => [
            $validRegistryProvider,
            $validRegistryProvider,
        ]]
    ),
    'empty API key environment name' => array_replace(
        $validRegistry,
        ['providers' => [array_replace(
            $validRegistryProvider,
            ['api_key_env' => '']
        )]]
    ),
    'provider timeout below range' => array_replace(
        $validRegistry,
        ['provider_timeout_seconds' => 0.01]
    ),
    'provider timeout above range' => array_replace(
        $validRegistry,
        ['provider_timeout_seconds' => 11]
    ),
    'max attempts below range' => array_replace(
        $validRegistry,
        ['max_attempts' => 0]
    ),
    'max attempts above range' => array_replace(
        $validRegistry,
        ['max_attempts' => 9]
    ),
    'positive cache TTL below range' => array_replace(
        $validRegistry,
        ['positive_cache_ttl_seconds' => 0]
    ),
    'negative cache TTL type' => array_replace(
        $validRegistry,
        ['negative_cache_ttl_seconds' => '30']
    ),
    'cooldown below range' => array_replace(
        $validRegistry,
        ['cooldown_seconds' => 0]
    ),
];
foreach ($invalidProviderRegistries as $name => $invalidRegistry) {
    testGetIpInfo(
        $name . ' is rejected',
        validateIpProviderRegistry($invalidRegistry) === null
    );
}

$invalidAutomaticRegistryFile = tempnam(
    sys_get_temp_dir(),
    'librespeed-invalid-automatic-registry-'
);
$invalidAutomaticFallbackFile = tempnam(
    sys_get_temp_dir(),
    'librespeed-valid-after-invalid-registry-'
);
$invalidAutomaticRegistryWritten = file_put_contents(
    $invalidAutomaticRegistryFile,
    json_encode(array_replace($validRegistry, [
        'providers' => [array_replace(
            $validRegistryProvider,
            ['enabled' => 'yes']
        )],
    ]))
) !== false;
file_put_contents(
    $invalidAutomaticFallbackFile,
    json_encode($validRegistry)
);
$automaticRegistryCandidates = [
    $invalidAutomaticRegistryFile,
    $invalidAutomaticFallbackFile,
];
$automaticRegistryHttpCalls = 0;
$GLOBALS['getIP_provider_http_get'] = function () use (&$automaticRegistryHttpCalls) {
    $automaticRegistryHttpCalls++;
    return null;
};
$GLOBALS['getIP_offline_lookup'] = function () {
    return json_encode([
        'processedString' => '128.94.4.10 - Offline Networks, US',
        'rawIspInfo' => [
            'ip' => '128.94.4.10',
            'org' => 'Offline Networks',
            'as_name' => 'Offline Networks',
            'country' => 'US',
            'country_code' => 'US',
            'source' => 'offline_mmdb',
        ],
        'location' => [
            'country' => 'United States',
            'countryName' => 'United States',
            'countryCode' => 'US',
            'approximate' => true,
            'source' => 'offline_mmdb',
        ],
    ]);
};
$clearProviderCache();
$invalidAutomaticRegistry = loadIpProviderRegistry(
    $automaticRegistryCandidates
);
$invalidAutomaticFallback = json_decode(
    getIspInfoProviderFallback(
        '128.94.4.10',
        null,
        $automaticRegistryCandidates
    ),
    true
);
unset($GLOBALS['getIP_provider_http_get'], $GLOBALS['getIP_offline_lookup']);
$clearProviderCache();
@unlink($invalidAutomaticRegistryFile);
@unlink($invalidAutomaticFallbackFile);
testGetIpInfo(
    'invalid automatic registry fails closed while retaining offline fallback',
    $invalidAutomaticRegistryWritten
    && is_array($invalidAutomaticRegistry)
    && count($invalidAutomaticRegistry['providers']) === 0
    && $automaticRegistryHttpCalls === 0
    && is_array($invalidAutomaticFallback)
    && $invalidAutomaticFallback['rawIspInfo']['org'] === 'Offline Networks'
    && $invalidAutomaticFallback['location']['countryCode'] === 'US'
);

$policyRegistryPath = tempnam(
    sys_get_temp_dir(),
    'librespeed-policy-registry-'
);
$policyProvider = [
    'id' => 'ipinfo',
    'name' => 'Policy IPinfo',
    'url_template' => 'https://policy-a.invalid/{ip}',
    'normalizer' => 'ipinfo',
    'api_key_env' => 'IPINFO_APIKEY',
    'enabled' => true,
];
$policySecondaryProvider = [
    'id' => 'policy-secondary',
    'name' => 'Policy Secondary',
    'url_template' => 'https://policy-secondary.invalid/{ip}',
    'normalizer' => 'ipwhois',
    'enabled' => false,
];
$policyRegistries = [
    [
        'provider_timeout_seconds' => 0.2,
        'max_attempts' => 2,
        'positive_cache_ttl_seconds' => 60,
        'negative_cache_ttl_seconds' => 60,
        'cooldown_seconds' => 60,
        'providers' => [$policyProvider, $policySecondaryProvider],
    ],
    [
        'provider_timeout_seconds' => 0.2,
        'max_attempts' => 2,
        'positive_cache_ttl_seconds' => 60,
        'negative_cache_ttl_seconds' => 60,
        'cooldown_seconds' => 60,
        'providers' => [
            array_replace($policyProvider, [
                'url_template' => 'https://policy-b.invalid/{ip}',
            ]),
            $policySecondaryProvider,
        ],
    ],
    [
        'provider_timeout_seconds' => 0.2,
        'max_attempts' => 2,
        'positive_cache_ttl_seconds' => 60,
        'negative_cache_ttl_seconds' => 60,
        'cooldown_seconds' => 60,
        'providers' => [
            $policySecondaryProvider,
            array_replace($policyProvider, [
                'url_template' => 'https://policy-b.invalid/{ip}',
            ]),
        ],
    ],
    [
        'provider_timeout_seconds' => 0.2,
        'max_attempts' => 2,
        'positive_cache_ttl_seconds' => 60,
        'negative_cache_ttl_seconds' => 60,
        'cooldown_seconds' => 60,
        'providers' => [
            array_replace($policySecondaryProvider, ['enabled' => true]),
            array_replace($policyProvider, [
                'url_template' => 'https://policy-b.invalid/{ip}',
            ]),
        ],
    ],
];
putenv('IP_PROVIDER_REGISTRY_FILE=' . $policyRegistryPath);
putenv('IPINFO_APIKEY=');
$populatePolicyCaches = function () use ($providerResult) {
    setPositiveProviderCache('203.0.113.50', $providerResult);
    setNegativeProviderCache('198.51.100.50');
    setProviderCooldown('ipinfo');
};
$assertPolicyCachesInvalid = function ($name) use ($providerCacheAvailable) {
    if (!$providerCacheAvailable) {
        return;
    }
    testGetIpInfo(
        $name,
        getPositiveProviderCache('203.0.113.50') === null
        && !getNegativeProviderCache('198.51.100.50')
        && !isProviderCoolingDown('ipinfo')
    );
};
$policyTransitions = [
    'provider URL change invalidates every cache section',
    'provider order change invalidates every cache section',
    'provider enablement change invalidates every cache section',
];
foreach ($policyTransitions as $index => $transitionName) {
    file_put_contents(
        $policyRegistryPath,
        json_encode($policyRegistries[$index])
    );
    $clearProviderCache();
    $populatePolicyCaches();
    file_put_contents(
        $policyRegistryPath,
        json_encode($policyRegistries[$index + 1])
    );
    $assertPolicyCachesInvalid($transitionName);
}

$offlinePolicyFile = tempnam(
    sys_get_temp_dir(),
    'librespeed-offline-policy-'
);
$otherOfflinePolicyFile = tempnam(
    sys_get_temp_dir(),
    'librespeed-offline-policy-other-'
);
file_put_contents($offlinePolicyFile, 'a');
file_put_contents($otherOfflinePolicyFile, 'a');
putenv('IPINFO_ASN_DB=' . $offlinePolicyFile);
$clearProviderCache();
$populatePolicyCaches();
putenv('IPINFO_ASN_DB=' . $otherOfflinePolicyFile);
$assertPolicyCachesInvalid(
    'offline database path change invalidates every cache section'
);
$clearProviderCache();
$populatePolicyCaches();
file_put_contents($otherOfflinePolicyFile, 'changed-size');
clearstatcache(true, $otherOfflinePolicyFile);
$assertPolicyCachesInvalid(
    'offline database file state change invalidates every cache section'
);

putenv('IPINFO_APIKEY=');
$clearProviderCache();
$populatePolicyCaches();
putenv('IPINFO_APIKEY=policy-secret');
if ($providerCacheAvailable) {
    testGetIpInfo(
        'API key change invalidates every cache section',
        getPositiveProviderCache('203.0.113.50') === null
        && !getNegativeProviderCache('198.51.100.50')
        && !isProviderCoolingDown('ipinfo')
    );
}
$clearProviderCache();
$populatePolicyCaches();
if ($providerCacheAvailable) {
    $policyCacheJson = file_get_contents(IP_PROVIDER_CACHE_FILE);
    testGetIpInfo(
        'provider cache policy never stores API-key material',
        is_string($policyCacheJson)
        && strpos($policyCacheJson, 'policy-secret') === false
        && strpos($policyCacheJson, '"policy":') !== false
    );
}

putenv('IPINFO_APIKEY=');
putenv('IPINFO_ASN_DB=');
putenv('IP_PROVIDER_REGISTRY_FILE=');
@unlink($offlinePolicyFile);
@unlink($otherOfflinePolicyFile);
@unlink($policyRegistryPath);
$clearProviderCache();

$providerRegistryTestFile = tempnam(
    sys_get_temp_dir(),
    'librespeed-provider-registry-test-'
);
file_put_contents($providerRegistryTestFile, json_encode([
    'provider_timeout_seconds' => 0.2,
    'max_attempts' => 2,
    'positive_cache_ttl_seconds' => 60,
    'negative_cache_ttl_seconds' => 60,
    'cooldown_seconds' => 60,
    'providers' => [
        [
            'id' => 'missing-record-test',
            'name' => 'Missing Record Test',
            'url_template' => 'https://provider-test.invalid/{ip}',
            'normalizer' => 'ipwhois',
            'enabled' => true,
        ],
    ],
]));
putenv('IP_PROVIDER_REGISTRY_FILE=' . $providerRegistryTestFile);
$clearProviderCache();
$providerMissRequests = [];
$GLOBALS['getIP_provider_http_get'] = function ($url) use (&$providerMissRequests) {
    $providerMissRequests[] = $url;
    if (strpos($url, '128.94.2.134') !== false) {
        return '{}';
    }
    return json_encode([
        'success' => true,
        'country' => 'United States',
        'country_code' => 'US',
        'connection' => ['org' => 'Example Networks'],
    ]);
};
getIspInfoProviderFallback('128.94.2.134');
getIspInfoProviderFallback('128.94.2.135');
testGetIpInfo(
    'provider record miss is scoped to one IP',
    count($providerMissRequests) === 2
    && !isProviderCoolingDown('missing-record-test')
);

$clearProviderCache();
$GLOBALS['getIP_provider_http_get'] = function () {
    return null;
};
getIspInfoProviderFallback('128.94.2.136');
testGetIpInfo(
    'provider transport failure sets provider-wide cooldown',
    $providerCacheAvailable
        ? isProviderCoolingDown('missing-record-test')
        : !isProviderCoolingDown('missing-record-test')
);

$clearProviderCache();
$GLOBALS['getIP_provider_http_get'] = function () {
    return json_encode(['status' => 429, 'message' => 'Too Many Requests']);
};
getIspInfoProviderFallback('128.94.2.137');
testGetIpInfo(
    'provider rate-limit failure sets provider-wide cooldown',
    $providerCacheAvailable
        ? isProviderCoolingDown('missing-record-test')
        : !isProviderCoolingDown('missing-record-test')
);
unset($GLOBALS['getIP_provider_http_get']);

file_put_contents($providerRegistryTestFile, json_encode([
    'provider_timeout_seconds' => 0.2,
    'max_attempts' => 3,
    'positive_cache_ttl_seconds' => 60,
    'negative_cache_ttl_seconds' => 60,
    'cooldown_seconds' => 60,
    'providers' => [
        [
            'id' => 'location-country',
            'name' => 'Location Country',
            'url_template' => 'https://provider-country.test/{ip}',
            'normalizer' => 'ipinfo',
            'enabled' => true,
        ],
        [
            'id' => 'location-detail',
            'name' => 'Location Detail',
            'url_template' => 'https://provider-detail.test/{ip}',
            'normalizer' => 'freeipapi',
            'enabled' => true,
        ],
        [
            'id' => 'location-isp',
            'name' => 'Location ISP',
            'url_template' => 'https://provider-isp.test/{ip}',
            'normalizer' => 'ipwhois',
            'enabled' => true,
        ],
    ],
]));
$clearProviderCache();
$GLOBALS['getIP_provider_http_get'] = function ($url) {
    if (strpos($url, 'provider-country.test') !== false) {
        return json_encode([
            'country' => 'United States',
        ]);
    }
    if (strpos($url, 'provider-detail.test') !== false) {
        return json_encode([
            'asn' => 64512,
            'cityName' => 'Redmond',
            'regionName' => 'Washington',
            'countryName' => 'United States',
            'countryCode' => 'US',
            'latitude' => 47.674,
            'longitude' => -122.1215,
        ]);
    }
    return json_encode([
        'success' => true,
        'country' => 'United States',
        'country_code' => 'US',
        'connection' => ['org' => 'Example Networks'],
    ]);
};
$mergedProviderLocationResponse = json_decode(
    getIspInfoProviderFallback('128.94.2.138'),
    true
);
testGetIpInfo(
    'later compatible location-only provider completes retained location',
    is_array($mergedProviderLocationResponse)
    && $mergedProviderLocationResponse['location']['city'] === 'Redmond'
    && $mergedProviderLocationResponse['location']['region'] === 'Washington'
    && $mergedProviderLocationResponse['location']['countryCode'] === 'US'
    && abs($mergedProviderLocationResponse['location']['latitude'] - 47.674) < 0.0001
    && abs($mergedProviderLocationResponse['location']['longitude'] + 122.122) < 0.0001
);

file_put_contents($providerRegistryTestFile, json_encode([
    'provider_timeout_seconds' => 0.2,
    'max_attempts' => 1,
    'positive_cache_ttl_seconds' => 60,
    'negative_cache_ttl_seconds' => 60,
    'cooldown_seconds' => 60,
    'providers' => [
        [
            'id' => 'complete-local-live',
            'name' => 'Complete Local Live',
            'url_template' => 'https://provider-live.test/{ip}',
            'normalizer' => 'ipwhois',
            'enabled' => true,
        ],
    ],
]));
$completeOfflineResponse = json_encode(rebuildIpInfoResponse([
    'rawIspInfo' => [
        'ip' => '128.94.2.139',
        'city' => 'London',
        'region' => 'England',
        'country' => 'GB',
        'country_code' => 'GB',
        'org' => 'Offline Networks',
        'as_name' => 'Offline Networks',
        'source' => 'offline_mmdb',
    ],
    'location' => [
        'city' => 'London',
        'region' => 'England',
        'country' => 'United Kingdom',
        'countryName' => 'United Kingdom',
        'countryCode' => 'GB',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'approximate' => true,
        'source' => 'offline_mmdb',
    ],
], '128.94.2.139'));
$GLOBALS['getIP_offline_lookup'] = function () use ($completeOfflineResponse) {
    return $completeOfflineResponse;
};
$clearProviderCache();
$GLOBALS['getIP_provider_http_get'] = function () {
    return json_encode([
        'success' => true,
        'city' => 'Boydton',
        'region' => 'Virginia',
        'country' => 'United States',
        'country_code' => 'US',
        'latitude' => 36.66764,
        'longitude' => -78.38754,
        'connection' => ['org' => 'Live Networks'],
    ]);
};
$liveOverCompleteLocal = json_decode(
    getIspInfoProviderFallback('128.94.2.139'),
    true
);
testGetIpInfo(
    'enabled live provider wins over a complete offline record',
    is_array($liveOverCompleteLocal)
    && $liveOverCompleteLocal['location']['city'] === 'Boydton'
    && $liveOverCompleteLocal['location']['source'] === 'ipwhois'
    && $liveOverCompleteLocal['rawIspInfo']['org'] === 'Live Networks'
);
$clearProviderCache();
$GLOBALS['getIP_provider_http_get'] = function () {
    return null;
};
$completeLocalFallback = json_decode(
    getIspInfoProviderFallback('128.94.2.140'),
    true
);
testGetIpInfo(
    'complete offline record survives provider failure',
    is_array($completeLocalFallback)
    && $completeLocalFallback['location']['city'] === 'London'
    && $completeLocalFallback['location']['source'] === 'offline_mmdb'
    && $completeLocalFallback['rawIspInfo']['org'] === 'Offline Networks'
);

$serverLocationTestFile = tempnam(
    sys_get_temp_dir(),
    'librespeed-server-location-'
);
@unlink($serverLocationTestFile);
file_put_contents($providerRegistryTestFile, json_encode([
    'provider_timeout_seconds' => 0.37,
    'max_attempts' => 1,
    'positive_cache_ttl_seconds' => 60,
    'negative_cache_ttl_seconds' => 60,
    'cooldown_seconds' => 60,
    'providers' => [$ipinfoProvider],
]));
$clearProviderCache();
$_GET['distance'] = 'km';
$serverLocationLookups = 0;
$serverLocationTimeout = null;
$serverLocationUrl = null;
$GLOBALS['getIP_http_get'] = function ($url, $timeoutSeconds) use (
    &$serverLocationLookups,
    &$serverLocationTimeout,
    &$serverLocationUrl
) {
    $serverLocationLookups++;
    $serverLocationTimeout = $timeoutSeconds;
    $serverLocationUrl = $url;
    return json_encode(['loc' => '39.7684,-86.1580']);
};
$distanceFallbackResponse = json_decode(
    getIspInfoProviderFallback(
        '128.94.2.141',
        $serverLocationTestFile
    ),
    true
);
testGetIpInfo(
    'provider fallback finalizes distance with one server lookup',
    is_array($distanceFallbackResponse)
    && $serverLocationLookups === 1
    && abs($serverLocationTimeout - 0.37) < 0.0001
    && $serverLocationUrl === 'https://ipinfo.io/json'
    && preg_match(
        '/\([^)]+ km\)$/',
        $distanceFallbackResponse['processedString']
    ) === 1
);
unset($_GET['distance'], $GLOBALS['getIP_http_get']);
unset($GLOBALS['getIP_offline_lookup']);

unset($GLOBALS['getIP_provider_http_get']);
putenv('IP_PROVIDER_REGISTRY_FILE=');
@unlink($providerRegistryTestFile);
$clearProviderCache();

$distanceOnlyResponse = [
    'processedString' => '128.94.2.134 - Example Networks, GB',
    'rawIspInfo' => ['source' => 'offline_mmdb'],
    'location' => [
        'city' => 'London',
        'country' => 'United Kingdom',
        'countryCode' => 'GB',
        'latitude' => 51.5074,
        'longitude' => -0.1278,
        'approximate' => true,
        'source' => 'offline_mmdb',
    ],
];
@unlink($serverLocationTestFile);
$_GET['distance'] = 'km';
$blockedServerLocationLookups = 0;
$GLOBALS['getIP_http_get'] = function () use (&$blockedServerLocationLookups) {
    $blockedServerLocationLookups++;
    return json_encode(['loc' => '39.7684,-86.1580']);
};
$zeroProviderRegistry = ['provider_timeout_seconds' => 0.37, 'providers' => []];
$disabledIpinfoRegistry = [
    'provider_timeout_seconds' => 0.37,
    'providers' => [[
        'id' => 'ipinfo',
        'name' => 'Disabled IPinfo',
        'url_template' => 'https://ipinfo.io/{ip}/json',
        'normalizer' => 'ipinfo',
        'enabled' => false,
    ]],
];
$zeroProviderDistance = finalizeIpInfoDistance(
    $distanceOnlyResponse,
    $zeroProviderRegistry,
    $serverLocationTestFile
);
$disabledIpinfoDistance = finalizeIpInfoDistance(
    $distanceOnlyResponse,
    $disabledIpinfoRegistry,
    $serverLocationTestFile
);
testGetIpInfo(
    'distance lookup is omitted without an enabled IPinfo provider',
    $blockedServerLocationLookups === 0
    && !preg_match(
        '/\([^)]+ km\)$/',
        $zeroProviderDistance['processedString']
    )
    && !preg_match(
        '/\([^)]+ km\)$/',
        $disabledIpinfoDistance['processedString']
    )
);

@file_put_contents(
    $serverLocationTestFile,
    "<?php\n\n\$serverLoc = '39.7684,-86.1580';\n"
);
$distanceResponse = finalizeIpInfoDistance(
    $distanceOnlyResponse,
    $zeroProviderRegistry,
    $serverLocationTestFile
);
testGetIpInfo(
    'cached server location is reused without an enabled provider',
    is_string($distanceResponse['processedString'])
    && preg_match('/\([^)]+ km\)$/', $distanceResponse['processedString']) === 1
    && $blockedServerLocationLookups === 0
);

@unlink($serverLocationTestFile);
$customServerLocationUrl = null;
$customServerLocationTimeout = null;
$GLOBALS['getIP_http_get'] = function ($url, $timeoutSeconds) use (
    &$customServerLocationUrl,
    &$customServerLocationTimeout
) {
    $customServerLocationUrl = $url;
    $customServerLocationTimeout = $timeoutSeconds;
    return json_encode(['loc' => '39.7684,-86.1580']);
};
putenv('IPINFO_APIKEY=custom-server-secret');
$customServerRegistry = [
    'provider_timeout_seconds' => 0.61,
    'providers' => [[
        'id' => 'ipinfo',
        'name' => 'Custom IPinfo',
        'url_template' => 'https://client.example.test/{ip}',
        'server_location_url' =>
            'https://server.example.test/location?format=json',
        'normalizer' => 'ipinfo',
        'api_key_env' => 'IPINFO_APIKEY',
        'enabled' => true,
    ]],
];
$customServerDistance = finalizeIpInfoDistance(
    $distanceOnlyResponse,
    $customServerRegistry,
    $serverLocationTestFile
);
testGetIpInfo(
    'custom approved IPinfo server endpoint receives token and timeout',
    is_array(validateIpProviderRegistry($customServerRegistry))
    && is_string($customServerDistance['processedString'])
    && preg_match(
        '/\([^)]+ km\)$/',
        $customServerDistance['processedString']
    ) === 1
    && $customServerLocationUrl ===
        'https://server.example.test/location?format=json' .
        '&token=custom-server-secret'
    && abs($customServerLocationTimeout - 0.61) < 0.0001
);

@unlink($serverLocationTestFile);
$customWithoutEndpointCalls = 0;
$GLOBALS['getIP_http_get'] = function () use (&$customWithoutEndpointCalls) {
    $customWithoutEndpointCalls++;
    return json_encode(['loc' => '39.7684,-86.1580']);
};
$customWithoutEndpointRegistry = $customServerRegistry;
unset(
    $customWithoutEndpointRegistry['providers'][0]['server_location_url']
);
$customWithoutEndpointDistance = finalizeIpInfoDistance(
    $distanceOnlyResponse,
    $customWithoutEndpointRegistry,
    $serverLocationTestFile
);
testGetIpInfo(
    'custom IPinfo URL without approved server endpoint omits distance',
    $customWithoutEndpointCalls === 0
    && !preg_match(
        '/\([^)]+ km\)$/',
        $customWithoutEndpointDistance['processedString']
    )
);
unset($_GET['distance'], $GLOBALS['getIP_http_get']);
putenv('IPINFO_APIKEY=');
@unlink($serverLocationTestFile);

if ($providerCacheAvailable) {
$clearProviderCache();

setPositiveProviderCache('203.0.113.7', $providerResult);
$providerCachedResult = getPositiveProviderCache('203.0.113.7');
testGetIpInfo(
    'provider positive cache retains normalized response',
    is_array($providerCachedResult)
    && isset($providerCachedResult['rawIspInfo']['source'])
    && isset($providerCachedResult['location']['city'])
    && $providerCachedResult['rawIspInfo']['ip'] === '203.0.113.7'
    && isset($providerCachedResult['rawIspInfo']['loc'])
);
$coldCacheResponse = normalizeProviderResult('ipinfo', [
    'ip' => '203.0.113.8',
    'hostname' => 'edge.example.test',
    'city' => 'Indianapolis',
    'region' => 'Indiana',
    'country_name' => 'United States',
    'country_code' => 'US',
    'loc' => '39.7684,-86.1580',
    'org' => 'AS00001 Example Networks',
    'postal' => '46204',
    'timezone' => 'America/Indiana/Indianapolis',
], '203.0.113.8');
setPositiveProviderCache('203.0.113.8', $coldCacheResponse);
$warmCacheResponse = getPositiveProviderCache('203.0.113.8');
testGetIpInfo(
    'positive cache cold and warm responses are identical',
    is_array($coldCacheResponse)
    && $coldCacheResponse === $warmCacheResponse
    && $warmCacheResponse['rawIspInfo']['hostname'] === 'edge.example.test'
    && $warmCacheResponse['rawIspInfo']['postal'] === '46204'
    && $warmCacheResponse['rawIspInfo']['timezone'] ===
        'America/Indiana/Indianapolis'
);
testGetIpInfo(
    'provider cache directory and files use private modes',
    is_dir(IP_PROVIDER_CACHE_DIR)
    && (fileperms(IP_PROVIDER_CACHE_DIR) & 0777) === 0700
    && is_file(IP_PROVIDER_CACHE_FILE)
    && (fileperms(IP_PROVIDER_CACHE_FILE) & 0777) === 0600
    && is_file(IP_PROVIDER_CACHE_LOCK_FILE)
    && (fileperms(IP_PROVIDER_CACHE_LOCK_FILE) & 0777) === 0600
);
$cacheDirectoryStat = @lstat(IP_PROVIDER_CACHE_DIR);
$cacheFileStat = @lstat(IP_PROVIDER_CACHE_FILE);
$cacheOwnerId = getIpProviderCacheOwnerId();
testGetIpInfo(
    'provider cache ownership validation fails closed',
    is_array($cacheDirectoryStat)
    && is_array($cacheFileStat)
    && $cacheOwnerId !== null
    && isIpProviderCacheOwner($cacheDirectoryStat, $cacheOwnerId)
    && isIpProviderCacheOwner($cacheFileStat, $cacheOwnerId)
    && !isIpProviderCacheOwner($cacheDirectoryStat, null)
    && !isIpProviderCacheOwner([], $cacheOwnerId)
    && !isIpProviderCacheOwner(
        $cacheDirectoryStat,
        ((int) $cacheOwnerId) + 1
    )
    && IP_PROVIDER_CACHE_DIR ===
        getIpProviderCacheDirectoryForOwner($cacheOwnerId)
    && IP_PROVIDER_CACHE_FILE === IP_PROVIDER_CACHE_DIR . '/cache.json'
    && IP_PROVIDER_CACHE_LOCK_FILE === IP_PROVIDER_CACHE_DIR . '/lock'
    && getIpProviderCacheDirectoryForOwner(null) === ''
    && getIpProviderCacheDirectoryForOwner('script-owner') === ''
    && isSecureIpProviderCachePath(IP_PROVIDER_CACHE_DIR, true, 0700)
    && isSecureIpProviderCachePath(IP_PROVIDER_CACHE_FILE, false, 0600)
);
$cacheTargetFile = tempnam(sys_get_temp_dir(), 'librespeed-cache-target-');
file_put_contents($cacheTargetFile, 'unchanged');
$clearProviderCache();
$cacheSymlinkCreated = function_exists('symlink') &&
    @symlink($cacheTargetFile, IP_PROVIDER_CACHE_FILE);
$cacheSymlinkWrite = $cacheSymlinkCreated
    ? writeIpProviderJson(IP_PROVIDER_CACHE_FILE, ['positive' => []])
    : false;
testGetIpInfo(
    'provider cache refuses symlink targets',
    !$cacheSymlinkCreated
    || ($cacheSymlinkWrite === false
        && is_link(IP_PROVIDER_CACHE_FILE)
        && file_get_contents($cacheTargetFile) === 'unchanged')
);
$clearProviderCache();
@unlink($cacheTargetFile);
chmod(IP_PROVIDER_CACHE_DIR, 0777);
$wrongModeWrite = writeIpProviderJson(IP_PROVIDER_CACHE_FILE, ['positive' => []]);
chmod(IP_PROVIDER_CACHE_DIR, 0700);
testGetIpInfo(
    'provider cache refuses a directory with unsafe permissions',
    $wrongModeWrite === false
);
setNegativeProviderCache('198.51.100.7');
testGetIpInfo(
    'provider negative cache is enforced',
    getNegativeProviderCache('198.51.100.7')
);
chmod(IP_PROVIDER_CACHE_FILE, 0644);
$wrongFileModeRead = getNegativeProviderCache('198.51.100.7');
$wrongFileModeWrite = writeIpProviderJson(
    IP_PROVIDER_CACHE_FILE,
    ['positive' => [], 'negative' => [], 'cooldowns' => []]
);
chmod(IP_PROVIDER_CACHE_FILE, 0600);
testGetIpInfo(
    'provider cache refuses files with unsafe permissions',
    $wrongFileModeRead === false && $wrongFileModeWrite === false
);
}
$GLOBALS['getIP_provider_http_get'] = function ($url, $timeoutSeconds) {
    if (strpos($url, 'ipinfo.io') !== false) {
        return json_encode(['error' => 'unavailable']);
    }
    return json_encode([
        'success' => true,
        'city' => 'Boydton',
        'region' => 'Virginia',
        'country' => 'United States',
        'country_code' => 'US',
        'latitude' => 36.66764,
        'longitude' => -78.38754,
        'connection' => ['org' => 'Microsoft Corporation'],
    ]);
};
$providerFallbackResponse = json_decode(
    getIspInfoProviderFallback('128.94.2.134'),
    true
);
testGetIpInfo(
    'ordered provider fallback adds normalized location',
    is_array($providerFallbackResponse)
    && isset($providerFallbackResponse['location']['city'])
    && $providerFallbackResponse['location']['country'] === 'United States'
    && isset($providerFallbackResponse['location']['latitude'])
);

setProviderCooldown('ipwhois');
testGetIpInfo(
    'provider cooldown is enforced',
    $providerCacheAvailable
        ? isProviderCoolingDown('ipwhois')
        : !isProviderCoolingDown('ipwhois')
);
unset($GLOBALS['getIP_provider_http_get']);

$GLOBALS['getIP_provider_http_get'] = function () {
    throw new Exception('reserved IP provider call must not occur');
};
testGetIpInfo(
    'reserved IP bypasses provider fallback',
    getIspInfoProviderFallback('100.64.0.1') === null
);
unset($GLOBALS['getIP_provider_http_get']);

putenv('DISABLE_IPINFO=true');
testGetIpInfo('DISABLE_IPINFO disables metadata', isIpInfoDisabled());
$GLOBALS['getIP_provider_http_get'] = function () {
    throw new Exception('provider call should be disabled');
};
testGetIpInfo(
    'DISABLE_IPINFO prevents provider fallback calls',
    getIspInfoProviderFallback('128.94.2.134') === null
);
unset($GLOBALS['getIP_provider_http_get']);
putenv('DISABLE_IPINFO=');

$ipinfoRegistryTestFile = tempnam(
    sys_get_temp_dir(),
    'librespeed-ipinfo-registry-test-'
);
file_put_contents($ipinfoRegistryTestFile, json_encode([
    'provider_timeout_seconds' => 0.2,
    'max_attempts' => 1,
    'positive_cache_ttl_seconds' => 60,
    'negative_cache_ttl_seconds' => 60,
    'cooldown_seconds' => 60,
    'providers' => [$ipinfoProvider],
]));
putenv('IP_PROVIDER_REGISTRY_FILE=' . $ipinfoRegistryTestFile);
$GLOBALS['getIP_offline_lookup'] = function () {
    return null;
};
$GLOBALS['getIP_provider_http_get'] = function ($url) {
    $GLOBALS['getIP_last_url'] = $url;
    return json_encode([
        'ip' => '128.94.2.142',
        'hostname' => '128-94-2-134.example',
        'city' => 'Indianapolis',
        'region' => 'Indiana',
        'country' => 'US',
        'loc' => '39.7684,-86.1580',
        'org' => 'AS00001 Example Networks',
    ]);
};
putenv('IPINFO_APIKEY=');
$clearProviderCache();
$noKeyResponse = json_decode(
    getIspInfoProviderFallback('128.94.2.142'),
    true
);
testGetIpInfo(
    'provider fallback without API key is backward-compatible and structured',
    is_array($noKeyResponse)
    && isset($noKeyResponse['processedString'])
    && isset($noKeyResponse['rawIspInfo'])
    && isset($noKeyResponse['location'])
);
testGetIpInfo(
    'provider fallback without key uses the unauthenticated endpoint',
    strpos($GLOBALS['getIP_last_url'], '?token=') === false
);

putenv('IPINFO_APIKEY=test-secret');
$clearProviderCache();
$keyResponse = json_decode(
    getIspInfoProviderFallback('128.94.2.143'),
    true
);
testGetIpInfo(
    'provider fallback with API key retains processed and raw fields',
    is_array($keyResponse)
    && isset($keyResponse['processedString'])
    && isset($keyResponse['rawIspInfo'])
    && isset($keyResponse['location'])
);
testGetIpInfo(
    'provider fallback with key includes the token',
    strpos($GLOBALS['getIP_last_url'], '?token=test-secret') !== false
);

$GLOBALS['getIP_provider_http_get'] = function () {
    return json_encode([
        'city' => 'Indianapolis',
        'region' => 'Indiana',
        'country' => 'US',
        'loc' => '39.7684,-86.1580',
    ]);
};
$clearProviderCache();
$partialApiResponse = json_decode(
    getIspInfoProviderFallback('128.94.2.144'),
    true
);
testGetIpInfo(
    'provider fallback retains location-only API responses without an MMDB',
    is_array($partialApiResponse)
    && isset($partialApiResponse['processedString'])
    && strpos($partialApiResponse['processedString'], ' - ') !== false
    && isset($partialApiResponse['location']['city'])
);

$GLOBALS['getIP_provider_http_get'] = function () {
    return json_encode([
        'city' => 'Indianapolis',
        'region' => 'Indiana',
        'country' => 'US',
        'loc' => '39.7684,-86.1580',
        'org' => 'AS8075',
    ]);
};
$clearProviderCache();
$asnOnlyApiResponse = json_decode(
    getIspInfoProviderFallback('128.94.2.145'),
    true
);
testGetIpInfo(
    'bare ASN provider data retains location without an offline dependency',
    is_array($asnOnlyApiResponse)
    && isset($asnOnlyApiResponse['location']['city'])
    && !isset($asnOnlyApiResponse['rawIspInfo']['org'])
    && !isset($asnOnlyApiResponse['rawIspInfo']['as_name'])
);

$GLOBALS['getIP_provider_http_get'] = function () {
    return json_encode([
        'city' => 'Indianapolis',
        'region' => 'Indiana',
        'country' => 'US',
        'loc' => 'not-a-location',
        'org' => 'AS00001 Example Networks',
    ]);
};
$clearProviderCache();
$malformedLocationResponse = json_decode(
    getIspInfoProviderFallback('128.94.2.146'),
    true
);
testGetIpInfo(
    'malformed loc is omitted without discarding valid city metadata',
    is_array($malformedLocationResponse)
    && isset($malformedLocationResponse['location'])
    && !isset($malformedLocationResponse['location']['latitude'])
    && $malformedLocationResponse['location']['city'] === 'Indianapolis'
);

$earlierProviderLocation = normalizeProviderResult('ipinfo', [
    'city' => 'London',
    'region' => 'England',
    'country_name' => 'United Kingdom',
    'country_code' => 'GB',
    'loc' => '51.5074,-0.1278',
], '128.94.2.147');
$laterIspOnlyProvider = normalizeProviderResult('ipwhois', [
    'success' => true,
    'country' => 'United States',
    'country_code' => 'US',
    'connection' => ['org' => 'Example Networks'],
], '128.94.2.147');
$laterIspOnlyProvider['location'] = mergeEarlierProviderLocation(
    $laterIspOnlyProvider['location'],
    $earlierProviderLocation['location']
);
$laterIspOnlyProvider = rebuildIpInfoResponse(
    $laterIspOnlyProvider,
    '128.94.2.147'
);
testGetIpInfo(
    'conflicting provider location rebuilds raw fields from retained place',
    $laterIspOnlyProvider['location']['city'] === 'London'
    && $laterIspOnlyProvider['rawIspInfo']['city'] === 'London'
    && $laterIspOnlyProvider['rawIspInfo']['country'] === 'GB'
    && $laterIspOnlyProvider['rawIspInfo']['country_name'] === 'United Kingdom'
    && $laterIspOnlyProvider['rawIspInfo']['loc'] === '51.507,-0.128'
    && $laterIspOnlyProvider['rawIspInfo']['org'] === 'Example Networks'
    && $laterIspOnlyProvider['location']['countryCode'] === 'GB'
);

unset($GLOBALS['getIP_provider_http_get'], $GLOBALS['getIP_offline_lookup']);
putenv('IPINFO_APIKEY=');
putenv('IP_PROVIDER_REGISTRY_FILE=');
@unlink($ipinfoRegistryTestFile);
$clearProviderCache();

$redactedIspInfo = redactTelemetryIspInfo(json_encode([
    'processedString' => '128.94.2.134 - Example Networks, US',
    'rawIspInfo' => [
        'ip' => '128.94.2.134',
        'hostname' => 'example.test',
        'city' => 'Indianapolis',
        'region' => 'Indiana',
        'country' => 'US',
        'loc' => '39.7684,-86.1580',
        'postal' => '46204',
        'org' => 'AS00001 Example Networks',
    ],
    'location' => [
        'city' => 'Indianapolis',
        'region' => 'Indiana',
        'country' => 'US',
        'latitude' => 39.7684,
        'longitude' => -86.1580,
    ],
]));
$redactedIspInfoData = json_decode($redactedIspInfo, true);
testGetIpInfo(
    'telemetry redaction removes location and sensitive raw fields',
    is_array($redactedIspInfoData)
    && !isset($redactedIspInfoData['location'])
    && isset($redactedIspInfoData['rawIspInfo']['org'])
    && !isset($redactedIspInfoData['rawIspInfo']['ip'])
    && !isset($redactedIspInfoData['rawIspInfo']['city'])
    && !isset($redactedIspInfoData['rawIspInfo']['loc'])
    && $redactedIspInfoData['processedString'] === '0.0.0.0 - Example Networks'
);

$malformedIspInfo = redactTelemetryIspInfo(
    '{"processedString":"128.94.2.134 - Secret Networks",' .
    '"rawIspInfo":{"ip":"128.94.2.134","hostname":"secret.example.test"},' .
    '"location":{"city":"Secret City","latitude":39.7684'
);
$malformedIspInfoData = json_decode($malformedIspInfo, true);
testGetIpInfo(
    'malformed telemetry IP JSON fails closed',
    $malformedIspInfoData === [
        'processedString' => '0.0.0.0',
        'rawIspInfo' => '',
    ]
    && strpos($malformedIspInfo, 'Secret City') === false
    && strpos($malformedIspInfo, '39.7684') === false
    && strpos($malformedIspInfo, 'secret.example.test') === false
    && strpos($malformedIspInfo, '128.94.2.134') === false
);

$stringRawIspInfo = redactTelemetryIspInfo(json_encode([
    'processedString' => '128.94.2.134 - Serialized Networks, US',
    'rawIspInfo' =>
        '{"ip":"128.94.2.134","hostname":"serialized.example.test",' .
        '"city":"Serialized City","loc":"39.7684,-86.1580",' .
        '"org":"Serialized Networks"}',
    'location' => [
        'city' => 'Serialized City',
        'countryCode' => 'US',
        'latitude' => 39.7684,
        'longitude' => -86.1580,
    ],
]));
$stringRawIspInfoData = json_decode($stringRawIspInfo, true);
testGetIpInfo(
    'string-valued raw telemetry provider data is cleared',
    is_array($stringRawIspInfoData)
    && $stringRawIspInfoData['processedString'] === '0.0.0.0'
    && $stringRawIspInfoData['rawIspInfo'] === ''
    && strpos($stringRawIspInfo, 'Serialized City') === false
    && strpos($stringRawIspInfo, '39.7684') === false
    && strpos($stringRawIspInfo, 'serialized.example.test') === false
    && strpos($stringRawIspInfo, 'Serialized Networks') === false
);

$nestedRedactedIspInfo = redactTelemetryIspInfo(json_encode([
    'processedString' => '128.94.2.134 - Example Networks, US',
    'rawIspInfo' => [
        'asn' => [
            'name' => 'Example Networks',
            'country' => 'US',
            'city' => 'Indianapolis',
            'loc' => '39.7684,-86.1580',
        ],
        'city' => 'Indianapolis',
        'loc' => '39.7684,-86.1580',
    ],
]));
$nestedRedactedIspInfoData = json_decode($nestedRedactedIspInfo, true);
testGetIpInfo(
    'nested ASN redaction retains only ASN name',
    is_array($nestedRedactedIspInfoData)
    && isset($nestedRedactedIspInfoData['rawIspInfo']['asn']['name'])
    && !isset($nestedRedactedIspInfoData['rawIspInfo']['asn']['country'])
    && !isset($nestedRedactedIspInfoData['rawIspInfo']['city'])
    && !isset($nestedRedactedIspInfoData['rawIspInfo']['loc'])
);

$redactedTelemetryLog = redactTelemetryText(
    'probe completed from 128.94.2.134 via ' .
    '"hostname":"edge.example.test" with diagnostic details retained'
);
testGetIpInfo(
    'telemetry log redaction preserves non-IP diagnostic content',
    strpos($redactedTelemetryLog, '0.0.0.0') !== false
    && strpos($redactedTelemetryLog, '"hostname":"REDACTED"') !== false
    && strpos($redactedTelemetryLog, 'diagnostic details retained') !== false
    && strpos($redactedTelemetryLog, '128.94.2.134') === false
);

$fullTelemetryIpPayload = json_encode([
    'processedString' => '128.94.2.134 - Example Networks, US',
    'rawIspInfo' => [
        'ip' => '128.94.2.134',
        'hostname' => 'edge.example.test',
        'city' => 'Indianapolis',
        'region' => 'Indiana',
        'country' => 'US',
        'country_name' => 'United States',
        'country_code' => 'US',
        'loc' => '39.7684,-86.1580',
        'postal' => '46204',
        'timezone' => 'America/Indiana/Indianapolis',
        'org' => 'AS00001 Example Networks',
        'as_name' => 'Example Networks',
        'source' => 'ipinfo',
    ],
    'location' => [
        'city' => 'Indianapolis',
        'region' => 'Indiana',
        'country' => 'United States',
        'countryName' => 'United States',
        'countryCode' => 'US',
        'latitude' => 39.7684,
        'longitude' => -86.1580,
        'postal' => '46204',
        'timezone' => 'America/Indiana/Indianapolis',
        'approximate' => true,
        'source' => 'ipinfo',
    ],
]);
$fullTelemetryLog =
    '1731234567890: IP: ' . $fullTelemetryIpPayload . ', took 42ms' . "\n" .
    '1731234567891: dlTest: 100.00 Mbps, took 123ms' . "\n" .
    'unrelated 198.51.100.55 diagnostic retained';
$redactedFullTelemetryLog = redactTelemetryLog($fullTelemetryLog);
$redactedLogJson = null;
if (preg_match(
    '/^([0-9]+: IP: )(\{.*\})(, took 42ms)$/m',
    $redactedFullTelemetryLog,
    $redactedLogMatch
) === 1) {
    $redactedLogJson = json_decode($redactedLogMatch[2], true);
}
testGetIpInfo(
    'telemetry log JSON entry is structurally redacted',
    is_array($redactedLogJson)
    && $redactedLogMatch[1] === '1731234567890: IP: '
    && $redactedLogMatch[3] === ', took 42ms'
    && $redactedLogJson['processedString'] ===
        '0.0.0.0 - Example Networks'
    && !isset($redactedLogJson['location'])
    && is_array($redactedLogJson['rawIspInfo'])
    && !isset($redactedLogJson['rawIspInfo']['ip'])
    && !isset($redactedLogJson['rawIspInfo']['hostname'])
    && !isset($redactedLogJson['rawIspInfo']['city'])
    && !isset($redactedLogJson['rawIspInfo']['region'])
    && !isset($redactedLogJson['rawIspInfo']['country'])
    && !isset($redactedLogJson['rawIspInfo']['country_name'])
    && !isset($redactedLogJson['rawIspInfo']['loc'])
    && !isset($redactedLogJson['rawIspInfo']['postal'])
    && !isset($redactedLogJson['rawIspInfo']['timezone'])
    && strpos($redactedFullTelemetryLog, 'dlTest: 100.00 Mbps, took 123ms') !== false
    && strpos($redactedFullTelemetryLog, 'unrelated 0.0.0.0 diagnostic retained') !== false
    && strpos($redactedFullTelemetryLog, '128.94.2.134') === false
    && strpos($redactedFullTelemetryLog, 'edge.example.test') === false
    && strpos($redactedFullTelemetryLog, 'Indianapolis') === false
    && strpos($redactedFullTelemetryLog, 'countryName') === false
    && strpos($redactedFullTelemetryLog, '46204') === false
    && strpos($redactedFullTelemetryLog, 'America/Indiana/Indianapolis') === false
);

$stringRawLogPayload = json_encode([
    'processedString' => '128.94.2.150 - Serialized Log Networks, US',
    'rawIspInfo' =>
        '{"ip":"128.94.2.150","hostname":"serialized-log.example.test",' .
        '"city":"Serialized Log City","loc":"39.7684,-86.1580",' .
        '"org":"Serialized Log Networks"}',
    'location' => [
        'city' => 'Serialized Log City',
        'country' => 'United States',
        'countryCode' => 'US',
        'latitude' => 39.7684,
        'longitude' => -86.1580,
    ],
]);
$stringRawTelemetryLog =
    '1731234567893: IP: ' . $stringRawLogPayload . ', took 19ms' . "\n" .
    'string raw follow-up: diagnostic retained';
$redactedStringRawTelemetryLog =
    redactTelemetryLog($stringRawTelemetryLog);
$redactedStringRawLogJson = null;
if (preg_match(
    '/^[0-9]+: IP: (\{.*\}), took 19ms$/m',
    $redactedStringRawTelemetryLog,
    $redactedStringRawMatch
) === 1) {
    $redactedStringRawLogJson =
        json_decode($redactedStringRawMatch[1], true);
}
testGetIpInfo(
    'telemetry log clears string-valued raw provider data',
    is_array($redactedStringRawLogJson)
    && $redactedStringRawLogJson['processedString'] === '0.0.0.0'
    && $redactedStringRawLogJson['rawIspInfo'] === ''
    && !isset($redactedStringRawLogJson['location'])
    && strpos(
        $redactedStringRawTelemetryLog,
        'string raw follow-up: diagnostic retained'
    ) !== false
    && strpos($redactedStringRawTelemetryLog, 'Serialized Log City') === false
    && strpos($redactedStringRawTelemetryLog, '39.7684') === false
    && strpos(
        $redactedStringRawTelemetryLog,
        'serialized-log.example.test'
    ) === false
    && strpos(
        $redactedStringRawTelemetryLog,
        'Serialized Log Networks'
    ) === false
    && strpos($redactedStringRawTelemetryLog, '128.94.2.150') === false
);

$telemetryLogWithoutTiming =
    '1731234567895: IP: ' . $fullTelemetryIpPayload .
    ' trailing diagnostic retained';
$redactedTelemetryLogWithoutTiming =
    redactTelemetryLog($telemetryLogWithoutTiming);
$untimedRedactedJson = null;
if (preg_match(
    '/^[0-9]+: IP: (\{.*\})$/m',
    $redactedTelemetryLogWithoutTiming,
    $untimedRedactedMatch
) === 1) {
    $untimedRedactedJson = json_decode($untimedRedactedMatch[1], true);
}
testGetIpInfo(
    'telemetry IP JSON without timing suffix is still redacted',
    is_array($untimedRedactedJson)
    && $untimedRedactedJson['processedString'] ===
        '0.0.0.0 - Example Networks'
    && !isset($untimedRedactedJson['location'])
    && !isset($untimedRedactedJson['rawIspInfo']['ip'])
    && !isset($untimedRedactedJson['rawIspInfo']['hostname'])
    && !isset($untimedRedactedJson['rawIspInfo']['city'])
    && !isset($untimedRedactedJson['rawIspInfo']['region'])
    && !isset($untimedRedactedJson['rawIspInfo']['country'])
    && !isset($untimedRedactedJson['rawIspInfo']['loc'])
    && strpos($redactedTelemetryLogWithoutTiming, 'trailing diagnostic retained') === false
    && strpos($redactedTelemetryLogWithoutTiming, '128.94.2.134') === false
    && strpos($redactedTelemetryLogWithoutTiming, 'edge.example.test') === false
    && strpos($redactedTelemetryLogWithoutTiming, 'Indianapolis') === false
    && strpos($redactedTelemetryLogWithoutTiming, 'countryName') === false
    && strpos($redactedTelemetryLogWithoutTiming, '39.7684') === false
);

$multilineTelemetryIpPayload = json_encode([
    'processedString' => '203.0.113.20 - Multiline Networks, US',
    'rawIspInfo' => [
        'ip' => '203.0.113.20',
        'hostname' => 'multiline.example.test',
        'city' => 'Leeds',
        'region' => 'England',
        'country' => 'GB',
        'country_name' => 'United Kingdom',
        'country_code' => 'GB',
        'loc' => '53.8008,-1.5491',
        'postal' => 'LS1 1UR',
        'timezone' => 'Europe/London',
        'org' => 'Multiline Networks',
    ],
    'location' => [
        'city' => 'Leeds',
        'region' => 'England',
        'country' => 'United Kingdom',
        'countryName' => 'United Kingdom',
        'countryCode' => 'GB',
        'latitude' => 53.8008,
        'longitude' => -1.5491,
        'postal' => 'LS1 1UR',
        'timezone' => 'Europe/London',
        'approximate' => true,
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
$multilineTelemetryLog =
    '1731234567900: IP: ' . $multilineTelemetryIpPayload . ', took 71ms' . "\n" .
    'after multiline entry: diagnostic retained';
$redactedMultilineTelemetryLog = redactTelemetryLog($multilineTelemetryLog);
$redactedMultilineJson = null;
if (preg_match(
    '/^[0-9]+: IP: (\{.*\}), took 71ms$/m',
    $redactedMultilineTelemetryLog,
    $redactedMultilineMatch
) === 1) {
    $redactedMultilineJson = json_decode($redactedMultilineMatch[1], true);
}
testGetIpInfo(
    'multiline telemetry IP JSON is structurally redacted',
    is_array($redactedMultilineJson)
    && $redactedMultilineJson['processedString'] ===
        '0.0.0.0 - Multiline Networks'
    && !isset($redactedMultilineJson['location'])
    && isset($redactedMultilineJson['rawIspInfo']['org'])
    && strpos($redactedMultilineTelemetryLog, '1731234567900: IP: ') !== false
    && strpos($redactedMultilineTelemetryLog, ', took 71ms') !== false
    && strpos($redactedMultilineTelemetryLog, 'after multiline entry: diagnostic retained') !== false
    && strpos($redactedMultilineTelemetryLog, '203.0.113.20') === false
    && strpos($redactedMultilineTelemetryLog, 'multiline.example.test') === false
    && strpos($redactedMultilineTelemetryLog, 'Leeds') === false
    && strpos($redactedMultilineTelemetryLog, 'countryName') === false
    && strpos($redactedMultilineTelemetryLog, '53.8008') === false
    && strpos($redactedMultilineTelemetryLog, 'LS1 1UR') === false
    && strpos($redactedMultilineTelemetryLog, 'Europe/London') === false
);

$malformedTelemetryLog =
    '1731234567901: IP: ' .
    '{"processedString":"203.0.113.21 - Secret Networks","location":' .
    '{"city":"Secret City","countryName":"Secret Country"},"rawIspInfo":' .
    '{"ip":"203.0.113.21","hostname":"secret.example.test","org":"Secret Networks"}' .
    ', took 88ms' . "\n" .
    'malformed entry follow-up: diagnostic retained';
$redactedMalformedTelemetryLog = redactTelemetryLog($malformedTelemetryLog);
testGetIpInfo(
    'malformed telemetry IP JSON fails closed',
    strpos($redactedMalformedTelemetryLog, '1731234567901: IP: ') !== false
    && strpos(
        $redactedMalformedTelemetryLog,
        '{"processedString":"0.0.0.0","rawIspInfo":""}'
    ) !== false
    && strpos($redactedMalformedTelemetryLog, ', took 88ms') === false
    && strpos($redactedMalformedTelemetryLog, 'malformed entry follow-up: diagnostic retained') === false
    && strpos($redactedMalformedTelemetryLog, '203.0.113.21') === false
    && strpos($redactedMalformedTelemetryLog, 'secret.example.test') === false
    && strpos($redactedMalformedTelemetryLog, 'Secret City') === false
    && strpos($redactedMalformedTelemetryLog, 'Secret Country') === false
);

$restoreGetIpTestState();
unset(
    $GLOBALS['getIP_http_get'],
    $GLOBALS['getIP_provider_http_get'],
    $GLOBALS['getIP_offline_lookup']
);

if (count($failures) > 0) {
    fwrite(STDERR, "getIP PHP tests failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "getIP PHP tests passed\n";
