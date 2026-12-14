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
 * line names that script, as Cacti's process identity check reads it.
 * With Cacti's own lib/poller.php (1.2.32+) the unique task key decides; in
 * 'named' mode the processes table has no unique key, as before 1.2.32, and
 * the named lock around the check and registration decides.
 *
 * Run: php tests/regression/master_claim_database_test.php [registry|named]
 */

require __DIR__ . '/support/registry_shim.php';

$role = $argv[1] ?? 'registry';

if ($role === 'child') {
	[, , $mode, $database, $entry, $child_start] = array_pad($argv, 6, '');
} else {
	[$mode, $database, $entry, $child_start] = [$role, 'syslog_master_claim_' . bin2hex(random_bytes(4)), '', ''];
}

if ($mode === 'registry') {
	require $cacti_root . '/lib/poller.php';
} else {
	/* Cacti before 1.2.32: an insert the table does not constrain. The pause
	 * widens the window between the claim's check and this insert so the test
	 * fails unless the named lock serializes callers. */
	function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
		usleep(50000);

		return db_execute_prepared('INSERT INTO processes (tasktype, taskname, taskid, pid, timeout, started) VALUES (?, ?, ?, ?, ?, NOW())',
			[$tasktype, $taskname, $taskid, $pid, $timeout]);
	}

	function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
		db_execute_prepared('DELETE FROM processes WHERE tasktype = ? AND taskname = ? AND taskid = ? AND (? = -1 OR pid = ?)',
			[$tasktype, $taskname, $taskid, $pid, $pid]);
	}
}

require dirname(__DIR__, 2) . '/includes/functions.php';

/** Start $entry, through its fixture script, as a Syslog entry point that claims, reports, and releases on request. */
function claim_child(string $entry, float $start = 0.0): array {
	global $database, $mode, $fixtures;

	$pipes   = [];
	$process = proc_open([PHP_BINARY, $fixtures . '/' . $entry, 'child', $mode, $database, $entry, (string) $start], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);

	return [$process, $pipes];
}

function claim_holder(): int {
	return (int) db_fetch_cell_prepared("SELECT pid FROM processes WHERE tasktype = 'syslog' AND taskname = 'master' AND taskid = 1", []);
}

