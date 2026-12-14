<?php

$root = dirname(__DIR__, 2);

// Load the endpoint with a one-chunk request before testing the size limit directly.
$_GET = ['ckSize' => '1'];
ob_start();
require $root.'/backend/garbage.php';
$length = ob_get_length();
ob_end_clean();
if ($length !== 1048576) {
    throw new RuntimeException('Expected a one-MiB download');
}

$chunkCases = [
    'missing' => [[], 4],
    'non-numeric' => [['ckSize' => 'abc'], 4],
    'zero' => [['ckSize' => '0'], 4],
    'array' => [['ckSize' => ['2']], 4],
    'above the limit' => [['ckSize' => '1025'], 1024],
    'valid' => [['ckSize' => '7'], 7],
];
foreach ($chunkCases as $label => list($query, $expected)) {
    $_GET = $query;
    if (getChunkCount() !== $expected) {
        throw new RuntimeException('Unexpected chunk count for '.$label);
    }
}

$originalDirectory = getcwd();
$fixture = sys_get_temp_dir().DIRECTORY_SEPARATOR.'librespeed-'.bin2hex(random_bytes(8));
if (!mkdir($fixture) || !chdir($fixture)) {
    throw new RuntimeException('Could not prepare the SQLite fixture');
}

try {
    require $root.'/results/telemetry_db.php';
    file_put_contents('telemetry_settings.php', '<?php $db_type = "sqlite"; $Sqlite_db_file = __DIR__."/test.sqlite";');
    $id = insertSpeedtestUser('127.0.0.1', null, null, '', '', '10', '5', '12', '1', null);
    if ($id === false) {
        throw new RuntimeException('Could not insert a test result');
    }

    foreach ([null, '', []] as $invalidId) {
        if (getSpeedtestUserById($invalidId) !== false) {
            throw new RuntimeException('Expected false for invalid ID '.json_encode($invalidId));
        }
    }

    $result = getSpeedtestUserById($id);
    if (!is_array($result) || (int) $result['id'] !== (int) $id) {
        throw new RuntimeException('Expected the stored result for a valid ID');
    }
    if (getSpeedtestUserById((int) $id + 1) !== null) {
        throw new RuntimeException('Expected null when a valid ID has no result');
    }
} finally {
    foreach (glob($fixture.DIRECTORY_SEPARATOR.'*') as $file) {
        unlink($file);
    }
    chdir($originalDirectory);
    rmdir($fixture);
}

echo "Download chunk sizing and result lookup checks passed.\n";
