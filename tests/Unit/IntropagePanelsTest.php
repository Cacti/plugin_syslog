<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Syslog Status cards registered as Intropage panels (includes/intropage.php).
 *
 * Intropage's registration API and save_panel_result() are declared by
 * intropage_panels_test_stubs() only once a test needs them, so the first
 * test still sees an installation without Intropage.
 */

syslog_load_plugin_source('includes/functions.php');
syslog_load_plugin_source('includes/intropage.php');

afterEach(function () {
	syslog_test_reset_globals();
});

function intropage_panels_test_stubs(): void {
	if (!function_exists('intropage_register_panel')) {
		function intropage_register_panel(array $panel) {
			$GLOBALS['__intropage']['registered'][] = $panel['panel_id'];

			return test_call_override('intropage_register_panel', [$panel], true);
		}

		function intropage_get_panel_registrations(string $plugin = ''): array {
			return test_call_override('intropage_get_panel_registrations', [$plugin], []);
		}

		function intropage_unregister_panel(string $panel_id): bool {
			$GLOBALS['__intropage']['unregistered'][] = $panel_id;

			return true;
		}

		function intropage_unregister_plugin_panels(string $plugin): int {
			$GLOBALS['__intropage']['plugin_removed'][] = $plugin;

			return 0;
		}

		function get_panel_lines_count(string $height, int $user_id): int {
			$lines = test_call_override('intropage_lines', [$user_id], 5);

			return $height === 'double' ? $lines * 2 : ($height === 'triple' ? $lines * 3 : $lines);
		}

				function save_panel_result(array $panel, int $user_id = 0): void {
			$GLOBALS['__intropage']['saved'][] = [$panel, $user_id];
		}
	}

	$GLOBALS['__intropage'] = ['registered' => [], 'unregistered' => [], 'plugin_removed' => [], 'saved' => []];

	// The Syslog User realm (plugin_realms id 42); is_realm_allowed() defaults to true.
	test_override('db_fetch_cell_prepared', fn ($sql, $params) => $params === ['syslog', 'syslog.php'] ? 42 : '');
}

/** Serve settings from $settings and record set_config_option() writes. */
function intropage_panels_test_settings(array &$settings): void {
	test_override('read_config_option', function ($name) use (&$settings) {
		return $settings[$name] ?? '';
	});

	test_override('set_config_option', function ($name, $value) use (&$settings) {
		$settings[$name] = $value;

		return true;
	});
}

/** The registrations Intropage would report after a full sync. */
function intropage_panels_test_rows(): array {
	return array_map(fn ($panel) => ['panel_id' => $panel['panel_id']], syslog_intropage_panels());
}

it('does nothing when Intropage is not installed', function () {
	$settings = [];
	intropage_panels_test_settings($settings);

	syslog_intropage_sync(true);

	expect(function_exists('intropage_register_panel'))->toBeFalse()
		->and($settings)->toBe([]);
});

it('budgets five rows when Intropage cannot report the panel lines', function () {
	expect(function_exists('get_panel_lines_count'))->toBeFalse()
		->and(syslog_intropage_lines(['height' => 'triple'], 3))->toBe(5);
});

it('defines one valid panel per Syslog Status card', function () {
	$panels = syslog_intropage_panels();
	$ids    = array_column($panels, 'panel_id');

	expect($ids)->toBe(array_map(fn ($key) => 'syslog_status_' . $key, array_keys(syslog_status_card_meta())))
		->and(array_unique($ids))->toHaveCount(12);

	foreach ($panels as $panel) {
		expect($panel['panel_id'])->toMatch('/^[a-z0-9_]{1,50}$/')
			->and(is_numeric($panel['panel_id']))->toBeFalse()
			->and(strlen($panel['name']))->toBeLessThanOrEqual(30)
			->and(strlen($panel['description']))->toBeLessThanOrEqual(200)
			->and(strlen($panel['class']))->toBeLessThanOrEqual(30)
			->and(strlen($panel['update_func']))->toBeLessThanOrEqual(30)
			->and(strlen($panel['width']))->toBeLessThanOrEqual(20)
			->and($panel['update_func'])->toBe('syslog_intropage_update')
			->and(function_exists($panel['update_func']))->toBeTrue()
			->and($panel['level'])->toBe(1)
			->and($panel['request_vars'])->toBe([])
			->and($panel['include_file'])->toBe('plugins/syslog/includes/intropage.php')
			->and($panel['height'])->toBe('normal');
	}

	expect(array_unique(array_column($panels, 'width')))->toBe(['quarter-panel'])
		->and($panels[6]['name'])->toBe('Recent partition maintenance')
		->and(is_file(dirname(__DIR__, 2) . '/includes/intropage.php'))->toBeTrue();
});

