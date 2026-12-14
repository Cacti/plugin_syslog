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
function central_alert_log_fixture(array $alarms, int $sent = 0, bool $main_ready = true): void {
	$GLOBALS['config']           = ['poller_id' => 3, 'connection' => 'online'];
	$GLOBALS['database_default'] = 'main_syslog';
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'remote_syslog';
	$GLOBALS['alert_log']        = ['alarms' => $alarms, 'status' => ['alert_log_sent_seq' => (string) $sent], 'main' => [], 'refuse' => [], 'logged' => []];
	unset($GLOBALS['syslog_replication_connection_failed']);

	test_override('read_config_option', fn ($name) => $name === 'syslog_remote_enabled' ? 'on' : '');
	test_override('syslog_db_table_exists', fn () => true);
	test_override('db_fetch_cell_prepared', function ($sql, $params) use ($main_ready) {
		expect($sql)->toContain('information_schema.STATISTICS')->toContain('NON_UNIQUE = 0');
		expect($params)->toBe(['main_syslog', 'syslog_logs', 'replication_source']);

		return $main_ready ? 1 : 0;
	});
	test_override('syslog_db_fetch_cell', function ($sql) {
		if (str_contains($sql, 'MAX(seq)')) {
			return max(array_column($GLOBALS['alert_log']['alarms'], 'seq') ?: [0]);
		}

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

	expect(syslog_replication_deliver_alert_log())->toBe(0)
		->and($GLOBALS['alert_log']['status']['alert_log_sent_seq'])->toBe('0');

	expect(syslog_replication_deliver_alert_log())->toBe(2)
		->and($GLOBALS['alert_log']['status']['alert_log_sent_seq'])->toBe('2');
});

it('does not let alarms copied from remote collectors hold back a re-alert', function () {
	$source = file_get_contents(dirname(__DIR__, 2) . '/includes/functions.php');

	preg_match_all('/SELECT COUNT\(\*\)\s+FROM syslog_logs\s+WHERE alert_id = \?.*?\',/s', $source, $checks);

	expect($checks[0])->toHaveCount(2);

	foreach ($checks[0] as $check) {
		expect($check)->toContain('AND replication_source_event_id IS NULL');
	}
});
