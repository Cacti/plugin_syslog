<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Upgrades add the replication source columns to existing archive tables, so
 * schema repair must add their index too: without it every transfer's
 * duplicate check scans the archive once per incoming row. On the alert log
 * the index is unique, so the Main Collector keeps each remote alarm once.
 */

afterEach(function () {
	syslog_test_reset_globals();
});

function replication_index_setup(bool $index_exists, bool $alter_ok = true, bool $built_elsewhere = false): stdClass {
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['syslogdb_default'] = 'syslogdb';
	$GLOBALS['syslog_cnn'] = new stdClass();

	syslog_load_plugin_source('includes/functions.php');
	syslog_load_plugin_source('includes/schema.php');

	$state = new stdClass();
	$state->added  = [];
	$state->tables = [];
	$state->logged = [];

	test_override('syslog_db_table_exists', static fn() => true);
	test_override('syslog_db_column_exists', static fn() => true);
	test_override('syslog_db_add_column', static fn() => true);
	test_override('db_update_table', static fn() => true);
	test_override('cacti_log', static function ($message) use ($state) {
		$state->logged[] = $message;
	});
	// Another session's build of the index commits while this one's ALTER waits.
	test_override('syslog_db_fetch_cell_prepared', static function ($sql, $params) use ($index_exists, $built_elsewhere, $state) {
		return ($params[2] ?? '') === 'replication_source' ? (int) ($index_exists || ($built_elsewhere && in_array($params[1], $state->tables, true))) : 1;
	});
	test_override('db_execute', static function ($sql) use ($state, $alter_ok) {
		if (preg_match('/ALTER TABLE `syslogdb`\.`(\w+)`\s+ADD (UNIQUE )?INDEX `replication_source`/', $sql, $match)) {
			$state->tables[] = $match[1];
			$state->added[]  = $match[1] . ($match[2] ?? '' ? ' (unique)' : '');

			if (!$alter_ok) {
				$GLOBALS['database_last_error'] = "DB Exec Failed!, Error 1061: Duplicate key name 'replication_source'";
			}

			return $alter_ok;
		}

		return true;
	});

	return $state;
}

it('adds the missing replication source index to both archive tables, the alert log and the receipts', function () {
	$state = replication_index_setup(false);

	expect(syslog_ensure_table_structures())->toBeTrue()
		->and($state->added)->toBe(['syslog', 'syslog_removed', 'syslog_logs (unique)', 'syslog_replication_receipts']);
});

it('leaves an existing replication source index alone', function () {
	$state = replication_index_setup(true);

	expect(syslog_ensure_table_structures())->toBeTrue()
		->and($state->added)->toBe([]);
});

it('fails schema repair when the index cannot be added', function () {
	$state = replication_index_setup(false, false);

	expect(syslog_ensure_table_structures())->toBeFalse()
		->and($state->added)->toBe(['syslog'])
		->and($state->logged[0] ?? '')->toContain('Unable to add the replication_source index to syslog');
});

it('accepts an index another session finished building while its ALTER waited', function () {
	$state = replication_index_setup(false, false, true);
	$GLOBALS['database_last_error'] = '';

	expect(syslog_ensure_table_structures())->toBeTrue()
		->and($state->added)->toBe(['syslog', 'syslog_removed', 'syslog_logs (unique)', 'syslog_replication_receipts'])
		->and($state->logged)->toBe([])
		->and($GLOBALS['database_last_error'])->toBe('');
});

it('keeps an earlier database error after accepting an index built elsewhere', function () {
	replication_index_setup(false, false, true);
	$GLOBALS['database_last_error'] = 'earlier failure';

	expect(syslog_ensure_table_structures())->toBeTrue()
		->and($GLOBALS['database_last_error'])->toBe('earlier failure');
});

it('fails schema repair when the receipts cannot be upgraded', function (string $step) {
	$state = replication_index_setup(true);

	if ($step === 'column') {
		test_override('syslog_db_add_column', static fn ($table) => $table !== 'syslog_replication_receipts');
	} else {
		test_override('syslog_db_fetch_cell_prepared', static fn ($sql, $params) => (int) ($params[1] !== 'syslog_replication_receipts'));
		test_override('db_execute', static fn ($sql) => !str_contains($sql, 'syslog_replication_receipts'));
	}

	expect(syslog_ensure_table_structures())->toBeFalse();
})->with(['column', 'index']);

it('leaves the receipts of the Main Collector alone on a remote collector', function () {
	$state = replication_index_setup(false);
	$GLOBALS['config']['poller_id'] = 2;
	$columns = [];
	test_override('syslog_db_add_column', static function ($table) use (&$columns) {
		$columns[] = $table;

		return true;
	});

	expect(syslog_ensure_table_structures())->toBeTrue()
		->and($columns)->not->toContain('syslog_replication_receipts')
		->and($state->added)->toBe(['syslog', 'syslog_removed', 'syslog_logs (unique)']);
});
