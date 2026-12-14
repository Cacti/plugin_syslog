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

/**
 * Run syslog_flag_rule_sync() with remotes 3, 4 and 5 and the given syslog_status rows.
 *
 * @return array{marked: int, ids: array, saved: array, logs: array, pollers_sql: string}
 */
function rule_sync_run(array $settings, array $status, array $reports = [['id' => 1, 'lastsent' => 100]]): array {
	syslog_test_reset_globals();
	syslog_load_plugin_source('includes/processing.php');
	$GLOBALS['syslogdb_default'] = 'syslog';
	$GLOBALS['rule_sync']        = ['ids' => [], 'saved' => [], 'logs' => [], 'pollers_sql' => ''];

	test_override('read_config_option', fn ($name) => $settings[$name] ?? '');
	test_override('syslog_db_fetch_assoc', function ($sql) use ($status, $reports) {
		if (str_contains($sql, 'syslog_status')) {
			return array_map(fn ($name, $row) => ['name' => $name, 'value' => $row[0], 'updated' => (string) $row[1]], array_keys($status), $status);
		}

		return str_contains($sql, '`syslog_reports`') ? $reports : [['id' => 1, 'name' => 'rule']];
	});
	test_override('db_fetch_assoc_prepared', function ($sql) {
		$GLOBALS['rule_sync']['pollers_sql'] = $sql;

		return [['id' => 3, 'name' => 'site3', 'sync_interval' => '7200'], ['id' => 4, 'name' => 'site4', 'sync_interval' => '7200'], ['id' => 5, 'name' => 'site5', 'sync_interval' => '900']];
	});
	$execute = function ($sql, $params) {
		if (str_contains($sql, 'UPDATE poller')) {
			$GLOBALS['rule_sync']['ids'][] = $params[0];
		} else {
			$GLOBALS['rule_sync']['saved'][$params[0]] = $params[1];
		}

		return true;
	};
	test_override('db_execute_prepared', $execute);
	test_override('syslog_db_execute_prepared', $execute);
	test_override('cacti_log', function ($text) {
		$GLOBALS['rule_sync']['logs'][] = $text;
	});

	return ['marked' => syslog_flag_rule_sync()] + $GLOBALS['rule_sync'];
}

/** The fingerprint of the fixture's rules, with the given report send time. */
function rule_sync_current(int $lastsent = 100): string {
	syslog_load_plugin_source('includes/processing.php');
	$rule = [['id' => 1, 'name' => 'rule']];

	return syslog_rule_checksum(['syslog_alert' => $rule, 'syslog_device_rule' => $rule, 'syslog_remove' => $rule, 'syslog_reports' => [['id' => 1, 'lastsent' => $lastsent]]]);
}

const RULE_SYNC_ON = ['syslog_remote_enabled' => 'on', 'syslog_remote_sync_rules' => 'on'];

afterEach(fn () => syslog_test_reset_globals());

it('marks only the remotes whose last copy differs from the current rules', function () {
	$current = rule_sync_current();
	$result  = rule_sync_run(RULE_SYNC_ON, [
		'rules_synced_3' => [$current, time() - 50],
		'rules_synced_4' => ['older rules', time() - 50],
	]);

	expect($result['marked'])->toBe(2)
		->and($result['ids'])->toBe([4, 5])
		->and($result['saved'])->toBe(['rules_marked_4' => "$current:1", 'rules_marked_5' => "$current:1"])
		->and(implode("\n", $result['logs']))->toContain('Remote Data Collector(s) site4, site5 are out of date; Cacti will sync them at the next poller run');
});

it('ignores report send times, which each collector keeps', function () {
	$result = rule_sync_run(RULE_SYNC_ON, [
		'rules_synced_3' => [rule_sync_current(100), time()],
		'rules_synced_4' => [rule_sync_current(100), time()],
		'rules_synced_5' => [rule_sync_current(100), time()],
	], [['id' => 1, 'lastsent' => 900]]);

	expect($result['marked'])->toBe(0)
		->and($result['logs'])->toBe([]);
});

it('marks a remote still out of date again only after 5 minutes, but at once for a new change', function () {
	$current = rule_sync_current();
	$result  = rule_sync_run(RULE_SYNC_ON, [
		'rules_marked_3' => ["$current:1", time() - 60],
		'rules_marked_4' => ["$current:1", time() - 400],
		'rules_marked_5' => ['older rules:6', time() - 10],
	]);

	expect($result['ids'])->toBe([4, 5])
		->and($result['saved'])->toBe(['rules_marked_4' => "$current:2", 'rules_marked_5' => "$current:1"]);
});

it('doubles the wait after each mark that brought no sync, up to the Sync Interval', function (int $tries, int $age, bool $marked) {
	$current = rule_sync_current();
	$result  = rule_sync_run(RULE_SYNC_ON, [
		'rules_synced_4' => [$current, time()],
		'rules_synced_5' => [$current, time()],
		'rules_marked_3' => ["$current:$tries", time() - $age],
	]);

	expect($result['ids'])->toBe($marked ? [3] : [])
		->and($result['saved'])->toBe($marked ? ['rules_marked_3' => $current . ':' . ($tries + 1)] : []);
})->with([
	'second try waits 10 minutes'      => [2, 590, false],
	'second try after 10 minutes'      => [2, 610, true],
	'fifth try waits 80 minutes'       => [5, 4790, false],
	'fifth try after 80 minutes'       => [5, 4810, true],
	'capped at the 2 hour interval'    => [9, 7210, true],
	'still capped after many tries'    => [40, 7190, false],
]);

it('waits no longer than a short Sync Interval', function () {
	$current = rule_sync_current();
	$result  = rule_sync_run(RULE_SYNC_ON, [
		'rules_synced_3' => [$current, time()],
		'rules_synced_4' => [$current, time()],
		'rules_marked_5' => ["$current:6", time() - 910],
	]);

	expect($result['ids'])->toBe([5]);
});

it('asks only for the remotes Cacti syncs when they are marked', function () {
	$sql = rule_sync_run(RULE_SYNC_ON, [])['pollers_sql'];

	expect($sql)->toContain("disabled = ''")
		->toContain('sync_interval != 0')
		->toContain("IFNULL(requires_sync, '') != 'on'")
		->toContain("dbhost NOT IN ('localhost', '127.0.0.1', '')");
});

it('leaves the remotes alone unless rules sync is on', function (array $settings) {
	$result = rule_sync_run($settings, []);

	expect($result['marked'])->toBe(0)
		->and($result['ids'])->toBe([]);
})->with([
	'remote collection off' => [['syslog_remote_sync_rules' => 'on']],
	'rules sync off'        => [['syslog_remote_enabled' => 'on']],
]);
