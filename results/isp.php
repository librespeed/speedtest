<?php

function formatResultIsp($ispinfo)
{
    $data = json_decode((string) $ispinfo, true);
    if (!isset($data['processedString']) || !is_string($data['processedString'])) {
        return '';
    }
    $parts = explode(' - ', $data['processedString'], 2);
    if (!isset($parts[1])) {
        return '';
    }

    // Only strip the optional distance added by getIP.php. ISP names can contain parentheses.
    return preg_replace('/ \(<?\d+ (?:km|mi)\)$/', '', trim($parts[1]));
}
