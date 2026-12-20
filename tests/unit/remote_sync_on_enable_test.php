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
 * plugin, so installing or enabling Syslog asks for a sync that brings them the
 * enabled plugin.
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

	expect(syslog_request_remote_sync())->toBe(0);
	expect($GLOBALS['__test_logs'])->toBe([]);
});

it('leaves the poller table alone on a remote collector', function () {
	$GLOBALS['config']['poller_id'] = 3;

	expect(syslog_request_remote_sync())->toBe(0);
	expect($GLOBALS['__test_db_calls'])->toBe([]);
});

it('asks for the sync once the plugin is ready to install or enable', function () {
	$setup = plugin_test_read_source('setup.php');
	$check = substr($setup, strpos($setup, 'function plugin_syslog_check_config'));
	$check = substr($check, 0, strpos($check, "\n}\n"));

	expect($check)->toContain("if (!syslog_check_upgrade()) {\n\t\treturn false;\n\t}\n\n\trequire_once(__DIR__ . '/includes/installer.php');\n\tsyslog_request_remote_sync();\n\n\treturn true;");
});
