<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression coverage for issue #509.
 */

it('resets rows and page values that would divide by zero or build a negative LIMIT', function () {
	syslog_load_plugin_source('includes/functions.php');

	$cases = [
		[['rows' => '0', 'page' => '1'], '-1', '1'],
		[['rows' => '-5', 'page' => '0'], '-1', '1'],
		[['rows' => '-2', 'page' => '-3'], '-2', '1'],
		[['rows' => '-1', 'page' => '2'], '-1', '2'],
		[['rows' => '50', 'page' => '4'], '50', '4'],
	];

	foreach ($cases as [$request, $rows, $page]) {
		$GLOBALS['request'] = $request;

		syslog_clamp_paging();

		expect((string) $GLOBALS['request']['rows'])->toBe($rows);
		expect((string) $GLOBALS['request']['page'])->toBe($page);
	}
});

it('clamps paging on every page that validates rows and page', function () {
	foreach (['syslog.php', 'syslog_alerts.php', 'syslog_reports.php', 'syslog_removal.php', 'syslog_saved_searches.php',
		'syslog_dashboards.php', 'syslog_device_rules.php', 'syslog_recommendations.php'] as $file) {
		$source = plugin_test_read_source($file);

		expect(preg_match_all('/validate_store_request_vars\([^;]+;\s*syslog_clamp_paging\(\);/', $source))
			->toBeGreaterThanOrEqual(1, $file);
	}
});

it('does not save the retired facility, priority and program dropdowns as user defaults', function () {
	$source = plugin_test_read_source('syslog.php');

	preg_match('/function save_settings\(\).*?\];/s', $source, $match);

	expect($match[0] ?? '')->toContain("'rows',")
		->not->toContain("'efacility'")
		->not->toContain("'epriority'")
		->not->toContain("'eprogram'")
		->not->toContain("'priority'");

	// The stored defaults entry folds into the search are reset instead.
	expect(preg_match("/function save_settings\(\).*?foreach \(\['efacility', 'epriority', 'eprogram'\] as \\\$retired\) \{\s*set_user_setting\('syslog_' \. \\\$retired, '-1'\);/s", $source))->toBe(1);
});

it('binds autocomplete hover handlers without an argument-less each()', function () {
	expect(plugin_test_read_source('js/functions.js'))->not->toContain('.each().on(');
});

it('upgrades syslog_incoming without a zero-date default', function () {
	expect(plugin_test_read_source('setup.php'))->not->toContain("default '0000-00-00'");
});

it('runs batch transfer only when enabled, connected and holding the processing lock', function () {
	$source = plugin_test_read_source('syslog_batch_transfer.php');

	expect($source)->toContain("if (!api_plugin_is_enabled('syslog'))");
	expect($source)->toContain('if (!syslog_connect())');
	expect($source)->not->toContain('chdir(');
	expect($source)->toContain("syslog_master_claim((int) \$config['poller_id'], 3600)");
	expect(strpos($source, 'syslog_master_claim('))
		->toBeLessThan(strpos($source, "syslog_manage_items('syslog', 'syslog_removed')"));
	expect($source)->toContain("syslog_master_release((int) \$config['poller_id'])");
	expect(strpos($source, "\$GLOBALS['syslog_master_registered'] = true;"))
		->toBeGreaterThan(strpos($source, 'syslog_master_claim('))
		->toBeLessThan(strpos($source, 'syslog_ensure_table_structures()'));
});

it('releases a borrowed repair lock at shutdown, scoped to its own pid', function () {
	expect(plugin_test_read_source('includes/schema.php'))
		->toContain("register_shutdown_function('unregister_process', 'syslog', 'master', (int) \$config['poller_id'], getmypid());");
});

/** A script file that only sleeps, so a test can run a PHP process whose identity the claim checks. */
function issue509_sleeper(): string {
	$dir = sys_get_temp_dir() . '/syslog-holder-' . bin2hex(random_bytes(4));

	mkdir($dir);
	file_put_contents($dir . '/syslog_process.php', "<?php sleep(10);\n");
	register_shutdown_function(static function () use ($dir) {
		@unlink($dir . '/syslog_process.php');
		@rmdir($dir);
	});

	return $dir . '/syslog_process.php';
}

