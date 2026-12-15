<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 */

/**
 * A Remote Data Collector (poller 3) whose local status and alarms live in
 * $GLOBALS['alert_log'] and whose Main Collector inserts land in ['main'].
 */
function central_alert_log_fixture(array $alarms, int $sent = 0, bool $main_ready = true, ?int $sent_time = null): void {
	$sent_time = $sent_time ?? (array_column($alarms, 'logtime_epoch', 'seq')[$sent] ?? 0);

	$GLOBALS['config']           = ['poller_id' => 3, 'connection' => 'online'];
	$GLOBALS['database_default'] = 'main_syslog';
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'remote_syslog';
	$GLOBALS['alert_log']        = ['alarms' => $alarms, 'status' => ['alert_log_sent_seq' => (string) $sent, 'alert_log_sent_time' => (string) $sent_time], 'main' => [], 'refuse' => [], 'logged' => []];
	unset($GLOBALS['syslog_replication_connection_failed']);

	test_override('read_config_option', fn ($name) => $name === 'syslog_remote_enabled' ? 'on' : '');
	test_override('syslog_db_table_exists', fn () => true);
	test_override('db_fetch_cell_prepared', function ($sql, $params) use ($main_ready) {
		if (str_contains($sql, 'UNIX_TIMESTAMP(logtime)')) {
			expect($sql)->toContain('SELECT UNIX_TIMESTAMP(logtime) FROM `remote_syslog`.`syslog_logs` WHERE seq = ?');

			return array_column($GLOBALS['alert_log']['alarms'], 'logtime_epoch', 'seq')[$params[0]] ?? false;
		}

		expect($sql)->toContain('information_schema.STATISTICS')->toContain('NON_UNIQUE = 0');
		expect($params)->toBe(['main_syslog', 'syslog_logs', 'replication_source']);

		return $main_ready ? 1 : 0;
	});
	test_override('syslog_db_fetch_cell', function ($sql) {
		preg_match("/`name` = '(\\w+)'/", $sql, $match);

		return $GLOBALS['alert_log']['status'][$match[1]] ?? null;
	});
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) {
		expect($sql)->toContain('FROM `remote_syslog`.`syslog_logs`')->toContain('ON a.id = l.alert_id')->toContain('ORDER BY l.seq');

		return array_values(array_filter($GLOBALS['alert_log']['alarms'], fn ($alarm) => $alarm['seq'] > $params[0]));
	});
	test_override('syslog_db_execute_prepared', function ($sql, $params) {
		if (str_contains($sql, 'syslog_status')) {
			$GLOBALS['alert_log']['status'][$params[0]] = $params[1];
		}

		return true;
	});
	// The syslog_db_* stubs run through db_execute_prepared() too; only Main Collector inserts land here.
	test_override('db_execute_prepared', function ($sql, $params) {
		if (!str_contains($sql, '`main_syslog`.')) {
			return true;
		}

		expect($sql)->toContain('INSERT IGNORE INTO `main_syslog`.`syslog_logs`')
			->toContain('SELECT id FROM `main_syslog`.`syslog_alert` WHERE hash = ?');

		if (in_array($params[10], $GLOBALS['alert_log']['refuse'], true)) {
			return false;
		}

		$GLOBALS['alert_log']['main'][] = $params;

		return true;
	});
	test_override('cacti_log', function ($message) {
		$GLOBALS['alert_log']['logged'][] = $message;
	});

	syslog_load_plugin_source('includes/functions.php');
}

function central_alert_log_alarm(int $seq): array {
	return [
		'seq' => $seq, 'hash' => 'rule-seven', 'logseq' => 900 + $seq, 'logtime_epoch' => 1765000000 + $seq,
		'logmsg' => "link down $seq", 'host' => 'edge1', 'facility_id' => 1, 'priority_id' => 3, 'count' => 1, 'html' => '',
	];
}

it('copies a remote collector\'s new alarms to the Main Collector Alert Log with their source', function () {
	central_alert_log_fixture([central_alert_log_alarm(4), central_alert_log_alarm(5), central_alert_log_alarm(6)], 4);

	expect(syslog_replication_deliver_alert_log())->toBe(2)
		->and(array_map(fn ($params) => array_slice($params, 9), $GLOBALS['alert_log']['main']))->toBe([[3, 5], [3, 6]])
		->and($GLOBALS['alert_log']['main'][0][0])->toBe('rule-seven')
		->and($GLOBALS['alert_log']['main'][0][2])->toBe(1765000005)
		->and($GLOBALS['alert_log']['status']['alert_log_sent_seq'])->toBe('6')
		->and($GLOBALS['alert_log']['logged'])->toBe([]);

	// Nothing new: nothing is sent and the cursor stays.
	expect(syslog_replication_deliver_alert_log())->toBe(0)
		->and($GLOBALS['alert_log']['main'])->toHaveCount(2)
		->and($GLOBALS['alert_log']['status']['alert_log_sent_seq'])->toBe('6');
});

it('sends no rule for an alarm whose rule was deleted, so the Main Collector shows it as removed', function () {
	central_alert_log_fixture([['hash' => null] + central_alert_log_alarm(1)]);

	expect(syslog_replication_deliver_alert_log())->toBe(1)
		->and($GLOBALS['alert_log']['main'][0][0])->toBe('');
});

it('keeps alarms on the remote collector until the Main Collector has the source key', function () {
	central_alert_log_fixture([central_alert_log_alarm(1)], 0, false);

	expect(syslog_replication_deliver_alert_log())->toBe(0)
		->and($GLOBALS['alert_log']['main'])->toBe([])
		->and($GLOBALS['alert_log']['status']['alert_log_sent_seq'])->toBe('0');
});

