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

include(__DIR__ . '/../../../include/cli_check.php');

// Connecting must not repair tables: a repair runs below only once this
// process holds the master registration, and an audit changes nothing.
define('SYSLOG_DEFER_SCHEMA_REPAIR', true);

require_once(dirname(__DIR__) . '/setup.php');
require_once(dirname(__DIR__) . '/includes/schema.php');
require_once(dirname(__DIR__) . '/includes/progress.php');
require_once(dirname(__DIR__) . '/includes/settings.php');

// process calling arguments
$parms = $_SERVER['argv'];
array_shift($parms);

$audit   = false;
$repair  = false;
$upgrade = false;

if (!cacti_sizeof($parms)) {
	fwrite(STDERR, 'ERROR: Specify --audit, --repair or --upgrade. Use --help for usage.' . PHP_EOL);
	exit(1);
}

foreach ($parms as $arg) {
	switch ($arg) {
		case '--audit':
			$audit = true;

			break;
		case '--repair':
			$repair = true;

			break;
		case '--upgrade':
			$upgrade = true;

			break;
		case '--version':
		case '-V':
		case '-v':
			syslog_schema_display_version();
			exit(0);
		case '--help':
		case '-H':
		case '-h':
			syslog_schema_display_help();
			exit(0);
		default:
			fwrite(STDERR, "ERROR: Unknown argument: $arg" . PHP_EOL);
			exit(1);
	}
}

if ($audit && ($repair || $upgrade)) {
	fwrite(STDERR, 'ERROR: --audit cannot be combined with --repair or --upgrade.' . PHP_EOL);
	exit(1);
}

syslog_determine_config();

if (!defined('SYSLOG_CONFIG')) {
	fwrite(STDERR, 'ERROR: Syslog database configuration is missing.' . PHP_EOL);
	exit(1);
}

$database_last_error = '';

// Report repair and upgrade work as it runs. An audit stays silent.
syslog_schema_progress_enable($repair || $upgrade);

// Registering refuses a second concurrent repair or upgrade and lets the
// Upgrade Advisor show a background upgrade as running.
if (($repair || $upgrade) && !register_process_start('syslog', 'schema_upgrade', 1, 86400)) {
	fwrite(STDERR, 'ERROR: Another Syslog schema repair or upgrade is already running. No changes were made.' . PHP_EOL);
	exit(1);
}

if (!syslog_connect()) {
	fwrite(STDERR, 'ERROR: Unable to connect to the Syslog database.' . PHP_EOL);
	$exit_code = 1;

	if ($repair || $upgrade) {
		$version = plugin_syslog_version();
		syslog_schema_upgrade_result_record('failed', trim($version['version']), 'connect');
	}
} elseif ($repair || $upgrade) {
	// Hold the processing master's registration for the whole repair so
	// syslog_process.php, syslog_batch_transfer.php and a partition rebuild
	// cannot run while tables are created or migrated.
	if (!syslog_master_claim((int) $config['poller_id'], 86400)) {
		fwrite(STDERR, 'ERROR: A Syslog processing run, batch transfer or partition rebuild is still active; wait for it to finish, then retry. No changes were made.' . PHP_EOL);
		$exit_code = 1;
		$version   = plugin_syslog_version();
		syslog_schema_upgrade_result_record('failed', trim($version['version']), 'busy');
	} else {
		$GLOBALS['syslog_master_registered'] = true;

		// Core caches column checks per request, so the second table pass
		// below would re-add a column the first pass created.
		if (!defined('IN_PLUGIN_INSTALL')) {
			define('IN_PLUGIN_INSTALL', 1);
		}

		try {
			// The table repair connecting would have run; a failure here is
			// repaired again and reported by the full upgrade below.
			syslog_ensure_table_structures();

			$exit_code = syslog_schema_repair_database() ? 0 : 1;
		} finally {
			syslog_master_release((int) $config['poller_id']);
			unset($GLOBALS['syslog_master_registered']);
		}
	}
} else {
	$exit_code = syslog_schema_report_audit_results() ? 0 : 1;
}

