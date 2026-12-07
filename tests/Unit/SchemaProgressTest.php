<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cli/syslog_schema.php reports each schema step on the terminal, so a long
 * ALTER on a large table does not look like a hung script.
 */

function schema_progress_output(string $body): string {
	$progress = dirname(__DIR__, 2) . '/includes/progress.php';
	$script   = tempnam(sys_get_temp_dir(), 'syslog-progress-');

	file_put_contents($script, '<?php
		$GLOBALS["syslogdb_default"] = "cacti";
		function syslog_db_fetch_cell_prepared($sql, $params = [], $col = "", $log = true) {
			print "LOOKUP " . $params[1] . "\n";
			return $params[1] === "syslog" ? 2500000 : 12;
		}
		require ' . var_export($progress, true) . ';
		' . $body);

	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output);

		return implode("\n", $output);
	} finally {
		unlink($script);
	}
}

it('prints nothing unless a CLI turns progress on', function () {
	$output = schema_progress_output('
		var_dump(syslog_schema_progress_sql("ALTER TABLE `cacti`.`syslog` ADD INDEX x (x)", fn() => true));
		var_dump(syslog_schema_progress_step("Creating table: syslog_logs", fn() => true));
	');

	expect($output)->toBe("bool(true)\nbool(true)");
});

it('reports a schema statement with its elapsed time and warns about a large table', function () {
	$output = schema_progress_output('
		syslog_schema_progress_enable();
		syslog_schema_progress_sql("ALTER TABLE `cacti`.`syslog`\n\tADD INDEX x (x)", fn() => true);
	');

	expect($output)->toContain('LOOKUP syslog')
		->toContain('Table syslog holds about 2,500,000 rows; this step can take a long time.')
		->toContain('SHOW FULL PROCESSLIST')
		->toMatch('/\[\d\d:\d\d:\d\d\] Running: ALTER TABLE `cacti`\.`syslog` ADD INDEX x \(x\) \.\.\.\n.*\n.*Table syslog holds about/')
		->toMatch('/\[\d\d:\d\d:\d\d\]   done in \d+\.\ds/');
});

it('does not warn for a small table and marks a failed statement', function () {
	$output = schema_progress_output('
		syslog_schema_progress_enable();
		syslog_schema_progress_sql("ALTER TABLE syslog_alert MODIFY column message TEXT NOT NULL", fn() => false);
	');

	expect($output)->toContain('LOOKUP syslog_alert')
		->not->toContain('can take a long time')
		->toContain('Running: ALTER TABLE syslog_alert MODIFY column message TEXT NOT NULL ...')
		->toMatch('/  FAILED after \d+\.\ds/');
});

it('runs data statements silently', function () {
	$output = schema_progress_output('
		syslog_schema_progress_enable();
		syslog_schema_progress_sql("UPDATE syslog_alert SET hash = ?", fn() => true);
		syslog_schema_progress_sql("  SELECT 1", fn() => true);
	');

	expect($output)->toBe('');
});

it('formats long elapsed times in minutes and seconds', function () {
	$output = schema_progress_output('
		print syslog_schema_progress_elapsed(4.24) . "|" . syslog_schema_progress_elapsed(754.6);
	');

	expect($output)->toBe('4.2s|12m 35s');
});

it('reports each CLI upgrade step', function () {
	$cli = plugin_test_read_source('cli/syslog_schema.php');

	expect($cli)->toContain("require_once(dirname(__DIR__) . '/includes/progress.php');")
		->toContain('syslog_schema_progress_enable();')
		->toContain('Step 1 of 3: Creating missing tables and updating table structures.')
		->toContain('Step 2 of 3: Running schema migrations and permission updates.')
		->toContain('Step 3 of 3: Checking that all required tables exist.');
	expect(plugin_test_read_source('includes/database.php'))
		->toContain('return syslog_schema_progress_sql((string) $sql, static fn(): bool => (bool) db_execute($sql, $log, $syslog_cnn));');
	expect(plugin_test_read_source('includes/schema.php'))
		->toContain("syslog_schema_progress_step((\$exists ? 'Updating table structure: ' : 'Creating table: ') . \$table,");
});