it('finds the script a PHP command line runs, and none for inline code or unknown options', function () {
	syslog_load_plugin_source('includes/functions.php');

	$cases = [
		[['-q', '-d', 'x=1', '-dmemory_limit=1G', '-c', '/etc/php.ini', '-n', 'a.php', 'x.php'], 'a.php'],
		[['-zext.so', '-e', '-H', '-C', 'd.php'], 'd.php'],
		[['-f', 'b.php', 'x.php'], 'b.php'],
		[['-fc.php'], 'c.php'],
		[['-f'], null],
		[['-r', 'sleep(60);', 'a.php'], null],
		[['-a'], null],
		[['--', 'a.php'], null],
		[[''], null],
		[[], null],
	];

	foreach ($cases as [$args, $script]) {
		expect(syslog_php_cli_script($args))->toBe($script, implode(' ', $args));
	}
});

it('recognises the PHP and web server processes that can borrow the registration, and the script a holder runs', function () {
	if (!function_exists('posix_kill') || !is_dir('/proc/self')) {
		$this->markTestSkipped('Needs posix and /proc.');
	}

	syslog_load_plugin_source('includes/functions.php');

	$sleeper  = issue509_sleeper();
	$copy     = issue509_sleeper();
	$run      = proc_open([PHP_BINARY, '-d', 'display_errors=0', $sleeper], [], $pipes);
	$relative = proc_open([PHP_BINARY, '-f', 'syslog_process.php'], [], $pipes, dirname($sleeper));
	$inline   = proc_open([PHP_BINARY, '-r', 'sleep(10);', $sleeper], [], $pipes);
	$other    = proc_open(['sleep', '10'], [], $pipes);
	$tail     = proc_open(['tail', '-f', $sleeper], [], $pipes);
	usleep(200000);
	$script = $_SERVER['SCRIPT_FILENAME'] ?? null;

	try {
		[$run_pid, $relative_pid, $inline_pid, $other_pid, $tail_pid] = array_map(static fn ($p) => proc_get_status($p)['pid'], [$run, $relative, $inline, $other, $tail]);

		expect(syslog_master_holder_is_peer($run_pid))->toBeTrue()
			->and(syslog_master_holder_is_peer($inline_pid))->toBeTrue()
			->and(syslog_master_holder_is_peer($other_pid))->toBeFalse()
			->and(syslog_master_holder_is_peer($tail_pid))->toBeFalse()
			->and(syslog_master_holder_is_peer(2147483646))->toBeTrue();

		$_SERVER['SCRIPT_FILENAME'] = $sleeper;
		expect(syslog_master_holder_same_script($run_pid))->toBeTrue()
			->and(syslog_master_holder_same_script($relative_pid))->toBeTrue()
			->and(syslog_master_holder_same_script($inline_pid))->toBeFalse()
			->and(syslog_master_holder_same_script($tail_pid))->toBeFalse()
			->and(syslog_master_holder_same_script($other_pid))->toBeFalse()
			->and(syslog_master_holder_same_script(2147483646))->toBeFalse();

		// Another installation's script of the same name is a different holder.
		$_SERVER['SCRIPT_FILENAME'] = $copy;
		expect(syslog_master_holder_same_script($run_pid))->toBeFalse();

		$_SERVER['SCRIPT_FILENAME'] = '';
		expect(syslog_master_holder_same_script($run_pid))->toBeFalse();
	} finally {
		$_SERVER['SCRIPT_FILENAME'] = $script;
		array_map('proc_terminate', [$run, $relative, $inline, $other, $tail]);
	}
});

it('claims the master registration through one atomic call at every entry point and releases only its own row', function () {
	foreach (['syslog_process.php', 'syslog_batch_transfer.php', 'cli/upgrade_partitioning.php', 'cli/syslog_schema.php', 'includes/schema.php'] as $file) {
		$source = plugin_test_read_source($file);

		expect($source)->toMatch("/!syslog_master_claim\(\(int\) \\\$config\['poller_id'\], \d+\)/", $file)
			->and($source)->not->toContain("register_process_start('syslog', 'master'", $file)
			->and($source)->not->toMatch("/unregister_process\('syslog', 'master', (\(int\) )?\\\$config\['poller_id'\]\)/", $file);
	}
});

