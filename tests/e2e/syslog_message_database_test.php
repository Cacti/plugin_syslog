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

/** Open the Cacti and Syslog databases on one shared connection or on two, with real prepared statements. */
function syslog_message_test_database(object $test, bool $shared): void {
	syslog_load_plugin_source('includes/functions.php');
	syslog_load_plugin_source('includes/SyslogMessage.php');
	$dsn = getenv('SYSLOG_TEST_MYSQL_DSN');

	if (!$dsn) {
		throw new RuntimeException('Set SYSLOG_TEST_MYSQL_DSN to a disposable database server.');
	}

	$open = static fn () => new PDO($dsn, 'root', getenv('SYSLOG_TEST_MYSQL_PASSWORD'), [
		PDO::ATTR_ERRMODE            => PDO::ERRMODE_SILENT,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
		PDO::ATTR_EMULATE_PREPARES   => false
	]);
	$test->core  = $open();
	$test->db    = $shared ? $test->core : $open();
	$test->name  = 'syslog_message_' . bin2hex(random_bytes(4));
	$test->store = $shared ? $test->name : $test->name . '_store';
	test_database($test->core, 'CREATE DATABASE', $test->name);
	test_database($test->core, 'USE', $test->name);

	if (!$shared) {
		test_database($test->db, 'CREATE DATABASE', $test->store);
		test_database($test->db, 'USE', $test->store);
	}

	$test->core->exec('CREATE TABLE host (id INT PRIMARY KEY, hostname VARCHAR(64), description VARCHAR(64))');
	$test->core->exec("INSERT INTO host VALUES (42, 'edge', 'Edge Router'), (43, 'db', 'Database')");
	$test->db->exec("SET time_zone = '+00:00'");
	$test->db->exec("SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_DATE'");
	$test->db->exec('CREATE TABLE syslog_hosts (host_id INT PRIMARY KEY, host VARCHAR(64))');
	$test->db->exec('CREATE TABLE syslog_programs (program_id INT PRIMARY KEY, program VARCHAR(40))');
	$test->db->exec("INSERT INTO syslog_hosts VALUES (1, 'edge'), (2, 'Edge Router'), (3, 'db')");
	$test->db->exec("INSERT INTO syslog_programs VALUES (1, 'cron'), (2, 'worker')");
	// The column type Syslog creates on each server
	$logtime = str_contains($test->db->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB') ? 'TIMESTAMP(3)' : 'TIMESTAMP';
	$test->db->exec("CREATE TABLE syslog (seq BIGINT UNSIGNED NOT NULL, logtime $logtime NOT NULL, host_id INT, program_id INT,
		facility_id INT, priority_id INT, message TEXT, PRIMARY KEY (seq, logtime)) ENGINE=InnoDB PARTITION BY RANGE (UNIX_TIMESTAMP(logtime)) (
			PARTITION before_day VALUES LESS THAN (UNIX_TIMESTAMP('2026-11-01 00:00:00')),
			PARTITION after_day VALUES LESS THAN MAXVALUE)");
	$test->db->exec('CREATE TABLE syslog_removed LIKE syslog');
	$test->db->exec("CREATE TABLE syslog_incoming (seq BIGINT UNSIGNED PRIMARY KEY, logtime $logtime NOT NULL, host VARCHAR(64), message TEXT)");
	$test->db->exec("INSERT INTO syslog VALUES
		(1, '2026-10-31 23:59:59', 1, 1, 1, 3, 'same'), (2, '2026-11-01 00:00:00', 1, 1, 1, 3, 'same'),
		(18446744073709551614, '2026-11-01 00:00:00', 2, 2, 2, 2, 'other'), (4, '2026-11-01 00:00:01', 3, 1, 1, 3, 'hidden'),
		(5, '2026-11-01 00:00:02', 1, 1, 1, 3, 'late'), (6, '2026-10-31 23:59:59.4', 1, 1, 1, 3, 'SAME')");
	$test->db->exec("INSERT INTO syslog_incoming VALUES (7, '2026-11-01 00:00:00', 'edge', 'pending')");

	$GLOBALS['syslog_cnn']       = $test->db;
	$GLOBALS['syslogdb_default'] = $test->store;

	$read = static function (PDO $db, string $sql, array $params) {
		$statement = $db->prepare($sql);

		return $statement && $statement->execute($params) ? $statement->fetchAll() : false;
	};
	test_override('db_fetch_assoc_prepared', fn ($sql, $params = []) => str_contains($sql, 'plugin_realms') ? [['id' => 1]] : $read($test->core, $sql, $params));
	test_override('syslog_db_fetch_assoc_prepared', fn ($sql, $params) => $read($test->db, $sql, $params));
	test_override('db_fetch_cell_prepared', static fn () => 1);
	test_override('is_realm_allowed', static fn ($realm, $user) => $user === 25);
	test_override('read_config_option', static fn () => 1);

	$test->request = [25, 42, strtotime('2026-10-31 23:59:59 UTC'), strtotime('2026-11-01 00:00:02 UTC')];
}

afterEach(function () {
	if (isset($this->store)) {
		test_database($this->core, 'DROP DATABASE IF EXISTS', $this->store);
		test_database($this->core, 'DROP DATABASE IF EXISTS', $this->name);
	}

	unset($GLOBALS['syslog_cnn'], $GLOBALS['syslogdb_default']);
	syslog_test_reset_globals();
});

it('searches and counts stored messages across a partition boundary', function (bool $shared) {
	syslog_message_test_database($this, $shared);
	$seen   = [];
	$cursor = null;

	do {
		$page = SyslogMessage::search(...[...$this->request, ['limit' => 1, 'cursor' => $cursor]]);
		expect($page->error)->toBeNull()->and($page->messages)->toHaveCount(1);
		$seen[] = $page->messages[0]['seq'];
		$cursor = $page->next_cursor;
	} while ($cursor !== null);

	// Newest first, then the highest sequence. The sequence does not fit a signed integer.
	expect($seen)->toBe(['18446744073709551614', '2', '6', '1'])
		->and(SyslogMessage::count(...$this->request)->count)->toBe(4)
		->and(SyslogMessage::count(...[...$this->request, ['severity' => ['critical'], 'program' => 'worker']])->count)->toBe(1)
		->and(SyslogMessage::count(...[...$this->request, ['removed' => true]])->count)->toBe(0);
})->with(['shared connection' => true, 'separate connections' => false]);

it('groups repeated messages but not ones that differ in case', function (bool $digest) {
	syslog_message_test_database($this, false);

	if ($digest) {
		// The first copy was stored before the column existed, so its digest is still empty.
		$this->db->exec('INSERT INTO syslog_removed SELECT * FROM syslog');
		$this->db->exec("ALTER TABLE syslog_removed ADD message_digest CHAR(32) NOT NULL DEFAULT ''");
		// Keep logtime: older MariaDB servers set the first TIMESTAMP column on every update.
		$this->db->exec('UPDATE syslog_removed SET message_digest = MD5(message), logtime = logtime WHERE seq <> 1');
		test_override('syslog_db_table_exists', static fn () => true);
		test_override('syslog_db_column_exists', static fn () => true);
	}

	$read = $GLOBALS['__test_overrides']['syslog_db_fetch_assoc_prepared'];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) use ($read, $digest) {
		expect(str_contains($sql, 'syslog.message_digest'))->toBe($digest);

		return $read($sql, $params);
	});
	$seen   = [];
	$cursor = null;

	do {
		// The kept messages have no digest column here and the removed ones do. Syslog remembers it per table.
		$page = SyslogMessage::search(...[...$this->request, ['grouped' => true, 'removed' => $digest, 'limit' => 1, 'cursor' => $cursor]]);
		expect($page->error)->toBeNull();
		$seen[] = [$page->messages[0]['message'], $page->messages[0]['occurrence_count'], $page->messages[0]['seq']];
		$cursor = $page->next_cursor;
	} while ($cursor !== null);

	expect($seen)->toBe([['other', 1, '18446744073709551614'], ['same', 2, '1'], ['SAME', 1, '6']]);
})->with(['hashed by the query' => false, 'stored digest' => true]);

