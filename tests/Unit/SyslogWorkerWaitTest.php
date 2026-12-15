<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU Public License as published by     |
 | the Free Software Foundation; either version 2 of the License, or      |
 | (at your option) any later version.                                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression coverage for the master/worker race: the master poller must
 * not continue past a parallel phase until the worker children have
 * registered, completed, and recorded their statistics.  Before the fix,
 * syslog_wait_workers() was defined but never called, and the master raced
 * ahead of its children after a bare sleep(2), duplicating or stranding
 * incoming records.
 *
 * The wait helpers live in functions.php so the test bootstrap can load
 * them; the wiring inside the syslog_process.php master flow is covered
 * by the source scan in the last test.  The fakes feed the wait a
 * snapshot of the process table per poll, so each scenario pins down the
 * exact poll sequence.  Note that the Stage 2 debug line calls
 * syslog_workers_running() a second time per iteration, which each
 * scenario's snapshot list accounts for.
 */

syslog_load_plugin_source('includes/functions.php');

/**
 * Install fakes that replay a fixed snapshot of the process table on
 * every poll and record every log line and DELETE issued.
 *
 * @param array $snapshots List of pid arrays, one per process table poll
 * @param array $logs      Filled with every cacti_log() message
 * @param array $deletes   Filled with every db_execute() statement
 * @param array $stats     Child numbers that recorded statistics
 * @param int   $stats_at  Process table poll from which the statistics are
 *                         visible; by default once the last snapshot is reached
 *
 * @return void
 */
function syslog_wait_test_environment(array $snapshots, array &$logs, array &$deletes, array $stats = [1, 2], ?int $stats_at = null) {
	$logs     = [];
	$deletes  = [];
	$poll     = 0;
	$stats_at = $stats_at ?? max(0, cacti_sizeof($snapshots) - 1);

	test_override('db_fetch_assoc', function ($sql) use ($snapshots, $stats, $stats_at, &$poll) {
		if (str_contains($sql, 'FROM settings')) {
			if ($poll < $stats_at) {
				return [];
			}

			return array_map(function ($child) {
				return ['name' => 'stats_syslog_child_' . $child];
			}, $stats);
		}

		// The last snapshot repeats so a runaway loop fails the poll
		// count assertion below rather than looping the suite forever.
		$pids = $snapshots[min($poll++, max(0, cacti_sizeof($snapshots) - 1))];

		return array_map(function ($pid, $index) {
			return ['pid' => $pid, 'taskid' => $index + 1];
		}, $pids, array_keys($pids));
	});

	test_override('cacti_process_still_running', function ($pid) {
		return true;
	});

	test_override('db_execute', function ($sql) use (&$deletes) {
		$deletes[] = $sql;

		return true;
	});

	test_override('cacti_log', function ($message) use (&$logs) {
		$logs[] = $message;
	});

	return function () use (&$poll) {
		return $poll;
	};
}

it('waits while registered workers are still running', function () {
	$logs    = [];
	$deletes = [];

	$polls = syslog_wait_test_environment(
		[[101, 102], [101], [101], []],
		$logs, $deletes
	);

	// Stage 1 sees both children registered.  Stage 2 must keep polling
	// while they run: first poll still sees a child, the debug line
	// counts a second poll, and only then do both finish.
	syslog_wait_workers(2);

	expect($logs)->toBeEmpty('A clean drain must not log any warnings');
	expect($deletes)->toBeEmpty('Live workers must not have their process rows removed');
	expect($polls())->toBe(4, 'The master must poll the process table until the children drain');
});

it('removes the stale row of a worker that died without unregistering', function () {
	$logs    = [];
	$deletes = [];

	$polls = syslog_wait_test_environment(
		[[201], [201], []],
		$logs, $deletes
	);

	// The worker registered, then died without unregistering: a bare
	// running-count loop would block the master forever on its stale
	// process table row.
	$liveness = 0;

	test_override('cacti_process_still_running', function ($pid) use (&$liveness) {
		return $liveness++ === 0;
	});

	syslog_wait_workers(1);

	expect($deletes)->toHaveCount(1, 'The dead worker process row must be removed');
	expect($deletes[0])->toContain('DELETE FROM processes');
	expect($deletes[0])->toContain("pid = 201");
	expect($logs)->toContain('WARNING: Syslog worker PID 201 is no longer running, removing its stale process entry');
	expect($logs)->not->toContain('WARNING: Syslog worker(s) exited without recording completion: 1');
});

