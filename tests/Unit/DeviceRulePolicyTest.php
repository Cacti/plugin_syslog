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

it('keeps global maintenance closed unless a device rule explicitly permits a priority', function () {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default'] = 'syslog';
	$GLOBALS['syslog_incoming_config'] = ['hostField' => 'host', 'priorityField' => 'priority_id'];

	$active = syslog_device_rule_sql(true);
	// Maintenance must not let a host with no device rule through: an EXISTS
	// filter is required while maintenance is active.
	expect($active['sql'])->toContain('AND EXISTS')
		->toContain("dr.allow_maintenance = 'on'")
		->toContain('pass_through_priority')
		// An active device pause still applies during maintenance.
		->toContain('AND NOT EXISTS');
	expect($active['params'])->toHaveCount(1);

	$inactive = syslog_device_rule_sql(false);
	expect($inactive['sql'])->not->toContain('AND EXISTS')
		->toContain('AND NOT EXISTS');
});

it('creates and replicates device rules for remote collectors', function () {
	$schema     = plugin_test_read_source('includes/schema.php');
	$processing = plugin_test_read_source('includes/processing.php');
	$setup      = plugin_test_read_source('setup.php');

	expect($schema)->toContain('CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_device_rule`');
	expect(substr($schema, strpos($schema, 'function syslog_setup_table_new'),
		strpos($schema, 'function syslog_ensure_table_structures') - strpos($schema, 'function syslog_setup_table_new')))
		->toContain('syslog_create_device_rule_table();');
	expect($setup)->not->toContain('syslog_create_device_rule_table();');
	expect($processing)->toContain("['syslog_alert', 'syslog_device_rule', 'syslog_remove', 'syslog_reports']")
		->toContain("syslog_replace_data(\$table, \$rows, \$data['rcnn_id'], \$syslog_cnn, (int) \$data['remote_poller_id'])");
});

it('maps the legacy host_id hostField to the incoming host column', function () {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default'] = 'syslog';
	$GLOBALS['syslog_incoming_config'] = ['hostField' => 'host_id', 'priorityField' => 'priority_id'];

	expect(syslog_incoming_host_field())->toBe('host');

	$filter = syslog_device_rule_sql(true);
	expect($filter['sql'])->toContain('dr.host = `syslog_incoming`.`host`')
		->not->toContain('`host_id`');

	$GLOBALS['syslog_incoming_config'] = ['hostField' => 'src_host'];
	expect(syslog_incoming_host_field())->toBe('src_host');
});

it('correlates device suppression and maintenance exceptions with the incoming message host', function () {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default'] = 'syslog';
	$GLOBALS['syslog_incoming_config'] = ['hostField' => 'host', 'priorityField' => 'priority_id'];
	foreach ([false, true] as $maintenance) {
		$filter = syslog_device_rule_sql($maintenance);
		expect($filter['sql'])->toContain('dr.host = `syslog_incoming`.`host`')
			->toContain('COALESCE(`syslog_incoming`.`priority_id`, 99)')
			->not->toContain('dr.host = `host`');
		expect(substr_count($filter['sql'], 'dr.host = `syslog_incoming`.`host`'))->toBe($maintenance ? 2 : 1);
	}
});
