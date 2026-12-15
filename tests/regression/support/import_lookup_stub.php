<?php
/*
 * The import lookup stub for import_roundtrip_test.php, whose namespace
 * cannot declare the global function the shared import lookup calls.
 *
 * The file answers 404 when requested over the web.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

function syslog_db_fetch_cell_prepared(...$args) {
	return $GLOBALS['existing_id'];
}
