<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

it('accepts only a POST that carries a valid CSRF token', function (string $method, bool $token, bool $expected) {
	syslog_load_plugin_source('includes/functions.php');

	$previous = $_SERVER['REQUEST_METHOD'] ?? null;

	test_override('csrf_check', fn ($fatal = true) => $token);
	$_SERVER['REQUEST_METHOD'] = $method;

	try {
		expect(syslog_request_is_post())->toBe($expected);
	} finally {
		if ($previous === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $previous;
		}
	}
})->with([
	'GET with a token'     => ['GET', true, false],
	'POST without a token' => ['POST', false, false],
	'POST with a token'    => ['POST', true, true]
]);

it('guards every state-changing dispatcher with a CSRF-checked POST', function (string $file, string $guard) {
	$source = plugin_test_read_source($file);
	$guard  = str_replace('FILE', $file, $guard);

	expect($source)->toContain($guard)
		->and(strpos($source, $guard))->toBeLessThan(strpos($source, "switch (get_request_var('action'))"));
})->with([
	'alerts'                => ['syslog_alerts.php', "if (in_array(get_request_var('action'), ['save', 'actions'], true) && syslog_refuse_non_post('FILE')) {"],
	'reports'               => ['syslog_reports.php', "if (in_array(get_request_var('action'), ['save', 'actions'], true) && syslog_refuse_non_post('FILE')) {"],
	'removal'               => ['syslog_removal.php', "if (in_array(get_request_var('action'), ['save', 'actions'], true) && syslog_refuse_non_post('FILE')) {"],
	'device rules'          => ['syslog_device_rules.php', "if (in_array(get_request_var('action'), ['save', 'actions'], true) && syslog_refuse_non_post('FILE')) {"],
	'saved search actions'  => ['syslog_saved_searches.php', "if ((get_request_var('action') === 'actions' || isset_request_var('save_component_import')) && syslog_refuse_non_post('FILE')) {"],
	'saved search template' => ['syslog_saved_searches.php', "if (syslog_refuse_non_post('FILE') || !syslog_allow_edits()) {"],
	'dashboard actions'     => ['syslog_dashboards.php', "if ((get_request_var('action') === 'actions' || isset_request_var('save_component_import')) && syslog_refuse_non_post('FILE')) {"],
	'dashboard save'        => ['syslog_dashboards.php', "if (syslog_refuse_non_post('FILE') || !syslog_allow_edits()) {"]
]);

it('refuses the syslog.php saved search, dashboard and settings actions through GET', function () {
	$source = plugin_test_read_source('syslog.php');

	preg_match("/if \(in_array\(get_request_var\('action'\), \[(.*?)\], true\) && !syslog_request_is_post\(\)\)/", $source, $match);

	expect($match)->not->toBeEmpty();

	foreach (['save', 'saved_search_save', 'saved_search_delete', 'saved_search_global', 'dashboard_save', 'dashboard_panel_save', 'dashboard_global', 'dashboard_copy'] as $action) {
		expect($match[1])->toContain("'$action'");
	}
});

it('resets a sort column or direction outside the allowlist', function (mixed $column, mixed $direction, string $expected_column, string $expected_direction) {
	syslog_load_plugin_source('includes/functions.php');

	$GLOBALS['request'] = ['sort_column' => $column, 'sort_direction' => $direction];

	syslog_validate_sort(['name', 'user'], 'name', 'ASC');

	expect(get_request_var('sort_column'))->toBe($expected_column)
		->and(get_request_var('sort_direction'))->toBe($expected_direction);
})->with([
	'allowed column, lower-case direction' => ['user', 'desc', 'user', 'DESC'],
	'injected column'                      => ['name`, (SELECT 1)', 'ASC', 'name', 'ASC'],
	'injected direction'                   => ['user', 'ASC, SLEEP(5)', 'user', 'ASC'],
	'array column'                         => [['name'], 'DESC', 'name', 'DESC']
]);

