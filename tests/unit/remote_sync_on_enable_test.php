<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Cacti copies the plugin state to Remote Data Collectors before it enables a
 * plugin, so after an install or enable the Main Collector's poller asks for a
 * sync that brings them the enabled plugin.
 */

beforeAll(function () {
	require_once __DIR__ . '/../../setup.php';
	require_once __DIR__ . '/../../includes/installer.php';
});

beforeEach(function () {
	syslog_test_reset_globals();
	$GLOBALS['__test_logs'] = [];
	test_override('cacti_log', function ($message) {
		$GLOBALS['__test_logs'][] = $message;
	});
});

it('marks the remotes Cacti syncs and logs how many', function () {
	$GLOBALS['config']['poller_id'] = 1;
	test_override('db_affected_rows', fn() => 2);

	expect(syslog_request_remote_sync())->toBe(2);
	expect($GLOBALS['__test_db_calls'])->toHaveCount(1);
	expect(preg_replace('/\s+/', ' ', $GLOBALS['__test_db_calls'][0]['sql']))
		->toBe("UPDATE poller SET requires_sync = 'on' WHERE id > 1 AND disabled = '' AND sync_interval != 0 AND dbhost NOT IN ('localhost', '127.0.0.1', '')");
	expect($GLOBALS['__test_logs'])->toBe(['NOTE: Cacti will sync the Syslog plugin to 2 Remote Data Collector(s) at the next poller run']);
});

it('logs nothing when no remote needs marking', function () {
	$GLOBALS['config']['poller_id'] = 1;

	expect(syslog_request_remote_sync())->toBe(0);
	expect($GLOBALS['__test_logs'])->toBe([]);
});

it('reports nothing marked when the update fails', function () {
	$GLOBALS['config']['poller_id'] = 1;
	test_override('db_execute', fn() => false);
	test_override('db_affected_rows', fn() => 2);

	expect(syslog_request_remote_sync())->toBeNull();
	expect($GLOBALS['__test_logs'])->toBe([]);
});

it('leaves the poller table alone on a remote collector', function () {
	$GLOBALS['config']['poller_id'] = 3;

	expect(syslog_request_remote_sync())->toBe(0);
	expect($GLOBALS['__test_db_calls'])->toBe([]);
});

/*
 * Run the real check_config and poller_bottom in a separate process, in the
 * order Cacti calls them: check_config runs before the plugin is marked
 * enabled, so a sync may copy the disabled state in between.
 */
function syslog_test_enable_sequence(string $steps, int $poller = 1): array {
	preg_match('/^function plugin_syslog_check_config\(\): bool \{.*?^\}/ms', plugin_test_read_source('setup.php'), $check);
	preg_match('/^function syslog_poller_bottom\(\): void \{.*?^\}/ms', plugin_test_read_source('includes/processing.php'), $bottom);

	$dir = sys_get_temp_dir() . '/syslog-enable-' . bin2hex(random_bytes(6));
	mkdir($dir . '/includes', 0700, true);
	file_put_contents($dir . '/config.php', '<?php');
	file_put_contents($dir . '/includes/intropage.php', '<?php function syslog_intropage_sync() {}');
	file_put_contents($dir . '/includes/installer.php', '<?php require_once ' . var_export(dirname(__DIR__, 2) . '/includes/installer.php', true) . ';');

	$script = '<?php $config = ["poller_id" => ' . $poller . ']; $settings = []; $enabled = false; $requires_sync = ""; $db_ok = true; $seen = []; ' .
		'function set_config_option($name, $value) { $GLOBALS["settings"][$name] = $value; } ' .
		'function read_config_option($name, $force = false) { return $GLOBALS["settings"][$name] ?? ""; } ' .
		'function db_execute($sql) { if ($GLOBALS["db_ok"] && str_contains($sql, "SET requires_sync = \'on\'")) { $GLOBALS["requires_sync"] = "on"; } return $GLOBALS["db_ok"]; } ' .
		'function db_affected_rows() { return 1; } ' .
		'function db_fetch_cell_prepared(...$args) { return "5.1"; } ' .
		'function plugin_syslog_version() { return ["version" => "5.1"]; } ' .
		'function get_current_page() { return "plugins.php"; } ' .
		'function get_nfilter_request_var($name) { return "enable"; } ' .
		'function syslog_check_upgrade() { return true; } ' .
		'function api_plugin_is_enabled($name) { return $GLOBALS["enabled"]; } ' .
		'function syslog_config_safe() { return false; } ' .
		'function cacti_log(...$args) {} ' .
		str_replace('__DIR__', var_export($dir, true), ($check[0] ?? '')) . ' ' .
		str_replace('__DIR__', var_export($dir . '/includes', true), ($bottom[0] ?? '')) . ' ' .
		$steps . ' echo json_encode($seen);';

	file_put_contents($dir . '/run.php', $script);

	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/run.php'), $output, $status);
		expect($status)->toBe(0);

		return json_decode(implode("\n", $output), true);
	} finally {
		foreach (glob($dir . '/includes/*') ?: [] as $file) { unlink($file); }
		foreach (glob($dir . '/*') ?: [] as $file) { if (is_file($file)) { unlink($file); } }
		rmdir($dir . '/includes');
		rmdir($dir);
	}
}

it('marks the remotes on the first poller run after the plugin is enabled, and only then', function (string $before) {
	$seen = syslog_test_enable_sequence($before .
		// Enable: check_config runs first, and a sync can finish before the plugin is marked enabled
		'plugin_syslog_check_config(); $requires_sync = ""; syslog_poller_bottom(); $seen[] = $requires_sync; ' .
		'$enabled = true; syslog_poller_bottom(); $seen[] = $requires_sync; ' .
		// The remotes sync; later poller runs leave them alone
		'$requires_sync = ""; syslog_poller_bottom(); $seen[] = $requires_sync;');

	expect($seen)->toBe(['', 'on', '']);
})->with([
	'fresh install and enable' => ['plugin_syslog_check_config(); $requires_sync = ""; syslog_poller_bottom(); '],
	'disable and enable'       => ['$enabled = true; syslog_poller_bottom(); $enabled = false; '],
]);

it('keeps the sync pending until the pollers can be marked', function () {
	$seen = syslog_test_enable_sequence('plugin_syslog_check_config(); $enabled = true; ' .
		'$db_ok = false; syslog_poller_bottom(); $seen[] = $requires_sync; ' .
		'$db_ok = true; syslog_poller_bottom(); $seen[] = $requires_sync;');

	expect($seen)->toBe(['', 'on']);
});

it('records and marks nothing on a remote collector', function () {
	$seen = syslog_test_enable_sequence('plugin_syslog_check_config(); $enabled = true; syslog_poller_bottom(); $seen[] = [$requires_sync, $settings];', 3);

	expect($seen)->toBe([['', []]]);
});
