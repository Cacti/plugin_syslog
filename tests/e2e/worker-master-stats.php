<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

// Run from the root of a disposable, installed Cacti instance.
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

if (getenv('SYSLOG_WORKER_E2E') !== '1') {
	exit(2);
}

require getcwd() . '/include/cli_check.php';

// A failed test is a CLI failure. Cacti treats an uncaught plugin exception as
// a production fault and disables the plugin, which hides subsequent failures.
set_exception_handler(static function (Throwable $error) {
	fwrite(STDERR, $error->getMessage() . PHP_EOL);
	exit(1);
});

$worker = $config['base_path'] . '/plugins/syslog/syslog_process.php';
$poller = (int) $config['poller_id'];
$child  = random_int(10000, 1000000);
$key    = 'stats_syslog_child_' . $child;
$run    = bin2hex(random_bytes(16));
$master = 99999999;
$where  = "tasktype = 'syslog' AND taskname = 'master' AND taskid = ?";

if (db_fetch_cell_prepared("SELECT COUNT(*) FROM processes WHERE $where", [$poller]) ||
	db_fetch_cell_prepared('SELECT COUNT(*) FROM settings WHERE name = ?', [$key]) ||
	posix_kill($master, 0)) {
	throw new RuntimeException('Worker test requires an idle fixture and an unused statistics slot');
}

$run_worker = static function () use ($worker, $child, $run, $master) {
	$process = proc_open([PHP_BINARY, $worker, "--child=$child", "--run-id=$run",
		'--phase=references', '--seq-start=1', '--seq-end=1', "--master-pid=$master"],
		[0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, dirname($worker));

	if (!is_resource($process) || proc_close($process) !== 1) {
		throw new RuntimeException('A worker whose master exited must report failure');
	}
};

$read_stats = static function () use ($key) {
	return json_decode((string) db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$key]), true);
};

if (!db_execute_prepared("INSERT INTO processes (tasktype, taskname, taskid, pid)
	VALUES ('syslog', 'master', ?, ?)", [$poller, $master])) {
	throw new RuntimeException('Could not register the test master');
}

try {
	$run_worker();
	$expected = ['child' => $child, 'run_id' => $run, 'phase' => 'references', 'moved' => 0, 'success' => false, 'reason' => 'master'];
	if ($read_stats() !== $expected) {
		throw new RuntimeException('The worker did not record the failed run');
	}

	db_execute_prepared("UPDATE processes SET pid = ? WHERE $where AND pid = ?", [getmypid(), $poller, $master]);
	$replacement = ['run_id' => bin2hex(random_bytes(16)), 'child' => $child, 'success' => true, 'moved' => 1];
	set_config_option($key, json_encode($replacement, JSON_THROW_ON_ERROR));
	$run_worker();

	if ($read_stats() !== $replacement || db_fetch_cell_prepared("SELECT COUNT(*) FROM processes
		WHERE tasktype = 'syslog' AND taskname = 'child' AND taskid = ?", [$child])) {
		throw new RuntimeException('The orphan overwrote replacement statistics or stayed registered');
	}
	print "Orphan worker and replacement master statistics passed\n";
} finally {
	db_execute_prepared("DELETE FROM processes WHERE $where AND pid IN (?, ?)", [$poller, $master, getmypid()]);
	db_execute_prepared('DELETE FROM settings WHERE name = ?', [$key]);
}