it('skips a removal rule when its host lookup fails instead of matching every message', function () {
	syslog_load_plugin_source('includes/functions.php');

	unset($GLOBALS['syslog_rule_filter_error']);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => false);

	$json = json_encode([
		'version'    => 1,
		'conditions' => [
			['join' => 'AND', 'negative' => false, 'field' => 'host', 'operator' => '!=', 'value' => 'router01']
		]
	]);

	expect(syslog_removal_filter_normalize($json, 'syslog'))->toBe([])
		->and($GLOBALS['syslog_rule_filter_error'])->toBe('The host lookup failed.');
});

it('escapes rule SQL in save messages only on cores without raise_message_html()', function () {
	syslog_load_plugin_source('includes/functions.php');

	$raised = [];
	test_override('raise_message', function ($id, $text = '', $level = 0) use (&$raised) {
		$raised[] = $text;
	});

	syslog_raise_text_message('sql_detail', '<b>x</b>', MESSAGE_LEVEL_INFO);

	expect($raised)->toBe([function_exists('raise_message_html') ? '<b>x</b>' : html_escape('<b>x</b>')]);
});

it('never prints a stored alert as live markup', function () {
	$source = plugin_test_read_source('syslog.php');

	preg_match('/^function syslog_view_alarm\(\): void \{.*?^\}/ms', $source, $match);

	expect($match[0])->toContain("sandbox=''")
		->and($match[0])->toContain('syslog_alert_is_html($html)')
		->and($match[0])->toContain('html_escape($html)')
		->and($match[0])->not->toContain('print trim($html');
});

it('finds substitution tokens placed inside quotes', function (string $template, bool $expected) {
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_command_has_quoted_token($template))->toBe($expected);
})->with([
	'bare token'                  => ['/usr/local/bin/notify <MESSAGE> <HOSTNAME>', false],
	'option value'                => ['/usr/local/bin/notify --text=<MESSAGE>', false],
	'quoted executable'           => ['"/opt/my tools/notify" <MESSAGE>', false],
	'double-quoted token'         => ['/usr/local/bin/notify "<MESSAGE>"', true],
	'single-quoted token'         => ["/usr/local/bin/notify '<HOSTNAME>'", true],
	'token inside a longer quote' => ['/usr/local/bin/notify "host <HOSTNAME> down"', true],
	'escaped quote outside'       => ['/usr/local/bin/notify \\"<MESSAGE>', false],
	'escaped quote inside'        => ['/usr/local/bin/notify "a\\" <MESSAGE>"', true]
]);

it('never runs a command whose token is inside quotes', function () {
	syslog_load_plugin_source('includes/functions.php');

	$logged = [];
	test_override('cacti_log', function ($message) use (&$logged) {
		$logged[] = $message;
	});

	$alert = ['id' => 1, 'name' => 'Link down', 'severity' => 0, 'alarm_destination' => 'syslog', 'command' => '/bin/echo "<MESSAGE>"'];

	expect(syslog_execute_alert_command($alert, ['message' => '$(id)', 'priority_id' => 0, 'facility_id' => 0], 'router01'))->toBeFalse()
		->and(implode("\n", $logged))->toContain('inside quotes');
});