it('keeps translated names within the byte limit without splitting characters', function () {
	test_override('__', fn ($text) => str_repeat('é', 40));

	foreach (syslog_intropage_panels() as $panel) {
		expect(strlen($panel['name']))->toBeLessThanOrEqual(30)
			->and(mb_check_encoding($panel['name'], 'UTF-8'))->toBeTrue()
			->and(strlen($panel['description']))->toBeLessThanOrEqual(200);
	}

	expect(syslog_intropage_truncate('Short', 30))->toBe('Short');
});

it('registers every panel and stores the sync hash', function () {
	intropage_panels_test_stubs();
	$settings = [];
	intropage_panels_test_settings($settings);

	syslog_intropage_sync();

	expect($GLOBALS['__intropage']['registered'])->toBe(array_column(syslog_intropage_panels(), 'panel_id'))
		->and($settings['syslog_intropage_sync'])->toBe(hash('sha256', (string) json_encode(syslog_intropage_panels()) . plugin_syslog_version()['version']));
});

it('skips an unchanged sync unless forced or a registration is missing', function () {
	intropage_panels_test_stubs();
	$settings = [];
	intropage_panels_test_settings($settings);
	$rows = intropage_panels_test_rows();
	test_override('intropage_get_panel_registrations', function () use (&$rows) {
		return $rows;
	});

	syslog_intropage_sync();
	$GLOBALS['__intropage']['registered'] = [];

	syslog_intropage_sync();
	expect($GLOBALS['__intropage']['registered'])->toBe([]);

	syslog_intropage_sync(true);
	expect($GLOBALS['__intropage']['registered'])->toHaveCount(12);

	$GLOBALS['__intropage']['registered'] = [];
	array_pop($rows);
	syslog_intropage_sync();
	expect($GLOBALS['__intropage']['registered'])->toHaveCount(12);

	$GLOBALS['__intropage']['registered'] = [];
	$rows = intropage_panels_test_rows();
	$settings['syslog_intropage_sync'] = 'stale';
	syslog_intropage_sync();
	expect($GLOBALS['__intropage']['registered'])->toHaveCount(12);
});

it('logs a rejected panel and retries on the next sync', function () {
	intropage_panels_test_stubs();
	$settings = [];
	$logged   = [];
	intropage_panels_test_settings($settings);
	test_override('intropage_register_panel', fn ($panel) => $panel['panel_id'] === 'syslog_status_rules' ? ['Too long.'] : true);
	test_override('cacti_log', function ($message, $output, $environ) use (&$logged) {
		$logged[] = [$message, $environ];
	});

	syslog_intropage_sync();

	expect($settings)->not->toHaveKey('syslog_intropage_sync')
		->and($logged)->toBe([['WARNING: Unable to register Intropage panel syslog_status_rules: Too long.', 'SYSLOG']]);

	$logged = [];
	test_override('intropage_register_panel', fn ($panel) => false);
	syslog_intropage_sync();

	expect($logged)->toHaveCount(12)
		->and($logged[0][0])->toEndWith('unknown error');
});

it('unregisters panels that are no longer defined', function () {
	intropage_panels_test_stubs();
	$settings = [];
	intropage_panels_test_settings($settings);
	test_override('intropage_get_panel_registrations', fn () => array_merge(intropage_panels_test_rows(), [['panel_id' => 'syslog_status_retired'], ['panel_id' => '']]));

	syslog_intropage_sync();

	expect($GLOBALS['__intropage']['unregistered'])->toBe(['syslog_status_retired']);
});

