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

/*
 * The transfer bounds its archive lookups with local-time text. In the hour
 * repeated when daylight saving ends that text names two instants, so the
 * bounds must still reach the later one's partition, or rows already
 * archived there are archived again. Needs the server's time zone tables.
 */

require __DIR__ . '/support/database_shim.php';

try {
	fresh_database();

	if (!$pdo->query("SELECT CONVERT_TZ('2026-11-01 06:30:00', 'UTC', 'America/New_York')")->fetchColumn()) {
		throw new RuntimeException('The test server has no time zone tables; load them with mariadb-tzinfo-to-sql');
	}

	// America/New_York repeats 01:00-02:00 local on 2026-11-01: 05:30 and 06:30 UTC both read as 01:30.
	$pdo->exec("SET time_zone = '+00:00'");
	$pdo->exec('CREATE TABLE syslog_incoming (
		seq BIGINT PRIMARY KEY, status TINYINT DEFAULT 0, logtime TIMESTAMP NOT NULL,
		host VARCHAR(64), program VARCHAR(40), message TEXT,
		priority_id INT, facility_id INT, threshold_breached TINYINT) ENGINE=InnoDB');
	$pdo->exec("CREATE TABLE syslog (
		seq BIGINT AUTO_INCREMENT, logtime TIMESTAMP NOT NULL,
		priority_id INT, facility_id INT, program_id INT, host_id INT,
		message TEXT, message_digest CHAR(32), threshold_breached TINYINT,
		replication_source_poller_id INT, replication_source_event_id BIGINT,
		PRIMARY KEY(seq, logtime)) ENGINE=InnoDB PARTITION BY RANGE(UNIX_TIMESTAMP(logtime)) (
		PARTITION h04 VALUES LESS THAN (UNIX_TIMESTAMP('2026-11-01 05:00:00')),
		PARTITION h05 VALUES LESS THAN (UNIX_TIMESTAMP('2026-11-01 06:00:00')),
		PARTITION h06 VALUES LESS THAN (UNIX_TIMESTAMP('2026-11-01 07:00:00')),
		PARTITION dMaxValue VALUES LESS THAN MAXVALUE)");
	$pdo->exec('CREATE TABLE syslog_hosts (host_id INT PRIMARY KEY, host VARCHAR(64))');
	$pdo->exec('CREATE TABLE syslog_programs (program_id INT PRIMARY KEY, program VARCHAR(40))');
	$pdo->exec("INSERT INTO syslog_hosts VALUES (1, 'router')");
	$pdo->exec("INSERT INTO syslog_programs VALUES (1, 'app')");

	// Both rows were archived by an earlier attempt whose delete did not complete.
	foreach ([1 => '2026-11-01 05:30:00', 2 => '2026-11-01 06:30:00'] as $seq => $logtime) {
		run_sql("INSERT INTO syslog_incoming (seq, status, logtime, host, program, message)
			VALUES (?, 1, ?, 'router', 'app', ?)", [$seq, $logtime, "repeated hour $seq"]);
		run_sql('INSERT INTO syslog (logtime, program_id, host_id, message, message_digest,
			replication_source_poller_id, replication_source_event_id) VALUES (?, 1, 1, ?, MD5(?), 1, ?)',
			[$logtime, "repeated hour $seq", "repeated hour $seq", $seq]);
	}

	$pdo->exec("SET time_zone = 'America/New_York'");
	check($pdo->query("SELECT COUNT(DISTINCT CONCAT(logtime, '')) FROM syslog_incoming")->fetchColumn() == 1,
		'Both incoming rows read back as the same local time');
	check(syslog_incoming_to_syslog(2)['success'], 'The transfer succeeds');
	check(table_count('syslog') === 2, 'No second copy is archived of a row already archived in the repeated hour');
	check(table_count('syslog_incoming') === 0, 'Both archived rows are removed from incoming');

	// A row kept for a transfer retry (status 2) was archived before its delete failed, hours before this batch.
	$pdo->exec("SET time_zone = '+00:00'");
	run_sql("INSERT INTO syslog_incoming (seq, status, logtime, host, program, message) VALUES
		(3, 2, '2026-11-01 04:10:00', 'router', 'app', 'kept for retry'),
		(4, 1, '2026-11-01 06:50:00', 'router', 'app', 'new batch')");
	run_sql("INSERT INTO syslog (logtime, program_id, host_id, message, message_digest,
		replication_source_poller_id, replication_source_event_id) VALUES ('2026-11-01 04:10:00', 1, 1, 'kept for retry', MD5('kept for retry'), 1, 3)");
	check(syslog_incoming_to_syslog(4)['success'], 'The transfer with a retried row succeeds');
	check(table_count('syslog') === 4, 'The bounds reach the retried row, so it is not archived a second time');
	check(table_count('syslog_incoming') === 0, 'The retried and new rows are removed from incoming');
} catch (Throwable $error) {
	$failures[] = $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')';
} finally {
	drop_database();
}

finish_checks();
