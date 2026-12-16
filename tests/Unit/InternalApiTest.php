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
	$this->db                          = $db = class_exists(Pdo\Sqlite::class) ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
	$GLOBALS['syslog_cnn']             = $db;
	$this->sqliteFunction              = $db instanceof Pdo\Sqlite ? $db->createFunction(...) : $db->sqliteCreateFunction(...);
	($this->sqliteFunction)('MD5', 'md5');
	($this->sqliteFunction)('FROM_UNIXTIME', static fn ($t) => gmdate('Y-m-d H:i:s', (int) $t));
	($this->sqliteFunction)('UNIX_TIMESTAMP', static fn ($t) => $t === null ? null : strtotime($t . ' UTC'));
	$db->exec("CREATE TABLE host (id INT, hostname TEXT, description TEXT, poller_id INT);
		INSERT INTO host VALUES (42, 'edge', 'Edge Router', 3), (43, 'db', 'Database', 3);
		ATTACH DATABASE ':memory:' AS `log-store`;
		CREATE TABLE `log-store`.syslog_hosts (host_id INT, host TEXT);
		CREATE TABLE `log-store`.syslog_programs (program_id INT, program TEXT);
		CREATE TABLE `log-store`.syslog (seq INTEGER PRIMARY KEY, logtime TEXT, host_id INT, program_id INT, facility_id INT, priority_id INT, message TEXT);
		CREATE TABLE `log-store`.syslog_removed AS SELECT * FROM `log-store`.syslog;
		CREATE TABLE `log-store`.syslog_incoming (seq INTEGER PRIMARY KEY, logtime TEXT, host TEXT, program TEXT, message TEXT);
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
	$db->exec("ALTER TABLE `log-store`.syslog_incoming ADD priority_id INT;
		ALTER TABLE `log-store`.syslog_incoming ADD facility_id INT;
		ALTER TABLE `log-store`.syslog ADD replication_source_poller_id INT DEFAULT 3;
		ALTER TABLE `log-store`.syslog ADD replication_source_event_id INT;
		UPDATE `log-store`.syslog SET replication_source_event_id=seq;
		CREATE TABLE `log-store`.syslog_threshold_state(source_poller_id INT,alert_id INT,breach_key TEXT,breached_at INT,last_match INT,expires_at INT);
		CREATE TABLE `log-store`.syslog_threshold_messages(source_poller_id INT,source_event_id INT,breach_key TEXT);
		CREATE TABLE `log-store`.syslog_api_episodes(event_id TEXT PRIMARY KEY,device_id INT,poller_id INT,alert_id INT,breach_key TEXT,action TEXT,event_time INT);
		CREATE TABLE `log-store`.syslog_replication_output(source_poller_id INT,created_at TEXT,acknowledged_at TEXT);
		CREATE TABLE `log-store`.syslog_replication_recovery(name TEXT,heartbeat_at INT);
		CREATE TABLE `log-store`.syslog_saved_searches(id INTEGER PRIMARY KEY,name TEXT,search TEXT,removal INT,`grouping` INT,`user` TEXT,is_global TEXT,date INT);
		CREATE TABLE `log-store`.syslog_saved_searches_perm(search_id INT,type TEXT,item_id INT);
		CREATE TABLE `log-store`.syslog_api_providers(provider TEXT,user_id INT,high_water INT);
		CREATE TABLE `log-store`.syslog_api_receipts(receipt TEXT PRIMARY KEY,provider TEXT,digest TEXT,seq INT,received INT);
		INSERT INTO `log-store`.syslog_api_providers VALUES('example',25,502);
		ATTACH DATABASE ':memory:' AS information_schema;
		CREATE TABLE information_schema.TABLES(TABLE_SCHEMA TEXT, TABLE_NAME TEXT, ENGINE TEXT);
		INSERT INTO information_schema.TABLES VALUES ('log-store','syslog_incoming','InnoDB'),('log-store','syslog_api_receipts','InnoDB'),('log-store','syslog_api_providers','InnoDB');
		CREATE TABLE information_schema.PARTITIONS(TABLE_SCHEMA TEXT,TABLE_NAME TEXT,PARTITION_NAME TEXT,PARTITION_DESCRIPTION TEXT,PARTITION_ORDINAL_POSITION INT,DATA_LENGTH INT,INDEX_LENGTH INT);
		INSERT INTO information_schema.PARTITIONS VALUES ('log-store','syslog','p1','day1',1,1000,200)");

	$db->exec('CREATE TABLE `log-store`.syslog_alert(id INTEGER PRIMARY KEY,name TEXT,message TEXT,enabled TEXT,
			`user` TEXT,date INT,type TEXT,hash TEXT);
		CREATE TABLE `log-store`.syslog_remove(id INTEGER PRIMARY KEY,name TEXT,message TEXT,enabled TEXT,
			`user` TEXT,date INT,type TEXT,hash TEXT);
		CREATE TABLE `log-store`.syslog_reports(id INTEGER PRIMARY KEY,name TEXT,message TEXT,enabled TEXT,
			`user` TEXT,date INT,type TEXT,hash TEXT,timespan INT,timepart INT,lastsent INT,notify INT)');

	$this->document = ['version'=>1, 'conditions'=>[['field'=>'message', 'operator'=>'=', 'value'=>'twice', 'join'=>'AND', 'negative'=>false]]];
	test_override('api_plugin_is_enabled', static fn ($plugin) => $plugin === 'example');
	$read = static function ($sql, $params) use ($db) {
		$stmt = $db->prepare($sql);
		$stmt->execute($params);

		return $stmt->fetchAll(PDO::FETCH_ASSOC);
	};
	test_override('db_fetch_assoc_prepared', static fn ($sql, $params) => str_contains($sql, 'FROM host AS h') ? $read($sql, $params) : []);
	test_override('syslog_db_fetch_assoc_prepared', $read);
	$connection = $db;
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
	test_override('db_fetch_cell_prepared', fn ($sql, $params) => str_contains($sql,'user_auth') ? ($this->disabled ?? false ? '' : $params[0]) : (str_contains($sql,'plugin_notification_lists') ? 8 : ['Syslog User' => 1, 'Rule Viewer' => 2,
		'Rule Administrator'                                                                                                                                                                                              => 3, 'Syslog Administration' => 4][$params[1] ?? ''] ?? 0));
	test_override('is_realm_allowed', static fn ($realm, $actor) => $actor === 25 && in_array($realm, [101, 102, 103, 104], true));
	test_override('read_config_option', static fn ($name) => $name === 'auth_method' ? 1 : '');
});

