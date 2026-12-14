<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The install and upgrade advisor describes what each upgrade choice keeps.
 */

function upgrade_advisor_output(int $exists): string {
	$installer = dirname(__DIR__, 2) . '/includes/installer.php';
	$script    = tempnam(sys_get_temp_dir(), 'syslog-advisor-');

	file_put_contents($script, '<?php
		function __($text, ...$args) { array_pop($args); return $args ? vsprintf($text, $args) : $text; }
		function top_header() {}
		function bottom_footer() {}
		function syslog_config_arrays() { $GLOBALS["syslog_retentions"] = [30 => "30 days"]; }
		function syslog_connect() { return true; }
		function syslog_db_fetch_row($sql) { return ["Value" => "10.11.0-MariaDB"]; }
		function syslog_remote_collector_requires_innodb() { return false; }
		function read_config_option($name) { return ""; }
		function inject_form_variables($fields, $args) { return $fields; }
		function html_start_box($title, ...$args) { print "BOX " . $title . "\n"; }
		function html_end_box() {}
		function draw_edit_form($form) { foreach ($form["fields"] as $name => $field) { print "FIELD " . $name . ": " . ($field["description"] ?? "") . "\n"; } }
		require ' . var_export($installer, true) . ';
		syslog_install_advisor(' . $exists . ');
	');

	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output);

		return implode("\n", $output);
	} finally {
		unlink($script);
	}
}

it('tells an upgrade that truncate keeps the rules', function () {
	$output = upgrade_advisor_output(1);

	expect($output)->toContain('FIELD upgrade_type:')
		->toContain('A Truncate discards the stored syslog and removed messages only; alert, removal and report rules are always kept.')
		->toContain('all existing removal and alert rules will be maintained');
});

it('offers no upgrade choice for a new install', function () {
	$output = upgrade_advisor_output(0);

	expect($output)->not->toContain('FIELD upgrade_type:')
		->toContain('FIELD engine:');
});

/**
 * Run the re-enable upgrade gate in a child process over stubbed Cacti calls.
 *
 * @param array<string, mixed> $state rows: syslog table rows; pid: a registered
 *                                    upgrade's PID, 0 for none; confirm: whether the
 *                                    request confirms the upgrade; php: the PHP Binary
 *                                    Path setting; registers: whether a launched upgrade
 *                                    registers; recorded: whether the new version is stored;
 *                                    result: the stored CLI upgrade result, null for none;
 *                                    fails: a launched upgrade records this failure at once;
 *                                    log_dir: the Cacti log directory; creates_log: whether a
 *                                    launch creates the progress log, as the shell redirect does;
 *                                    posix: whether posix_kill() exists; proc: whether /proc can
 *                                    be read, hidden otherwise through open_basedir.
 */
