<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The import pages print their own multipart form, which has no id. Cacti's
 * AJAX submit script looks the form up by id and fails on an empty one, and
 * could not post a file anyway, so the pages submit as a plain form.
 */

afterEach(function () {
	syslog_test_reset_globals();
});

it('submits the rule import page as a plain form', function (string $file) {
	$buttons = [];
	test_override('form_save_button', function (...$args) use (&$buttons) {
		$buttons[] = $args;
	});

	ob_start();
	syslog_test_extract_function($file, 'import')();
	ob_end_clean();

	expect($buttons)->toBe([['', 'import', 'id', false]]);
})->with(['syslog_alerts.php', 'syslog_removal.php', 'syslog_reports.php']);

it('returns a failed report import to the page with its header', function () {
	expect(plugin_test_read_source('syslog_reports.php'))->toContain("syslog_get_import_xml_payload('syslog_reports.php')");
});
