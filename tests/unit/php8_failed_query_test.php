<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Issue #508: a failed query returns false, and an SQL Expression rule may
 * contain a literal '?'.  Neither may raise a TypeError or ValueError under
 * PHP 8.
 */

afterEach(function () {
	syslog_test_reset_globals();
});


it('fills placeholders in order and leaves quoted question marks alone', function () {
	syslog_load_plugin_source('includes/functions.php');

	$sql = "SELECT * FROM syslog_incoming WHERE (message LIKE '%?%' OR host = \"a?b\") AND `status` = ? AND `seq` <= ?";

	expect(syslog_approx_sql($sql, [1, 100]))
		->toBe("SELECT * FROM syslog_incoming WHERE (message LIKE '%?%' OR host = \"a?b\") AND `status` = 1 AND `seq` <= 100");
});


it('keeps unmatched placeholders instead of throwing a ValueError', function () {
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_approx_sql('message = ? AND host = ? AND x = ?', ['a%b', 'it\'s?']))
		->toBe('message = a%b AND host = it\'s? AND x = ?');
});


it('builds empty search choices when the lookup query fails', function () {
	syslog_load_plugin_source('includes/functions.php');

	$GLOBALS['syslogdb_default'] = 'syslog';

	test_override('syslog_db_fetch_assoc', static fn() => false);

	expect(syslog_search_choices())->toBe([
		'facility'    => [],
		'facility_id' => [],
		'priority'    => [],
		'priority_id' => [],
	]);
});


it('resolves no hosts when the incoming host query fails', function () {
	syslog_load_plugin_source('includes/functions.php');

	$GLOBALS['syslogdb_default'] = 'syslog';

	test_override('read_config_option', static fn($key) => $key === 'syslog_resolve_hostname' ? 'on' : '');
	test_override('syslog_db_fetch_assoc_prepared', static fn() => false);

	expect(syslog_resolve_incoming_hosts(100))->toBe(0)
		->and(syslog_resolve_incoming_hosts(100, 1, 50))->toBe(0);
});
