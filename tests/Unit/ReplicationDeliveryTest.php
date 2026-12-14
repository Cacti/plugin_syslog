<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 */

it('delivers an exact remote outbox batch through the central receipt transaction', function () {
	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'recovery'];
	$GLOBALS['database_default'] = 'main_syslog';
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslog_cnn'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'remote_syslog';
	$calls = [];

	test_override('read_config_option', fn ($name) => $name === 'syslog_remote_enabled' ? 'on' : '');
	test_override('syslog_db_fetch_assoc', fn () => [[
		'source_poller_id' => 2, 'source_event_id' => 100, 'facility_id' => 16,
		'priority_id' => 6, 'program' => 'app', 'logtime' => '2026-09-25 12:00:00', 'logtime_epoch' => 1758801600,
		'host' => 'remote-host', 'message' => 'hello', 'disposition' => 'syslog',
	]]);
	test_override('db_execute', function ($sql) use (&$calls) { $calls[] = $sql; return true; });
	test_override('db_execute_prepared', function ($sql, $params) use (&$calls) { $calls[] = $sql; return true; });
	test_override('db_affected_rows', fn () => 1);

	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_deliver_online())->toBe(1)
		->and(implode("\n", $calls))->toContain('START TRANSACTION')
		->toContain('syslog_replication_receipts')
		->toContain('syslog_replication_collectors')
		->toContain('INSERT INTO `main_syslog`.`syslog`')
		->toContain('DELETE FROM `remote_syslog`.`syslog_replication_output`')
		->toContain('COMMIT');
});

it('returns an explicit transfer failure when outbox insertion fails', function () {
	$GLOBALS['config'] = ['poller_id' => 2];
	$GLOBALS['syslogdb_default'] = 'cacti';
	test_override('read_config_option', fn ($name) => $name === 'syslog_remote_enabled' ? 'on' : '');
	test_override('syslog_db_execute', fn () => true);
	test_override('syslog_db_execute_prepared', fn () => false);
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_incoming_to_syslog(100, 1, 100))->toBe([
		'moved' => 0,
		'stale' => 0,
		'success' => false
	]);
});

it('reads main collector remote receipt telemetry without scanning syslog history', function () {
	$GLOBALS['config'] = ['poller_id' => 1];
	$GLOBALS['syslogdb_default'] = 'cacti';
	$sql = '';
	$poller_sql = '';
	test_override('syslog_db_table_exists', fn ($table) => $table === 'syslog_replication_collectors');
	test_override('syslog_db_fetch_assoc', function ($statement) use (&$sql) { $sql = $statement; return [[
		'source_poller_id' => 2, 'last_batch_count' => 100, 'last_received' => 1758801600,
	]]; });
	test_override('db_fetch_assoc_prepared', function ($statement) use (&$poller_sql) { $poller_sql = $statement; return [['id' => 2, 'hostname' => 'remote-poller.example.com']]; });
	syslog_load_plugin_source('includes/functions.php');

	$collectors = syslog_replication_collector_status();

	expect($collectors)->toHaveCount(1)
		->and($collectors[0]['hostname'])->toBe('remote-poller.example.com')
		->and($sql)->toContain('syslog_replication_collectors')
		->not->toContain('poller AS p')
		->not->toContain('`.`syslog`')
		->and($poller_sql)->toContain('FROM poller');
});

it('returns no collectors instead of a TypeError when the receipt query fails', function () {
	$GLOBALS['config'] = ['poller_id' => 1];
	$GLOBALS['syslogdb_default'] = 'syslog_db';
	test_override('syslog_db_table_exists', fn () => true);
	test_override('syslog_db_fetch_assoc', fn () => false);
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_collector_status())->toBe([]);
});

it('keeps collectors listed when the poller hostname lookup fails', function () {
	$GLOBALS['config'] = ['poller_id' => 1];
	$GLOBALS['syslogdb_default'] = 'syslog_db';
	test_override('syslog_db_table_exists', fn () => true);
	test_override('syslog_db_fetch_assoc', fn () => [['source_poller_id' => 3, 'last_batch_count' => 5, 'last_received' => 1]]);
	test_override('db_fetch_assoc_prepared', fn () => false);
	syslog_load_plugin_source('includes/functions.php');

	$collectors = syslog_replication_collector_status();

	expect($collectors)->toHaveCount(1)->and($collectors[0]['hostname'])->toBeNull();
});