function upgrade_gate_output(array $state): string {
	$installer = dirname(__DIR__, 2) . '/includes/installer.php';
	$script    = tempnam(sys_get_temp_dir(), 'syslog-advisor-');
	$state     = array_merge(['rows' => 0, 'removed_rows' => 0, 'pid' => 0, 'confirm' => false, 'php' => PHP_BINARY, 'registers' => true, 'recorded' => false, 'result' => null, 'fails' => '', 'log_dir' => dirname(upgrade_gate_log()), 'creates_log' => true, 'posix' => true, 'proc' => true], $state);
	$options   = $state['posix'] ? [] : ['-d', 'disable_functions=posix_kill'];

	if (!$state['proc']) {
		$options = [...$options, '-d', 'open_basedir=' . implode(PATH_SEPARATOR, [dirname(__DIR__, 2), sys_get_temp_dir(), dirname(PHP_BINARY)])];
	}

	if (file_exists(upgrade_gate_log())) {
		unlink(upgrade_gate_log());
	}

	file_put_contents($script, '<?php
		$GLOBALS["state"] = ' . var_export($state, true) . ';
		$GLOBALS["syslogdb_default"] = "cacti";
		define("MESSAGE_LEVEL_INFO", 1);
		define("MESSAGE_LEVEL_ERROR", 3);
		function __($text, ...$args) { array_pop($args); return $args ? vsprintf($text, $args) : $text; }
		function __esc($text, ...$args) { return htmlspecialchars($text, ENT_QUOTES); }
		function top_header() {}
		function bottom_footer() {}
		function html_escape($text) { return htmlspecialchars($text); }
		function html_start_box($title, ...$args) { print "BOX " . $title . "\n"; }
		function html_end_box() {}
		function form_hidden_box($name, $value, $default) { print "HIDDEN " . $name . "\n"; }
		function plugin_syslog_csp_nonce() { return ""; }
		function syslog_connect() { return true; }
		function syslog_db_fetch_cell_prepared($sql, $params = []) { return 1; }
		function syslog_db_fetch_cell($sql) { print "SQL " . $sql . "\n"; return min($GLOBALS["state"][str_contains($sql, "`syslog_removed`") ? "removed_rows" : "rows"], 10001); }
		function read_config_option($name, $force = false) {
			if ($name === "syslog_schema_upgrade_result") {
				return $GLOBALS["state"]["result"] === null ? "" : json_encode($GLOBALS["state"]["result"]);
			}
			return $name === "path_php_binary" ? $GLOBALS["state"]["php"] : "";
		}
		function cacti_log_file() { return $GLOBALS["state"]["log_dir"] . "/cacti.log"; }
		function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
		function cacti_escapeshellarg($value) { return escapeshellarg($value); }
		function cacti_log($text) { print "LOG " . $text . "\n"; }
		function db_table_exists($table) { return $table === "processes"; }
		function db_fetch_row_prepared($sql, $params) {
			return $GLOBALS["state"]["pid"] ? ["pid" => $GLOBALS["state"]["pid"], "age" => $GLOBALS["state"]["age"] ?? 5, "timeout" => 86400] : [];
		}
		function db_fetch_cell_prepared($sql, $params) { return $GLOBALS["state"]["recorded"] ? "5.0" : "4.9"; }
		function isset_request_var($name) { return $name === "syslog_upgrade_confirm" && $GLOBALS["state"]["confirm"]; }
		function raise_message($id, $text, $level) { print "MESSAGE " . $id . ": " . $text . "\n"; }
		function exec_background($file, $args, $redirect) {
			print "LAUNCH " . $file . " " . $args . " " . $redirect . "\n";
			if ($GLOBALS["state"]["creates_log"]) { touch($GLOBALS["state"]["log_dir"] . "/syslog_schema_upgrade.log"); }
			if ($GLOBALS["state"]["registers"]) { $GLOBALS["state"]["pid"] = getmypid(); $GLOBALS["state"]["age"] = 0; }
			if ($GLOBALS["state"]["fails"] !== "") { $GLOBALS["state"]["result"] = ["status" => "failed", "version" => "5.0", "detail" => $GLOBALS["state"]["fails"], "time" => time()]; }
		}
		require ' . var_export($installer, true) . ';
		var_export(syslog_upgrade_confirm("4.9", "5.0"));
	');

	try {
		exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, ...$options, $script])) . ' 2>&1', $output);

		return implode("\n", $output);
	} finally {
		unlink($script);
	}
}

/**
 * The progress log path the stubbed Cacti log directory gives, in a directory this test can write.
 *
 * @return string The progress log path.
 */
function upgrade_gate_log(): string {
	static $dir = null;

	if ($dir === null) {
		$dir = sys_get_temp_dir() . '/syslog-advisor-log-' . bin2hex(random_bytes(6));
		mkdir($dir, 0700);
		register_shutdown_function(static function () use ($dir) {
			if (file_exists($dir . '/syslog_schema_upgrade.log')) {
				unlink($dir . '/syslog_schema_upgrade.log');
			}

			rmdir($dir);
		});
	}

	return $dir . '/syslog_schema_upgrade.log';
}

function upgrade_gate_command(): string {
	$account = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
	$user    = is_array($account) ? $account['name'] : '';
	$command = PHP_BINARY . ' ' . dirname(__DIR__, 2) . '/cli/syslog_schema.php --upgrade';

	return ($user !== '' && $user !== 'root') ? 'sudo -u ' . $user . ' ' . $command : $command;
}