it('removes its panels and the sync hash on uninstall', function () {
	intropage_panels_test_stubs();

	syslog_intropage_unregister();

	$delete = array_values(array_filter($GLOBALS['__test_db_calls'], fn ($call) => $call['fn'] === 'db_execute_prepared'));

	expect($GLOBALS['__intropage']['plugin_removed'])->toBe(['syslog'])
		->and($delete)->toHaveCount(1)
		->and($delete[0]['sql'])->toContain('DELETE FROM settings')
		->and($delete[0]['params'])->toBe(['syslog_intropage_sync']);
});

it('maps card severities to Intropage alarms', function ($severity, $alarm) {
	expect(syslog_intropage_alarm($severity))->toBe($alarm);
})->with([
	['down', 'red'], ['crit', 'red'], ['critical', 'red'], ['error', 'red'],
	['warn', 'yellow'], ['warning', 'yellow'], ['recovering', 'yellow'],
	['up', 'green'], ['OK', 'green'],
	['none', 'grey'], ['', 'grey'], ['unknown', 'grey'],
]);

it('links the scoped panel stylesheet with the plugin version', function () {
	$GLOBALS['config']['url_path'] = '/monitor/';

	expect(syslog_intropage_css_link())->toBe("<link rel='stylesheet' href='/monitor/plugins/syslog/css/intropage.css?v=" . plugin_syslog_version()['version'] . "'>")
		->and(plugin_syslog_version()['version'])->not->toBe('')
		->and(is_file(dirname(__DIR__, 2) . '/css/intropage.css'))->toBeTrue();
});

it('keeps every rule of the linked stylesheet scoped to the panel wrapper', function () {
	$css = preg_replace('#/\*.*?\*/#s', '', plugin_test_read_source('css/intropage.css'));

	preg_match_all('/([^{}]+)\{/', $css, $blocks);

	expect($blocks[1])->not->toBeEmpty();

	foreach ($blocks[1] as $selectors) {
		foreach (explode(',', $selectors) as $selector) {
			expect(trim($selector))->toStartWith('.syslogIntropagePanel');
		}
	}
});

it('replaces a card body that does not fit the panel data column', function () {
	$wrapper = strlen(syslog_intropage_wrap(''));
	$small   = syslog_intropage_result('<table></table>', 'up');
	$fits    = syslog_intropage_result(str_repeat('x', SYSLOG_INTROPAGE_MAX_HTML - $wrapper), 'up');
	$large   = syslog_intropage_result(str_repeat('x', SYSLOG_INTROPAGE_MAX_HTML - $wrapper + 1), 'down');

	expect($small)->toBe(['data' => syslog_intropage_css_link() . '<div class="syslogIntropagePanel"><table></table></div>', 'alarm' => 'green'])
		->and(strlen($fits['data']))->toBe(SYSLOG_INTROPAGE_MAX_HTML)
		->and($large['alarm'])->toBe('red')
		->and($large['data'])->toContain('This card is too large to show here.')
		->and($large['data'])->toContain('/cacti/plugins/syslog/syslog.php?tab=status')
		->and(substr_count($large['data'], '<link'))->toBe(1)
		->and(strlen($large['data']))->toBeLessThan(1000);
});

it('maps only registered panel ids to card keys', function () {
	expect(syslog_intropage_card_key('syslog_status_collector_health'))->toBe('collector_health')
		->and(syslog_intropage_card_key('syslog_status_unknown'))->toBe('')
		->and(syslog_intropage_card_key('plugin_syslog'))->toBe('');
});

it('shows a grey notice for unknown, disconnected and unused cards', function () {
	$GLOBALS['config']['poller_id'] = 2;

	$unknown = syslog_intropage_render('', true);
	$offline = syslog_intropage_render('storage', false);
	$unused  = syslog_intropage_render('remote_collectors', true);

	expect($unknown['alarm'])->toBe('grey')
		->and($unknown['data'])->toContain('no longer exists')
		->and($offline['alarm'])->toBe('grey')
		->and($offline['data'])->toContain('The Syslog database is unavailable.')
		->and($unused['alarm'])->toBe('grey')
		->and($unused['data'])->toContain('This card is not in use on this installation.');

	foreach ([$unknown, $offline, $unused] as $result) {
		expect(substr_count($result['data'], '<link'))->toBe(1)
			->and($result['data'])->toStartWith(syslog_intropage_css_link() . '<div class="syslogIntropagePanel">');
	}
});

