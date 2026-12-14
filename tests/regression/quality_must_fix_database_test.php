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

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require __DIR__ . '/support/test_database.php';

// Use only an explicitly supplied disposable server, as in the recovery fixture.
$dsn = getenv('SYSLOG_TEST_MYSQL_DSN');
if (!$dsn) {
	fwrite(STDERR, "Set SYSLOG_TEST_MYSQL_DSN for a disposable MariaDB server.\n");
	exit(2);
}
$root = dirname(__DIR__, 2);
$cacti = getenv('SYSLOG_TEST_CACTI_PATH') ?: dirname($root, 2);
require $cacti . '/include/global_constants.php';
require $cacti . '/lib/database.php';
function cacti_log(...$args) {}
function cacti_debug_backtrace(...$args) {}
function cacti_object_hash($object) { return is_object($object) ? (string) sprintf('%016x0000000000000000', spl_object_id($object)) : false; }
function clean_up_lines($value) { return $value; }
function cacti_count($value) { return is_countable($value) ? count($value) : 0; }
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function __($text, ...$args) { return $text; }
function raise_message(...$args) {}
function get_username($id) { return 'alice'; }
function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = []) { return $GLOBALS['request'][$name] ?? ''; }
function get_nfilter_request_var($name) { return $GLOBALS['request'][$name] ?? ''; }
function get_request_var($name) { return $GLOBALS['request'][$name] ?? ''; }
function set_request_var($name, $value) { $GLOBALS['request'][$name] = $value; }
function kill_session_var($name) { unset($_SESSION[$name]); }
function read_user_setting($name, $default = false, $force = false) { return $default; }
function set_user_setting($name, $value) {}
if (!function_exists('cacti_has_control_chars')) { function cacti_has_control_chars($value) { return (bool) preg_match('/[\x00-\x1F\x7F]/', (string) $value); } }
require $root . '/includes/database.php';
require $root . '/includes/functions.php';
require $root . '/includes/processing.php';
require $root . '/lib/syslog_dashboard.php';

