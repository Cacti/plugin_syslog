<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Partition maintenance caps its metadata lock wait at 30 seconds around each
 * ALTER, as cli/upgrade_partitioning.php does, and restores the session value
 * afterwards. Without the cap an ALTER behind a long read waits for the
 * server's lock_wait_timeout, a day by default on MariaDB.
 */

/**
 * Drive partition maintenance to its ALTER statements. $lock_wait is what the
 * session reports for lock_wait_timeout; $alter_ok is the ALTER result; and
 * $set_ok answers each SET SESSION statement in turn, the last repeating.
 */
function partition_wait_setup($lock_wait, bool $alter_ok = true, array $set_ok = [true]): void {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default'] = 'syslog_test';
	$GLOBALS['partition_wait']   = ['statements' => [], 'logs' => [], 'set_ok' => $set_ok];

	test_override('syslog_db_fetch_cell', fn ($sql) => $sql === 'SELECT @@SESSION.lock_wait_timeout' ? $lock_wait : '');
	test_override('syslog_db_execute', function ($sql) {
		$GLOBALS['partition_wait']['statements'][] = $sql;
		$set_ok                                    = &$GLOBALS['partition_wait']['set_ok'];

		return count($set_ok) > 1 ? array_shift($set_ok) : $set_ok[0];
	});
	test_override('syslog_db_execute_prepared', function ($sql) use ($alter_ok) {
		$GLOBALS['partition_wait']['statements'][] = preg_replace('/\s+/', ' ', $sql);

		return $alter_ok;
	});
	test_override('cacti_log', function ($text) {
		$GLOBALS['partition_wait']['logs'][] = $text;
	});
	test_override('syslog_db_fetch_cell_prepared', fn ($sql) => str_contains($sql, "LIKE 'h%'") ? 0 : 1);
	test_override('syslog_db_fetch_row_prepared', function ($sql) {
		if (str_contains($sql, 'AS max_boundary')) {
			return ['max_boundary' => 0, 'partition_expression' => 'unix_timestamp(logtime)'];
		}

		if (str_contains($sql, 'AS overflow_rows')) {
			return ['overflow_rows' => 0, 'overflow_bytes' => 0];
		}

		return str_contains($sql, 'SHOW CREATE TABLE') ? ['Create Table' => 'PARTITION BY RANGE (UNIX_TIMESTAMP(logtime))'] : [];
	});
	test_override('read_config_option', fn ($name) => $name === 'syslog_retention' ? '7' : '');
	test_override('syslog_db_fetch_assoc_prepared', fn () => [
		['PARTITION_NAME' => 'd20000101', 'PARTITION_DESCRIPTION' => '946771200', 'PARTITION_EXPRESSION' => 'UNIX_TIMESTAMP(`logtime`)'],
		['PARTITION_NAME' => 'd20000102', 'PARTITION_DESCRIPTION' => '946857600', 'PARTITION_EXPRESSION' => 'UNIX_TIMESTAMP(`logtime`)'],
	]);
}

function partition_wait_create(): bool {
	$reason = '';

	return syslog_partition_create('syslog', 1767398400, $reason, 'day');
}

const PARTITION_WAIT_REORGANIZE = 'ALTER TABLE `syslog_test`.`syslog` REORGANIZE PARTITION dMaxValue INTO ( PARTITION d20260103 VALUES LESS THAN (1767484800), PARTITION dMaxValue VALUES LESS THAN MAXVALUE)';

it('caps the lock wait around the partition create ALTER and restores it', function () {
	partition_wait_setup('86400');

	expect(partition_wait_create())->toBeTrue()
		->and($GLOBALS['partition_wait']['statements'])->toBe([
			'SET SESSION lock_wait_timeout = 30',
			PARTITION_WAIT_REORGANIZE,
			'SET SESSION lock_wait_timeout = 86400',
		]);
});

it('restores the lock wait when the partition create ALTER fails', function () {
	partition_wait_setup('600', false);

	expect(partition_wait_create())->toBeFalse()
		->and($GLOBALS['partition_wait']['statements'])->toBe([
			'SET SESSION lock_wait_timeout = 30',
			PARTITION_WAIT_REORGANIZE,
			'SET SESSION lock_wait_timeout = 600',
		]);
});

it('caps the lock wait around each partition DROP and restores it', function () {
	partition_wait_setup('86400');

	expect(syslog_partition_remove('syslog'))->toBe(2)
		->and($GLOBALS['partition_wait']['statements'])->toBe([
			'SET SESSION lock_wait_timeout = 30',
			'ALTER TABLE `syslog_test`.`syslog` DROP PARTITION `d20000101`',
			'SET SESSION lock_wait_timeout = 86400',
			'SET SESSION lock_wait_timeout = 30',
			'ALTER TABLE `syslog_test`.`syslog` DROP PARTITION `d20000102`',
			'SET SESSION lock_wait_timeout = 86400',
		]);
});

it('runs the ALTER as before when the lock wait cannot be read or set', function ($lock_wait, array $set_ok, array $statements) {
	partition_wait_setup($lock_wait, true, $set_ok);

	expect(partition_wait_create())->toBeTrue()
		->and($GLOBALS['partition_wait']['statements'])->toBe($statements);
})->with([
	'unreadable' => [false, [true], [PARTITION_WAIT_REORGANIZE]],
	'not set'    => ['86400', [false], ['SET SESSION lock_wait_timeout = 30', PARTITION_WAIT_REORGANIZE]],
]);

it('logs a lock wait that could not be restored', function () {
	partition_wait_setup('86400', true, [true, false]);

	expect(partition_wait_create())->toBeTrue()
		->and($GLOBALS['partition_wait']['logs'])->toContain('SYSLOG ERROR: Could not restore the session lock wait after partition maintenance');
});

it('caps the lock wait around the ALTER of a TO_DAYS partitioned table too', function () {
	partition_wait_setup('86400');
	test_override('syslog_db_fetch_row_prepared', function ($sql) {
		if (str_contains($sql, 'AS max_boundary')) {
			return ['max_boundary' => 0, 'partition_expression' => 'to_days(`logtime`)'];
		}

		if (str_contains($sql, 'AS overflow_rows')) {
			return ['overflow_rows' => 0, 'overflow_bytes' => 0];
		}

		return str_contains($sql, 'SHOW CREATE TABLE') ? ['Create Table' => 'PARTITION BY RANGE (TO_DAYS(logtime))'] : [];
	});

	expect(partition_wait_create())->toBeTrue()
		->and($GLOBALS['partition_wait']['statements'])->toBe([
			'SET SESSION lock_wait_timeout = 30',
			"ALTER TABLE `syslog_test`.`syslog` REORGANIZE PARTITION dMaxValue INTO ( PARTITION d20260103 VALUES LESS THAN (TO_DAYS('2026-01-04')), PARTITION dMaxValue VALUES LESS THAN MAXVALUE)",
			'SET SESSION lock_wait_timeout = 86400',
		]);
});