it('budgets rows from the user\'s Intropage line count and panel height', function () {
	intropage_panels_test_stubs();
	$users = [];
	test_override('intropage_lines', function ($user_id) use (&$users) {
		$users[] = $user_id;

		return 4;
	});

	expect(syslog_intropage_lines(['height' => 'normal'], 7))->toBe(4)
		->and(syslog_intropage_lines([], 7))->toBe(4)
		->and(syslog_intropage_lines(['height' => 'double'], 7))->toBe(8)
		->and(syslog_intropage_lines(['height' => 'triple'], 7))->toBe(12)
		->and($users)->toBe([7, 7, 7, 7]);
});

it('cuts notes first, keeps one data row and counts every hidden row', function () {
	$table = '<table class="syslogStatusTable"><thead><tr><th>H</th></tr></thead><tbody><tr><td>1</td></tr><tr><td>2</td></tr><tr><td>3</td></tr></tbody></table>';
	$kv    = '<table class="syslogStatusTable syslogStatusKv"><tbody><tr><td>a</td></tr><tr><td>b</td></tr></tbody></table>';
	$html  = $table . '<p class="syslogStatusNote">n</p>' . $kv;

	expect(syslog_status_limit_rows($html, 7))->toBe($html)
		->and(syslog_status_limit_rows($html, 100))->toBe($html);

	$six = syslog_status_limit_rows($html, 6);
	$one = syslog_status_limit_rows($html, 1);

	expect($six)->toStartWith($table . '<table class="syslogStatusTable syslogStatusKv"><tbody><tr><td>a</td></tr></tbody></table><p class="syslogStatusMore">')
		->and($six)->not->toContain('syslogStatusNote')
		->and($six)->toContain('+2 more')
		->and($one)->toStartWith('<table class="syslogStatusTable"><thead><tr><th>H</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table><p class="syslogStatusMore">')
		->and($one)->toContain('/cacti/plugins/syslog/syslog.php?tab=status')
		->and($one)->toContain('+5 more')
		->and(substr_count($one, '<table'))->toBe(1);
});

it('fits a long table card into a normal panel with a +N more link', function () {
	intropage_panels_test_stubs();
	syslog_intropage_connect(fn () => true);
	$GLOBALS['syslogdb_default'] = 'syslog';
	test_override('db_table_exists', fn () => true);
	test_override('db_fetch_cell', fn () => 7);
	test_override('db_fetch_assoc', fn () => array_map(fn ($i) => ['name' => 'stats_syslog_child_' . $i, 'value' => json_encode(['child' => $i, 'moved' => $i, 'resolved' => $i, 'runtime' => 1])], range(1, 7)));

	$dashboard = syslog_status_card_body('worker_processes');

	syslog_intropage_update(['id' => 9, 'panel_id' => 'syslog_status_worker_processes', 'height' => 'normal'], 2);

	$data = $GLOBALS['__intropage']['saved'][0][0]['data'];

	expect(substr_count($dashboard, '<tr'))->toBe(8)
		->and($dashboard)->not->toContain('more')
		->and(substr_count($data, '<tr'))->toBe(4)
		->and(substr_count($data, '<p'))->toBe(1)
		->and($data)->toContain('+4 more')
		->and($data)->toContain('syslogStatusMore');
});

it('saves the card body without the Status card chrome for the requested user', function () {
	intropage_panels_test_stubs();
	syslog_intropage_connect(fn () => true);
	$GLOBALS['syslogdb_default'] = 'syslog';

	syslog_intropage_update(['id' => 7, 'panel_id' => 'syslog_status_workers'], 2);
	syslog_intropage_update(['id' => 8, 'panel_id' => 'syslog_status_missing'], 3);

	[$panel, $user_id] = $GLOBALS['__intropage']['saved'][0];

	expect($user_id)->toBe(2)
		->and($panel['id'])->toBe(7)
		->and($panel['alarm'])->toBe('grey')
		->and($panel['data'])->toContain('Worker processes running')
		->and($panel['data'])->not->toContain('ccCardHeader')
		->and($panel['data'])->not->toContain('ccTool')
		->and(substr_count($panel['data'], '<link'))->toBe(1)
		->and($GLOBALS['__intropage']['saved'][1][1])->toBe(3)
		->and($GLOBALS['__intropage']['saved'][1][0]['data'])->toContain('no longer exists');
});

