<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Report rules: the Filter Builder and SQL Expression report queries, and
 * the read-only "Test rule" preview that runs them against stored messages.
 */

function report_preview_capture(array &$calls, array $overrides = []): void {
	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params = []) use (&$calls, $overrides) {
		$calls[] = ['fn' => 'fetch_cell_prepared', 'sql' => $sql, 'params' => $params];

		return array_key_exists('count', $overrides) ? $overrides['count'] : '0';
	});

	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params = []) use (&$calls, $overrides) {
		$calls[] = ['fn' => 'fetch_assoc_prepared', 'sql' => $sql, 'params' => $params];

		return array_key_exists('sample', $overrides) ? $overrides['sample'] : [];
	});
}

function report_filter_rule(string $value): array {
	return [
		'type'    => 'filter',
		'message' => json_encode(['version' => 1, 'conditions' => [
			['join' => 'AND', 'negative' => false, 'field' => 'message', 'operator' => 'contains', 'value' => $value]
		]])
	];
}

beforeEach(function () {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default']         = 'syslogdb';
	$GLOBALS['syslog_rule_filter_error'] = '';
});

afterEach(function () {
	unset($GLOBALS['forcer']);
	syslog_test_reset_globals();
});

it('reads legacy report match types from the stored table', function (string $type, string $where) {
	$report = ['type' => $type, 'message' => 'core-sw1'];

	expect(syslog_get_report_sql($report))->toContain('FROM `syslogdb`.`syslog` AS sl')
		->and(syslog_get_report_sql($report))->toContain($where);
})->with([
	'begins with' => ['messageb', 'message LIKE ?'],
	'ends with'   => ['messagee', 'message LIKE ?'],
	'host'        => ['host', 'sh.host = ?'],
	'facility'    => ['facility', 'sf.facility = ?'],
	'program'     => ['program', 'sp.program = ?']
]);

it('processes Filter Builder reports with their bound values ahead of the time window', function () {
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/fixtures/threshold_notifications';
	$GLOBALS['forcer']              = true;

	test_override('read_config_option', static fn () => '');
	test_override('syslog_db_execute_prepared', static fn () => true);
	test_override('syslog_db_fetch_assoc', static fn () => [array_merge(report_filter_rule('FLOWVIEW'), [
		'id' => 7, 'name' => 'Flow', 'timepart' => 0, 'lastsent' => 0, 'timespan' => 3600, 'email' => 'ops@example.com', 'body' => ''
	])]);

	$queries = [];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params = []) use (&$queries) {
		$queries[] = ['sql' => $sql, 'params' => $params];

		return [];
	});

	expect(syslog_process_reports())->toBe(['total_reports' => 1, 'sent_reports' => 0])
		->and($queries)->toHaveCount(1)
		->and($queries[0]['sql'])->toContain('AND logtime BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)')
		->and($queries[0]['params'])->toHaveCount(3)
		->and($queries[0]['params'][0])->toBe('%FLOWVIEW%')
		->and($queries[0]['params'][2] - $queries[0]['params'][1])->toBe(3600)
		->and(abs($queries[0]['params'][2] - time()))->toBeLessThan(5);
});

it('compiles a Filter Builder report to bound SQL over the stored table', function () {
	$report = report_filter_rule('FLOWVIEW');
	$params = ['stale'];

	$sql = syslog_get_report_sql($report, $params);

	expect($sql)->toContain('FROM `syslogdb`.`syslog` AS sl')
		->and($sql)->toContain('LEFT JOIN `syslogdb`.`syslog_hosts` AS sh')
		->and($sql)->toContain('LEFT JOIN `syslogdb`.`syslog_programs` AS sp')
		->and($sql)->toContain('WHERE (')
		->and($sql)->not->toContain('FLOWVIEW')
		->and($params)->toBe(['%FLOWVIEW%']);
});

it('returns no report SQL when the filter does not compile', function () {
	$report = ['type' => 'filter', 'message' => 'not-json'];
	$params = ['stale'];

	expect(syslog_get_report_sql($report, $params))->toBe('')
		->and($params)->toBe([])
		->and($GLOBALS['syslog_rule_filter_error'])->not->toBe('');
});

it('resolves host and program names for SQL Expression reports without joins', function () {
	$report = ['type' => 'sql', 'message' => 'host_id = 1'];

	$sql = syslog_get_report_sql($report);

	expect($sql)->toContain('FROM `syslogdb`.`syslog` AS syslog')
		->and($sql)->toContain('AS host')
		->and($sql)->toContain('AS program')
		->and($sql)->not->toContain('JOIN')
		->and($sql)->toContain('WHERE (host_id = 1)');
});

