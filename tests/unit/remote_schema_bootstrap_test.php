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

it('initializes collector schema before returning a usable connection without recursive repair', function ($poller, $enabled, $repair_ok, $expected, $calls, $legacy_main = false, $plugin_enabled = true, $lifecycle = false, $upgrading = false) {
	$source = plugin_test_read_source('setup.php');
	preg_match('/^function syslog_connect\(\): bool \{.*?^\}/ms', $source, $match);
	$dir = sys_get_temp_dir() . '/syslog-connect-' . bin2hex(random_bytes(6));
	mkdir($dir . '/includes', 0700, true);
	foreach (['functions.php', 'database.php', 'recommendations.php'] as $name) {
		file_put_contents($dir . '/includes/' . $name, '<?php');
	}
	file_put_contents($dir . '/includes/installer.php', '<?php function syslog_upgrade_background_running() { return ' . var_export($upgrading, true) . '; }');
	file_put_contents($dir . '/includes/schema.php', '<?php function syslog_ensure_table_structures() { $GLOBALS["repairs"]++; if (!syslog_connect()) { throw new RuntimeException("Recursive connection failed"); } return ' . var_export($repair_ok, true) . '; }');
	file_put_contents($dir . '/config.php', '<?php $use_cacti_db = true;');
	$body = str_replace('__DIR__', var_export($dir, true), $match[0]);
	$script = '<?php ' . ($lifecycle ? 'define("IN_PLUGIN_INSTALL", 1); ' : '') . 'define("SYSLOG_CONFIG", ' . var_export($dir . '/config.php', true) . '); ' .
		'$config = ["poller_id" => ' . $poller . ', "syslog_remote_db" => true]; $expected_cnn = (object) []; $local_db_cnn_id = ' . ($legacy_main ? 'null' : '$expected_cnn') . '; $database_hostname = "localhost"; $database_port = 3306; $database_default = "cacti"; $database_sessions = ["localhost:3306:cacti" => $expected_cnn]; $repairs = 0; ' .
		'function api_plugin_is_enabled($name) { return ' . var_export($plugin_enabled, true) . '; } function syslog_determine_config() {} function read_config_option($name) { return ' . var_export($enabled, true) . '; } ' .
		$body . ' echo json_encode([syslog_connect(), syslog_connect(), $repairs, $syslog_cnn === $expected_cnn]);';
	file_put_contents($dir . '/run.php', $script);
	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/run.php'), $output, $status);
		expect($status)->toBe(0)
			->and(json_decode(implode("\n", $output), true))->toBe([$expected, $expected, $calls, true]);
	} finally {
		foreach (glob($dir . '/includes/*') as $file) { unlink($file); }
		foreach (glob($dir . '/*') as $file) { if (is_file($file)) { unlink($file); } }
		rmdir($dir . '/includes');
		rmdir($dir);
	}
})->with([
	[3, 'on', true, true, 1],
	[3, 'on', false, false, 2],
	[1, 'on', true, true, 1],
	[1, 'on', true, true, 1, true],
	[3, '', true, true, 0],
	[1, '', true, true, 1],
	[1, 'on', false, false, 2],
	[1, 'on', true, true, 0, false, false],
	[3, 'on', true, true, 0, false, false],
	[1, 'on', true, true, 0, false, true, true],
	[3, 'on', true, true, 0, false, true, true],
	// A running cli/syslog_schema.php upgrade repairs the schema, so a page load or poller hook leaves it alone.
	[1, 'on', true, true, 0, false, true, false, true],
	[3, 'on', true, true, 0, false, true, false, true],
]);


it('does not launch processing or query pipeline state when database repair fails', function ($connected, $expected, $plugin_enabled = true) {
	$source = plugin_test_read_source('includes/processing.php');
	preg_match('/^function syslog_poller_bottom\(\): void \{.*?^\}/ms', $source, $match);
	$body = str_replace('__DIR__', var_export(dirname(__DIR__, 2) . '/includes', true), $match[0]);
	$script = '<?php $config = ["base_path" => "/cacti"]; $calls = []; ' .
		'function api_plugin_is_enabled($name) { return ' . var_export($plugin_enabled, true) . '; } function syslog_config_safe() { return true; } ' .
		'function syslog_connect() { return ' . var_export($connected, true) . '; } ' .
		'function cacti_log(...$args) { $GLOBALS["calls"][] = "error"; } ' .
		'function syslog_pipeline_health_check() { $GLOBALS["calls"][] = "health"; } ' .
		'function syslog_status_set(...$args) { $GLOBALS["calls"][] = "status"; } ' .
		'function read_config_option($name) { return "/usr/bin/php"; } ' .
		'function cacti_escapeshellarg($value) { return escapeshellarg($value); } ' .
		'function exec_background(...$args) { $GLOBALS["calls"][] = "launch"; } ' .
		$body . ' syslog_poller_bottom(); echo json_encode($calls);';
	$file = tempnam(sys_get_temp_dir(), 'syslog-schema-gate-');
	try {
		file_put_contents($file, $script);
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file), $output, $status);
		expect($status)->toBe(0)
			->and(json_decode(implode("\n", $output), true))->toBe($expected);
	} finally {
		unlink($file);
	}
})->with([
	[false, ['error']],
	[true, ['health', 'status', 'launch']],
	[true, [], false],
]);

it('makes the Main Collector database settings in the Syslog config file global (#550)', function () {
	$source = plugin_test_read_source('setup.php');
	preg_match('/^function syslog_connect\(\): bool \{.*?^\}/ms', $source, $match);
	$dir = sys_get_temp_dir() . '/syslog-connect-' . bin2hex(random_bytes(6));
	mkdir($dir . '/includes', 0700, true);
	foreach (['functions.php', 'database.php', 'recommendations.php', 'schema.php'] as $name) {
		file_put_contents($dir . '/includes/' . $name, '<?php');
	}
	$settings = [];
	foreach (['default', 'hostname', 'username', 'password', 'type', 'port', 'retries', 'ssl', 'ssl_key', 'ssl_cert', 'ssl_ca'] as $name) {
		$settings['syslog_replication_main_db_' . $name] = 'main_' . $name;
	}
	$config = '<?php $use_cacti_db = true; ';
	foreach ($settings as $name => $value) {
		$config .= '$' . $name . ' = ' . var_export($value, true) . '; ';
	}
	file_put_contents($dir . '/config.php', $config);
	$body = str_replace('__DIR__', var_export($dir, true), $match[0]);
	$script = '<?php define("SYSLOG_CONFIG", ' . var_export($dir . '/config.php', true) . '); ' .
		'$config = ["poller_id" => 3]; $local_db_cnn_id = (object) []; $database_hostname = "localhost"; $database_port = 3306; $database_default = "cacti"; $database_sessions = []; ' .
		'function api_plugin_is_enabled($name) { return false; } function syslog_determine_config() {} function read_config_option($name) { return ""; } ' .
		$body . ' syslog_connect(); $seen = []; foreach (' . var_export(array_keys($settings), true) . ' as $name) { $seen[$name] = $GLOBALS[$name] ?? null; } echo json_encode($seen);';
	file_put_contents($dir . '/run.php', $script);
	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/run.php'), $output, $status);
		expect($status)->toBe(0)
			->and(json_decode(implode("\n", $output), true))->toBe($settings);
	} finally {
		foreach (glob($dir . '/includes/*') as $file) { unlink($file); }
		foreach (glob($dir . '/*') as $file) { if (is_file($file)) { unlink($file); } }
		rmdir($dir . '/includes');
		rmdir($dir);
	}
});
