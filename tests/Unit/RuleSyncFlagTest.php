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

function rule_sync_run(array $settings, string $stored, array $reports): array {
	syslog_test_reset_globals();
	syslog_load_plugin_source('includes/processing.php');
	$GLOBALS['syslogdb_default'] = 'syslog';
	$GLOBALS['rule_sync']        = ['saved' => [], 'flagged' => 0, 'logs' => []];

	test_override('read_config_option', fn ($name) => $settings[$name] ?? '');
	test_override('syslog_db_fetch_assoc', fn ($sql) => str_contains($sql, '`syslog_reports`') ? $reports : [['id' => 1, 'name' => 'rule']]);
	test_override('syslog_db_fetch_cell_prepared', fn () => $stored);
	test_override('db_execute', function ($sql) {
		$GLOBALS['rule_sync']['flagged'] += (int) str_contains($sql, "SET requires_sync = 'on'");

		return true;
	});
	test_override('syslog_db_execute_prepared', function ($sql, $params) {
		$GLOBALS['rule_sync']['saved'][$params[0]] = $params[1];

		return true;
	});
	test_override('cacti_log', function ($text) {
		$GLOBALS['rule_sync']['logs'][] = $text;
	});

	return ['changed' => syslog_flag_rule_sync()] + $GLOBALS['rule_sync'];
}

const RULE_SYNC_ON = ['syslog_remote_enabled' => 'on', 'syslog_remote_sync_rules' => 'on'];

afterEach(fn () => syslog_test_reset_globals());

it('marks the remotes for a sync once when the rules change', function () {
	$first = rule_sync_run(RULE_SYNC_ON, '', [['id' => 1, 'lastsent' => 100]]);

	expect($first['changed'])->toBeTrue()
		->and($first['flagged'])->toBe(1)
		->and($first['saved'])->toHaveKey('rules_checksum')
		->and(implode("\n", $first['logs']))->toContain('Remote Data Collectors will sync them at the next poller run');

	$again = rule_sync_run(RULE_SYNC_ON, $first['saved']['rules_checksum'], [['id' => 1, 'lastsent' => 100]]);

	expect($again['changed'])->toBeFalse()
		->and($again['flagged'])->toBe(0)
		->and($again['saved'])->toBe([]);
});

it('ignores report send times, which each collector keeps', function () {
	$sent  = rule_sync_run(RULE_SYNC_ON, '', [['id' => 1, 'lastsent' => 100]]);
	$later = rule_sync_run(RULE_SYNC_ON, $sent['saved']['rules_checksum'], [['id' => 1, 'lastsent' => 200]]);
	$edit  = rule_sync_run(RULE_SYNC_ON, $sent['saved']['rules_checksum'], [['id' => 1, 'lastsent' => 100, 'name' => 'daily']]);

	expect($later['flagged'])->toBe(0)
		->and($edit['flagged'])->toBe(1);
});

it('leaves the remotes alone unless rules sync is on', function (array $settings) {
	$result = rule_sync_run($settings, '', []);

	expect($result['changed'])->toBeFalse()
		->and($result['flagged'])->toBe(0);
})->with([
	'remote collection off' => [['syslog_remote_sync_rules' => 'on']],
	'rules sync off'        => [['syslog_remote_enabled' => 'on']],
]);