if ($repair || $upgrade) {
	unregister_process('syslog', 'schema_upgrade', 1);
}

exit($exit_code);

/**
 * Repair missing tables and rerun the existing Syslog schema migrations.
 *
 * @return bool Whether the migrations and final table audit succeeded.
 */
function syslog_schema_repair_database(): bool {
	global $syslogdb_default;

	$version = plugin_syslog_version();
	$target  = trim($version['version']);
	$start   = microtime(true);

	syslog_schema_upgrade_result_record('running', $target);

	// Report every schema statement as it runs, so a long ALTER on a large
	// table is visibly working rather than appearing to hang.
	syslog_schema_progress_enable();
	syslog_schema_progress(sprintf('Upgrading Syslog schema to version %s in database %s.',
		$target, $syslogdb_default));

	syslog_schema_progress('Step 1 of 3: Creating missing tables and updating table structures.');
	$created = syslog_setup_table_new([
		'upgrade_type' => 'upgrade',
		'engine'       => read_config_option('syslog_install_engine') ?: 'InnoDB',
		'db_type'      => 'part',
		'days'         => read_config_option('syslog_install_days')
	], true);

	syslog_schema_progress('Step 2 of 3: Running schema migrations and permission updates.');

	// The new version is stored only after the final audit below passes.
	if (!$created || !syslog_check_upgrade(true, false)) {
		syslog_schema_progress_enable(false);
		$elapsed = syslog_schema_progress_elapsed(microtime(true) - $start);
		fwrite(STDERR, 'ERROR: Syslog schema upgrade failed after ' . $elapsed . '; check the Cacti log.' . PHP_EOL);
		cacti_log('SYSLOG ERROR: The schema upgrade to version ' . $target . ' failed after ' . $elapsed, false, 'SYSTEM');
		syslog_schema_upgrade_result_record('failed', $target, 'migrations');

		return false;
	}

	syslog_schema_progress('Step 3 of 3: Checking that all required tables and indexes exist.');
	$success = syslog_schema_report_audit_results(false);
	$elapsed = syslog_schema_progress_elapsed(microtime(true) - $start);

	if ($success && !syslog_refresh_plugin_version()) {
		syslog_schema_upgrade_result_record('failed', $target, 'version');
		syslog_schema_progress_enable(false);
		cacti_log('SYSLOG ERROR: Unable to record the installed Syslog version ' . $target, false, 'SYSTEM');

		return false;
	}

	if ($success) {
		syslog_schema_upgrade_result_record('complete', $target);
		syslog_schema_progress('Syslog schema upgrade completed in ' . $elapsed . '; all required tables and indexes exist.');
	} else {
		syslog_schema_upgrade_result_record('failed', $target, 'audit');
	}

	// A background upgrade has no terminal, so its outcome is also logged.
	cacti_log(($success ? 'SYSLOG: The schema upgrade to version ' . $target . ' completed in '
		: 'SYSLOG ERROR: The schema upgrade to version ' . $target . ' found missing tables or indexes after ') . $elapsed, false, 'SYSTEM');

	syslog_schema_progress_enable(false);

	return $success;
}

/**
 * Report missing Syslog tables and indexes for the configured Data Collector without repairing them.
 *
 * @param bool $audit Print the audit success message for read-only runs.
 *
 * @return bool Whether all required tables and indexes exist and the audit queries succeeded.
 */