it('limits SQL Expression rules and command changes to Syslog and Settings administrators', function (bool $privileged, array $save, array $stored, bool $expected) {
	syslog_load_plugin_source('includes/functions.php');

	$GLOBALS['syslogdb_default'] = 'syslog';

	test_override('db_fetch_assoc_prepared', function ($sql, $params) {
		$id = ['Rule Administrator' => 2, 'Syslog Administration' => 3][$params[1] ?? ''] ?? 0;

		return $id ? [['id' => $id]] : [];
	});
	test_override('is_realm_allowed', fn ($realm) => $realm !== 15 || $privileged);
	test_override('syslog_db_fetch_row_prepared', fn () => $stored);

	expect(syslog_rule_change_allowed('syslog_alert', 7, $save))->toBe($expected);
})->with([
	'admin saves an SQL rule'               => [true, ['type' => 'sql', 'command' => '/bin/true'], [], true],
	'rule admin saves an SQL rule'          => [false, ['type' => 'sql'], [], false],
	'rule admin keeps the stored command'   => [false, ['type' => 'messageb', 'command' => '/bin/true ', 'recovery_command' => ''], ['command' => '/bin/true', 'recovery_command' => ''], true],
	'rule admin changes the command'        => [false, ['type' => 'messageb', 'command' => '/bin/sh -c id', 'recovery_command' => ''], ['command' => '/bin/true', 'recovery_command' => ''], false],
	'rule admin adds a recovery command'    => [false, ['type' => 'messageb', 'recovery_command' => '/bin/true'], ['command' => '', 'recovery_command' => ''], false]
]);
it('refuses a non-POST request with a logged error and a redirect', function () {
	syslog_load_plugin_source('includes/functions.php');

	$previous = $_SERVER['REQUEST_METHOD'] ?? null;
	$logged   = [];
	$raised   = [];

	test_override('csrf_check', fn ($fatal = true) => true);
	test_override('cacti_log', function ($message) use (&$logged) {
		$logged[] = $message;
	});
	test_override('raise_message', function ($id) use (&$raised) {
		$raised[] = $id;
	});

	try {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		expect(syslog_refuse_non_post('syslog_alerts.php?header=false'))->toBeTrue()
			->and($logged[0])->toContain('syslog_alerts.php was not a CSRF-checked POST')
			->and($raised)->toBe(['syslog_method_error']);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		expect(syslog_refuse_non_post('syslog_alerts.php'))->toBeFalse();
	} finally {
		if ($previous === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $previous;
		}
	}
});

it('looks for the syslog table through a bound information_schema query', function (string $count, bool $expected) {
	syslog_load_plugin_source('includes/functions.php');

	$GLOBALS['syslogdb_default'] = 'syslog`; DROP TABLE x; --';
	$calls = [];

	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params) use (&$calls, $count) {
		$calls[] = [$sql, $params];

		return $count;
	});

	expect(syslog_main_table_exists())->toBe($expected)
		->and($calls[0][0])->not->toContain('DROP')
		->and($calls[0][1])->toBe(['syslog`; DROP TABLE x; --', 'syslog']);
})->with([
	'present' => ['1', true],
	'missing' => ['0', false]
]);

it('refuses a rule save the user may not make and names the reason', function (bool $privileged, string $table, array $save, ?string $expected) {
	syslog_load_plugin_source('includes/functions.php');

	$raised = [];

	test_override('db_fetch_assoc_prepared', function ($sql, $params) {
		$id = ['Rule Administrator' => 2, 'Syslog Administration' => 3][$params[1] ?? ''] ?? 0;

		return $id ? [['id' => $id]] : [];
	});
	test_override('is_realm_allowed', fn ($realm) => $realm !== 15 || $privileged);
	test_override('syslog_db_fetch_row_prepared', fn () => []);
	test_override('raise_message', function ($id) use (&$raised) {
		$raised[] = $id;
	});

	expect(syslog_rule_save_refused($table, 0, $save))->toBe($expected !== null)
		->and($raised)->toBe($expected === null ? [] : [$expected]);
})->with([
	'removal rule by a rule admin'      => [false, 'syslog_remove', ['type' => 'messageb'], null],
	'SQL removal rule by a rule admin'  => [false, 'syslog_remove', ['type' => 'sql'], 'syslog_rule_privileged'],
	'quoted token by an administrator'  => [true, 'syslog_alert', ['type' => 'messageb', 'command' => '/bin/notify "<MESSAGE>"'], 'syslog_command_quotes'],
	'bare token by an administrator'    => [true, 'syslog_alert', ['type' => 'messageb', 'command' => '/bin/notify <MESSAGE>'], null]
]);

