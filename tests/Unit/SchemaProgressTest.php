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

/**
 * Run plugin code in a child PHP process and return what it printed.
 *
 * The child records its line coverage into a Clover fragment beside the main
 * report, which tests/bin/patch-coverage.php merges, so includes/progress.php
 * and includes/database.php count as covered. With $through_database the real
 * includes/database.php is loaded over stubbed Cacti core db_* calls;
 * otherwise includes/progress.php is loaded with a stubbed row lookup.
 */
function schema_progress_output(string $body, bool $through_database = false): string {
	$root   = dirname(__DIR__, 2);
	$script = tempnam(sys_get_temp_dir(), 'syslog-progress-');

	if ($through_database) {
		$load = '
		function db_fetch_cell_prepared($sql, $params = [], $col = "", $log = true, $cnn = null) {
			print "LOOKUP " . $params[1] . "\n";
			return $params[1] === "syslog" ? 2500000 : 12;
		}
		function db_execute($sql, $log = true, $cnn = null) { print "EXECUTE " . $sql . "\n"; return true; }
		function db_execute_prepared($sql, $params = [], $log = true, $cnn = null) { print "PREPARED " . $sql . "\n"; return false; }
		function db_column_exists($table, $column, $log = true, $cnn = null) { print "EXISTS " . $column . "\n"; return $column === "present"; }
		function db_add_column($table, $column, $log = true, $cnn = null) { print "ADD " . $column["name"] . "\n"; return true; }
		require ' . var_export($root . '/includes/database.php', true) . ';';
	} else {
		$load = '
		function syslog_db_fetch_cell_prepared($sql, $params = [], $col = "", $log = true) {
			print "LOOKUP " . $params[1] . "\n";
			return $params[1] === "syslog" ? 2500000 : 12;
		}
		require ' . var_export($root . '/includes/progress.php', true) . ';';
	}

	file_put_contents($script, '<?php
		$coverage_dir = ' . var_export($root . '/coverage', true) . ';

		if (function_exists("xdebug_start_code_coverage")) {
			if (!is_dir($coverage_dir)) {
				mkdir($coverage_dir, 0777, true);
			}

			$fragment = $coverage_dir . "/clover-schema-progress-" . bin2hex(random_bytes(6)) . ".xml";
			xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE);

			register_shutdown_function(function () use ($fragment) {
				$xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<coverage generated=\"" . time() . "\">\n <project timestamp=\"" . time() . "\" name=\"Schema Progress Fragment\">\n";

				foreach (xdebug_get_code_coverage() as $file => $lines) {
					$xml .= "  <file name=\"" . htmlspecialchars($file) . "\">\n";

					foreach ($lines as $number => $data) {
						$xml .= "   <line num=\"" . (int) $number . "\" type=\"stmt\" count=\"" . (is_array($data) ? (int) ($data[0] ?? 0) : (int) $data) . "\"/>\n";
					}

					$xml .= "  </file>\n";
				}

				file_put_contents($fragment, $xml . " </project>\n</coverage>\n");
			});
		}

		$GLOBALS["syslogdb_default"] = "cacti";
		$GLOBALS["syslog_cnn"] = null;
		' . $load . '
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
		syslog_schema_progress("not shown");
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

it('reports a table create or update step with its outcome', function () {
	$output = schema_progress_output('
		syslog_schema_progress_enable();
		var_dump(syslog_schema_progress_step("Updating table structure: syslog_alert", fn() => true));
		var_dump(syslog_schema_progress_step("Creating table: syslog_logs", fn() => false));
	');

	expect($output)->toMatch('/\] Updating table structure: syslog_alert \.\.\.\n.*  done in \d+\.\ds\nbool\(true\)/')
		->toMatch('/\] Creating table: syslog_logs \.\.\.\n.*  FAILED after \d+\.\ds\nbool\(false\)/');
});

it('shortens a long statement and skips the size lookup without a table name', function () {
	$output = schema_progress_output('
		syslog_schema_progress_enable();
		syslog_schema_progress_sql("CREATE TABLE IF NOT EXISTS syslog_logs (" . str_repeat("a int, ", 30) . "z int)", fn() => true);
	');

	expect($output)->toContain('Running: CREATE TABLE IF NOT EXISTS syslog_logs (a int, ')
		->toContain(' [...] ...')
		->not->toContain('LOOKUP')
		->not->toContain('z int)');
});

it('flushes each line through an active output buffer', function () {
	$output = schema_progress_output('
		$seen = [];
		ob_start(function ($chunk) use (&$seen) { $seen[] = $chunk; return ""; });
		syslog_schema_progress_enable();
		syslog_schema_progress("first");
		$count = count($seen);
		ob_end_clean();
		print $count . "|" . implode("", $seen);
	');

	expect($output)->toMatch('/^1\|\[\d\d:\d\d:\d\d\] first$/');
});

it('reports schema statements run through the syslog database wrappers', function () {
	$output = schema_progress_output('
		var_dump(syslog_db_execute("ALTER TABLE `cacti`.`syslog` ADD INDEX x (x)"));
		syslog_schema_progress_enable();
		var_dump(syslog_db_execute("ALTER TABLE `cacti`.`syslog` ADD INDEX x (x)"));
		var_dump(syslog_db_execute_prepared("DROP TABLE IF EXISTS syslog_logs", []));
		var_dump(syslog_db_execute("UPDATE syslog_alert SET hash = 1"));
	', true);

	expect($output)->toStartWith("EXECUTE ALTER TABLE `cacti`.`syslog` ADD INDEX x (x)\nbool(true)\n")
		->toMatch('/\] Running: ALTER TABLE `cacti`\.`syslog` ADD INDEX x \(x\) \.\.\.\nLOOKUP syslog\n.*about 2,500,000 rows.*\nEXECUTE ALTER TABLE `cacti`\.`syslog` ADD INDEX x \(x\)\n.*  done in \d+\.\ds\nbool\(true\)/')
		->toMatch('/\] Running: DROP TABLE IF EXISTS syslog_logs \.\.\.\nPREPARED DROP TABLE IF EXISTS syslog_logs\n.*  FAILED after \d+\.\ds\nbool\(false\)/')
		->toEndWith("EXECUTE UPDATE syslog_alert SET hash = 1\nbool(true)");
});

it('reports a column added through the syslog database wrapper', function () {
	$output = schema_progress_output('
		var_dump(syslog_db_add_column("syslog", ["name" => "quiet"]));
		syslog_schema_progress_enable();
		var_dump(syslog_db_add_column("syslog", ["name" => "present"]));
		var_dump(syslog_db_add_column("syslog", ["name" => "digest"]));
	', true);

	// Silent while progress is off, and for a column that already exists.
	expect($output)->toStartWith("ADD quiet\nbool(true)\nEXISTS present\nADD present\nbool(true)\nEXISTS digest\n")
		->toMatch('/\] Running: ALTER TABLE `syslog` ADD COLUMN `digest` \.\.\.\nLOOKUP syslog\n.*about 2,500,000 rows.*\nADD digest\n.*  done in \d+\.\ds\nbool\(true\)$/');
});

it('labels each table create or structure check with the columns it covers', function () {
	$output = schema_progress_output('
		print syslog_schema_progress_table_label("syslog_logs", ["columns" => [["name" => "id"]]], false) . "\n";
		print syslog_schema_progress_table_label("syslog_alert", ["columns" => [["name" => "user"]]], true) . "\n";
		print syslog_schema_progress_table_label("syslog_alert", ["columns" => array_map(fn($n) => ["name" => "c$n"], range(1, 6))], true) . "\n";
		print syslog_schema_progress_table_label("syslog_status", [], true);
	');

	expect($output)->toBe("Creating table: syslog_logs\n"
		. "Checking table structure: syslog_alert (user)\n"
		. "Checking table structure: syslog_alert (c1, c2, c3, 3 more columns)\n"
		. 'Checking table structure: syslog_status');
});

it('warns before a structure check of a large table', function () {
	$output = schema_progress_output('
		syslog_schema_progress_enable();
		syslog_schema_progress_step("Checking table structure: syslog (digest)", fn() => true, "syslog");
	');

	expect($output)->toMatch('/\] Checking table structure: syslog \(digest\) \.\.\.\nLOOKUP syslog\n.*Table syslog holds about 2,500,000 rows/');
});

it('reports each CLI upgrade step', function () {
	$cli = plugin_test_read_source('cli/syslog_schema.php');

	expect($cli)->toContain("require_once(dirname(__DIR__) . '/includes/progress.php');")
		->toContain('syslog_schema_progress_enable();')
		->toContain('Step 1 of 3: Creating missing tables and updating table structures.')
		->toContain('Step 2 of 3: Running schema migrations and permission updates.')
		->toContain('Step 3 of 3: Checking that all required tables and indexes exist.');
	expect(plugin_test_read_source('includes/database.php'))
		->toContain('return syslog_schema_progress_sql((string) $sql, static fn(): bool => (bool) db_execute($sql, $log, $syslog_cnn));');
	expect(plugin_test_read_source('includes/schema.php'))
		->toContain('syslog_schema_progress_step(syslog_schema_progress_table_label((string) $table, (array) $data, $exists),');
});

it('stores a CLI upgrade result and reads back only the one for the target version', function () {
	$output = schema_progress_output('
		function set_config_option($name, $value) { $GLOBALS["settings"][$name] = $value; }
		function read_config_option($name, $force = false) { print "FORCE " . var_export($force, true) . "\n"; return $GLOBALS["settings"][$name] ?? ""; }
		print var_export(syslog_schema_upgrade_result("5.0", false), true) . "\n";
		syslog_schema_upgrade_result_record("failed", "5.0", "audit");
		$result = syslog_schema_upgrade_result("5.0", false);
		print $result["status"] . " " . $result["detail"] . " " . ($result["time"] > 0 ? "timed" : "untimed") . "\n";
		print var_export(syslog_schema_upgrade_result("5.1", false), true) . "\n";
		syslog_schema_upgrade_result_record("running", "5.0");
		print syslog_schema_upgrade_result("5.0", true)["status"] . "\n";
		$result = syslog_schema_upgrade_result("5.0", false);
		print $result["status"] . " " . $result["detail"] . "\n";
	');

	expect($output)->toBe("FORCE true\nNULL\nFORCE true\nfailed audit timed\nFORCE true\nNULL\nFORCE true\nrunning\nFORCE true\nfailed interrupted");
});