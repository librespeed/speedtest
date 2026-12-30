<?php

/*
 * Detect the client's IP and optionally add approximate ISP/location metadata.
 * processedString and rawIspInfo remain backward-compatible; location is
 * included only when valid approximate metadata is available.
 */

error_reporting(0);

function getIpProviderCacheOwnerId()
{
    if (!function_exists('posix_geteuid')) {
        return null;
    }
    $owner = @posix_geteuid();
    return is_int($owner) && $owner >= 0 ? $owner : null;
}

function getIpProviderCacheDirectoryForOwner($owner)
{
    if (!is_int($owner) || $owner < 0) {
        return '';
    }
    return rtrim(sys_get_temp_dir(), '/\\') . '/librespeed-ip-provider-cache-' .
        hash('sha256', __DIR__ . ':' . $owner);
}

define('API_KEY_FILE', __DIR__ . '/getIP_ipInfo_apikey.php');
define('SERVER_LOCATION_CACHE_FILE', __DIR__ . '/getIP_serverLocation.php');
define('OFFLINE_IPINFO_DB_FILE', __DIR__ . '/country_asn.mmdb');
define('IP_PROVIDER_REGISTRY_FILE', __DIR__ . '/../ip-providers.json');
$ipProviderCacheOwner = getIpProviderCacheOwnerId();
$ipProviderCacheDirectory = getIpProviderCacheDirectoryForOwner($ipProviderCacheOwner);
define('IP_PROVIDER_CACHE_DIR', $ipProviderCacheDirectory);
define(
    'IP_PROVIDER_CACHE_FILE',
    $ipProviderCacheDirectory !== '' ? $ipProviderCacheDirectory . '/cache.json' : ''
);
define(
    'IP_PROVIDER_CACHE_LOCK_FILE',
    $ipProviderCacheDirectory !== '' ? $ipProviderCacheDirectory . '/lock' : ''
);
unset($ipProviderCacheOwner, $ipProviderCacheDirectory);

require_once __DIR__ . '/getIP_util.php';

if (PHP_VERSION_ID >= 80100 && file_exists(__DIR__ . '/geoip2.phar')) {
    require_once __DIR__ . '/geoip2.phar';
}

function getLocalOrPrivateIpInfo($ip)
{
    if (isPublicIpAddress($ip)) {
        return null;
    }
    if ('::1' === $ip) {
        return 'localhost IPv6 access';
    }
    if (stripos($ip, 'fe80:') === 0) {
        return 'link-local IPv6 access';
    }
    if (stripos($ip, 'fec0:') === 0) {
        return 'site-local IPv6 access';
    }
    if (preg_match('/^(fc|fd)([0-9a-f]{0,4}:){1,7}[0-9a-f]{1,4}$/i', $ip) === 1) {
        return 'ULA IPv6 access';
    }
    if (strpos($ip, '127.') === 0) {
        return 'localhost IPv4 access';
    }
    if (strpos($ip, '10.') === 0) {
        return 'private IPv4 access';
    }
    if (preg_match('/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $ip) === 1) {
        return 'shared CGNAT IPv4 access';
    }
    if (preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $ip) === 1) {
        return 'private IPv4 access';
    }
    if (strpos($ip, '192.168.') === 0) {
        return 'private IPv4 access';
    }
    if (strpos($ip, '169.254.') === 0) {
        return 'link-local IPv4 access';
    }
    return null;
}

function getIpInfoEnvironmentValue($name)
{
    $value = getenv($name);
    if (is_string($value) && $value !== '') {
        return $value;
    }
    if (isset($_ENV[$name]) && is_string($_ENV[$name]) && $_ENV[$name] !== '') {
        return $_ENV[$name];
    }
    if (isset($_SERVER[$name]) && is_string($_SERVER[$name]) && $_SERVER[$name] !== '') {
        return $_SERVER[$name];
    }
    return null;
}

function isIpInfoDisabled()
{
    $value = getIpInfoEnvironmentValue('DISABLE_IPINFO');
    if ($value === null && defined('DISABLE_IPINFO')) {
        $value = constant('DISABLE_IPINFO');
    }
    if (!is_string($value) && !is_numeric($value) && !is_bool($value)) {
        return false;
    }
    return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
}

function resolveIpInfoDbPath($path)
{
    if (!is_string($path) || trim($path) === '') {
        return null;
    }
    $path = trim($path);
    if (file_exists($path) || preg_match('/^(?:\/|[A-Za-z]:[\\\\\/])/', $path) === 1) {
        return $path;
    }
    return __DIR__ . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
}

function getConfiguredIpInfoDbPath($environmentName, $defaultPath)
{
    $configured = getIpInfoEnvironmentValue($environmentName);
    return resolveIpInfoDbPath(is_string($configured) && $configured !== '' ? $configured : $defaultPath);
}

function getEffectiveIpInfoOfflineDbPaths()
{
    $asnPath = getConfiguredIpInfoDbPath('IPINFO_ASN_DB', OFFLINE_IPINFO_DB_FILE);
    $countryPath = getConfiguredIpInfoDbPath('IPINFO_COUNTRY_DB', $asnPath);
    $cityPath = getIpInfoEnvironmentValue('IPINFO_CITY_DB');
    if (!is_string($cityPath) || trim($cityPath) === '') {
        $cityPath = getIpInfoEnvironmentValue('IPINFO_CITY_MMDB');
    }
    if (!is_string($cityPath) || trim($cityPath) === '') {
        $cityPath = getIpInfoEnvironmentValue('MAXMIND_CITY_DB');
    }
    $cityPath = is_string($cityPath) && trim($cityPath) !== ''
        ? resolveIpInfoDbPath($cityPath)
        : null;
    return [
        'asn' => $asnPath,
        'country' => $countryPath,
        'city' => $cityPath,
    ];
}

