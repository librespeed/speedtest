<?php

require_once 'idObfuscation.php';

const TELEMETRY_SETTINGS_FILE = 'telemetry_settings.php';

/**
 * @return PDO|string|false
 */
function getPdo(bool $returnErrorMessage = false)
{
    if (
        !file_exists(TELEMETRY_SETTINGS_FILE)
        || !is_readable(TELEMETRY_SETTINGS_FILE)
    ) {
		if($returnErrorMessage){
			return 'missing TELEMETRY_SETTINGS_FILE';
		}
        return false;
    }

    require TELEMETRY_SETTINGS_FILE;

    if (!isset($db_type)) {
		if($returnErrorMessage){
			return "db_type not set in '" . TELEMETRY_SETTINGS_FILE . "'";
		}
        return false;
    }

    $pdoOptions = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ];

    try {
        if ('mssql' === $db_type) {
            if (!isset(
                $MsSql_server,
                $MsSql_databasename,
				$MsSql_WindowsAuthentication
            )) {
				if($returnErrorMessage){
					return "Required MSSQL database settings missing in '" . TELEMETRY_SETTINGS_FILE . "'";
				}
                return false;
            }
			
			if (!$MsSql_WindowsAuthentication and
			    !isset(
						$MsSql_username,
						$MsSql_password
						)
				) {
				if($returnErrorMessage){
					return "Required MSSQL database settings missing in '" . TELEMETRY_SETTINGS_FILE . "'";
				}
                return false;
            }
            $dsn = 'sqlsrv:'
                .'server='.$MsSql_server
                .';Database='.$MsSql_databasename;
			
			$trustServerCertificate = $MsSql_TrustServerCertificate ?? null;
			if($trustServerCertificate === true){
				$dsn = $dsn . ';TrustServerCertificate=1';
			}
			if($trustServerCertificate === false){
				$dsn = $dsn . ';TrustServerCertificate=0';
			}
			
			if($MsSql_WindowsAuthentication){
				return new PDO($dsn, "", "", $pdoOptions);
			} else {
				return new PDO($dsn, $MsSql_username, $MsSql_password, $pdoOptions);
			}
        }

        if ('mysql' === $db_type) {
            if (!isset(
                $MySql_hostname,
                $MySql_port,
                $MySql_databasename,
                $MySql_username,
                $MySql_password
            )) {
                if($returnErrorMessage){
					return "Required mysql database settings missing in '" . TELEMETRY_SETTINGS_FILE . "'";
				}
				return false;
            }

            $dsn = 'mysql:'
                .'host='.$MySql_hostname
                .';port='.$MySql_port
                .';dbname='.$MySql_databasename;

            return new PDO($dsn, $MySql_username, $MySql_password, $pdoOptions);
        }

        if ('sqlite' === $db_type) {
            if (!isset($Sqlite_db_file)) {
				if($returnErrorMessage){
					return "Required sqlite database settings missing in '" . TELEMETRY_SETTINGS_FILE . "'";
				}
                return false;
            }

			// Check if directory exists and is writable
			$db_dir = dirname($Sqlite_db_file);
			if (!is_dir($db_dir)) {
				if ($returnErrorMessage) {
					return "SQLite database directory does not exist: " . $db_dir . ". Please create it and ensure it's writable by the web server.";
				}
				return false;
			}
			if (!is_writable($db_dir)) {
				if ($returnErrorMessage) {
					return "SQLite database directory is not writable: " . $db_dir . ". Please ensure the web server has write permissions (e.g., chmod 755 or 775).";
				}
				return false;
			}

            $pdo = new PDO('sqlite:'.$Sqlite_db_file, null, null, $pdoOptions);

            # TODO: Why create table only in sqlite mode?
            $pdo->exec('
                CREATE TABLE IF NOT EXISTS `speedtest_users` (
                `id`        INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
                `ispinfo`   text,
                `extra`     text,
                `timestamp` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `ip`        text NOT NULL,
                `ua`        text NOT NULL,
                `lang`      text NOT NULL,
                `dl`        text,
                `ul`        text,
                `ping`      text,
                `jitter`    text,
                `log`       longtext
                );
            ');

            return $pdo;
        }

        if ('postgresql' === $db_type) {
            if (!isset(
                $PostgreSql_hostname,
                $PostgreSql_databasename,
                $PostgreSql_username,
                $PostgreSql_password
            )) {
                if($returnErrorMessage){
					return "Required postgresql database settings missing in '" . TELEMETRY_SETTINGS_FILE . "'";
				}
				return false;
            }

            $dsn = 'pgsql:'
                .'host='.$PostgreSql_hostname
                .';dbname='.$PostgreSql_databasename;

            return new PDO($dsn, $PostgreSql_username, $PostgreSql_password, $pdoOptions);
        }
    } catch (Exception $e) {
		if($returnErrorMessage){
			return $e->getMessage();
		}
        return false;
    }

	if($returnErrorMessage){
		return "db_type '" . $db_type . "' not supported";
	}
    return false;
}

function isObfuscationEnabled(): bool
{
    require TELEMETRY_SETTINGS_FILE;

    return true === ($enable_id_obfuscation ?? false);
}

/**
 * @return string|false|Exception The inserted ID, or false or an exception on error
 */