it('sends nothing while the remote collector is offline', function () {
	central_alert_log_fixture([central_alert_log_alarm(1)]);
	$GLOBALS['config']['connection'] = 'offline';

	expect(syslog_replication_deliver_alert_log())->toBe(0)
		->and($GLOBALS['alert_log']['main'])->toBe([]);
});

it('moves the cursor only past accepted alarms and logs a refusal once', function () {
	central_alert_log_fixture([central_alert_log_alarm(1), central_alert_log_alarm(2), central_alert_log_alarm(3)]);
	$GLOBALS['alert_log']['refuse'] = [2];

	expect(syslog_replication_deliver_alert_log())->toBe(1)
		->and($GLOBALS['alert_log']['status']['alert_log_sent_seq'])->toBe('1')
		->and($GLOBALS['alert_log']['status']['alert_log_failed'])->toBe('1')
		->and($GLOBALS['alert_log']['logged'])->toHaveCount(1)
		->and($GLOBALS['alert_log']['logged'][0])->toContain('WARNING')->toContain('syslog_logs');

	expect(syslog_replication_deliver_alert_log())->toBe(0)
		->and($GLOBALS['alert_log']['logged'])->toHaveCount(1);

	$GLOBALS['alert_log']['refuse'] = [];

	expect(syslog_replication_deliver_alert_log())->toBe(2)
		->and($GLOBALS['alert_log']['status']['alert_log_sent_seq'])->toBe('3')
		->and($GLOBALS['alert_log']['status']['alert_log_failed'])->toBe('0')
		->and($GLOBALS['alert_log']['logged'][1])->toContain('NOTE');
});

it('starts again from the first alarm when the remote alarm table was recreated', function () {
	central_alert_log_fixture([central_alert_log_alarm(1), central_alert_log_alarm(2)], 50);
	// A cursor saved before its alarm's time was kept.
	unset($GLOBALS['alert_log']['status']['alert_log_sent_time']);

	expect(syslog_replication_deliver_alert_log())->toBe(2)
		->and($GLOBALS['alert_log']['status']['alert_log_sent_seq'])->toBe('2')
		->and($GLOBALS['alert_log']['status']['alert_log_sent_time'])->toBe('1765000002');
});

it('starts again from the first alarm when a recreated table has already passed the cursor', function () {
	// Alarm 2 was sent before the table was recreated; the new alarms 1 to 3 are later.
	$recreated = array_map(fn ($seq) => ['logtime_epoch' => 1766000000 + $seq] + central_alert_log_alarm($seq), [1, 2, 3]);

	central_alert_log_fixture($recreated, 2, true, 1765000002);

	expect(syslog_replication_deliver_alert_log())->toBe(3)
		->and(array_column($GLOBALS['alert_log']['main'], 10))->toBe([1, 2, 3])
		->and($GLOBALS['alert_log']['status']['alert_log_sent_time'])->toBe('1766000003');
});

it('does not let alarms copied from remote collectors hold back a re-alert', function (string $hostname, string $host_filter) {
	syslog_test_reset_globals();
	syslog_load_plugin_source('includes/functions.php');

	// The main collector's own threshold alarm on one error message.
	$GLOBALS['config'] = ['poller_id' => 1, 'base_path' => dirname(__DIR__) . '/Fixtures/threshold_notifications'] + $GLOBALS['config'];
	$fields = ['textField' => 'message', 'hostField' => 'host', 'programField' => 'program', 'facilityField' => 'facility_id', 'priorityField' => 'priority_id'];

	foreach (['syslogdb_default' => 'syslogdb', 'severities' => [3 => 'Error'], 'syslog_levels' => [3 => 'Error'],
		'syslog_facilities' => [1 => 'User'], 'syslog_incoming_config' => $fields] as $name => $value) {
		$GLOBALS[$name] = $value;
	}

	test_override('read_config_option', static fn ($key) => $key === 'poller_interval' ? 60 : '');
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [['seq' => 1, 'host' => 'sw1', 'message' => 'error', 'logtime' => '2026-01-01 00:00:00', 'priority_id' => 3, 'facility_id' => 1]]);
	test_override('sql_save', static fn () => 1);

	$checks = [];
	test_override('syslog_db_fetch_cell_prepared', function ($sql) use (&$checks) {
		if (str_contains($sql, 'FROM syslog_logs')) {
			$checks[] = $sql;

			return 1;
		}

		return 0;
	});

	$mailed = 0;
	test_override('mailer', function () use (&$mailed) {
		$mailed++;

		return '';
	});

	$rule = [
		'id' => 37, 'name' => 'Rule 37', 'type' => 'sql', 'message' => 'error',
		'method' => 1, 'num' => 1, 'level' => 0, 'threshold_window' => 0,
		'maintenance_mode' => 'disabled', 'email' => 'ops@example.com', 'notify' => 0,
		'repeat_alert' => 60, 'command' => '', 'severity' => 3, 'body' => '',
		'ticket' => '', 'open_ticket' => '', 'date' => 1,
	];

	syslog_process_alert($rule, 'SELECT * FROM syslog_incoming', [], 1, $hostname);

	expect($checks)->toHaveCount(1)
		->and($checks[0])->toContain($host_filter)->toContain('AND replication_source_event_id IS NULL')
		->and($mailed)->toBe(0);
})->with([
	'one host'   => ['sw1', 'AND host = ?'],
	'the system' => ['', 'AND host = "system"'],
]);