afterEach(function () {
	unset($GLOBALS['syslog_cnn'], $GLOBALS['syslogdb_default'], $GLOBALS['syslog_incoming_config']);
	syslog_test_reset_globals();
});

it('refuses an account that is disabled in Cacti', function () {
	$this->disabled = true;
	expect(fn () => SyslogMessageApi::count($this->caller, $this->filter))->toThrow(RuntimeException::class, 'FORBIDDEN');
});

it('paginates the same device across names, equal timestamps and a later insert', function () {
	expect(syslog_api_capabilities()['version'])->toBe(1);
	$filter = ['limit' => 1, 'severity' => ['critical', 'error']] + $this->filter;
	$first  = SyslogMessageApi::search($this->caller, $filter);
	$this->db->exec("INSERT INTO `log-store`.syslog VALUES (10, FROM_UNIXTIME(150),1,1,1,3,'newer',3,10)");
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

it('resolves both device names and reads one message without widening scope',function () {
	$c = $this->caller;
	expect(SyslogDeviceApi::resolve($c,42))->toHaveCount(2)
		->and(SyslogDeviceApi::programs($c,42,100,200))->toHaveCount(2)
		->and(SyslogMessageApi::get($c,$this->filter,'2')['message'])->toBe('twice')
		->and(fn () =>SyslogMessageApi::get($c,$this->filter,'5'))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>SyslogMessageApi::get($c,$this->filter,'x'))->toThrow(InvalidArgumentException::class);
	$this->db->exec("UPDATE host SET hostname='edge' WHERE id=43");
	expect(fn () =>SyslogDeviceApi::resolve($c,42))->toThrow(RuntimeException::class,'AMBIGUOUS_DEVICE');
	$this->db->exec('DELETE FROM host WHERE id=43;DELETE FROM `log-store`.syslog_hosts');
	expect(fn () =>SyslogDeviceApi::resolve($c,42))->toThrow(RuntimeException::class,'NOT_FOUND');
});

it('keeps one receipt per provider and event through queue pressure and retry',function () {
	$c       = $this->caller;
	$event   = ['device_id'=>42, 'timestamp'=>1700000000, 'facility_id'=>3, 'priority_id'=>4, 'message'=>'scheduled', 'program'=>'cron'];
	$records = [];

	foreach (range(1,500) as $i) {
		$records[] = $event + ['id'=>"msg-$i"];
	}
	$submit = fn ($rows) =>SyslogIngestionApi::submit($c,'example',$rows);
	expect(array_count_values(array_column($submit($records),'status')))->toBe(['accepted'=>500])
		->and(fn () =>$submit([...$records, $event]))->toThrow(InvalidArgumentException::class,'BATCH_TOO_LARGE')
		->and(fn () =>$submit([['message'=>str_repeat('x',1048576)]]))->toThrow(InvalidArgumentException::class,'BATCH_TOO_LARGE')
		->and(fn () =>SyslogIngestionApi::submit($c,'disabled',[]))->toThrow(RuntimeException::class,'FORBIDDEN');
	$new      = $event + ['id'=>'other'];
	$receipts = $submit([$records[0], ['message'=>'changed'] + $records[0], [], ['device_id'=>43] + $new, $new]);
	expect(array_column($receipts,'status'))->toBe(['duplicate', 'CONFLICT', 'INVALID_ARGUMENT', 'NOT_FOUND', 'BACKPRESSURE']);
	$this->db->exec('DELETE FROM `log-store`.syslog_incoming WHERE seq=9');
	expect($submit([$new])[0]['status'])->toBe('accepted');
	$this->db->exec("UPDATE host SET hostname='" . str_repeat('x',65) . "' WHERE id=42; DELETE FROM `log-store`.syslog_incoming");
	expect($submit([['id'=>'long'] + $event])[0]['status'])->toBe('INVALID_ARGUMENT');
	test_override('db_fetch_assoc_prepared',static fn () =>false);
	expect(fn () =>$submit([$new]))->toThrow(RuntimeException::class,'UNAVAILABLE');
	$this->db->exec('DELETE FROM `log-store`.syslog_api_providers');
	expect(fn () =>$submit([]))->toThrow(RuntimeException::class,'FORBIDDEN');
});

it('does not commit records after a failed receipt write or unavailable count',function () {
	$this->db->exec("CREATE TRIGGER `log-store`.fail_receipt BEFORE INSERT ON syslog_api_receipts BEGIN SELECT RAISE(ABORT,'receipt'); END");
	$record = ['device_id'=>42, 'id'=>'fail', 'timestamp'=>1700000000, 'facility_id'=>3, 'priority_id'=>4, 'message'=>'scheduled', 'program'=>'cron'];
	expect(fn () =>SyslogIngestionApi::submit($this->caller,'example',[$record]))->toThrow(RuntimeException::class,'UNAVAILABLE')
		->and($this->db->query('SELECT COUNT(*) FROM `log-store`.syslog_incoming')->fetchColumn())->toBe(2);
	$submit = fn () =>SyslogIngestionApi::submit($this->caller,'example',[]);
	test_override('syslog_db_fetch_assoc_prepared',static fn ($sql) => str_contains($sql,'information_schema.TABLES')
		? [['TABLE_NAME' => 'syslog_incoming'], ['TABLE_NAME' => 'syslog_api_receipts'], ['TABLE_NAME' => 'syslog_api_providers']]
		: (str_contains($sql,'high_water') ? [['high_water'=>3]] : []));
	expect($submit)->toThrow(RuntimeException::class,'UNAVAILABLE')
		->and(fn () =>syslog_api_write('invalid',[]))->toThrow(RuntimeException::class,'UNAVAILABLE');
	$this->db->beginTransaction();
	expect($submit)->toThrow(RuntimeException::class,'UNAVAILABLE');
	$this->db->rollBack();
	$this->db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_SILENT);
	expect(fn () =>syslog_api_write('invalid',[]))->toThrow(RuntimeException::class,'UNAVAILABLE');
	$GLOBALS['syslog_cnn'] = new stdClass();
	expect($submit)->toThrow(RuntimeException::class,'UNAVAILABLE');
	$GLOBALS['syslog_cnn'] = null;
	expect($submit)->toThrow(RuntimeException::class,'UNAVAILABLE');
});