it('warns when a worker exits without recording its statistics', function () {
	$logs    = [];
	$deletes = [];

	$polls = syslog_wait_test_environment(
		[[301, 302], []],
		$logs, $deletes,
		[1]
	);

	// Both children registered and drained, but only worker 1 recorded
	// its statistics; worker 2 never came up.
	syslog_wait_workers(2);

	expect($logs)->toContain('WARNING: Syslog worker(s) exited without recording completion: 2');
});

it('does not wait out the registration window for workers that already finished (issue#479)', function () {
	$logs    = [];
	$deletes = [];

	// Both children registered, recorded statistics and unregistered
	// before the master's first poll.  Counting only registered workers
	// held the master for the whole ten second window on every phase.
	$polls = syslog_wait_test_environment([[]], $logs, $deletes, [1, 2], 0);

	syslog_wait_workers(2);

	expect($polls())->toBe(2, 'Finished workers must end the registration wait at once');
	expect($logs)->toBeEmpty();
});

it('counts a worker once while it is both registered and reported', function () {
	$logs    = [];
	$deletes = [];

	// Child 1 has written its statistics but not yet unregistered, and
	// child 2 has not registered.  Adding the two counts would end the
	// registration wait before child 2 appears.
	$polls = syslog_wait_test_environment([[501], [501, 502], []], $logs, $deletes, [1], 0);

	syslog_wait_workers(2);

	// Registration ends on the second poll and the drain takes one more.
	// Adding the counts would end registration on the first poll and need
	// four polls in total.
	expect($polls())->toBe(3, 'The master must keep waiting for the unregistered child');
});

it('does not count a late report from an earlier run as a current result', function () {
	$logs    = [];
	$deletes = [];

	$polls = syslog_wait_test_environment([[], [601, 602], []], $logs, $deletes, [1, 2], 0);

	// Both rows belong to another run, so they must neither end the
	// registration wait nor satisfy the completion check.
	test_override('db_fetch_assoc', (function ($inner) {
		return function ($sql) use ($inner) {
			$rows = $inner($sql);

			if (str_contains($sql, 'FROM settings')) {
				foreach ($rows as &$row) {
					$row['value'] = json_encode(['run_id' => 'earlier', 'phase' => 'transfer']);
				}
			}

			return $rows;
		};
	})($GLOBALS['__test_overrides']['db_fetch_assoc']));

	syslog_wait_workers(2, 'current', 'transfer');

	expect($polls())->toBe(3, 'Stale reports must not end the registration wait');
	expect($logs)->toContain('WARNING: Syslog worker(s) exited without recording completion: 1, 2');
});

it('accepts the reports of the current run and phase', function () {
	$logs    = [];
	$deletes = [];

	$polls = syslog_wait_test_environment([[]], $logs, $deletes, [1, 2], 0);

	test_override('db_fetch_assoc', (function ($inner) {
		return function ($sql) use ($inner) {
			$rows = $inner($sql);

			if (str_contains($sql, 'FROM settings')) {
				foreach ($rows as &$row) {
					$row['value'] = json_encode(['run_id' => 'current', 'phase' => 'references']);
				}
			}

			return $rows;
		};
	})($GLOBALS['__test_overrides']['db_fetch_assoc']));

	syslog_wait_workers(2, 'current', 'references');

	expect($polls())->toBe(2);
	expect($logs)->toBeEmpty();
});

it('waits out the registration window instead of racing ahead at zero', function () {
	$logs    = [];
	$deletes = [];

	$polls = syslog_wait_test_environment(
		[[], [401, 402], []],
		$logs, $deletes
	);

	/*
	 * No child has reached the process table on the first poll.  The
	 * registration grace must hold the master here instead of letting
	 * the zero count look like a completed phase, which is precisely
	 * the race the bare sleep(2) used to hide.
	 */
	syslog_wait_workers(2);

	expect($polls())->toBeGreaterThanOrEqual(3, 'The wait must re-poll while children register');
	expect($logs)->toBeEmpty('Registered children that drain cleanly must not log warnings');
	expect($deletes)->toBeEmpty();
});