it('reads report SQL from an alternate source when one is given', function () {
	$report = ['type' => 'messagec', 'message' => 'x'];

	expect(syslog_get_report_sql($report, $params, '(SELECT * FROM recent)'))->toContain('FROM (SELECT * FROM recent) AS sl');
});

it('previews a report against the most recent stored messages', function () {
	$calls = [];
	report_preview_capture($calls, [
		'count'  => '2',
		'sample' => [
			['seq' => '9', 'logtime' => '2026-11-18 10:03:00', 'host' => 'edge-rtr2', 'program' => 'flowview', 'message' => 'FLOWVIEW: refresh failed', 'host_id' => '2']
		]
	]);

	$preview = syslog_rule_preview(report_filter_rule('FLOWVIEW'), 'report', 10);

	expect($preview['error'])->toBe('')
		->and($preview['count'])->toBe(2)
		->and($preview['rows'])->toBe([[
			'seq'     => '9',
			'logtime' => '2026-11-18 10:03:00',
			'host'    => 'edge-rtr2',
			'program' => 'flowview',
			'message' => 'FLOWVIEW: refresh failed'
		]])
		->and($preview['notice'])->toContain('most recent ' . SYSLOG_RULE_PREVIEW_HISTORY_ROWS . ' stored messages')
		->and($calls)->toHaveCount(2);

	foreach ($calls as $call) {
		expect($call['sql'])->toStartWith('SELECT')
			->and($call['sql'])->toContain('ORDER BY seq DESC LIMIT ' . SYSLOG_RULE_PREVIEW_HISTORY_ROWS)
			->and($call['params'])->toBe(['%FLOWVIEW%']);
	}

	expect($calls[1]['sql'])->toEndWith('ORDER BY logtime DESC LIMIT 10');
});

it('names the host and program of legacy report previews', function (string $type, array $record) {
	$calls = [];
	report_preview_capture($calls, [
		'count'  => '1',
		'sample' => [$record + ['seq' => '4', 'logtime' => '2026-11-18 10:00:00', 'message' => 'link down', 'host_id' => '2', 'program_id' => '5', 'preview_host' => 'edge-rtr2', 'preview_program' => 'ifmgr']]
	]);

	$preview = syslog_rule_preview(['type' => $type, 'message' => 'link'], 'report', 10);

	expect($preview['rows'][0]['host'])->toBe('edge-rtr2')
		->and($preview['rows'][0]['program'])->toBe('ifmgr')
		->and($calls[1]['sql'])->toContain('sh.host_id = preview.host_id')
		->and($calls[1]['sql'])->toContain('sp.program_id = preview.program_id');
})->with([
	'contains (neither name)' => ['messagec', []],
	'host (no program)'       => ['host', ['host' => 'edge-rtr2']],
	'program (no host)'       => ['program', ['program' => 'ifmgr']]
]);

it('reports report-preview failures without guessing at results', function (array $rule, array $overrides, string $error, int $count, int $queries) {
	$calls = [];
	report_preview_capture($calls, $overrides);

	$preview = syslog_rule_preview($rule, 'report', 10);

	expect($preview['error'])->toBe($error)
		->and($preview['count'])->toBe($count)
		->and($preview['rows'])->toBe([])
		->and($calls)->toHaveCount($queries);
})->with([
	'invalid filter'  => [['type' => 'filter', 'message' => 'not-json'], [], 'The filter is not valid JSON.', 0, 0],
	'unknown type'    => [['type' => 'bogus', 'message' => 'x'], [], 'The rule did not compile to a query.', 0, 0],
	'count failure'   => [['type' => 'messagec', 'message' => 'x'], ['count' => false], 'The preview query could not be evaluated.', 0, 1],
	'sample failure'  => [['type' => 'messagec', 'message' => 'x'], ['count' => '3', 'sample' => false], 'The preview sample could not be read.', 3, 2]
]);