it('keeps every panel unavailable after the Syslog schema repair fails', function () {
	intropage_panels_test_stubs();
	$calls = 0;

	// syslog_connect() leaves the handle populated when the repair fails.
	$GLOBALS['syslog_cnn'] = (object) [];

	expect(syslog_intropage_connect(function () use (&$calls) {
		$calls++;

		return false;
	}))->toBeFalse();

	syslog_intropage_update(['id' => 1, 'panel_id' => 'syslog_status_workers'], 2);
	syslog_intropage_update(['id' => 2, 'panel_id' => 'syslog_status_storage'], 2);

	expect($calls)->toBe(1)
		->and(array_column(array_column($GLOBALS['__intropage']['saved'], 0), 'alarm'))->toBe(['grey', 'grey']);

	foreach ($GLOBALS['__intropage']['saved'] as [$panel]) {
		expect($panel['data'])->toContain('The Syslog database is unavailable.')
			->and($panel['data'])->not->toContain('syslogStatusTable');
	}

	unset($GLOBALS['syslog_cnn']);
	syslog_intropage_connect(fn () => true);
});

it('shows a grey permission notice to users without the Syslog User realm', function () {
	intropage_panels_test_stubs();
	syslog_intropage_connect(fn () => true);
	$checks = [];
	test_override('is_realm_allowed', function ($realm, $check_user) use (&$checks) {
		$checks[] = [$realm, $check_user];

		return $check_user === 2;
	});

	syslog_intropage_update(['id' => 1, 'panel_id' => 'syslog_status_workers'], 3);
	syslog_intropage_update(['id' => 2, 'panel_id' => 'syslog_status_workers'], 0);
	syslog_intropage_update(['id' => 3, 'panel_id' => 'syslog_status_workers'], 2);

	$saved = $GLOBALS['__intropage']['saved'];

	expect($checks)->toBe([[142, 3], [142, 2]])
		->and(array_column($saved, 1))->toBe([3, 0, 2]);

	foreach ([0, 1] as $denied) {
		expect($saved[$denied][0]['alarm'])->toBe('grey')
			->and($saved[$denied][0]['data'])->toContain('You do not have permission to view Syslog.')
			->and($saved[$denied][0]['data'])->not->toContain('syslogStatusTable');
	}

	expect($saved[2][0]['data'])->toContain('Worker processes running');
});

it('denies every user when the Syslog User realm is not registered', function () {
	test_override('db_fetch_cell_prepared', fn () => false);

	expect(syslog_intropage_realm_allowed('syslog.php', 2))->toBeFalse();
});

