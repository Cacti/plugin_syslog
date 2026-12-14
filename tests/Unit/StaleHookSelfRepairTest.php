<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/**
 * Include a copy of setup.php in a fresh PHP process, as Cacti does for a
 * hook row, and report what the include repaired.
 *
 * @param array<int, array<string, string>> $stale Hook rows still naming setup.php.
 *
 * @return array<string, mixed>
 */
function stale_hook_include(array $stale): array {
	$dir = sys_get_temp_dir() . '/syslog-stale-hooks-' . bin2hex(random_bytes(6));
	mkdir($dir . '/includes', 0700, true);
	file_put_contents($dir . '/setup.php', plugin_test_read_source('setup.php'));

	foreach (['settings', 'navigation', 'utilities'] as $module) {
		file_put_contents($dir . '/includes/' . $module . '.php', '<?php');
	}
	file_put_contents($dir . '/includes/processing.php', '<?php function syslog_poller_bottom() {}');
	file_put_contents($dir . '/run.php', '<?php $updates = []; ' .
		'function db_fetch_assoc_prepared($sql, $params = []) { return ' . var_export($stale, true) . '; } ' .
		'function db_execute_prepared($sql, $params = []) { $GLOBALS["updates"][] = $params; return true; } ' .
		'include_once ' . var_export($dir . '/setup.php', true) . '; ' .
		'echo json_encode(["poller_bottom" => function_exists("syslog_poller_bottom"), "updates" => $updates]);');

	try {
		exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dir . '/run.php'), $output, $status);
		expect($status)->toBe(0);

		return json_decode(implode("\n", $output), true);
	} finally {
		foreach (glob($dir . '/includes/*') as $file) {
			unlink($file);
		}
		foreach (glob($dir . '/*.php') as $file) {
			unlink($file);
		}
		rmdir($dir . '/includes');
		rmdir($dir);
	}
}

it('moves 4.x hook rows when Cacti includes setup.php for one, so the hook still runs', function () {
	$result = stale_hook_include([['hook' => 'poller_bottom']]);

	expect($result['poller_bottom'])->toBeTrue()
		->and($result['updates'])->toBe([
			['syslog_poller_bottom', 'includes/processing.php', 'syslog', 'poller_bottom', 'setup.php']
		]);
});

it('changes nothing once no hook row names setup.php', function () {
	expect(stale_hook_include([]))->toBe(['poller_bottom' => false, 'updates' => []]);
});