function insertSpeedtestUser($ip, $ispinfo, $extra, $ua, $lang, $dl, $ul, $ping, $jitter, $log, bool $returnExceptionOnError = false)
{
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
		if($returnExceptionOnError){
			return new Exception("Failed to get database connection object");
		}
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO speedtest_users
        (ip,ispinfo,extra,ua,lang,dl,ul,ping,jitter,log)
        VALUES (?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            $ip, $ispinfo, $extra, $ua, $lang, $dl, $ul, $ping, $jitter, $log
        ]);
        $id = $pdo->lastInsertId();
    } catch (Exception $e) {
		if($returnExceptionOnError){
			return $e;
		}
        return false;
    }

    if (isObfuscationEnabled()) {
        return obfuscateId($id);
    }

    return $id;
}

/**
 * @param int|string|null $id
 *
 * @return array|null|false|Exception returns the speedtest data as array, null
 *                          if no data is found for the given id, false for invalid
 *                          input, or false or an exception on a database error
 *                          (based on returnExceptionOnError)
 *
 * @throws RuntimeException
 */
function getSpeedtestUserById($id, bool $returnExceptionOnError = false)
{
    if ((!is_string($id) && !is_int($id)) || $id === '') {
        return false;
    }

    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
		if($returnExceptionOnError){
			return new Exception("Failed to get database connection object");
		}
        return false;
    }

    if (isObfuscationEnabled()) {
        $id = deobfuscateId($id);
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT
            id, timestamp, ip, ispinfo, ua, lang, dl, ul, ping, jitter, log, extra
            FROM speedtest_users
            WHERE id = :id'
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
		if($returnExceptionOnError){
			return $e;
		}
        return false;
    }

    if (!is_array($row)) {
        return null;
    }

    $row['id_formatted'] = $row['id'];
    if (isObfuscationEnabled()) {
        $row['id_formatted'] = obfuscateId($row['id']).' (deobfuscated: '.$row['id'].')';
    }

    return $row;
}

/**
 * @return array|false
 */
function getLatestSpeedtestUsers()
{
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return false;
    }

    require TELEMETRY_SETTINGS_FILE;
	
    try {
		$sql = 'SELECT ';
		
		if('mssql' === $db_type) {$sql .= ' TOP(100) ';}
		
		$sql .= ' id, timestamp, ip, ispinfo, ua, lang, dl, ul, ping, jitter, log, extra
            FROM speedtest_users
            ORDER BY timestamp DESC ';
			
		if('mssql' !== $db_type) {$sql .= ' LIMIT 100 ';}
		
        $stmt = $pdo->query($sql);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $i => $row) {
            $rows[$i]['id_formatted'] = $row['id'];
            if (isObfuscationEnabled()) {
                $rows[$i]['id_formatted'] = obfuscateId($row['id']).' (deobfuscated: '.$row['id'].')';
            }
        }
    } catch (Exception $e) {
        return false;
    }

    return $rows;
}

/**
 * The current month ("YYYY-MM") of the database clock, which is the one the timestamps of the tests come from
 *
 * @return string|null
 */
function getDatabaseMonth()
{
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return null;
    }

    try {
        $stmt = $pdo->query('SELECT CURRENT_TIMESTAMP');
        $now = (string) $stmt->fetchColumn();
    } catch (Exception $e) {
        return null;
    }

    return preg_match('/^\d{4}-\d{2}/', $now, $match) ? $match[0] : null;
}

/**
 * The measurements of the tests stored from $from (included) to $to (excluded), unread, for stats_summary.php
 *
 * Only the four short columns are selected: the log is the largest column and nothing here needs it.
 *
 * @param string $from see statsMonthBounds()
 * @param string $to
 *
 * @return PDOStatement|false
 */
function getSpeedtestValuesBetween($from, $to)
{
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT dl, ul, ping, jitter
            FROM speedtest_users
            WHERE timestamp >= ? AND timestamp < ?'
        );
        $stmt->execute([$from, $to]);
        $stmt->setFetchMode(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return false;
    }

    return $stmt;
}

/**
 * How many tests are stored
 *
 * @return int|false
 */
function countSpeedtestUsers()
{
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return false;
    }

    try {
        return (int) $pdo->query('SELECT COUNT(*) FROM speedtest_users')->fetchColumn();
    } catch (Exception $e) {
        return false;
    }
}

/**
 * One page of the tests, the newest first, for the list of stats.php
 *
 * The log is not read: it is the largest column, and the list does not show it (a single test does).
 *
 * @param int $limit  how many tests
 * @param int $offset how many tests to skip
 *
 * @return array|false
 */
function getSpeedtestUsersPage($limit, $offset)
{
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return false;
    }

    require TELEMETRY_SETTINGS_FILE;

    // Cast to int and written into the query: MSSQL and PostgreSQL do not take them as parameters in the same way
    $limit = max(1, (int) $limit);
    $offset = max(0, (int) $offset);
    $sql = 'SELECT id, timestamp, ip, ispinfo, ua, lang, dl, ul, ping, jitter FROM speedtest_users ORDER BY timestamp DESC, id DESC ';
    if ('mssql' === $db_type) {
        $sql .= 'OFFSET '.$offset.' ROWS FETCH NEXT '.$limit.' ROWS ONLY';
    } else {
        $sql .= 'LIMIT '.$limit.' OFFSET '.$offset;
    }

    try {
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $obfuscated = isObfuscationEnabled();
        foreach ($rows as $i => $row) {
            // What the person types in the search to find the test: the obfuscated id when the ids are obfuscated
            $rows[$i]['id_shown'] = $obfuscated ? obfuscateId($row['id']) : $row['id'];
        }
    } catch (Exception $e) {
        return false;
    }

    return $rows;
}
