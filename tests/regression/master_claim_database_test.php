<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The ('syslog', 'master') registration serializes syslog_process.php,
 * syslog_batch_transfer.php, cli/upgrade_partitioning.php,
 * cli/syslog_schema.php and on-demand table repair (#509). Each entry point
 * runs here as a child process on its own database connection whose command
 * line names that script, which is what syslog_master_holder_is_peer() reads.
 * With Cacti's own lib/poller.php (1.2.32+) the unique task key decides; in
 * 'named' mode the processes table has no unique key, as before 1.2.32, and
 * the named lock around the check and registration decides.
 *
 * Run: php tests/regression/master_claim_database_test.php [registry|named]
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

$cacti_root = getenv('SYSLOG_TEST_CACTI_ROOT') ?: dirname(__DIR__, 4);
$role       = $argv[1] ?? 'registry';

if ($role === 'child') {
	[, , $mode, $database, $entry, $child_start] = array_pad($argv, 6, '');
} else {
	[$mode, $database, $entry, $child_start] = [$role, 'syslog_master_claim_' . bin2hex(random_bytes(4)), '', ''];
}

$pdo = new PDO($dsn, 'root', getenv('SYSLOG_TEST_MYSQL_PASSWORD') ?: '', [
	PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
	PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
]);
$config   = ['poller_id' => 1];
$affected = 0;
$checks   = 0;

/** Runs $statement on a database. A name cannot be bound, so only a plain identifier is accepted. */
function claim_database(string $statement, string $name): void {
	if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
		throw new InvalidArgumentException('Not a plain database name: ' . $name);
	}

	$GLOBALS['pdo']->exec($statement . ' `' . $name . '`');
}

function claim_check(bool $ok, string $message): void {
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

if ($mode === 'registry') {
	require $cacti_root . '/lib/poller.php';
} else {
	/* Cacti before 1.2.32: a check, then an insert the table does not
	 * constrain. The pause widens the window between the two so the test
	 * fails unless the named lock serializes callers. */
	function register_process_start($tasktype, $taskname, $taskid = 0, $timeout = 300) {
		$held = db_fetch_cell_prepared('SELECT COUNT(*) FROM processes WHERE tasktype = ? AND taskname = ? AND taskid = ?', [$tasktype, $taskname, $taskid]);

		usleep(50000);

		if ((int) $held > 0) {
			return false;
		}

		db_execute_prepared('INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started) VALUES (?, ?, ?, ?, ?, NOW())',
			[$tasktype, $taskname, $taskid, getmypid(), $timeout]);

		return true;
	}

	function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
		db_execute_prepared('DELETE FROM processes WHERE tasktype = ? AND taskname = ? AND taskid = ? AND (? = -1 OR pid = ?)',
			[$tasktype, $taskname, $taskid, $pid, $pid]);
	}
}

require dirname(__DIR__, 2) . '/includes/functions.php';

/** Start $entry as a second Syslog entry point that claims, reports, and releases on request. */
function claim_child(string $entry, float $start = 0.0): array {
	global $database, $mode;

	$pipes   = [];
	$process = proc_open([PHP_BINARY, __FILE__, 'child', $mode, $database, $entry, (string) $start], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);

	return [$process, $pipes];
}

function claim_child_state(array $child): string {
	return trim((string) fgets($child[1][1]));
}

function claim_child_finish(array $child): void {
	fwrite($child[1][0], "release\n");
	fclose($child[1][0]);
	stream_get_contents($child[1][1]);
	proc_close($child[0]);
}

function claim_holder(): int {
	return (int) db_fetch_cell_prepared("SELECT pid FROM processes WHERE tasktype = 'syslog' AND taskname = 'master' AND taskid = 1", []);
}

if ($role === 'child') {
	claim_database('USE', $database);

	if ((float) $child_start > 0) {
		time_sleep_until((float) $child_start);
	}

	$held = syslog_master_claim(1, 1200);

	print ($held ? 'held' : 'busy') . "\n";

	fgets(STDIN);

	// A loser releases too, which must never remove the holder's row.
	syslog_master_release(1);

	exit(0);
}

