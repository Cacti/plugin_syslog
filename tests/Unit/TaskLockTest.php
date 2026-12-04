<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Mutual exclusion at the six places that serialize Syslog work (#502).
 * Each site is driven to success, to an early failure return, and to an
 * exception, and is also run while another process holds its lock.
 */

afterEach(function () {
	syslog_test_reset_globals();
	unset($GLOBALS['syslog_task_lock_clock']);
});

function task_lock_fixture(?int $lock): void {
	syslog_test_reset_globals();
	$GLOBALS['config']['poller_id'] = 3;
	$GLOBALS['syslogdb_default']    = 'lock_test';
	$GLOBALS['task_lock']           = ['lock' => $lock, 'locks' => [], 'logs' => [], 'work' => 0];
	unset($GLOBALS['syslog_task_lock_clock']);
	test_override('cacti_log', function ($text) {
		$GLOBALS['task_lock']['logs'][] = $text;
	});
}

/** Answer and record a named lock statement; anything else returns $other. */
function task_lock_named(string $sql, array $params, $other = 1) {
	if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) {
		$GLOBALS['task_lock']['locks'][] = [$sql, $params[0] ?? null];

		return str_contains($sql, 'GET_LOCK') ? $GLOBALS['task_lock']['lock'] : 1;
	}

	return $other;
}

function task_lock_work(string $outcome, string $message): void {
	$GLOBALS['task_lock']['work']++;

	if ($outcome === 'exception') {
		throw new RuntimeException($message);
	}
}

function task_lock_run_health(string $outcome) {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslog_incoming_config'] = ['timeField' => 'received_at'];
	$settings                          = ['syslog_enabled' => 'on', 'syslog_remote_enabled' => 'on', 'poller_interval' => '300', 'syslog_pipeline_health_email' => 'ops@example.test'];
	test_override('read_config_option', fn ($name) => $settings[$name] ?? '');
	test_override('syslog_db_table_exists', fn () => true);
	test_override('syslog_db_fetch_assoc', fn () => [['name' => 'last_end_time', 'value' => (string) time(), 'updated' => time()]]);
	test_override('syslog_db_fetch_row', function ($sql) use ($outcome) {
		task_lock_work($outcome, 'health query failed');

		return str_contains($sql, 'syslog_incoming') ? ['pending' => 20000, 'oldest' => time()] : ['pending' => 0, 'oldest_pending' => ''];
	});
	test_override('syslog_db_fetch_cell_prepared', fn ($sql, $params) => task_lock_named($sql, $params));
	// A failed status write is the function's early return before mailing.
	test_override('syslog_db_execute_prepared', fn () => $outcome !== 'failure');
	test_override('mailer', fn () => '');

	return syslog_pipeline_health_check();
}

function task_lock_run_partition_create(string $outcome) {
	syslog_load_plugin_source('includes/functions.php');
	test_override('syslog_db_fetch_cell_prepared', fn ($sql, $params) => task_lock_named($sql, $params));
	test_override('syslog_db_fetch_row_prepared', function () use ($outcome) {
		task_lock_work($outcome, 'partition lookup failed');

		// An existing partition is success; no row leaves an unknown overflow, which defers.
		return $outcome === 'success' ? ['PARTITION_NAME' => 'd20260103'] : [];
	});
	$reason = '';

	return syslog_partition_create('syslog', 1767398400, $reason, 'day');
}

function task_lock_run_partition_remove(string $outcome) {
	syslog_load_plugin_source('includes/functions.php');
	test_override('syslog_db_fetch_cell_prepared', fn ($sql, $params) => task_lock_named($sql, $params));
	test_override('read_config_option', fn ($name) => $name === 'syslog_retention' && $outcome !== 'failure' ? '30' : '');
	test_override('syslog_db_fetch_assoc_prepared', function () use ($outcome) {
		task_lock_work($outcome, 'partition list failed');

		return [['PARTITION_NAME' => 'd20000101', 'PARTITION_DESCRIPTION' => '946771200', 'PARTITION_EXPRESSION' => 'UNIX_TIMESTAMP(`logtime`)']];
	});
	test_override('syslog_db_execute_prepared', fn () => true);

	return syslog_partition_remove('syslog');
}

