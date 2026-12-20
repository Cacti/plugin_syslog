<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The transfer's archive lookups join on logtime, which never prunes
 * partitions by itself; the slice's logtime range is bound as constants so
 * each lookup probes only the partitions that can hold a match.
 */

function transfer_pruning_run(array $bounds): array {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['syslogdb_default'] = 'syslog';
	$calls = [];

	test_override('syslog_db_fetch_row_prepared', function ($sql) use ($bounds, &$calls) {
		$calls['BOUNDS'] = $sql;

		return $bounds;
	});
	test_override('syslog_db_execute_prepared', function ($sql, $params) use (&$calls) {
		if (preg_match('/^\s*(INSERT|DELETE)/', $sql, $match)) {
			$calls[$match[1]] = [$sql, $params];
		}

		return true;
	});

	expect(syslog_incoming_to_syslog(100, 51, 100)['success'])->toBeTrue();

	return $calls;
}

it('bounds both archive lookups to the slice logtime range', function () {
	$calls = transfer_pruning_run(['low' => '2026-12-14 04:00:00.000', 'high' => '2026-12-14 04:00:09.999']);

	expect($calls['BOUNDS'])->toContain('WHERE si.status IN (1, 2) AND si.seq <= ?')
		->and($calls['INSERT'][0])->toContain('AND archived.logtime = si.logtime AND archived.logtime BETWEEN ? - INTERVAL 1 HOUR AND ? + INTERVAL 1 HOUR')
		->and($calls['INSERT'][1])->toBe([1, 1, '2026-12-14 04:00:00.000', '2026-12-14 04:00:09.999', 100, 51, 100])
		->and($calls['DELETE'][0])->toContain('AND receipt.logtime = syslog_incoming.logtime AND receipt.logtime BETWEEN ? - INTERVAL 1 HOUR AND ? + INTERVAL 1 HOUR')
		->and($calls['DELETE'][1])->toBe([100, 51, 100, 1, '2026-12-14 04:00:00.000', '2026-12-14 04:00:09.999']);
});

it('keeps the exact unbounded lookups when the range is unavailable', function (array $bounds) {
	$calls = transfer_pruning_run($bounds);

	expect($calls['INSERT'][0])->not->toContain('archived.logtime BETWEEN')
		->and($calls['INSERT'][1])->toBe([1, 1, 100, 51, 100])
		->and($calls['DELETE'][0])->not->toContain('logtime BETWEEN')
		->and($calls['DELETE'][1])->toBe([100, 51, 100, 1]);
})->with([
	'query failed'   => [[]],
	'no slice rows'  => [['low' => null, 'high' => null]],
]);
