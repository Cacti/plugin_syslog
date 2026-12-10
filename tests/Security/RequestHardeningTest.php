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

it('guards every state-changing dispatcher with a CSRF-checked POST', function (string $file, array $needles) {
	$source = plugin_test_read_source($file);

	foreach ($needles as $needle) {
		$position = strpos($source, $needle);

		expect($position)->not->toBeFalse("$file has no $needle");
		expect(substr($source, max(0, $position - 160), 160))->toContain('syslog_require_post(');
	}
})->with([
	'alerts'         => ['syslog_alerts.php', ["\t\tform_actions();", "\t\t\talert_import();"]],
	'reports'        => ['syslog_reports.php', ["\t\tform_actions();", "\t\t\treport_import();"]],
	'removal'        => ['syslog_removal.php', ["\t\tform_actions();", "\t\t\tremoval_import();"]],
	'device rules'   => ['syslog_device_rules.php', ["\t\tdevice_rule_save();", "\t\tdevice_rule_actions();"]],
	'saved searches' => ['syslog_saved_searches.php', ["\t\tsyslog_template_actions();", "\t\t\tsyslog_saved_search_import();"]],
	'dashboards'     => ['syslog_dashboards.php', ["\t\tsyslog_dashboard_actions();", "\t\t\tsyslog_dashboard_import();"]]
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
	'escaped quote outside'       => ['/usr/local/bin/notify \\"<MESSAGE>', false]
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