it('admits one claimant through the registry insert and retires only a gone holder\'s exact row', function () {
	syslog_load_plugin_source('includes/functions.php');

	$state = (object) ['inserts' => 0, 'wins' => [], 'deletes' => []];

	test_override('cacti_process_registry_ensure_table', static fn () => true);
	test_override('register_process', static function ($type, $name, $id, $pid, $timeout) use ($state) {
		return array_shift($state->wins) ?? false;
	});
	test_override('db_execute_prepared', static function ($sql, $params) use ($state) {
		$state->deletes[] = $params;

		return true;
	});

	$holder = static fn (int $pid, int $expired = 0) => test_override('db_fetch_row_prepared',
		static fn () => ['pid' => $pid, 'started' => '2026-12-08 07:00:00', 'timeout' => 1200, 'expired' => $expired]);

	$state->wins = [true];
	expect(syslog_master_claim(1, 1200))->toBeTrue()
		->and($state->deletes)->toBe([]);

	// A holder whose process is gone: its row alone is retired, then the insert decides.
	$holder(2147483646);
	$state->wins = [false, true];
	expect(syslog_master_claim(1, 1200))->toBeTrue()
		->and($state->deletes)->toBe([['syslog', 'master', 1, 2147483646, '2026-12-08 07:00:00']]);

	// With the core's row id, only that row can be retired, and the gone holder's connection is ended.
	$ended          = [];
	$state->deletes = [];
	$state->wins    = [false, true];
	test_override('cacti_process_kill_db_connection', static function ($row) use (&$ended) {
		$ended[] = $row['id'] ?? null;
	});
	test_override('db_fetch_row_prepared', static fn () => ['id' => 7, 'pid' => 2147483646, 'started' => '2026-12-08 07:00:00', 'timeout' => 1200, 'expired' => 0]);
	expect(syslog_master_claim(1, 1200))->toBeTrue()
		->and($state->deletes)->toBe([['syslog', 'master', 1, 2147483646, '2026-12-08 07:00:00', 7]])
		->and($ended)->toBe([7]);
	$holder(2147483646);

	// Another claimant retired the same row and won the insert first.
	$state->deletes = [];
	$state->wins    = [false, false];
	expect(syslog_master_claim(1, 1200))->toBeFalse()
		->and($state->deletes)->toHaveCount(2);

	// A row naming this process means it already holds the claim.
	$state->deletes = [];
	$holder(getmypid());
	$state->wins = [false];
	expect(syslog_master_claim(1, 1200))->toBeFalse()
		->and($state->deletes)->toBe([]);

	// The holder released between the failed insert and the read.
	test_override('db_fetch_row_prepared', static fn () => []);
	$state->wins = [false, true];
	expect(syslog_master_claim(1, 1200))->toBeTrue()
		->and($state->deletes)->toBe([]);

	$released = [];
	test_override('unregister_process', static function (...$args) use (&$released) {
		$released[] = $args;
	});
	syslog_master_release(1);
	expect($released)->toBe([['syslog', 'master', 1, getmypid()]]);
});

it('keeps a live holder, retires a reused pid, and only signals an expired run of the same script', function () {
	if (!function_exists('posix_kill') || !is_dir('/proc/self')) {
		$this->markTestSkipped('Needs posix and /proc.');
	}

	syslog_load_plugin_source('includes/functions.php');

	$abs     = issue509_sleeper();
	$process = proc_open([PHP_BINARY, $abs], [], $pipes);
	$other   = proc_open(['sleep', '10'], [], $pipes);
	usleep(200000);
	$pid         = proc_get_status($process)['pid'];
	$deletes     = 0;
	$connections = [];
	$script      = $_SERVER['SCRIPT_FILENAME'] ?? null;
	$row         = static fn (int $holder, int $expired) => test_override('db_fetch_row_prepared',
		static fn () => ['pid' => $holder, 'started' => '2026-12-08 07:00:00', 'timeout' => 1200, 'expired' => $expired, 'overdue' => $expired ? 60 : -60]);

	test_override('cacti_process_registry_ensure_table', static fn () => true);
	test_override('register_process', static fn () => false);
	test_override('db_execute_prepared', static function () use (&$deletes) {
		$deletes++;

		return true;
	});
	test_override('cacti_process_kill_db_connection', static function ($holder) use (&$connections) {
		$connections[] = (int) $holder['pid'];
	});

	try {
		$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 2) . '/syslog_process.php';

		// Within its timeout any live holder is kept, even an unrelated program.
		foreach ([$pid, proc_get_status($other)['pid']] as $holder) {
			$row($holder, 0);
			expect(syslog_master_claim(1, 1200))->toBeFalse();
		}

		// Past its timeout another PHP entry point is kept and never signalled.
		$row($pid, 1);
		expect(syslog_master_claim(1, 1200))->toBeFalse()
			->and($deletes)->toBe(0)
			->and(proc_get_status($process)['running'])->toBeTrue();

		// Past its timeout an unrelated program that reused the pid is retired.
		$row(proc_get_status($other)['pid'], 1);
		syslog_master_claim(1, 1200);
		expect($deletes)->toBe(2)
			->and(proc_get_status($other)['running'])->toBeTrue();

		// Past its timeout the same script is signalled but keeps its row.
		$deletes                    = 0;
		$_SERVER['SCRIPT_FILENAME'] = $abs;
		$row($pid, 1);
		expect(syslog_master_claim(1, 1200))->toBeFalse();

		for ($wait = 0; $wait < 50 && proc_get_status($process)['running']; $wait++) {
			usleep(20000);
		}

		expect(proc_get_status($process)['running'])->toBeFalse()
			->and($connections)->toBe([$pid])
			->and($deletes)->toBe(0);
	} finally {
		$_SERVER['SCRIPT_FILENAME'] = $script;
		proc_terminate($process);
		proc_terminate($other);
	}
});

