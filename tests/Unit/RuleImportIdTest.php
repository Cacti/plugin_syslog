<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

afterEach(function () {
	syslog_test_reset_globals();
});

/**
 * Run one rule import with an existing row for 'known-hash' (id 9) and return the saved rows.
 *
 * @return array<int, array<string, mixed>>
 */
function rule_import_id_run(string $file, string $function, string $payload): array {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default']    = 'syslogdb';
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['request']['import_text'] = $payload;

	$import = syslog_test_extract_function($file, $function);

	test_override('db_fetch_assoc_prepared', static fn($sql) => str_contains($sql, 'plugin_realms') ? [['id' => 2]] : []);
	test_override('syslog_db_column_exists', static fn() => true);
	test_override('syslog_db_fetch_cell_prepared', static fn($sql, $params) => ($params[0] ?? '') === 'known-hash' ? 9 : false);
	test_override('syslog_db_fetch_assoc_prepared', static fn() => []);

	$saved = [];

	test_override('sql_save', function ($row) use (&$saved) {
		$saved[] = $row;

		return 1;
	});

	$import();

	return $saved;
}

it('does not let an imported removal rule choose the row id', function () {
	$saved = rule_import_id_run('syslog_removal.php', 'removal_import', json_encode(['version' => 1, 'table' => 'syslog_remove', 'templates' => [[
		'hash' => 'known-hash', 'id' => 77, 'name' => 'Imported', 'type' => 'messagec', 'message' => 'noise', 'method' => 'del',
	]]]));

	expect($saved)->toHaveCount(1)
		->and((int) $saved[0]['id'])->toBe(9);
});

it('does not let an imported report choose the row id, and converts an HH:MM send time', function () {
	if (!function_exists('xml2array')) {
		// Cacti core's lib/xml.php shape: template element => [column => value].
		function xml2array($xml) {
			return json_decode(json_encode(simplexml_load_string($xml)), true);
		}
	}

	$saved = rule_import_id_run('syslog_reports.php', 'report_import', '<templates><template1><hash>known-hash</hash><id>77</id>'
		. '<name>Imported</name><type>messagec</type><message>noise</message><timespan>86400</timespan><timepart>13:30</timepart></template1></templates>');

	expect($saved)->toHaveCount(1)
		->and((int) $saved[0]['id'])->toBe(9)
		->and($saved[0]['timepart'])->toBe(48600);
});

it('inserts an imported rule without a hash as a new row', function () {
	$saved = rule_import_id_run('syslog_removal.php', 'removal_import', json_encode(['version' => 1, 'table' => 'syslog_remove', 'templates' => [[
		'id' => 77, 'name' => 'No hash', 'type' => 'messagec', 'message' => 'noise', 'method' => 'del',
	]]]));

	expect($saved)->toHaveCount(1)
		->and($saved[0]['id'])->toBe(0)
		->and($saved[0]['name'])->toBe('No hash');
});

it('matches an existing rule whose hash fits the column, as before, on every import', function () {
	$saved = rule_import_id_run('syslog_removal.php', 'removal_import', json_encode(['version' => 1, 'table' => 'syslog_remove', 'templates' => [
		['hash' => 'known-hash', 'name' => 'First', 'type' => 'messagec', 'message' => 'noise', 'method' => 'del'],
		['hash' => 'known-hash', 'name' => 'Second', 'type' => 'messagec', 'message' => 'noise', 'method' => 'del'],
	]]));

	expect(array_column($saved, 'id'))->toBe([9, 9])
		->and(array_column($saved, 'hash'))->toBe(['known-hash', 'known-hash']);
});

it('stores and matches an imported hash longer than the column under one that fits', function ($hash) {
	syslog_load_plugin_source('includes/functions.php');

	$stored = [];
	test_override('syslog_db_column_exists', static fn() => true);
	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params) use (&$stored) {
		return $stored[$params[0]] ?? false;
	});

	// The second import of the same file finds the rule the first one stored.
	$first = syslog_rule_import_row('syslog_alert', ['hash' => $hash, 'name' => 'Imported']);
	$stored[$first['hash']] = 9;
	$second = syslog_rule_import_row('syslog_alert', ['hash' => $hash, 'name' => 'Imported']);

	expect($first['id'])->toBe(0)
		->and($first['hash'])->toBe(substr(hash('sha256', (string) $hash), 0, 32))
		->and($second['id'])->toBe(9)
		->and($second['hash'])->toBe($first['hash']);
})->with([
	'40 hex characters' => [str_repeat('ab', 20)],
	'a long name'       => ['ssh brute force rule from the shared library'],
	'33 characters'     => [str_repeat('n', 33)],
]);

it('keeps a hash of up to 32 characters and looks up no rule for a missing one', function () {
	syslog_load_plugin_source('includes/functions.php');

	$lookups = 0;
	test_override('syslog_db_column_exists', static fn() => true);
	test_override('syslog_db_fetch_cell_prepared', function () use (&$lookups) {
		$lookups++;

		return false;
	});

	expect(syslog_import_hash(str_repeat('é', 32)))->toBe(str_repeat('é', 32))
		->and(syslog_import_hash(12345))->toBe('12345')
		->and(syslog_rule_import_row('syslog_remove', ['hash' => [], 'name' => 'Empty element'])['hash'])->toBe('')
		->and(syslog_rule_import_row('syslog_remove', ['hash' => '', 'name' => 'Blank'])['id'])->toBe(0)
		->and($lookups)->toBe(0);
});

it('stamps an imported rule with the import time and the importing user', function (string $file, string $function, string $payload) {
	if (!function_exists('xml2array')) {
		function xml2array($xml) {
			return json_decode(json_encode(simplexml_load_string($xml)), true);
		}
	}

	$_SESSION['sess_user_id'] = 7;
	test_override('get_username', static fn($id) => $id === 7 ? 'importer' : 'wrong user');

	$before = time();
	$saved  = rule_import_id_run($file, $function, $payload);

	expect($saved)->toHaveCount(1)
		->and($saved[0]['user'])->toBe('importer')
		->and($saved[0]['date'])->toBeGreaterThanOrEqual($before)->toBeLessThanOrEqual(time());
})->with([
	'removal rule' => ['syslog_removal.php', 'removal_import', json_encode(['version' => 1, 'table' => 'syslog_remove', 'templates' => [[
		'name' => 'Imported', 'type' => 'messagec', 'message' => 'noise', 'method' => 'del', 'user' => 'exporter', 'date' => 12345,
	]]])],
	'report'       => ['syslog_reports.php', 'report_import', '<templates><template1><hash>known-hash</hash><name>Imported</name>'
		. '<type>messagec</type><message>noise</message><user>exporter</user><date>0</date></template1></templates>'],
]);
