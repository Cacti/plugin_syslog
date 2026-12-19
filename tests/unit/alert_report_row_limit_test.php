<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Threshold and Individual alerts list at most the configured number of
 * messages, and an Individual alert on a System level rule lists every match
 * and names each host.
 */

afterEach(function () {
	syslog_test_reset_globals();
});


function row_limit_setup(): void {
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


it('limits alert detail rows to the configured maximum', function (int $method) {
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

	$texts = [];
	test_override('mailer', function (...$args) use (&$texts) {
		$texts[] = $args[7];

		return '';
	});

	$rule = ['method' => $method] + row_limit_rule(35, 'error');

	$rule['num'] = 2;
	$rule['email'] = 'sms@5550100';

	expect(syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], $method === 1 ? 4 : 0))->toBe(1);

	if ($method === 1) {
		expect($texts)->toHaveCount(1)
			->and($texts[0])->toContain('Count:4')->toContain('tab=current&id=1');
	}

	expect($saved[0]['html'])->toContain('hosta')
		->toContain('hostb')
		->not->toContain('hostc')
		->not->toContain('hostd');
})->with(['threshold' => [1], 'individual' => [0]]);

it('lists every match of an Individual System level rule and names each host', function () {
	row_limit_setup();
	test_override('read_config_option', static fn($key) => ['syslog_html' => 'on'][$key] ?? '');

	$rows = [];

	foreach (['hosta', 'hostb', 'hosta', 'hostc'] as $index => $host) {
		$rows[] = ['seq' => $index + 1, 'host' => $host, 'message' => "error $index", 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1];
	}

	test_override('syslog_db_fetch_assoc_prepared', static fn() => $rows);

	$saved = $logs = $hooks = $texts = [];

	test_override('sql_save', function ($row) use (&$saved) {
		$saved[] = $row;

		return 1;
	});
	test_override('cacti_log', function ($message) use (&$logs) {
		$logs[] = $message;
	});
	test_override('api_plugin_hook_function', function ($name, $value) use (&$hooks) {
		if ($name === 'syslog_update_hostsalarm') {
			$hooks[] = $value['host'];
		}

		return $value;
	});
	test_override('mailer', function (...$args) use (&$texts) {
		$texts[] = $args[7];

		return '';
	});

	$rule = ['method' => 0, 'email' => 'sms@5550100'] + row_limit_rule(39, 'error');

	expect(syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], 0))->toBe(1)
		->and($saved)->toHaveCount(1)
		->and($saved[0]['html'])->toContain('error 0')->toContain('error 1')->toContain('error 2')->toContain('error 3')
		->and($saved[0]['host'])->toBe('hostc')
		->and($hooks)->toBe(['hosta', 'hostb', 'hostc'])
		->and(preg_grep("/Triggered on Hosts 'hosta, hostb, hostc'/", $logs))->toHaveCount(1)
		->and($texts)->toHaveCount(1)
		->and($texts[0])->toContain('Host:hosta, hostb, hostc');
});

it('names up to five hosts and counts the rest, and one host as before', function () {
	row_limit_setup();

	$logs = [];
	test_override('cacti_log', function ($message) use (&$logs) {
		$logs[] = $message;
	});

	test_override('sql_save', static fn() => 1);

	syslog_log_alert(40, 'Rule 40', 3, ['seq' => 7, 'host' => 'hosta', 'message' => 'error', 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1]);

	expect(syslog_alarm_host_names(['h1', 'h2', 'h1', 'h3', 'h4', 'h5', 'h6', 'h7']))->toBe('h1, h2, h3, h4, h5 (+2)')
		->and($logs)->toBe(["WARNING: The Syslog Alert 'Rule 40' with Severity 'Error', has been Triggered on Host 'hosta', and Sequence '1'"]);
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
