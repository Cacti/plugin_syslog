<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../regression/support/test_database.php';

if (!function_exists('is_device_allowed')) {
	function is_device_allowed($device_id, $user_id = 0) {
		return $user_id === 25 && $device_id === 42;
	}
}

/** Open isolated Cacti and Syslog connections with real prepared statements. */
function syslog_api_test_database(object $test, bool $shared): void {
	syslog_load_plugin_source('includes/api.php');
	$dsn = getenv('SYSLOG_TEST_MYSQL_DSN');

	if (!$dsn) {
		throw new RuntimeException('A disposable database is required for the API database test.');
	}

	$open = static fn () => new PDO($dsn, 'root', getenv('SYSLOG_TEST_MYSQL_PASSWORD'), [
		PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		PDO::ATTR_EMULATE_PREPARES   => false
	]);
	$test->core  = $open();
	$test->db    = $shared ? $test->core : $open();
	$test->name  = 'syslog_api_' . bin2hex(random_bytes(4));
	$test->store = $shared ? $test->name : $test->name . '_store';
	test_database($test->core, 'CREATE DATABASE', $test->name);
	test_database($test->core, 'USE', $test->name);

	if (!$shared) {
		test_database($test->db, 'CREATE DATABASE', $test->store);
		test_database($test->db, 'USE', $test->store);
	}

	$test->core->exec('CREATE TABLE host(id INT PRIMARY KEY, hostname VARCHAR(64), description VARCHAR(64), poller_id INT)');
	$test->core->exec("INSERT INTO host VALUES (42, 'edge', 'Edge Router', 3), (43, 'db', 'Database', 3)");
	$test->db->exec("SET time_zone = '+00:00'");
	$test->db->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_DATE'");
	$test->db->exec('CREATE TABLE syslog_hosts(host_id INT PRIMARY KEY, host VARCHAR(64))');
	$test->db->exec('CREATE TABLE syslog_programs(program_id INT PRIMARY KEY, program VARCHAR(40))');
	$test->db->exec("INSERT INTO syslog_hosts VALUES (1,'edge'), (2,'Edge Router'), (3,'db')");
	$test->db->exec("INSERT INTO syslog_programs VALUES (1,'cron'), (2,'worker')");
	$test->db->exec('CREATE TABLE syslog_threshold_messages(source_poller_id INT, source_event_id BIGINT, breach_key CHAR(40))');
	$test->db->exec('CREATE TABLE syslog_threshold_state(source_poller_id INT, alert_id INT, breach_key CHAR(40), breached_at INT, last_match INT, expires_at INT)');
	$test->db->exec("CREATE TABLE syslog(seq BIGINT UNSIGNED NOT NULL, logtime DATETIME(6) NOT NULL, host_id INT, program_id INT,
		facility_id INT, priority_id INT, message TEXT, message_digest CHAR(32) DEFAULT '',
		replication_source_poller_id INT DEFAULT 3, replication_source_event_id BIGINT,
		PRIMARY KEY (seq,logtime)) ENGINE=InnoDB PARTITION BY RANGE COLUMNS(logtime) (
			PARTITION before_day VALUES LESS THAN ('2026-11-01 00:00:00'),
			PARTITION after_day VALUES LESS THAN (MAXVALUE))");
	$test->db->exec('CREATE TABLE syslog_removed LIKE syslog');
	$test->db->exec('CREATE TABLE syslog_incoming(seq BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, logtime DATETIME(6), host VARCHAR(64),
		program VARCHAR(40), facility_id INT, priority_id INT, message TEXT NOT NULL, status INT DEFAULT 0) ENGINE=InnoDB');
	$test->db->exec('CREATE TABLE syslog_status(name VARCHAR(64) PRIMARY KEY, value TEXT NOT NULL, updated INT DEFAULT 0) ENGINE=InnoDB');
	$test->db->exec("INSERT INTO syslog(seq,logtime,host_id,program_id,facility_id,priority_id,message,replication_source_event_id) VALUES
		(1,'2026-10-31 23:59:59',1,1,1,3,'same',1),(2,'2026-11-01 00:00:00',1,1,1,3,'same',2),
		(3,'2026-11-01 00:00:00',2,2,2,2,'other',3),(4,'2026-11-01 00:00:01',3,1,1,3,'hidden',4),
		(5,'2026-11-01 00:00:02',1,1,1,3,'late',5)");
	$test->db->exec("INSERT INTO syslog_incoming(logtime,host,program,facility_id,priority_id,message)
		VALUES ('2026-11-01 00:00:00','edge','cron',1,3,'pending')");

	test_override('api_plugin_is_enabled', static fn ($plugin) => $plugin === 'example');
	$GLOBALS['syslog_cnn']             = $test->db;
	$GLOBALS['syslogdb_default']       = $test->store;
	$GLOBALS['syslog_incoming_config'] = [];
	$GLOBALS['config']['poller_id']    = 3;
	syslog_load_plugin_source('includes/api/Schema.php');
	test_override('syslog_db_execute', static fn ($sql) => $test->db->exec($sql) !== false);
	expect(syslog_create_api_tables())->toBeTrue();
	$test->context                     = ['user_id' => 25, 'source' => 'poller', 'poller_id' => 3];
	$test->filter                      = ['device_id' => 42, 'since' => strtotime('2026-10-31 23:59:59 UTC'), 'until' => strtotime('2026-11-01 00:00:02 UTC')];
	$read                              = static function (PDO $db, string $sql, array $params = []) {
		$stmt = $db->prepare($sql);
		$stmt->execute($params);

		return $stmt->fetchAll();
	};
	test_override('db_fetch_assoc_prepared', fn ($sql, $params) => $read($test->core, $sql, $params));
	test_override('syslog_db_fetch_assoc_prepared', fn ($sql, $params) => $read($test->db, $sql, $params));
	test_override('syslog_db_fetch_assoc', fn ($sql) => $read($test->db, $sql));
	$connection = $test->db;
	$affected   = 0;
	test_override('syslog_db_execute_prepared', static function ($sql, $params) use ($connection, &$affected) {
		$stmt = $connection->prepare($sql);

		if (!$stmt || !$stmt->execute($params)) {
			return false;
		}

		$affected = $stmt->rowCount();

		return true;
	});
	test_override('syslog_db_affected_rows', static function () use (&$affected) {
		return $affected;
	});
	test_override('db_fetch_cell_prepared', static fn () => 1);
	test_override('is_realm_allowed', static fn ($realm, $actor) => $actor === 25);
	test_override('read_config_option', static fn ($name) => ['auth_method' => 1, 'syslog_retention' => '0', 'syslog_alert_retention' => '30'][$name] ?? '');
	test_override('syslog_db_table_exists', static fn () => true);
	test_override('syslog_db_column_exists', static fn () => true);
}

afterEach(function () {
	if (isset($this->store)) {
		if ($this->db->inTransaction()) {
			$this->db->rollBack();
		}

		test_database($this->core, 'DROP DATABASE IF EXISTS', $this->store);
		test_database($this->core, 'DROP DATABASE IF EXISTS', $this->name);
	}
	unset($GLOBALS['syslog_cnn'], $GLOBALS['syslogdb_default'], $GLOBALS['syslog_incoming_config']);
	syslog_test_reset_globals();
});

it('matches the viewer on both sides of midnight without exposing pending messages', function (bool $shared) {
	global $sql_where;

	syslog_api_test_database($this, $shared);

	$viewer  = syslog_test_extract_function('syslog.php', 'get_syslog_messages');
	$filters = [
		'page'     => 1, 'date1' => '2026-10-31 23:59:59', 'date2' => '2026-11-01 00:00:01.999999',
		'eprogram' => '-1', 'efacility' => '-1', 'epriority' => '-1', 'removal' => '-1'
	];
	test_override('get_order_string', static fn () => ' ORDER BY logtime DESC, seq DESC');
	test_override('api_plugin_hook_function', static fn ($name, $value) => $name === 'syslog_sqlwhere' ? $value . ' AND syslog.host_id IN (1,2)' : $value);
	$sql_where = '';

	foreach ([false, true] as $grouped) {
		$GLOBALS['request'] = ['grouping' => $grouped ? '1' : '0'] + $filters;
		$expected           = $viewer($sql_where, 100, 'syslog');
		$GLOBALS['request'] = [];
		$actual             = SyslogMessageApi::search($this->context, ['grouped' => $grouped] + $this->filter)['rows'];
		expect(array_column($expected, 'seq'))->toEqual($grouped ? [3, 1] : [3, 2, 1])
			->and(array_column($actual, 'seq'))->toEqual(array_column($expected, 'seq'))
			->and(array_column($actual, 'message'))->toBe(array_column($expected, 'message'))
			->and(array_column($actual, 'occurrence_count'))->toEqual(array_column($expected, 'occurrence_count'));
	}

	$GLOBALS['request'] = ['rfilter' => '^same$', 'grouping' => '0'] + $filters;
	expect(array_column($viewer($sql_where, 100, 'syslog'), 'seq'))->toEqual([2, 1]);
	$GLOBALS['request'] = [];

	expect(SyslogMessageApi::count($this->context, $this->filter))->toBe(3)
		->and(array_column(SyslogDeviceApi::programs($this->context, 42, $this->filter['since'], $this->filter['until']), 'occurrence_count'))->toBe([2, 1])
		->and(SyslogMessageApi::get($this->context, $this->filter, '3')['message'])->toBe('other');
	// Exercise the documented CLI example with a fixed clock and an exclusive end.
	$context = ['user_id' => 25, 'source' => 'cli'];
	$filter  = $this->filter + ['severity' => ['error', 'critical']];
	$page    = SyslogMessageApi::search($context, $filter + ['limit' => 50]);
	expect(array_column($page['rows'], 'seq'))->toEqual([3, 2, 1])
		->and(SyslogMessageApi::count($context, $filter))->toBe(3)
		->and(array_column(SyslogMessageApi::aggregate($context, $filter, 'program'), 'occurrence_count'))->toEqual([2, 1]);

	$retention = SyslogRetentionApi::get($this->context);
	$main      = array_filter($retention['storage'], static fn ($row) => $row['TABLE_NAME'] === 'syslog');
	expect(array_column($main, 'PARTITION_NAME'))->toBe(['before_day', 'after_day'])
		->and($retention['messages'])->toBe(['days' => 0, 'indefinite' => true])
		->and($retention['alerts'])->toBe(['days' => 30, 'indefinite' => false]);
})->with(['shared' => true, 'dedicated' => false]);

it('keeps accepted records durable and retries independent of queue pressure', function () {
	syslog_api_test_database($this, false);
	$this->db->exec("INSERT INTO syslog_api_providers VALUES ('example',25,501)");
	$row     = ['device_id' => 42, 'timestamp' => 1700000000, 'facility_id' => 3, 'priority_id' => 4, 'message' => 'scheduled', 'program' => 'cron'];
	$records = array_map(static fn ($i) => $row + ['id' => "msg-$i"], range(1, 500));
	$submit  = fn ($records) => SyslogIngestionApi::submit($this->context, 'example', $records);
	$before  = $this->db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
	$results = $submit($records);
	$after   = $this->db->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
	$next    = $row + ['id' => 'new'];
	expect(array_count_values(array_column($results, 'status')))->toBe(['accepted' => 500])
		->and(array_column($submit([$records[0], [], $next]), 'status'))->toBe(['duplicate', 'INVALID_ARGUMENT', 'BACKPRESSURE'])
		->and($this->db->query('SELECT COUNT(*) FROM syslog_incoming')->fetchColumn())->toBe(501);
	$this->db->exec('DELETE FROM syslog_incoming');
	expect(syslog_create_api_tables())->toBeTrue();
	expect($submit([$next])[0]['status'])->toBe('accepted')
		->and($submit([$records[0]])[0]['seq'])->toBe($results[0]['seq'])
		->and($this->db->query('SELECT COUNT(*) FROM syslog_api_receipts')->fetchColumn())->toBe(501);
	$this->db->exec("CREATE TRIGGER reject_receipt BEFORE INSERT ON syslog_api_receipts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Failed receipt'");
	expect(fn () => $submit([$row + ['id' => 'rollback']]))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and($this->db->query('SELECT COUNT(*) FROM syslog_incoming')->fetchColumn())->toBe(1)
		->and($this->db->inTransaction())->toBeFalse();
	$this->db->exec('DROP TRIGGER reject_receipt');
	expect($submit([$row + ['id' => 'rollback']])[0]['status'])->toBe('accepted')
		->and($after - $before)->toBeLessThan(520);

	// A legacy queue with no rollback support must be left untouched.
	$this->db->exec('ALTER TABLE syslog_incoming ENGINE=MyISAM');
	$example = $row + ['id' => 'event-42'];
	expect(fn () => $submit([$example]))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and($this->db->query('SELECT COUNT(*) FROM syslog_incoming')->fetchColumn())->toBe(2);
	$this->db->exec('ALTER TABLE syslog_incoming ENGINE=InnoDB');
	expect($submit([$example])[0]['status'])->toBe('accepted')
		->and($submit([$example])[0]['status'])->toBe('duplicate');
});

it('distinguishes two instants in a repeated hour and recognizes retries across zones', function () {
	syslog_api_test_database($this, false);
	$this->db->exec("INSERT INTO syslog_api_providers VALUES ('example',25,4)");
	$record = ['device_id' => 42, 'id' => 'fall-back', 'facility_id' => 3, 'priority_id' => 4, 'message' => 'scheduled', 'program' => 'cron'];
	$submit = fn ($time) => SyslogIngestionApi::submit($this->context, 'example', [['timestamp' => $time] + $record])[0];
	$before = date_default_timezone_get();

	try {
		// 01:30 EDT and 01:30 EST are an hour apart on 3 November 2024.
		date_default_timezone_set('America/New_York');
		$first = $submit(1730611800);
		expect($first['status'])->toBe('accepted')
			->and($submit(1730615400)['status'])->toBe('CONFLICT');
		date_default_timezone_set('Asia/Kathmandu');
		expect($submit(1730611800))->toBe(array_replace($first, ['status' => 'duplicate']));
		$this->core->exec("UPDATE host SET hostname='edge-new' WHERE id=42");
		expect($submit(1730611800))->toBe(array_replace($first, ['status' => 'duplicate']))
			->and($this->db->query('SELECT COUNT(*) FROM syslog_api_receipts')->fetchColumn())->toBe(1)
			->and($this->db->query('SELECT COUNT(*) FROM syslog_incoming')->fetchColumn())->toBe(2);
	} finally {
		date_default_timezone_set($before);
	}
});

it('uses pending and finalized sources separately and delivers one transition per episode', function () {
	syslog_api_test_database($this, true);
	$now = time();
	$this->db->exec("INSERT INTO syslog_threshold_state VALUES (3, 5, 'episode', $now, $now, $now + 60)");
	$this->db->exec("INSERT INTO syslog_threshold_messages VALUES (3,1,'episode'), (3,4,'episode')");
	$context  = $this->context;
	$document = ['version' => 1, 'conditions' => [
		['field' => 'message', 'operator' => '=', 'value' => 'pending', 'join' => 'AND', 'negative' => false]
	]];
	$events = [];
	test_override('api_plugin_hook_function', static function ($name, $payload) use (&$events) {
		$events[$name] = $payload['event_id'];

		return $payload;
	});

	// Reject writes during every preview, including changes to the live rule and queue.
	$this->db->exec('START TRANSACTION READ ONLY');

	foreach (['alert', 'removal'] as $type) {
		expect(SyslogRuleApi::preview($context, 42, $type, $document)['count'])->toBe(1);
	}
	$document['conditions'][0]['value'] = 'same';
	expect(SyslogReportApi::preview($context, 42, $document)['count'])->toBe(2)
		->and($events)->toBe([])
		->and($this->db->query('SELECT COUNT(*) FROM syslog_incoming')->fetchColumn())->toBe(1)
		->and($this->db->query('SELECT COUNT(*) FROM syslog')->fetchColumn())->toBe(5)
		->and($this->db->query('SELECT last_match FROM syslog_threshold_state')->fetchColumn())->toBe($now);
	$this->db->exec('COMMIT');
	expect(SyslogAlertApi::getActive($context, 42))->toHaveCount(1)
		->and(array_column(SyslogAlertApi::messages($context, 42, 3, 'episode'), 'seq'))->toBe([1])
		->and(SyslogAlertApi::observe($context, 42))->toHaveCount(1)
		->and(SyslogAlertApi::observe($context, 42))->toBe([]);
	$this->db->exec('UPDATE syslog_threshold_state SET expires_at=0');
	expect(SyslogAlertApi::observe($context, 42))->toHaveCount(1)
		->and(SyslogAlertApi::observe($context, 42))->toBe([])
		->and(array_keys($events))->toBe(['syslog_alert_triggered', 'syslog_alert_recovered'])
		->and(SyslogAlertApi::history($context, 42, $now, time() + 1))->toHaveCount(2);
	$history = array_column(SyslogAlertApi::history($context, 42, $now, time() + 1), 'event_id', 'action');
	expect($history['triggered'])->toBe($events['syslog_alert_triggered'])
		->and($history['recovered'])->toBe($events['syslog_alert_recovered']);
	$ids = array_values($history);
	expect(array_column(SyslogAlertApi::history($context, 42, $now, time() + 1, $ids[0]), 'event_id'))->toBe([$ids[1]])
		->and(SyslogAlertApi::history($context, 42, $now, time() + 1, $ids[1]))->toBeEmpty();
});

it('retains the last observation without returning stale measurements during an outage', function () {
	syslog_api_test_database($this, false);
	$end = time() - 1;
	$this->db->exec('DELETE FROM syslog_incoming');
	$this->db->exec("INSERT INTO syslog_status(name,value) VALUES ('last_end_time',$end),('last_record_count',0),('polling_runtime_last','0.2')");
	$context = $this->context;
	$health  = fn () => SyslogCollectorApi::getHealth($context, 3);
	expect($health()['status'])->toBe('current')->and($health()['pending'])->toBe(0)->and($health()['messages_per_second'])->toBe(0.0);
	$this->db->exec('DROP TABLE syslog, syslog_incoming');
	expect(fn () => SyslogMessageApi::search($context, $this->filter))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(fn () => SyslogMessageApi::count($context, $this->filter))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(fn () => SyslogMessageApi::aggregate($context, $this->filter, 'program'))->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and($health()['status'])->toBe('unavailable')
		->and($health()['pending'])->toBeNull()
		->and($health()['last_end'])->toBe($end);
});