function task_lock_run_recoveries(string $outcome) {
	syslog_load_plugin_source('includes/functions.php');
	test_override('syslog_db_fetch_cell_prepared', fn ($sql, $params) => task_lock_named($sql, $params));
	test_override('syslog_db_execute_prepared', function () use ($outcome) {
		task_lock_work($outcome, 'recovery cleanup failed');

		return $outcome !== 'failure';
	});
	test_override('syslog_db_fetch_assoc_prepared', fn () => []);

	return syslog_threshold_deliver_recoveries(1000);
}

function task_lock_run_replace_data(string $outcome) {
	syslog_load_plugin_source('includes/processing.php');
	$target                         = new stdClass();
	$source                         = new stdClass();
	$GLOBALS['task_lock']['target'] = $target;
	test_override('db_fetch_row', fn () => ['Create Table' => 'CREATE TABLE `syslog_alert` (`id` INT PRIMARY KEY) ENGINE=InnoDB']);
	test_override('db_fetch_cell_prepared', function ($sql, $params, $column, $log, $connection) use ($target) {
		if (str_contains($sql, '_LOCK(')) {
			expect($connection)->toBe($target);
		}

		return task_lock_named($sql, $params);
	});
	test_override('db_execute', function ($sql) use ($outcome) {
		if (!str_starts_with($sql, 'CREATE TABLE')) {
			return true;
		}
		task_lock_work($outcome, 'snapshot create failed');

		return $outcome !== 'failure';
	});
	$rows = [];

	return syslog_replace_data('syslog_alert', $rows, $target, $source, 7);
}

function task_lock_run_dashboard(string $outcome) {
	syslog_load_plugin_source('setup.php');
	test_override('syslog_db_fetch_cell_prepared', fn ($sql, $params) => task_lock_named($sql, $params, 0));
	test_override('syslog_db_execute', function ($sql) use ($outcome) {
		if ($sql !== 'START TRANSACTION') {
			return true;
		}
		$GLOBALS['task_lock']['work']++;

		return $outcome !== 'failure';
	});
	test_override('syslog_db_execute_prepared', function () use ($outcome) {
		if ($outcome === 'exception') {
			throw new RuntimeException('dashboard insert failed');
		}

		return true;
	});
	test_override('syslog_db_fetch_insert_id', fn () => 42);

	return syslog_dashboard_seed_default();
}

/*
 * site => [runner, named lock wait seconds, named lock name, result when the
 * lock is held elsewhere, log line when the lock is held elsewhere, results
 * after success and after the early failure return]
 *
 * The health, recovery and dashboard names are written out byte for byte:
 * older plugin versions take exactly these names, so they must never change.
 * They are sha1('lock_test:3') and md5('lock_test') of database lock_test
 * and poller 3.
 */
function task_lock_sites(): array {
	return [
		'pipeline health'    => ['task_lock_run_health', 0, 'syslog_health_7502b8a0c832915c87fde9e4f96e11674026527f', null, null, [null, null]],
		'partition create'   => ['task_lock_run_partition_create', 10, substr(hash('sha256', 'lock_test.syslog_partition_create.syslog'), 0, 60), false, "SYSLOG: Unable to acquire partition create lock for 'syslog'", [true, false]],
		'partition remove'   => ['task_lock_run_partition_remove', 10, substr(hash('sha256', 'lock_test.syslog_partition_remove.syslog'), 0, 60), 0, "SYSLOG: Unable to acquire partition remove lock for 'syslog'", [1, 0]],
		'recovery delivery'  => ['task_lock_run_recoveries', 0, 'syslog-clear:7502b8a0c832915c87fde9e4f96e11674026527f', null, null, [null, null]],
		'rule snapshot'      => ['task_lock_run_replace_data', 5, 'syslog_rule_snapshot_syslog_alert', false, null, [true, false]],
		'dashboard seed'     => ['task_lock_run_dashboard', 5, 'syslog_dashboard_bd6709e523caf8a3db8a588bf83012b7', null, null, [null, null]],
	];
}

