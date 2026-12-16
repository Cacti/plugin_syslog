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
	syslog_load_plugin_source('includes/functions.php');
	syslog_load_plugin_source('includes/SyslogMessage.php');

	$GLOBALS['syslogdb_default'] = 'log-store';
	$this->db                    = $db = class_exists(Pdo\Sqlite::class) ? new Pdo\Sqlite('sqlite::memory:') : new PDO('sqlite::memory:');
	$GLOBALS['syslog_cnn']       = $db;
	$this->sqliteFunction        = $db instanceof Pdo\Sqlite ? $db->createFunction(...) : $db->sqliteCreateFunction(...);
	($this->sqliteFunction)('MD5', 'md5');
	($this->sqliteFunction)('FROM_UNIXTIME', static fn ($t) => gmdate('Y-m-d H:i:s', (int) $t));
	($this->sqliteFunction)('UNIX_TIMESTAMP', static fn ($time) => strtotime($time . ' UTC'), 1);
	$db->exec("CREATE TABLE host (id INT, hostname TEXT, description TEXT);
		INSERT INTO host VALUES (42, 'edge', 'Edge Router'), (43, 'db', 'Database');
		ATTACH DATABASE ':memory:' AS `log-store`;
		CREATE TABLE `log-store`.syslog_hosts (host_id INT, host TEXT);
		CREATE TABLE `log-store`.syslog_programs (program_id INT, program TEXT);
		CREATE TABLE `log-store`.syslog (seq INTEGER PRIMARY KEY, logtime TEXT, host_id INT, program_id INT, facility_id INT, priority_id INT, message TEXT);
		CREATE TABLE `log-store`.syslog_removed AS SELECT * FROM `log-store`.syslog;
		CREATE TABLE `log-store`.syslog_threshold_messages (source_poller_id INT, source_event_id INT, breach_key TEXT);
		CREATE TABLE `log-store`.syslog_threshold_state (source_poller_id INT, breach_key TEXT, breached_at INT, expires_at INT);
		INSERT INTO `log-store`.syslog_hosts VALUES (1, 'edge'), (2, 'Edge Router'), (3, 'db');
		INSERT INTO `log-store`.syslog_programs VALUES (1, 'cron'), (2, 'worker');
		INSERT INTO `log-store`.syslog VALUES
			(1, FROM_UNIXTIME(99),  1, 1, 1, 3, 'early'),
			(2, FROM_UNIXTIME(100), 1, 1, 1, 3, 'twice'),
			(3, FROM_UNIXTIME(110), 1, 1, 1, 3, 'twice'),
			(4, FROM_UNIXTIME(110), 2, 2, 2, 2, 'once'),
			(5, FROM_UNIXTIME(120), 3, 1, 1, 3, 'other device'),
			(6, FROM_UNIXTIME(200), 1, 1, 1, 3, 'late');
		INSERT INTO `log-store`.syslog_removed VALUES (7, FROM_UNIXTIME(120), 1, 1, 1, 3, 'removed');
		ALTER TABLE `log-store`.syslog ADD replication_source_poller_id INT DEFAULT 1;
		ALTER TABLE `log-store`.syslog ADD replication_source_event_id INT");

	$read = static function ($sql, $params) use ($db) {
		$statement = $db->prepare($sql);
		$statement->execute($params);

		return $statement->fetchAll(PDO::FETCH_ASSOC);
	};

	$this->account = '25';
	$this->realms  = [['id' => '1']];
	test_override('db_fetch_assoc_prepared', fn ($sql, $params) => str_contains($sql, 'FROM host AS h') ? $read($sql, $params) : $this->realms);
	test_override('syslog_db_fetch_assoc_prepared', $read);
	test_override('db_fetch_cell_prepared', fn () => $this->account);
	test_override('is_realm_allowed', static fn ($realm, $user) => $realm === 101 && $user === 25);
	test_override('read_config_option', static fn ($name) => $name === 'auth_method' ? '1' : '');

	$this->search = static fn (array $filter = [], int $user = 25, int $device = 42) => SyslogMessage::search($user, $device, 100, 200, $filter);
	$this->count  = static fn (array $filter = [], int $user = 25, int $device = 42) => SyslogMessage::count($user, $device, 100, 200, $filter);
});

afterEach(function () {
	unset($GLOBALS['syslog_cnn'], $GLOBALS['syslogdb_default']);
	syslog_test_reset_globals();
});

