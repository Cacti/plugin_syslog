<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Parallel workers each take one seq slice of the incoming batch. The slices
 * must cover the batch without overlap and hold about the same number of rows,
 * even when the batch's seq range has large gaps.
 */

/**
 * Answer the slice queries from an in-memory incoming table.
 *
 * @param array<int, int> $rows   seq => status
 * @param bool            $broken Whether the boundary query fails.
 */
function syslog_slice_fixture(array $rows, bool $broken = false): void {
	syslog_test_reset_globals();
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default'] = 'syslog';

	$batch = function (int $max_seq, string $sql) use ($rows): array {
		$wanted = str_contains($sql, '`status` IN (1, 2)') ? [1, 2] : [1];
		$seqs   = array_keys(array_filter($rows, fn ($status, $seq) => in_array($status, $wanted, true) && $seq <= $max_seq, ARRAY_FILTER_USE_BOTH));
		sort($seqs);

		return $seqs;
	};

	test_override('syslog_db_fetch_row_prepared', function ($sql, $params) use ($batch) {
		$seqs = $batch((int) $params[0], $sql);

		return ['rows' => (string) count($seqs), 'first' => $seqs ? (string) $seqs[0] : null];
	});
	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params) use ($batch, $broken) {
		preg_match('/OFFSET (\d+)/', $sql, $offset);

		return $broken ? false : (string) ($batch((int) $params[0], $sql)[(int) $offset[1]] ?? '');
	});
}

/** Count the batch rows in each slice, checking the slices are contiguous. */
function syslog_slice_rows(array $slices, array $rows, int $max_seq, array $statuses = [1]): array {
	$counts = [];
	$next   = null;

	foreach ($slices as $slice) {
		expect($slice['start'])->toBeLessThanOrEqual($slice['end']);

		if ($next !== null) {
			expect($slice['start'])->toBe($next);
		}

		$next     = $slice['end'] + 1;
		$counts[] = count(array_filter($rows, fn ($status, $seq) => in_array($status, $statuses, true) && $seq >= $slice['start'] && $seq <= $slice['end'], ARRAY_FILTER_USE_BOTH));
	}

	expect(end($slices)['end'])->toBe($max_seq);

	return $counts;
}

it('gives each worker about the same number of rows when the seq range has gaps', function (int $workers) {
	// One row stuck far below the batch, as a message with no host stays queued.
	$rows = [1000 => 1];

	for ($seq = 50001; $seq <= 70000; $seq++) {
		$rows[$seq] = $seq % 10 === 0 ? 0 : 1;
	}

	syslog_slice_fixture($rows);
	$slices = syslog_compute_row_slices(69990, $workers);
	$counts = syslog_slice_rows($slices, $rows, 69990);

	expect($slices)->toHaveCount($workers)
		->and($slices[0]['start'])->toBe(1000)
		->and(array_sum($counts))->toBe(17992)
		->and(max($counts) - min($counts))->toBeLessThanOrEqual(1);
})->with([2, 3, 4, 7]);

it('uses one slice per row when the batch has fewer rows than workers', function () {
	$rows = [5 => 1, 9 => 1, 40 => 0];

	syslog_slice_fixture($rows);

	expect(syslog_compute_row_slices(40, 8))->toBe([['start' => 5, 'end' => 5], ['start' => 6, 'end' => 40]]);
});

it('returns no slices for an empty batch', function () {
	syslog_slice_fixture([3 => 0, 4 => 0]);

	expect(syslog_compute_row_slices(4, 2))->toBe([]);
});

it('falls back to one slice when a boundary cannot be read', function () {
	syslog_slice_fixture([10 => 1, 20 => 1, 30 => 1], true);

	expect(syslog_compute_row_slices(30, 3))->toBe([['start' => 10, 'end' => 30]]);
});

it('counts rows kept for a transfer retry in the transfer round only', function () {
	// A failed transfer keeps its rows, already alerted on, below the new batch.
	$rows = array_fill(1, 18000, 2);

	for ($seq = 50001; $seq <= 70000; $seq++) {
		$rows[$seq] = 1;
	}

	syslog_slice_fixture($rows);

	$transfer   = syslog_compute_row_slices(70000, 2, true);
	$references = syslog_compute_row_slices(70000, 2);

	expect(syslog_slice_rows($transfer, $rows, 70000, [1, 2]))->toBe([19000, 19000])
		->and($transfer[0]['start'])->toBe(1)
		->and(syslog_slice_rows($references, $rows, 70000))->toBe([10000, 10000])
		->and($references[0]['start'])->toBe(50001);
});

it('covers all retained fixture rows after removal leaves gaps between batches', function () {
	$rows = [];

	for ($seq = 1; $seq <= 30000; $seq++) {
		if ($seq % 3 !== 0) {
			$rows[$seq] = 2;
		}
	}

	syslog_slice_fixture($rows);
	$slices = syslog_compute_row_slices(30000, 4, true);

	expect(syslog_slice_rows($slices, $rows, 30000, [2]))->toBe([5000, 5000, 5000, 5000]);
});
