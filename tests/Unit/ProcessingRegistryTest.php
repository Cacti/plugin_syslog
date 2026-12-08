<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * syslog_process.php coordinates processing through Cacti's process registry
 * (register_process_start) rather than a connection-bound GET_LOCK, and
 * transfer workers verify their master by process id. A local pid check does
 * not depend on which cluster node a database connection is routed to, so a
 * worker no longer stops writing in a proxied Galera deployment (#479).
 */

beforeEach(function () {
	syslog_load_plugin_source('includes/functions.php');
});

it('treats the master as alive only for a live, positive pid', function () {
	test_override('cacti_process_still_running', fn($pid) => $pid === 4242);

	expect(syslog_processing_master_alive(4242))->toBeTrue()
		->and(syslog_processing_master_alive(9999))->toBeFalse()
		->and(syslog_processing_master_alive(0))->toBeFalse()
		->and(syslog_processing_master_alive(-1))->toBeFalse();
});

it('never consults the operating system for a non-positive pid', function () {
	$checked = [];
	test_override('cacti_process_still_running', function ($pid) use (&$checked) {
		$checked[] = $pid;

		return true;
	});

	syslog_processing_master_alive(0);
	syslog_processing_master_alive(-5);

	expect($checked)->toBe([]);
});

it('no longer uses a session-bound lock in the processing path', function () {
	$process = plugin_test_read_source('syslog_process.php');

	expect($process)->not->toContain('GET_LOCK')
		->and($process)->not->toContain('IS_USED_LOCK')
		->and($process)->not->toContain('--lock-owner')
		->and($process)->toContain('--master-pid')
		->and($process)->toContain('syslog_processing_master_alive')
		->and($process)->toContain("syslog_master_claim((int) \$config['poller_id']");
});

it('coordinates rebuilds and on-demand table repair through the registry', function () {
	$upart  = plugin_test_read_source('cli/upgrade_partitioning.php');
	$schema = plugin_test_read_source('includes/schema.php');

	expect($upart)->toContain("syslog_master_claim((int) \$config['poller_id']")
		->and($upart)->not->toContain('syslog_processing_lock_name')
		->and($schema)->toContain("syslog_master_claim((int) \$config['poller_id']")
		->and($schema)->not->toContain('syslog_processing_lock_acquire');
});

it('removed the GET_LOCK processing-lock helpers from functions.php', function () {
	$functions = plugin_test_read_source('includes/functions.php');

	expect($functions)->not->toContain('function syslog_processing_lock_acquire')
		->and($functions)->not->toContain('function syslog_processing_lock_held_by')
		->and($functions)->not->toContain('function syslog_processing_lock_name')
		->and($functions)->toContain('function syslog_processing_master_alive');
});
