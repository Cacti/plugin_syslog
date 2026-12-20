<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// Rule text and host filters reach SQL as bound values or as checked integers.

beforeEach(function () {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default'] = 'syslogdb';
});

it('binds the match value of every simple report type', function (string $type, string $where, string $value) {
	$report = ['type' => $type, 'message' => "o'brien?"];
	$params = ['stale'];
	$sql    = syslog_get_report_sql($report, $params);

	expect($sql)->toEndWith($where)
		->and($sql)->not->toContain('brien')
		->and($params)->toBe([$value]);
})->with([
	'begins with' => ['messageb', 'WHERE message LIKE ?', "o'brien?%"],
	'contains'    => ['messagec', 'WHERE message LIKE ?', "%o'brien?%"],
	'ends with'   => ['messagee', 'WHERE message LIKE ?', "%o'brien?"],
	'host'        => ['host', 'WHERE sh.host = ?', "o'brien?"],
	'facility'    => ['facility', 'WHERE sf.facility = ?', "o'brien?"],
	'program'     => ['program', 'WHERE sp.program = ?', "o'brien?"],
]);

it('binds the match value of every simple removal rule type', function (string $type, string $where, string $value, string $method) {
	$calls = [];

	test_override('syslog_db_fetch_assoc', static fn ($sql) => str_contains($sql, '`syslog_remove`')
		? [['name' => 'Rule', 'type' => $type, 'method' => $method, 'message' => "o'brien?"]] : []);
	test_override('syslog_db_fetch_assoc_prepared', static function ($sql, $params = []) use (&$calls) {
		$calls[] = [$sql, $params];

		return [];
	});
	test_override('syslog_db_execute_prepared', static function ($sql, $params = []) use (&$calls) {
		$calls[] = [$sql, $params];

		return true;
	});

	syslog_manage_items('syslog', 'syslog_removed');

	$calls = array_values(array_filter($calls, static fn ($call) => str_contains($call[0], $where)));

	expect($calls)->toHaveCount(1)
		->and(ltrim($calls[0][0]))->toStartWith($method === 'del' ? 'DELETE FROM' : 'SELECT seq')
		->and($calls[0][0])->not->toContain('brien')
		->and($calls[0][1])->toBe([$value]);
})->with([
	'facility'    => ['facility', 'WHERE facility = ?)', "o'brien?"],
	'host'        => ['host', 'WHERE host = ?)', "o'brien?"],
	'begins with' => ['messageb', 'WHERE message LIKE ?', "o'brien?%"],
	'contains'    => ['messagec', 'WHERE message LIKE ?', "%o'brien?%"],
	'ends with'   => ['messagee', 'WHERE message LIKE ?', "%o'brien?"],
])->with(['del', 'trans']);

it('keeps a SQL expression removal rule as the whole condition', function () {
	$calls = [];

	test_override('syslog_db_fetch_assoc', static fn ($sql) => str_contains($sql, '`syslog_remove`')
		? [['name' => 'Rule', 'type' => 'sql', 'method' => 'del', 'message' => "message = 'a?' OR host_id = 3"]] : []);
	test_override('syslog_db_execute_prepared', static function ($sql, $params = []) use (&$calls) {
		$calls[] = [$sql, $params];

		return true;
	});

	syslog_manage_items('syslog', 'syslog_removed');

	$calls = array_values(array_filter($calls, static fn ($call) => str_contains($call[0], 'DELETE FROM')));

	expect($calls)->toHaveCount(1)
		->and($calls[0][0])->toEndWith("WHERE (message = 'a?' OR host_id = 3)")
		->and($calls[0][1])->toBe([]);
});

it('puts only positive integers into the host filter', function (string $request, string $filter) {
	test_override('isempty_request_var', static fn () => false);
	test_override('get_nfilter_request_var', static fn () => $request);

	sql_hosts_where('syslog');

	expect($GLOBALS['hostfilter'])->toBe($filter);
})->with([
	'two hosts'       => ['3,7', ' host_id IN(3,7)'],
	'padded number'   => ['3,007', ' host_id IN(3,7)'],
	'all hosts'       => ['0', ''],
]);
