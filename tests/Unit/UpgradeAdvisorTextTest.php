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

function cli_upgrade_advisor_output(int $syslog_rows): string {
	$installer = dirname(__DIR__, 2) . '/includes/installer.php';
	$script    = tempnam(sys_get_temp_dir(), 'syslog-advisor-');

	file_put_contents($script, '<?php
		function __($text, ...$args) { array_pop($args); return $args ? vsprintf($text, $args) : $text; }
		function top_header() {}
		function bottom_footer() {}
		function html_escape($text) { return htmlspecialchars($text); }
		function html_start_box($title, ...$args) { print "BOX " . $title . "\n"; }
		function html_end_box() {}
		function form_hidden_box($name, $value, $default) { print "HIDDEN " . $name . "\n"; }
		function plugin_syslog_csp_nonce() { return ""; }
		function __esc($text, ...$args) { return htmlspecialchars($text, ENT_QUOTES); }
		function syslog_connect() { return true; }
		function syslog_db_fetch_cell_prepared($sql, $params = []) { return 1; }
		function syslog_db_fetch_cell($sql) { print "SQL " . $sql . "\n"; return min(' . $syslog_rows . ', 10001); }
		$GLOBALS["syslogdb_default"] = "cacti";
		require ' . var_export($installer, true) . ';
		syslog_upgrade_advisor("4.0", "4.1", syslog_upgrade_requires_cli());
	');

	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output);

		return implode("\n", $output);
	} finally {
		unlink($script);
	}
}

it('recommends the CLI upgrade and keeps the button enabled for a small syslog table', function () {
	$output = cli_upgrade_advisor_output(10000);

	expect($output)->toContain('the command line is the preferred upgrade method for large syslog tables')
		->toContain('Run ' . dirname(__DIR__, 2) . '/cli/syslog_schema.php --upgrade as the web server user, which owns the Cacti log')
		->toContain('php ' . dirname(__DIR__, 2) . '/cli/syslog_schema.php --upgrade')
		->toContain('LIMIT 10001')
		->toContain('HIDDEN syslog_upgrade_confirm')
		->not->toContain('the browser upgrade is disabled')
		->not->toMatch("/id='install'[^>]*disabled/")
		->not->toContain("id='refresh'");
});

it('disables the browser upgrade for a syslog table over 10,000 records', function () {
	$output = cli_upgrade_advisor_output(250000);

	expect($output)->toContain('more than 10,000 records, so the browser upgrade is disabled')
		->toContain('php ' . dirname(__DIR__, 2) . '/cli/syslog_schema.php --upgrade</code>. Once the CLI process is complete, click Refresh to finish enabling the plugin.')
		->not->toContain('HIDDEN syslog_upgrade_confirm')
		->toMatch("/id='install'[^>]*disabled/")
		->toContain("<input id='refresh' type='button' value='Refresh'")
		->toContain("submitPageUsingPost('plugins.php?mode=enable&id=syslog');");
});

it('runs the CLI upgrade command as the web server user', function () {
	$script = tempnam(sys_get_temp_dir(), 'syslog-advisor-');

	file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__, 2) . '/includes/installer.php', true) . '; print syslog_upgrade_cli_command();');

	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output);
	} finally {
		unlink($script);
	}

	$command  = 'php ' . dirname(__DIR__, 2) . '/cli/syslog_schema.php --upgrade';
	$account  = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
	$user     = is_array($account) ? $account['name'] : '';
	$expected = ($user !== '' && $user !== 'root') ? 'sudo -u ' . $user . ' ' . $command : $command;

	expect(implode("\n", $output))->toBe($expected);
});