function task_lock_site_names(): array {
	return array_keys(task_lock_sites());
}

/** Run a site, returning [result, exception message]. */
function task_lock_call(string $site, string $outcome): array {
	try {
		return [task_lock_sites()[$site][0]($outcome), null];
	} catch (RuntimeException $error) {
		return [null, $error->getMessage()];
	}
}

describe('named lock path', function () {
	it('skips the work while another process holds the lock', function (string $site) {
		[, $wait, $name, $result, $log] = task_lock_sites()[$site];
		task_lock_fixture(0);

		expect(task_lock_call($site, 'success'))->toBe([$result, null])
			->and($GLOBALS['task_lock']['work'])->toBe(0)
			->and($GLOBALS['task_lock']['locks'])->toBe([["SELECT GET_LOCK(?, $wait)", $name]]);

		if ($log !== null) {
			expect($GLOBALS['task_lock']['logs'])->toContain($log);
		}
	})->with(task_lock_site_names());

	it('releases the lock after success, an early failure return and an exception', function (string $site, string $outcome) {
		[, $wait, $name, , , $results] = task_lock_sites()[$site];
		task_lock_fixture(1);

		[$result, $error] = task_lock_call($site, $outcome);

		expect($error === null)->toBe($outcome !== 'exception')
			->and($result)->toBe(['success' => $results[0], 'failure' => $results[1], 'exception' => null][$outcome])
			->and($GLOBALS['task_lock']['work'])->toBeGreaterThan(0)
			->and($GLOBALS['task_lock']['locks'])->toBe([["SELECT GET_LOCK(?, $wait)", $name], ['SELECT RELEASE_LOCK(?)', $name]]);
	})->with(task_lock_site_names())->with(['success', 'failure', 'exception']);

	it('reports a failed lock query separately from contention at the partition sites', function (string $site, $result, string $log) {
		task_lock_fixture(null);

		expect(task_lock_call($site, 'success'))->toBe([$result, null])
			->and($GLOBALS['task_lock']['work'])->toBe(0)
			->and($GLOBALS['task_lock']['logs'])->toContain($log)
			->and(array_column($GLOBALS['task_lock']['locks'], 0))->not->toContain('SELECT RELEASE_LOCK(?)');
	})->with([
		['partition create', false, "SYSLOG: GET_LOCK call failed for partition create on 'syslog'"],
		['partition remove', 0, "SYSLOG: GET_LOCK call failed for partition remove on 'syslog'"],
	]);
});

/**
 * Report Cacti's process registry as cluster-safe and record its use. Each
 * registration attempt takes the next answer from $free; the last repeats.
 * $expired is how many timed-out holders the first expiry sweep removes.
 * Waits run on a fake clock that advances by each pause instead of sleeping.
 */
function task_lock_registry(array $free = [true], int $expired = 0): void {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['task_lock'] += ['registered' => [], 'unregistered' => [], 'now' => 1000.0, 'paused' => []];
	$GLOBALS['syslog_task_lock_clock'] = function (int $usec): float {
		if ($usec > 0) {
			$GLOBALS['task_lock']['paused'][] = $usec;
		}

		return $GLOBALS['task_lock']['now'] += $usec / 1000000;
	};
	$GLOBALS['task_lock']['free']    = $free;
	$GLOBALS['task_lock']['expired'] = $expired;
	test_override('cacti_process_registry_ensure_table', fn () => true);
	test_override('register_process', function (...$args) {
		$GLOBALS['task_lock']['registered'][] = $args;

		return count($GLOBALS['task_lock']['free']) > 1 ? array_shift($GLOBALS['task_lock']['free']) : $GLOBALS['task_lock']['free'][0];
	});
	test_override('unregister_process', function (...$args) {
		$GLOBALS['task_lock']['unregistered'][] = $args;

		return true;
	});
	test_override('db_affected_rows', function () {
		$removed                         = $GLOBALS['task_lock']['expired'];
		$GLOBALS['task_lock']['expired'] = 0;

		return $removed;
	});
}