/** A stateful fake of Intropage's panel data, placement and render cache tables. */
function intropage_panels_fake_db(array &$db): void {
	test_override('db_table_exists', function ($table) use (&$db) {
		return in_array($table, $db['tables'], true);
	});

	test_override('db_fetch_assoc_prepared', function ($sql, $params) use (&$db) {
		if (in_array($params[0], $db['fail_select'], true)) {
			return false;
		}

		if (str_contains($sql, 'DISTINCT user_id')) {
			$users = array_unique(array_column(array_filter($db['dash'], fn ($p) => $p['panel_id'] === $params[0] && $p['user_id'] > 0), 'user_id'));

			return array_map(fn ($user) => ['user_id' => $user], array_values($users));
		}

		$rows = [];

		foreach ($db['data'] as $id => $row) {
			if ($row['panel_id'] === $params[0] && (str_contains($sql, 'user_id = ?') ? $row['user_id'] === 0 : $row['user_id'] > 0)) {
				$rows[] = ['id' => $id] + $row;
			}
		}

		return $rows;
	});

	test_override('db_fetch_insert_id', function () use (&$db) {
		return $db['last'];
	});

	test_override('db_execute_prepared', function ($sql, $params) use (&$db) {
		if (str_starts_with($sql, 'INSERT INTO plugin_intropage_panel_data')) {
			if (in_array($params[1], $db['fail_insert'], true)) {
				return false;
			}

			$db['last'] = $db['next']++;
			$db['data'][$db['last']] = ['panel_id' => $params[0], 'user_id' => $params[1], 'priority' => $params[2], 'refresh_interval' => $params[3], 'trend_interval' => $params[4], 'height' => $params[5]];
		} elseif (str_starts_with($sql, 'UPDATE IGNORE plugin_intropage_panel_dashboard')) {
			foreach ($db['dash'] as $i => $p) {
				if ($p['panel_id'] === $params[1] && $p['user_id'] === $params[2]) {
					$taken = array_filter($db['dash'], fn ($q) => $q['panel_id'] === $params[0] && $q['user_id'] === $p['user_id'] && $q['dashboard_id'] === $p['dashboard_id']);

					if (!$taken) {
						$db['dash'][$i]['panel_id'] = $params[0];
					}
				}
			}
		} elseif (str_starts_with($sql, 'DELETE FROM plugin_intropage_panel_dashboard')) {
			$db['dash'] = array_values(array_filter($db['dash'], fn ($p) => $p['panel_id'] !== $params[0]));
		} elseif (str_starts_with($sql, 'DELETE FROM plugin_intropage_panel_render_cache')) {
			$db['cache'] = array_values(array_diff($db['cache'], [$params[0]]));
		} elseif (str_starts_with($sql, 'DELETE FROM plugin_intropage_panel_data')) {
			unset($db['data'][$params[0]]);
		}

		return true;
	});
}

