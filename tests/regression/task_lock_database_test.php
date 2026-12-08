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

require __DIR__ . '/support/registry_shim.php';

[$role, $mode, $database, $child_task, $child_start] = array_pad(array_slice($argv, 1), 5, '');
$mode                                                = $mode ?: 'registry';
$database                                            = $database ?: 'syslog_task_lock_' . bin2hex(random_bytes(4));
$syslogdb_default                                    = $database;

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

if ($role === 'child') {
	registry_database('USE', $database);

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
		registry_database('DROP DATABASE IF EXISTS', 'absent`; SELECT 1; -- ');
		$refused = false;
	} catch (InvalidArgumentException $error) {
		$refused = true;
	}
	registry_check($refused, 'A database name that is not a plain identifier is refused');

	registry_database('CREATE DATABASE', $database);
	registry_database('USE', $database);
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
		registry_create_legacy_processes_table();

		registry_check(syslog_task_lock('probe', 1, 0, 60) === true, 'The first task lock is taken');
		$state = cacti_process_registry_table_state();
		registry_check(strcasecmp($state['engine'], 'InnoDB') === 0 && (int) $state['task_key'] > 0, 'Cacti converts the registry before the plugin relies on it');
		syslog_task_unlock('probe', 1);

		$holder = lock_child('registry', 'recovery');
		registry_check(registry_child_state($holder) === 'held', 'The first process takes the task');
		registry_check(syslog_task_lock('recovery', 1, 0, 1200) === false, 'A second process on another connection is refused at once');
		$start = microtime(true);
		registry_check(syslog_task_lock('recovery', 1, 2, 1200) === false && microtime(true) - $start >= 2, 'A waiting caller gives up after its wait');
		$queue();
		syslog_threshold_deliver_recoveries(1000);
		registry_check($queued() === 1, 'Recovery delivery is skipped while another process holds it');
		registry_check(proc_get_status($holder[0])['running'], 'A live holder is never signalled');
		registry_child_finish($holder);
		syslog_threshold_deliver_recoveries(1000);
		registry_check($queued() === 0, 'Recovery delivery runs once the holder released the task');
		registry_check((int) $pdo->query('SELECT COUNT(*) FROM processes')->fetchColumn() === 0, 'Delivery releases its registry entry');

		$holder = lock_child('registry', 'recovery');
		registry_check(registry_child_state($holder) === 'held', 'The holder retakes the task');
		fwrite($holder[1][0], "later\n");
		$start = microtime(true);
		registry_check(syslog_task_lock('recovery', 1, 5, 1200) === true, 'A waiting caller takes the task when the holder releases it');
		registry_check(microtime(true) - $start >= 1 && microtime(true) - $start < 5, 'The caller waited for the holder');
		syslog_task_unlock('recovery', 1);
		fclose($holder[1][0]);
		proc_close($holder[0]);

		$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (999999, 'syslog', 'recovery', 1, 1200, NOW() - INTERVAL 1201 SECOND)");
		registry_check(syslog_task_lock('recovery', 1, 0, 1200) === true, 'An entry older than its timeout is retired');
		syslog_task_unlock('recovery', 1);
		$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (999999, 'syslog', 'recovery', 1, 1200, NOW() - INTERVAL 1100 SECOND)");
		registry_check(syslog_task_lock('recovery', 1, 0, 1200) === false, 'An entry within its timeout is kept even if its process is gone');
		$pdo->exec('DELETE FROM processes');

		// A holder still running past its expiry, as when a recovery command blocks in exec().
		$holder = lock_child('registry', 'recovery');
		registry_check(registry_child_state($holder) === 'held', 'The holder takes the task again');
		$pdo->exec("UPDATE processes SET started = NOW() - INTERVAL 1300 SECOND WHERE taskname = 'recovery'");
		registry_check(syslog_task_lock('recovery', 1, 0, 1200, true) === false, 'An expired entry is kept while its process runs');
		$queue();
		syslog_threshold_deliver_recoveries(1000);
		registry_check($queued() === 1, 'A second run does not deliver recoveries while an expired holder still runs');
		registry_check(syslog_task_lock('recovery', 1, 0, 1200) === true, 'Without the process check the same entry is retired on age');
		syslog_task_unlock('recovery', 1);
		registry_child_finish($holder);

		$holder = lock_child('registry', 'recovery');
		registry_check(registry_child_state($holder) === 'held', 'The holder takes the task once more');
		syslog_task_unlock('recovery', 1);
		$holder_pid = proc_get_status($holder[0])['pid'];
		$owned      = $pdo->prepare('SELECT COUNT(*) FROM processes WHERE taskname = ? AND pid = ?');
		$owned->execute(['recovery', $holder_pid]);
		registry_check((int) $owned->fetchColumn() === 1, 'A release by another process leaves the holder\'s entry');
		registry_check(syslog_task_lock('recovery', 1, 0, 1200) === false, 'The task stays held after a release by another process');
		registry_child_finish($holder);

		// Another process registers between the expiry sweep and this process's insert.
		foreach ([false, true] as $pid_is_local) {
			$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (999999, 'syslog', 'recovery', 1, 1200, NOW() - INTERVAL 1201 SECOND)");
			$after_sweep = static fn () => $pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout) VALUES (999998, 'syslog', 'recovery', 1, 1200)");
			registry_check(syslog_task_lock('recovery', 1, 0, 1200, $pid_is_local) === false, 'An acquire whose insert after a sweep affected no rows reports busy' . ($pid_is_local ? ' (process check)' : ''));
			registry_check(!isset($after_sweep), 'The sweep ran' . ($pid_is_local ? ' (process check)' : ''));
			$pdo->exec('DELETE FROM processes');
		}

		$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (999999, 'syslog', 'recovery', 1, 1200, NOW() - INTERVAL 1201 SECOND)");
		syslog_threshold_deliver_recoveries(1000);
		registry_check($queued() === 0, 'Delivery retires an expired entry whose process has exited');
		registry_check((int) $pdo->query('SELECT COUNT(*) FROM processes')->fetchColumn() === 0, 'Delivery released the task it took over');

		for ($round = 0; $round < 20; $round++) {
			$start    = microtime(true) + 0.5;
			$children = [lock_child('registry', 'race', $start), lock_child('registry', 'race', $start)];
			$states   = array_map('registry_child_state', $children);
			sort($states);
			registry_check($states === ['busy', 'held'], "Exactly one of two simultaneous callers takes the task (round $round)");
			array_map('registry_child_finish', $children);
		}
	} else {
		registry_check(!function_exists('cacti_process_registry_ensure_table'), 'Cacti before 1.2.32 has no cluster-safe registry');
		registry_check(syslog_task_lock('recovery', 1, 0, 1200) === null, 'The task lock defers to the named lock');
		// The server derives the same name the plugin builds, so this script holds no hash call of its own.
		$name   = 'syslog-clear:' . db_fetch_cell_prepared('SELECT SHA1(?)', [$database . ':1']);
		$holder = lock_child('named', $name);
		registry_check(registry_child_state($holder) === 'held', 'The first process takes the named lock');
		$queue();
		syslog_threshold_deliver_recoveries(1000);
		registry_check($queued() === 1, 'Recovery delivery is skipped while another connection holds the named lock');
		registry_child_finish($holder);
		syslog_threshold_deliver_recoveries(1000);
		registry_check($queued() === 0, 'Recovery delivery runs once the named lock is free');
		registry_check(!db_table_exists('processes'), 'The registry is not touched');
	}

	print "Task lock $mode checks passed: $checks\n";
} finally {
	registry_database('DROP DATABASE IF EXISTS', $database);
}
