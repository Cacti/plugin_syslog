<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Two processes on two connections contend for a Syslog task lock (#502).
 * With Cacti's own lib/poller.php and processes table the registry decides;
 * without it (Cacti before 1.2.32) the named lock does. Holders run as child
 * processes of this script and are driven through their standard input.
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

$cacti_root                                          = getenv('SYSLOG_TEST_CACTI_ROOT') ?: dirname(__DIR__, 4);
[$role, $mode, $database, $child_task, $child_start] = array_pad(array_slice($argv, 1), 5, '');
$mode                                                = $mode ?: 'registry';
$database                                            = $database ?: 'syslog_task_lock_' . bin2hex(random_bytes(4));
$pdo                                                 = new PDO($dsn, 'root', getenv('SYSLOG_TEST_MYSQL_PASSWORD') ?: '', [
	PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
	PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
]);
$config           = ['poller_id' => 1];
$syslogdb_default = $database;
$affected         = 0;
$checks           = 0;

/** Runs $statement on a database. A name cannot be bound, so only a plain identifier is accepted. */
function lock_database(string $statement, string $name): void {
	if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
		throw new InvalidArgumentException('Not a plain database name: ' . $name);
	}

	$GLOBALS['pdo']->exec($statement . ' `' . $name . '`');
}

function lock_check(bool $ok, string $message): void {
	$GLOBALS['checks']++;

	if (!$ok) {
		throw new RuntimeException($message);
	}
}

function db_run(string $sql, array $params) {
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
function db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true, $connection = false) {
	$query = db_run($sql, $params);

	return $query ? $query->fetchColumn() : false;
}
function db_table_exists($table, $log = true) {
	return (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
}
function db_column_exists($table, $column, $log = true) {
	return (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column]);
}
function syslog_db_execute($sql, $log = true) {
	return db_execute($sql);
}
function syslog_db_execute_prepared($sql, $params = [], $log = true) {
	return db_execute_prepared($sql, $params);
}
function syslog_db_fetch_cell_prepared($sql, $params = [], $col = '', $log = true) {
	$query = db_run($sql, $params);

	return $query ? $query->fetchColumn() : null;
}
function syslog_db_fetch_assoc_prepared($sql, $params = [], $log = true) {
	$query = db_run($sql, $params);

	return $query ? $query->fetchAll() : false;
}
function read_config_option($name, $force = false) {
	return '';
}
function cacti_log(...$args) {
}
function cacti_sizeof($items) {
	return is_array($items) ? count($items) : 0;
}
function cacti_escapeshellarg($value) {
	return escapeshellarg((string) $value);
}
function clean_up_name($value) {
	return $value;
}

if ($mode === 'registry') {
	require $cacti_root . '/lib/poller.php';
}

require dirname(__DIR__, 2) . '/includes/functions.php';

/** A second process on its own connection that takes $task, reports, and releases on request. */
function lock_child(string $mode, string $task, float $start = 0.0) {
	global $database;

	$pipes   = [];
	$process = proc_open([PHP_BINARY, __FILE__, 'child', $mode, $database, $task, (string) $start], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);

	return [$process, $pipes];
}

function lock_child_state(array $child): string {
	return trim((string) fgets($child[1][1]));
}

function lock_child_finish(array $child): void {
	fwrite($child[1][0], "release\n");
	fclose($child[1][0]);
	stream_get_contents($child[1][1]);
	proc_close($child[0]);
}

if ($role === 'child') {
	lock_database('USE', $database);

	if ((float) $child_start > 0) {
		time_sleep_until((float) $child_start);
	}

	if ($mode === 'registry') {
		$held = syslog_task_lock($child_task, 1, 0, 1200);
	} else {
		$held = (int) syslog_db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [$child_task]) === 1;
	}

	print ($held ? 'held' : 'busy') . "\n";

	if (trim((string) fgets(STDIN)) === 'later') {
		sleep(1);
	}

	if ($held && $mode === 'registry') {
		syslog_task_unlock($child_task, 1);
	}

	exit(0);
}

