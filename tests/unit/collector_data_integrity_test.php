<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Opt in with the same disposable MySQL or MariaDB server as tests/regression.
 * Every test owns its randomly named database. Never use the configured database.
 */
beforeEach(function () {
	$dsn = getenv('SYSLOG_TEST_MYSQL_DSN');

	if (!$dsn) {
		$this->markTestSkipped('Set SYSLOG_TEST_MYSQL_DSN for a disposable database server.');
	}

	require_once dirname(__DIR__) . '/regression/support/test_database.php';
	syslog_load_plugin_source('includes/functions.php');
	$db = new PDO($dsn, 'root', getenv('SYSLOG_TEST_MYSQL_PASSWORD') ?: '', [
		PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false
	]);
	$name = 'syslog_review_' . bin2hex(random_bytes(4));
	test_database($db, 'CREATE DATABASE', $name);
	$GLOBALS['collector_previous_db'] = $GLOBALS['syslogdb_default'] ?? null;
	$GLOBALS['syslogdb_default'] = $name;
	$GLOBALS['collector_test_db'] = $db;
	$GLOBALS['config']['poller_id'] = 1;
	test_database($db, 'USE', $name);
	$db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
	$db->exec("SET time_zone = '+00:00'");

	$affected = 0;
	$execute = static function ($sql, $params = []) use ($db, &$affected) {
		if (str_contains($sql, 'syslog_status') || str_starts_with($sql, 'OPTIMIZE TABLE')) {
			return true;
		}

		if (!is_array($params) || !$params) {
			$affected = $db->exec($sql);

			return $affected !== false;
		}

		$stmt = $db->prepare($sql);
		$ok = $stmt->execute($params);
		$affected = $stmt->rowCount();

		return $ok;
	};
	test_override('syslog_db_execute_prepared', $execute);
	test_override('syslog_db_execute', $execute);
	test_override('db_affected_rows', static function () use (&$affected) { return $affected; });
	test_override('syslog_db_fetch_assoc_prepared', static function ($sql, $params) use ($db) {
		try {
			$stmt = $db->prepare($sql);
			$stmt->execute($params);

			return $stmt->fetchAll(PDO::FETCH_ASSOC);
		} catch (PDOException $e) {
			if ($e->getCode() === '42S22') {
				return false;
			}

			throw $e;
		}
	});
	test_override('syslog_db_fetch_row_prepared', static fn($sql, $params) => syslog_db_fetch_assoc_prepared($sql, $params)[0] ?? []);
});

afterEach(function () {
	if (isset($GLOBALS['collector_test_db'])) {
		test_database($GLOBALS['collector_test_db'], 'DROP DATABASE IF EXISTS', $GLOBALS['syslogdb_default']);
		$GLOBALS['syslogdb_default'] = $GLOBALS['collector_previous_db'];
		unset($GLOBALS['collector_test_db'], $GLOBALS['collector_previous_db']);
	}

	syslog_test_reset_globals();
});

it('retains messages, references and alerts according to independent windows', function (int $days, int $alerts) {
	$db = $GLOBALS['collector_test_db'];
	test_override('read_config_option', static fn($key) => ['syslog_retention' => $days, 'syslog_alert_retention' => $alerts][$key] ?? '');
	$tables = ['syslog', 'syslog_removed', 'syslog_logs', 'syslog_hosts', 'syslog_programs', 'syslog_host_facilities'];

	foreach ($tables as $index => $table) {
		$column = $index < 3 ? 'logtime' : 'last_updated';
		$db->exec("CREATE TABLE $table ($column DATETIME)");
		$db->exec("INSERT INTO $table VALUES (NOW()), (NOW() - INTERVAL 12 DAY), (NOW() - INTERVAL 42 DAY)");
	}

	syslog_traditional_manage();
	syslog_postprocess_tables();

	foreach ($tables as $table) {
		$window = $table === 'syslog_logs' ? $alerts : $days;
		expect((int) $db->query("SELECT COUNT(*) FROM $table")->fetchColumn())->toBe([0 => 3, 7 => 1, 30 => 2][$window], $table);
	}
})->with([[0, 7], [7, 0], [30, 7], [0, 0]]);