it('keeps the window and the pages right when clocks go back', function (bool $grouped) {
	syslog_message_test_database($this, false);
	$this->db->exec('DELETE FROM syslog');
	// 01:50 EDT, 01:10 EST and 01:20 EST: the first is the oldest, though its local time is the latest.
	$this->db->exec("INSERT INTO syslog VALUES
		(21, '2026-11-01 05:40:00', 1, 1, 1, 3, 'before'), (22, '2026-11-01 05:50:00', 1, 1, 1, 3, 'first'),
		(23, '2026-11-01 06:10:00', 1, 1, 1, 3, 'second'), (24, '2026-11-01 06:14:00', 1, 1, 1, 3, 'third'),
		(25, '2026-11-01 06:15:00', 1, 1, 1, 3, 'after')");
	expect($this->db->exec("SET time_zone = 'America/New_York'"))->not->toBeFalse();
	$window = [25, 42, strtotime('2026-11-01 05:45:00 UTC'), strtotime('2026-11-01 06:15:00 UTC')];
	$seen   = [];
	$cursor = null;

	do {
		$page = SyslogMessage::search(...[...$window, ['grouped' => $grouped, 'limit' => 1, 'cursor' => $cursor]]);
		expect($page->error)->toBeNull()->and($page->messages)->toHaveCount(1);
		$seen[$page->messages[0]['message']] = substr($page->messages[0]['logtime'], 11, 5);
		$cursor                              = $page->next_cursor;
	} while ($cursor !== null);

	expect($seen)->toBe(['third' => '01:14', 'second' => '01:10', 'first' => '01:50'])
		->and(SyslogMessage::count(...$window)->count)->toBe(3);
})->with(['separate' => false, 'grouped' => true]);

it('reports a missing table instead of no messages', function () {
	syslog_message_test_database($this, false);
	$this->db->exec('DROP TABLE syslog');
	expect(SyslogMessage::search(...$this->request)->error)->toBe('read_failed')
		->and(SyslogMessage::count(...$this->request)->error)->toBe('read_failed');
});