try {
	try {
		lock_database('DROP DATABASE IF EXISTS', 'absent`; SELECT 1; -- ');
		$refused = false;
	} catch (InvalidArgumentException $error) {
		$refused = true;
	}
	lock_check($refused, 'A database name that is not a plain identifier is refused');

	lock_database('CREATE DATABASE', $database);
	lock_database('USE', $database);
	$pdo->exec('CREATE TABLE syslog_alert (id INT PRIMARY KEY, enabled CHAR(2), method INT, date BIGINT,
		recovery_command VARCHAR(255), alarm_destination VARCHAR(16) NOT NULL DEFAULT \'syslog\')');
	$pdo->exec('CREATE TABLE syslog_threshold_recovery_queue (source_poller_id INT, breach_key CHAR(32), alert_id INT,
		rule_date BIGINT, context TEXT, attempts INT DEFAULT 0, available_at BIGINT, PRIMARY KEY (source_poller_id, breach_key))');
	$queue = static function () use ($pdo): int {
		$pdo->exec("INSERT IGNORE INTO syslog_threshold_recovery_queue VALUES (1, 'orphan', 99, 1, '{}', 0, 0)");

		return (int) $pdo->query('SELECT COUNT(*) FROM syslog_threshold_recovery_queue')->fetchColumn();
	};
	$queued = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM syslog_threshold_recovery_queue')->fetchColumn();

	if ($mode === 'registry') {
		// The table as Cacti before 1.2.32 created it; the first lock converts it.
		$pdo->exec('CREATE TABLE processes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pid INT UNSIGNED NOT NULL DEFAULT 0,
			tasktype VARCHAR(20) NOT NULL DEFAULT \'\', taskname VARCHAR(40) NOT NULL DEFAULT \'\', taskid INT UNSIGNED NOT NULL DEFAULT 0,
			timeout INT UNSIGNED DEFAULT 300, connection_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			started TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, last_update TIMESTAMP NOT NULL DEFAULT \'0000-00-00 00:00:00\',
			PRIMARY KEY (pid, tasktype, taskname, taskid), KEY tasktype (tasktype), KEY id (id)) ENGINE=MEMORY');

		lock_check(syslog_task_lock('probe', 1, 0, 60) === true, 'The first task lock is taken');
		$state = cacti_process_registry_table_state();
		lock_check(strcasecmp($state['engine'], 'InnoDB') === 0 && (int) $state['task_key'] > 0, 'Cacti converts the registry before the plugin relies on it');
		syslog_task_unlock('probe', 1);

		$holder = lock_child('registry', 'recovery');
		lock_check(lock_child_state($holder) === 'held', 'The first process takes the task');
		lock_check(syslog_task_lock('recovery', 1, 0, 1200) === false, 'A second process on another connection is refused at once');
		$start = microtime(true);
		lock_check(syslog_task_lock('recovery', 1, 2, 1200) === false && microtime(true) - $start >= 2, 'A waiting caller gives up after its wait');
		$queue();
		syslog_threshold_deliver_recoveries(1000);
		lock_check($queued() === 1, 'Recovery delivery is skipped while another process holds it');
		lock_check(proc_get_status($holder[0])['running'], 'A live holder is never signalled');
		lock_child_finish($holder);
		syslog_threshold_deliver_recoveries(1000);
		lock_check($queued() === 0, 'Recovery delivery runs once the holder released the task');
		lock_check((int) $pdo->query('SELECT COUNT(*) FROM processes')->fetchColumn() === 0, 'Delivery releases its registry entry');

		$holder = lock_child('registry', 'recovery');
		lock_check(lock_child_state($holder) === 'held', 'The holder retakes the task');
		fwrite($holder[1][0], "later\n");
		$start = microtime(true);
		lock_check(syslog_task_lock('recovery', 1, 5, 1200) === true, 'A waiting caller takes the task when the holder releases it');
		lock_check(microtime(true) - $start >= 1 && microtime(true) - $start < 5, 'The caller waited for the holder');
		syslog_task_unlock('recovery', 1);
		fclose($holder[1][0]);
		proc_close($holder[0]);

		$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (999999, 'syslog', 'recovery', 1, 1200, NOW() - INTERVAL 1201 SECOND)");
		lock_check(syslog_task_lock('recovery', 1, 0, 1200) === true, 'An entry older than its timeout is retired');
		syslog_task_unlock('recovery', 1);
		$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (999999, 'syslog', 'recovery', 1, 1200, NOW() - INTERVAL 1100 SECOND)");
		lock_check(syslog_task_lock('recovery', 1, 0, 1200) === false, 'An entry within its timeout is kept even if its process is gone');
		$pdo->exec('DELETE FROM processes');

		// A holder still running past its expiry, as when a recovery command blocks in exec().
		$holder = lock_child('registry', 'recovery');
		lock_check(lock_child_state($holder) === 'held', 'The holder takes the task again');
		$pdo->exec("UPDATE processes SET started = NOW() - INTERVAL 1300 SECOND WHERE taskname = 'recovery'");
		lock_check(syslog_task_lock('recovery', 1, 0, 1200, true) === false, 'An expired entry is kept while its process runs');
		$queue();
		syslog_threshold_deliver_recoveries(1000);
		lock_check($queued() === 1, 'A second run does not deliver recoveries while an expired holder still runs');
		lock_check(syslog_task_lock('recovery', 1, 0, 1200) === true, 'Without the process check the same entry is retired on age');
		syslog_task_unlock('recovery', 1);
		lock_child_finish($holder);

		$holder = lock_child('registry', 'recovery');
		lock_check(lock_child_state($holder) === 'held', 'The holder takes the task once more');
		syslog_task_unlock('recovery', 1);
		$holder_pid = proc_get_status($holder[0])['pid'];
		$owned      = $pdo->prepare('SELECT COUNT(*) FROM processes WHERE taskname = ? AND pid = ?');
		$owned->execute(['recovery', $holder_pid]);
		lock_check((int) $owned->fetchColumn() === 1, 'A release by another process leaves the holder\'s entry');
		lock_check(syslog_task_lock('recovery', 1, 0, 1200) === false, 'The task stays held after a release by another process');
		lock_child_finish($holder);

		// Another process registers between the expiry sweep and this process's insert.
		foreach ([false, true] as $pid_is_local) {
			$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (999999, 'syslog', 'recovery', 1, 1200, NOW() - INTERVAL 1201 SECOND)");
			$after_sweep = static fn () => $pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout) VALUES (999998, 'syslog', 'recovery', 1, 1200)");
			lock_check(syslog_task_lock('recovery', 1, 0, 1200, $pid_is_local) === false, 'An acquire whose insert after a sweep affected no rows reports busy' . ($pid_is_local ? ' (process check)' : ''));
			lock_check(!isset($after_sweep), 'The sweep ran' . ($pid_is_local ? ' (process check)' : ''));
			$pdo->exec('DELETE FROM processes');
		}

		$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (999999, 'syslog', 'recovery', 1, 1200, NOW() - INTERVAL 1201 SECOND)");
		syslog_threshold_deliver_recoveries(1000);
		lock_check($queued() === 0, 'Delivery retires an expired entry whose process has exited');
		lock_check((int) $pdo->query('SELECT COUNT(*) FROM processes')->fetchColumn() === 0, 'Delivery released the task it took over');

		for ($round = 0; $round < 20; $round++) {
			$start    = microtime(true) + 0.5;
			$children = [lock_child('registry', 'race', $start), lock_child('registry', 'race', $start)];
			$states   = array_map('lock_child_state', $children);
			sort($states);
			lock_check($states === ['busy', 'held'], "Exactly one of two simultaneous callers takes the task (round $round)");
			array_map('lock_child_finish', $children);
		}
	} else {
		lock_check(!function_exists('cacti_process_registry_ensure_table'), 'Cacti before 1.2.32 has no cluster-safe registry');
		lock_check(syslog_task_lock('recovery', 1, 0, 1200) === null, 'The task lock defers to the named lock');
		// The server derives the same name the plugin builds, so this script holds no hash call of its own.
		$name   = 'syslog-clear:' . db_fetch_cell_prepared('SELECT SHA1(?)', [$database . ':1']);
		$holder = lock_child('named', $name);
		lock_check(lock_child_state($holder) === 'held', 'The first process takes the named lock');
		$queue();
		syslog_threshold_deliver_recoveries(1000);
		lock_check($queued() === 1, 'Recovery delivery is skipped while another connection holds the named lock');
		lock_child_finish($holder);
		syslog_threshold_deliver_recoveries(1000);
		lock_check($queued() === 0, 'Recovery delivery runs once the named lock is free');
		lock_check(!db_table_exists('processes'), 'The registry is not touched');
	}

	print "Task lock $mode checks passed: $checks\n";
} finally {
	lock_database('DROP DATABASE IF EXISTS', $database);
}