it('shows the shell command once and upgrades a small syslog table in the browser', function () {
	$output = upgrade_gate_output(['rows' => 10000]);

	expect($output)->toContain('LIMIT 10001')
		->toContain('Run it as the web server user so it can write to the Cacti log: <code>' . upgrade_gate_command() . '</code>')
		->toContain('HIDDEN syslog_upgrade_confirm')
		->not->toContain('in the background')
		->not->toMatch("/id='install'[^>]*disabled/")
		->not->toContain("id='refresh'")
		->and(substr_count($output, 'syslog_schema.php --upgrade'))->toBe(1);

	expect(upgrade_gate_output(['rows' => 10000, 'removed_rows' => 10000, 'confirm' => true]))->toBe("SQL SELECT COUNT(*) FROM (SELECT 1 FROM `cacti`.`syslog` LIMIT 10001) AS syslog_sample\nSQL SELECT COUNT(*) FROM (SELECT 1 FROM `cacti`.`syslog_removed` LIMIT 10001) AS syslog_sample\ntrue");
});

it('upgrades in the background when only syslog_removed is large (#518)', function () {
	$output = upgrade_gate_output(['rows' => 10, 'removed_rows' => 250000]);

	expect($output)->toContain('`cacti`.`syslog_removed` LIMIT 10001')
		->toContain("<tr><td class='textWarning'>The syslog or syslog_removed table holds more than 10,000 records, so clicking Upgrade runs the upgrade in the background");
});

it('tells the admin a large syslog table upgrades in the background', function () {
	$output = upgrade_gate_output(['rows' => 250000]);

	expect($output)->toContain("<tr><td class='textWarning'>The syslog or syslog_removed table holds more than 10,000 records, so clicking Upgrade runs the upgrade in the background")
		->toContain('Its progress is written to ' . upgrade_gate_log())
		->toContain('HIDDEN syslog_upgrade_confirm')
		->not->toMatch("/id='install'[^>]*disabled/")
		->not->toContain('LAUNCH');
});

it('launches a confirmed large-table upgrade in the background and reports that it started', function () {
	$output = upgrade_gate_output(['rows' => 250000, 'confirm' => true]);

	expect($output)->toContain('LAUNCH ' . PHP_BINARY . " -q '" . dirname(__DIR__, 2) . "/cli/syslog_schema.php' --upgrade > '" . upgrade_gate_log() . "' 2>&1")
		->toContain('LOG SYSLOG: The schema upgrade to version 5.0 was started in the background')
		->toContain('MESSAGE syslog_upgrade_started: The Syslog schema upgrade was started successfully in the background.')
		->toEndWith('false')
		->and(substr_count($output, 'LAUNCH'))->toBe(1);
});

it('reports a background upgrade that finished before it was seen running as started', function () {
	$output = upgrade_gate_output(['rows' => 250000, 'confirm' => true, 'registers' => false, 'recorded' => true]);

	expect($output)->toContain('MESSAGE syslog_upgrade_started:')
		->toEndWith('false');
});

it('blocks the advisor and refuses a forged confirmation while a background upgrade runs', function () {
	$advisor = upgrade_gate_output(['pid' => getmypid()]);

	expect($advisor)->toContain("<tr><td class='textError'>A Syslog schema upgrade is running in the background, so another upgrade cannot be started.")
		->not->toContain('HIDDEN syslog_upgrade_confirm')
		->not->toContain('SQL SELECT')
		->toMatch("/id='install'[^>]*disabled/")
		->toContain("<input id='refresh' type='button' value='Refresh'")
		->toContain("submitPageUsingPost('plugins.php?mode=enable&id=syslog');");

	// A confirmation posted anyway, even for a small table, starts nothing.
	$forged = upgrade_gate_output(['pid' => getmypid(), 'confirm' => true]);

	expect($forged)->not->toContain('LAUNCH')
		->toContain('MESSAGE syslog_upgrade_running: A Syslog schema upgrade is already running in the background.')
		->toEndWith('false');
});