it('archives missing references once and retains the program on historical moves', function (string $type) {
	$db = $GLOBALS['collector_test_db'];
	$db->exec('CREATE TABLE syslog_hosts (host_id INT AUTO_INCREMENT PRIMARY KEY, host VARCHAR(64) NOT NULL UNIQUE, last_updated DATETIME)');
	$db->exec('CREATE TABLE syslog_programs (program_id INT AUTO_INCREMENT PRIMARY KEY, program VARCHAR(64) NOT NULL UNIQUE, last_updated DATETIME)');
	$db->exec('CREATE TABLE syslog_host_facilities (host_id INT, facility_id INT NOT NULL, last_updated DATETIME, PRIMARY KEY(host_id,facility_id))');
	$db->exec('CREATE TABLE syslog_incoming (seq BIGINT PRIMARY KEY, status TINYINT, logtime TIMESTAMP, host VARCHAR(64), program VARCHAR(64), message TEXT, priority_id INT, facility_id INT, threshold_breached TINYINT)');
	$db->exec('CREATE TABLE syslog (seq BIGINT PRIMARY KEY AUTO_INCREMENT, logtime TIMESTAMP, priority_id INT, facility_id INT, program_id INT NOT NULL, host_id INT NOT NULL, message TEXT, message_digest CHAR(32), threshold_breached TINYINT, replication_source_poller_id INT, replication_source_event_id BIGINT)');
	$db->exec('CREATE TABLE syslog_removed LIKE syslog');
	$db->exec("INSERT INTO syslog_incoming VALUES (1,1,NOW(),NULL,'worker','move',3,1,0), (2,2,NOW(),'router',NULL,'keep',3,NULL,0), (3,1,NOW(),NULL,NULL,'late',1,1,0)");

	expect(syslog_normalize_reference_tables(2))->toBeTrue()
		->and(syslog_incoming_to_syslog(2)['moved'])->toBe(2)
		->and(syslog_incoming_to_syslog(2)['moved'])->toBe(0)
		->and($db->query('SELECT seq FROM syslog_incoming WHERE host IS NULL AND program IS NULL')->fetchAll(PDO::FETCH_COLUMN))->toBe([3]);

	$filter = json_encode(['version' => 1, 'conditions' => [
		['join' => 'AND', 'negative' => false, 'field' => 'message', 'operator' => 'contains', 'value' => 'move']
	]]);
	$rule = ['name' => 'Move', 'type' => $type, 'method' => 'trans', 'message' => $type === 'filter' ? $filter : 'worker'];
	$invalid = ['name' => 'Invalid', 'type' => 'filter', 'method' => 'trans', 'message' => '{'];
	test_override('syslog_db_fetch_assoc', static fn($sql) => str_contains($sql, 'syslog_remove') ? [$invalid, $rule] : []);

	expect(syslog_manage_items('syslog', 'syslog_removed')['xferred'])->toBe(1)
		->and($db->query('SELECT program FROM syslog_removed JOIN syslog_programs USING(program_id)')->fetchColumn())->toBe('worker')
		->and($db->query('SELECT program FROM syslog JOIN syslog_programs USING(program_id)')->fetchColumn())->toBe('unknown');
})->with(['filter', 'program']);

it('prevents online delivery from acquiring a live recovery lease', function () {
	syslog_load_plugin_source('includes/schema.php');
	$db = $GLOBALS['collector_test_db'];
	$GLOBALS['config']['poller_id'] = 2;
	$GLOBALS['config']['connection'] = 'online';
	$GLOBALS['remote_db_cnn_id'] = new stdClass();
	test_override('read_config_option', static fn($key) => $key === 'syslog_remote_enabled' ? 'on' : '');
	test_override('syslog_db_fetch_cell', static fn($sql) => $db->query($sql)->fetchColumn());

	try {
		syslog_create_replication_recovery_table();
		expect(syslog_replication_recovery_acquire('first'))->toBeTrue()
			->and(syslog_replication_recovery_acquire('second'))->toBeFalse()
			->and(syslog_replication_recovery_heartbeat('second'))->toBeFalse()
			->and(syslog_replication_recovery_heartbeat('first'))->toBeTrue();
		syslog_replication_recovery_release('first');
		expect(syslog_replication_recovery_acquire('second'))->toBeTrue();
	} finally {
		unset($GLOBALS['remote_db_cnn_id']);
	}
});

it('stops reference updates at the first failed write', function (int $failure) {
	$writes = 0;
	test_override('read_config_option', static fn() => '');
	test_override('syslog_db_execute_prepared', static function ($sql, $params) use (&$writes, $failure) {
		expect($params)->toBe([17]);

		return ++$writes !== $failure;
	});

	expect(syslog_update_reference_tables(17))->toBeFalse()
		->and($writes)->toBe($failure);
})->with([1, 2, 3, 4]);

it('stops the cycle on a failed reference write and keeps normalized names stable on retry', function () {
	test_override('syslog_db_execute_prepared', static fn() => false);
	expect(syslog_normalize_reference_tables(3))->toBeFalse();

	$updates = [];
	test_override('read_config_option', static fn($key) => in_array($key, ['syslog_resolve_hostname', 'syslog_no_dns'], true) ? 'on' : '');
	test_override('syslog_db_fetch_assoc_prepared', static fn() => [['host' => 'unresolved-router'], ['host' => 'unknown']]);
	test_override('syslog_db_execute_prepared', static function ($sql, $params) use (&$updates) {
		$updates[] = $params;

		return true;
	});

	syslog_resolve_incoming_hosts(3);
	expect($updates)->toBe([]);
});

it('holds the delivery lease only around the online batch', function () {
	$source = plugin_test_read_source('syslog_process.php');
	$acquire = strpos($source, 'if (syslog_replication_recovery_acquire($token))');
	$deliver = strpos($source, 'syslog_replication_deliver_online()');
	$release = strpos($source, 'syslog_replication_recovery_release($token)');
	expect($acquire)->toBeInt()->toBeLessThan($deliver)
		->and($release)->toBeGreaterThan($deliver)->toBeLessThan(strpos($source, 'syslog_replication_deliver_alert_log()'))
		->and(substr($source, $deliver, $release - $deliver))->toContain('finally');
});