it('records one observed breach and recovery and hides other device evidence',function () {
	$c   = $this->caller;
	$now = time();
	$this->db->exec("INSERT INTO `log-store`.syslog_threshold_state VALUES(3,33,'abc',100,110," . ($now + 100) . ");
		INSERT INTO `log-store`.syslog_threshold_messages VALUES(3,2,'abc'),(3,5,'abc')");
	expect(SyslogAlertApi::getActive($c,42))->toHaveCount(1)
		->and(SyslogAlertApi::messages($c,42,3,'abc'))->toHaveCount(1)
		->and(fn () =>SyslogAlertApi::messages($c,42,4,'abc'))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(SyslogAlertApi::observe($c,42)[0]['action'])->toBe('triggered')
		->and(SyslogAlertApi::observe($c,42))->toBe([]);
	$this->db->exec('UPDATE `log-store`.syslog_threshold_state SET expires_at=1');
	expect(SyslogAlertApi::observe($c,42)[0]['action'])->toBe('recovered')
		->and(SyslogAlertApi::observe($c,42))->toBe([])
		->and(SyslogAlertApi::history($c,42,0,time() + 1))->toHaveCount(2);
});

it('reserves configuration writes for a later contract',function () {
	$writes = ['rules.create', 'rules.update', 'rules.disable', 'reports.save', 'reports.schedule', 'searches.save', 'searches.delete'];
	expect(array_intersect(syslog_api_capabilities()['operations'],$writes))->toBeEmpty();
});

it('validates structured rules and uses stored history for reports',function () {
	$c = $this->caller;
	$d = $this->document;

	foreach (['removal', 'alert'] as $kind) {
		expect(SyslogRuleApi::validate($c,$kind,$d))->toBeTrue()
			->and(SyslogRuleApi::validate($c,$kind,[]))->toBeFalse();
	}

	expect(SyslogReportApi::validate($c,$d))->toBeTrue()->and(SyslogReportApi::validate($c,[]))->toBeFalse();
	$this->db->prepare("INSERT INTO `log-store`.syslog_reports (id,name,message,enabled,type,timespan,timepart,lastsent)
		VALUES (1,'daily',?,'on','filter',86400,3600,0)")->execute([json_encode($d)]);
	expect(SyslogReportApi::get($c,1)['timepart'])->toBe(3600)
		->and(SyslogReportApi::preview($c,42,$d)['count'])->toBe(2)
		->and(SyslogReportApi::generate($c,42,1,110,200)['count'])->toBe(1);
});

it('rejects malformed rules, inaccessible reports and bad previews',function () {
	$c = $this->caller;
	$d = $this->document;

	foreach ([fn () =>SyslogRuleApi::validate($c,'report',$d),
		fn () =>SyslogReportApi::preview($c,42,[]), fn () => SyslogReportApi::preview($c,42,$d,11)] as $invalid) {
		expect($invalid)->toThrow(InvalidArgumentException::class);
	}
	expect(fn () =>SyslogReportApi::get($c,3))->toThrow(RuntimeException::class,'NOT_FOUND');
	test_override('syslog_db_fetch_assoc_prepared',static fn () =>[]);
	expect(fn () =>SyslogReportApi::preview($c,42,$d))->toThrow(RuntimeException::class,'UNAVAILABLE');
	test_override('read_config_option',static fn ($key) =>$key === 'auth_method' ? 1 : 'on');
	expect(fn () =>SyslogRuleApi::validate($c,'alert',$d))->toThrow(RuntimeException::class,'FORBIDDEN');
});

it('honors personal ownership and group grants on saved searches',function () {
	$c  = $this->caller;
	$this->db->prepare("INSERT INTO `log-store`.syslog_saved_searches VALUES (1,'one','cron',1,0,?,'',1)")->execute([get_username($c['user_id'])]);
	$this->db->exec("INSERT INTO `log-store`.syslog_saved_searches VALUES (2,'other','db',1,0,'someone','',1);
		INSERT INTO `log-store`.syslog_saved_searches_perm VALUES(2,'group',7)");
	expect(SyslogSearchApi::list($c))->toHaveCount(1)
		->and(SyslogSearchApi::list($c,1))->toBeEmpty();
	test_override('db_fetch_assoc_prepared',static fn () =>[['group_id'=>7]]);
	expect(SyslogSearchApi::list($c))->toHaveCount(2)
		->and(array_column(SyslogSearchApi::list($c,1),'name'))->toBe(['other']);
});

it('keeps retention settings independent and distinguishes recovery, idle and unknown intervals',function () {
	$c       = $this->caller;
	$end     = intdiv(time(),60) * 60;
	$observe = fn ($prior = []) =>SyslogCollectorApi::observe($c,3,$prior);
	expect(fn () =>SyslogRetentionApi::get($c))->toThrow(RuntimeException::class,'UNAVAILABLE')
		->and(fn () =>SyslogReplicationApi::get(['poller_id'=>4] + $c))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>SyslogCollectorApi::sample($c,42,0))->toThrow(InvalidArgumentException::class)
		->and(SyslogCollectorApi::sample($c,42,$end)['value'])->toBeNull();
	test_override('read_config_option',static fn ($k) =>['auth_method'=>1, 'syslog_retention'=>'0', 'syslog_alert_retention'=>'30'][$k] ?? '');
	$info = SyslogRetentionApi::get($c);
	expect($info['storage'][0]['bytes'])->toBe(1200)->and($info['messages']['indefinite'])->toBeTrue()->and($info['alerts']['days'])->toBe(30);
	$this->db->exec("INSERT INTO `log-store`.syslog_status VALUES('last_start_time'," . ($end - 60) . "),('last_end_time',$end),('last_record_count',30);
		INSERT INTO `log-store`.syslog_replication_output VALUES(3,'2020-01-01',NULL)");
	$delayed = $observe(['poller_id'=>3, 'status'=>'current']);
	expect($delayed['status'])->toBe('delayed')->and($delayed['messages_per_second'])->toBe(0.5);
	$this->db->exec("DELETE FROM `log-store`.syslog_incoming;
		INSERT INTO `log-store`.syslog_replication_recovery VALUES('recovery'," . time() . ')');
	$recovery = $observe($delayed);
	expect($recovery['status'])->toBe('recovering');
	$this->db->exec('DELETE FROM `log-store`.syslog_replication_recovery');
	expect($observe($recovery)['status'])->toBe('current')->and(SyslogCollectorApi::sample($c,42,$end)['value'])->toBe(0)
		->and(SyslogCollectorApi::sample($c,42,$end,'messages_received')['value'])->toBe(0)
		->and(SyslogCollectorApi::sample($c,42,$end,'replication_lag')['value'])->toBeGreaterThan(0);
	test_override('syslog_db_fetch_assoc_prepared',static fn () =>[]);
	expect(fn () =>SyslogReplicationApi::get($c))->toThrow(RuntimeException::class,'UNAVAILABLE')->and($observe()['status'])->toBe('unavailable');
});

it('previews stored rows without depending on server conversion of the 2038 boundary',function () {
	($this->sqliteFunction)('FROM_UNIXTIME', static fn ($t) => (int)$t >= 2147483647 ? null : gmdate('Y-m-d H:i:s',(int)$t));
	$preview = SyslogReportApi::preview($this->caller,42,$this->document);
	expect($preview['count'])->toBe(2)->and(array_column($preview['rows'],'seq'))->toBe([3, 2]);
});

it('agrees with the viewer on scoped messages, grouping, ties and date boundaries',function () {
	$viewer = syslog_test_extract_function('syslog.php','get_syslog_messages');
	$db     = $this->db;
	($this->sqliteFunction)('UNIX_TIMESTAMP',static fn () => time(),0);
	($this->sqliteFunction)('DATE_FORMAT',static fn ($date,$format) => gmdate('YmdHis',strtotime($date . ' UTC')) . '000000',2);
	($this->sqliteFunction)('LPAD',static fn ($n,$width,$fill) => str_pad((string)$n,$width,$fill,STR_PAD_LEFT),3);
	($this->sqliteFunction)('CONCAT',static fn (...$parts) => implode('',$parts));
	($this->sqliteFunction)('RIGHT',static fn ($text,$width) => substr($text,-$width),2);
	test_override('get_order_string',static fn () => ' ORDER BY logtime DESC,seq DESC');
	// RIGHT is a reserved word in SQLite. Quote only the function name.
	test_override('syslog_db_fetch_assoc',static fn ($sql) => $db->query(str_replace('RIGHT(','"RIGHT"(',$sql))->fetchAll(PDO::FETCH_ASSOC));
	$compare = static fn ($rows) => array_map(static fn ($row) => [
		(int)$row['seq'], $row['logtime'], $row['message'], $row['program'], (int)$row['priority_id'], (int)$row['facility_id'], (int)($row['occurrence_count'] ?? 1)
	],$rows);

	foreach ([false, true] as $grouped) {
		$GLOBALS['request'] = ['host'=> '1,2', 'page'=>1, 'removal'=>'-1', 'grouping'=>(int)$grouped,
			'date1'                     => gmdate('Y-m-d H:i:s',100), 'date2'=>gmdate('Y-m-d H:i:s',199), 'eprogram'=>'-1', 'efacility'=>'-1'];
		$where              = '';
		$expected           = $viewer($where,100,'syslog');
		$GLOBALS['request'] = [];
		$actual             = SyslogMessageApi::search($this->caller,$this->filter + ['grouped'=>$grouped]);
		expect($expected)->toHaveCount($grouped ? 2 : 3)->and($compare($actual['rows']))->toBe($compare($expected));
	}
});

it('validates all shared caller fixtures and rechecks device rights for each page', function () {
	$cases = json_decode(file_get_contents(dirname(__DIR__) . '/Fixtures/api-callers.json'), true, flags: JSON_THROW_ON_ERROR);

	foreach ($cases['valid'] as $context) {
		expect(SyslogMessageApi::count($context, $this->filter))->toBe(3);
	}

	foreach ($cases['invalid'] as $context) {
		expect(fn () => SyslogMessageApi::count($context, $this->filter))
			->toThrow(InvalidArgumentException::class, 'INVALID_ARGUMENT');
	}

	expect(fn () => SyslogMessageApi::count($cases['denied'], $this->filter))->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(fn () => SyslogMessageApi::count($cases['other_collector'], $this->filter))->toThrow(RuntimeException::class, 'NOT_FOUND')
		->and(array_column(SyslogDeviceApi::resolve($cases['valid']['service'], 42), 'host'))->toBe(['edge', 'Edge Router']);
	$cursor = SyslogMessageApi::search($this->caller, ['limit' => 1] + $this->filter)['cursor'];
	test_override('is_realm_allowed', static fn () => false);
	expect(fn () => SyslogMessageApi::search($this->caller, ['cursor' => $cursor] + $this->filter))->toThrow(RuntimeException::class, 'FORBIDDEN');
});

it('does not acknowledge a transaction when the driver rejects starting or committing it', function () {
	$db = new class('sqlite::memory:') extends PDO {
		public bool $start = false;

		public function beginTransaction(): bool {
			return $this->start && parent::beginTransaction();
		}

		public function commit(): bool {
			return false;
		}
	};
	$GLOBALS['syslog_cnn'] = $db;
	$db->exec('CREATE TABLE persisted (id INT)');
	$write = fn () => syslog_api_atomic(fn () => $db->exec('INSERT INTO persisted VALUES (1)'));
	expect($write)->toThrow(RuntimeException::class, 'UNAVAILABLE');
	$db->start = true;
	expect($write)->toThrow(RuntimeException::class, 'UNAVAILABLE')
		->and($db->inTransaction())->toBeFalse()
		->and($db->query('SELECT COUNT(*) FROM persisted')->fetchColumn())->toBe(0);
	test_override('syslog_db_affected_rows', static fn () => false);
	expect(fn () => syslog_api_write('DELETE FROM syslog_incoming', []))->toThrow(RuntimeException::class, 'UNAVAILABLE');
});

it('denies retention for another poller and never repeats an in-batch receipt', function () {
	expect(fn () => SyslogRetentionApi::get(['poller_id' => 2] + $this->caller))->toThrow(RuntimeException::class, 'NOT_FOUND');
	$row     = ['id' => 'once', 'device_id' => 42, 'timestamp' => 1700000000, 'facility_id' => 3, 'priority_id' => 4, 'message' => 'scheduled', 'program' => 'cron'];
	$results = SyslogIngestionApi::submit($this->caller, 'example', [$row, $row]);
	expect(array_column($results, 'status'))->toBe(['accepted', 'duplicate'])
		->and($results[0]['seq'])->toBe($results[1]['seq']);
});

it('requires transactional storage and never dispatches an uncommitted observation', function () {
	$this->db->exec("UPDATE information_schema.TABLES SET ENGINE='MyISAM' WHERE TABLE_NAME='syslog_incoming'");
	expect(fn () => SyslogIngestionApi::submit($this->caller, 'example', []))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	$this->db->beginTransaction();
	expect(fn () => SyslogAlertApi::observe($this->caller, 42))->toThrow(RuntimeException::class, 'UNAVAILABLE');
	$this->db->rollBack();
});

it('reports the last acknowledgment after the delivered rows have left the outbox', function () {
	$this->db->exec("INSERT INTO `log-store`.syslog_status VALUES ('replication_last_success', 1700000000)");
	$info = SyslogReplicationApi::get($this->caller);
	expect($info['pending'])->toBe(0)->and($info['last_ack'])->toBe(1700000000);
});

it('can reinstall API storage and reports an interrupted schema change', function () {
	syslog_load_plugin_source('includes/api/Schema.php');
	test_override('syslog_db_execute', static fn () => false);
	expect(syslog_create_api_tables())->toBeFalse();
	// The DDL itself runs against both MySQL and MariaDB in the database suite.
	test_override('syslog_db_execute', static fn () => true);
	expect(syslog_create_api_tables())->toBeTrue();
});

it('reuses the interval identity across retries and emits a collector delay only once', function () {
	$end = intdiv(time() - 1, 60) * 60;
	$this->db->exec("INSERT INTO `log-store`.syslog_status VALUES('last_start_time'," . ($end - 60) . "),('last_end_time',$end),('last_record_count',30)");
	$events = [];
	test_override('api_plugin_hook_function', static function ($name, $payload) use (&$events) {
		$events[] = [$name, $payload['id']];

		return $payload;
	});
	$current = ['poller_id' => 3, 'status' => 'current'];
	$delayed = SyslogCollectorApi::observe($this->caller, 3, $current);
	expect(SyslogCollectorApi::observe($this->caller, 3, $delayed)['status'])->toBe('delayed')
		->and($events)->toBe([['syslog_collector_delayed', 3]]);
	$this->db->exec('DELETE FROM `log-store`.syslog_incoming');
	$sample = SyslogCollectorApi::sample($this->caller, 42, $end);
	expect($sample['value'])->toBe(0)
		->and($sample['sample_id'])->toBe("syslog:3:42:critical_messages_per_minute:$end")
		->and(SyslogCollectorApi::sample($this->caller, 42, $end))->toBe($sample)
		->and(SyslogCollectorApi::sample($this->caller, 42, $end, 'messages_received')['sample_id'])->not->toBe($sample['sample_id']);
});

it('preserves event receipts after a time zone change or a device rename', function () {
	$record = ['device_id' => 42, 'id' => 'tz', 'timestamp' => 1700000000, 'facility_id' => 3, 'priority_id' => 4, 'message' => 'scheduled', 'program' => 'cron'];
	$submit = fn () => SyslogIngestionApi::submit($this->caller, 'example', [$record])[0];
	$before = date_default_timezone_get();

	try {
		date_default_timezone_set('UTC');
		// Receipt for this device and payload from the original v1 prototype.
		$this->db->exec("INSERT INTO `log-store`.syslog_api_receipts VALUES
			('61df0e4906633017baf40f5f350bfac3ae704ae3d5ff0a86678884c5c41554e5','example','4dcb5d924f5d6477be9c30610c9041d2fcc55b69fccf32df855ae13c900ee8c6',9,1700000000)");
		$legacy = SyslogIngestionApi::submit($this->caller, 'example', [['id' => 'legacy'] + $record]);
		expect($legacy[0])->toMatchArray(['seq' => '9', 'status' => 'duplicate']);
		$created = $submit();
		expect($created['status'])->toBe('accepted');
		date_default_timezone_set('Asia/Kathmandu');
		expect($submit())->toBe(array_replace($created, ['status' => 'duplicate']));
		date_default_timezone_set('UTC');
		$this->db->exec("UPDATE host SET hostname='edge-new' WHERE id=42");
		expect($submit())->toBe(array_replace($created, ['status' => 'duplicate']));
	} finally {
		date_default_timezone_set($before);
	}
});