it('escapes the report Email Body Text and records the run after its query succeeds', function () {
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/fixtures/threshold_notifications';
	$GLOBALS['forcer']              = true;

	test_override('read_config_option', static fn ($key) => $key === 'syslog_html' ? 'on' : '');
	test_override('syslog_db_fetch_assoc', static fn () => [[
		'id' => 8, 'name' => 'Daily', 'type' => 'messageb', 'message' => 'core', 'timepart' => 0, 'lastsent' => 0,
		'timespan' => 3600, 'email' => 'ops@example.com', 'body' => "<b>x</b>\nnext", 'notify' => 0
	]]);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [['host' => 'sw1', 'logtime' => '2026-01-01 00:00:00', 'message' => 'core down']]);

	$updates = [];
	test_override('syslog_db_execute_prepared', function ($sql, $params = []) use (&$updates) {
		$updates[] = $sql;

		return true;
	});

	$mail = [];
	test_override('mailer', function (...$args) use (&$mail) {
		$mail[] = implode('|', array_map('strval', array_filter($args, 'is_scalar')));

		return '';
	});

	expect(syslog_process_reports())->toBe(['total_reports' => 1, 'sent_reports' => 1])
		->and(implode("\n", $mail))->toContain('&lt;b&gt;x&lt;/b&gt;<br />')
		->and(implode("\n", $updates))->toContain('SET lastsent = ?');
});

it('skips a report with no email address instead of failing the poller run', function ($email) {
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/fixtures/threshold_notifications';
	$GLOBALS['forcer']              = true;

	test_override('read_config_option', static fn ($key) => $key === 'syslog_html' ? 'on' : '');
	test_override('syslog_db_fetch_assoc', static fn () => [[
		'id' => 10, 'name' => 'Unaddressed', 'type' => 'messageb', 'message' => 'core', 'timepart' => 0, 'lastsent' => 0,
		'timespan' => 3600, 'email' => $email, 'body' => '', 'notify' => 0
	]]);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [['host' => 'sw1', 'logtime' => '2026-01-01 00:00:00', 'message' => 'core down']]);

	$updates = [];
	test_override('syslog_db_execute_prepared', function ($sql, $params = []) use (&$updates) {
		$updates[] = $sql;

		return true;
	});

	$mail = 0;
	test_override('mailer', function (...$args) use (&$mail) {
		$mail++;

		return '';
	});

	$logged = [];
	test_override('cacti_log', function ($message) use (&$logged) {
		$logged[] = $message;
	});

	expect(syslog_process_reports())->toBe(['total_reports' => 1, 'sent_reports' => 0])
		->and($mail)->toBe(0)
		->and(implode("\n", $logged))->toContain("Report 'Unaddressed' has no email address")
		->and(implode("\n", $updates))->toContain('SET lastsent = ?');
})->with([
	'imported without an address' => [null],
	'saved with only spaces'      => ['  '],
	'saved with only a comma'     => [','],
	'saved with only separators'  => [" , ,\t"],
]);

it('sends a report to its notification list as well as its own addresses', function ($email, $list, $table, $expected, $enabled = 'on') {
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/fixtures/threshold_notifications';
	$GLOBALS['forcer']              = true;

	test_override('read_config_option', static fn ($key) => $key === 'syslog_html' ? 'on' : '');
	test_override('syslog_db_fetch_assoc', static fn () => [[
		'id' => 11, 'name' => 'Listed', 'type' => 'messageb', 'message' => 'core', 'timepart' => 0, 'lastsent' => 0,
		'timespan' => 3600, 'email' => $email, 'body' => '', 'notify' => 4
	]]);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [['host' => 'sw1', 'logtime' => '2026-01-01 00:00:00', 'message' => 'core down']]);
	test_override('syslog_db_execute_prepared', static fn () => true);
	test_override('db_table_exists', static fn ($name) => $table && $name === 'plugin_notification_lists');

	$lookups = [];
	// List 4 as thold stores it; thold before 1.8 has no enabled column, so a query naming it fails.
	test_override('db_fetch_row_prepared', function ($sql, $params) use ($list, $enabled, &$lookups) {
		$lookups[] = $params;

		return match (true) {
			$enabled === null && str_contains($sql, 'enabled') => false,
			$params === [4]                                     => ['id' => 4, 'emails' => $list] + ($enabled === null ? [] : ['enabled' => $enabled]),
			default                                             => [],
		};
	});

	$to = [];
	test_override('mailer', function (...$args) use (&$to) {
		$to[] = $args[1];

		return '';
	});

	expect(syslog_process_reports()['sent_reports'])->toBe($expected === null ? 0 : 1)
		->and($to)->toBe($expected === null ? [] : [$expected])
		->and($lookups)->toBe($table ? [[4]] : []);
})->with([
	'list only'                 => [null, 'noc@example.com, ', true, 'noc@example.com'],
	'addresses and a list'      => ['ops@example.com,', ' noc@example.com', true, 'ops@example.com, noc@example.com'],
	'an empty list'             => ['ops@example.com', '', true, 'ops@example.com'],
	'an empty list and no mail' => ['', '', true, null],
	'no list table'             => ['ops@example.com', 'noc@example.com', false, 'ops@example.com'],
	'a disabled list'           => ['ops@example.com', 'noc@example.com', true, 'ops@example.com', ''],
	'only a disabled list'      => [null, 'noc@example.com', true, null, ''],
	'only a thold 1.7 list'     => [null, 'noc@example.com', true, 'noc@example.com', null],
]);