/** Shared system rows for latest_run (id 31) and its users' placements. */
function intropage_panels_fake_install(): array {
	return [
		'tables'      => ['plugin_intropage_panel_data', 'plugin_intropage_panel_dashboard', 'plugin_intropage_panel_render_cache'],
		'fail_select' => [],
		'fail_insert' => [],
		'next'        => 100,
		'last'        => 0,
		'data'        => [
			31 => ['panel_id' => 'syslog_status_latest_run', 'user_id' => 0, 'priority' => 7, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'double'],
			50 => ['panel_id' => 'syslog_status_latest_run', 'user_id' => 4, 'priority' => 7, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal'],
		],
		'dash'        => [
			['panel_id' => 31, 'user_id' => 2, 'dashboard_id' => 1, 'priority' => 3, 'height' => 'triple'],
			['panel_id' => 31, 'user_id' => 3, 'dashboard_id' => 1, 'priority' => 5, 'height' => null],
			['panel_id' => 31, 'user_id' => 3, 'dashboard_id' => 2, 'priority' => 1, 'height' => 'double'],
			['panel_id' => 31, 'user_id' => 4, 'dashboard_id' => 1, 'priority' => 9, 'height' => null],
			['panel_id' => 50, 'user_id' => 4, 'dashboard_id' => 1, 'priority' => 2, 'height' => 'normal'],
		],
		'cache'       => [31, 50],
	];
}

it('moves users\' placements of a former system panel to their own rows and drops the shared row', function () {
	intropage_panels_test_stubs();
	$settings = [];
	intropage_panels_test_settings($settings);
	$db         = intropage_panels_fake_install();
	$registered = [];
	$rows       = array_map(fn ($row) => $row + ['level' => 1, 'enabled' => 1], intropage_panels_test_rows());
	$rows[0]    = ['level' => 0, 'enabled' => 1] + $rows[0];
	$rows[1]    = ['level' => 0, 'enabled' => 0] + $rows[1];
	intropage_panels_fake_db($db);
	test_override('intropage_get_panel_registrations', function () use (&$rows) {
		return $rows;
	});
	test_override('intropage_register_panel', function ($panel) use (&$registered) {
		$registered[$panel['panel_id']] = $panel;

		return true;
	});

	syslog_intropage_sync(true);

	$expected = [
		['panel_id' => 100, 'user_id' => 2, 'dashboard_id' => 1, 'priority' => 3, 'height' => 'triple'],
		['panel_id' => 101, 'user_id' => 3, 'dashboard_id' => 1, 'priority' => 5, 'height' => null],
		['panel_id' => 101, 'user_id' => 3, 'dashboard_id' => 2, 'priority' => 1, 'height' => 'double'],
		['panel_id' => 50, 'user_id' => 4, 'dashboard_id' => 1, 'priority' => 2, 'height' => 'normal'],
	];

	expect($registered['syslog_status_latest_run']['level'])->toBe(1)
		->and($registered['syslog_status_latest_run']['enabled'])->toBeTrue()
		->and($registered['syslog_status_replication']['enabled'])->toBeFalse()
		->and($registered['syslog_status_storage']['enabled'])->toBeTrue()
		->and($db['dash'])->toBe($expected)
		->and(array_keys($db['data']))->toBe([50, 100, 101])
		->and($db['data'][100])->toBe(['panel_id' => 'syslog_status_latest_run', 'user_id' => 2, 'priority' => 7, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'double'])
		->and($db['data'][101]['user_id'])->toBe(3)
		->and($db['cache'])->toBe([50])
		->and($settings)->toHaveKey('syslog_intropage_sync');

	$GLOBALS['__test_db_calls'] = [];
	$rows = array_map(fn ($row) => $row + ['level' => 1, 'enabled' => 1], intropage_panels_test_rows());

	syslog_intropage_sync(true);

	expect($db['dash'])->toBe($expected)
		->and(array_keys($db['data']))->toBe([50, 100, 101])
		->and(array_column($GLOBALS['__test_db_calls'], 'fn'))->not->toContain('db_execute_prepared');
});

it('keeps the shared row and the hash unsaved until every placement has moved', function () {
	intropage_panels_test_stubs();
	$settings = [];
	$logged   = [];
	$db       = intropage_panels_fake_install();
	$db['fail_insert'] = [3];
	$db['fail_select'] = ['syslog_status_phases'];
	intropage_panels_test_settings($settings);
	intropage_panels_fake_db($db);
	test_override('intropage_get_panel_registrations', fn () => array_map(fn ($row) => $row + ['level' => 1, 'enabled' => 1], intropage_panels_test_rows()));
	test_override('cacti_log', function ($message) use (&$logged) {
		$logged[] = $message;
	});

	syslog_intropage_sync();

	expect($settings)->not->toHaveKey('syslog_intropage_sync')
		->and($logged)->toBe([
			'WARNING: Unable to move the shared Intropage data of panel syslog_status_latest_run to its users',
			'WARNING: Unable to move the shared Intropage data of panel syslog_status_phases to its users',
		])
		->and($db['data'])->toHaveKey(31)
		->and(array_column(array_filter($db['dash'], fn ($p) => $p['panel_id'] === 31), 'user_id'))->toBe([3, 3, 4]);

	$logged            = [];
	$db['fail_insert'] = [];
	$db['fail_select'] = [];

	syslog_intropage_sync();

	expect($logged)->toBe([])
		->and($db['data'])->not->toHaveKey(31)
		->and(array_column($db['dash'], 'panel_id'))->toBe([100, 101, 101, 50])
		->and($settings)->toHaveKey('syslog_intropage_sync');
});

it('skips the migration on an Intropage without the panel data table', function () {
	$db = intropage_panels_fake_install();
	$db['tables'] = [];
	intropage_panels_fake_db($db);

	expect(syslog_intropage_migrate_system_rows('syslog_status_latest_run'))->toBeTrue()
		->and($db['data'])->toHaveKey(31);
});

it('migrates without placements or a render cache table on older Intropage versions', function () {
	$db = intropage_panels_fake_install();
	$db['tables'] = ['plugin_intropage_panel_data'];
	intropage_panels_fake_db($db);

	expect(syslog_intropage_migrate_system_rows('syslog_status_latest_run'))->toBeTrue()
		->and(array_keys($db['data']))->toBe([50])
		->and($db['cache'])->toBe([31, 50]);
});

it('reports a failed lookup of users\' own rows', function () {
	$db = intropage_panels_fake_install();
	intropage_panels_fake_db($db);
	test_override('db_fetch_assoc_prepared', fn ($sql) => str_contains($sql, 'user_id > ?') && !str_contains($sql, 'DISTINCT') ? false : [['id' => 31, 'priority' => 7, 'refresh_interval' => 300, 'trend_interval' => 0, 'height' => 'normal']]);

	expect(syslog_intropage_migrate_system_rows('syslog_status_latest_run'))->toBeFalse();
});
