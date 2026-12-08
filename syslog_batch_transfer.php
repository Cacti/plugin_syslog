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

// Run from any directory, as the other command line scripts do; a changed
// working directory would also hide this run's script from the master claim.
include(__DIR__ . '/../../include/cli_check.php');
include_once(__DIR__ . '/../../lib/poller.php');
include_once(__DIR__ . '/setup.php');

if (!api_plugin_is_enabled('syslog')) {
	exit(0);
}

// Schema repair waits until this process holds the processing lock.
define('SYSLOG_DEFER_SCHEMA_REPAIR', true);

if (!syslog_connect()) {
	cacti_log('ERROR: Syslog database is unavailable; skipping batch transfer.', false, 'SYSLOG');

	exit(1);
}

/* Let it run for an hour if it has to, to clear up any big
 * bursts of incoming syslog events
 */
ini_set('max_execution_time', 3600);
ini_set('memory_limit', '-1');

global $debug;

$debug = true;

// process calling arguments
$parms = $_SERVER['argv'];

array_shift($parms);

if (cacti_sizeof($parms)) {
	foreach ($parms as $parameter) {
		if (strpos($parameter, '=')) {
			[$arg, $value] = explode('=', $parameter);
		} else {
			$arg   = $parameter;
			$value = '';
		}

		switch ($arg) {
			case '--debug':
			case '-d':
				$debug = true;

				break;
			case '--version':
			case '-V':
			case '-v':
				display_version();
				exit;
			case '--help':
			case '-H':
			case '-h':
				display_help();
				exit(0);
			default:
				print "ERROR: Invalid Argument: ($arg)\n\n";
				display_help();
				exit(1);
		}
	}
}

// record the start time
$start_time      = microtime(true);
$start_timestamp = time();

// If Syslog Collection is Disabled, Exit Here
if (read_config_option('syslog_enabled') == '') {
	print "NOTE: Syslog record transferral and alerting/reporting is disabled.  Exiting\n";
	exit -1;
}

// Share the processing master's lock so this never runs beside syslog_process.php.
if (!syslog_master_claim((int) $config['poller_id'], 3600)) {
	print "NOTE: Syslog processing is already running.  Exiting\n";
	exit(0);
}

// Lets on-demand table repair know this process already holds the lock.
$GLOBALS['syslog_master_registered'] = true;

require_once(__DIR__ . '/includes/schema.php');

if (!syslog_ensure_table_structures()) {
	cacti_log('ERROR: Syslog schema is unavailable; skipping batch transfer.', false, 'SYSLOG');
	syslog_master_release((int) $config['poller_id']);
	exit(1);
}

// remove records that don't need to to be transferred
syslog_debug('Syslog Batch Transfer / Remove Process started ...... ');
syslog_status_set('last_start_time', $start_timestamp);

$syslog_items   = syslog_manage_items('syslog', 'syslog_removed');
$syslog_removed = $syslog_items['removed'];
$syslog_xferred = $syslog_items['xferred'];
syslog_debug('Removed     ' . $syslog_removed . ",  Message(s) from the 'syslog' table");
syslog_debug('Xferred     ' . $syslog_xferred . ",  Message(s) to the 'syslog_removed' table");

syslog_debug('Finished processing...');
syslog_status_set('last_end_time', time());
syslog_status_set('last_record_count', $syslog_removed + $syslog_xferred);
syslog_status_record_runtime(microtime(true) - $start_time);

syslog_master_release((int) $config['poller_id']);

/**
 * display_version - displays version information
 *
 * @return void
 */
function display_version(): void {
	global $config;

	if (!function_exists('plugin_syslog_version')) {
		include_once($config['base_path'] . '/plugins/syslog/setup.php');
	}

	$info = plugin_syslog_version();
	print 'Syslog Batch Process, Version ' . $info['version'] . ', ' . COPYRIGHT_YEARS . "\n";
}

/**
 * display_help - displays help information
 *
 * @return void
 */
function display_help(): void {
	display_version();

	print "\nusage: syslog_batch_transfer.php [--debug|-d]\n\n";
	print "The Syslog batch process script for Cacti Syslogging.\n";
	print "This script removes old messages from main view.\n";
}
