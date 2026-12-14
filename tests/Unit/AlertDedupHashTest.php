<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// Duplicate detection keeps different message sets apart.

beforeEach(function () {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default'] = 'syslogdb';
});

it('does not treat one message as a repeat of several others', function () {
	$alert = ['id' => 4, 'cooldown_minutes' => 0, 'deduplication_minutes' => 30];
	$pair  = [['host' => 'a', 'message' => 'one'], ['host' => 'b', 'message' => 'two']];
	$sent  = [];

	test_override('syslog_db_execute_prepared', static function ($sql, $params = []) use (&$sent) {
		$sent[$params[2]] = $params[3];

		return true;
	});
	test_override('syslog_db_fetch_cell_prepared', static function ($sql, $params = []) use (&$sent) {
		return $sent[$params[2]] ?? 0;
	});

	$first = syslog_alert_suppression_check($alert, '', $pair);
	syslog_alert_suppression_record($alert, $first);

	expect($first['allowed'])->toBeTrue()
		->and($first['dedup_hash'])->toMatch('/^[0-9a-f]{40}$/')
		->and(syslog_alert_suppression_check($alert, '', array_reverse($pair))['allowed'])->toBeFalse()
		->and(syslog_alert_suppression_check($alert, '', [...$pair, $pair[0]])['allowed'])->toBeFalse()
		// The same text, but a line break inside one message instead of a second match.
		->and(syslog_alert_suppression_check($alert, '', [['host' => 'a', 'message' => "one\nb\ntwo"]])['allowed'])->toBeTrue()
		->and(syslog_alert_suppression_check($alert, '', [['host' => 'a', 'message' => "\xff"]])['dedup_hash'])
		->not->toBe(syslog_alert_suppression_check($alert, '', [['host' => 'a', 'message' => "\xfe"]])['dedup_hash']);
});
