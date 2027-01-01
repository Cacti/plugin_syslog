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
 * The Main Collector keeps one receipt for each remote event, so an event sent
 * again after a lost response is not archived twice. A rebuilt remote numbers
 * its events from 1 again: those are new events. Receipts of delivered events
 * are removed after a while, never those of events still in the outbox.
 */

require __DIR__ . '/support/database_shim.php';
require __DIR__ . '/support/test_database.php';

function db_execute_prepared($sql, $params = [], ...$args) {
	return run_sql($sql, $params);
}

function db_fetch_cell_prepared($sql, $params = [], ...$args) {
	return syslog_db_fetch_cell_prepared($sql, $params);
}

function db_column_exists($table, $column, ...$args) {
	return syslog_db_column_exists($table, $column);
}

function receipts_query($sql, $params = []) {
	$statement = $GLOBALS['pdo']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(PDO::FETCH_COLUMN);
}

/** Queue one event as the remote collector's transfer does. */
function queue_event($number, $logtime, $message, $queued = null) {
	run_sql("INSERT INTO syslog_replication_output (source_poller_id, source_event_id, facility_id, priority_id, program, logtime, host, message, disposition, created_at)
		VALUES (2, ?, 1, 3, 'app', ?, 'edge', ?, 'syslog', ?)", [$number, $logtime, $message, $queued ?? $logtime]);
}

/** Deliver the outbox; with a lost response the queued rows stay for another attempt. */
function deliver($lose_response = false) {
	global $pdo;

	if ($lose_response) {
		$pdo->exec('CREATE TEMPORARY TABLE outbox_copy AS SELECT * FROM syslog_replication_output');
	}

	$sent = syslog_replication_deliver_online();

	if ($lose_response) {
		$pdo->exec('INSERT INTO syslog_replication_output SELECT * FROM outbox_copy');
		$pdo->exec('DROP TEMPORARY TABLE outbox_copy');
	}

	return $sent;
}

function archived_messages() {
	return receipts_query('SELECT message FROM syslog WHERE replication_source_poller_id = 2 ORDER BY logtime, seq');
}

function empty_tables() {
	foreach (['syslog', 'syslog_removed', 'syslog_replication_output', 'syslog_replication_receipts'] as $table) {
		$GLOBALS['pdo']->exec('DELETE FROM ' . quoted_identifier($table));
	}
}

try {
	fresh_database();
	syslog_setup_table_new(['upgrade_type' => 'upgrade', 'engine' => 'InnoDB', 'days' => 30, 'db_type' => 'part'], false);

	foreach (['syslog_saved_searches', 'syslog_saved_searches_perm', 'syslog_dashboards', 'syslog_dashboards_perm', 'syslog_dashboard_panels'] as $table) {
		$pdo->exec('CREATE TABLE IF NOT EXISTS ' . quoted_identifier($table) . ' (id INT)');
	}

	$receipt_schema = static fn () => [
		syslog_db_column_exists('syslog_replication_receipts', 'event_digest'),
		receipts_query("SELECT CONCAT(INDEX_NAME, ':', GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)) FROM information_schema.STATISTICS
			WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'syslog_replication_receipts' GROUP BY INDEX_NAME ORDER BY INDEX_NAME"),
	];
	$installed = $receipt_schema();
	check($installed[0] && in_array('replication_source:source_poller_id,accepted_at', $installed[1], true), 'A new install stores the event digest and finds the receipts of one collector by age');

	// This process is the remote collector, and the same database plays the Main Collector.
	$remote = static function () {
		$GLOBALS['config']['poller_id']  = 2;
		$GLOBALS['config']['connection'] = 'online';
		$GLOBALS['remote_db_cnn_id']     = $GLOBALS['syslog_cnn'];
		$GLOBALS['database_default']     = 'syslog_review_check';
		$GLOBALS['options']['syslog_remote_enabled']       = 'on';
		$GLOBALS['options']['syslog_remote_store_records'] = 'on';
	};
	$remote();

	// ---- New receipts --------------------------------------------------------------
	queue_event(1, '2026-12-01 10:00:00', 'before the rebuild');
	check(deliver(true) === 1 && deliver() === 1 && archived_messages() === ['before the rebuild'], 'An event sent again after a lost response is archived once');

	queue_event(1, '2026-12-02 10:00:00', 'after the rebuild');
	check(deliver(true) === 1 && archived_messages() === ['before the rebuild', 'after the rebuild'], 'A rebuilt collector reusing a number has its event archived');
	check(deliver() === 1 && archived_messages() === ['before the rebuild', 'after the rebuild'], 'That event is also archived once when it is sent again');

	queue_event(1, '2026-12-02 10:00:00', 'same second, other text');
	check(deliver() === 1 && count(archived_messages()) === 3, 'Events of the same second are told apart by their text');

	// A retried batch can hold new events behind the ones already accepted.
	empty_tables();
	queue_event(1, '2026-12-03 10:00:00', 'first');
	deliver(true);
	queue_event(2, '2026-12-03 10:00:01', 'second');
	check(deliver() === 2 && archived_messages() === ['first', 'second'], 'A retried batch archives only its new events');

	// ---- Receipts of an older install -----------------------------------------------
	empty_tables();
	$pdo->exec('ALTER TABLE syslog_replication_receipts DROP INDEX replication_source, DROP COLUMN event_digest');
	$old_receipt = static function ($number, $accepted) {
		run_sql("INSERT INTO syslog_replication_receipts (source_poller_id, source_event_id, disposition, accepted_at) VALUES (2, ?, 'syslog', ?)", [$number, $accepted]);
	};
	$archive = static function ($number, $logtime, $message, $table = 'syslog') {
		run_sql('INSERT INTO ' . quoted_identifier($table) . ' (logtime, priority_id, facility_id, program_id, host_id, message, message_digest, replication_source_poller_id, replication_source_event_id)
			VALUES (?, 3, 1, 1, 1, ?, MD5(?), 2, ?)', [$logtime, $message, $message, $number]);
	};
	$seed_old = static function () use ($old_receipt, $archive) {
		empty_tables();

		foreach ([1 => 'accepted', 2 => 'old event', 3 => 'moved', 4 => null, 5 => null] as $number => $message) {
			$old_receipt($number, '2026-12-01 10:05:00');

			if ($message !== null) {
				$archive($number, '2026-12-01 10:00:00', $message, $number === 3 ? 'syslog_removed' : 'syslog');
			}
		}

		queue_event(1, '2026-12-01 10:00:00', 'accepted');
		queue_event(2, '2026-12-05 10:00:00', 'new event');
		queue_event(3, '2026-12-01 10:00:00', 'moved');
		// The archived message of these receipts is gone: one was queued before, one after its receipt.
		queue_event(4, '2026-12-01 10:00:00', 'accepted and deleted since');
		queue_event(5, '2026-12-05 10:00:00', 'new after deletion');
	};
	$expected = ['accepted', 'new after deletion', 'new event', 'old event'];
	$sorted   = static function () {
		$messages = archived_messages();
		sort($messages);

		return $messages;
	};

	$seed_old();
	check(deliver(true) === 5 && $sorted() === $expected, 'A remote upgraded before the Main Collector tells reused numbers apart by the archived message');
	check(deliver() === 5 && $sorted() === $expected, 'and still recognizes every event sent again');

	$seed_old();
	$config['poller_id'] = 1;
	check(syslog_ensure_table_structures() === true && $receipt_schema() === $installed, 'An upgrade gives the receipts of an older install the same schema as a new install');
	check(count(receipts_query('SELECT source_event_id FROM syslog_replication_receipts WHERE event_digest IS NULL')) === 5, 'and keeps every receipt');
	check(syslog_ensure_table_structures() === true && $receipt_schema() === $installed, 'A repeated upgrade changes nothing');
	$remote();
	check(deliver(true) === 5 && $sorted() === $expected, 'An upgraded install recognizes the events of its old receipts and stores the new ones');
	check(deliver() === 5 && $sorted() === $expected, 'and still recognizes every event sent again after the upgrade');

	// ---- Removing old receipts ------------------------------------------------------
	empty_tables();
	$receipts = static fn () => receipts_query('SELECT CONCAT(source_poller_id, \':\', source_event_id) FROM syslog_replication_receipts ORDER BY source_poller_id, source_event_id');

	foreach ([[2, 1, 60], [2, 2, 60], [2, 3, 6], [3, 1, 60]] as [$poller, $number, $days]) {
		run_sql("INSERT INTO syslog_replication_receipts (source_poller_id, source_event_id, disposition, accepted_at) VALUES (?, ?, 'syslog', NOW() - INTERVAL ? DAY)", [$poller, $number, $days]);
	}

	// Event 2 was accepted 60 days ago and its response was lost; the collector has been away since.
	queue_event(2, '2026-10-01 10:00:00', 'still queued');
	$archive(2, '2026-10-01 10:00:00', 'still queued');
	check(syslog_replication_prune_receipts() === 1 && $receipts() === ['2:2', '2:3', '3:1'], 'Only this collector\'s old receipts of delivered events are removed');
	check(deliver() === 1 && archived_messages() === ['still queued'], 'The event that waited past the limit is not archived twice');
	check(syslog_replication_prune_receipts() === 1 && $receipts() === ['2:3', '3:1'], 'Its receipt is removed once it left the outbox');

	test_database_sequences($pdo, 25000);
	$pdo->exec("INSERT INTO syslog_replication_receipts (source_poller_id, source_event_id, disposition, accepted_at) SELECT 2, seq + 100, 'syslog', NOW() - INTERVAL 30 DAY FROM seq_1_to_25000");
	check(syslog_replication_prune_receipts() === 20000 && syslog_replication_prune_receipts() === 5000 && $receipts() === ['2:3', '3:1'], 'One run removes a bounded number of receipts and the next continues');
} catch (Throwable $error) {
	$failures[] = $error->getMessage() . ' (' . basename($error->getFile()) . ':' . $error->getLine() . ')';
} finally {
	drop_database();
}

finish_checks();
