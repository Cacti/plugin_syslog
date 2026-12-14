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

function replication_batch_size_option(string $value): void {
	test_override('read_config_option', fn ($name) => match ($name) {
		'syslog_remote_enabled'         => 'on',
		'syslog_replication_batch_size' => $value,
		default                         => '',
	});
}

it('falls back to the default batch size for missing or unlisted values', function (string $value) {
	replication_batch_size_option($value);
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_batch_size())->toBe(SYSLOG_REPLICATION_BATCH_SIZE);
})->with(['', '0', '-5', '99', '100000', 'abc']);

it('uses the selected batch size', function () {
	replication_batch_size_option('2500');
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_batch_size())->toBe(2500);
});

it('limits each online delivery to the selected batch size', function () {
	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'recovery'];
	$GLOBALS['database_default'] = 'main_syslog';
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslog_cnn'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'remote_syslog';
	$outbox_sql = '';

	replication_batch_size_option('1000');
	test_override('syslog_db_fetch_assoc', function ($sql) use (&$outbox_sql) {
		$outbox_sql = $sql;

		return [];
	});
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_deliver_online())->toBe(0)
		->and($outbox_sql)->toContain('syslog_replication_output')
		->toEndWith('LIMIT 1000');
});
