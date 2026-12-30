<?php

function normalizeProviderIp($ip){
    if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    $packed = inet_pton($ip);
    if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
        return inet_ntop(substr($packed, 12));
    }
    return $ip;
}

function isProviderPublicIp($ip){
    $ip = normalizeProviderIp($ip);
    if ($ip === false || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return false;
    }
    $packed = inet_pton($ip);
    $reserved = strlen($packed) === 4 ? [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10],
        ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12],
        ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
        ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
        ['224.0.0.0', 4], ['240.0.0.0', 4],
    ] : [
        ['::', 3], ['4000::', 2], ['8000::', 1],
        ['2001::', 32], ['2001:2::', 48], ['2001:10::', 28],
        ['2001:db8::', 32], ['2002::', 16], ['3fff::', 20],
    ];
    foreach ($reserved as $network) {
        $prefix = $network[1];
        $networkPacked = inet_pton($network[0]);
        $bytes = intdiv($prefix, 8);
        $bits = $prefix % 8;
        if (substr($packed, 0, $bytes) === substr($networkPacked, 0, $bytes) &&
            ($bits === 0 || (ord($packed[$bytes]) & (0xff << (8 - $bits))) ===
                (ord($networkPacked[$bytes]) & (0xff << (8 - $bits))))) {
            return false;
        }
    }
    return true;
}

function fetchProviderResponse($url){
    if (!function_exists('curl_init') || !(curl_version()['features'] & CURL_VERSION_ASYNCHDNS)) {
        error_log('ipwho.is fallback requires PHP cURL with asynchronous DNS');
        return null;
    }
    $curl = curl_init($url);
    if ($curl === false) {
        return null;
    }
    $body = '';
    curl_setopt_array($curl, [
        CURLOPT_TIMEOUT_MS => 1500,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$body) {
            if (strlen($body) + strlen($chunk) > 65536) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $success = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    unset($curl);
    return $success === true && $status >= 200 && $status < 300 ? $body : null;
}

function getIspInfo_ipwhois($ip){
    $ip = normalizeProviderIp($ip);
    if (!isProviderPublicIp($ip)) {
        return null;
    }
    $json = fetchProviderResponse('https://ipwho.is/' . rawurlencode($ip));
    if (!is_string($json) || strlen($json) > 65536) {
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data) || ($data['success'] ?? null) !== true) {
        return null;
    }
    if (isset($data['ip']) && (!is_string($data['ip']) || @inet_pton($data['ip']) !== inet_pton($ip))) {
        return null;
    }
    $connection = isset($data['connection']) && is_array($data['connection']) ? $data['connection'] : [];
    $isp = null;
    foreach ([$connection['isp'] ?? null, $connection['org'] ?? null, $data['isp'] ?? null, $data['org'] ?? null] as $candidate) {
        if (!is_string($candidate)) {
            continue;
        }
        $candidate = trim(preg_replace('/^(?:AS|ASN)\s*\d+\s*(?:[-:]\s*)?/i', '', trim($candidate)));
        if ($candidate !== '' && !preg_match('/^(?:(?:AS|ASN)\s*)?\d+$/i', $candidate)) {
            $isp = $candidate;
            break;
        }
    }
    if ($isp === null) {
        return null;
    }
    $raw = ['org' => $isp, 'source' => 'ipwhois'];
    $processed = $ip . ' - ' . $isp;
    if (isset($data['country_code']) && is_string($data['country_code']) &&
        preg_match('/^[A-Za-z]{2}$/D', $data['country_code'])) {
        $raw['country'] = strtoupper($data['country_code']);
        $processed .= ', ' . $raw['country'];
    }
    return json_encode(['processedString' => $processed, 'rawIspInfo' => $raw]);
}
