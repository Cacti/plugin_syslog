<?php
// Run only against an explicitly supplied disposable MariaDB server with time zone tables loaded.
// The transfer bounds its archive lookups with local-time text; during the repeated hour at the
// end of daylight saving that text names two instants, so the bounds must still cover both.
$socket = getenv('SYSLOG_TEST_MYSQL_SOCKET');
$dsn = $socket ? 'mysql:unix_socket=' . $socket : getenv('SYSLOG_TEST_MYSQL_DSN');
if (!$dsn) {
	fwrite(STDERR, "Set SYSLOG_TEST_MYSQL_SOCKET or SYSLOG_TEST_MYSQL_DSN for a disposable test server.\n");
	exit(2);
}
$pdo = new PDO($dsn, 'root', getenv('SYSLOG_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$syslogdb_default = 'syslog_dst_' . bin2hex(random_bytes(4));
$config = ['poller_id' => 1];
$affected = 0;
$checks = 0;
function check_dst($condition, $message) {
	$GLOBALS['checks']++;
	if (!$condition) { throw new RuntimeException($message); }
}
function syslog_db_execute_prepared($sql, $params = [], ...$args) {
	$q = $GLOBALS['pdo']->prepare($sql);
	$success = $q->execute($params);
	$GLOBALS['affected'] = $q->rowCount();
	return $success;
}
function syslog_db_execute($sql, ...$args) { return syslog_db_execute_prepared($sql); }
function syslog_db_fetch_cell_prepared($sql, $params = [], ...$args) {
	$q = $GLOBALS['pdo']->prepare($sql);
	$q->execute($params);
	return $q->fetchColumn();
}
function syslog_db_fetch_cell($sql) { return syslog_db_fetch_cell_prepared($sql); }
function syslog_db_fetch_row_prepared($sql, $params = [], ...$args) {
	$q = $GLOBALS['pdo']->prepare($sql);
	$q->execute($params);
	return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}
function cacti_sizeof($items) { return is_array($items) ? count($items) : 0; }
function __($text, ...$args) {
	array_pop($args);
	return $args ? vsprintf($text, $args) : $text;
}
function db_affected_rows(...$args) { return $GLOBALS['affected']; }
function read_config_option($name) { return ''; }
function api_plugin_hook(...$args) {}
function cacti_log(...$args) {}
require dirname(__DIR__, 2) . '/includes/functions.php';

if (!$pdo->query("SELECT CONVERT_TZ('2026-11-01 06:30:00', 'UTC', 'America/New_York')")->fetchColumn()) {
	fwrite(STDERR, "The test server has no time zone tables; load them with mariadb-tzinfo-to-sql.\n");
	exit(2);
}

try {
	$pdo->exec("CREATE DATABASE `$syslogdb_default`");
	$pdo->exec("USE `$syslogdb_default`");
	$pdo->exec("SET time_zone = '+00:00'");
	// America/New_York repeats 01:00-02:00 local on 2026-11-01: 05:30 and 06:30 UTC are both 01:30.
	$hour = gmmktime(5, 0, 0, 11, 1, 2026);
	$pdo->exec('CREATE TABLE syslog_incoming (
		seq BIGINT PRIMARY KEY, status TINYINT DEFAULT 0, logtime TIMESTAMP NOT NULL,
		host VARCHAR(64), program VARCHAR(40), message TEXT,
		priority_id INT, facility_id INT, threshold_breached TINYINT) ENGINE=InnoDB');
	$pdo->exec('CREATE TABLE syslog (
		seq BIGINT AUTO_INCREMENT, logtime TIMESTAMP NOT NULL,
		priority_id INT, facility_id INT, program_id INT, host_id INT,
		message TEXT, message_digest CHAR(32), threshold_breached TINYINT,
		replication_source_poller_id INT, replication_source_event_id BIGINT,
		PRIMARY KEY(seq, logtime), KEY replication_source(replication_source_poller_id, replication_source_event_id)
		) ENGINE=InnoDB PARTITION BY RANGE(UNIX_TIMESTAMP(logtime)) (
		PARTITION h04 VALUES LESS THAN (' . $hour . '),
		PARTITION h05 VALUES LESS THAN (' . ($hour + 3600) . '),
		PARTITION h06 VALUES LESS THAN (' . ($hour + 7200) . '),
		PARTITION dMaxValue VALUES LESS THAN MAXVALUE)');
	$pdo->exec('CREATE TABLE syslog_hosts (host_id INT PRIMARY KEY, host VARCHAR(64))');
	$pdo->exec('CREATE TABLE syslog_programs (program_id INT PRIMARY KEY, program VARCHAR(40))');
	$pdo->exec("INSERT INTO syslog_hosts VALUES (1, 'router')");
	$pdo->exec("INSERT INTO syslog_programs VALUES (1, 'app')");

	// Both rows were archived by an earlier attempt whose delete did not complete.
	$times = [1 => gmdate('Y-m-d H:i:s', $hour + 1800), 2 => gmdate('Y-m-d H:i:s', $hour + 5400)];
	foreach ($times as $seq => $logtime) {
		syslog_db_execute_prepared("INSERT INTO syslog_incoming (seq, status, logtime, host, program, message)
			VALUES (?, 1, ?, 'router', 'app', ?)", [$seq, $logtime, "repeated hour $seq"]);
		syslog_db_execute_prepared("INSERT INTO syslog (logtime, program_id, host_id, message, message_digest,
			replication_source_poller_id, replication_source_event_id) VALUES (?, 1, 1, ?, MD5(?), 1, ?)",
			[$logtime, "repeated hour $seq", "repeated hour $seq", $seq]);
	}

	$pdo->exec("SET time_zone = 'America/New_York'");
	check_dst($pdo->query("SELECT COUNT(DISTINCT CONCAT(logtime, '')) FROM syslog_incoming")->fetchColumn() == 1,
		'Both incoming rows read back as the same local time');

	check_dst(syslog_incoming_to_syslog(2)['success'], 'The transfer succeeds');
	check_dst((int) $pdo->query('SELECT COUNT(*) FROM syslog')->fetchColumn() === 2,
		'No second copy is archived of a row already archived in the repeated hour');
	check_dst((int) $pdo->query('SELECT COUNT(*) FROM syslog_incoming')->fetchColumn() === 0,
		'Both archived rows are removed from incoming');

	echo "PASS: $checks transfer daylight saving range database checks\n";
} finally {
	$pdo->exec("DROP DATABASE IF EXISTS `$syslogdb_default`");
}
