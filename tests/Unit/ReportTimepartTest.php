<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

it('reads report send times as seconds after midnight', function ($timepart, int $expected) {
	syslog_load_plugin_source('includes/functions.php');

	expect(syslog_report_timepart_seconds($timepart))->toBe($expected);
})->with([
	'old column default' => ['00:00', 0],
	'HH:MM'              => ['13:30', 48600],
	'H:MM'               => ['7:30', 27000],
	'seconds string'     => ['48600', 48600],
	'seconds integer'    => [1800, 1800],
	'empty'              => ['', 0],
	'junk'               => ['noon', 0],
	'negative'           => ['-5', 0],
	'past midnight'      => ['99999', 86400],
]);

it('stores seconds with a 0 default on install and converts old rows on upgrade', function () {
	$setup = plugin_test_read_source('setup.php');
	$check_upgrade = substr($setup, strpos($setup, 'function syslog_check_upgrade'));

	expect(plugin_test_read_source('includes/schema.php'))->toContain("timepart int(10) unsigned NOT NULL default '0',")
		->not->toContain('timepart char(5)');
	expect($check_upgrade)->toContain("WHERE timepart NOT REGEXP '^[0-9]+$'")
		->toContain("['name' => 'timepart', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0']");
	expect(strpos($check_upgrade, 'syslog_report_timepart_seconds($report[\'timepart\'])'))->toBeInt()
		->toBeLessThan(strpos($check_upgrade, "['name' => 'timepart'"));
});

it('converts imported HH:MM send times and processes old rows without warnings', function () {
	expect(plugin_test_read_source('syslog_reports.php'))->toContain("\$save['timepart'] = syslog_report_timepart_seconds(\$value);")
		->toContain("\$syslog_times[\$timepart] ?? gmdate('H:i', \$timepart)");
	expect(plugin_test_read_source('includes/functions.php'))
		->toContain("\$base_start_time = syslog_report_timepart_seconds(\$report['timepart']);");
});