it('never probes or signals a holder another host registered, and keeps it until it expires', function () {
	if (!function_exists('posix_kill') || !is_dir('/proc/self')) {
		$this->markTestSkipped('Needs posix and /proc.');
	}

	syslog_load_plugin_source('includes/functions.php');

	$abs     = issue509_sleeper();
	$process = proc_open([PHP_BINARY, $abs], [], $pipes);
	usleep(200000);
	$script  = $_SERVER['SCRIPT_FILENAME'] ?? null;
	$deletes = 0;
	$killed  = [];
	$row     = static fn (int $holder, int $expired) => test_override('db_fetch_row_prepared',
		static fn () => ['pid' => $holder, 'hostname' => 'other-host', 'started' => '2026-12-08 07:00:00', 'timeout' => 1200, 'expired' => $expired]);

	test_override('cacti_process_registry_row_is_local', static fn ($r) => ($r['hostname'] ?? '') !== 'other-host');
	test_override('cacti_process_registry_ensure_table', static fn () => true);
	test_override('register_process', static fn () => false);
	test_override('db_execute_prepared', static function () use (&$deletes) {
		$deletes++;

		return true;
	});
	test_override('cacti_process_kill_db_connection', static function ($holder) use (&$killed) {
		$killed[] = (int) $holder['pid'];
	});

	try {
		// No such pid here, but the remote holder's unexpired row is kept.
		$row(2147483646, 0);
		expect(syslog_master_claim(1, 1200))->toBeFalse()
			->and($deletes)->toBe(0);

		// Expired: retired on age alone, even when the pid here runs our script.
		$_SERVER['SCRIPT_FILENAME'] = $abs;
		$row(proc_get_status($process)['pid'], 1);
		syslog_master_claim(1, 1200);
		expect($deletes)->toBe(2)
			->and($killed)->toBe([])
			->and(proc_get_status($process)['running'])->toBeTrue();

		// A remote row that happens to carry this process's pid is another host's holder.
		$deletes = 0;
		$row(getmypid(), 0);
		expect(syslog_master_claim(1, 1200))->toBeFalse()
			->and($deletes)->toBe(0);
		$row(getmypid(), 1);
		syslog_master_claim(1, 1200);
		expect($deletes)->toBe(2);
	} finally {
		$_SERVER['SCRIPT_FILENAME'] = $script;
		proc_terminate($process);
	}
});

it('logs an expired, live holder it cannot identify once per run, and keeps it unsignalled', function () {
	if (!function_exists('posix_kill')) {
		$this->markTestSkipped('Needs posix.');
	}

	syslog_load_plugin_source('includes/functions.php');

	$process = proc_open([PHP_BINARY, issue509_sleeper()], [], $pipes);
	usleep(200000);
	$pid     = proc_get_status($process)['pid'];
	$script  = $_SERVER['SCRIPT_FILENAME'] ?? null;
	$deletes = 0;
	$logged  = [];

	test_override('cacti_process_registry_ensure_table', static fn () => true);
	test_override('register_process', static fn () => false);
	test_override('db_fetch_row_prepared', static fn () => ['pid' => $pid, 'started' => '2026-12-08 07:00:00', 'timeout' => 1200, 'expired' => 1, 'overdue' => 1300]);
	test_override('db_execute_prepared', static function () use (&$deletes) {
		$deletes++;

		return true;
	});
	test_override('cacti_log', static function ($message) use (&$logged) {
		$logged[] = $message;
	});

	try {
		// The holder runs another script, or one /proc cannot show.
		$_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__, 2) . '/syslog_process.php';

		expect(syslog_master_claim(1, 1200))->toBeFalse()
			->and(syslog_master_claim(1, 1200))->toBeFalse()
			->and($deletes)->toBe(0)
			->and(proc_get_status($process)['running'])->toBeTrue()
			->and($logged)->toBe([sprintf('ERROR: Syslog master process %d is 1300 seconds past its 1200 second timeout and still running, but it cannot be confirmed to run this script, so it is not ended and Syslog processing waits for it. If it is hung, end process %d (as root if another user started it); the next run then takes over.', $pid, $pid)]);
	} finally {
		$_SERVER['SCRIPT_FILENAME'] = $script;
		proc_terminate($process);
	}
});