it('treats an unset poller ID as the Main Collector for receipt telemetry', function () {
	$GLOBALS['config'] = [];
	$GLOBALS['syslogdb_default'] = 'cacti';
	test_override('syslog_db_table_exists', fn ($table) => $table === 'syslog_replication_collectors');
	test_override('syslog_db_fetch_assoc', fn () => []);
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_collector_status())->toBe([]);
});

it('removes only temporary remote syslog copies after confirmed central delivery', function () {
	$GLOBALS['syslog_cnn'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'remote_syslog';
	$calls = [];

	test_override('read_config_option', fn () => '');
	test_override('syslog_db_execute_prepared', function ($sql) use (&$calls) { $calls[] = $sql; return true; });

	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_cleanup_local_history([[
		'source_poller_id' => 2, 'source_event_id' => 100, 'facility_id' => 16,
		'priority_id' => 6, 'program' => 'app', 'logtime_epoch' => 1758801600,
		'host' => 'remote-host', 'message' => 'hello', 'disposition' => 'syslog',
	]]))->toBeTrue()
		->and(implode("\n", $calls))->toContain('DELETE FROM `remote_syslog`.`syslog` WHERE')
		->toContain('replication_source_event_id');
});

it('keeps remote records locally only while Main Collector delivery is unavailable by default', function () {
	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'offline'];
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	test_override('read_config_option', fn ($name) => $name === 'syslog_remote_enabled' ? 'on' : '');
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_remote_store_records())->toBeFalse()
		->and(syslog_replication_should_retain_local_history())->toBeTrue();

	$GLOBALS['config']['connection'] = 'online';
	expect(syslog_replication_should_retain_local_history())->toBeFalse();
});

it('preserves remote history when the administrator enables Store Records', function () {
	$GLOBALS['syslogdb_default'] = 'remote_syslog';
	$calls = [];
	test_override('read_config_option', fn ($name) => $name === 'syslog_remote_store_records' ? 'on' : '');
	test_override('syslog_db_execute_prepared', function ($sql) use (&$calls) { $calls[] = $sql; return true; });
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_remote_store_records())->toBeTrue()
		->and(syslog_replication_cleanup_local_history([[
			'source_poller_id' => 2, 'source_event_id' => 100, 'disposition' => 'syslog',
		]]))->toBeTrue()
		->and($calls)->toBeEmpty();
});

it('treats an existing central receipt as an acknowledged retry without rearchiving', function () {
	$GLOBALS['syslogdb_default'] = 'cacti';
	$central = new stdClass();
	$sql = [];

	test_override('db_execute_prepared', function ($statement) use (&$sql) { $sql[] = $statement; return true; });
	test_override('db_affected_rows', fn () => 0);

	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_accept_central([
		'source_poller_id' => 2, 'source_event_id' => 100, 'disposition' => 'syslog',
		'facility_id' => 16, 'priority_id' => 6, 'program' => 'app',
		'host' => 'remote-host', 'logtime' => '2026-09-25 12:00:00', 'message' => 'hello',
	], $central, 'main_syslog'))->toBeTrue()
		->and(cacti_sizeof($sql))->toBe(1)
		->and($sql[0])->toContain('syslog_replication_receipts');
});

it('never enables central delivery on the Main Collector', function () {
	$GLOBALS['config'] = ['poller_id' => 1, 'connection' => 'online'];
	$GLOBALS['remote_db_cnn_id'] = new stdClass();

	test_override('read_config_option', fn () => 'on');
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_delivery_is_online())->toBeFalse();
});


