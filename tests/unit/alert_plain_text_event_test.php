<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

beforeEach(function () {
	syslog_test_reset_globals();
});

afterEach(function () {
	syslog_test_reset_globals();
});

/**
 * Run the real alert processing on stubbed matches and return the mail it sends.
 *
 * @param string                           $html     The syslog_html setting: 'on' or ''.
 * @param array<int, array<string, mixed>> $rows     Matching events.
 * @param array<string, mixed>             $rule     Alert rule values to override.
 * @param string                           $hostname The host of a per-host threshold alert.
 *
 * @return array<int|string, mixed> The arguments passed to mailer().
 */
function alert_plain_text_send(string $html, array $rows, array $rule = [], string $hostname = ''): array {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default']       = 'syslogdb';
	$GLOBALS['config']['poller_id']    = 1;
	$GLOBALS['config']['base_path']    = dirname(__DIR__) . '/fixtures/threshold_notifications';
	$GLOBALS['severities']             = [3 => 'Error'];
	$GLOBALS['syslog_levels']          = [3 => 'Error'];
	$GLOBALS['syslog_facilities']      = [1 => 'User'];
	$GLOBALS['syslog_incoming_config'] = [
		'textField'     => 'message', 'hostField' => 'host', 'programField' => 'program',
		'facilityField' => 'facility_id', 'priorityField' => 'priority_id',
	];

	test_override('read_config_option', static fn ($key) => ['syslog_html' => $html][$key] ?? '');
	test_override('syslog_db_fetch_assoc', static fn () => []);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => $rows);
	test_override('sql_save', static fn () => 1);

	$mails = [];
	test_override('mailer', function (...$args) use (&$mails) {
		$mails[] = $args;

		return '';
	});

	$rule += [
		'id'               => 41, 'name' => 'Link watch', 'type' => 'messagec', 'message' => 'link',
		'method'           => 1, 'num' => 1, 'level' => 0, 'threshold_window' => 0,
		'maintenance_mode' => 'disabled', 'email' => 'ops@example.com', 'notify' => 0,
		'repeat_alert'     => 0, 'command' => '', 'severity' => 3, 'body' => '',
		'ticket'           => '', 'open_ticket' => '', 'date' => 1,
	];

	syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], count($rows), $hostname);

	expect($mails)->toHaveCount(1);

	return $mails[0];
}

/**
 * Two events from different hosts; the first one carries the text under test.
 *
 * @param string $event The first host's message.
 *
 * @return array<int, array<string, mixed>>
 */
function alert_plain_text_rows(string $event): array {
	$row = ['logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1];

	return [
		['seq' => 1, 'host' => 'core-sw1', 'message' => $event] + $row,
		['seq' => 2, 'host' => 'core-sw2', 'message' => 'power supply 2 failed'] + $row,
	];
}

it('keeps every event of a plain-text alert unchanged', function (string $event, int $method) {
	$text = alert_plain_text_send('', alert_plain_text_rows($event), ['method' => $method])[7];

	expect($text)->toContain($event . PHP_EOL)
		->toContain('Hostname: core-sw2')
		->toContain('power supply 2 failed');
})->with([
	'no markup'    => ['link down on uplink'],
	'unclosed <'   => ['login failed <a'],
	'open comment' => ['parse error <!-- here'],
	'a tag'        => ['config <interface> removed'],
	'a line break' => ['one<br>two'],
	'entities'     => ['payload: &lt;down&gt; &amp; <up'],
])->with(['individual' => 0, 'threshold' => 1]);

it('keeps the events after a host name with an unclosed <', function () {
	$text = alert_plain_text_send('', alert_plain_text_rows('link down'), [], 'core<sw1')[7];

	expect($text)->toContain("for Host 'core<sw1'")
		->toContain('power supply 2 failed');
});

it('lists the host name of an event as it was received', function (int $method) {
	$rows            = alert_plain_text_rows('link down');
	$rows[0]['host'] = 'core<sw1 & co';

	expect(alert_plain_text_send('', $rows, ['method' => $method])[7])->toContain('Hostname: core<sw1 & co' . PHP_EOL)
		->toContain('power supply 2 failed');
})->with(['individual' => 0, 'threshold' => 1]);

it('strips markup from the alert body only', function (int $method) {
	$rows = alert_plain_text_rows('config <interface> removed');
	$text = alert_plain_text_send('', $rows, ['method' => $method, 'body' => 'Call <b>the NOC</b><br>now'])[7];

	expect($text)->toContain("Call the NOC\nnow")
		->not->toContain('<b>')
		->toContain('config <interface> removed');
})->with(['individual' => 0, 'threshold' => 1]);

it('keeps the events after an alert body with an unclosed <', function () {
	$text = alert_plain_text_send('', alert_plain_text_rows('link down'), ['body' => 'Load <high'])[7];

	expect($text)->toContain('Load ')
		->toContain('link down')
		->toContain('power supply 2 failed');
});

it('still escapes events in HTML mail', function () {
	$mail = alert_plain_text_send('on', alert_plain_text_rows('config <interface> <a'), ['body' => 'Call <b>the NOC</b>']);

	expect($mail[6])->toContain('<td>config &lt;interface&gt; &lt;a</td>')
		->toContain('Call &lt;b&gt;the NOC&lt;/b&gt;')
		->toContain('power supply 2 failed')
		->and($mail[7])->toBe('Please use an HTML Email Client');
});

it('strips the markup of a message that is not marked as plain text', function () {
	syslog_load_plugin_source('includes/functions.php');
	test_override('read_config_option', static fn () => '');

	$text = '';
	test_override('mailer', function (...$args) use (&$text) {
		$text = $args[7];

		return '';
	});

	syslog_sendemail('ops@example.com', ['cacti@example.com', 'Cacti'], 'Report', '<h1>Report</h1>one<br><td>login failed &lt;a</td><td>core-sw2</td>');

	expect($text)->toBe("Reportone\nlogin failed &lt;acore-sw2");
});