it('retries a failed first report run on the next unforced poll', function () {
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/fixtures/threshold_notifications';
	$GLOBALS['forcer']              = false;

	$lastsent = 0;
	$timepart = max(0, time() - strtotime(date('Y-m-d 00:00')) - 10);

	test_override('read_config_option', static fn ($key) => $key === 'cron_interval' ? '300' : '');
	test_override('syslog_db_fetch_assoc', function () use (&$lastsent, &$timepart) {
		return [[
			'id' => 9, 'name' => 'Broken', 'type' => 'messageb', 'message' => 'core', 'timepart' => $timepart, 'lastsent' => $lastsent,
			'timespan' => 86400, 'email' => 'ops@example.com', 'body' => '', 'notify' => 0
		]];
	});

	$queries = 0;
	test_override('syslog_db_fetch_assoc_prepared', function () use (&$queries) {
		$queries++;

		return false;
	});
	test_override('syslog_db_execute_prepared', function ($sql, $params = []) use (&$lastsent) {
		if (str_contains($sql, 'SET lastsent')) {
			$lastsent = $params[0];
		}

		return true;
	});

	$logged = [];
	test_override('cacti_log', function ($message) use (&$logged) {
		$logged[] = $message;
	});

	syslog_process_reports();
	$first = $lastsent;

	// The next poll comes after the 300 second cron interval has passed the send time.
	$timepart = max(0, $timepart - 390);
	syslog_process_reports();

	expect($queries)->toBe(2)
		->and($first)->toBeLessThanOrEqual(time() - 86400)
		->and($lastsent)->toBe($first)
		->and(implode("\n", $logged))->toContain("Report 'Broken' query failed");
});

it('counts a report as sent only when the mailer accepts it', function (string $error, int $sent) {
	$GLOBALS['config']['base_path'] = dirname(__DIR__) . '/fixtures/threshold_notifications';
	$GLOBALS['forcer']              = true;

	test_override('read_config_option', static fn ($key) => $key === 'syslog_html' ? 'on' : '');
	test_override('syslog_db_fetch_assoc', static fn () => [[
		'id' => 12, 'name' => 'Refused', 'type' => 'messageb', 'message' => 'core', 'timepart' => 0, 'lastsent' => 0,
		'timespan' => 3600, 'email' => 'ops;noc', 'body' => '', 'notify' => 0
	]]);
	test_override('syslog_db_fetch_assoc_prepared', static fn () => [['host' => 'sw1', 'logtime' => '2026-01-01 00:00:00', 'message' => 'core down']]);

	$updates = [];
	test_override('syslog_db_execute_prepared', function ($sql) use (&$updates) {
		$updates[] = $sql;

		return true;
	});
	test_override('mailer', static fn (...$args) => $error);

	// The send time still moves on, so a bad address is not retried every poll; the mailer logs why it failed.
	expect(syslog_process_reports())->toBe(['total_reports' => 1, 'sent_reports' => $sent])
		->and(implode("\n", $updates))->toContain('SET lastsent = ?');
})->with([
	'accepted' => ['', 1],
	'refused'  => ['Invalid address:  (to): ops;noc', 0],
]);

it('reports a failure when any part of an alert or report mail is refused', function (array $results, bool $expected) {
	test_override('read_config_option', static fn () => '');
	test_override('mailer', function (...$args) use (&$results) {
		return array_shift($results);
	});

	expect(syslog_sendemail('sms@5551234, ops@example.com', ['cacti@example.com', 'Cacti'], 'Subject', 'Body', 'SMS'))->toBe($expected);
})->with([
	'both accepted'    => [['', ''], true],
	'SMS refused'      => [['SMS gateway refused', ''], false],
	'email refused'    => [['', 'Invalid address'], false],
]);
