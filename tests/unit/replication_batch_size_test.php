<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * One batch is delivered per poller cycle while the Main Collector is
 * reachable, so the batch size caps remote throughput and must be settable.
 */

function replication_batch_size_option(string $value, string $recovery_records = ''): void {
	test_override('read_config_option', fn ($name) => match ($name) {
		'syslog_remote_enabled'                       => 'on',
		'syslog_replication_batch_size'               => $value,
		'syslog_replication_recovery_records_per_run' => $recovery_records,
		'syslog_replication_recovery_batch_delay_ms'  => '0',
		default                                       => '',
	});
}

function replication_batch_size_online(): void {
	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'recovery'];
	$GLOBALS['database_default'] = 'main_syslog';
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslog_cnn'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'remote_syslog';
}

it('falls back to a 1000 record batch for missing or unlisted values', function (string $value) {
	replication_batch_size_option($value);
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_batch_size())->toBe(1000);
})->with(['', '0', '-5', '99', '100000', 'abc']);

it('offers the same 1000 record default on the settings page', function () {
	preg_match("/'syslog_replication_batch_size' => \\[.*?'default'\\s*=> '(\\d+)'/s", plugin_test_read_source('includes/settings.php'), $match);

	expect((int) ($match[1] ?? 0))->toBe(SYSLOG_REPLICATION_BATCH_SIZE)->toBe(1000);
});

it('lists the batch sizes the delivery accepts', function () {
	syslog_load_plugin_source('includes/settings.php');
	preg_match("/'syslog_replication_batch_size' => \\[.*?syslog_record_count_options\\((\\[[^\\]]*\\])\\)/s", plugin_test_read_source('includes/settings.php'), $match);
	$options = syslog_record_count_options(json_decode($match[1] ?? '[]', true));

	expect(array_keys($options))->toBe([100, 250, 500, 1000, 2500, 5000])
		->and($options[1000])->toBe('1000 Records');

	foreach (array_keys($options) as $records) {
		replication_batch_size_option((string) $records);
		syslog_load_plugin_source('includes/functions.php');

		expect(syslog_replication_batch_size())->toBe($records);
	}
});

it('uses the selected batch size', function () {
	replication_batch_size_option('2500');
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_batch_size())->toBe(2500);
});

it('limits each online delivery to the selected batch size and any smaller caller limit', function (int $limit, string $expected) {
	replication_batch_size_online();
	$outbox_sql = '';

	replication_batch_size_option('1000');
	test_override('syslog_db_fetch_assoc', function ($sql) use (&$outbox_sql) {
		$outbox_sql = $sql;

		return [];
	});
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_deliver_online($limit))->toBe(0)
		->and($outbox_sql)->toContain('syslog_replication_output')
		->toEndWith($expected);
})->with([
	'no caller limit'     => [0, 'LIMIT 1000'],
	'smaller limit'       => [300, 'LIMIT 300'],
	'larger limit'        => [5000, 'LIMIT 1000'],
]);

it('never sends more than the recovery budget when a batch is larger', function () {
	replication_batch_size_online();
	$lease_token = '';
	$outbox_sql = [];

	replication_batch_size_option('1000', '500');
	test_override('syslog_db_execute_prepared', function ($sql, $params) use (&$lease_token) {
		if (str_contains($sql, 'syslog_replication_recovery') && str_starts_with($sql, 'INSERT')) {
			$lease_token = (string) $params[0];
		}

		return true;
	});
	test_override('syslog_db_fetch_cell', function ($sql) use (&$lease_token) {
		return str_contains($sql, 'owner_token') ? $lease_token : '1';
	});
	test_override('syslog_db_fetch_assoc', function ($sql) use (&$outbox_sql) {
		$outbox_sql[] = $sql;

		return [];
	});
	test_override('db_affected_rows', fn () => 1);
	test_override('cacti_log', fn () => null);
	syslog_load_plugin_source('includes/functions.php');

	syslog_replication_recovery_run();

	expect($outbox_sql)->toHaveCount(1)
		->and($outbox_sql[0])->toEndWith('LIMIT 500');
});
