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


function row_limit_setup(): void {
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
}


function row_limit_rule(int $id, string $message, int $level = 0): array {
	return [
		'id' => $id, 'name' => 'Rule ' . $id, 'type' => 'sql', 'message' => $message,
		'method' => 1, 'num' => 1, 'level' => $level, 'threshold_window' => 0,
		'maintenance_mode' => 'disabled', 'email' => '', 'notify' => 0,
		'repeat_alert' => 0, 'command' => '', 'severity' => 3, 'body' => '',
		'ticket' => '', 'open_ticket' => '', 'date' => 1,
	];
}


it('limits threshold alert detail rows to the configured maximum', function () {
	row_limit_setup();

	test_override('read_config_option', static fn($key) => ['syslog_html' => 'on', 'syslog_maxrecords' => 2][$key] ?? '');

	$rows = [];

	foreach (['hosta', 'hostb', 'hostc', 'hostd'] as $host) {
		$rows[] = ['seq' => 1, 'host' => $host, 'message' => 'error', 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1];
	}

	test_override('syslog_db_fetch_assoc_prepared', static fn() => $rows);

	$saved = [];

	test_override('sql_save', function ($row) use (&$saved) {
		$saved[] = $row;

		return 1;
	});

	$rule = row_limit_rule(35, 'error');

	$rule['num'] = 2;

	expect(syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], 4))->toBe(1);

	expect($saved[0]['html'])->toContain('hosta', 'hostb')
		->not->toContain('hostc')
		->not->toContain('hostd');
});

/*
 * logtime is a TIMESTAMP read and written in the database session's time zone,
 * which Cacti sets from the poller's; PHP's date() can be in another zone.
 */
function row_limit_database_clock(array &$asked, $found = 0): void {
	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params = []) use (&$asked, $found) {
		$asked[] = [$sql, $params];

		return $sql === 'SELECT FROM_UNIXTIME(?)' ? '2026-01-01 00:00:00' : $found;
	});
}

it('stores a threshold alarm at the database clock time rather than PHP\'s', function () {
	row_limit_setup();
	test_override('read_config_option', static fn() => '');
	test_override('syslog_db_fetch_assoc_prepared', static fn() => [['seq' => 1, 'host' => 'hosta', 'message' => 'error', 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1]]);

	$asked = [];
	row_limit_database_clock($asked);

	$saved = [];
	test_override('sql_save', function ($row) use (&$saved) {
		$saved[] = $row;

		return 1;
	});

	expect(syslog_process_alert(row_limit_rule(38, 'error'), 'SELECT * FROM syslog_incoming', [], 3))->toBe(1)
		->and($saved[0]['logtime'])->toBe('2026-01-01 00:00:00')
		->and($asked[0][0])->toBe('SELECT FROM_UNIXTIME(?)')
		->and(abs($asked[0][1][0] - time()))->toBeLessThan(5);
});

it('looks for a recent alarm before re-alerting in the database clock time', function () {
	row_limit_setup();
	test_override('read_config_option', static fn($key) => $key === 'poller_interval' ? '60' : '');
	test_override('syslog_db_fetch_assoc_prepared', static fn() => [['seq' => 1, 'host' => 'hosta', 'message' => 'error', 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1]]);

	$asked = [];
	row_limit_database_clock($asked, 1);

	$saved = 0;
	test_override('sql_save', function () use (&$saved) {
		$saved++;

		return 1;
	});

	$rule = row_limit_rule(39, 'error');
	$rule['repeat_alert'] = 60;

	syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], 3);

	$recent = array_values(array_filter($asked, static fn($call) => str_contains($call[0], 'FROM syslog_logs')));

	expect(abs($asked[0][1][0] - (time() - 3600)))->toBeLessThan(5)
		->and($recent[0][1][1])->toBe('2026-01-01 00:00:00')
		->and($saved)->toBe(0);
});
