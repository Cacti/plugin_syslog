<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Strip Domains removes only a whole trailing ".domain" from incoming hosts,
 * for every entry of the documented "a.com, b.com" list.
 */

function strip_domains_calls(string $setting): array {
	$GLOBALS['syslogdb_default'] = 'syslogdb';
	$calls = [];

	test_override('read_config_option', fn ($name) => $name === 'syslog_domains' ? $setting : '');
	test_override('syslog_db_execute_prepared', function ($sql, $params) use (&$calls) {
		$calls[] = ['sql' => $sql, 'params' => $params];

		return true;
	});
	syslog_load_plugin_source('includes/functions.php');

	syslog_strip_incoming_domains(42);

	return $calls;
}

it('strips every listed domain, trimming spaces, dots and empty entries', function () {
	$calls = strip_domains_calls(' mail.example.com, example.org,, .corp.lan. ');

	expect(array_map(fn ($call) => $call['params'], $calls))->toBe([
		[17, 17, '.mail.example.com', 17, 42],
		[12, 12, '.example.org', 12, 42],
		[9, 9, '.corp.lan', 9, 42],
	]);
});

it('removes only the matched suffix instead of everything after the first dot', function () {
	$sql = strip_domains_calls('example.com')[0]['sql'];

	expect($sql)->toContain('SET host = LEFT(host, CHAR_LENGTH(host) - ?)')
		->toContain('WHERE RIGHT(host, ?) = ?')
		->not->toContain('SUBSTRING_INDEX')
		->not->toContain('LIKE');
});

it('does nothing when no domains are configured', function () {
	expect(strip_domains_calls(''))->toBe([])
		->and(strip_domains_calls(' , '))->toBe([]);
});