describe('process registry helper', function () {
	it('leaves a Cacti without a cluster-safe registry on its named lock', function () {
		task_lock_fixture(1);
		syslog_load_plugin_source('includes/functions.php');
		test_override('register_process', fn () => throw new LogicException('registry used'));

		expect(syslog_task_lock('health', 3, 0, 300))->toBeNull();
	});

	it('registers the task for this process with its timeout', function () {
		task_lock_fixture(1);
		task_lock_registry();

		expect(syslog_task_lock('health', 3, 0, 300))->toBeTrue()
			->and($GLOBALS['task_lock']['registered'])->toBe([['syslog', 'health', 3, getmypid(), 300]]);
	});

	it('tries once when it may not wait', function () {
		task_lock_fixture(1);
		task_lock_registry([false]);
		// The real clock: a caller that may not wait never pauses.
		unset($GLOBALS['syslog_task_lock_clock']);
		$start = microtime(true);

		expect(syslog_task_lock('health', 3, 0, 300))->toBeFalse()
			->and($GLOBALS['task_lock']['registered'])->toHaveCount(1)
			->and(microtime(true) - $start)->toBeLessThan(0.2);
	});

	it('waits for the holder until the deadline', function () {
		task_lock_fixture(1);
		task_lock_registry([false]);
		$start = microtime(true);

		expect(syslog_task_lock('partition_create_syslog', 3, 1, 1200))->toBeFalse()
			->and($GLOBALS['task_lock']['now'] - 1000.0)->toBe(1.0)
			->and($GLOBALS['task_lock']['paused'])->toBe(array_fill(0, 4, 250000))
			->and($GLOBALS['task_lock']['registered'])->toHaveCount(5)
			->and(microtime(true) - $start)->toBeLessThan(0.5);
	});

	it('takes the task when the holder finishes during the wait', function () {
		task_lock_fixture(1);
		task_lock_registry([false, false, true]);

		expect(syslog_task_lock('partition_create_syslog', 3, 5, 1200))->toBeTrue()
			->and($GLOBALS['task_lock']['registered'])->toHaveCount(3);
	});

	it('retires a holder that outlived its timeout without waiting', function () {
		task_lock_fixture(1);
		task_lock_registry([false, true], 1);

		expect(syslog_task_lock('health', 3, 0, 300))->toBeTrue()
			->and($GLOBALS['task_lock']['registered'])->toHaveCount(2);

		$sweep = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => str_starts_with($call['sql'], 'DELETE FROM processes')));
		expect($sweep)->toHaveCount(1)
			->and($sweep[0]['sql'])->toContain('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()')
			->and($sweep[0]['params'])->toBe(['syslog', 'health', 3]);
	});

	it('registers the replacement entry with the same timeout after retiring an expired holder', function () {
		task_lock_fixture(1);
		task_lock_registry([false, true], 1);

		expect(syslog_task_lock('health', 3, 0, 300))->toBeTrue()
			->and($GLOBALS['task_lock']['registered'])->toBe([
				['syslog', 'health', 3, getmypid(), 300],
				['syslog', 'health', 3, getmypid(), 300],
			]);
	});

	it('pauses for the time it is given and reads the time as a float', function () {
		syslog_load_plugin_source('includes/functions.php');
		$start = microtime(true);
		$now   = syslog_task_lock_clock(200000);

		expect(microtime(true) - $start)->toBeGreaterThanOrEqual(0.19)
			->and($now)->toBeFloat()
			->and($now)->toBeGreaterThanOrEqual($start + 0.19);
	});

	it('makes one immediate retry per expiry sweep', function () {
		task_lock_fixture(1);
		task_lock_registry([false]);
		test_override('db_affected_rows', fn () => 1);
		test_override('register_process', function (...$args) {
			$GLOBALS['task_lock']['registered'][] = $args;

			if (count($GLOBALS['task_lock']['registered']) > 10) {
				throw new LogicException('registration retried without a bound');
			}

			return false;
		});

		expect(syslog_task_lock('health', 3, 0, 300))->toBeFalse()
			->and($GLOBALS['task_lock']['registered'])->toHaveCount(2);
	});

	it('removes only this process\'s entry on release', function () {
		task_lock_fixture(1);
		task_lock_registry();

		syslog_task_unlock('health', 3);

		expect($GLOBALS['task_lock']['unregistered'])->toBe([['syslog', 'health', 3, getmypid()]]);
	});
});