$entries = ['cli/syslog_schema.php', 'syslog_process.php', 'syslog_batch_transfer.php', 'cli/upgrade_partitioning.php'];

try {
	claim_database('CREATE DATABASE', $database);
	claim_database('USE', $database);

	if ($mode === 'registry') {
		// The table as Cacti before 1.2.32 created it; the first claim converts it.
		$pdo->exec('CREATE TABLE processes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pid INT UNSIGNED NOT NULL DEFAULT 0,
			tasktype VARCHAR(20) NOT NULL DEFAULT \'\', taskname VARCHAR(40) NOT NULL DEFAULT \'\', taskid INT UNSIGNED NOT NULL DEFAULT 0,
			timeout INT UNSIGNED DEFAULT 300, connection_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			started TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, last_update TIMESTAMP NOT NULL DEFAULT \'0000-00-00 00:00:00\',
			PRIMARY KEY (pid, tasktype, taskname, taskid), KEY tasktype (tasktype), KEY id (id)) ENGINE=MEMORY');
	} else {
		$pdo->exec('CREATE TABLE processes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pid INT UNSIGNED NOT NULL DEFAULT 0,
			tasktype VARCHAR(20) NOT NULL DEFAULT \'\', taskname VARCHAR(40) NOT NULL DEFAULT \'\', taskid INT UNSIGNED NOT NULL DEFAULT 0,
			timeout INT UNSIGNED DEFAULT 300, started TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)) ENGINE=InnoDB');
	}

	// The schema CLI holds the registration during table repair; every other entry point is refused.
	$schema = claim_child('cli/syslog_schema.php');
	claim_check(claim_child_state($schema) === 'held', 'cli/syslog_schema.php takes the master registration');
	$schema_pid = proc_get_status($schema[0])['pid'];

	foreach (array_slice($entries, 1) as $entry) {
		$second = claim_child($entry);
		claim_check(claim_child_state($second) === 'busy', "$entry is refused while cli/syslog_schema.php holds the registration");
		claim_child_finish($second);
		claim_check(claim_holder() === $schema_pid, "$entry neither took nor released the schema CLI's registration");
	}

	claim_check(proc_get_status($schema[0])['running'], 'A live schema CLI holder is never signalled');
	claim_child_finish($schema);
	claim_check(claim_holder() === 0, 'The schema CLI releases its registration');

	if ($mode === 'registry') {
		// A holder that died leaves its row; the next claimant retires exactly that row.
		$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (2147483646, 'syslog', 'master', 1, 1200, NOW())");
		$process = claim_child('syslog_process.php');
		claim_check(claim_child_state($process) === 'held', 'A claimant retires the row of a holder that has exited');
		claim_child_finish($process);
		claim_check(claim_holder() === 0, 'The claimant released the registration it took over');
	}

	// Two entry points started together, with the registration free and with a dead holder's row left behind.
	foreach (($mode === 'registry' ? [false, true] : [false]) as $stale) {
		for ($round = 0; $round < 20; $round++) {
			if ($stale) {
				$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (2147483646, 'syslog', 'master', 1, 1200, NOW())");
			}

			$start    = microtime(true) + 0.5;
			$first    = $entries[$round % 4];
			$second   = $entries[($round + 1) % 4];
			$children = [claim_child($first, $start), claim_child($second, $start)];
			$states   = array_map('claim_child_state', $children);
			$winner   = array_search('held', $states, true);
			$sorted   = $states;
			sort($sorted);
			$label    = "$first and $second" . ($stale ? ' over a dead holder\'s row' : '') . " (round $round)";

			claim_check($sorted === ['busy', 'held'], "Exactly one of two simultaneous entry points takes the registration: $label");
			claim_check(claim_holder() === proc_get_status($children[$winner][0])['pid'], "The registry names the winner: $label");
			claim_check((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM processes WHERE tasktype = 'syslog' AND taskname = 'master'", []) === 1, "One registration row exists: $label");

			array_map('claim_child_finish', $children);
			claim_check(claim_holder() === 0, "The winner released its registration: $label");
		}
	}

	print "Master claim $mode checks passed: $checks\n";
} finally {
	claim_database('DROP DATABASE IF EXISTS', $database);
}
