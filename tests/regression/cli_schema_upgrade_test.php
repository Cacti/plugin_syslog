<?php
// Run: php tests/regression/cli_schema_upgrade_test.php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 2);
function check($condition, $message) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

// Exercise the real table builder with SQL captured instead of sent to a database.
$source = file_get_contents($root . '/includes/schema.php');
$start = strpos($source, 'function syslog_setup_table_new(');
$end = strpos($source, '/** Complete an interrupted install', $start);
eval(substr($source, $start, $end - $start));
eval(str_replace("require_once(__DIR__ . '/settings.php');", '', substr($source, strpos($source, 'function syslog_ensure_table_structures('))));
$queries = [];
$existing_tables = [];
$config = ['poller_id' => 1];
$options_saved = [];
$settings = ['syslog' => ['syslog_rows' => ['default' => 750]]];
$syslogdb_default = 'syslog';
function syslog_connect() { return true; }
function cacti_sizeof($value) { return count($value); }
function read_config_option($name) { return $name === 'syslog_retention' ? '0' : ''; }
// The precision helpers live above syslog_setup_table_new() in schema.php and
// are not part of the evaluated slice, so stub them. Repair runs assert plain
// second-precision table construction.
function syslog_resolve_logtime_precision($requested = '') { return 'sec'; }
function syslog_logtime_sql_type($precision) {
	return $precision === 'ms'
		? "timestamp(3) NOT NULL DEFAULT '0000-00-00 00:00:00.000'"
		: "timestamp NOT NULL DEFAULT '0000-00-00 00:00:00'";
}
function set_config_option($name, $value, $force = false) {
	global $options_saved;
	$options_saved[$name] = $value;
}
function syslog_install_storage_engine($engine, $options) { return $engine; }
function syslog_partition_settings_error(...$args) { return ''; }
function syslog_partition_server_limit(...$args) { return 8192; }
function syslog_db_fetch_row($sql) { return []; }
function syslog_main_table_exists() { return false; }
function syslog_db_execute($sql) {
	global $queries;
	$queries[] = $sql;
	if (preg_match('/CREATE TABLE IF NOT EXISTS `syslog`\.`([^`]+)`/', $sql, $match)) {
		$GLOBALS['existing_tables'][] = $match[1];
	}
	return true;
}
function syslog_create_partitioned_syslog_table($engine, $days, $ahead) {
	check($days === 0, 'Repair must preserve indefinite retention');
	return true;
}
function syslog_create_replication_output_table() { return true; }
function syslog_create_replication_receipts_table() { return true; }
function syslog_create_replication_collectors_table() { return true; }
function syslog_create_replication_recovery_table() { return true; }
function syslog_ensure_share_tables() { return true; }
function syslog_ensure_saved_search_tables() { return true; }
function syslog_ensure_dashboard_tables() { return true; }
function syslog_ensure_status_table() { return true; }
function syslog_create_device_rule_table() { return true; }
function syslog_create_recommendations_table() { return true; }
function syslog_ensure_message_digest_columns() { return true; }
function syslog_db_add_column($table, $column, $log = true) { return true; }
function syslog_db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true) { return '50'; }
function syslog_status_set($name, $value) { return true; }
// Repair of a missing table runs under the process registry.
$lock_calls = [];
$lock_free  = true;
function syslog_master_claim($poller_id, $timeout) { $GLOBALS['lock_calls'][] = 'acquire'; return $GLOBALS['lock_free']; }
function syslog_master_release($poller_id) { $GLOBALS['lock_calls'][] = 'release'; }
function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {}
function cacti_log(...$args) {}
function db_update_table($table, $definition, $create, $upgrade, $connection) { return true; }
// syslog_setup_table_new() routes table creation through this wrapper; forward
// to the stubbed db_update_table() so the real builder runs without a database.
function syslog_db_update_table($table, $data, $removecolumns = false, $log = true, $db_conn = false) {
	return db_update_table($table, $data, $removecolumns, $log, $db_conn);
}
function syslog_db_table_exists($table, $log = true) {
	if (($GLOBALS['config']['poller_id'] ?? 1) > 1 && in_array($table, ['syslog_replication_receipts', 'syslog_replication_collectors'], true)) {
		throw new RuntimeException('Remote schema repair required a main-only table');
	}
	return !empty($GLOBALS['all_tables_exist']) || in_array($table, $GLOBALS['existing_tables'], true);
}