it('pages through one device across both its names, equal times and a later insert', function () {
	$first = ($this->search)(['limit' => 1, 'severity' => ['critical', 'error']]);
	expect($first->error)->toBeNull()
		->and($first->messages)->toBe([[
			'seq'         => '4', 'logtime' => '1970-01-01 00:01:50', 'host' => 'Edge Router', 'program' => 'worker',
			'facility_id' => 2, 'priority_id' => 2, 'message' => 'once', 'occurrence_count' => 1
		]]);

	$this->db->exec("INSERT INTO `log-store`.syslog (seq, logtime, host_id, program_id, facility_id, priority_id, message)
		VALUES (10, FROM_UNIXTIME(150), 1, 1, 1, 3, 'newer')");
	$second = ($this->search)(['limit' => 1, 'cursor' => $first->next_cursor]);
	$last   = ($this->search)(['limit' => 1, 'cursor' => $second->next_cursor]);
	expect([$second->messages[0]['seq'], $last->messages[0]['seq']])->toBe(['3', '2'])
		->and($last->next_cursor)->toBeNull();
});

it('counts every message a search finds, with the same filters', function () {
	expect(($this->count)()->count)->toBe(3)
		->and(($this->count)(['severity' => ['error']])->count)->toBe(2)
		->and(($this->count)(['program' => 'worker', 'facility_id' => 2])->count)->toBe(1)
		->and(($this->count)(['program' => 'missing'])->count)->toBe(0)
		->and(($this->search)(['program' => 'missing'])->messages)->toBe([])
		->and(($this->count)(['removed' => true])->count)->toBe(1)
		->and(($this->search)(['removed' => true])->messages[0]['message'])->toBe('removed');
});

it('merges repeated messages and pages through the groups', function () {
	$first = ($this->search)(['grouped' => true, 'limit' => 1]);
	$next  = ($this->search)(['grouped' => true, 'cursor' => $first->next_cursor]);
	expect($first->messages[0]['message'])->toBe('once')
		->and($next->messages)->toHaveCount(1)
		->and($next->messages[0]['occurrence_count'])->toBe(2)
		->and($next->messages[0]['seq'])->toBe('2')
		->and($next->next_cursor)->toBeNull();
});

it('refuses an account without access before reading any message', function (Closure $change, int $user) {
	$change->call($this);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => throw new LogicException('The messages were read.'));
	expect(($this->search)([], $user)->error)->toBe('access_denied')
		->and(($this->search)([], $user)->messages)->toBe([])
		->and(($this->count)([], $user)->error)->toBe('access_denied')
		->and(($this->count)([], $user)->count)->toBeNull();
})->with([
	'no realm'           => [function () {}, 26],
	'disabled account'   => [function () {
		$this->account = '';
	}, 25],
	'plugin not installed' => [function () {
		$this->realms = [];
	}, 25],
	'authentication off' => [function () {
		test_override('read_config_option', static fn () => '0');
	}, 25]
]);

it('accepts a grant on any realm that lists the Syslog page', function () {
	$this->realms = [['id' => '9'], ['id' => '1']];
	expect(($this->count)()->count)->toBe(3)->and(($this->count)([], 26)->error)->toBe('access_denied');
});

it('never widens a search past the one device', function (string $change, int $device, string $error) {
	$this->db->exec($change);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => throw new LogicException('The messages were read.'));
	expect(($this->search)([], 25, $device)->error)->toBe($error)
		->and(($this->count)([], 25, $device)->error)->toBe($error);
})->with([
	'hidden device'               => ['SELECT 1', 43, 'not_found'],
	'deleted device'              => ['DELETE FROM host WHERE id = 42', 42, 'not_found'],
	'name of a hidden device'     => ["UPDATE host SET description = 'edge' WHERE id = 43", 42, 'unresolved_device'],
	'hostname not known'          => ["UPDATE host SET hostname = 'Unknown' WHERE id = 42", 42, 'unresolved_device'],
	'resolver placeholder'        => ["UPDATE host SET hostname = 'unresolved-192.0.2.1' WHERE id = 42", 42, 'unresolved_device'],
	'empty description'           => ["UPDATE host SET description = ' ' WHERE id = 42", 42, 'unresolved_device']
]);

it('rejects a request it cannot answer as asked', function () {
	foreach ([['limit' => 0], ['limit' => 501], ['limit' => '5'], ['grouped' => 1], ['cursor' => 'x'], ['cursor' => []], ['cursor' => '1@2026-01-01 00:00:00']] as $filter) {
		expect(($this->search)($filter)->error)->toBe('invalid_request')
			->and(($this->count)($filter)->error)->toBe('invalid_request');
	}

	foreach ([['severity' => []], ['severity' => 'error'], ['severity' => ['err']], ['severity' => [3]], ['program' => 1],
		['facility_id' => '1'], ['removed'       => 'yes'], ['serverity' => ['error']]] as $filter) {
		expect(($this->search)($filter)->error)->toBe('invalid_request')
			->and(($this->count)($filter)->error)->toBe('invalid_request');
	}

	foreach ([[0, 42, 100, 200], [25, 0, 100, 200], [25, 42, -1, 200], [25, 42, 200, 200], [25, 42, 0, 2147483648]] as $request) {
		expect(SyslogMessage::search(...$request)->error)->toBe('invalid_request')
			->and(SyslogMessage::count(...$request)->error)->toBe('invalid_request');
	}
});