it('treats an upgrade running as another user as running', function () {
	if (posix_geteuid() === 0) {
		$this->markTestSkipped('root may signal every process, so no EPERM arises');
	}

	expect(upgrade_gate_output(['pid' => 1, 'confirm' => true]))->not->toContain('LAUNCH')
		->toContain('MESSAGE syslog_upgrade_running:');
});

it('checks an upgrade registration through /proc when the web server has no posix_kill()', function () {
	if (!is_dir('/proc/1')) {
		$this->markTestSkipped('Needs /proc listing every process.');
	}

	expect(upgrade_gate_output(['rows' => 250000, 'confirm' => true, 'posix' => false, 'pid' => 2147483000]))->toContain('LAUNCH')
		->toContain('MESSAGE syslog_upgrade_started:');

	expect(upgrade_gate_output(['posix' => false, 'pid' => getmypid()]))->toContain('A Syslog schema upgrade is running in the background')
		->toMatch("/id='install'[^>]*disabled/");
});

it('says when it cannot tell whether a registered upgrade still runs, and how to clear it', function () {
	$output = upgrade_gate_output(['posix' => false, 'proc' => false, 'pid' => 2147483000, 'result' => ['status' => 'running', 'version' => '5.0', 'detail' => '', 'time' => 1]]);

	expect($output)->toContain("<tr><td class='textError'>A Syslog schema upgrade is registered as process 2147483000, but the PHP serving this page has neither posix_kill() nor a readable /proc, so it cannot tell whether that process is still running")
		->toContain('If no such process is running, the upgrade was interrupted: run <code>' . upgrade_gate_command() . '</code> from a shell, with a PHP that has the posix extension, which replaces the stale registration and upgrades the schema, then click Refresh.')
		->not->toContain('A Syslog schema upgrade is running in the background')
		->not->toContain('The last Syslog schema upgrade')
		->not->toContain('HIDDEN syslog_upgrade_confirm')
		->toMatch("/id='install'[^>]*disabled/")
		->toContain("<input id='refresh' type='button' value='Refresh'");

	// A posted confirmation still starts nothing beside it.
	expect(upgrade_gate_output(['posix' => false, 'proc' => false, 'pid' => 2147483000, 'confirm' => true]))->not->toContain('LAUNCH')
		->toContain('MESSAGE syslog_upgrade_running:');
});

it('ignores a stale upgrade registration', function (array $state) {
	expect(upgrade_gate_output(array_merge(['rows' => 250000, 'confirm' => true], $state)))->toContain('LAUNCH')
		->toContain('MESSAGE syslog_upgrade_started:');
})->with([
	'exited process' => [['pid' => 2147483000]],
	'timed out'      => [['pid' => getmypid(), 'age' => 90000]],
]);

it('refuses to launch without an executable PHP binary', function () {
	$output = upgrade_gate_output(['rows' => 250000, 'confirm' => true, 'php' => '']);

	expect($output)->not->toContain('LAUNCH')
		->toContain('MESSAGE syslog_upgrade_php: The Syslog schema upgrade could not start in the background because the PHP Binary Path in Settings > Paths is not set to an executable file. Run sudo -u')
		->toEndWith('false');
});

it('reports a background upgrade that never starts', function () {
	$output = upgrade_gate_output(['rows' => 250000, 'confirm' => true, 'registers' => false]);

	expect($output)->toContain('LAUNCH')
		->toContain('LOG SYSLOG ERROR: The schema upgrade launched in the background did not start; see ' . upgrade_gate_log())
		->toContain('MESSAGE syslog_upgrade_failed: The Syslog schema upgrade was launched in the background but did not start.')
		->not->toContain('syslog_upgrade_started')
		->toEndWith('false');
});

it('names no progress log when a launch that never starts created none', function () {
	$output = upgrade_gate_output(['rows' => 250000, 'confirm' => true, 'registers' => false, 'creates_log' => false]);

	expect($output)->toContain('LOG SYSLOG ERROR: The schema upgrade launched in the background did not start and created no progress log')
		->toContain('MESSAGE syslog_upgrade_failed: The Syslog schema upgrade was launched in the background but did not start, and no progress log was created. Check the Cacti log, or run ' . upgrade_gate_command() . ' from a shell.')
		->not->toContain('see ' . upgrade_gate_log())
		->not->toContain('Check ' . upgrade_gate_log())
		->toEndWith('false');
});

