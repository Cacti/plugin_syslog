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

it('drops all remote plugin tables and settings only for a full uninstall on the main poller', function ($method, $poller, $expected, $settings) {
	$setup = plugin_test_read_source('setup.php');
	preg_match('/^function plugin_syslog_uninstall\(\): void \{.*?^\}/ms', $setup, $match);
	$body = str_replace('__DIR__', var_export(dirname(__DIR__, 2), true), $match[0]);
	$script = '<?php ' . '$config = ["poller_id" => ' . $poller . ']; $syslogdb_default = "syslogdb"; $drops = []; $settings = [];' .
		'function syslog_determine_config() {} function syslog_connect() {} ' .
		'function isset_request_var($name) { return $name === "uninstall_method"; } ' .
		'function get_nfilter_request_var($name) { return ' . var_export($method, true) . '; } ' .
		'function syslog_db_execute($sql) { return true; } ' .
		'function db_execute_prepared($sql, $params = [], $log = true, $conn = false) { if (str_contains($sql, "settings WHERE name LIKE")) { $GLOBALS["settings"][] = [$sql, $params, $conn]; } return true; } ' .
		'function db_fetch_assoc($sql) { return [["id" => 3]]; } function poller_connect_to_remote($id) { return "remote-" . $id; } ' .
		'function api_plugin_drop_remote_table($table) { $GLOBALS["drops"][] = $table; } ' .
		$body . ' plugin_syslog_uninstall(); echo json_encode([$drops, $settings]);';
	$file = tempnam(sys_get_temp_dir(), 'syslog-uninstall-');
	try {
		file_put_contents($file, $script);
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file), $output, $status);
		expect($status)->toBe(0)
			->and(json_decode(implode("\n", $output), true))->toBe([$expected, $settings]);
	} finally {
		unlink($file);
	}
})->with([
	['all', 1, ['syslog', 'syslog_removed', 'syslog_programs', 'syslog_status', 'syslog_device_rule', 'syslog_recommendations', 'syslog_alert_counts', 'syslog_alert_suppression', 'syslog_threshold_state', 'syslog_threshold_messages', 'syslog_incoming', 'syslog_threshold_recovery_queue', 'syslog_alert', 'syslog_remove', 'syslog_reports', 'syslog_facilities', 'syslog_statistics', 'syslog_host_facilities', 'syslog_priorities', 'syslog_logs', 'syslog_hosts', 'syslog_saved_searches', 'syslog_dashboard_panels', 'syslog_dashboards', 'syslog_dashboards_perm', 'syslog_saved_searches_perm', 'syslog_replication_output', 'syslog_replication_receipts', 'syslog_replication_collectors', 'syslog_replication_recovery', 'syslog_api_providers', 'syslog_api_receipts', 'syslog_api_episodes'], [
		['DELETE FROM settings WHERE name LIKE ?', ['syslog\\_%'], false],
		['DELETE FROM settings WHERE name LIKE ?', ['syslog\\_%'], 'remote-3'],
	]],
	['data', 1, [], []],
	['all', 2, [], []],
]);

it('directs a CLI uninstall without a removal choice to Plugin Management', function () {
	$setup = plugin_test_read_source('setup.php');
	preg_match('/^function plugin_syslog_uninstall\(\): void \{.*?^\}/ms', $setup, $match);
	$body   = str_replace('__DIR__', var_export(dirname(__DIR__, 2), true), $match[0]);
	$script = '<?php function isset_request_var($name) { return false; } ' .
		'function __($text, $domain) { return $text; } ' .
		'function syslog_connect() { exit(2); } function syslog_determine_config() {} ' .
		$body . ' plugin_syslog_uninstall();';
	$file = tempnam(sys_get_temp_dir(), 'syslog-cli-');

	try {
		file_put_contents($file, $script);
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $output, $status);
		expect($status)->toBe(1)
			->and(implode("\n", $output))->toContain('Plugin Management');
	} finally {
		unlink($file);
	}
});