function syslog_schema_report_audit_results(bool $audit = true): bool {
	global $config, $database_last_error;

	$tables = [
		'syslog', 'syslog_alert', 'syslog_alert_suppression', 'syslog_alert_counts', 'syslog_threshold_state', 'syslog_threshold_messages', 'syslog_threshold_recovery_queue', 'syslog_incoming',
		'syslog_remove', 'syslog_reports', 'syslog_saved_searches', 'syslog_status',
		'syslog_programs', 'syslog_hosts', 'syslog_facilities', 'syslog_priorities',
		'syslog_host_facilities', 'syslog_removed', 'syslog_logs',
		'syslog_dashboards', 'syslog_dashboard_panels', 'syslog_dashboards_perm',
		'syslog_saved_searches_perm', 'syslog_device_rule', 'syslog_recommendations', 'syslog_replication_output',
		'syslog_replication_recovery'
	];

	if ((int) $config['poller_id'] <= 1) {
		$tables[] = 'syslog_replication_receipts';
		$tables[] = 'syslog_replication_collectors';
	}

	$missing = [];

	foreach ($tables as $table) {
		if (!syslog_db_table_exists($table, false)) {
			$missing[] = $table;
		}
	}

	// Upgrades add this index to existing tables, so a table can exist without it.
	$missing_indexes = [];

	$indexed = ['syslog', 'syslog_removed', 'syslog_logs'];

	if ((int) $config['poller_id'] <= 1) {
		$indexed[] = 'syslog_replication_receipts';
	}

	foreach ($indexed as $table) {
		if (!in_array($table, $missing, true) && !syslog_replication_source_index_exists($table)) {
			$missing_indexes[] = $table . '.replication_source';
		}
	}

	if (!empty($database_last_error)) {
		fwrite(STDERR, 'ERROR: Schema check encountered a database error; check the Cacti log.' . PHP_EOL);

		return false;
	}

	if ($missing) {
		fwrite(STDERR, 'ERROR: Missing tables: ' . implode(', ', $missing) . PHP_EOL);

		return false;
	}

	if ($missing_indexes) {
		fwrite(STDERR, 'ERROR: Missing indexes: ' . implode(', ', $missing_indexes) . PHP_EOL);

		return false;
	}

	if ($audit) {
		print 'Syslog schema audit passed; all required tables and indexes exist.' . PHP_EOL;
	}

	return true;
}

/**
 * Display the Syslog schema utility version.
 */
function syslog_schema_display_version(): void {
	$version = plugin_syslog_version();
	print 'Syslog Schema Utility, Version ' . trim($version['version']) . ', ' . COPYRIGHT_YEARS . PHP_EOL;
}

/**
 * Display the Syslog schema utility usage and options.
 *
 * @return void
 */
function syslog_schema_display_help(): void {
	syslog_schema_display_version();

	print PHP_EOL . 'usage: syslog_schema.php --audit | --repair | --upgrade' . PHP_EOL . PHP_EOL;
	print 'Cacti utility for auditing and repairing the Syslog database schema.' . PHP_EOL;
	print 'Repair and upgrade preserve existing data and preferences, and print each' . PHP_EOL;
	print 'schema step as it runs with its elapsed time.' . PHP_EOL . PHP_EOL;
	print 'Run it as the web server user, who can write to the Cacti log, for example' . PHP_EOL;
	print '    sudo -u <web server user> ' . PHP_BINARY . ' ' . __FILE__ . ' --upgrade' . PHP_EOL;
	print 'When the Cacti log is not writable, Cacti can stop with a log-permission' . PHP_EOL;
	print 'error before the upgrade starts and still exit with status 0, so check that' . PHP_EOL;
	print 'the output ends with "Syslog schema upgrade completed".' . PHP_EOL . PHP_EOL;
	print 'Options:' . PHP_EOL;
	print '    --audit   - Report missing tables and indexes without changing the schema.' . PHP_EOL;
	print '    --repair  - Repair missing tables and rerun schema migrations.' . PHP_EOL;
	print '    --upgrade - Upgrade the schema, including missing-table repair.' . PHP_EOL;
	print '    --version - Display version information.' . PHP_EOL;
	print '    --help    - Display this help.' . PHP_EOL . PHP_EOL;
}