it('refuses to launch when the web server user cannot write the progress log', function (string $dir, bool $file) {
	if ($file) {
		if (posix_geteuid() === 0) {
			$this->markTestSkipped('root can write a read-only file');
		}

		$dir = sys_get_temp_dir() . '/syslog-advisor-ro-' . bin2hex(random_bytes(4));
		mkdir($dir);
		touch($dir . '/syslog_schema_upgrade.log');
		chmod($dir . '/syslog_schema_upgrade.log', 0400);
	}

	try {
		$output = upgrade_gate_output(['rows' => 250000, 'confirm' => true, 'log_dir' => $dir]);
	} finally {
		if ($file) {
			unlink($dir . '/syslog_schema_upgrade.log');
			rmdir($dir);
		}
	}

	expect($output)->not->toContain('LAUNCH')
		->toContain('LOG SYSLOG ERROR: The schema upgrade was not started in the background because the web server user cannot write ' . $dir . '/syslog_schema_upgrade.log')
		->toContain('MESSAGE syslog_upgrade_log: The Syslog schema upgrade could not start in the background because the web server user cannot create or write its progress log ' . $dir . '/syslog_schema_upgrade.log. Make that file, or its directory, writable by the web server user, or run ' . upgrade_gate_command() . ' from a shell instead.')
		->not->toContain('syslog_upgrade_started')
		->toEndWith('false');
})->with([
	'missing directory' => ['/nonexistent-syslog-log-dir', false],
	'read-only file'    => ['', true],
]);

it('keeps a failed final audit visible when the advisor is refreshed', function () {
	// Refresh re-enables without a confirmation; the version is still the old
	// one because a failed audit never records the new version.
	$output = upgrade_gate_output(['rows' => 250000, 'result' => ['status' => 'failed', 'version' => '5.0', 'detail' => 'audit', 'time' => 1765195200]]);

	expect($output)->toContain("<tr><td class='textError'>The last Syslog schema upgrade to 5.0 failed at " . date('Y-m-d H:i:s', 1765195200) . ' because the final table check found missing tables or a database error, so the plugin was not upgraded.')
		->toContain('Check ' . upgrade_gate_log() . ' and the Cacti log')
		->toContain('HIDDEN syslog_upgrade_confirm')
		->not->toMatch("/id='install'[^>]*disabled/");
});

it('reports an upgrade whose process died while recorded as running as failed', function () {
	$output = upgrade_gate_output(['result' => ['status' => 'running', 'version' => '5.0', 'detail' => '', 'time' => 1765195200]]);

	expect($output)->toContain('failed at ' . date('Y-m-d H:i:s', 1765195200) . ' because the upgrade process stopped before it finished');
});

it('shows no failure for a running, completed or older-version upgrade result', function (array $state) {
	expect(upgrade_gate_output($state))->not->toContain('The last Syslog schema upgrade');
})->with([
	'still running' => [['pid' => getmypid(), 'result' => ['status' => 'running', 'version' => '5.0', 'detail' => '', 'time' => 1]]],
	'completed'     => [['result' => ['status' => 'complete', 'version' => '5.0', 'detail' => '', 'time' => 1]]],
	'other version' => [['result' => ['status' => 'failed', 'version' => '4.9', 'detail' => 'audit', 'time' => 1]]],
]);

it('reports a background upgrade that fails before the launch wait ends as failed', function () {
	$output = upgrade_gate_output(['rows' => 250000, 'confirm' => true, 'registers' => false, 'fails' => 'migrations']);

	expect($output)->toContain('MESSAGE syslog_upgrade_failed: The Syslog schema upgrade failed because a schema migration failed, so the plugin was not upgraded.')
		->not->toContain('syslog_upgrade_started')
		->not->toContain('did not start')
		->toEndWith('false');
});