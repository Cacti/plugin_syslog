<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * A report's body defaults to an empty string, as the upgrade sets it, so a
 * new install and an upgraded one end with the same column.
 */

it('creates and repairs the report body with the same empty default as the upgrade', function () {
	$schema = plugin_test_read_source('includes/schema.php');
	$setup  = plugin_test_read_source('setup.php');
	$table  = substr($schema, strpos($schema, '`$syslogdb_default`.`syslog_reports`'));

	expect(substr($table, 0, strpos($table, 'ENGINE')))->toContain("body varchar(8192) NOT NULL default '',");
	expect($schema)->toContain("['name' => 'body', 'type' => 'varchar(8192)', 'NULL' => false, 'default' => '', 'after' => 'lastsent']")
		->not->toContain("'name' => 'body', 'type' => 'varchar(8192)', 'NULL' => false, 'default' => '0'");
	expect($setup)->toContain('ALTER TABLE syslog_reports MODIFY column body VARCHAR(8192) NOT NULL default ""');
});
