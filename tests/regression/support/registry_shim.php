<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Shared setup for the regression scripts that contend for Cacti's process
 * registry from several processes: connects to the disposable MariaDB server
 * named in the environment and defines the Cacti core database functions
 * lib/poller.php calls, on top of PDO with bound values. Each process opens
 * its own connection, as separate poller and CLI runs do.
 *
 * The file is inert unless it is started from the command line with the test
 * environment set, and answers 404 when requested over the web.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$socket = getenv('SYSLOG_TEST_MYSQL_SOCKET');
$dsn    = $socket ? 'mysql:unix_socket=' . $socket : getenv('SYSLOG_TEST_MYSQL_DSN');

if (!$dsn) {
	fwrite(STDERR, "Set SYSLOG_TEST_MYSQL_SOCKET or SYSLOG_TEST_MYSQL_DSN for a disposable MariaDB server.\n");
	exit(2);
}

$cacti_root = getenv('SYSLOG_TEST_CACTI_ROOT') ?: dirname(__DIR__, 5);
$pdo        = new PDO($dsn, 'root', getenv('SYSLOG_TEST_MYSQL_PASSWORD') ?: '', [
	PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
	PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
]);
$pdo->exec("SET SESSION sql_mode = REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', '')");
$config   = ['poller_id' => 1];
$affected = 0;
$checks   = 0;

/** Runs $statement on a database. A name cannot be bound, so only a plain identifier is accepted. */
function registry_database(string $statement, string $name): void {
	if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
		throw new InvalidArgumentException('Not a plain database name: ' . $name);
	}

	$GLOBALS['pdo']->exec($statement . ' `' . $name . '`');
}

function registry_check(bool $ok, string $message): void {
	$GLOBALS['checks']++;

	if (!$ok) {
		throw new RuntimeException($message);
	}
}

/** The processes table as Cacti before 1.2.32 created it; Cacti 1.2.32+ converts it on first use. */
function registry_create_legacy_processes_table(): void {
	// Cacti clears the zero-date modes from its session, which MySQL's default sql_mode sets.
	$GLOBALS['pdo']->exec("SET SESSION sql_mode = REPLACE(REPLACE(@@SESSION.sql_mode, 'NO_ZERO_IN_DATE', ''), 'NO_ZERO_DATE', '')");
	$GLOBALS['pdo']->exec('CREATE TABLE processes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pid INT UNSIGNED NOT NULL DEFAULT 0,
		tasktype VARCHAR(20) NOT NULL DEFAULT \'\', taskname VARCHAR(40) NOT NULL DEFAULT \'\', taskid INT UNSIGNED NOT NULL DEFAULT 0,
		timeout INT UNSIGNED DEFAULT 300, connection_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		started TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, last_update TIMESTAMP NOT NULL DEFAULT \'0000-00-00 00:00:00\',
		PRIMARY KEY (pid, tasktype, taskname, taskid), KEY tasktype (tasktype), KEY id (id)) ENGINE=MEMORY');
}

/** Read the first line a child process started with proc_open() reports. */
function registry_child_state(array $child): string {
	return trim((string) fgets($child[1][1]));
}

/** Tell a child process to release what it holds, and wait for it to exit. */
function registry_child_finish(array $child): void {
	fwrite($child[1][0], "release\n");
	fclose($child[1][0]);
	stream_get_contents($child[1][1]);
	proc_close($child[0]);
}

function db_run(string $sql, array $params) {
	// Lets a check change the registry between a claim's read and its delete.
	if (isset($GLOBALS['before_delete']) && str_starts_with($sql, 'DELETE FROM processes')) {
		$before_delete = $GLOBALS['before_delete'];
		unset($GLOBALS['before_delete']);
		$before_delete();
	}

	try {
		$query = $GLOBALS['pdo']->prepare($sql);
		$query->execute($params);
		$GLOBALS['affected'] = $query->rowCount();

		// Lets a check run another process's statement right after an expiry sweep.
		if (isset($GLOBALS['after_sweep']) && str_starts_with($sql, 'DELETE FROM processes')) {
			$after_sweep = $GLOBALS['after_sweep'];
			unset($GLOBALS['after_sweep']);
			$after_sweep();
		}

		return $query;
	} catch (PDOException $error) {
		$GLOBALS['affected'] = 0;

		return false;
	}
}

function db_execute($sql, $log = true, $connection = false) {
	return db_run($sql, []) !== false;
}
function db_execute_prepared($sql, $params = [], $log = true, $connection = false) {
	return db_run($sql, $params) !== false;
}
function db_affected_rows($connection = false) {
	return $GLOBALS['affected'];
}
function db_fetch_row($sql, $log = true, $connection = false) {
	$query = db_run($sql, []);

	return $query ? ($query->fetch() ?: []) : false;
}
function db_fetch_row_prepared($sql, $params = [], $log = true, $connection = false) {
	$query = db_run($sql, $params);

	return $query ? ($query->fetch() ?: []) : false;
}
if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql, $col = '', $log = true, $connection = false) {
		$query = db_run($sql, []);

		return $query ? $query->fetchColumn() : false;
	}
}
function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true, $connection = false) {
	$query = db_run($sql, $params);

	return $query ? $query->fetchColumn() : false;
}
function db_fetch_assoc($sql, $log = true, $connection = false) {
	$query = db_run($sql, []);

	return $query ? $query->fetchAll() : [];
}
function db_table_exists($table, $log = true) {
	return (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
}
function db_column_exists($table, $column, $log = true) {
	return (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
}
function read_config_option($name, $force = false) {
	return '';
}
function cacti_log(...$args) {
}
function cacti_sizeof($items) {
	return is_array($items) ? count($items) : 0;
}