for ($run = 0; $run < 2; $run++) {
	syslog_setup_table_new(['upgrade_type' => 'truncate', 'engine' => 'InnoDB', 'days' => 0], true);
}
foreach ($queries as $sql) {
	check(!preg_match('/\b(DROP|TRUNCATE|DELETE)\b/i', $sql), 'Repair issued destructive SQL');
}
check(!isset($options_saved['syslog_rows']), 'Repair reset an existing preference');
check(substr_count(implode("\n", $queries), 'INSERT INTO') === 2, 'Lookup tables must only be seeded when missing');

// The stubbed builder never records `syslog` as created, so it stays missing.
$lock_free = false;
check(!syslog_ensure_table_structures() && $lock_calls === ['acquire'], 'Repair must not recreate a missing table while a processing run or rebuild is registered');
$lock_free  = true;
$lock_calls = [];
syslog_ensure_table_structures();
check($lock_calls === ['acquire', 'release'], 'Repair of a missing table must run under the process registry');
$config['poller_id'] = 2;
$all_tables_exist = true;
check(syslog_ensure_table_structures(), 'Remote schema repair failed');

// The real configuration hook must not migrate during schema CLI bootstrap.
function syslog_config_safe() { throw new RuntimeException('CLI bootstrap ran the migration hook'); }
preg_match('/function syslog_config_insert\(\): void \{.*?^\}/ms', file_get_contents($root . '/includes/settings.php'), $hook);
eval($hook[0]);
syslog_config_insert();

