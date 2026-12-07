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
	expect($source)->toContain("register_process_start('syslog', 'master'");
	expect(strpos($source, "register_process_start('syslog', 'master'"))
		->toBeLessThan(strpos($source, "syslog_manage_items('syslog', 'syslog_removed')"));
	expect($source)->toContain("unregister_process('syslog', 'master'");
	expect(strpos($source, "\$GLOBALS['syslog_master_registered'] = true;"))
		->toBeGreaterThan(strpos($source, "register_process_start('syslog', 'master'"))
		->toBeLessThan(strpos($source, 'syslog_ensure_table_structures()'));
});

it('releases a borrowed repair lock at shutdown, scoped to its own pid', function () {
	expect(plugin_test_read_source('includes/schema.php'))
		->toContain("register_shutdown_function('unregister_process', 'syslog', 'master', (int) \$config['poller_id'], getmypid());");
});

it('treats a live Syslog script as the master holder even when it is a different entry point', function () {
	if (!function_exists('posix_kill') || !is_dir('/proc/self')) {
		$this->markTestSkipped('Needs posix and /proc.');
	}

	syslog_load_plugin_source('includes/functions.php');

	$holder = static function (string $arg) {
		$process = proc_open([PHP_BINARY, '-r', 'sleep(10);', $arg], [], $pipes);
		usleep(200000);

		return $process;
	};

	$check = static function ($process): bool {
		$pid = proc_get_status($process)['pid'];

		test_override('db_fetch_cell_prepared', static fn () => $pid);

		return syslog_master_peer_running(1);
	};

	$syslog = $holder('syslog_batch_transfer.php');
	$other  = $holder('unrelated.php');

	try {
		expect($check($syslog))->toBeTrue();
		expect($check($other))->toBeFalse();
	} finally {
		proc_terminate($syslog);
		proc_terminate($other);
	}

	test_override('db_fetch_cell_prepared', static fn () => '');
	expect(syslog_master_peer_running(1))->toBeFalse();

	test_override('db_fetch_cell_prepared', static fn () => getmypid());
	expect(syslog_master_peer_running(1))->toBeFalse();
});

it('checks for a live Syslog master holder before every master registration', function () {
	foreach (['syslog_process.php', 'syslog_batch_transfer.php', 'cli/upgrade_partitioning.php', 'includes/schema.php'] as $file) {
		expect(plugin_test_read_source($file))
			->toMatch("/syslog_master_peer_running\(\(int\) \\\$config\['poller_id'\]\) \|\| !register_process_start\('syslog', 'master'/");
	}
});

it('moves removal-rule matches in 10,000-seq transactions and counts only committed chunks', function () {
	syslog_load_plugin_source('includes/functions.php');

	$run = static function (string $fail_on = '') {
		$state = (object) ['sql' => [], 'last_in' => 0, 'chunk' => 0];

		test_override('syslog_db_fetch_assoc', static function ($sql) {
			if (strpos($sql, '`syslog_remove`') !== false) {
				return [['name' => 'Move noise', 'type' => 'messageb', 'method' => 'move', 'message' => 'noise']];
			}

			return strpos(ltrim($sql), 'SELECT seq') === 0 ? array_map(static fn ($seq) => ['seq' => (string) $seq], range(1, 10001)) : [];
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
		->and($inserts[1])->toContain('WHERE seq IN (10001))')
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

	expect(preg_match('/function syslog_manage_items\(.*?array_chunk\(array_column\(\$move_records, \'seq\'\), 10000\)/s', $source))->toBe(1);
});
