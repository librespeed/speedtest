<?php

function redactTelemetryText($text)
{
    if (!is_string($text)) {
        return $text;
    }
    $ipv4Regex = '/(?:(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\\.){3}(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)/';
    $ipv6Regex = '/(([0-9a-fA-F]{1,4}:){7,7}[0-9a-fA-F]{1,4}|([0-9a-fA-F]{1,4}:){1,7}:|([0-9a-fA-F]{1,4}:){1,6}:[0-9a-fA-F]{1,4}|([0-9a-fA-F]{1,4}:){1,5}(:[0-9a-fA-F]{1,4}){1,2}|([0-9a-fA-F]{1,4}:){1,4}(:[0-9a-fA-F]{1,4}){1,3}|([0-9a-fA-F]{1,4}:){1,3}(:[0-9a-fA-F]{1,4}){1,4}|([0-9a-fA-F]{1,4}:){1,2}(:[0-9a-fA-F]{1,4}){1,5}|[0-9a-fA-F]{1,4}:((:[0-9a-fA-F]{1,4}){1,6})|:((:[0-9a-fA-F]{1,4}){1,7}|:)|fe80:(:[0-9a-fA-F]{0,4}){0,4}%[0-9a-zA-Z]{1,}|::(ffff(:0{1,4}){0,1}:){0,1}((25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])\\.){3,3}(25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])|([0-9a-fA-F]{1,4}:){1,4}:((25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])\\.){3,3}(25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9]))/';
    $hostnameRegex = '/"hostname":"([^\\\\"]|\\\\")*"/';

    $text = preg_replace($ipv4Regex, '0.0.0.0', $text);
    $text = preg_replace($ipv6Regex, '0.0.0.0', $text);
    $text = preg_replace($hostnameRegex, '"hostname":"REDACTED"', $text);
    return is_string($text) ? $text : '';
}

function getSafeTelemetryIspInfoPayload()
{
    return '{"processedString":"0.0.0.0","rawIspInfo":""}';
}

function findTelemetryLogJsonEnd($log, $start)
{
    $length = strlen($log);
    $depth = 0;
    $arrayDepth = 0;
    $inString = false;
    $escaped = false;
    for ($position = $start; $position < $length; $position++) {
        $character = $log[$position];
        if ($inString) {
            if ($escaped) {
                $escaped = false;
            } elseif ($character === '\\') {
                $escaped = true;
            } elseif ($character === '"') {
                $inString = false;
            }
            continue;
        }
        if ($character === '"') {
            $inString = true;
        } elseif ($character === '[') {
            $arrayDepth++;
        } elseif ($character === '{') {
            $depth++;
        } elseif ($character === ']' && $arrayDepth > 0) {
            $arrayDepth--;
            if ($arrayDepth === 0 && $depth === 0) {
                return $position;
            }
        } elseif ($character === '}' && $depth > 0) {
            $depth--;
            if ($depth === 0 && $arrayDepth === 0) {
                return $position;
            }
        }
    }
    return null;
}

function getTelemetryLogEntrySuffix($log, $offset)
{
    if (preg_match('/\A(,\s*took\s*[0-9]+ms[^\r\n]*)/', substr($log, $offset), $matches) === 1) {
        return $matches[1];
    }
    return null;
}

