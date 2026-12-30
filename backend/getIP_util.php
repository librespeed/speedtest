<?php

/**
 * Normalize and validate an IP address candidate from a request header.
 *
 * Trims whitespace, takes the first comma-separated token (for XFF-like
 * headers that may contain a chain of addresses), and validates the result
 * with filter_var().
 *
 * @param string $raw       Raw header value.
 * @param int    $extraFlags Additional FILTER_FLAG_* flags (e.g. FILTER_FLAG_IPV6).
 *
 * @return string|false The validated IP string, or false on failure.
 */
function normalizeCandidateIp($raw, $extraFlags = 0)
{
    $ip = trim($raw);
    // For XFF-like values, take the first address before a comma.
    if (($pos = strpos($ip, ',')) !== false) {
        $ip = trim(substr($ip, 0, $pos));
    }
    if ($ip === '') {
        return false;
    }
    return filter_var($ip, FILTER_VALIDATE_IP, $extraFlags);
}

/**
 * @return string
 */
function getClientIp()
{
    // Cloudflare IPv6 header — must be a valid IPv6 address.
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IPV6'])) {
        $ip = normalizeCandidateIp($_SERVER['HTTP_CF_CONNECTING_IPV6'], FILTER_FLAG_IPV6);
        if ($ip !== false) {
            return preg_replace('/^::ffff:/', '', $ip);
        }
    }
    // Other forwarding / proxy headers — accept any valid IP.
    foreach (['HTTP_CLIENT_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $header) {
        if (!empty($_SERVER[$header])) {
            $ip = normalizeCandidateIp($_SERVER[$header]);
            if ($ip !== false) {
                return preg_replace('/^::ffff:/', '', $ip);
            }
        }
    }
    // Fallback: REMOTE_ADDR is set by the web server and is always a single IP.
    $ip = normalizeCandidateIp($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip !== false) {
        return preg_replace('/^::ffff:/', '', $ip);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

/**
 * Extract approximate location from the existing ipinfo API or offline record.
 */
function getApproximateIpLocation($data, $source)
{
    $location = [];
    foreach (['city', 'region'] as $key) {
        $value = $data[$key] ?? null;
        if (is_string($value) && trim($value) !== '' && preg_match('//u', $value) === 1 && !preg_match('/[\x00-\x1f\x7f]/', $value)) {
            $location[$key] = trim($value);
        }
    }
    $code = $data['country'] ?? null;
    if (is_string($code) && preg_match('/^[a-zA-Z]{2}$/D', trim($code)) === 1) {
        $code = strtoupper(trim($code));
    } else {
        $code = null;
    }
    $name = $data['country_name'] ?? null;
    if (!is_string($name) || trim($name) === '' || preg_match('//u', $name) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $name)) {
        $name = null;
    } else {
        $name = trim($name);
    }
    if ($name !== null || $code !== null) {
        $location['country'] = $name ?? $code;
    }
    if ($name !== null) {
        $location['countryName'] = $name;
    }
    if ($code !== null) {
        $location['countryCode'] = $code;
    }
    $loc = $data['loc'] ?? null;
    if (is_string($loc) && substr_count($loc, ',') === 1) {
        list($latitude, $longitude) = array_map('trim', explode(',', $loc, 2));
        if (is_numeric($latitude) && is_numeric($longitude)) {
            $latitude = (float) $latitude;
            $longitude = (float) $longitude;
            if (is_finite($latitude) && is_finite($longitude) && $latitude >= -90 && $latitude <= 90 && $longitude >= -180 && $longitude <= 180) {
                $location['latitude'] = round($latitude, 3);
                $location['longitude'] = round($longitude, 3);
                $location['lat'] = $location['latitude'];
                $location['lon'] = $location['longitude'];
            }
        }
    }
    if (!$location) {
        return null;
    }
    $location['approximate'] = true;
    $location['source'] = $source;
    return $location;
}

function encodeIpInfoResponse($processedString, $data, $source)
{
    $response = [
        'processedString' => $processedString,
        'rawIspInfo' => $data ?: '',
    ];
    $location = getApproximateIpLocation($data, $source);
    if ($location !== null) {
        $response['location'] = $location;
    }
    return json_encode($response);
}