function normalizeIpInfoText($value)
{
    if (is_string($value) || is_numeric($value)) {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
    return null;
}

function normalizeProviderIspName($value)
{
    $isp = normalizeIpInfoText($value);
    if ($isp === null) {
        return null;
    }
    $isp = preg_replace('/^(?:AS|ASN)\s*\d+\s*(?:[-:]\s*)?/i', '', $isp);
    $isp = preg_replace('/^AUTONOMOUS\s+SYSTEM\s*\d+\s*(?:[-:]\s*)?/i', '', $isp);
    $isp = trim($isp);
    if ($isp === '') {
        return null;
    }
    if (preg_match(
        '/^(?:(?:as(?:n)?|autonomous\s+system)\s*(?:number|identifier)?\s*[:=#-]?\s*)?\d+(?:\.\d+)?$/i',
        $isp
    ) === 1) {
        return null;
    }
    return $isp;
}

function normalizeIpInfoLocalizedName($value)
{
    if (is_string($value) || is_numeric($value)) {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
    if (!is_array($value)) {
        return null;
    }
    if (isset($value['en'])) {
        $name = normalizeIpInfoText($value['en']);
        if ($name !== null) {
            return $name;
        }
    }
    if (isset($value['names']) && is_array($value['names'])) {
        if (isset($value['names']['en'])) {
            $name = normalizeIpInfoText($value['names']['en']);
            if ($name !== null) {
                return $name;
            }
        }
        foreach ($value['names'] as $name) {
            $name = normalizeIpInfoText($name);
            if ($name !== null) {
                return $name;
            }
        }
    }
    if (isset($value['name'])) {
        $name = normalizeIpInfoText($value['name']);
        if ($name !== null) {
            return $name;
        }
    }
    return null;
}

function normalizeIpInfoCountryCode($data)
{
    if (!is_array($data)) {
        return null;
    }
    foreach (['country_code', 'country_iso_code', 'countryCode', 'iso_code'] as $key) {
        $value = normalizeIpInfoText($data[$key] ?? null);
        if ($value !== null && preg_match('/^[A-Za-z]{2}$/', $value) === 1) {
            return strtoupper($value);
        }
    }
    if (isset($data['country']) && is_array($data['country']) && isset($data['country']['iso_code'])) {
        $value = normalizeIpInfoText($data['country']['iso_code']);
        if ($value !== null && preg_match('/^[A-Za-z]{2}$/', $value) === 1) {
            return strtoupper($value);
        }
    }
    foreach (['registered_country', 'represented_country'] as $key) {
        if (isset($data[$key]) && is_array($data[$key]) && isset($data[$key]['iso_code'])) {
            $value = normalizeIpInfoText($data[$key]['iso_code']);
            if ($value !== null && preg_match('/^[A-Za-z]{2}$/', $value) === 1) {
                return strtoupper($value);
            }
        }
    }
    $value = normalizeIpInfoText($data['country'] ?? null);
    if ($value !== null && preg_match('/^[A-Za-z]{2}$/', $value) === 1) {
        return strtoupper($value);
    }
    return null;
}

function normalizeIpInfoCountryName($data)
{
    if (!is_array($data)) {
        return null;
    }
    foreach (['country_name', 'countryName'] as $key) {
        $value = normalizeIpInfoText($data[$key] ?? null);
        if ($value !== null && preg_match('/^[A-Za-z]{2}$/', $value) !== 1) {
            return $value;
        }
    }
    foreach (['country', 'registered_country', 'represented_country'] as $key) {
        if (!isset($data[$key])) {
            continue;
        }
        $name = normalizeIpInfoLocalizedName($data[$key]);
        if ($name !== null) {
            if ($key === 'country' && preg_match('/^[A-Za-z]{2}$/', $name) === 1) {
                continue;
            }
            return $name;
        }
    }
    return null;
}

function normalizeIpInfoCityName($data)
{
    if (!is_array($data)) {
        return null;
    }
    foreach (['city_name', 'cityName'] as $key) {
        $value = normalizeIpInfoText($data[$key] ?? null);
        if ($value !== null) {
            return $value;
        }
    }
    if (isset($data['city'])) {
        return normalizeIpInfoLocalizedName($data['city']);
    }
    return null;
}

function normalizeIpInfoRegionName($data)
{
    if (!is_array($data)) {
        return null;
    }
    foreach (['region_name', 'regionName', 'subdivision_name', 'subdivisionName'] as $key) {
        $value = normalizeIpInfoText($data[$key] ?? null);
        if ($value !== null) {
            return $value;
        }
    }
    foreach (['region', 'subdivision'] as $key) {
        if (isset($data[$key])) {
            $name = normalizeIpInfoLocalizedName($data[$key]);
            if ($name !== null) {
                return $name;
            }
        }
    }
    if (isset($data['subdivisions']) && is_array($data['subdivisions']) && isset($data['subdivisions'][0])) {
        return normalizeIpInfoLocalizedName($data['subdivisions'][0]);
    }
    return null;
}

function parseIpInfoLocationString($loc)
{
    if (!is_string($loc) || substr_count($loc, ',') !== 1) {
        return null;
    }
    $parts = explode(',', $loc, 2);
    $latitude = trim($parts[0]);
    $longitude = trim($parts[1]);
    if (!is_numeric($latitude) || !is_numeric($longitude)) {
        return null;
    }
    $latitude = (float) $latitude;
    $longitude = (float) $longitude;
    if ($latitude < -90.0 || $latitude > 90.0 || $longitude < -180.0 || $longitude > 180.0) {
        return null;
    }
    return [$latitude, $longitude];
}

function normalizeIpInfoCoordinates($data)
{
    if (!is_array($data)) {
        return null;
    }
    $coordinates = parseIpInfoLocationString($data['loc'] ?? null);
    if (is_array($coordinates)) {
        return $coordinates;
    }
    if (isset($data['location']) && is_array($data['location'])) {
        $latitude = $data['location']['latitude'] ?? $data['location']['lat'] ?? null;
        $longitude = $data['location']['longitude'] ?? $data['location']['lon'] ?? null;
        if (is_numeric($latitude) && is_numeric($longitude)) {
            $latitude = (float) $latitude;
            $longitude = (float) $longitude;
            if ($latitude >= -90.0 && $latitude <= 90.0 && $longitude >= -180.0 && $longitude <= 180.0) {
                return [$latitude, $longitude];
            }
        }
    }
    $latitude = $data['latitude'] ?? $data['lat'] ?? null;
    $longitude = $data['longitude'] ?? $data['lon'] ?? null;
    if (is_numeric($latitude) && is_numeric($longitude)) {
        $latitude = (float) $latitude;
        $longitude = (float) $longitude;
        if ($latitude >= -90.0 && $latitude <= 90.0 && $longitude >= -180.0 && $longitude <= 180.0) {
            return [$latitude, $longitude];
        }
    }
    return null;
}

function normalizeApproximateLocation($data, $source)
{
    if (!is_array($data)) {
        return null;
    }
    $countryCode = normalizeIpInfoCountryCode($data);
    $countryName = normalizeIpInfoCountryName($data);
    $country = $countryName !== null ? $countryName : $countryCode;
    $city = normalizeIpInfoCityName($data);
    $region = normalizeIpInfoRegionName($data);
    $coordinates = normalizeIpInfoCoordinates($data);

    $location = [];
    if ($city !== null) {
        $location['city'] = $city;
    }
    if ($region !== null) {
        $location['region'] = $region;
    }
    if ($country !== null) {
        $location['country'] = $country;
    }
    if ($countryName !== null) {
        $location['countryName'] = $countryName;
    }
    if ($countryCode !== null) {
        $location['countryCode'] = $countryCode;
    }
    if (is_array($coordinates)) {
        $latitude = round((float) $coordinates[0], 3);
        $longitude = round((float) $coordinates[1], 3);
        $location['latitude'] = $latitude;
        $location['longitude'] = $longitude;
        $location['lat'] = $latitude;
        $location['lon'] = $longitude;
    }
    if (count($location) === 0) {
        return null;
    }
    $location['approximate'] = true;
    $location['source'] = $source;
    return $location;
}

function getApproximateLocationCountryParts($location)
{
    if (!is_array($location)) {
        return ['name' => null, 'code' => null, 'present' => false];
    }
    $name = normalizeIpInfoCountryName($location);
    $code = normalizeIpInfoCountryCode($location);
    $present = $name !== null || $code !== null ||
        array_key_exists('country', $location) ||
        array_key_exists('countryName', $location) ||
        array_key_exists('countryCode', $location);
    return ['name' => $name, 'code' => $code, 'present' => $present];
}

function approximateLocationCountriesCompatible($first, $second)
{
    $firstCountry = getApproximateLocationCountryParts($first);
    $secondCountry = getApproximateLocationCountryParts($second);
    if (!$firstCountry['present'] || !$secondCountry['present']) {
        return true;
    }
    if (is_string($firstCountry['code']) && is_string($secondCountry['code'])) {
        return strtoupper($firstCountry['code']) === strtoupper($secondCountry['code']);
    }
    if (is_string($firstCountry['name']) && is_string($secondCountry['name'])) {
        return strcasecmp($firstCountry['name'], $secondCountry['name']) === 0;
    }
    if ((is_string($firstCountry['code']) && !is_string($firstCountry['name']) &&
         is_string($secondCountry['name']) && !is_string($secondCountry['code'])) ||
        (is_string($secondCountry['code']) && !is_string($secondCountry['name']) &&
         is_string($firstCountry['name']) && !is_string($firstCountry['code']))) {
        return false;
    }
    return true;
}

function mergeApproximateLocations($apiLocation, $offlineLocation)
{
    if (!is_array($apiLocation)) {
        return $offlineLocation;
    }
    if (!is_array($offlineLocation)) {
        return $apiLocation;
    }

    if (!approximateLocationCountriesCompatible($apiLocation, $offlineLocation)) {
        return $apiLocation;
    }

    $primaryHasPlace = array_key_exists('city', $apiLocation) ||
        array_key_exists('region', $apiLocation) ||
        array_key_exists('latitude', $apiLocation) ||
        array_key_exists('longitude', $apiLocation);
    $fallbackHasPlace = array_key_exists('city', $offlineLocation) ||
        array_key_exists('region', $offlineLocation) ||
        array_key_exists('latitude', $offlineLocation) ||
        array_key_exists('longitude', $offlineLocation);

    $merged = $apiLocation;
    if ($primaryHasPlace) {
        $primaryCity = normalizeIpInfoText($apiLocation['city'] ?? null);
        $fallbackCity = normalizeIpInfoText($offlineLocation['city'] ?? null);
        $primaryRegion = normalizeIpInfoText($apiLocation['region'] ?? null);
        $fallbackRegion = normalizeIpInfoText($offlineLocation['region'] ?? null);
        $cityConflict = is_string($primaryCity) && is_string($fallbackCity) &&
            strcasecmp($primaryCity, $fallbackCity) !== 0;
        $regionConflict = is_string($primaryRegion) && is_string($fallbackRegion) &&
            strcasecmp($primaryRegion, $fallbackRegion) !== 0;
        $primaryCoordinates = normalizeIpInfoCoordinates($apiLocation);
        $fallbackCoordinates = normalizeIpInfoCoordinates($offlineLocation);
        $coordinateConflict =
            (is_array($primaryCoordinates) &&
             is_array($fallbackCoordinates) &&
             abs($primaryCoordinates[0] - $fallbackCoordinates[0]) > 0.01) ||
            (is_array($primaryCoordinates) &&
             is_array($fallbackCoordinates) &&
             abs($primaryCoordinates[1] - $fallbackCoordinates[1]) > 0.01);
        if ($fallbackHasPlace && ($cityConflict || $regionConflict || $coordinateConflict)) {
            return $apiLocation;
        }
        foreach (['city', 'region', 'latitude', 'longitude', 'lat', 'lon'] as $key) {
            if (!array_key_exists($key, $merged) && array_key_exists($key, $offlineLocation)) {
                $merged[$key] = $offlineLocation[$key];
            }
        }
        $merged = supplementLocationCountry($merged, $offlineLocation);
    } else if ($fallbackHasPlace) {
        foreach (['city', 'region', 'latitude', 'longitude', 'lat', 'lon'] as $key) {
            if (array_key_exists($key, $offlineLocation)) {
                $merged[$key] = $offlineLocation[$key];
            }
        }
        $merged['source'] = $offlineLocation['source'] ?? ($apiLocation['source'] ?? 'provider');
        $merged = supplementLocationCountry($merged, $offlineLocation);
    } else {
        $merged = supplementLocationCountry($merged, $offlineLocation);
    }

    $merged['approximate'] = true;
    if (!isset($merged['source'])) {
        $merged['source'] = $apiLocation['source'] ?? ($offlineLocation['source'] ?? 'provider');
    }
    return $merged;
}

function supplementLocationCountry($location, $fallbackLocation)
{
    if (!is_array($location)) {
        return $fallbackLocation;
    }
    if (!is_array($fallbackLocation)) {
        return $location;
    }

    $fallbackCountry = getApproximateLocationCountryParts($fallbackLocation);
    if (!$fallbackCountry['present'] ||
        !approximateLocationCountriesCompatible($location, $fallbackLocation)) {
        return $location;
    }

    $locationCountry = getApproximateLocationCountryParts($location);
    if (is_string($fallbackCountry['name'])) {
        if (!is_string($locationCountry['name']) ||
            normalizeIpInfoCountryName($location) === null) {
            $location['country'] = $fallbackCountry['name'];
        }
        if (!array_key_exists('countryName', $location)) {
            $location['countryName'] = $fallbackCountry['name'];
        }
    }
    if (is_string($fallbackCountry['code']) && !is_string($locationCountry['code'])) {
        $location['countryCode'] = $fallbackCountry['code'];
    }
    if (!array_key_exists('country', $location)) {
        $location['country'] = is_string($fallbackCountry['name'])
            ? $fallbackCountry['name']
            : $fallbackCountry['code'];
    }
    return $location;
}

function normalizeIspName($data)
{
    if (!is_array($data)) {
        return null;
    }
    if (isset($data['org'])) {
        $isp = normalizeProviderIspName($data['org']);
        if ($isp !== null) {
            return $isp;
        }
    }
    if (isset($data['asn'])) {
        if (is_array($data['asn']) && isset($data['asn']['name'])) {
            $isp = normalizeProviderIspName($data['asn']['name']);
            if ($isp !== null) {
                return $isp;
            }
        } else {
            $isp = normalizeProviderIspName($data['asn']);
            if ($isp !== null) {
                return $isp;
            }
        }
    }
    foreach (['as_name', 'autonomous_system_organization', 'organization', 'isp', 'network_name', 'organization_name'] as $key) {
        $isp = normalizeProviderIspName($data[$key] ?? null);
        if ($isp !== null) {
            return $isp;
        }
    }
    return null;
}

function sanitizeIpInfoRawIspInfo($data, $source)
{
    if (!is_array($data)) {
        return '';
    }
    $raw = [];
    foreach (
        [
            'ip',
            'hostname',
            'city',
            'region',
            'country',
            'country_name',
            'country_code',
            'loc',
            'org',
            'as_name',
            'organization',
            'isp',
            'network_name',
            'organization_name',
            'autonomous_system_organization',
            'as_number',
            'asn_name',
            'postal',
            'timezone',
        ] as $key
    ) {
        if (array_key_exists($key, $data) &&
            (is_string($data[$key]) || is_numeric($data[$key]))) {
            $raw[$key] = $data[$key];
        }
    }
    if (isset($raw['loc']) && is_string($raw['loc'])) {
        $coordinates = parseIpInfoLocationString($raw['loc']);
        if (is_array($coordinates)) {
            $raw['loc'] = round($coordinates[0], 3) . ',' . round($coordinates[1], 3);
        } else {
            unset($raw['loc']);
        }
    }
    if (isset($data['asn']) && is_array($data['asn']) &&
        isset($data['asn']['name']) && is_string($data['asn']['name'])) {
        $raw['asn'] = ['name' => $data['asn']['name']];
    } elseif (isset($data['asn']) && is_string($data['asn'])) {
        $raw['asn'] = $data['asn'];
    }
    if (is_string($source) && $source !== '') {
        $raw['source'] = $source;
    }
    return count($raw) > 0 ? $raw : '';
}

function synchronizeIpInfoRawLocation($raw, $location)
{
    if (!is_array($raw)) {
        $raw = [];
    }
    foreach (
        [
            'city',
            'city_name',
            'region',
            'region_name',
            'country',
            'country_name',
            'countryName',
            'country_code',
            'countryCode',
            'loc',
            'latitude',
            'longitude',
            'lat',
            'lon',
        ] as $key
    ) {
        unset($raw[$key]);
    }
    if (!is_array($location)) {
        return $raw;
    }

    $city = normalizeIpInfoCityName($location);
    $region = normalizeIpInfoRegionName($location);
    $countryName = normalizeIpInfoCountryName($location);
    $countryCode = normalizeIpInfoCountryCode($location);
    $coordinates = normalizeIpInfoCoordinates($location);
    if ($city !== null) {
        $raw['city'] = $city;
    }
    if ($region !== null) {
        $raw['region'] = $region;
    }
    if ($countryName !== null) {
        $raw['country_name'] = $countryName;
    }
    if ($countryCode !== null) {
        $raw['country'] = $countryCode;
        $raw['country_code'] = $countryCode;
    } elseif ($countryName !== null) {
        $raw['country'] = $countryName;
    }
    if (is_array($coordinates)) {
        $raw['loc'] = $coordinates[0] . ',' . $coordinates[1];
    }
    return $raw;
}

function formatIpInfoProcessedString($ip, $isp, $location)
{
    $processed = $ip;
    $countryCode = normalizeIpInfoCountryCode($location);
    $countryName = normalizeIpInfoCountryName($location);
    $processedCountry = $countryCode ?: $countryName;
    if (!is_string($processedCountry) && is_array($location)) {
        $processedCountry = normalizeIpInfoText($location['country'] ?? null);
    }
    if (is_string($isp)) {
        $processed .= ' - ' . $isp;
        if (is_string($processedCountry)) {
            $processed .= ', ' . $processedCountry;
        }
        return $processed;
    }
    if (is_string($processedCountry)) {
        return $processed . ' - ' . $processedCountry;
    }
    $place = [];
    $city = normalizeIpInfoCityName($location);
    $region = normalizeIpInfoRegionName($location);
    if ($city !== null) {
        $place[] = $city;
    }
    if ($region !== null) {
        $place[] = $region;
    }
    if (count($place) > 0) {
        $processed .= ' - ' . implode(', ', $place);
    }
    return $processed;
}

function rebuildIpInfoResponse($response, $ip)
{
    if (!is_array($response)) {
        return null;
    }
    $raw = is_array($response['rawIspInfo'] ?? null)
        ? $response['rawIspInfo']
        : [];
    $raw['ip'] = $ip;
    $location = is_array($response['location'] ?? null)
        ? $response['location']
        : null;
    $locationSourceChanged = is_array($location) &&
        is_string($raw['source'] ?? null) &&
        is_string($location['source'] ?? null) &&
        $raw['source'] !== $location['source'];
    if ($locationSourceChanged) {
        unset($raw['postal'], $raw['postal_code'], $raw['timezone'], $raw['time_zone']);
    }
    if (is_array($location)) {
        $raw = synchronizeIpInfoRawLocation($raw, $location);
        $raw['ip'] = $ip;
    }
    $response['rawIspInfo'] = count($raw) > 0 ? $raw : '';
    $response['processedString'] = formatIpInfoProcessedString(
        $ip,
        normalizeIspName($raw),
        $location
    );
    return $response;
}

function ipInfoHttpGet($url, $timeoutSeconds = 1.5)
{
    if (isset($GLOBALS['getIP_http_get']) && is_callable($GLOBALS['getIP_http_get'])) {
        $result = call_user_func(
            $GLOBALS['getIP_http_get'],
            $url,
            max(0.1, (float) $timeoutSeconds)
        );
        return is_string($result) ? $result : null;
    }
    $context = stream_context_create([
        'http' => [
            'timeout' => max(0.1, (float) $timeoutSeconds),
            'ignore_errors' => true,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $json = @file_get_contents($url, false, $context);
    return is_string($json) ? $json : null;
}

function getEnabledIpInfoProvider($registry)
{
    if (!is_array($registry) || !is_array($registry['providers'] ?? null)) {
        return null;
    }
    foreach ($registry['providers'] as $provider) {
        if (is_array($provider) &&
            ($provider['id'] ?? '') === 'ipinfo' &&
            ($provider['enabled'] ?? false) === true) {
            return $provider;
        }
    }
    return null;
}

function getIpInfoProviderTimeout($registry)
{
    return is_array($registry) && isset($registry['provider_timeout_seconds'])
        ? max(0.1, (float) $registry['provider_timeout_seconds'])
        : 1.5;
}

function getIpInfoProviderApiKey($provider)
{
    $apiKeyEnv = is_array($provider)
        ? ($provider['api_key_env'] ?? 'IPINFO_APIKEY')
        : 'IPINFO_APIKEY';
    $apiKey = getIpInfoEnvironmentValue($apiKeyEnv);
    if (is_string($apiKey) && trim($apiKey) !== '') {
        return trim($apiKey);
    }
    return getIpInfoApiKey();
}

function calculateIpInfoDistance($clientLoc, $serverLoc, $unit)
{
    $client = parseIpInfoLocationString($clientLoc);
    $server = parseIpInfoLocationString($serverLoc);
    if (!is_array($client) || !is_array($server) || !in_array($unit, ['mi', 'km'], true)) {
        return null;
    }
    $rad = M_PI / 180.0;
    $latitudeDelta = ($server[0] - $client[0]) * $rad;
    $longitudeDelta = ($server[1] - $client[1]) * $rad;
    $a = sin($latitudeDelta / 2.0) * sin($latitudeDelta / 2.0)
        + cos($client[0] * $rad) * cos($server[0] * $rad)
        * sin($longitudeDelta / 2.0) * sin($longitudeDelta / 2.0);
    $c = 2.0 * atan2(sqrt(max(0.0, $a)), sqrt(max(0.0, 1.0 - $a)));
    $distanceKm = 6371.0088 * $c;
    if ($unit === 'mi') {
        $distance = $distanceKm / 1.609344;
        $distance = round($distance, -1);
        if ($distance < 15) {
            $distance = '<15';
        }
        return $distance . ' mi';
    }
    $distance = round($distanceKm, -1);
    if ($distance < 20) {
        $distance = '<20';
    }
    return $distance . ' km';
}

function finalizeIpInfoDistance(
    $response,
    $registry = null,
    $serverLocationCacheFile = null
)
{
    if (isIpInfoDisabled() ||
        !is_array($response) ||
        !isset($_GET['distance']) ||
        !in_array($_GET['distance'], ['mi', 'km'], true) ||
        !is_array($response['location'] ?? null)) {
        return $response;
    }
    $coordinates = normalizeIpInfoCoordinates($response['location']);
    if (!is_array($coordinates)) {
        return $response;
    }
    $registry = is_array($registry) ? $registry : loadIpProviderRegistry();
    $serverLoc = getIpInfoServerLoc(
        null,
        $registry,
        $serverLocationCacheFile
    );
    if (!is_string($serverLoc)) {
        return $response;
    }
    $distance = calculateIpInfoDistance(
        $coordinates[0] . ',' . $coordinates[1],
        $serverLoc,
        $_GET['distance']
    );
    if (!is_string($distance)) {
        return $response;
    }
    $processed = is_string($response['processedString'] ?? null)
        ? $response['processedString']
        : '';
    $distanceSuffix = ' (' . $distance . ')';
    if ($processed !== '' && substr($processed, -strlen($distanceSuffix)) !== $distanceSuffix) {
        $response['processedString'] = $processed . $distanceSuffix;
    }
    return $response;
}

function getIpInfoServerLoc(
    $apiKey = null,
    $registry = null,
    $serverLocationCacheFile = null
)
{
    $cacheFile = is_string($serverLocationCacheFile) &&
        $serverLocationCacheFile !== ''
        ? $serverLocationCacheFile
        : SERVER_LOCATION_CACHE_FILE;
    $serverLoc = null;
    if (file_exists($cacheFile) && is_readable($cacheFile)) {
        try {
            require $cacheFile;
        } catch (Throwable $e) {
            $serverLoc = null;
        }
    }
    if (is_string($serverLoc) && parseIpInfoLocationString($serverLoc) !== null) {
        return $serverLoc;
    }
    $registry = is_array($registry) ? $registry : loadIpProviderRegistry();
    $provider = getEnabledIpInfoProvider($registry);
    if (!is_array($provider) || isIpInfoDisabled()) {
        return null;
    }
    $serverLocationUrl = $provider['server_location_url'] ?? null;
    if (!is_string($serverLocationUrl)) {
        if (($provider['url_template'] ?? '') !==
            'https://ipinfo.io/{ip}/json') {
            return null;
        }
        $serverLocationUrl = 'https://ipinfo.io/json';
    } elseif (!isValidIpProviderHttpsUrl($serverLocationUrl)) {
        return null;
    }
    $apiKey = is_string($apiKey)
        ? trim($apiKey)
        : getIpInfoProviderApiKey($provider);
    if ($apiKey !== '') {
        $serverLocationUrl .= (strpos($serverLocationUrl, '?') === false ? '?' : '&') .
            'token=' . rawurlencode($apiKey);
    }
    $json = ipInfoHttpGet(
        $serverLocationUrl,
        getIpInfoProviderTimeout($registry)
    );
    if (!is_string($json)) {
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return null;
    }
    $serverLoc = $data['loc'] ?? null;
    if (!is_string($serverLoc) || parseIpInfoLocationString($serverLoc) === null) {
        return null;
    }
    @file_put_contents(
        $cacheFile,
        "<?php\n\n\$serverLoc = '" . addslashes($serverLoc) . "';\n"
    );
    return $serverLoc;
}

function getIpInfoApiKey()
{
    $apiKey = getIpInfoEnvironmentValue('IPINFO_APIKEY');
    if (is_string($apiKey) && trim($apiKey) !== '') {
        return trim($apiKey);
    }
    if (file_exists(API_KEY_FILE) && is_readable(API_KEY_FILE)) {
        require API_KEY_FILE;
        if (isset($IPINFO_APIKEY) && is_string($IPINFO_APIKEY)) {
            return trim($IPINFO_APIKEY);
        }
    }
    return '';
}

function readIpProviderJson($path)
{
    if (!is_string($path) || $path === '' || !is_file($path) || !is_readable($path)) {
        return null;
    }
    $stat = @stat($path);
    if (!is_array($stat) || (($stat['mode'] & 0444) === 0)) {
        return null;
    }
    $json = @file_get_contents($path);
    $data = is_string($json) ? json_decode($json, true) : null;
    return is_array($data) ? $data : null;
}

function isIpProviderCacheOwner($stat, $owner)
{
    return is_array($stat) &&
        isset($stat['uid']) &&
        (is_int($owner) || (is_string($owner) && ctype_digit($owner))) &&
        (int) $stat['uid'] === (int) $owner;
}

function isSecureIpProviderCachePath($path, $directory, $mode)
{
    if (!is_string($path) || $path === '') {
        return false;
    }
    $stat = @lstat($path);
    if (!is_array($stat) || is_link($path)) {
        return false;
    }
    if ($directory ? !is_dir($path) : !is_file($path)) {
        return false;
    }
    if (($stat['mode'] & 0777) !== $mode) {
        return false;
    }
    $owner = getIpProviderCacheOwnerId();
    return isIpProviderCacheOwner($stat, $owner);
}

function ensureIpProviderCacheDirectory()
{
    if (IP_PROVIDER_CACHE_DIR === '') {
        return false;
    }
    if (@lstat(IP_PROVIDER_CACHE_DIR) !== false) {
        return isSecureIpProviderCachePath(IP_PROVIDER_CACHE_DIR, true, 0700);
    }
    if (!@mkdir(IP_PROVIDER_CACHE_DIR, 0700)) {
        return isSecureIpProviderCachePath(IP_PROVIDER_CACHE_DIR, true, 0700);
    }
    @chmod(IP_PROVIDER_CACHE_DIR, 0700);
    return isSecureIpProviderCachePath(IP_PROVIDER_CACHE_DIR, true, 0700);
}

function openIpProviderCacheLock()
{
    if (!ensureIpProviderCacheDirectory()) {
        return false;
    }

    $exists = @lstat(IP_PROVIDER_CACHE_LOCK_FILE) !== false;
    if ($exists && !isSecureIpProviderCachePath(IP_PROVIDER_CACHE_LOCK_FILE, false, 0600)) {
        return false;
    }
    $lock = @fopen(IP_PROVIDER_CACHE_LOCK_FILE, $exists ? 'c+b' : 'x+b');
    if (!is_resource($lock)) {
        return false;
    }
    if (!$exists) {
        @chmod(IP_PROVIDER_CACHE_LOCK_FILE, 0600);
    }
    if (!isSecureIpProviderCachePath(IP_PROVIDER_CACHE_LOCK_FILE, false, 0600)) {
        fclose($lock);
        return false;
    }
    return $lock;
}

function writeIpProviderJson($path, $data)
{
    if ($path !== IP_PROVIDER_CACHE_FILE || !ensureIpProviderCacheDirectory()) {
        return false;
    }
    if (@lstat($path) !== false &&
        !isSecureIpProviderCachePath($path, false, 0600)) {
        return false;
    }

    $json = json_encode($data, JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return false;
    }

    $temp = null;
    $handle = false;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        try {
            $candidate = IP_PROVIDER_CACHE_DIR . '/cache.tmp-' .
                bin2hex(random_bytes(16));
        } catch (Throwable $e) {
            return false;
        }
        $candidateHandle = @fopen($candidate, 'x+b');
        if (is_resource($candidateHandle)) {
            $temp = $candidate;
            $handle = $candidateHandle;
            break;
        }
    }
    if (!is_resource($handle) || !is_string($temp)) {
        return false;
    }

    @chmod($temp, 0600);
    $written = true;
    $offset = 0;
    $length = strlen($json);
    while ($offset < $length) {
        $count = @fwrite($handle, substr($json, $offset));
        if (!is_int($count) || $count <= 0) {
            $written = false;
            break;
        }
        $offset += $count;
    }
    if ($written) {
        $written = @fflush($handle);
    }
    if ($written && function_exists('fsync')) {
        $written = @fsync($handle);
    }
    fclose($handle);

    if (!$written ||
        !isSecureIpProviderCachePath($temp, false, 0600) ||
        (@lstat($path) !== false &&
         !isSecureIpProviderCachePath($path, false, 0600)) ||
        !@rename($temp, $path) ||
        !isSecureIpProviderCachePath($path, false, 0600)) {
        @unlink($temp);
        return false;
    }
    return true;
}

function readIpProviderCache()
{
    $cache = null;
    if (ensureIpProviderCacheDirectory() &&
        @lstat(IP_PROVIDER_CACHE_FILE) !== false &&
        isSecureIpProviderCachePath(IP_PROVIDER_CACHE_FILE, false, 0600)) {
        $cache = readIpProviderJson(IP_PROVIDER_CACHE_FILE);
    }
    if (!is_array($cache)) {
        $cache = [];
    }
    foreach (['positive', 'negative', 'cooldowns'] as $key) {
        if (!isset($cache[$key]) || !is_array($cache[$key])) {
            $cache[$key] = [];
        }
    }
    $now = time();
    foreach (['positive', 'negative', 'cooldowns'] as $section) {
        foreach ($cache[$section] as $key => $entry) {
            if (!is_array($entry) || !isset($entry['expires']) ||
                (int) $entry['expires'] <= $now) {
                unset($cache[$section][$key]);
            }
        }
    }
    if (count($cache['positive']) > 5000) {
        uasort($cache['positive'], function ($a, $b) {
            return (int) ($a['expires'] ?? 0) <=> (int) ($b['expires'] ?? 0);
        });
        $cache['positive'] = array_slice($cache['positive'], -5000, null, true);
    }
    if (count($cache['negative']) > 5000) {
        uasort($cache['negative'], function ($a, $b) {
            return (int) ($a['expires'] ?? 0) <=> (int) ($b['expires'] ?? 0);
        });
        $cache['negative'] = array_slice($cache['negative'], -5000, null, true);
    }
    if (count($cache['cooldowns']) > 100) {
        uasort($cache['cooldowns'], function ($a, $b) {
            return (int) ($a['expires'] ?? 0) <=> (int) ($b['expires'] ?? 0);
        });
        $cache['cooldowns'] = array_slice($cache['cooldowns'], -100, null, true);
    }
    return $cache;
}

function providerCacheKey($ip)
{
    return hash('sha256', $ip);
}

function providerCacheEntryMatchesPolicy($entry, $policy)
{
    return is_array($entry) &&
        is_string($entry['policy'] ?? null) &&
        is_string($policy) &&
        hash_equals($entry['policy'], $policy);
}

function getPositiveProviderCache($ip, $policy = null)
{
    $policy = is_string($policy)
        ? $policy
        : getIpInfoCachePolicyFingerprint();
    $cache = readIpProviderCache();
    $key = providerCacheKey($ip);
    $entry = $cache['positive'][$key] ?? null;
    if (!is_array($entry) || !isset($entry['expires'], $entry['response']) ||
        (int) $entry['expires'] <= time() ||
        !providerCacheEntryMatchesPolicy($entry, $policy)) {
        return null;
    }
    $response = is_array($entry['response']) ? $entry['response'] : null;
    return rebuildIpInfoResponse($response, $ip);
}

function sanitizeProviderCacheResponse($response)
{
    if (!is_array($response)) {
        return null;
    }
    unset($response['processedString']);
    return $response;
}

function modifyIpProviderCache($callback)
{
    $lock = openIpProviderCacheLock();
    if (!is_resource($lock)) {
        return false;
    }
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        return false;
    }
    $cache = readIpProviderCache();
    $callback($cache);
    $written = writeIpProviderJson(IP_PROVIDER_CACHE_FILE, $cache);
    flock($lock, LOCK_UN);
    fclose($lock);
    return $written;
}

function setPositiveProviderCache($ip, $response, $policy = null, $registry = null)
{
    $registry = is_array($registry) ? $registry : loadIpProviderRegistry();
    $policy = is_string($policy)
        ? $policy
        : getIpInfoCachePolicyFingerprint($registry);
    $ttl = 21600;
    if (is_array($registry) && isset($registry['positive_cache_ttl_seconds'])) {
        $ttl = max(1, (int) $registry['positive_cache_ttl_seconds']);
    }
    $cachedResponse = sanitizeProviderCacheResponse(
        rebuildIpInfoResponse($response, $ip)
    );
    if (!is_array($cachedResponse)) {
        return false;
    }
    return modifyIpProviderCache(function (&$cache) use ($ttl, $ip, $cachedResponse, $policy) {
        $cache['positive'][providerCacheKey($ip)] = [
            'expires' => time() + $ttl,
            'policy' => $policy,
            'response' => $cachedResponse,
        ];
    });
}

function getNegativeProviderCache($ip, $policy = null)
{
    $policy = is_string($policy)
        ? $policy
        : getIpInfoCachePolicyFingerprint();
    $cache = readIpProviderCache();
    $key = providerCacheKey($ip);
    $entry = $cache['negative'][$key] ?? null;
    return is_array($entry) && isset($entry['expires']) &&
        (int) $entry['expires'] > time() &&
        providerCacheEntryMatchesPolicy($entry, $policy);
}

function setNegativeProviderCache($ip, $policy = null, $registry = null)
{
    $registry = is_array($registry) ? $registry : loadIpProviderRegistry();
    $policy = is_string($policy)
        ? $policy
        : getIpInfoCachePolicyFingerprint($registry);
    $ttl = 300;
    if (is_array($registry) && isset($registry['negative_cache_ttl_seconds'])) {
        $ttl = max(1, (int) $registry['negative_cache_ttl_seconds']);
    }
    return modifyIpProviderCache(function (&$cache) use ($ttl, $ip, $policy) {
        $cache['negative'][providerCacheKey($ip)] = [
            'expires' => time() + $ttl,
            'policy' => $policy,
        ];
    });
}

function isProviderCoolingDown($providerId, $policy = null)
{
    $policy = is_string($policy)
        ? $policy
        : getIpInfoCachePolicyFingerprint();
    $cache = readIpProviderCache();
    $entry = $cache['cooldowns'][$providerId] ?? null;
    return is_array($entry) && isset($entry['expires']) &&
        (int) $entry['expires'] > time() &&
        providerCacheEntryMatchesPolicy($entry, $policy);
}

function setProviderCooldown($providerId, $policy = null, $registry = null)
{
    $registry = is_array($registry) ? $registry : loadIpProviderRegistry();
    $policy = is_string($policy)
        ? $policy
        : getIpInfoCachePolicyFingerprint($registry);
    $ttl = 900;
    if (is_array($registry) && isset($registry['cooldown_seconds'])) {
        $ttl = max(1, (int) $registry['cooldown_seconds']);
    }
    return modifyIpProviderCache(function (&$cache) use ($ttl, $providerId, $policy) {
        $cache['cooldowns'][$providerId] = [
            'expires' => time() + $ttl,
            'policy' => $policy,
        ];
    });
}

function getBuiltInIpProviderRegistry()
{
    return [
        'provider_timeout_seconds' => 1.5,
        'max_attempts' => 8,
        'positive_cache_ttl_seconds' => 21600,
        'negative_cache_ttl_seconds' => 300,
        'cooldown_seconds' => 900,
        'providers' => [
            [
                'id' => 'ipinfo',
                'name' => 'IPinfo Legacy',
                'url_template' => 'https://ipinfo.io/{ip}/json',
                'normalizer' => 'ipinfo',
                'api_key_env' => 'IPINFO_APIKEY',
                'enabled' => true,
            ],
            [
                'id' => 'ipwhois',
                'name' => 'ipwho.is',
                'url_template' => 'https://ipwho.is/{ip}',
                'normalizer' => 'ipwhois',
                'enabled' => true,
            ],
            [
                'id' => 'freeipapi',
                'name' => 'FreeIPAPI',
                'url_template' => 'https://freeipapi.com/api/json/{ip}',
                'normalizer' => 'freeipapi',
                'enabled' => true,
            ],
            [
                'id' => 'iplocate',
                'name' => 'IPLocate',
                'url_template' => 'https://www.iplocate.io/api/lookup/{ip}',
                'normalizer' => 'iplocate',
                'enabled' => true,
            ],
            [
                'id' => 'ip2location',
                'name' => 'IP2Location',
                'url_template' => 'https://api.ip2location.io/?ip={ip}',
                'normalizer' => 'ip2location',
                'enabled' => true,
            ],
            [
                'id' => 'ipapiis',
                'name' => 'ipapi.is',
                'url_template' => 'https://api.ipapi.is/?q={ip}',
                'normalizer' => 'ipapiis',
                'enabled' => true,
            ],
            [
                'id' => 'dbip',
                'name' => 'DB-IP',
                'url_template' => 'https://api.db-ip.com/v2/free/{ip}',
                'normalizer' => 'dbip',
                'enabled' => true,
            ],
            [
                'id' => 'geojs',
                'name' => 'GeoJS',
                'url_template' => 'https://get.geojs.io/v1/ip/geo/{ip}.json',
                'normalizer' => 'geojs',
                'enabled' => true,
            ],
            [
                'id' => 'geolocationdb',
                'name' => 'Geolocation DB',
                'url_template' => 'https://geolocation-db.com/json/{ip}',
                'normalizer' => 'geolocationdb',
                'enabled' => false,
            ],
            [
                'id' => 'iplocation',
                'name' => 'IPLocation.net',
                'url_template' => 'https://api.iplocation.net/?ip={ip}',
                'normalizer' => 'iplocation',
                'enabled' => false,
            ],
        ],
    ];
}

function isValidIpProviderHttpsUrl($value, $requiresIpPlaceholder = false)
{
    if (!is_string($value) || $value === '' ||
        preg_match('/\s/', $value) === 1) {
        return false;
    }
    if ($requiresIpPlaceholder && strpos($value, '{ip}') === false) {
        return false;
    }
    $url = @parse_url($value);
    return is_array($url) &&
        strtolower($url['scheme'] ?? '') === 'https' &&
        trim($url['host'] ?? '') !== '';
}

function validateIpProviderRegistry($registry)
{
    if (!is_array($registry) || !isset($registry['providers']) ||
        !is_array($registry['providers']) ||
        array_values($registry['providers']) !== $registry['providers']) {
        return null;
    }

    if (array_key_exists('provider_timeout_seconds', $registry)) {
        $timeout = $registry['provider_timeout_seconds'];
        if (!is_numeric($timeout) ||
            !is_finite((float) $timeout) ||
            (float) $timeout < 0.1 ||
            (float) $timeout > 10.0) {
            return null;
        }
    }
    if (array_key_exists('max_attempts', $registry) &&
        (!is_int($registry['max_attempts']) ||
         $registry['max_attempts'] < 1 ||
         $registry['max_attempts'] > 8)) {
        return null;
    }
    foreach (
        [
            'positive_cache_ttl_seconds',
            'negative_cache_ttl_seconds',
            'cooldown_seconds',
        ] as $setting
    ) {
        if (array_key_exists($setting, $registry) &&
            (!is_int($registry[$setting]) || $registry[$setting] < 1)) {
            return null;
        }
    }

    $providerIds = [];
    foreach ($registry['providers'] as $provider) {
        if (!is_array($provider)) {
            return null;
        }
        foreach (['id', 'name', 'url_template', 'normalizer'] as $field) {
            if (!isset($provider[$field]) ||
                !is_string($provider[$field]) ||
                trim($provider[$field]) === '') {
                return null;
            }
        }
        if (!isset($providerIds[$provider['id']])) {
            $providerIds[$provider['id']] = true;
        } else {
            return null;
        }
        if (!isset($provider['enabled']) || !is_bool($provider['enabled'])) {
            return null;
        }
        if (array_key_exists('api_key_env', $provider) &&
            (!is_string($provider['api_key_env']) ||
             trim($provider['api_key_env']) === '')) {
            return null;
        }

        if (!isValidIpProviderHttpsUrl(
            $provider['url_template'],
            true
        )) {
            return null;
        }
        if (array_key_exists('server_location_url', $provider) &&
            !isValidIpProviderHttpsUrl($provider['server_location_url'])) {
            return null;
        }
    }
    return $registry;
}

function getEmptyIpProviderRegistry()
{
    $registry = getBuiltInIpProviderRegistry();
    $registry['providers'] = [];
    return validateIpProviderRegistry($registry) ?? [
        'provider_timeout_seconds' => 1.5,
        'max_attempts' => 8,
        'positive_cache_ttl_seconds' => 21600,
        'negative_cache_ttl_seconds' => 300,
        'cooldown_seconds' => 900,
        'providers' => [],
    ];
}

function readIpProviderRegistryFile($path)
{
    if (!is_string($path) || $path === '' || !is_file($path) ||
        !is_readable($path)) {
        return null;
    }
    $stat = @stat($path);
    if (!is_array($stat) || (($stat['mode'] & 0444) === 0)) {
        return null;
    }
    $json = @file_get_contents($path);
    if (!is_string($json)) {
        return null;
    }
    $shape = json_decode($json);
    if (!is_object($shape) ||
        !property_exists($shape, 'providers') ||
        !is_array($shape->providers)) {
        return null;
    }
    foreach ($shape->providers as $provider) {
        if (!is_object($provider)) {
            return null;
        }
    }
    return validateIpProviderRegistry(json_decode($json, true));
}

function loadIpProviderRegistry($automaticCandidates = null)
{
    $configured = getIpInfoEnvironmentValue('IP_PROVIDER_REGISTRY_FILE');
    if (is_string($configured) && $configured !== '') {
        $registry = readIpProviderRegistryFile(resolveIpInfoDbPath($configured));
        return is_array($registry) ? $registry : getEmptyIpProviderRegistry();
    }

    $candidates = is_array($automaticCandidates)
        ? $automaticCandidates
        : [
            IP_PROVIDER_REGISTRY_FILE,
            __DIR__ . '/ip-providers.json',
            '/speedtest/ip-providers.json',
        ];
    $candidates = array_unique(array_filter($candidates));
    foreach ($candidates as $candidate) {
        if (!file_exists($candidate)) {
            continue;
        }
        $registry = readIpProviderRegistryFile($candidate);
        return is_array($registry) ? $registry : getEmptyIpProviderRegistry();
    }
    return validateIpProviderRegistry(getBuiltInIpProviderRegistry()) ??
        getEmptyIpProviderRegistry();
}

function getIpInfoPolicyFileState($path)
{
    if (!is_string($path) || $path === '') {
        return ['path' => $path, 'exists' => false];
    }
    clearstatcache(true, $path);
    $stat = @stat($path);
    if (!is_array($stat)) {
        return ['path' => $path, 'exists' => false];
    }
    return [
        'path' => $path,
        'exists' => true,
        'readable' => is_file($path) && is_readable($path),
        'mode' => $stat['mode'] ?? null,
        'size' => $stat['size'] ?? null,
        'mtime' => $stat['mtime'] ?? null,
        'ctime' => $stat['ctime'] ?? null,
        'device' => $stat['dev'] ?? null,
        'inode' => $stat['ino'] ?? null,
    ];
}

function getIpInfoCachePolicyFingerprint($registry = null)
{
    $registry = is_array($registry) ? $registry : loadIpProviderRegistry();
    $ipinfoProvider = getEnabledIpInfoProvider($registry);
    $apiKey = is_array($ipinfoProvider)
        ? getIpInfoProviderApiKey($ipinfoProvider)
        : '';
    $offlinePaths = getEffectiveIpInfoOfflineDbPaths();
    $policy = [
        'version' => 1,
        'registry' => $registry,
        'offline' => [
            'asn' => getIpInfoPolicyFileState($offlinePaths['asn'] ?? null),
            'country' => getIpInfoPolicyFileState($offlinePaths['country'] ?? null),
            'city' => getIpInfoPolicyFileState($offlinePaths['city'] ?? null),
        ],
        'ipinfoDisabled' => isIpInfoDisabled(),
        'apiKeyHash' => $apiKey !== '' ? hash('sha256', $apiKey) : null,
    ];
    $encoded = json_encode($policy, JSON_UNESCAPED_SLASHES);
    return hash(
        'sha256',
        is_string($encoded) ? $encoded : serialize($policy)
    );
}

function providerHttpGet($url, $timeoutSeconds)
{
    if (isset($GLOBALS['getIP_provider_http_get']) &&
        is_callable($GLOBALS['getIP_provider_http_get'])) {
        $result = call_user_func(
            $GLOBALS['getIP_provider_http_get'],
            $url,
            $timeoutSeconds
        );
        return is_string($result) ? $result : null;
    }
    $context = stream_context_create([
        'http' => [
            'timeout' => max(0.1, (float) $timeoutSeconds),
            'ignore_errors' => true,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $json = @file_get_contents($url, false, $context);
    return is_string($json) ? $json : null;
}

function providerString($value)
{
    if (is_string($value) || is_numeric($value)) {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }
    return null;
}

function isProviderServiceFailure($data)
{
    if (!is_array($data)) {
        return false;
    }
    foreach (['status', 'statusCode', 'status_code', 'http_status', 'code'] as $key) {
        if (isset($data[$key]) && is_numeric($data[$key])) {
            $status = (int) $data[$key];
            if ($status === 408 || $status === 429 || $status >= 500) {
                return true;
            }
        }
    }

    $messages = [];
    foreach (['error', 'message', 'reason', 'detail', 'details', 'title'] as $key) {
        if (!isset($data[$key])) {
            continue;
        }
        if (is_string($data[$key])) {
            $messages[] = $data[$key];
        } elseif (is_array($data[$key])) {
            $encoded = json_encode($data[$key]);
            if (is_string($encoded)) {
                $messages[] = $encoded;
            }
        }
    }
    return preg_match(
        '/rate[\s_-]*limit|too many requests|quota(?: has been)? exceeded|server error|' .
        'internal(?: server)? error|service unavailable|temporar(?:y|ily) unavailable|' .
        'bad gateway|gateway timeout|(?:request|connection|upstream) timed? out|' .
        '(?:server|service) overloaded/i',
        implode(' ', $messages)
    ) === 1;
}

function providerNestedValue($data, $path)
{
    $value = $data;
    foreach (explode('.', $path) as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return null;
        }
        $value = $value[$key];
    }
    return $value;
}

function roundProviderCoordinate($value)
{
    if (!is_numeric($value)) {
        return null;
    }
    $value = round((float) $value, 3);
    if ($value == 0.0) {
        $value = 0.0;
    }
    return $value;
}

function normalizeProviderResult($providerId, $data, $ip)
{
    if (!is_array($data)) {
        return null;
    }

    $isp = null;
    $city = null;
    $region = null;
    $countryName = null;
    $countryCode = null;
    $latitude = null;
    $longitude = null;
    $postal = null;
    $timezone = null;

    switch ($providerId) {
        case 'ipinfo':
            $mapped = [
                'org' => $data['org'] ?? null,
                'asn' => $data['asn'] ?? null,
                'as_name' => $data['as_name'] ?? null,
            ];
            $isp = normalizeIspName($mapped);
            $city = normalizeIpInfoCityName($data);
            $region = normalizeIpInfoRegionName($data);
            $countryName = normalizeIpInfoCountryName($data);
            $countryCode = normalizeIpInfoCountryCode($data);
            $coordinates = normalizeIpInfoCoordinates($data);
            $postal = providerString($data['postal'] ?? null);
            $timezone = providerString($data['timezone'] ?? null);
            break;

        case 'ipwhois':
            if (($data['success'] ?? true) === false) {
                return null;
            }
            $isp = providerString(providerNestedValue($data, 'connection.isp')) ??
                providerString(providerNestedValue($data, 'connection.org')) ??
                providerString($data['isp'] ?? null) ??
                providerString($data['org'] ?? null);
            $city = providerString($data['city'] ?? null);
            $region = providerString($data['region'] ?? null);
            $countryName = providerString($data['country'] ?? null);
            $countryCode = providerString($data['country_code'] ?? null);
            $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            break;

        case 'freeipapi':
            $isp = providerString($data['asnOrganization'] ?? null) ??
                providerString($data['asn'] ?? null);
            $city = providerString($data['cityName'] ?? null);
            $region = providerString($data['regionName'] ?? null);
            $countryName = providerString($data['countryName'] ?? null);
            $countryCode = providerString($data['countryCode'] ?? null);
            $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            break;

        case 'iplocate':
            $isp = providerString(providerNestedValue($data, 'asn.name')) ??
                providerString(providerNestedValue($data, 'network.autonomous_system_name')) ??
                providerString(providerNestedValue($data, 'network.autonomous_system_organization')) ??
                providerString($data['organization'] ?? null);
            $city = providerString($data['city'] ?? null);
            $region = providerString($data['subdivision'] ?? null);
            $countryName = providerString($data['country_name'] ?? null) ??
                providerString($data['country'] ?? null);
            $countryCode = providerString($data['country_code'] ?? null) ??
                providerString($data['country_code2'] ?? null);
            $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            break;

        case 'ip2location':
            $isp = providerString($data['as'] ?? null) ??
                providerString($data['as_name'] ?? null) ??
                providerString(providerNestedValue($data, 'asn.name')) ??
                providerString($data['asn'] ?? null);
            $city = providerString($data['city_name'] ?? null) ??
                providerString($data['city'] ?? null);
            $region = providerString($data['region_name'] ?? null) ??
                providerString($data['region'] ?? null);
            $countryName = providerString($data['country_name'] ?? null);
            $countryCode = providerString($data['country_code'] ?? null);
            $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            break;

        case 'ipapiis':
            $isp = providerString(providerNestedValue($data, 'company.name')) ??
                providerString(providerNestedValue($data, 'network.asn_name')) ??
                providerString(providerNestedValue($data, 'asn.name'));
            $city = providerString(providerNestedValue($data, 'location.city')) ??
                providerString($data['city'] ?? null);
            $region = providerString(providerNestedValue($data, 'location.region')) ??
                providerString($data['region'] ?? null);
            $countryName = providerString(providerNestedValue($data, 'location.country')) ??
                providerString($data['country'] ?? null);
            $countryCode = providerString(providerNestedValue($data, 'location.country_code')) ??
                providerString($data['country_code'] ?? null);
            $latitude = roundProviderCoordinate(providerNestedValue($data, 'location.latitude'));
            if ($latitude === null) {
                $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            }
            $longitude = roundProviderCoordinate(providerNestedValue($data, 'location.longitude'));
            if ($longitude === null) {
                $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            }
            break;

        case 'dbip':
            $isp = providerString($data['asn'] ?? null) ??
                providerString($data['organization'] ?? null);
            $city = providerString($data['city'] ?? null);
            $region = providerString($data['stateProv'] ?? null) ??
                providerString($data['region'] ?? null);
            $countryName = providerString($data['countryName'] ?? null);
            $countryCode = providerString($data['countryCode'] ?? null);
            $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            break;

        case 'geojs':
            $isp = providerString($data['organization'] ?? null) ??
                providerString($data['asn'] ?? null);
            $city = providerString($data['city'] ?? null);
            $region = providerString($data['region'] ?? null);
            $countryName = providerString($data['country'] ?? null);
            $countryCode = providerString($data['country_code'] ?? null);
            $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            break;

        case 'geolocationdb':
            $city = providerString($data['city'] ?? null);
            $region = providerString($data['state'] ?? null);
            $countryName = providerString($data['country_name'] ?? null);
            $countryCode = providerString($data['country_code'] ?? null);
            $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            break;

        case 'iplocation':
            $isp = providerString($data['isp'] ?? null) ??
                providerString($data['asn'] ?? null);
            $city = providerString($data['city'] ?? null);
            $region = providerString($data['region_name'] ?? null);
            $countryName = providerString($data['country_name'] ?? null);
            $countryCode = providerString($data['country_code2'] ?? null) ??
                providerString($data['country_code'] ?? null);
            $latitude = roundProviderCoordinate($data['latitude'] ?? null);
            $longitude = roundProviderCoordinate($data['longitude'] ?? null);
            break;

        default:
            return null;
    }

    $isp = normalizeProviderIspName($isp);
    if (isset($coordinates) && is_array($coordinates)) {
        $latitude = roundProviderCoordinate($coordinates[0]);
        $longitude = roundProviderCoordinate($coordinates[1]);
    }
    if (is_string($countryCode)) {
        $countryCode = strtoupper($countryCode);
        if (!preg_match('/^[A-Z]{2}$/', $countryCode)) {
            $countryCode = null;
        }
    }
    if (is_string($countryName) && preg_match('/^[A-Za-z]{2}$/', trim($countryName)) === 1) {
        if ($countryCode === null) {
            $countryCode = strtoupper(trim($countryName));
        }
        $countryName = null;
    }
    $latitude = is_numeric($latitude) ? roundProviderCoordinate($latitude) : null;
    $longitude = is_numeric($longitude) ? roundProviderCoordinate($longitude) : null;
    if ($latitude !== null && ($latitude < -90.0 || $latitude > 90.0)) {
        $latitude = null;
    }
    if ($longitude !== null && ($longitude < -180.0 || $longitude > 180.0)) {
        $longitude = null;
    }

    $location = normalizeApproximateLocation([
        'city' => $city,
        'region' => $region,
        'country' => $countryName,
        'countryCode' => $countryCode,
        'latitude' => $latitude,
        'longitude' => $longitude,
    ], $providerId);
    if ($isp === null && $location === null) {
        return null;
    }

    $rawIspInfo = ['ip' => $ip];
    if ($hostname = providerString($data['hostname'] ?? null)) {
        $rawIspInfo['hostname'] = $hostname;
    }
    if ($city !== null) {
        $rawIspInfo['city'] = $city;
    }
    if ($region !== null) {
        $rawIspInfo['region'] = $region;
    }
    if ($countryName !== null) {
        $rawIspInfo['country_name'] = $countryName;
    }
    if ($countryCode !== null) {
        $rawIspInfo['country'] = $countryCode;
        $rawIspInfo['country_code'] = $countryCode;
    }
    if ($latitude !== null && $longitude !== null) {
        $rawIspInfo['loc'] = $latitude . ',' . $longitude;
    }
    if ($isp !== null) {
        $rawIspInfo['org'] = $isp;
        $rawIspInfo['as_name'] = $isp;
    }
    if ($postal !== null) {
        $rawIspInfo['postal'] = $postal;
    }
    if ($timezone !== null) {
        $rawIspInfo['timezone'] = $timezone;
    }
    $rawIspInfo['source'] = $providerId;

    $response = [
        'rawIspInfo' => $rawIspInfo,
        'location' => $location,
    ];
    return rebuildIpInfoResponse($response, $ip);
}

function providerUrlFor($provider, $ip)
{
    $urlTemplate = $provider['url_template'] ?? '';
    if (!is_string($urlTemplate) || strpos($urlTemplate, '{ip}') === false) {
        return null;
    }
    $url = str_replace('{ip}', rawurlencode($ip), $urlTemplate);
    if (($provider['id'] ?? '') === 'ipinfo') {
        $apiKey = getIpInfoProviderApiKey($provider);
        if ($apiKey !== '') {
            $url .= (strpos($url, '?') === false ? '?' : '&') .
                'token=' . rawurlencode($apiKey);
        }
    }
    return $url;
}

function mergeEarlierProviderLocation($providerLocation, $earlierLocation)
{
    if (!is_array($providerLocation)) {
        return $earlierLocation;
    }
    if (!is_array($earlierLocation)) {
        return $providerLocation;
    }

    $providerHasPlace = array_key_exists('city', $providerLocation) ||
        array_key_exists('region', $providerLocation) ||
        array_key_exists('latitude', $providerLocation) ||
        array_key_exists('longitude', $providerLocation);
    $earlierHasPlace = array_key_exists('city', $earlierLocation) ||
        array_key_exists('region', $earlierLocation) ||
        array_key_exists('latitude', $earlierLocation) ||
        array_key_exists('longitude', $earlierLocation);

    if (!approximateLocationCountriesCompatible($providerLocation, $earlierLocation)) {
        if ($providerHasPlace) {
            return $providerLocation;
        }
        return $earlierLocation;
    }

    if ($providerHasPlace && $earlierHasPlace) {
        $providerCity = normalizeIpInfoText($providerLocation['city'] ?? null);
        $earlierCity = normalizeIpInfoText($earlierLocation['city'] ?? null);
        $providerRegion = normalizeIpInfoText($providerLocation['region'] ?? null);
        $earlierRegion = normalizeIpInfoText($earlierLocation['region'] ?? null);
        $providerCoordinates = normalizeIpInfoCoordinates($providerLocation);
        $earlierCoordinates = normalizeIpInfoCoordinates($earlierLocation);
        $placeConflict =
            (is_string($providerCity) && is_string($earlierCity) &&
             strcasecmp($providerCity, $earlierCity) !== 0) ||
            (is_string($providerRegion) && is_string($earlierRegion) &&
             strcasecmp($providerRegion, $earlierRegion) !== 0) ||
            (is_array($providerCoordinates) && is_array($earlierCoordinates) &&
             (abs($providerCoordinates[0] - $earlierCoordinates[0]) > 0.01 ||
              abs($providerCoordinates[1] - $earlierCoordinates[1]) > 0.01));
        if ($placeConflict) {
            return $providerLocation;
        }
    }

    if (!$providerHasPlace && $earlierHasPlace) {
        $merged = $earlierLocation;
        $merged = supplementLocationCountry($merged, $providerLocation);
        $merged['source'] = $earlierLocation['source'] ?? ($providerLocation['source'] ?? 'provider');
        $merged['approximate'] = true;
        return $merged;
    }

    $merged = $providerLocation;
    foreach (['city', 'region', 'latitude', 'longitude', 'lat', 'lon'] as $key) {
        if (!array_key_exists($key, $merged) && array_key_exists($key, $earlierLocation)) {
            $merged[$key] = $earlierLocation[$key];
        }
    }
    $merged = supplementLocationCountry($merged, $earlierLocation);
    $merged['approximate'] = true;
    return $merged;
}

function mergeLocationOnlyProviderResponse($retainedResponse, $providerResponse)
{
    if (!is_array($retainedResponse)) {
        return $providerResponse;
    }
    if (!is_array($providerResponse)) {
        return $retainedResponse;
    }

    $retainedLocation = is_array($retainedResponse['location'] ?? null)
        ? $retainedResponse['location']
        : null;
    $providerLocation = is_array($providerResponse['location'] ?? null)
        ? $providerResponse['location']
        : null;
    if (!is_array($retainedLocation)) {
        return $providerResponse;
    }
    if (!is_array($providerLocation)) {
        return $retainedResponse;
    }

    $mergedLocation = mergeEarlierProviderLocation(
        $providerLocation,
        $retainedLocation
    );
    $mergedSource = $mergedLocation['source'] ?? null;
    $providerSource = $providerLocation['source'] ?? null;
    $response = $retainedResponse;
    if (is_string($mergedSource) && is_string($providerSource) &&
        $mergedSource === $providerSource) {
        $response = $providerResponse;
    }
    $response['location'] = $mergedLocation;
    $ip = providerString(
        is_array($response['rawIspInfo'] ?? null)
            ? ($response['rawIspInfo']['ip'] ?? null)
            : null
    ) ?? '';
    return rebuildIpInfoResponse($response, $ip);
}

function mergeProviderResponseWithLocal($localJson, $providerResponse)
{
    if (!is_array($providerResponse)) {
        $local = is_string($localJson) ? json_decode($localJson, true) : null;
        $ip = is_array($local['rawIspInfo'] ?? null)
            ? providerString($local['rawIspInfo']['ip'] ?? null)
            : null;
        return rebuildIpInfoResponse($local, $ip ?? '');
    }
    $local = is_string($localJson) ? json_decode($localJson, true) : null;
    if (!is_array($local)) {
        $local = [];
    }

    $localRaw = is_array($local['rawIspInfo'] ?? null)
        ? $local['rawIspInfo']
        : [];
    $providerRaw = is_array($providerResponse['rawIspInfo'] ?? null)
        ? $providerResponse['rawIspInfo']
        : [];
    $raw = array_replace_recursive($localRaw, $providerRaw);

    $localLocation = is_array($local['location'] ?? null)
        ? $local['location']
        : null;
    $providerLocation = is_array($providerResponse['location'] ?? null)
        ? $providerResponse['location']
        : null;
    $location = mergeEarlierProviderLocation($providerLocation, $localLocation);

    $localIsp = normalizeIspName($localRaw);
    $providerIsp = normalizeIspName($providerRaw);
    $ip = providerString($localRaw['ip'] ?? null) ??
        providerString($providerRaw['ip'] ?? null) ??
        '';
    if ($providerIsp === null && $localIsp !== null) {
        $raw['org'] = $localIsp;
        $raw['as_name'] = $localIsp;
    }

    $response = [
        'rawIspInfo' => $raw,
    ];
    if ($location !== null) {
        $response['location'] = $location;
    }
    return rebuildIpInfoResponse($response, $ip);
}

function getIspInfoProviderFallback(
    $ip,
    $serverLocationCacheFile = null,
    $automaticRegistryCandidates = null
)
{
    if (isIpInfoDisabled()) {
        return null;
    }
    if (!isPublicIpAddress($ip)) {
        return null;
    }
    $registry = loadIpProviderRegistry($automaticRegistryCandidates);
    $policy = getIpInfoCachePolicyFingerprint($registry);
    $cached = getPositiveProviderCache($ip, $policy);
    if (is_array($cached)) {
        return json_encode(finalizeIpInfoDistance(
            $cached,
            $registry,
            $serverLocationCacheFile
        ));
    }
    if (getNegativeProviderCache($ip, $policy)) {
        return null;
    }

    $localJson = getIspInfo_ipinfoOfflineDb($ip);
    $timeout = getIpInfoProviderTimeout($registry);
    $maxAttempts = isset($registry['max_attempts'])
        ? max(1, min(8, (int) $registry['max_attempts']))
        : 8;
    $attempted = 0;
    $providerResponse = null;
    $locationOnlyProviderResponse = null;

    foreach ($registry['providers'] as $provider) {
        if ($attempted >= $maxAttempts) {
            break;
        }
        if (($provider['enabled'] ?? false) !== true) {
            continue;
        }
        $providerId = $provider['id'] ?? '';
        if ($providerId === '' || isProviderCoolingDown($providerId, $policy)) {
            continue;
        }
        $attempted++;
        $url = providerUrlFor($provider, $ip);
        if (!is_string($url)) {
            setProviderCooldown($providerId, $policy, $registry);
            continue;
        }
        $json = providerHttpGet($url, $timeout);
        if (!is_string($json)) {
            setProviderCooldown($providerId, $policy, $registry);
            continue;
        }
        $data = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            setProviderCooldown($providerId, $policy, $registry);
            continue;
        }
        $normalized = normalizeProviderResult(
            $provider['normalizer'] ?? $providerId,
            $data,
            $ip
        );
        if (!is_array($normalized)) {
            if (isProviderServiceFailure($data)) {
                setProviderCooldown($providerId, $policy, $registry);
            }
            continue;
        }
        $normalizedIsp = normalizeIspName(
            is_array($normalized['rawIspInfo'] ?? null)
                ? $normalized['rawIspInfo']
                : null
        );
        if ($normalizedIsp === null) {
            $locationOnlyProviderResponse =
                mergeLocationOnlyProviderResponse(
                    $locationOnlyProviderResponse,
                    $normalized
                );
            continue;
        }
        if (is_array($locationOnlyProviderResponse['location'] ?? null) &&
            is_array($normalized['location'] ?? null)) {
            $normalized['location'] = mergeEarlierProviderLocation(
                $normalized['location'],
                $locationOnlyProviderResponse['location']
            );
            $normalized = rebuildIpInfoResponse($normalized, $ip);
        } elseif (is_array($locationOnlyProviderResponse['location'] ?? null) &&
            !is_array($normalized['location'] ?? null)) {
            $normalized['location'] = $locationOnlyProviderResponse['location'];
            $normalized = rebuildIpInfoResponse($normalized, $ip);
        }
        $providerResponse = $normalized;
        break;
    }

    $selectedProviderResponse = $providerResponse ?: $locationOnlyProviderResponse;
    $response = mergeProviderResponseWithLocal($localJson, $selectedProviderResponse);
    if (is_array($response)) {
        $response = finalizeIpInfoDistance(
            $response,
            $registry,
            $serverLocationCacheFile
        );
        setPositiveProviderCache($ip, $response, $policy, $registry);
        return json_encode($response);
    }
    setNegativeProviderCache($ip, $policy, $registry);
    return null;
}

function readIpInfoMmdb($ip, $path)
{
    if (!is_string($path) || $path === '' || !file_exists($path) || !is_readable($path)) {
        return null;
    }
    if (!class_exists('MaxMind\\Db\\Reader')) {
        return null;
    }
    try {
        $reader = new MaxMind\Db\Reader($path);
        $data = $reader->get($ip);
        return is_array($data) ? $data : null;
    } catch (Throwable $e) {
        return null;
    }
}

function getIspInfo_ipinfoOfflineDb($ip)
{
    if (isIpInfoDisabled()) {
        return null;
    }
    if (isset($GLOBALS['getIP_offline_lookup']) &&
        is_callable($GLOBALS['getIP_offline_lookup'])) {
        $result = call_user_func($GLOBALS['getIP_offline_lookup'], $ip);
        return is_string($result) ? $result : null;
    }

    $offlinePaths = getEffectiveIpInfoOfflineDbPaths();
    $asnPath = $offlinePaths['asn'];
    $countryPath = $offlinePaths['country'];
    $cityPath = $offlinePaths['city'];

    $rawData = [];
    $asnData = readIpInfoMmdb($ip, $asnPath);
    if (is_array($asnData)) {
        $rawData = array_replace_recursive($rawData, $asnData);
    }
    $countryData = null;
    if (is_string($countryPath) && $countryPath !== '' && $countryPath !== $asnPath) {
        $countryData = readIpInfoMmdb($ip, $countryPath);
        if (is_array($countryData)) {
            $rawData = array_replace_recursive($rawData, $countryData);
        }
    }
    $cityData = null;
    if (is_string($cityPath) && $cityPath !== '') {
        $cityData = readIpInfoMmdb($ip, $cityPath);
        if (is_array($cityData)) {
            $rawData = array_replace_recursive($rawData, $cityData);
        }
    }
    if (count($rawData) === 0) {
        return null;
    }

    $isp = normalizeIspName(is_array($asnData) ? $asnData : $rawData);
    if ($isp === null) {
        $isp = normalizeIspName($rawData);
    }

    $location = null;
    if (is_array($cityData)) {
        $citySource = (isset($cityData['location']) || isset($cityData['subdivisions']) || isset($cityData['city']['names']))
            ? 'maxmind_mmdb'
            : 'ipinfo_city_mmdb';
        $location = normalizeApproximateLocation($cityData, $citySource);
    }
    if (is_array($location) &&
        (!array_key_exists('country', $location) || !array_key_exists('countryCode', $location))) {
        if (is_array($countryData)) {
            $countrySource = (isset($countryData['location']) || isset($countryData['subdivisions']) || isset($countryData['country']['names']))
                ? 'maxmind_country_mmdb'
                : 'ipinfo_country_mmdb';
            $countryLocation = normalizeApproximateLocation($countryData, $countrySource);
            $location = supplementLocationCountry($location, $countryLocation);
        }
        if (is_array($asnData) &&
            (!array_key_exists('country', $location) || !array_key_exists('countryCode', $location))) {
            $asnLocation = normalizeApproximateLocation($asnData, 'ipinfo_mmdb');
            $location = supplementLocationCountry($location, $asnLocation);
        }
    }
    if (!is_array($location) && is_array($countryData)) {
        $countrySource = (isset($countryData['location']) || isset($countryData['subdivisions']) || isset($countryData['country']['names']))
            ? 'maxmind_country_mmdb'
            : 'ipinfo_country_mmdb';
        $location = normalizeApproximateLocation($countryData, $countrySource);
    }
    if (!is_array($location) && is_array($asnData)) {
        $location = normalizeApproximateLocation($asnData, 'ipinfo_mmdb');
    }

    if ($isp === null && $location === null) {
        return null;
    }

    if ($isp !== null) {
        $rawData['as_name'] = $isp;
    }

    $response = [
        'rawIspInfo' => sanitizeIpInfoRawIspInfo($rawData, 'offline_mmdb'),
    ];
    if ($location !== null) {
        $response['location'] = $location;
    }
    return json_encode(rebuildIpInfoResponse($response, $ip));
}

function formatResponse_simple($ip, $ispName = null)
{
    $processedString = $ip;
    if (is_string($ispName)) {
        $processedString .= ' - ' . $ispName;
    }
    return json_encode([
        'processedString' => $processedString,
        'rawIspInfo' => '',
    ]);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    header('Content-Type: application/json; charset=utf-8');
    if (isset($_GET['cors'])) {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST');
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, s-maxage=0');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');

$ip = getClientIp();
$proxyIp = getenv('HIDE_PROXY_IP');
$packIp = function ($address) {
    $packed = inet_pton($address);
    if (is_string($packed) && strlen($packed) === 16 &&
        substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        return substr($packed, 12);
    }
    return $packed;
};
if (is_string($proxyIp) && filter_var($proxyIp, FILTER_VALIDATE_IP) !== false &&
    ($packIp($ip) === $packIp($proxyIp) ||
     (isset($_SERVER['HTTP_X_FORWARDED_FOR']) &&
      in_array($proxyIp, array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])), true)) ||
     (isset($_SERVER['HTTP_X_REAL_IP']) && trim($_SERVER['HTTP_X_REAL_IP']) === $proxyIp))) {
    echo formatResponse_simple('');
} elseif (isset($_GET['isp'])) {
    if (isIpInfoDisabled()) {
        echo formatResponse_simple($ip);
    } else {
        $localIpInfo = getLocalOrPrivateIpInfo($ip);
        if (is_string($localIpInfo)) {
            echo formatResponse_simple($ip, $localIpInfo);
        } else {
            $r = getIspInfoProviderFallback($ip);
            if (!is_null($r)) {
                echo $r;
            } else {
                echo formatResponse_simple($ip);
            }
        }
    }
} else {
    echo formatResponse_simple($ip);
}
}
