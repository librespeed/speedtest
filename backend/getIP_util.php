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
 * Match IPv4 and IPv6 addresses against an exact address or CIDR network.
 */
function isIpInCidr($ip, $network)
{
    $ip = normalizeProxyCandidateIp($ip);
    $parts = explode('/', trim($network));
    if ($ip === false || count($parts) > 2 ||
        filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
        return false;
    }
    $networkPacked = inet_pton($parts[0]);
    $mapped = strlen($networkPacked) === 16 &&
        substr($networkPacked, 0, 12) === str_repeat("\0", 10) . "\xff\xff";
    $prefix = count($parts) === 1 ? strlen($networkPacked) * 8 : $parts[1];
    if (!is_int($prefix) && (!is_string($prefix) || !preg_match('/\A[0-9]+\z/', $prefix))) {
        return false;
    }
    $prefix = (int) $prefix;
    if ($prefix < 0 || $prefix > strlen($networkPacked) * 8) {
        return false;
    }
    if ($mapped) {
        if ($prefix < 96) {
            return false;
        }
        $networkPacked = substr($networkPacked, 12);
        $prefix -= 96;
    }
    $ipPacked = inet_pton($ip);
    if (strlen($ipPacked) !== strlen($networkPacked)) {
        return false;
    }
    $bytes = intdiv($prefix, 8);
    $bits = $prefix % 8;
    if (substr($ipPacked, 0, $bytes) !== substr($networkPacked, 0, $bytes)) {
        return false;
    }
    return $bits === 0 ||
        (ord($ipPacked[$bytes]) & (0xff << (8 - $bits))) ===
        (ord($networkPacked[$bytes]) & (0xff << (8 - $bits)));
}

function getTrustedProxyNetworks()
{
    $value = getenv('TRUSTED_PROXIES');
    if (!is_string($value) || trim($value) === '') {
        $value = getenv('TRUSTED_PROXY_IPS');
    }
    if (!is_string($value) || trim($value) === '') {
        if (isset($_ENV['TRUSTED_PROXIES']) && is_string($_ENV['TRUSTED_PROXIES']) && trim($_ENV['TRUSTED_PROXIES']) !== '') {
            $value = $_ENV['TRUSTED_PROXIES'];
        } elseif (isset($_ENV['TRUSTED_PROXY_IPS']) && is_string($_ENV['TRUSTED_PROXY_IPS'])) {
            $value = $_ENV['TRUSTED_PROXY_IPS'];
        }
    }
    return is_string($value) && trim($value) !== '' ? array_map('trim', explode(',', $value)) : [];
}

function isTrustedProxyIp($ip, $networks)
{
    foreach ($networks as $network) {
        if (isIpInCidr($ip, $network)) {
            return true;
        }
    }
    return false;
}

/**
 * @return string
 */
function getClientIp()
{
    $remote = normalizeProxyCandidateIp($_SERVER['REMOTE_ADDR'] ?? '');
    if ($remote === false) {
        return $_SERVER['REMOTE_ADDR'] ?? '';
    }
    $networks = getTrustedProxyNetworks();
    if (!isTrustedProxyIp($remote, $networks)) {
        return $remote;
    }

    foreach (['HTTP_CF_CONNECTING_IPV6', 'HTTP_CLIENT_IP', 'HTTP_X_REAL_IP'] as $header) {
        if (!empty($_SERVER[$header]) && is_string($_SERVER[$header])) {
            $flags = $header === 'HTTP_CF_CONNECTING_IPV6' ? FILTER_FLAG_IPV6 : 0;
            $ip = normalizeProxyCandidateIp($_SERVER[$header], $flags);
            if ($ip !== false) {
                return $ip;
            }
        }
    }
    $forwarded = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if (is_string($forwarded) && $forwarded !== '') {
        foreach (array_reverse(explode(',', $forwarded)) as $token) {
            $ip = normalizeProxyCandidateIp($token);
            if ($ip === false) {
                return $remote;
            }

            if (!isTrustedProxyIp($ip, $networks)) {
                return $ip;
            }
        }
    }
    return $remote;
}

/**
 * Validate a single proxy hop, converting IPv4-mapped IPv6 to IPv4.
 *
 * @return string|false
 */
function normalizeProxyCandidateIp($raw, $extraFlags = 0)
{
    if (!is_string($raw)) {
        return false;
    }
    $ip = trim($raw);
    if (strpos($ip, ',') !== false) {
        return false;
    }
    $ip = normalizeCandidateIp($ip, $extraFlags);
    if ($ip === false) {
        return false;
    }
    $packed = inet_pton($ip);
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        return inet_ntop(substr($packed, 12));
    }
    return $ip;
}
