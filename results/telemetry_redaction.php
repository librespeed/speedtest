<?php

function redactTelemetryText($text)
{
    if (!is_string($text)) {
        return '';
    }
    $ipv4Regex = '/(?:(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\\.){3}(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)/';
    $ipv6Regex = '/(([0-9a-fA-F]{1,4}:){7,7}[0-9a-fA-F]{1,4}|([0-9a-fA-F]{1,4}:){1,7}:|([0-9a-fA-F]{1,4}:){1,6}:[0-9a-fA-F]{1,4}|([0-9a-fA-F]{1,4}:){1,5}(:[0-9a-fA-F]{1,4}){1,2}|([0-9a-fA-F]{1,4}:){1,4}(:[0-9a-fA-F]{1,4}){1,3}|([0-9a-fA-F]{1,4}:){1,3}(:[0-9a-fA-F]{1,4}){1,4}|([0-9a-fA-F]{1,4}:){1,2}(:[0-9a-fA-F]{1,4}){1,5}|[0-9a-fA-F]{1,4}:((:[0-9a-fA-F]{1,4}){1,6})|:((:[0-9a-fA-F]{1,4}){1,7}|:)|fe80:(:[0-9a-fA-F]{0,4}){0,4}%[0-9a-zA-Z]{1,}|::(ffff(:0{1,4}){0,1}:){0,1}((25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])\\.){3,3}(25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])|([0-9a-fA-F]{1,4}:){1,4}:((25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])\\.){3,3}(25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9]))/';
    $hostnameRegex = '/"hostname":"([^\\\\"]|\\\\")*"/';

    foreach ([$ipv4Regex, $ipv6Regex, $hostnameRegex] as $regex) {
        $text = preg_replace($regex, $regex === $hostnameRegex ? '"hostname":"REDACTED"' : '0.0.0.0', $text);
        if (!is_string($text)) {
            return '';
        }
    }
    return $text;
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
    if (preg_match('/\G([ \t\r\n]*,[ \t]*took[ \t]*[0-9]+ms[ \t]*)(?=\r?\n|\z)/', $log, $matches, 0, $offset) === 1) {
        return $matches[1];
    }
    return null;
}

function redactTelemetryLog($log)
{
    if (!is_string($log)) {
        return '';
    }

    $frameNonce = null;
    if (preg_match('/^[^\r\n]*?[0-9]+:\s*IP:\s*/m', $log, $firstIp, PREG_OFFSET_CAPTURE) === 1) {
        $prefix = substr($log, 0, $firstIp[0][1]);
        if (preg_match('/^[^\r\n]*?[0-9]+:\s*IP frame nonce:\s*([a-f0-9]{32})[ \t]*$/m', $prefix, $nonceMatch) === 1) {
            $frameNonce = $nonceMatch[1];
        }
    }

    $safePayload = getSafeTelemetryIspInfoPayload();
    $redacted = '';
    $cursor = 0;
    $length = strlen($log);
    while (
        ($matched = preg_match(
            '/^[^\r\n]*?[0-9]+:\s*IP:\s*/m',
            $log,
            $match,
            PREG_OFFSET_CAPTURE,
            $cursor
        )) === 1
    ) {
        $entryStart = $match[0][1];
        $jsonStart = $entryStart + strlen($match[0][0]);
        $redacted .= substr($log, $cursor, $jsonStart - $cursor);

        $jsonEnd = findTelemetryLogJsonEnd($log, $jsonStart);
        if ($jsonEnd === null) {
            $redacted .= $safePayload;
            $cursor = $length;
            break;
        }

        $payload = substr($log, $jsonStart, $jsonEnd - $jsonStart + 1);
        $decoded = json_decode($payload, true);
        if (json_last_error() !== JSON_ERROR_NONE || !in_array($payload[0], ['{', '['], true)) {
            $redacted .= $safePayload;
            $cursor = $length;
            break;
        }
        $framed = is_array($decoded) &&
            ($decoded['format'] ?? null) === 'librespeed-ip-log-v1' &&
            $frameNonce !== null &&
            ($decoded['nonce'] ?? null) === $frameNonce &&
            isset($decoded['response']) &&
            is_string($decoded['response']);
        if ($framed) {
            $redactedResponse = redactTelemetryIspInfo($decoded['response']);
            $redactedPayload = json_encode([
                'format' => 'librespeed-ip-log-v1',
                'nonce' => $frameNonce,
                'response' => $redactedResponse,
            ], JSON_UNESCAPED_SLASHES);
        } else {
            $redactedPayload = is_array($decoded) && $payload[0] === '{'
                ? redactTelemetryIspInfo($payload)
                : $safePayload;
        }
        if (!is_string($redactedPayload)) {
            $redactedPayload = $safePayload;
        }
        $suffix = getTelemetryLogEntrySuffix($log, $jsonEnd + 1);
        if ($suffix === null) {
            $redacted .= $redactedPayload;
            $cursor = $length;
            break;
        }

        $redacted .= $redactedPayload . $suffix;
        if ($framed) {
            $cursor = $jsonEnd + 1 + strlen($suffix);
            continue;
        }
        // Legacy log entries have no trustworthy boundary after the response.
        $cursor = $length;
        break;
    }
    if ($matched === false) {
        return '';
    }
    $redacted .= substr($log, $cursor);
    return redactTelemetryText($redacted);
}

function redactTelemetryIspInfo($ispinfo)
{
    if (!is_string($ispinfo)) {
        return getSafeTelemetryIspInfoPayload();
    }
    $decoded = json_decode($ispinfo, true);
    if (!is_array($decoded)) {
        return getSafeTelemetryIspInfoPayload();
    }
    if (!array_key_exists('processedString', $decoded) &&
        !array_key_exists('rawIspInfo', $decoded)) {
        return getSafeTelemetryIspInfoPayload();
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
             'autonomous_system_organization', 'asn_name'] as $key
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
    if ($ispName === '' && isset($decoded['processedString']) && is_string($decoded['processedString'])) {
        foreach ([
            'localhost IPv6 access',
            'link-local IPv6 access',
            'ULA IPv6 access',
            'localhost IPv4 access',
            'private IPv4 access',
            'link-local IPv4 access',
        ] as $label) {
            $suffix = ' - ' . $label;
            if (substr($decoded['processedString'], -strlen($suffix)) === $suffix) {
                $ispName = $label;
                break;
            }
        }
    }
    $redactedRaw = is_array($decoded['rawIspInfo'] ?? null)
        ? $decoded['rawIspInfo']
        : '';
    $processedString = '0.0.0.0';
    if ($ispName !== '') {
        $processedString .= ' - ' . $ispName;
    }

    $result = json_encode([
        'processedString' => $processedString,
        'rawIspInfo' => $redactedRaw,
    ], JSON_UNESCAPED_SLASHES);
    return is_string($result) ? $result : getSafeTelemetryIspInfoPayload();
}