it('refuses to test an SQL Expression rule without Syslog and Settings administration', function () {
	syslog_load_plugin_source('includes/functions.php');

	$previous = $_SERVER['REQUEST_METHOD'] ?? null;

	$GLOBALS['request'] = ['type' => 'sql', 'name' => 'probe', 'message' => '1=1'];

	test_override('db_fetch_assoc_prepared', function ($sql, $params) {
		$id = ['Rule Viewer' => 1, 'Rule Administrator' => 2][$params[1] ?? ''] ?? 0;

		return $id ? [['id' => $id]] : [];
	});
	test_override('is_realm_allowed', fn ($realm) => $realm !== 15);
	test_override('csrf_check', fn ($fatal = true) => true);
	test_override('syslog_db_fetch_assoc_prepared', function () {
		throw new RuntimeException('The SQL rule must not run.');
	});

	try {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		expect(json_decode(syslog_rule_test_action('alert'), true)['error'])->toContain('SQL Expression');
	} finally {
		if ($previous === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $previous;
		}
	}
});

it('escapes the alert Email Body Text in HTML notifications', function (int $method) {
	syslog_load_plugin_source('includes/functions.php');

	$GLOBALS['syslogdb_default']    = 'syslogdb';
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/Fixtures/threshold_notifications';
	$GLOBALS['severities']          = [3 => 'Error'];
	$GLOBALS['syslog_levels']       = [3 => 'Error'];
	$GLOBALS['syslog_facilities']   = [1 => 'User'];

	test_override('read_config_option', static fn ($key) => ['syslog_html' => 'on', 'syslog_maxrecords' => 10][$key] ?? '');
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [
		['seq' => 1, 'host' => 'hosta', 'message' => 'error', 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1]
	]);

	$saved = [];
	test_override('sql_save', function ($row) use (&$saved) {
		$saved[] = $row;

		return 1;
	});

	$rule = [
		'id' => 41, 'name' => 'Body', 'type' => 'messageb', 'message' => 'error', 'method' => $method, 'num' => 1, 'level' => 0,
		'threshold_window' => 0, 'maintenance_mode' => 'disabled', 'email' => '', 'notify' => 0, 'repeat_alert' => 0,
		'command' => '', 'severity' => 3, 'body' => "<script>x</script>\nline two", 'ticket' => '', 'open_ticket' => '', 'date' => 1
	];

	syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], 1);

	expect($saved[0]['html'])->toContain('&lt;script&gt;x&lt;/script&gt;<br />')
		->not->toContain('<script>x');
})->with([
	'threshold alert'   => [1],
	'traditional alert' => [0]
]);
it('tells HTML alerts from plain-text alerts by their generated envelope, not device text', function (string $html_setting, int $method, bool $expected) {
	syslog_load_plugin_source('includes/functions.php');

	$GLOBALS['syslogdb_default']    = 'syslogdb';
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/Fixtures/threshold_notifications';
	$GLOBALS['severities']          = [3 => 'Error'];
	$GLOBALS['syslog_levels']       = [3 => 'Error'];
	$GLOBALS['syslog_facilities']   = [1 => 'User'];

	test_override('read_config_option', static fn ($key) => ['syslog_html' => $html_setting, 'syslog_maxrecords' => 10][$key] ?? '');
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [
		['seq' => 1, 'host' => 'hosta', 'message' => 'user <admin> login failed </body></html>', 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1]
	]);

	$saved = [];
	test_override('sql_save', function ($row) use (&$saved) {
		$saved[] = $row;

		return 1;
	});

	$rule = [
		'id' => 42, 'name' => 'Format', 'type' => 'messageb', 'message' => 'user', 'method' => $method, 'num' => 1, 'level' => 0,
		'threshold_window' => 0, 'maintenance_mode' => 'disabled', 'email' => '', 'notify' => 0, 'repeat_alert' => 0,
		'command' => '', 'severity' => 3, 'body' => '', 'ticket' => '', 'open_ticket' => '', 'date' => 1
	];

	syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], 1);

	expect(syslog_alert_is_html(trim($saved[0]['html'], "' ")))->toBe($expected);
})->with([
	'HTML threshold alert'          => ['on', 1, true],
	'HTML traditional alert'        => ['on', 0, true],
	'plain-text threshold alert'    => ['', 1, false],
	'plain-text traditional alert'  => ['', 0, false]
]);