// site => [registry task name, task id, entry timeout seconds]
function task_lock_registry_sites(): array {
	return [
		'pipeline health'   => ['health', 3, 300],
		'partition create'  => ['partition_create_syslog', 3, 1200],
		'partition remove'  => ['partition_remove_syslog', 3, 1200],
		'recovery delivery' => ['recovery', 3, 1200],
		'rule snapshot'     => ['rules_syslog_alert', 7, 300],
		'dashboard seed'    => ['dashboard', 3, 300],
	];
}

describe('process registry path', function () {
	it('holds the task in the registry instead of a named lock', function (string $site, string $outcome) {
		[$task, $taskid, $timeout] = task_lock_registry_sites()[$site];
		[, , , , , $results]       = task_lock_sites()[$site];
		task_lock_fixture(1);
		task_lock_registry();

		[$result, $error] = task_lock_call($site, $outcome);

		expect($error === null)->toBe($outcome !== 'exception')
			->and($result)->toBe(['success' => $results[0], 'failure' => $results[1], 'exception' => null][$outcome])
			->and($GLOBALS['task_lock']['work'])->toBeGreaterThan(0)
			->and($GLOBALS['task_lock']['locks'])->toBe([])
			->and($GLOBALS['task_lock']['registered'])->toBe([['syslog', $task, $taskid, getmypid(), $timeout]])
			->and($GLOBALS['task_lock']['unregistered'])->toBe([['syslog', $task, $taskid, getmypid()]]);
	})->with(array_keys(task_lock_registry_sites()))->with(['success', 'failure', 'exception']);

	it('keys a rule snapshot by this collector when no target collector is given', function () {
		task_lock_fixture(1);
		task_lock_registry();
		syslog_load_plugin_source('includes/processing.php');
		$GLOBALS['syslog_cnn']      = new stdClass();
		$GLOBALS['local_db_cnn_id'] = new stdClass();
		test_override('db_fetch_row', fn () => ['Create Table' => 'CREATE TABLE `syslog_alert` (`id` INT PRIMARY KEY) ENGINE=InnoDB']);
		$rows = [];

		expect(syslog_replace_data('syslog_alert', $rows))->toBeTrue()
			->and($GLOBALS['task_lock']['registered'])->toBe([['syslog', 'rules_syslog_alert', 3, getmypid(), 300]]);
	});

	it('skips the work after the same wait while another process holds the task', function (string $site) {
		[, $wait, , $result, $log] = task_lock_sites()[$site];
		task_lock_fixture(1);
		task_lock_registry([false]);
		$start = microtime(true);

		expect(task_lock_call($site, 'success'))->toBe([$result, null])
			->and($GLOBALS['task_lock']['now'] - 1000.0)->toBe((float) $wait)
			->and(microtime(true) - $start)->toBeLessThan(0.5)
			->and($GLOBALS['task_lock']['work'])->toBe(0)
			->and($GLOBALS['task_lock']['locks'])->toBe([])
			->and($GLOBALS['task_lock']['registered'])->not->toBeEmpty()
			->and($GLOBALS['task_lock']['unregistered'])->toBe([]);

		if ($log !== null) {
			expect($GLOBALS['task_lock']['logs'])->toContain($log);
		}
	})->with(array_keys(task_lock_registry_sites()));
});

// The sites that run only from the command line; their task id is this host's poller id.
function task_lock_local_sites(): array {
	return ['pipeline health', 'partition create', 'partition remove', 'recovery delivery'];
}

