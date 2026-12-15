<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The processing master reads its workers' registry rows and statistics in a
 * transaction, so a read/write splitting proxy answers them from the primary
 * (#502). This runs those reads on the test server with the transaction
 * helpers of Cacti 1.2.31. Their commit checks the MariaDB-only
 * @@in_transaction, so on MySQL a read that relied on them left its
 * transaction open and the next read could not start one.
 */
require __DIR__ . '/support/registry_shim.php';

$database_hostname = 'localhost';
$database_port     = 3306;
$database_default  = 'syslog_read_primary_' . bin2hex(random_bytes(4));
$database_sessions = ["$database_hostname:$database_port:$database_default" => $pdo];
$failed            = false;

function db_fetch_cell($sql, $col = '', $log = true, $connection = false) {
	$query = db_run($sql, []);

	return $query ? $query->fetchColumn() : false;
}

function cacti_process_still_running($pid) {
	return true;
}

/* db_begin_transaction() and db_commit_transaction() as Cacti 1.2.31 released them. */
function db_begin_transaction($db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	return $db_conn->beginTransaction();
}

function db_commit_transaction($db_conn = false) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	/* check for a connection being passed, if not use legacy behavior */
	if (!is_object($db_conn)) {
		$db_conn = $database_sessions["$database_hostname:$database_port:$database_default"];

		if (!is_object($db_conn)) {
			return false;
		}
	}

	if (db_fetch_cell('SELECT @@in_transaction') > 0) {
		return $db_conn->commit();
	}
}

require dirname(__DIR__, 2) . '/includes/functions.php';

registry_database('CREATE DATABASE', $database_default);

try {
	registry_database('USE', $database_default);
	registry_create_legacy_processes_table();
	$pdo->exec("CREATE TABLE settings (name VARCHAR(75) NOT NULL PRIMARY KEY, value VARCHAR(4096) NOT NULL DEFAULT '')");
	db_execute_prepared("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout) VALUES (?, 'syslog', 'child', 1, 300)", [getmypid()]);
	db_execute("INSERT INTO settings (name, value) VALUES ('stats_syslog_child_2', '{}')");

	// syslog_workers_accounted() reads the registry and the statistics back to back, on every poll.
	foreach ([1, 2] as $poll) {
		registry_check(syslog_workers_accounted(2) === 2, "Poll $poll counts the registered worker and the one that reported");
		registry_check(!$pdo->inTransaction(), "Poll $poll leaves no transaction open");
	}

	$pdo->beginTransaction();
	registry_check(syslog_workers_running_ids() === [1], 'A read inside the caller\'s transaction finds the registered worker');
	registry_check($pdo->inTransaction(), 'The caller\'s transaction stays open for the caller to end');
	$pdo->commit();

	print "OK: $checks checks passed\n";
} catch (Throwable $error) {
	fwrite(STDERR, 'FAIL after ' . $checks . ' checks: ' . $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ")\n");
	$failed = true;
} finally {
	registry_database('DROP DATABASE', $database_default);
}

exit($failed ? 1 : 0);
