<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Forum t=64917 follow-up: threshold alert emails printed the stored Filter
 * Builder JSON as the "Match String" / "Message String".
 */

beforeEach(function () {
	syslog_test_reset_globals();
});

afterEach(function () {
	syslog_test_reset_globals();
});

function alert_email_summary_send(string $type, string $html, string $event = 'link down', string $value = 'link < "down" & up'): array {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default']       = 'syslogdb';
	$GLOBALS['config']['poller_id']    = 1;
	$GLOBALS['config']['base_path']    = dirname(__DIR__) . '/fixtures/threshold_notifications';
	$GLOBALS['severities']             = [3 => 'Error'];
	$GLOBALS['syslog_levels']          = [3 => 'Error'];
	$GLOBALS['syslog_facilities']      = [1 => 'User'];
	$GLOBALS['syslog_incoming_config'] = [
		'textField' => 'message', 'hostField' => 'host', 'programField' => 'program',
		'facilityField' => 'facility_id', 'priorityField' => 'priority_id',
	];

	test_override('read_config_option', static fn ($key) => ['syslog_html' => $html][$key] ?? '');
	test_override('syslog_db_fetch_assoc', static fn () => []);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [
		['seq' => 1, 'host' => 'core-sw1', 'message' => $event, 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1],
	]);
	test_override('sql_save', static fn () => 1);

	$mails = [];
	test_override('mailer', function (...$args) use (&$mails) {
		$mails[] = $args;

		return '';
	});

	$rule = [
		'id' => 41, 'name' => 'Link watch', 'type' => $type, 'message' => alert_email_summary_document($value),
		'method' => 1, 'num' => 1, 'level' => 0, 'threshold_window' => 0,
		'maintenance_mode' => 'disabled', 'email' => 'ops@example.com', 'notify' => 0,
		'repeat_alert' => 0, 'command' => '', 'severity' => 3, 'body' => '',
		'ticket' => '', 'open_ticket' => '', 'date' => 1,
	];

	syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], 1);

	return $mails;
}

function alert_email_summary_document(string $value): string {
	return json_encode(['version' => 1, 'conditions' => [
		['join' => 'AND', 'negative' => false, 'field' => 'host', 'operator' => '=', 'value' => 'core-sw1'],
		['join' => 'AND', 'negative' => false, 'rows' => [
			['join' => 'AND', 'negative' => false, 'field' => 'message', 'operator' => 'contains', 'value' => $value],
			['join' => 'OR', 'negative' => true, 'field' => 'priority_id', 'operator' => '=', 'value' => '7'],
		]],
	]]);
}

it('shows the readable rule as the HTML Match String', function () {
	$mails = alert_email_summary_send('filter', 'on');

	expect($mails)->toHaveCount(1);
	expect($mails[0][6])->toContain('<td>Host = &quot;core-sw1&quot; AND (Message contains &quot;link &lt; &quot;down&quot; &amp; up&quot; OR NOT Priority = 7)</td>')
		->not->toContain('{&quot;version');
});

it('shows a readable rule and the unchanged event text in the same plain-text email', function () {
	$event = 'payload: &amp; &lt;down&gt; &quot;Q&quot;';
	$mails = alert_email_summary_send('filter', '', $event);

	expect($mails)->toHaveCount(1);
	expect($mails[0][7])->toContain('Message String: Host = "core-sw1" AND (Message contains "link &lt; "down" & up" OR NOT Priority = 7)')
		->toContain($event)
		->not->toContain('version');
});

it('keeps the rest of a plain-text email when a rule value has an unclosed <', function () {
	$mails = alert_email_summary_send('filter', '', 'link down on uplink', '<alarm');

	expect($mails)->toHaveCount(1);
	expect($mails[0][7])->toContain('Message contains "&lt;alarm"')
		->toContain('link down on uplink');
});

it('leaves a text rule unchanged in the email', function () {
	$mails = alert_email_summary_send('sql', 'on');

	expect($mails[0][6])->toContain('{&quot;version&quot;:1');
});