// Run the actual CLI in an isolated Cacti layout with bootstrap/schema fixtures.
$fixture = sys_get_temp_dir() . '/syslog-cli-' . bin2hex(random_bytes(6));
mkdir($fixture . '/include', 0700, true);
mkdir($fixture . '/plugins/syslog/cli', 0700, true);
mkdir($fixture . '/plugins/syslog/includes', 0700, true);
copy($root . '/cli/syslog_schema.php', $fixture . '/plugins/syslog/cli/syslog_schema.php');
// The real progress reporter: self-contained, it prints each upgrade step.
copy($root . '/includes/progress.php', $fixture . '/plugins/syslog/includes/progress.php');
file_put_contents($fixture . '/include/cli_check.php', '<?php define("COPYRIGHT_YEARS", "Copyright (C) 2004-2026 The Cacti Group"); $config = ["poller_id" => getenv("SYSLOG_TEST_REMOTE") ? 2 : 1];');
file_put_contents($fixture . '/plugins/syslog/setup.php', <<<'STUB'
<?php
function cacti_sizeof($value) { return count($value); }
function plugin_syslog_version() { return ['version' => '5.0']; }
function syslog_determine_config() { define('SYSLOG_CONFIG', __FILE__); }
// Connecting must leave table repair to the CLI, which runs it, reported, only once it holds the master registration.
function syslog_connect() { if (!defined('SYSLOG_DEFER_SCHEMA_REPAIR')) { throw new Exception('Connecting may repair tables before the master registration is held'); } return !getenv('SYSLOG_TEST_CONNECT_FAILURE'); }
function syslog_ensure_table_structures() { if (empty($GLOBALS['syslog_master_registered'])) { throw new Exception('Table repair ran without the master registration'); } if (!defined('IN_PLUGIN_INSTALL')) { throw new Exception('Table repair ran with core column checks cached'); } syslog_schema_progress('Deferred table repair'); return true; }
function register_process_start($type, $name, $id, $timeout) { print "REGISTER $type $name $id $timeout\n"; return !getenv('SYSLOG_TEST_LOCKED'); }
function unregister_process($type, $name, $id) { print "UNREGISTER $type $name $id\n"; }
function cacti_log($text) { print "LOG $text\n"; }
function read_config_option($name) { return $name === 'syslog_install_days' ? '0' : ''; }
function set_config_option($name, $value) { $result = json_decode($value, true); print "RESULT $name {$result['status']} {$result['version']} {$result['detail']}\n"; }
function syslog_refresh_plugin_version() { print "RECORD VERSION\n"; return !getenv('SYSLOG_TEST_VERSION_FAILURE'); }
function syslog_master_claim($poller_id, $timeout) {
	if (getenv('SYSLOG_TEST_AUDIT')) { throw new Exception('Audit claimed the master registration'); }
	if (getenv('SYSLOG_TEST_MASTER_BUSY')) { return false; }
	return $GLOBALS['syslog_test_claimed'] = true;
}
function syslog_master_release($poller_id) {
	if (empty($GLOBALS['syslog_test_claimed'])) { throw new Exception('Released a master registration it did not claim'); }
}
function syslog_setup_table_new($options, $repair) {
	if (getenv('SYSLOG_TEST_AUDIT')) { throw new Exception('Audit attempted table repair'); }
	if (empty($GLOBALS['syslog_master_registered'])) { throw new Exception('Repair ran without the master registration'); }
	if (!$repair || $options['upgrade_type'] !== 'upgrade' || $options['days'] !== '0') {
		throw new Exception('Unsafe repair options');
	}
	return !getenv('SYSLOG_TEST_CREATE_FAILURE');
}
function syslog_check_upgrade($force, $record_version = true) {
	if (getenv('SYSLOG_TEST_AUDIT')) { throw new Exception('Audit attempted migrations'); }
	if (!$force) { throw new Exception('Migrations were not forced'); }
	if ($record_version) { throw new Exception('Migrations recorded the version before the final audit'); }
	if (getenv('SYSLOG_TEST_SQL_ERROR')) { $GLOBALS['database_last_error'] = 'fixture error'; }
	return !getenv('SYSLOG_TEST_UPGRADE_FAILURE');
}
function syslog_replication_source_index_exists($table) { return $table !== getenv('SYSLOG_TEST_MISSING_INDEX'); }
function syslog_db_table_exists($table, $cache) {
	if (getenv('SYSLOG_TEST_REMOTE') && in_array($table, ['syslog_replication_receipts', 'syslog_replication_collectors'], true)) {
		throw new Exception('Main-only table required remotely');
	}
	return $table !== getenv('SYSLOG_TEST_MISSING');
}
STUB
);
file_put_contents($fixture . '/plugins/syslog/includes/schema.php', '<?php');
file_put_contents($fixture . '/plugins/syslog/includes/settings.php', '<?php');
function run_cli($fixture, $arguments = ['--repair']) {
	$process = proc_open(array_merge([PHP_BINARY, $fixture . '/plugins/syslog/cli/syslog_schema.php'], $arguments),
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	return [proc_close($process), $output];
}
try {
	putenv('SYSLOG_TEST_AUDIT=1');
	[$status, $output] = run_cli($fixture, ['--audit']);
	check($status === 0 && strpos($output, 'audit passed') !== false, 'Read-only audit failed');
	check(strpos($output, 'Deferred table repair') === false && strpos($output, 'REGISTER') === false, 'An audit printed progress or registered as an upgrade');
	putenv('SYSLOG_TEST_MISSING=syslog_dashboards');
	[$status, $output] = run_cli($fixture, ['--audit']);
	check($status === 1 && strpos($output, 'syslog_dashboards') !== false, 'Audit did not report missing table');
	putenv('SYSLOG_TEST_MISSING');
	putenv('SYSLOG_TEST_MISSING=syslog_recommendations');
	[$status, $output] = run_cli($fixture, ['--audit']);
	check($status === 1 && strpos($output, 'syslog_recommendations') !== false, 'Audit did not report the missing recommendations table');
	putenv('SYSLOG_TEST_REMOTE=1');
	[$status, $output] = run_cli($fixture, ['--audit']);
	check($status === 1 && strpos($output, 'syslog_recommendations') !== false, 'Remote audit did not report the missing recommendations table');
	putenv('SYSLOG_TEST_REMOTE');
	putenv('SYSLOG_TEST_MISSING');
	foreach (['syslog_removed', 'syslog_logs', 'syslog_replication_receipts'] as $table) {
		putenv('SYSLOG_TEST_MISSING_INDEX=' . $table);
		[$status, $output] = run_cli($fixture, ['--audit']);
		check($status === 1 && strpos($output, "Missing indexes: $table.replication_source") !== false, "Audit did not report the missing $table replication source index");
	}
	putenv('SYSLOG_TEST_MISSING_INDEX');
	check(run_cli($fixture, ['--audit', '--repair'])[0] === 1, 'Audit accepted repair');
	check(run_cli($fixture, ['--audit', '--upgrade'])[0] === 1, 'Audit accepted upgrade');
	putenv('SYSLOG_TEST_REMOTE=1');
	putenv('SYSLOG_TEST_MISSING_INDEX=syslog_replication_receipts');
	check(run_cli($fixture, ['--audit'])[0] === 0, 'Remote audit required main-only tables');
	putenv('SYSLOG_TEST_MISSING_INDEX');
	putenv('SYSLOG_TEST_REMOTE');
	putenv('SYSLOG_TEST_AUDIT');
	check(run_cli($fixture)[0] === 0, 'CLI repair failed');
	putenv('SYSLOG_TEST_MASTER_BUSY=1');
	[$status, $output] = run_cli($fixture);
	check($status === 1 && strpos($output, 'still active') !== false, 'CLI repair must not run while another Syslog entry point holds the master registration');
	check(strpos($output, 'RESULT syslog_schema_upgrade_result failed 5.0 busy') !== false && strpos($output, 'UNREGISTER syslog schema_upgrade 1') !== false,
		'A refused master claim must record why and release the schema upgrade registration');
	check(strpos($output, 'Deferred table repair') === false, 'A refused master claim must not repair tables');
	putenv('SYSLOG_TEST_MASTER_BUSY');
	[$status, $output] = run_cli($fixture, ['--upgrade']);
	check($status === 0, 'CLI upgrade failed');
	foreach (['REGISTER syslog schema_upgrade 1 86400', 'RESULT syslog_schema_upgrade_result running 5.0', '] Deferred table repair', 'Upgrading Syslog schema to version 5.0', 'Step 1 of 3: Creating missing tables', 'Step 2 of 3: Running schema migrations',
		'Step 3 of 3: Checking that all required tables and indexes exist.', 'RECORD VERSION', 'RESULT syslog_schema_upgrade_result complete 5.0', 'Syslog schema upgrade completed in ', 'LOG SYSLOG: The schema upgrade to version 5.0 completed in ', 'UNREGISTER syslog schema_upgrade 1'] as $step) {
		check(strpos($output, $step) !== false, 'CLI upgrade did not report: ' . $step);
	}
	check(strpos($output, 'REGISTER') < strpos($output, 'Deferred table repair') && strpos($output, 'Deferred table repair') < strpos($output, 'Step 1 of 3'), 'CLI upgrade repaired tables before registering, or after its full upgrade began');
	check(strpos($output, 'Step 3 of 3') < strpos($output, 'RECORD VERSION') && strpos($output, 'RECORD VERSION') < strpos($output, 'UNREGISTER'),
		'CLI upgrade must record the new version after the final audit and before releasing its registration');
	putenv('SYSLOG_TEST_LOCKED=1');
	[$status, $output] = run_cli($fixture, ['--upgrade']);
	check($status === 1 && strpos($output, 'ERROR: Another Syslog schema repair or upgrade is already running. No changes were made.') !== false
		&& strpos($output, 'Deferred table repair') === false && strpos($output, 'UNREGISTER') === false, 'CLI upgrade ran beside a registered upgrade');
	putenv('SYSLOG_TEST_LOCKED');
	putenv('SYSLOG_TEST_CONNECT_FAILURE=1');
	[$status, $output] = run_cli($fixture, ['--upgrade']);
	check($status === 1 && strpos($output, 'Unable to connect') !== false && strpos($output, 'UNREGISTER syslog schema_upgrade 1') !== false, 'CLI upgrade kept its registration after a connection failure');
	check(strpos($output, 'RESULT syslog_schema_upgrade_result failed 5.0 connect') !== false && strpos($output, 'RECORD VERSION') === false, 'CLI upgrade did not record its connection failure');
	putenv('SYSLOG_TEST_CONNECT_FAILURE');
	putenv('SYSLOG_TEST_MISSING=syslog_dashboards');
	[$status, $output] = run_cli($fixture, ['--upgrade']);
	check($status === 1 && preg_match('/LOG SYSLOG ERROR: The schema upgrade to version 5\.0 found missing tables or indexes after \d+\.\ds/', $output) === 1, 'CLI upgrade did not log missing tables');
	check(strpos($output, 'RECORD VERSION') === false && strpos($output, 'RESULT syslog_schema_upgrade_result failed 5.0 audit') !== false,
		'A failed final audit must record the failure and leave the old version in place');
	putenv('SYSLOG_TEST_MISSING');
	putenv('SYSLOG_TEST_MISSING_INDEX=syslog');
	[$status, $output] = run_cli($fixture, ['--upgrade']);
	check($status === 1 && strpos($output, 'Missing indexes: syslog.replication_source') !== false
		&& strpos($output, 'RECORD VERSION') === false && strpos($output, 'RESULT syslog_schema_upgrade_result failed 5.0 audit') !== false,
		'An upgrade that leaves the replication source index missing must fail its final audit');
	putenv('SYSLOG_TEST_MISSING_INDEX');
	foreach (['CREATE' => 'migrations', 'VERSION' => 'version'] as $stage => $reason) {
		putenv("SYSLOG_TEST_{$stage}_FAILURE=1");
		[$status, $output] = run_cli($fixture, ['--upgrade']);
		putenv("SYSLOG_TEST_{$stage}_FAILURE");
		check($status === 1 && strpos($output, "RESULT syslog_schema_upgrade_result failed 5.0 $reason") !== false
			&& strpos($output, 'RESULT syslog_schema_upgrade_result complete') === false, "Unexpected success after $stage failure");
	}
	putenv('SYSLOG_TEST_UPGRADE_FAILURE=1');
	[$status, $output] = run_cli($fixture, ['--upgrade']);
	check($status === 1 && preg_match('/ERROR: Syslog schema upgrade failed after \d+\.\ds; check the Cacti log\./', $output) === 1
		&& preg_match('/LOG SYSLOG ERROR: The schema upgrade to version 5\.0 failed after \d+\.\ds/', $output) === 1,
		'CLI upgrade failure did not report its elapsed time');
	check(strpos($output, 'RECORD VERSION') === false && strpos($output, 'RESULT syslog_schema_upgrade_result failed 5.0 migrations') !== false,
		'A failed migration must record the failure and leave the old version in place');
	putenv('SYSLOG_TEST_UPGRADE_FAILURE');
	check(run_cli($fixture, ['--repair', '--upgrade'])[0] === 0, 'Combined switches failed');
	check(run_cli($fixture, [])[0] === 1, 'CLI ran without an explicit action');
	foreach (['--help', '-h', '-H'] as $flag) {
		[$status, $output] = run_cli($fixture, [$flag]);
		check($status === 0 && strpos($output, 'usage: syslog_schema.php') !== false, 'CLI help failed: ' . $flag);
		check(strpos($output, 'Syslog Schema Utility, Version 5.0, Copyright (C)') === 0, 'CLI help is missing the version/copyright banner');
		check(strpos($output, PHP_EOL . PHP_EOL . 'Options:' . PHP_EOL . '    --audit   - ') !== false, 'CLI help must separate its description and aligned options');
		check(strpos($output, 'www-data') === false && strpos($output, '    sudo -u <web server user> ' . PHP_BINARY . ' ' . realpath($fixture) . '/plugins/syslog/cli/syslog_schema.php --upgrade') !== false,
			'CLI help must show the running PHP binary and the script by absolute path');
		check(strpos($output, 'still exit with status 0') !== false, 'CLI help must warn that a log-permission stop exits 0');
	}
	foreach (['--version', '-v', '-V'] as $flag) {
		[$status, $output] = run_cli($fixture, [$flag]);
		check($status === 0 && strpos($output, 'Syslog Schema Utility, Version 5.0, Copyright (C)') === 0, 'CLI version failed: ' . $flag);
		check(strpos($output, 'usage:') === false, 'Version must not print help');
	}
	check(run_cli($fixture, ['--truncate'])[0] === 1, 'CLI accepted destructive option');
	putenv('SYSLOG_TEST_MISSING=syslog_dashboards');
	[$status, $output] = run_cli($fixture);
	check($status === 1 && strpos($output, 'syslog_dashboards') !== false, 'CLI did not report missing table');
	putenv('SYSLOG_TEST_MISSING');
	putenv('SYSLOG_TEST_SQL_ERROR=1');
	check(run_cli($fixture)[0] === 1, 'CLI did not report migration SQL error');
	putenv('SYSLOG_TEST_SQL_ERROR');
	putenv('SYSLOG_TEST_UPGRADE_FAILURE=1');
	check(run_cli($fixture)[0] === 1, 'CLI ignored a failed upgrade result');
	putenv('SYSLOG_TEST_UPGRADE_FAILURE');
	putenv('SYSLOG_TEST_REMOTE=1');
	check(run_cli($fixture)[0] === 0, 'Remote CLI required main-only tables');
} finally {
	putenv('SYSLOG_TEST_LOCKED');
	putenv('SYSLOG_TEST_CONNECT_FAILURE');
	putenv('SYSLOG_TEST_UPGRADE_FAILURE');
	putenv('SYSLOG_TEST_AUDIT');
	putenv('SYSLOG_TEST_REMOTE');
	putenv('SYSLOG_TEST_SQL_ERROR');
	putenv('SYSLOG_TEST_MISSING');
	putenv('SYSLOG_TEST_MISSING_INDEX');
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($files as $file) {
		$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
	}
	rmdir($fixture);
}
print "CLI schema upgrade regression checks passed.\n";