/**
 * Claim the registration in a child process from an expired holder that runs
 * the child's own script, and return what the child printed and logged.
 *
 * @param bool $hide_proc Run the claimant with open_basedir excluding /proc, so
 *                        it cannot read the holder's entry, as on a host
 *                        without /proc or when the holder belongs to another user.
 *
 * @return array{0: string, 1: bool} The child's output, and whether the holder still runs.
 */
function issue517_claim_from_same_script(bool $hide_proc): array {
	$functions = dirname(__DIR__, 2) . '/includes/functions.php';
	$dir       = sys_get_temp_dir() . '/syslog-517-' . bin2hex(random_bytes(4));
	$child     = $dir . '/syslog_process.php';

	mkdir($dir);
	file_put_contents($child, '<?php
		if ($argv[1] === "hold") { sleep(10); exit(0); }
		$GLOBALS["config"] = ["base_path" => ' . var_export($dir, true) . '];
		function cacti_process_registry_ensure_table() { return true; }
		function register_process(...$args) { return false; }
		function db_fetch_row_prepared($sql, $params) { return ["pid" => (int) $GLOBALS["argv"][1], "started" => "2026-12-08 07:00:00", "timeout" => 1200, "expired" => 1, "overdue" => 2400]; }
		function db_execute_prepared($sql, $params) { print "DELETE\n"; return true; }
		function cacti_log($message) { print "LOG " . $message . "\n"; }
		function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
		require ' . var_export($functions, true) . ';
		var_export([syslog_master_claim(1, 1200), syslog_master_claim(1, 1200)]);
	');

	$holder = proc_open([PHP_BINARY, $child, 'hold'], [], $pipes);
	usleep(200000);
	$pid  = proc_get_status($holder)['pid'];
	$args = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0'];

	if ($hide_proc) {
		$args = [...$args, '-d', 'open_basedir=' . implode(PATH_SEPARATOR, [dirname(__DIR__, 2), $dir])];
	}

	try {
		exec(implode(' ', array_map('escapeshellarg', [...$args, $child, (string) $pid])), $output);

		// Give a signalled holder time to exit.
		for ($wait = 0; !$hide_proc && $wait < 50 && proc_get_status($holder)['running']; $wait++) {
			usleep(20000);
		}

		return [implode("\n", $output), proc_get_status($holder)['running']];
	} finally {
		proc_terminate($holder);
		@unlink($child);
		@rmdir($dir);
	}
}

it('keeps and reports an expired run of the same script when its /proc entry cannot be read', function () {
	if (!function_exists('posix_kill')) {
		$this->markTestSkipped('Needs posix.');
	}

	[$output, $running] = issue517_claim_from_same_script(true);

	expect($running)->toBeTrue()
		->and($output)->not->toContain('DELETE')
		->and($output)->not->toContain('is being ended')
		->and(substr_count($output, 'LOG ERROR: Syslog master process '))->toBe(1)
		->and($output)->toContain(' is 2400 seconds past its 1200 second timeout and still running, but it cannot be confirmed to run this script')
		->and($output)->toEndWith("array (\n  0 => false,\n  1 => false,\n)");

	// Where /proc can be read, the same holder is identified and ended instead.
	if (is_dir('/proc/self')) {
		[$output, $running] = issue517_claim_from_same_script(false);

		expect($running)->toBeFalse()
			->and($output)->toContain('exceeded its 1200 second timeout and is being ended');
	}
});

it('serializes the check and the registration under a named lock when Cacti has no unique registry key', function () {
	syslog_load_plugin_source('includes/functions.php');

	$sql        = [];
	$lock       = '0';
	$registered = [];

	test_override('cacti_process_registry_ensure_table', static fn () => false);
	test_override('db_fetch_cell_prepared', static function ($query) use (&$sql, &$lock, &$registered) {
		$sql[] = $query;

		if (strpos($query, 'COUNT(*)') !== false) {
			return count($registered) > 0 ? '1' : '0';
		}

		return strpos($query, 'GET_LOCK') !== false ? $lock : '';
	});
	test_override('register_process', static function (...$args) use (&$registered) {
		$registered[] = $args;

		return null;
	});
	test_override('db_fetch_row_prepared', static fn () => []);

	expect(syslog_master_claim(1, 1200))->toBeFalse()
		->and($registered)->toBe([]);

	$sql  = [];
	$lock = '1';
	expect(syslog_master_claim(1, 1200))->toBeTrue()
		->and($registered)->toBe([['syslog', 'master', 1, getmypid(), 1200]])
		->and($sql[0])->toContain('GET_LOCK')
		->and(end($sql))->toContain('RELEASE_LOCK');

	// An insert that left no row of this process's is not reported as a claim.
	test_override('register_process', static fn () => null);
	$registered = [];
	expect(syslog_master_claim(1, 1200))->toBeFalse();

	// A live holder's row is kept and nothing is inserted beside it.
	$registered = [];
	test_override('db_fetch_row_prepared', static fn () => ['pid' => posix_getppid(), 'started' => '2026-12-08 07:00:00', 'timeout' => 1200, 'expired' => 0]);
	expect(syslog_master_claim(1, 1200))->toBeFalse()
		->and($registered)->toBe([]);
});

it('moves removal-rule matches in 10,000-seq transactions and counts only committed chunks', function () {
	syslog_load_plugin_source('includes/functions.php');

	$run = static function (string $fail_on = '') {
		$state = (object) ['sql' => [], 'last_in' => 0, 'chunk' => 0];

		test_override('syslog_db_fetch_assoc', static function ($sql) {
			return strpos($sql, '`syslog_remove`') !== false
				? [['name' => 'Move noise', 'type' => 'messageb', 'method' => 'move', 'message' => 'noise']] : [];
		});

		test_override('syslog_db_fetch_assoc_prepared', static function ($sql) {
			// The last real seq exceeds PHP_INT_MAX; 'x1' is not a seq at all.
			return strpos(ltrim($sql), 'SELECT seq') === 0
				? array_map(static fn ($seq) => ['seq' => (string) $seq], [...range(1, 10000), '18446744073709551615', 'x1'])
				: [];
		});

		test_override('syslog_db_execute', static function ($sql) use ($state, $fail_on) {
			$state->sql[] = $sql;

			if (strpos($sql, 'START TRANSACTION') === 0) {
				$state->chunk++;
			}

			if (strpos($sql, 'INSERT INTO') !== false && preg_match('/seq IN \(([^)]*)\)/', $sql, $match)) {
				$state->last_in = count(explode(',', $match[1]));
			}

			// Fail the named statement only in the second chunk.
			return !($state->chunk === 2 && $fail_on !== '' && strpos(ltrim($sql), $fail_on) === 0);
		});

		test_override('db_affected_rows', static fn () => $state->last_in);

		return [syslog_manage_items('syslog', 'syslog_removed'), $state->sql];
	};

	[$result, $sql] = $run();
	$inserts = array_values(array_filter($sql, static fn ($s) => strpos($s, 'INSERT INTO') !== false));

	expect($result['xferred'])->toBe(10001)
		->and($inserts)->toHaveCount(2)
		->and($inserts[1])->toContain('WHERE seq IN (18446744073709551615))')
		->and(implode("\n", $sql))->not->toContain('x1')
		->and(count(array_filter($sql, static fn ($s) => $s === 'COMMIT')))->toBe(2);

	foreach (['START TRANSACTION', 'INSERT INTO', 'DELETE FROM', 'COMMIT'] as $fail_on) {
		[$result, $sql] = $run($fail_on);

		expect($result['xferred'])->toBe(10000, "first chunk stays counted when $fail_on fails")
			->and(count(array_filter($sql, static fn ($s) => $s === 'COMMIT')))->toBe($fail_on === 'COMMIT' ? 2 : 1);

		if ($fail_on !== 'START TRANSACTION') {
			expect(end($sql))->toBe('ROLLBACK');
		}
	}
});

it('moves removal-rule matches in bounded seq chunks', function () {
	$source = plugin_test_read_source('includes/functions.php');

	expect(preg_match('/function syslog_manage_items\(.*?array_chunk\(\$seqs, 10000\)/s', $source))->toBe(1);
});