it('wires the wait into both parallel phases of the master poller', function () {
	$root    = dirname(__DIR__, 2);
	$process = file_get_contents($root . '/syslog_process.php');

	// The master must block after launching each phase, scoped to the run
	// and phase it launched.
	foreach (['references', 'transfer'] as $phase) {
		$launch = strpos($process, "syslog_launch_workers('$phase'");

		if ($launch === false) {
			throw new RuntimeException("The '$phase' phase launch is missing from the master flow");
		}

		if (strpos($process, "syslog_wait_workers(\$launched, \$run_id, '$phase');", $launch) === false) {
			throw new RuntimeException("The '$phase' phase launch is not followed by a wait");
		}
	}

	expect($process)->toContain("syslog_aggregate_worker_stats(\$launched, \$run_id, 'transfer')");

	// A child that cannot register must leave a breadcrumb and exit
	// non-zero, never exit silently.
	$register = strpos($process, "register_process_start('syslog', 'child'");

	if ($register === false) {
		throw new RuntimeException('The child registration call is missing');
	}

	$block = substr($process, $register, strpos($process, 'exit(1);', $register) - $register);

	expect(strpos($block, 'cacti_log('))->not->toBeFalse('Registration failure must be logged');

	if (preg_match("/register_process_start\('syslog', 'child'[^;]*;\s*\n\s*exit\(0\);/", $process)) {
		throw new RuntimeException('A child registration failure must not exit silently');
	}
});
afterEach(function () {
	unset($GLOBALS['database_sessions']);
});

/**
 * Make $pdo Cacti's default connection and record, for each worker read,
 * which table it read, whether it was given that connection and whether a
 * transaction was open on it.
 *
 * @param PDO|null $pdo   Cacti's connection, or null for none
 * @param array    $reads Filled with one [table, on the connection, in a transaction] per read
 *
 * @return void
 */
function syslog_primary_read_environment(?PDO $pdo, array &$reads) {
	$GLOBALS['database_hostname'] = 'localhost';
	$GLOBALS['database_port']     = 3306;
	$GLOBALS['database_default']  = 'cacti';
	$GLOBALS['database_sessions'] = $pdo === null ? [] : ['localhost:3306:cacti' => $pdo];

	test_override('db_fetch_assoc', function ($sql, $log, $connection) use ($pdo, &$reads) {
		$table   = str_contains($sql, 'FROM settings') ? 'settings' : 'processes';
		$reads[] = [$table, $pdo !== null && $connection === $pdo, $pdo !== null && $pdo->inTransaction()];

		return $table === 'settings'
			? [['name' => 'stats_syslog_child_2', 'value' => '{}']]
			: [['pid' => 201, 'taskid' => 1]];
	});
}

it('reads the worker registry and statistics in a transaction of their own on Cacti\'s connection, so a read/write split proxy answers them from the primary (#502)', function () {
	$pdo   = new PDO('sqlite::memory:');
	$reads = [];

	syslog_primary_read_environment($pdo, $reads);

	// syslog_workers_accounted() reads the registry and the statistics back to back.
	expect(syslog_workers_accounted(2))->toBe(2)
		->and(syslog_aggregate_worker_stats(2)['success'])->toBeFalse()
		->and($reads)->toBe([['processes', true, true], ['settings', true, true], ['settings', true, true]])
		->and($pdo->inTransaction())->toBeFalse();
});

it('leaves a transaction the caller holds open for the caller (#502)', function () {
	$pdo   = new PDO('sqlite::memory:');
	$reads = [];

	syslog_primary_read_environment($pdo, $reads);
	$pdo->beginTransaction();

	expect(syslog_workers_running_ids())->toBe([1])
		->and($reads)->toBe([['processes', true, true]])
		->and($pdo->inTransaction())->toBeTrue();

	$pdo->rollBack();
});

it('still reads the worker registry when Cacti has no connection to start a transaction on', function () {
	$reads = [];

	syslog_primary_read_environment(null, $reads);

	expect(syslog_workers_running_ids())->toBe([1])
		->and($reads)->toBe([['processes', false, false]]);
});

it('reads the workers to stop on shutdown inside a transaction (#502)', function () {
	$process = file_get_contents(dirname(__DIR__, 2) . '/syslog_process.php');
	$start   = strpos($process, 'function syslog_kill_workers()');

	expect($start)->not->toBeFalse()
		->and(substr($process, $start, 300))->toContain('syslog_read_on_primary(fn($connection) => db_fetch_assoc("SELECT pid');
});
