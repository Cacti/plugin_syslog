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
	test_override('db_fetch_cell_prepared', fn ($sql, $params) => str_contains($sql,'user_auth') ? ($this->disabled ?? false ? '' : $params[0]) : (str_contains($sql,'plugin_notification_lists') ? 8 : ['Syslog User' => 1, 'Rule Viewer' => 2,
		'Rule Administrator'                                                                                                                    => 3, 'Syslog Administration' => 4][$params[1] ?? ''] ?? 0));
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
	test_override('syslog_db_fetch_assoc_prepared',static fn ($sql) =>str_contains($sql,'high_water') ? [['high_water'=>3]] : []);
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

it('creates disabled structured rules and uses stored history for reports',function () {
	$c = $this->caller;
	$d = $this->document;

	foreach (['removal', 'alert'] as $kind) {
		$id = SyslogRuleApi::create($c,$kind,'scheduled',$d);
		expect(SyslogRuleApi::update($c,$kind,$id,'renamed',$d,true))->toBe($id)
			->and(SyslogRuleApi::disable($c,$kind,$id))->toBeTrue()->and(SyslogRuleApi::disable($c,$kind,$id))->toBeFalse();
	}

	expect(SyslogReportApi::validate($c,$d))->toBeTrue()->and(SyslogReportApi::validate($c,[]))->toBeFalse();
	$id = SyslogReportApi::save($c,'daily',$d);
	SyslogReportApi::schedule($c,$id,86400,3600,8);
	expect(SyslogReportApi::get($c,$id)['timepart'])->toBe(3600)
		->and(SyslogReportApi::preview($c,42,$d)['count'])->toBe(2)
		->and(SyslogReportApi::generate($c,42,$id,110,200)['count'])->toBe(1);
});

it('rejects malformed rules, stale edits and bad report schedules',function () {
	$c = $this->caller;
	$d = $this->document;

	foreach ([fn () =>SyslogRuleApi::create($c,'report','x',$d), fn () => SyslogRuleApi::create($c,'alert','x',[]),
		fn () =>SyslogRuleApi::update($c,'alert',0,'x',$d,true), fn ()    => SyslogRuleApi::disable($c,'unknown',1),
		fn () =>SyslogRuleApi::create($c,'report','x',$d), fn ()          => SyslogRuleApi::validate($c,'report',$d),
		fn () =>SyslogReportApi::save($c,'x',[]), fn ()                   => SyslogReportApi::save($c,'',$d),
		fn () =>SyslogReportApi::preview($c,42,[]), fn ()                 => SyslogReportApi::preview($c,42,$d,11),
		fn () =>SyslogReportApi::schedule($c,1,0,0,0)] as $invalid) {
		expect($invalid)->toThrow(InvalidArgumentException::class);
	}
	expect(fn () =>SyslogReportApi::get($c,3))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>SyslogRuleApi::update($c,'alert',100,'x',$d,false))->toThrow(RuntimeException::class,'NOT_FOUND');
	test_override('syslog_db_fetch_assoc_prepared',static fn () =>[]);
	expect(fn () =>SyslogReportApi::preview($c,42,$d))->toThrow(RuntimeException::class,'UNAVAILABLE');
	test_override('read_config_option',static fn ($key) =>$key === 'auth_method' ? 1 : 'on');
	expect(fn () =>SyslogRuleApi::create($c,'alert','x',$d))->toThrow(RuntimeException::class,'FORBIDDEN');
});

it('honors personal ownership and group grants on saved searches',function () {
	$c  = $this->caller;
	$id = SyslogSearchApi::save($c,'one','cron');
	$this->db->exec("INSERT INTO `log-store`.syslog_saved_searches VALUES (2,'other','db',1,0,'someone','',1);
		INSERT INTO `log-store`.syslog_saved_searches_perm VALUES(2,'group',7)");
	expect(SyslogSearchApi::list($c))->toHaveCount(1);
	test_override('db_fetch_assoc_prepared',static fn () =>[['group_id'=>7]]);
	expect(SyslogSearchApi::list($c))->toHaveCount(2)
		->and(SyslogSearchApi::save($c,'renamed','cron',$id))->toBe($id)
		->and(fn () =>SyslogSearchApi::save($c,'bad','db',2))->toThrow(RuntimeException::class,'NOT_FOUND')
		->and(fn () =>SyslogSearchApi::save($c,'','x'))->toThrow(InvalidArgumentException::class)
		->and(fn () =>SyslogSearchApi::save($c,'long',str_repeat('a',8193)))->toThrow(InvalidArgumentException::class)
		->and(SyslogSearchApi::delete($c,2))->toBeFalse()->and(SyslogSearchApi::delete($c,$id))->toBeTrue();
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
	$this->db->sqliteCreateFunction('FROM_UNIXTIME', static fn ($t) => (int)$t >= 2147483647 ? null : gmdate('Y-m-d H:i:s',(int)$t));
	$preview = SyslogReportApi::preview($this->caller,42,$this->document);
	expect($preview['count'])->toBe(2)->and(array_column($preview['rows'],'seq'))->toBe([3, 2]);
});

it('agrees with the viewer on scoped messages, grouping, ties and date boundaries',function () {
	$viewer = syslog_test_extract_function('syslog.php','get_syslog_messages');
	$db     = $this->db;
	$db->sqliteCreateFunction('UNIX_TIMESTAMP',static fn () => time(),0);
	$db->sqliteCreateFunction('DATE_FORMAT',static fn ($date,$format) => gmdate('YmdHis',strtotime($date . ' UTC')) . '000000',2);
	$db->sqliteCreateFunction('LPAD',static fn ($n,$width,$fill) => str_pad((string)$n,$width,$fill,STR_PAD_LEFT),3);
	$db->sqliteCreateFunction('CONCAT',static fn (...$parts) => implode('',$parts));
	$db->sqliteCreateFunction('RIGHT',static fn ($text,$width) => substr($text,-$width),2);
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