/**
 * Another process holds the task through an entry past its expiry, with pid
 * 4242 that is $running or not. Registration fails until a sweep removes the
 * entry; each sweep is recorded as [sql, params].
 */
function task_lock_expired_holder(bool $running): void {
	task_lock_registry();
	$GLOBALS['task_lock'] += ['held' => true, 'probed' => [], 'swept' => []];
	test_override('register_process', function (...$args) {
		$GLOBALS['task_lock']['registered'][] = $args;

		return !$GLOBALS['task_lock']['held'];
	});
	test_override('db_fetch_cell_prepared', fn ($sql) => str_contains($sql, 'FROM processes') && $GLOBALS['task_lock']['held'] ? '4242' : '');
	test_override('db_execute_prepared', function ($sql, $params) {
		if (str_starts_with($sql, 'DELETE FROM processes')) {
			$GLOBALS['task_lock']['swept'][]  = [$sql, $params];
			$GLOBALS['task_lock']['expired']  = (int) $GLOBALS['task_lock']['held'];
			$GLOBALS['task_lock']['held']     = false;
		}

		return true;
	});
	test_override('cacti_process_signalable', function ($pid) use ($running) {
		$GLOBALS['task_lock']['probed'][] = $pid;

		return $running;
	});
}

describe('an entry past its expiry', function () {
	it('is kept while its process runs at the command line sites', function (string $site) {
		[, $wait, , $result, $log] = task_lock_sites()[$site];
		task_lock_fixture(1);
		task_lock_expired_holder(true);

		expect(task_lock_call($site, 'success'))->toBe([$result, null])
			->and($GLOBALS['task_lock']['now'] - 1000.0)->toBe((float) $wait)
			->and($GLOBALS['task_lock']['work'])->toBe(0)
			->and($GLOBALS['task_lock']['swept'])->toBe([])
			->and($GLOBALS['task_lock']['probed'])->not->toBeEmpty()->each->toBe(4242)
			->and($GLOBALS['task_lock']['unregistered'])->toBe([]);

		if ($log !== null) {
			expect($GLOBALS['task_lock']['logs'])->toContain($log);
		}
	})->with(task_lock_local_sites());

	it('is retired once its process has exited at the command line sites', function (string $site) {
		[$task, $taskid] = task_lock_registry_sites()[$site];
		task_lock_fixture(1);
		task_lock_expired_holder(false);

		expect(task_lock_call($site, 'success')[1])->toBeNull()
			->and($GLOBALS['task_lock']['work'])->toBeGreaterThan(0)
			->and($GLOBALS['task_lock']['registered'])->toHaveCount(2)
			->and($GLOBALS['task_lock']['probed'])->toBe([4242])
			->and($GLOBALS['task_lock']['swept'])->toHaveCount(1)
			->and($GLOBALS['task_lock']['swept'][0][0])->toContain('pid = ?')->toContain('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()')
			->and($GLOBALS['task_lock']['swept'][0][1])->toBe(['syslog', $task, $taskid, 4242])
			->and($GLOBALS['task_lock']['unregistered'])->toBe([['syslog', $task, $taskid, getmypid()]]);
	})->with(task_lock_local_sites());

	it('is retired on age alone at the sites a web request reaches', function (string $site) {
		[$task, $taskid] = task_lock_registry_sites()[$site];
		task_lock_fixture(1);
		task_lock_expired_holder(true);

		expect(task_lock_call($site, 'success')[1])->toBeNull()
			->and($GLOBALS['task_lock']['work'])->toBeGreaterThan(0)
			->and($GLOBALS['task_lock']['registered'])->toHaveCount(2)
			->and($GLOBALS['task_lock']['probed'])->toBe([])
			->and($GLOBALS['task_lock']['swept'])->toHaveCount(1)
			->and($GLOBALS['task_lock']['swept'][0][1])->toBe(['syslog', $task, $taskid]);
	})->with(['rule snapshot', 'dashboard seed']);
});