if ($role === 'child') {
	registry_database('USE', $database);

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
$dead    = "INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (2147483646, 'syslog', 'master', 1, 1200, NOW())";

// One script file per entry point, so each child really runs as that script.
$fixtures = sys_get_temp_dir() . '/syslog-entry-points-' . bin2hex(random_bytes(4));

foreach ([...$entries, 'syslog_counter.php'] as $entry) {
	@mkdir(dirname($fixtures . '/' . $entry), 0700, true);
	file_put_contents($fixtures . '/' . $entry, '<?php require ' . var_export(__FILE__, true) . ";\n");
}

try {
	registry_database('CREATE DATABASE', $database);
	registry_database('USE', $database);

	if ($mode === 'registry') {
		// The table as Cacti before 1.2.32 created it; the first claim converts it.
		registry_create_legacy_processes_table();
	} else {
		$pdo->exec('CREATE TABLE processes (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, pid INT UNSIGNED NOT NULL DEFAULT 0,
			tasktype VARCHAR(20) NOT NULL DEFAULT \'\', taskname VARCHAR(40) NOT NULL DEFAULT \'\', taskid INT UNSIGNED NOT NULL DEFAULT 0,
			timeout INT UNSIGNED DEFAULT 300, started TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)) ENGINE=InnoDB');
	}

	// The schema CLI, or any other process borrowing the registration for a
	// table repair, holds it; every entry point is refused.
	foreach (['cli/syslog_schema.php', 'syslog_counter.php'] as $borrower) {
		$holder = claim_child($borrower);
		registry_check(registry_child_state($holder) === 'held', "$borrower takes the master registration");
		$holder_pid = proc_get_status($holder[0])['pid'];

		foreach (array_slice($entries, 1) as $entry) {
			$second = claim_child($entry);
			registry_check(registry_child_state($second) === 'busy', "$entry is refused while $borrower holds the registration");
			registry_child_finish($second);
			registry_check(claim_holder() === $holder_pid, "$entry neither took nor released the registration $borrower holds");
		}

		registry_check(proc_get_status($holder[0])['running'], "A live $borrower holder is never signalled");
		registry_child_finish($holder);
		registry_check(claim_holder() === 0, "$borrower releases its registration");
	}

	// A holder that died leaves its row; the next claimant retires exactly that row.
	$pdo->exec($dead);
	$process = claim_child('syslog_process.php');
	registry_check(registry_child_state($process) === 'held', 'A claimant retires the row of a holder that has exited');
	registry_child_finish($process);
	registry_check(claim_holder() === 0, 'The claimant released the registration it took over');

	// A live process that is not PHP keeps an unexpired row, and loses it once the row has expired.
	$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (" . posix_getppid() . ", 'syslog', 'master', 1, 1200, NOW())");
	registry_check(!syslog_master_claim(1, 1200), 'An unexpired row of a live process is kept whatever the process runs');
	$pdo->exec('UPDATE processes SET started = NOW() - INTERVAL 1300 SECOND');
	registry_check(syslog_master_claim(1, 1200) && claim_holder() === getmypid(), 'An expired row whose pid now names an unrelated program is retired');
	syslog_master_release(1);

	// Past its timeout, a holder running another entry point is kept and never
	// signalled; one running the same entry point is signalled, but keeps its
	// row until it has exited.
	$slow = claim_child('syslog_batch_transfer.php');
	registry_check(registry_child_state($slow) === 'held', 'The slow holder takes the registration');
	$slow_pid = proc_get_status($slow[0])['pid'];
	$pdo->exec('UPDATE processes SET started = NOW() - INTERVAL 1300 SECOND');

	registry_check(!syslog_master_claim(1, 1200), 'This script is refused beside an expired holder running another entry point');

	foreach (['syslog_process.php', 'syslog_batch_transfer.php'] as $entry) {
		$claimant = claim_child($entry);
		registry_check(registry_child_state($claimant) === 'busy' && claim_holder() === $slow_pid, "$entry is refused, and the expired holder keeps its row");
		registry_child_finish($claimant);

		if ($entry === 'syslog_process.php') {
			usleep(200000);
			registry_check(proc_get_status($slow[0])['running'], 'Another entry point never signals an expired holder');
		}
	}

	for ($wait = 0; $wait < 100 && proc_get_status($slow[0])['running']; $wait++) {
		usleep(20000);
	}

	registry_check(!proc_get_status($slow[0])['running'], 'The same entry point ended the holder past its timeout');
	proc_close($slow[0]);
	$process = claim_child('syslog_process.php');
	registry_check(registry_child_state($process) === 'held', 'The next claim retires the ended holder\'s row');
	registry_child_finish($process);

	// A replacement registered with the same pid and start time between a claim's
	// read and its delete is a different row, and is kept.
	$pdo->exec("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (" . posix_getppid() . ", 'syslog', 'master', 1, 1200, NOW() - INTERVAL 1300 SECOND)");
	$started       = $pdo->query("SELECT started FROM processes WHERE taskname = 'master'")->fetchColumn();
	$before_delete = static function () use ($pdo, $started) {
		$pdo->exec('DELETE FROM processes');
		$pdo->prepare("INSERT INTO processes (pid, tasktype, taskname, taskid, timeout, started) VALUES (?, 'syslog', 'master', 1, 86400, ?)")->execute([posix_getppid(), $started]);
	};
	registry_check(!syslog_master_claim(1, 1200) && !isset($before_delete), 'A claim does not take over a replacement registered after its read');
	registry_check((int) $pdo->query("SELECT COUNT(*) FROM processes WHERE taskname = 'master' AND timeout = 86400")->fetchColumn() === 1, 'The replacement with the same pid and start time keeps its row');
	$pdo->exec('DELETE FROM processes');

	// Two entry points started together, with the registration free and with a dead holder's row left behind.
	foreach ([false, true] as $stale) {
		for ($round = 0; $round < 20; $round++) {
			if ($stale) {
				$pdo->exec($dead);
			}

			$start    = microtime(true) + 0.5;
			$first    = $entries[$round % 4];
			$second   = $entries[($round + 1) % 4];
			$children = [claim_child($first, $start), claim_child($second, $start)];
			$states   = array_map('registry_child_state', $children);
			$winner   = array_search('held', $states, true);
			$sorted   = $states;
			sort($sorted);
			$label    = "$first and $second" . ($stale ? ' over a dead holder\'s row' : '') . " (round $round)";

			registry_check($sorted === ['busy', 'held'], "Exactly one of two simultaneous entry points takes the registration: $label");
			registry_check(claim_holder() === proc_get_status($children[$winner][0])['pid'], "The registry names the winner: $label");
			registry_check((int) db_fetch_cell_prepared("SELECT COUNT(*) FROM processes WHERE tasktype = 'syslog' AND taskname = 'master'", []) === 1, "One registration row exists: $label");

			array_map('registry_child_finish', $children);
			registry_check(claim_holder() === 0, "The winner released its registration: $label");
		}
	}

	print "Master claim $mode checks passed: $checks\n";
} finally {
	registry_database('DROP DATABASE IF EXISTS', $database);

	foreach ([...$entries, 'syslog_counter.php'] as $entry) {
		@unlink($fixtures . '/' . $entry);
	}

	@rmdir($fixtures . '/cli');
	@rmdir($fixtures);
}