it('derives Syslog delivery state from Main reachability and the durable outbox', function () {
	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'online'];
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'cacti';
	test_override('read_config_option', fn () => 'on');
	test_override('syslog_db_fetch_cell', fn () => '');
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_get_state())->toBe('online');

	test_override('syslog_db_fetch_cell', fn () => '1');
	expect(syslog_replication_get_state())->toBe('online');

	// Cacti recovery still has a usable Main connection; only Syslog's own
	// outbox decides whether this is Syslog recovery.
	$GLOBALS['config']['connection'] = 'recovery';
	expect(syslog_replication_get_state())->toBe('recovery');

	$GLOBALS['config']['connection'] = 'offline';
	expect(syslog_replication_get_state())->toBe('offline');
});

it('does not assign a synchronization state to Main or non-Syslog remote collectors', function () {
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['config'] = ['poller_id' => 1, 'connection' => 'online'];
	test_override('read_config_option', fn () => 'on');
	syslog_load_plugin_source('includes/functions.php');
	expect(syslog_replication_get_state())->toBeNull();

	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'online'];
	test_override('read_config_option', fn () => '');
	expect(syslog_replication_get_state())->toBeNull();
});

it('keeps the outbox untouched when central delivery is unavailable', function () {
	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'offline'];
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'cacti';
	$calls = [];
	test_override('read_config_option', fn () => 'on');
	test_override('syslog_db_execute_prepared', function ($sql) use (&$calls) { $calls[] = $sql; return true; });
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_deliver_online())->toBe(0)
		->and($calls)->toBeEmpty();
});


it('returns to offline state for this process when Main fails during recovery', function () {
	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'online'];
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslog_cnn'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'cacti';
	test_override('read_config_option', fn () => 'on');
	test_override('syslog_db_fetch_assoc', fn () => [[
		'source_poller_id' => 2, 'source_event_id' => 100, 'facility_id' => 16,
		'priority_id' => 6, 'program' => 'app', 'logtime' => '2026-09-25 12:00:00',
		'host' => 'remote-host', 'message' => 'hello', 'disposition' => 'syslog',
	]]);
	test_override('db_execute', fn ($sql) => $sql !== 'START TRANSACTION');
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_replication_deliver_online())->toBe(0)
		->and(syslog_replication_get_state())->toBe('offline');
});


it('uses an atomic, token-scoped expiring recovery lease', function () {
	syslog_load_plugin_source('includes/functions.php');
	$source = plugin_test_read_source('includes/functions.php');

	expect($source)->toContain('INSERT INTO `$syslogdb_default`.`syslog_replication_recovery`')
		->toContain('ON DUPLICATE KEY UPDATE')
		->toContain('heartbeat_at < ?')
		->toContain("WHERE name = 'recovery' AND owner_token = ?");
});
it('keeps recovery bounded and delegates batch delivery to the Phase 2 primitive', function () {
	syslog_load_plugin_source('includes/functions.php');
	$source = plugin_test_read_source('includes/functions.php');

	expect($source)->toContain('syslog_replication_recovery_records_per_run()')
		->toContain('syslog_replication_recovery_batch_delay_us()')
		->toContain('syslog_replication_deliver_online($records_budget - $accepted)')
		->toContain('UNIX_TIMESTAMP(logtime) AS logtime_epoch')
		->toContain('FROM_UNIXTIME(?)')
		->toContain('ORDER BY created_at ASC, source_poller_id ASC, source_event_id ASC');
});


it('returns on-demand operational replication telemetry without remote fan-out', function () {
	unset($GLOBALS['syslog_replication_connection_failed']);
	$GLOBALS['config'] = ['poller_id' => 2, 'connection' => 'recovery'];
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	$GLOBALS['syslogdb_default'] = 'cacti';
	test_override('read_config_option', fn () => 'on');
	test_override('syslog_db_fetch_row', function ($sql) {
		return str_contains($sql, 'replication_output') ? ['pending' => '12', 'oldest_pending' => '2026-09-25 10:00:00'] : [];
	});
	test_override('syslog_db_fetch_cell', fn () => '1');
	test_override('syslog_db_fetch_assoc', fn () => []);
	syslog_load_plugin_source('includes/functions.php');
	$telemetry = syslog_replication_operational_status();
	expect($telemetry['enabled'])->toBeTrue()->and($telemetry['state'])->toBe('recovery')->and($telemetry['pending'])->toBe(12);
});
