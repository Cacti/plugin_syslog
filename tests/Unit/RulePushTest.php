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

function rule_push_run(array $settings, array $stored, array $connections): array {
	syslog_test_reset_globals();
	syslog_load_plugin_source('includes/processing.php');
	$GLOBALS['syslogdb_default'] = 'syslog';
	$GLOBALS['syslog_cnn']       = new stdClass();
	$GLOBALS['rule_push']        = ['saved' => [], 'logs' => [], 'connects' => []];

	test_override('read_config_option', fn ($name) => $settings[$name] ?? '');
	test_override('syslog_db_fetch_assoc', fn ($sql) => str_starts_with($sql, 'CHECKSUM TABLE') ? [['Table' => 'syslog.syslog_alert', 'Checksum' => '42']] : []);
	test_override('db_fetch_assoc_prepared', fn () => [['id' => 2], ['id' => 3], ['id' => 4]]);
	test_override('syslog_db_fetch_cell_prepared', fn ($sql, $params) => $stored[$params[0]] ?? '');
	test_override('poller_connect_to_remote', function ($id) use ($connections) {
		$GLOBALS['rule_push']['connects'][] = $id;

		// The local connection makes syslog_replace_data() succeed without writing; any other object fails.
		return ($connections[$id] ?? '') === 'ok' ? $GLOBALS['syslog_cnn'] : (($connections[$id] ?? '') === 'fail' ? new stdClass() : false);
	});
	test_override('syslog_db_execute_prepared', function ($sql, $params) {
		if (str_contains($sql, 'syslog_status')) {
			$GLOBALS['rule_push']['saved'][$params[0]] = $params[1];
		}

		return true;
	});
	test_override('cacti_log', function ($text) {
		$GLOBALS['rule_push']['logs'][] = $text;
	});

	return ['pushed' => syslog_push_rules()] + $GLOBALS['rule_push'];
}

it('copies changed rules only to remotes that do not have them', function () {
	$current = hash('sha256', json_encode([['Table' => 'syslog.syslog_alert', 'Checksum' => '42']]));
	$result  = rule_push_run(
		['syslog_remote_enabled' => 'on', 'syslog_remote_sync_rules' => 'on', 'poller_interval' => '60'],
		['rules_pushed_3' => $current],
		[2 => 'ok', 4 => 'fail']
	);

	expect($result['pushed'])->toBe(1)
		->and($result['connects'])->toBe([2, 4])
		->and($result['saved'])->toBe(['rules_pushed_2' => $current])
		->and(implode("\n", $result['logs']))->toContain('Unable to replicate Syslog rule table syslog_alert')
		->toContain('Sent the changed Syslog rules to 1 Remote Data Collector(s)');
});

it('leaves remotes alone unless rules sync is on', function (array $settings) {
	$result = rule_push_run($settings, [], [2 => 'ok', 3 => 'ok', 4 => 'ok']);

	expect($result['pushed'])->toBe(0)
		->and($result['connects'])->toBe([]);
})->with([
	'remote collection off' => [['syslog_remote_sync_rules' => 'on']],
	'rules sync off'        => [['syslog_remote_enabled' => 'on']],
]);