function redactTelemetryLog($log)
{
    if (!is_string($log)) {
        return $log;
    }

    $safePayload = getSafeTelemetryIspInfoPayload();
    $redacted = '';
    $cursor = 0;
    $length = strlen($log);
    while (
        preg_match(
            '/^[^\r\n]*?[0-9]+:\s*IP:\s*/m',
            $log,
            $match,
            PREG_OFFSET_CAPTURE,
            $cursor
        ) === 1
    ) {
        $entryStart = $match[0][1];
        $jsonStart = $entryStart + strlen($match[0][0]);
        $redacted .= substr($log, $cursor, $jsonStart - $cursor);

        $jsonEnd = findTelemetryLogJsonEnd($log, $jsonStart);
        if ($jsonEnd === null) {
            $lineEnd = strpos($log, "\n", $jsonStart);
            $lineEnd = $lineEnd === false ? $length : $lineEnd;
            $remaining = substr($log, $jsonStart, $lineEnd - $jsonStart);
            $suffix = null;
            if (preg_match('/,\s*took\s*[0-9]+ms[^\r\n]*$/', $remaining, $matches) === 1) {
                $suffix = $matches[0];
            }
            $redacted .= $safePayload . ($suffix !== null ? $suffix : '');
            $cursor = $lineEnd < $length ? $lineEnd + 1 : $length;
            if ($cursor < $length) {
                continue;
            }
            break;
        }

        $payload = substr($log, $jsonStart, $jsonEnd - $jsonStart + 1);
        $decoded = json_decode($payload, true);
        $redactedPayload = is_array($decoded) && !preg_match('/^\s*\[/', $payload)
            ? redactTelemetryIspInfo($payload)
            : $safePayload;
        if (!is_string($redactedPayload)) {
            $redactedPayload = $safePayload;
        }
        $suffix = getTelemetryLogEntrySuffix($log, $jsonEnd + 1);
        if ($suffix === null) {
            $redacted .= $redactedPayload;
            $next = substr($log, $jsonEnd + 1);
            if (substr(ltrim($next), 0, 1) === ',') {
                $lineEnd = strpos($log, "\n", $jsonEnd + 1);
                $cursor = $lineEnd === false ? $length : $lineEnd + 1;
            } else {
                $cursor = $jsonEnd + 1;
            }
            if ($cursor < $length) {
                continue;
            }
            break;
        }

        $redacted .= $redactedPayload . $suffix;
        $cursor = $jsonEnd + 1 + strlen($suffix);
    }
    $redacted .= substr($log, $cursor);
    return redactTelemetryText($redacted);
}

function redactTelemetryIspInfo($ispinfo)
{
    $decoded = json_decode($ispinfo, true);
    if (!is_array($decoded)) {
        return getSafeTelemetryIspInfoPayload();
    }
    if (!array_key_exists('processedString', $decoded) &&
        !array_key_exists('rawIspInfo', $decoded)) {
        return getSafeTelemetryIspInfoPayload();
    }

    foreach (
        [
            'location',
            'city',
            'region',
            'country',
            'countryName',
            'countryCode',
            'country_name',
            'country_code',
            'loc',
            'latitude',
            'longitude',
            'lat',
            'lon',
            'postal',
            'postal_code',
            'timezone',
            'time_zone',
            'metro',
        ] as $key
    ) {
        unset($decoded[$key]);
    }

    if (isset($decoded['rawIspInfo']) && is_array($decoded['rawIspInfo'])) {
        $raw = $decoded['rawIspInfo'];
        $kept = [];

        foreach (
            [
                'org',
                'as_name',
                'organization',
                'isp',
                'network_name',
                'organization_name',
                'autonomous_system_organization',
                'as_number',
                'asn_name',
                'domain',
                'network',
                'route',
                'type',
            ] as $key
        ) {
            if (array_key_exists($key, $raw) && is_string($raw[$key])) {
                $kept[$key] = $raw[$key];
            } elseif (array_key_exists($key, $raw) && is_numeric($raw[$key])) {
                $kept[$key] = $raw[$key];
            }
        }

        if (isset($raw['asn']) && is_array($raw['asn']) &&
            isset($raw['asn']['name']) && is_string($raw['asn']['name'])) {
            $kept['asn'] = ['name' => $raw['asn']['name']];
        } elseif (isset($raw['asn']) && is_string($raw['asn'])) {
            $kept['asn'] = $raw['asn'];
        }

        $decoded['rawIspInfo'] = count($kept) > 0 ? $kept : '';
    } elseif (array_key_exists('rawIspInfo', $decoded)) {
        $decoded['rawIspInfo'] = '';
    }

    $ispName = '';
    if (isset($decoded['rawIspInfo']) && is_array($decoded['rawIspInfo'])) {
        $raw = $decoded['rawIspInfo'];
        foreach (
            ['org', 'organization', 'isp', 'as_name', 'network_name', 'organization_name',
             'autonomous_system_organization', 'autonomous_system_number'] as $key
        ) {
            if (isset($raw[$key]) && is_string($raw[$key])) {
                $ispName = trim(preg_replace('/^AS\d+\s*/i', '', $raw[$key]));
                break;
            }
        }
        if ($ispName === '' && isset($raw['asn']['name']) && is_string($raw['asn']['name'])) {
            $ispName = trim($raw['asn']['name']);
        }
    }
    $redactedRaw = is_array($decoded['rawIspInfo'] ?? null)
        ? $decoded['rawIspInfo']
        : '';
    $processedString = '0.0.0.0';
    if ($ispName !== '') {
        $processedString .= ' - ' . $ispName;
    }

    return json_encode([
        'processedString' => $processedString,
        'rawIspInfo' => $redactedRaw,
    ], JSON_UNESCAPED_SLASHES);
}
