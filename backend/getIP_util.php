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
    if (!is_string($raw)) {
        return false;
    }
    $ip = trim($raw);
    // Header values such as X-Forwarded-For may contain an address chain.
    if (($pos = strpos($ip, ',')) !== false) {
        $ip = trim(substr($ip, 0, $pos));
    }
    if ($ip === '') {
        return false;
    }
    return filter_var($ip, FILTER_VALIDATE_IP, $extraFlags);
}

/**
 * Match an IP against an exact address or CIDR network.
 *
 * @param string $ip
 * @param string $network
 * @return bool
 */
function isIpInCidr($ip, $network)
{
    $network = trim($network);
    if ($network === '') {
        return false;
    }
    if (strpos($network, '/') === false) {
        $networkIp = normalizeCandidateIp($network);
        $candidateIp = normalizeCandidateIp($ip);
        if ($networkIp === false || $candidateIp === false) {
            return false;
        }
        $networkPacked = @inet_pton($networkIp);
        $candidatePacked = @inet_pton($candidateIp);
        if ($networkPacked === false || $candidatePacked === false) {
            return false;
        }
        if (strlen($networkPacked) === 16 &&
            substr($networkPacked, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $networkPacked = substr($networkPacked, 12);
        }
        if (strlen($candidatePacked) === 16 &&
            substr($candidatePacked, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $candidatePacked = substr($candidatePacked, 12);
        }
        return strlen($networkPacked) === strlen($candidatePacked) &&
            hash_equals($networkPacked, $candidatePacked);
    }
    list($networkAddress, $prefixText) = explode('/', $network, 2);
    $networkAddress = normalizeCandidateIp($networkAddress);
    $prefix = filter_var($prefixText, FILTER_VALIDATE_INT);
    $ipPacked = @inet_pton($ip);
    $networkPacked = @inet_pton($networkAddress);
    if ($ipPacked === false || $networkPacked === false || $prefix === false ||
        strlen($ipPacked) !== strlen($networkPacked)) {
        return false;
    }
    $prefixMax = strlen($ipPacked) * 8;
    if ($prefix < 0 || $prefix > $prefixMax) {
        return false;
    }
    $fullBytes = intdiv($prefix, 8);
    $remainingBits = $prefix % 8;
    if ($fullBytes > 0 &&
        substr($ipPacked, 0, $fullBytes) !== substr($networkPacked, 0, $fullBytes)) {
        return false;
    }
    if ($remainingBits === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
    $ipByte = ord($ipPacked[$fullBytes]);
    $networkByte = ord($networkPacked[$fullBytes]);
    return ($ipByte & $mask) === ($networkByte & $mask);
}

/**
 * Return true only for globally routable/unicast public IP addresses.
 */
function isPublicIpAddress($ip)
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    $ipv4Reserved = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];
    $ipv6Reserved = [
        '::/128',
        '::1/128',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/32',
        '2001:2::/48',
        '2001:db8::/32',
        '2001:10::/28',
        '2002::/16',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];
    $reserved = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        ? $ipv4Reserved
        : $ipv6Reserved;
    foreach ($reserved as $network) {
        if (isIpInCidr($ip, $network)) {
            return false;
        }
    }
    return (bool) filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    );
}

function getTrustedProxyNetworks()
{
    $value = getenv('TRUSTED_PROXIES');
    if (!is_string($value) || trim($value) === '') {
        $value = getenv('TRUSTED_PROXY_IPS');
    }
    if (!is_string($value) || trim($value) === '') {
        if (isset($_ENV['TRUSTED_PROXIES']) && is_string($_ENV['TRUSTED_PROXIES'])) {
            $value = $_ENV['TRUSTED_PROXIES'];
        } elseif (isset($_ENV['TRUSTED_PROXY_IPS']) && is_string($_ENV['TRUSTED_PROXY_IPS'])) {
            $value = $_ENV['TRUSTED_PROXY_IPS'];
        }
    }
    if ((!is_string($value) || trim($value) === '') && defined('TRUSTED_PROXIES')) {
        $value = constant('TRUSTED_PROXIES');
    }
    if (!is_string($value) || trim($value) === '') {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode(',', $value))));
}

function isTrustedProxyIp($ip)
{
    foreach (getTrustedProxyNetworks() as $network) {
        if (isIpInCidr($ip, $network)) {
            return true;
        }
    }
    return false;
}

function getForwardedClientIp($value, $trustedNetworks)
{
    if (!is_string($value) || trim($value) === '') {
        return false;
    }
    foreach (array_reverse(explode(',', $value)) as $token) {
        $candidate = normalizeCandidateIp($token);
        if ($candidate === false) {
            continue;
        }
        $trusted = false;
        foreach ($trustedNetworks as $network) {
            if (isIpInCidr($candidate, $network)) {
                $trusted = true;
                break;
            }
        }
        if (!$trusted) {
            return $candidate;
        }
    }
    return false;
}

/**
 * @return string
 */
function getClientIp()
{
    $remote = normalizeCandidateIp($_SERVER['REMOTE_ADDR'] ?? '');
    if ($remote === false) {
        return $_SERVER['REMOTE_ADDR'] ?? '';
    }
    $remote = preg_replace('/^::ffff:/', '', $remote);

    // Forwarding headers are accepted only when the immediate peer is an
    // explicitly trusted proxy. This prevents clients from selecting provider
    // lookup targets or consuming provider quota with arbitrary X-Forwarded-*.
    if (!isTrustedProxyIp($remote)) {
        return preg_replace('/^::ffff:/', '', $remote);
    }

    $trustedNetworks = getTrustedProxyNetworks();
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IPV6']) && count($trustedNetworks) > 0) {
        $ip = normalizeCandidateIp($_SERVER['HTTP_CF_CONNECTING_IPV6'], FILTER_FLAG_IPV6);
        if ($ip !== false) {
            return preg_replace('/^::ffff:/', '', $ip);
        }
    }
    foreach (['HTTP_CLIENT_IP', 'HTTP_X_REAL_IP'] as $header) {
        if (!empty($_SERVER[$header])) {
            $ip = normalizeCandidateIp($_SERVER[$header]);
            if ($ip !== false) {
                return preg_replace('/^::ffff:/', '', $ip);
            }
        }
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ip = getForwardedClientIp($_SERVER['HTTP_X_FORWARDED_FOR'], $trustedNetworks);
        if ($ip !== false) {
            return preg_replace('/^::ffff:/', '', $ip);
        }
    }
    // Fallback: REMOTE_ADDR is set by the web server and is always a single IP.
    $ip = normalizeCandidateIp($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip !== false) {
        return preg_replace('/^::ffff:/', '', $ip);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}
