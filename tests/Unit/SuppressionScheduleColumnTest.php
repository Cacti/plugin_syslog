<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * MySQL refuses a literal default on a TEXT column, so suppression_schedule
 * is nullable: an insert that leaves it out works on every server.
 */

it('creates and upgrades suppression_schedule as a nullable column', function () {
	$setup = plugin_test_read_source('setup.php');

	expect(plugin_test_read_source('includes/schema.php'))->toContain('`suppression_schedule` text default NULL,')
		->not->toContain('`suppression_schedule` text NOT NULL');
	expect(substr($setup, strpos($setup, 'function syslog_check_upgrade')))
		->toContain("['name' => 'suppression_schedule', 'type' => 'text', 'NULL' => true, 'after' => 'deduplication_minutes']");
});
