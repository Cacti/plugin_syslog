<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

beforeEach(function () {
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['syslogdb_default'] = 'syslogdb';
	$GLOBALS['config']['poller_id'] = 1;
	$_SESSION['sess_user_id'] = 42;
});

afterEach(function () {
	syslog_test_reset_globals();
});

it('returns an empty list when a rule lookup fails', function ($page, $kind) {
	$GLOBALS['request'] = ['page' => 1, 'enabled' => '-1'];
	$lookup = syslog_test_extract_function("syslog_$page.php", "syslog_get_{$kind}_records");
	$where = '';
	$params = [];
	test_override('syslog_db_fetch_assoc_prepared', static fn() => false);
	expect($lookup($where, $params, 25))->toBe([]);
	test_override('syslog_db_fetch_assoc_prepared', static fn() => [['id' => 7]]);
	expect($lookup($where, $params, 25))->toBe([['id' => 7]]);
})->with([['alerts', 'alert'], ['reports', 'report'], ['removal', 'removal']]);

it('drops a grouped sort when the viewer switches back to individual messages', function () {
	$sort = syslog_test_extract_function('syslog.php', 'syslog_validate_view_sort');
	$GLOBALS['request'] = ['grouping' => '1', 'sort_column' => 'occurrence_count', 'sort_direction' => 'DESC'];
	expect($sort('syslog'))->toBeTrue()
		->and(get_request_var('sort_column'))->toBe('occurrence_count');

	set_request_var('grouping', '0');
	expect($sort('syslog'))->toBeFalse()
		->and(get_request_var('sort_column'))->toBe('logtime');
});

it('saves valid submitted defaults without applying a time shift or reading hidden alerts grouping', function () {
	$save = syslog_test_extract_function('syslog.php', 'save_settings');
	$GLOBALS['current_tab'] = 'syslog';
	$GLOBALS['graph_timeshifts'] = [3 => 3600];
	$GLOBALS['graph_timespans'] = [7 => 'Last day'];
	$GLOBALS['request'] = ['rows' => -9, 'grouping' => 7, 'removal' => 8, 'predefined_timeshift' => 3, 'predefined_timespan' => 7];
	$saved = [];
	test_override('set_user_setting', static function ($name, $value) use (&$saved) {
		$saved[$name] = $value;
	});

	try {
		$save();
		expect($saved['syslog_rows'])->toBe('-1')
			->and($saved['default_timeshift'])->toBe('3')
			->and($saved['default_timespan'])->toBe('7')
			->and($saved)->not->toHaveKeys(['syslog_grouping', 'syslog_removal', 'syslog_trimval']);

		$GLOBALS['request'] = ['grouping' => 1, 'trimval' => 30];
		$save();
		expect($saved['syslog_grouping'])->toBe('1')->and($saved['syslog_trimval'])->toBe('30');

		$GLOBALS['current_tab'] = 'alerts';
		$GLOBALS['request'] = ['grouping' => 0, 'trimval' => 43];
		$save();
		expect($saved['syslog_grouping'])->toBe('1')->and($saved['syslog_trimval'])->toBe('30');
	} finally {
		unset($GLOBALS['current_tab'], $GLOBALS['graph_timeshifts'], $GLOBALS['graph_timespans']);
	}
});

it('uses all recommendation rows and keeps filter values in a single URL parameter', function () {
	$page = syslog_test_extract_function('syslog_recommendations.php', 'syslog_recommendation_page');
	$GLOBALS['request'] = ['page' => 7];
	expect($page(-2, 18))->toBe([1, 18])
		->and($page(-2, 0))->toBe([1, 1])
		->and($page(20, 200))->toBe([7, 20]);

	foreach (['alerts', 'reports', 'removal', 'saved_searches', 'dashboards'] as $view) {
		expect(plugin_test_read_source("syslog_$view.php"))->toContain("?filter=' . urlencode((string) get_request_var('filter'))");
	}
});

it('uses graph dates only when both timestamps are valid', function ($input, $expected) {
	$dates = syslog_test_extract_function('includes/navigation.php', 'syslog_graph_dates');
	$GLOBALS['request'] = $input;
	expect($dates(['current_value_date1' => 'start', 'current_value_date2' => 'end']))->toBe($expected);
})->with([
	[['graph_end' => '300'], ['start', 'end']],
	[['graph_start' => 'abc', 'graph_end' => '300'], ['start', 'end']],
	[['graph_start' => '0', 'graph_end' => '300'], [date('Y-m-d H:i:s', 0), date('Y-m-d H:i:s', 300)]]
]);