it('tells a failed read from no messages', function () {
	test_override('syslog_db_fetch_assoc_prepared', static fn () => false);
	expect(($this->search)()->error)->toBe('read_failed')
		->and(($this->count)()->error)->toBe('read_failed')
		->and(($this->count)()->count)->toBeNull();

	// The database functions would read the Cacti database without a connection.
	test_override('syslog_db_fetch_assoc_prepared', static fn () => throw new LogicException('The messages were read.'));
	$GLOBALS['syslog_cnn'] = null;
	expect(($this->search)()->error)->toBe('read_failed');

	test_override('db_fetch_assoc_prepared', fn ($sql) => str_contains($sql, 'FROM host AS h') ? false : $this->realms);
	expect(($this->count)()->error)->toBe('read_failed');

	// Without its realms, nobody can be shown to have access.
	test_override('db_fetch_assoc_prepared', static fn () => false);
	expect(($this->count)()->error)->toBe('access_denied');
});

it('finds the messages the Syslog tab shows for the same filters', function (bool $grouped, bool $removed) {
	$viewer = syslog_test_extract_function('syslog.php', 'get_syslog_messages');

	// The viewer calls this helper by name. Another test may already have loaded it from syslog.php.
	if (!function_exists('syslog_validate_view_sort')) {
		function syslog_validate_view_sort(string $tab): bool {
			return (syslog_test_extract_function('syslog.php', 'syslog_validate_view_sort'))($tab);
		}
	}

	$db     = $this->db;
	($this->sqliteFunction)('UNIX_TIMESTAMP', static fn () => time(), 0);
	($this->sqliteFunction)('DATE_FORMAT', static fn ($date, $format) => gmdate('YmdHis', strtotime($date . ' UTC')) . '000000', 2);
	($this->sqliteFunction)('LPAD', static fn ($n, $width, $fill) => str_pad((string) $n, $width, $fill, STR_PAD_LEFT), 3);
	($this->sqliteFunction)('CONCAT', static fn (...$parts) => implode('', $parts));
	($this->sqliteFunction)('RIGHT', static fn ($text, $width) => substr($text, -$width), 2);
	$db->exec('ALTER TABLE `log-store`.syslog_removed ADD replication_source_poller_id INT;
		ALTER TABLE `log-store`.syslog_removed ADD replication_source_event_id INT');
	test_override('get_order_string', static fn () => ' ORDER BY logtime DESC, seq DESC');
	// RIGHT is a reserved word in SQLite. Quote only the function name.
	test_override('syslog_db_fetch_assoc', static fn ($sql) => $db->query(str_replace('RIGHT(', '"RIGHT"(', $sql))->fetchAll(PDO::FETCH_ASSOC));

	$GLOBALS['request'] = [
		'host'     => '1,2', 'page' => 1, 'removal' => $removed ? '2' : '-1', 'grouping' => (int) $grouped,
		'date1'    => gmdate('Y-m-d H:i:s', 100), 'date2' => gmdate('Y-m-d H:i:s', 199),
		'eprogram' => '-1', 'efacility' => '-1'
	];
	$where              = '';
	$shown              = $viewer($where, 100, 'syslog');
	$GLOBALS['request'] = [];

	$compare = static fn ($rows) => array_map(static fn ($row) => [
		(int) $row['seq'], $row['logtime'], $row['message'], $row['program'], (int) $row['priority_id'], (int) $row['facility_id'], (int) ($row['occurrence_count'] ?? 1)
	], $rows);
	expect($shown)->toHaveCount($removed ? 1 : ($grouped ? 2 : 3))
		->and($compare(($this->search)(['grouped' => $grouped, 'removed' => $removed])->messages))->toBe($compare($shown));
})->with(['separate' => false, 'grouped' => true])->with(['kept' => false, 'removed' => true]);

describe('the search_messages.php command', function () {
	beforeEach(function () {
		// Run the real command beside stand-ins for Cacti and the message class.
		$this->root = sys_get_temp_dir() . '/syslog-search-' . bin2hex(random_bytes(4));
		mkdir($this->root . '/include', 0700, true);
		mkdir($this->root . '/plugins/syslog/cli', 0700, true);
		mkdir($this->root . '/plugins/syslog/includes', 0700);
		$this->files = [
			'include/cli_check.php'                      => "<?php const COPYRIGHT_YEARS = '2026';",
			'plugins/syslog/setup.php'                   => "<?php function plugin_syslog_version() { return ['version' => '9.9']; }
				function syslog_connect() { return defined('SYSLOG_DEFER_SCHEMA_REPAIR') && !getenv('SEARCH_NO_CONNECTION'); }",
			'plugins/syslog/includes/SyslogMessage.php'  => '<?php final class SyslogMessage {
				public static function search(...$request) { return (object) ["messages" => [$request, "\e[31m\xff"], "next_cursor" => "7@x", "error" => getenv("SEARCH_ERROR") ?: null]; }
				public static function count(...$request) { return (object) ["count" => $request, "error" => null]; } }',
			'plugins/syslog/cli/search_messages.php'     => file_get_contents(dirname(__DIR__, 2) . '/cli/search_messages.php')
		];

		foreach ($this->files as $name => $source) {
			file_put_contents($this->root . '/' . $name, $source);
		}

		$this->run = function (array $arguments, array $environment = []): array {
			$process = proc_open([PHP_BINARY, $this->root . '/plugins/syslog/cli/search_messages.php', ...$arguments],
				[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
			$output = stream_get_contents($pipes[1]);
			$errors = stream_get_contents($pipes[2]);

			return [proc_close($process), $output, $errors];
		};
	});

	afterEach(function () {
		foreach (array_keys($this->files) as $name) {
			unlink($this->root . '/' . $name);
		}

		foreach (['plugins/syslog/cli', 'plugins/syslog/includes', 'plugins/syslog', 'plugins', 'include', ''] as $directory) {
			rmdir($this->root . '/' . $directory);
		}
	});

	it('passes every option on and prints JSON without control characters', function () {
		[$status, $output, $errors] = ($this->run)(['--user-id=25', '--device-id=42', '--since=100', '--until=200', '--severity=error,alert',
			'--program=cron', '--facility-id=1', '--removed', '--grouped', '--limit=5', '--cursor=3@y']);
		$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
		expect($errors)->toBe('')->and($status)->toBe(0)
			->and(array_slice($result['messages'][0], 0, 4))->toBe([25, 42, 100, 200])
			->and($result['messages'][0][4])->toEqual([
				'removed'     => true, 'severity' => ['error', 'alert'], 'program' => 'cron',
				'facility_id' => 1, 'grouped' => true, 'limit' => 5, 'cursor' => '3@y'
			])
			->and($result['next_cursor'])->toBe('7@x')->and([$result['since'], $result['until']])->toBe([100, 200])
			->and($output)->not->toContain("\e");
	});

	it('reads the last hour when no time is given and can print only the count', function () {
		[$status, $output] = ($this->run)(['--user-id=25', '--device-id=42', '--count']);
		$request           = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['count'];
		expect($status)->toBe(0)
			->and($request[3] - $request[2])->toBe(3600)
			->and(abs(time() - $request[3]))->toBeLessThan(60)
			->and($request[4])->toBe(['removed' => false]);
	});

	it('stops on a mistake instead of searching for something else', function (array $arguments, string $error) {
		[$status, $output, $errors] = ($this->run)($arguments);
		expect($status)->toBe(1)->and($output)->toBe('')->and($errors)->toContain($error);
	})->with([
		'mistyped option' => [['--user-id=25', '--device-id=42', '--serverity=error'], '--serverity=error'],
		'missing value'   => [['--user-id=25', '--device-id=42', '--program'], '--program'],
		'repeated option' => [['--user-id=25', '--user-id=1', '--device-id=42'], '--user-id=1'],
		'bare word'       => [['--user-id=25', '--device-id=42', 'error'], 'error'],
		'no device'       => [['--user-id=25'], '--device-id are required'],
		'not a number'    => [['--user-id=25', '--device-id=edge'], '--device-id needs a whole number'],
		'moving window'   => [['--user-id=25', '--device-id=42', '--since=100', '--cursor=3@110'], '--cursor needs the --since and --until'],
		'paged count'     => [['--user-id=25', '--device-id=42', '--count', '--limit=5'], '--count takes no']
	]);

	it('reports why a search failed', function () {
		expect(($this->run)(['--user-id=25', '--device-id=42'], ['SEARCH_ERROR' => 'not_found']))
			->toBe([1, '', 'ERROR: not_found: The device does not exist or the user may not view it.' . PHP_EOL])
			->and(($this->run)(['--user-id=25', '--device-id=42'], ['SEARCH_NO_CONNECTION' => '1'])[2])->toContain('Unable to connect');
	});

	it('prints its usage and version', function () {
		[$status, $help] = ($this->run)(['--help']);
		expect($status)->toBe(0)->and($help)->toContain('usage: search_messages.php')
			->and(($this->run)(['--version'])[1])->toBe('Syslog Message Search Utility, Version 9.9, 2026' . PHP_EOL);
	});
});