$password = getenv('SYSLOG_TEST_MYSQL_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO($dsn, 'root', $password, $options);
$prefix = 'syslog_quality_' . bin2hex(random_bytes(4));
$databases = [$prefix . '_cacti', $prefix . '_source', $prefix . '_remote', $prefix . '_collector'];
$config = ['poller_id' => 1];
$checks = 0;
function read_config_option($name, $force = false) { return in_array($name, ['syslog_remote_enabled', 'syslog_remote_sync_rules'], true) ? 'on' : ''; }
function check_quality($condition, $message) {
	$GLOBALS['checks']++;
	if (!$condition) { throw new RuntimeException($message); }
}
try {
	foreach ($databases as $db) { test_database($admin, 'CREATE DATABASE', $db); }
	$local_db_cnn_id = new PDO($dsn . ';dbname=' . $databases[0], 'root', $password, $options);
	$syslog_cnn = new PDO($dsn . ';dbname=' . $databases[1], 'root', $password, $options);
	$remote = new PDO($dsn . ';dbname=' . $databases[2], 'root', $password, $options);
	$syslogdb_default = $databases[1];
	$database_default = $databases[0];
	$database_hostname = 'localhost';
	$database_port = 3306;
	$database_sessions = ["localhost:3306:$database_default" => $local_db_cnn_id];

	foreach (['syslog_alert', 'syslog_remove', 'syslog_reports'] as $table) {
		$syslog_cnn->exec("CREATE TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(128)) ENGINE=InnoDB");
		$id = syslog_sql_save(['id' => 0, 'name' => 'dedicated'], $table);
		check_quality($id > 0 && $syslog_cnn->query("SELECT name FROM `$table`")->fetchColumn() === 'dedicated', "$table saves in the dedicated database");
		$shadow = $local_db_cnn_id->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
		$shadow->execute([$table]);
		check_quality(!$shadow->fetchColumn(), "$table save must not create Cacti shadow data");
	}
	$rows = [['id' => 2, 'name' => 'current']];
	check_quality(syslog_replace_data('syslog_alert', $rows, $remote, $syslog_cnn), 'Dedicated source schema creates a missing remote table');
	$remote->exec("INSERT INTO syslog_alert VALUES (9, 'stale')");
	check_quality(syslog_replace_data('syslog_alert', $rows, $remote, $syslog_cnn), 'A new complete snapshot replaces old rows');
	check_quality($remote->query('SELECT id FROM syslog_alert')->fetchAll(PDO::FETCH_COLUMN) === [2], 'Deleted rules disappear');
	$bad = [['id' => 3, 'name' => 'first'], ['id' => 3, 'name' => 'duplicate']];
	check_quality(!syslog_replace_data('syslog_alert', $bad, $remote, $syslog_cnn), 'Failed batch must not publish');
	check_quality($remote->query('SELECT id FROM syslog_alert')->fetchAll(PDO::FETCH_COLUMN) === [2], 'Failed snapshot preserves the live rules');
	$syslog_cnn->exec("ALTER TABLE syslog_alert ADD COLUMN body VARCHAR(8192) NOT NULL DEFAULT ''");
	$rows = [['id' => 2, 'name' => 'current', 'body' => 'new schema']];
	check_quality(syslog_replace_data('syslog_alert', $rows, $remote, $syslog_cnn), 'Source schema upgrades publish with the new snapshot');
	check_quality($remote->query('SELECT body FROM syslog_alert')->fetchColumn() === 'new schema', 'Remote schema and rows advance together');
	$main_source = $syslog_cnn;
	$main_cacti = $local_db_cnn_id;
	$local_db_cnn_id = $remote;
	$collector = new PDO($dsn . ';dbname=' . $databases[3], 'root', $password, $options);
	$syslog_cnn = $collector;
	check_quality(syslog_replace_data('syslog_alert', $rows), 'Remote dedicated storage imports from the local Cacti snapshot');
	check_quality($syslog_cnn->query('SELECT body FROM syslog_alert')->fetchColumn() === 'new schema', 'Remote dedicated storage has current data');
	$syslog_cnn = $main_source;
	$local_db_cnn_id = $main_cacti;
	$empty = [];
	check_quality(syslog_replace_data('syslog_alert', $empty, $remote, $syslog_cnn), 'An empty authoritative snapshot publishes');
	check_quality((int) $remote->query('SELECT COUNT(*) FROM syslog_alert')->fetchColumn() === 0, 'Last deleted rule disappears');
	check_quality(syslog_replace_data('syslog_alert', $empty, $collector, $remote), 'Empty Cacti snapshot clears dedicated collector rules');
	check_quality((int) $collector->query('SELECT COUNT(*) FROM syslog_alert')->fetchColumn() === 0, 'Last deleted rule disappears in dedicated collector storage');
	check_quality(!$remote->query("SHOW TABLES LIKE '%sync%'")->fetchColumn(), 'Snapshot staging tables are cleaned up');

	// Each collector keeps the time it sent its own reports.
	$syslog_cnn->exec('ALTER TABLE syslog_reports ADD COLUMN lastsent INT UNSIGNED NOT NULL DEFAULT 0');
	$reports = [['id' => 1, 'name' => 'daily', 'lastsent' => 500], ['id' => 2, 'name' => 'weekly', 'lastsent' => 0]];
	check_quality(syslog_replace_data('syslog_reports', $reports, $remote, $syslog_cnn), 'Reports copy to a remote without them');
	check_quality((int) $remote->query('SELECT lastsent FROM syslog_reports WHERE id = 1')->fetchColumn() === 500, 'A new remote report starts from the main send time');
	$remote->exec('UPDATE syslog_reports SET lastsent = 900 WHERE id = 1');
	$remote->exec('CREATE TABLE syslog_reports_sync_0123456789ab (id INT)');
	$remote->exec('SET timestamp = UNIX_TIMESTAMP() + 3600');
	$reports = [['id' => 1, 'name' => 'daily edited', 'lastsent' => 700], ['id' => 3, 'name' => 'new', 'lastsent' => 650]];
	check_quality(syslog_replace_data('syslog_reports', $reports, $remote, $syslog_cnn), 'Edited reports copy to the remote');
	$remote->exec('SET timestamp = DEFAULT');
	check_quality($remote->query('SELECT id, name, lastsent FROM syslog_reports ORDER BY id')->fetchAll(PDO::FETCH_NUM) == [[1, 'daily edited', 900], [3, 'new', 650]], 'The remote keeps its own report send time and takes the edits');
	check_quality(!$remote->query("SHOW TABLES LIKE 'syslog\\_reports\\_sync\\_%'")->fetchColumn(), 'A staging table left by a dropped copy is removed');
	$remote->exec('CREATE TABLE syslog_reports_sync_0123456789ab (id INT)');
	check_quality(syslog_replace_data('syslog_reports', $reports, $remote, $syslog_cnn), 'Reports copy beside a recent staging table');
	check_quality($remote->query("SHOW TABLES LIKE 'syslog\\_reports\\_sync\\_%'")->fetchColumn() === 'syslog_reports_sync_0123456789ab', 'A staging table under 10 minutes old is kept');
	$remote->exec('DROP TABLE syslog_reports_sync_0123456789ab');

	// A Full Sync records the rules it copied, so syslog_flag_rule_sync() marks the remote only when they differ.
	$syslog_cnn->exec('CREATE TABLE syslog_device_rule (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(128)) ENGINE=InnoDB');
	// The real syslog_connect() runs: skip its schema repair, and give it an empty Syslog config so it keeps these databases.
	define('SYSLOG_DEFER_SCHEMA_REPAIR', true);
	define('SYSLOG_CONFIG', tempnam(sys_get_temp_dir(), 'syslog_config'));
	$sync = ['class' => 'all', 'rcnn_id' => $remote, 'remote_poller_id' => 3];
	$synced = fn () => $syslog_cnn->query("SELECT value FROM syslog_status WHERE name = 'rules_synced_3'")->fetchColumn();
	$rules = fn () => [
		'syslog_alert'       => $syslog_cnn->query('SELECT * FROM syslog_alert ORDER BY id')->fetchAll(),
		'syslog_device_rule' => $syslog_cnn->query('SELECT * FROM syslog_device_rule ORDER BY id')->fetchAll(),
		'syslog_remove'      => $syslog_cnn->query('SELECT * FROM syslog_remove ORDER BY id')->fetchAll(),
		'syslog_reports'     => $syslog_cnn->query('SELECT * FROM syslog_reports ORDER BY id')->fetchAll(),
	];
	$copied = $rules();
	check_quality(syslog_replicate_out($sync) === $sync && $synced() === syslog_rule_checksum($copied), 'A Full Sync records the rules it copied to the remote');
	$syslog_cnn->exec("UPDATE syslog_reports SET lastsent = lastsent + 60");
	check_quality($synced() === syslog_rule_checksum($rules()), 'Report send times do not change the recorded rules');
	$syslog_cnn->exec("UPDATE syslog_alert SET name = 'edited'");
	$syslog_cnn->exec('RENAME TABLE syslog_device_rule TO syslog_device_rule_hidden');
	syslog_replicate_out($sync);
	check_quality($synced() === syslog_rule_checksum($copied), 'A failed Full Sync keeps the last recorded rules');
	$syslog_cnn->exec('RENAME TABLE syslog_device_rule_hidden TO syslog_device_rule');
	unlink(SYSLOG_CONFIG);

	// Execute the actual counting query strings, rather than a rewritten example.
	foreach (['syslog', 'syslog_removed'] as $table) {
		$syslog_cnn->exec("CREATE TABLE `$table` (seq INT AUTO_INCREMENT PRIMARY KEY, host_id INT, message TEXT, message_digest CHAR(32) NOT NULL DEFAULT '', program_id INT, facility_id INT, priority_id INT) ENGINE=InnoDB");
		$syslog_cnn->exec("INSERT INTO `$table` (host_id,message,program_id,facility_id,priority_id) VALUES (1,'one',1,1,1),(2,'two',1,1,1)");
	}
	$source = file_get_contents($root . '/syslog.php');
	preg_match_all('/\$total_rows = syslog_db_fetch_cell\("SELECT SUM\(totals\).*?"\);/s', $source, $matches);
	$digest_count_key = "COUNT(DISTINCT CONCAT(host_id, '|', message, '|', program_id, '|', facility_id, '|', priority_id))";
	$sql_where = '';
	check_quality(count($matches[0]) === 2, 'Both grouped and ungrouped totals are tested');
	foreach ($matches[0] as $query) {
		eval($query);
		check_quality((int) $total_rows === 4, 'Equal table totals must add instead of deduplicating');
	}
	check_quality(syslog_backfill_message_digest(1) === 2, 'Each archived table backfills one sequence range');
	check_quality(syslog_backfill_message_digest(1) === 0, 'Backfill completes without counting the full history');
	$syslog_cnn->exec("INSERT INTO syslog (host_id,message,message_digest,program_id,facility_id,priority_id) VALUES (3,'new',MD5('new'),1,1,1)");
	check_quality(syslog_backfill_message_digest(1) === 0, 'New archival rows do not restart a completed migration');
	check_quality((int) $syslog_cnn->query("SELECT COUNT(*) FROM syslog WHERE message_digest = ''")->fetchColumn() === 0, 'Backfilled rows have digests');

	$syslog_cnn->exec("CREATE TABLE syslog_dashboards (id INT AUTO_INCREMENT PRIMARY KEY, name TEXT, user VARCHAR(32) DEFAULT 'alice', is_global VARCHAR(2) DEFAULT '', date INT DEFAULT 0, updated INT DEFAULT 0) ENGINE=InnoDB");
	$syslog_cnn->exec('CREATE TABLE syslog_dashboard_panels (id INT AUTO_INCREMENT PRIMARY KEY, dashboard_id INT, position INT, title TEXT, expression TEXT, source TEXT, removal INT, kind TEXT, chart TEXT, field TEXT, `interval` TEXT, timespan TEXT, top_n INT, width INT, height INT, date INT) ENGINE=InnoDB');
	$syslog_cnn->exec('CREATE TABLE syslog_dashboards_perm (dashboard_id INT) ENGINE=InnoDB');
	$syslog_cnn->exec("INSERT INTO syslog_dashboards (id,name) VALUES (5,'Operations')");
	$syslog_cnn->exec('INSERT INTO syslog_dashboard_panels (id,dashboard_id,position) VALUES (7,5,1),(8,5,2)');
	$syslog_cnn->exec('INSERT INTO syslog_dashboards_perm VALUES (5)');
	$syslog_cnn->exec("CREATE TRIGGER refuse_order BEFORE UPDATE ON syslog_dashboard_panels FOR EACH ROW BEGIN IF NEW.id = 7 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture refusal'; END IF; END");
	check_quality(!syslog_dashboard_panel_move(['id' => 7], 5, 1), 'Failed second ordering write must roll back');
	check_quality($syslog_cnn->query('SELECT id FROM syslog_dashboard_panels ORDER BY position')->fetchAll(PDO::FETCH_COLUMN) === [7, 8], 'Failed reorder preserves original positions');
	$syslog_cnn->exec('DROP TRIGGER refuse_order');
	check_quality(syslog_dashboard_panel_move(['id' => 7], 5, 1), 'Panel order can be changed after the fault clears');
	$_SESSION['sess_user_id'] = 1;
	$request = ['id' => 5, 'name' => 'Copy'];
	$syslog_cnn->exec("CREATE TRIGGER refuse_copy BEFORE INSERT ON syslog_dashboard_panels FOR EACH ROW BEGIN IF NEW.dashboard_id <> 5 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture refusal'; END IF; END");
	$result = json_decode(syslog_dashboard_copy(), true);
	check_quality(isset($result['error']), 'Failed copied panel must produce an error');
	check_quality((int) $syslog_cnn->query('SELECT COUNT(*) FROM syslog_dashboards')->fetchColumn() === 1, 'Failed panel copy rolls back its new dashboard');
	$syslog_cnn->exec('DROP TRIGGER refuse_copy');
	$result = json_decode(syslog_dashboard_copy(), true);
	check_quality(!empty($result['id']), 'Dashboard copy can succeed after the fault clears');
	$copied = $syslog_cnn->prepare('SELECT COUNT(*) FROM syslog_dashboard_panels WHERE dashboard_id = ?');
	$copied->execute([$result['id']]);
	check_quality((int) $copied->fetchColumn() === 2, 'Successful copy includes both panels');
	check_quality(syslog_dashboard_delete((int) $result['id']), 'Remove only the copied dashboard before testing source deletion');
	$syslog_cnn->exec("CREATE TRIGGER refuse_dashboard_delete BEFORE DELETE ON syslog_dashboards FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture refusal'");
	check_quality(!syslog_dashboard_delete(5), 'Failed final delete must roll back the whole dashboard removal');
	check_quality((int) $syslog_cnn->query('SELECT COUNT(*) FROM syslog_dashboard_panels')->fetchColumn() === 2, 'Rollback preserves all panels');
	check_quality((int) $syslog_cnn->query('SELECT COUNT(*) FROM syslog_dashboards_perm')->fetchColumn() === 1, 'Rollback preserves shares');
	$syslog_cnn->exec('DROP TRIGGER refuse_dashboard_delete');
	check_quality(syslog_dashboard_delete(5), 'Dashboard removal succeeds after the fault clears');
	check_quality((int) $syslog_cnn->query('SELECT COUNT(*) FROM syslog_dashboard_panels')->fetchColumn() === 0, 'Successful removal deletes panels');

	// Saved searches: the real statements from syslog.php and syslog_saved_searches.php.
	// GROUPING is a reserved word in MySQL 8.0 and later (#564).
	require_once $root . '/includes/schema.php';
	syslog_ensure_saved_search_tables();
	// syslog.php cannot be included outside Cacti, so load its two functions as the Pest suite does.
	$page      = file_get_contents($root . '/syslog.php');
	$functions = tempnam(sys_get_temp_dir(), 'syslog-saved-search-');
	$code      = "<?php\n";
	foreach (['saved_search_apply', 'saved_search_save'] as $function) {
		check_quality((bool) preg_match('/^function ' . $function . '\(.*?^}$/ms', $page, $match), "syslog.php defines $function()");
		$code .= $match[0] . "\n";
	}
	file_put_contents($functions, $code);
	require $functions;
	unlink($functions);
	$request = ['name' => 'Core switches', 'rfilter' => 'host = "core1"', 'removal' => 1, 'grouping' => 1, 'tab' => 'syslog'];
	$saved   = json_decode(saved_search_save(), true);
	check_quality(($saved['id'] ?? 0) > 0, 'A new saved search is stored');
	$request['grouping'] = 0;
	check_quality(json_decode(saved_search_save(), true) === $saved, 'Saving it again updates the same row');
	saved_search_apply('syslog', $saved['id']);
	check_quality((int) ($_SESSION['sess_sl_syslog_grouping'] ?? -1) === 0, 'Applying a saved search restores its grouping');
	check_quality((bool) preg_match('/\$row = \$edit > 0 \? syslog_db_fetch_row_prepared\("(.*?)", \[\$edit\]\) : false;/s', file_get_contents($root . '/syslog_saved_searches.php'), $match), 'syslog_saved_searches.php reads the template being edited');
	$syslog_cnn->exec("UPDATE syslog_saved_searches SET is_global = 'on'");
	$row = syslog_db_fetch_row_prepared(str_replace('$db', $syslogdb_default, $match[1]), [$saved['id']]);
	check_quality(is_array($row) && (int) $row['grouping'] === 0, 'The template editor reads the saved grouping');
	$syslog_cnn->exec("CREATE TRIGGER refuse_saved_search BEFORE INSERT ON syslog_saved_searches FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture refuses saved searches'");
	$request['name'] = 'Refused';
	check_quality(isset(json_decode(saved_search_save(), true)['error']), 'A saved search the database refuses is reported as an error');
	$syslog_cnn->exec('DROP TRIGGER refuse_saved_search');

	print "Quality database regression checks passed: $checks\n";
} finally {
	foreach ($databases as $db) { test_database($admin, 'DROP DATABASE IF EXISTS', $db); }
}
