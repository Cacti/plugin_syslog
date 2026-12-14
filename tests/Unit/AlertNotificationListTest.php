<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Threshold alerts list at most the configured number of messages.
 */

afterEach(function () {
	syslog_test_reset_globals();
});

afterEach(fn () => syslog_test_reset_globals());

it('mails an alert to its notification list only while the list is enabled', function (?string $enabled, string $expected) {
	syslog_test_reset_globals();
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default']       = 'syslogdb';
	$GLOBALS['config']['poller_id']    = 1;
	$GLOBALS['config']['base_path']    = dirname(__DIR__) . '/Fixtures/threshold_notifications';
	$GLOBALS['severities']             = [3 => 'Error'];
	$GLOBALS['syslog_levels']          = [3 => 'Error'];
	$GLOBALS['syslog_facilities']      = [1 => 'User'];
	$GLOBALS['syslog_incoming_config'] = [
		'textField' => 'message', 'hostField' => 'host', 'programField' => 'program',
		'facilityField' => 'facility_id', 'priorityField' => 'priority_id',
	];

	test_override('read_config_option', static fn ($key) => $key === 'syslog_html' ? 'on' : '');
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [['seq' => 1, 'host' => 'sw1', 'message' => 'error', 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1]]);
	test_override('sql_save', static fn () => 1);

	// List 4 as thold stores it; thold before 1.8 has no enabled column, so a query naming it fails.
	test_override('db_fetch_row_prepared', static fn ($sql, $params) => match (true) {
		$enabled === null && str_contains($sql, 'enabled') => false,
		$params === [4]                                     => ['id' => 4, 'emails' => 'noc@example.com'] + ($enabled === null ? [] : ['enabled' => $enabled]),
		default                                             => [],
	});

	$to = [];
	test_override('mailer', function (...$args) use (&$to) {
		$to[] = $args[1];

		return '';
	});

	$rule = [
		'id' => 36, 'name' => 'Rule 36', 'type' => 'sql', 'message' => 'error',
		'method' => 1, 'num' => 1, 'level' => 0, 'threshold_window' => 0,
		'maintenance_mode' => 'disabled', 'email' => 'ops@example.com', 'notify' => 4,
		'repeat_alert' => 0, 'command' => '', 'severity' => 3, 'body' => '',
		'ticket' => '', 'open_ticket' => '', 'date' => 1,
	];

	expect(syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], 1))->toBe(1)
		->and($to)->toBe([$expected]);
})->with([
	'enabled list'  => ['on', 'ops@example.com, noc@example.com'],
	'disabled list' => ['', 'ops@example.com'],
	'thold 1.7'     => [null, 'ops@example.com, noc@example.com'],
]);
