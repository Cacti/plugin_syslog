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

if (!function_exists('is_device_allowed')) {
	function is_device_allowed($device_id, $user_id = 0) {
		return $user_id === 25 && $device_id === 42;
	}
}

beforeEach(function () {
	syslog_test_reset_globals();
	syslog_load_plugin_source('includes/api.php');
	$GLOBALS['config']['poller_id']    = 3;
	$GLOBALS['syslog_incoming_config'] = [];
	$GLOBALS['syslogdb_default']       = 'log-store';
	$this->caller                      = ['user_id' => 25, 'source' => 'poller', 'poller_id' => 3];
	$this->filter                      = ['device_id' => 42, 'since' => 100, 'until' => 200];
	$this->db                          = $db = new PDO('sqlite::memory:');
	$GLOBALS['syslog_cnn']             = $db;
	$db->sqliteCreateFunction('MD5', 'md5');
	$db->sqliteCreateFunction('FROM_UNIXTIME', static fn ($t) => gmdate('Y-m-d H:i:s', (int) $t));
	$db->sqliteCreateFunction('UNIX_TIMESTAMP', static fn ($t) => $t === null ? null : strtotime($t . ' UTC'));
	$db->exec("CREATE TABLE host (id INT, hostname TEXT, description TEXT, poller_id INT);
		INSERT INTO host VALUES (42, 'edge', 'Edge Router', 3), (43, 'db', 'Database', 3);
		ATTACH DATABASE ':memory:' AS `log-store`;
		CREATE TABLE `log-store`.syslog_hosts (host_id INT, host TEXT);
		CREATE TABLE `log-store`.syslog_programs (program_id INT, program TEXT);
		CREATE TABLE `log-store`.syslog (seq INTEGER PRIMARY KEY, logtime TEXT, host_id INT, program_id INT, facility_id INT, priority_id INT, message TEXT);
		CREATE TABLE `log-store`.syslog_removed AS SELECT * FROM `log-store`.syslog;
		CREATE TABLE `log-store`.syslog_incoming (seq INT, logtime TEXT, host TEXT, program TEXT, message TEXT);
		CREATE TABLE `log-store`.syslog_status (name TEXT, value INT);
		INSERT INTO `log-store`.syslog_hosts VALUES (1,'edge'), (2,'Edge Router'), (3,'db');
		INSERT INTO `log-store`.syslog_programs VALUES (1,'cron'), (2,'worker');
		INSERT INTO `log-store`.syslog VALUES
			(1,FROM_UNIXTIME(99),1,1,1,3,'early'),
			(2,FROM_UNIXTIME(100),1,1,1,3,'twice'),
			(3,FROM_UNIXTIME(110),1,1,1,3,'twice'),
			(4,FROM_UNIXTIME(110),2,2,2,2,'once'),
			(5,FROM_UNIXTIME(120),3,1,1,3,'other device'),
			(6,FROM_UNIXTIME(200),1,1,1,3,'late');
		INSERT INTO `log-store`.syslog_removed VALUES (7,FROM_UNIXTIME(120),1,1,1,3,'removed');
		INSERT INTO `log-store`.syslog_incoming VALUES (8,FROM_UNIXTIME(120),'edge','cron','pending'),
			(9,FROM_UNIXTIME(121),'db','cron','pending')");
	$read = static function ($sql, $params) use ($db) {
		$stmt = $db->prepare($sql);
		$stmt->execute($params);

		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	};
	test_override('db_fetch_assoc_prepared', static fn ($sql, $params) => str_contains($sql, 'FROM host AS h') ? $read($sql, $params) : []);
	test_override('syslog_db_fetch_assoc_prepared', $read);
	test_override('db_fetch_cell_prepared', static fn ($sql, $params) => ['Syslog User' => 1, 'Rule Viewer' => 2,
		'Rule Administrator'                                                               => 3, 'Syslog Administration' => 4][$params[1]] ?? 0);
	test_override('is_realm_allowed', static fn ($realm, $actor) => $actor === 25 && in_array($realm, [101, 102, 103, 104], true));
	test_override('read_config_option', static fn ($name) => $name === 'auth_method' ? 1 : '');
});

afterEach(function () {
	unset($GLOBALS['syslog_cnn'], $GLOBALS['syslogdb_default'], $GLOBALS['syslog_incoming_config']);
	syslog_test_reset_globals();
});

it('paginates the same device across names, equal timestamps and a later insert', function () {
	expect(syslog_api_capabilities()['version'])->toBe(1);
	$filter = ['limit' => 1, 'severity' => ['critical', 'error']] + $this->filter;
	$first  = SyslogMessageApi::search($this->caller, $filter);
	$this->db->exec("INSERT INTO `log-store`.syslog VALUES (10, FROM_UNIXTIME(150),1,1,1,3,'newer')");
	$second = SyslogMessageApi::search($this->caller, $filter + ['cursor' => $first['cursor']]);
	$last   = SyslogMessageApi::search($this->caller, $filter + ['cursor' => $second['cursor']]);
	expect([$first['rows'][0]['seq'], $second['rows'][0]['seq'], $last['rows'][0]['seq']])->toBe([4, 3, 2])
		->and($last['cursor'])->toBeNull();
});

it('uses the same filters before grouping and counting and isolates removed rows', function () {
	$filter = $this->filter;
	expect(SyslogMessageApi::count($this->caller, $filter + ['limit' => 1]))->toBe(3);
	$groups = SyslogMessageApi::search($this->caller, $filter + ['grouped' => true, 'limit' => 1]);
	$next   = SyslogMessageApi::search($this->caller, $filter + ['grouped' => true, 'cursor' => $groups['cursor']]);
	expect($next['rows'][0]['occurrence_count'])->toBe(2)
		->and(SyslogMessageApi::search($this->caller, $filter + ['view' => 'removed'])['rows'][0]['message'])->toBe('removed')
		->and(SyslogMessageApi::aggregate($this->caller, $filter, 'program'))->toBe([
			['bucket' => 'cron', 'occurrence_count' => 2], ['bucket' => 'worker', 'occurrence_count' => 1]
		]);

	$filter += ['program' => 'cron', 'facility_id' => 1, 'host' => 'edge', 'severity' => ['error']];

	foreach (['facility_id', 'severity', 'host'] as $dimension) {
		expect(SyslogMessageApi::aggregate($this->caller, $filter, $dimension)[0]['occurrence_count'])->toBe(2);
	}

	expect(SyslogMessageApi::search($this->caller, ['program' => 'missing'] + $filter)['rows'])->toBe([]);
});

it('does not widen an inaccessible, ambiguous or unmapped device', function () {
	$search = fn () => SyslogMessageApi::search($this->caller, $this->filter);
	expect(fn () => SyslogMessageApi::search(['user_id' => 44] + $this->caller, $this->filter))->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(fn () => SyslogMessageApi::search(['poller_id' => 2] + $this->caller, $this->filter))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(fn () => SyslogMessageApi::search($this->caller, ['device_id' => 43] + $this->filter))->toThrow(RuntimeException::class, 'NOT_FOUND');
	$this->db->exec("UPDATE host SET description='edge' WHERE id=43");
	expect($search)->toThrow(RuntimeException::class, 'NOT_FOUND');
	$this->db->exec("UPDATE host SET hostname='unknown' WHERE id=42");
	expect($search)->toThrow(RuntimeException::class, 'NOT_FOUND');
	test_override('db_fetch_assoc_prepared', static fn () => false);
	expect($search)->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('rejects invalid scopes, dimensions and continuation keys', function () {
	foreach ([['limit' => 501], ['severity' => []], ['severity' => ['invalid']], ['program' => []],
		['grouped' => 1], ['cursor'            => []], ['until' => 10], ['unexpected' => 1]] as $filter) {
		expect(fn () => SyslogMessageApi::search($this->caller, $filter + $this->filter))->toThrow(InvalidArgumentException::class);
	}

	foreach ([['bypass' => true, 'user_id' => 25, 'source' => 'cli'], ['user_id' => -1, 'source' => 'web'], ['user_id' => 25, 'source' => 'poller']] as $context) {
		expect(fn () => SyslogMessageApi::search($context, $this->filter))->toThrow(InvalidArgumentException::class);
	}
	expect(fn () => SyslogMessageApi::aggregate($this->caller, $this->filter, 'invalid'))->toThrow(InvalidArgumentException::class);
});

it('previews a scoped rule on incoming messages without changing the queue', function ($kind) {
	$document = ['version' => 1, 'conditions' => [
		['field' => 'message', 'operator' => '=', 'value' => 'pending', 'join' => 'AND', 'negative' => false]
	]];
	$before = $this->db->query('SELECT total_changes()')->fetchColumn();
	$result = SyslogRuleApi::preview($this->caller, 42, $kind, $document);
	expect($result['count'])->toBe(1)
		->and(array_column($result['rows'], 'seq'))->toBe([8])
		->and($this->db->query('SELECT total_changes()')->fetchColumn())->toBe($before);

	expect(fn () => SyslogRuleApi::preview($this->caller, 42, $kind, []))->toThrow(InvalidArgumentException::class)
		->and(fn () => SyslogRuleApi::preview($this->caller, 42, $kind, $document, 11))->toThrow(InvalidArgumentException::class);
	test_override('read_config_option', static fn () => '1');
	test_override('is_realm_allowed', static fn () => false);
	expect(fn () => SyslogRuleApi::preview($this->caller, 42, $kind, $document))->toThrow(RuntimeException::class, 'FORBIDDEN');
})->with(['alert', 'removal']);

it('distinguishes an idle collector, a backlog and an unavailable connection', function () {
	$health = fn () => SyslogCollectorApi::getHealth($this->caller, 3);
	expect($health()['status'])->toBe('unknown');
	$this->db->exec("INSERT INTO `log-store`.syslog_status VALUES ('last_end_time'," . time() . "), ('last_record_count', 2)");
	expect($health()['status'])->toBe('delayed')->and($health()['pending'])->toBe(2);
	$this->db->exec('DELETE FROM `log-store`.syslog_incoming');
	expect($health()['status'])->toBe('current')->and($health()['pending'])->toBe(0)
		->and(fn () => SyslogCollectorApi::getHealth($this->caller, 4))->toThrow(RuntimeException::class, 'NOT_FOUND');
	$GLOBALS['syslog_incoming_config']['timeField'] = '';
	expect($health()['status'])->toBe('unavailable');
	$GLOBALS['syslog_cnn'] = null;
	expect($health()['pending'])->toBeNull();
});

it('keeps connection errors distinct from a successful empty query', function () {
	$search = fn () => SyslogMessageApi::search($this->caller, $this->filter);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => false);
	expect($search)->toThrow(RuntimeException::class, 'UNAVAILABLE');
	test_override('syslog_db_fetch_assoc_prepared', static function () {
		throw new RuntimeException('driver message');
	});
	expect($search)->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('supports the shared database as well as a dedicated connection', function () {
	foreach (['syslog', 'syslog_hosts', 'syslog_programs'] as $table) {
		$this->db->exec("CREATE TABLE main.$table AS SELECT * FROM `log-store`.$table");
	}

	$GLOBALS['syslogdb_default'] = 'main';
	expect(array_column(SyslogMessageApi::search($this->caller, $this->filter)['rows'], 'seq'))->toBe([4, 3, 2]);
});

it('honors remote synchronization and handles failed count queries', function () {
	$preview = fn () => SyslogRuleApi::preview($this->caller, 42, 'alert', ['version' => 1,
		'conditions'                                                                     => [['field' => 'message', 'operator' => '=', 'value' => 'pending', 'join' => 'AND', 'negative' => false]]]);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => []);
	expect(fn () => SyslogMessageApi::count($this->caller, $this->filter))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	expect($preview)->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and(SyslogCollectorApi::getHealth($this->caller, 3)['status'])->toBe('unavailable');
	test_override('read_config_option', static fn ($key) => $key === 'auth_method' ? 1 : 'on');
	expect($preview)->toThrow(RuntimeException::class, 'FORBIDDEN');
});
