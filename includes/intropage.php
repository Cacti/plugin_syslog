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

/*
 * Intropage integration: every Syslog Status tab card is registered as an
 * Intropage panel. The registration API lives in the Intropage plugin, so
 * every call into it is guarded and the Syslog plugin works without it.
 * Registrations are stored in Cacti's main database (db_*), never in the
 * Syslog database (syslog_db_*).
 */

require_once(dirname(__DIR__) . '/lib/syslog_status.php');

if (!defined('SYSLOG_INTROPAGE_MAX_HTML')) {
	// plugin_intropage_panel_data.data is a MySQL TEXT column.
	define('SYSLOG_INTROPAGE_MAX_HTML', 60000);
}

/**
 * The Intropage panel definitions, one per Syslog Status card, in the
 * Status tab's default order.
 *
 * @return array<int, array<string, mixed>> The panel definitions.
 */
function syslog_intropage_panels(): array {
	$descriptions = [
		'latest_run'         => __('Records processed and runtimes of the latest Syslog processing run.', 'syslog'),
		'replication'        => __('Distributed Syslog synchronization state and recovery queue.', 'syslog'),
		'remote_collectors'  => __('Last batch received from each Remote Data Collector.', 'syslog'),
		'storage'            => __('Syslog incoming queue, table size and retention settings.', 'syslog'),
		'partition_health'   => __('Date coverage and dMaxValue partition use of the Syslog tables.', 'syslog'),
		'maintenance'        => __('Latest Syslog partition maintenance attempt and recovery progress.', 'syslog'),
		'maintenance_recent' => __('Recent Syslog partition maintenance runs and their outcomes.', 'syslog'),
		'collector_health'   => __('Syslog processing, backlog, synchronization and partition health.', 'syslog'),
		'workers'            => __('Running and configured Syslog worker processes.', 'syslog'),
		'worker_processes'   => __('Records and hosts handled by each Syslog worker process.', 'syslog'),
		'phases'             => __('Start time, duration and records of each Syslog processing phase.', 'syslog'),
		'rules'              => __('Alert and removal rules processed and fired by Syslog.', 'syslog'),
	];

	// Intropage panel names are limited to 30 bytes.
	$names = [
		'maintenance_recent' => __('Recent partition maintenance', 'syslog'),
	];

	$panels = [];

	foreach (syslog_status_card_meta() as $key => $card) {
		$panels[] = [
			'panel_id'     => 'syslog_status_' . $key,
			'plugin'       => 'syslog',
			'name'         => syslog_intropage_truncate($names[$key] ?? $card['title'], 30),
			'description'  => syslog_intropage_truncate($descriptions[$key] ?? $card['title'], 200),
			'class'        => 'syslog',
			'level'        => defined('PANEL_USER') ? PANEL_USER : 1,
			'width'        => 'quarter-panel',
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'alarm'        => 'grey',
			'update_func'  => 'syslog_intropage_update',
			'details_func' => '',
			'trends_func'  => '',
			'include_file' => 'plugins/syslog/includes/intropage.php',
			'enabled'      => true,
			'request_vars' => [],
		];
	}

	return $panels;
}

/**
 * Cut a (translated) string to at most $bytes bytes without splitting a
 * multibyte character.
 *
 * @param string $text  The text.
 * @param int    $bytes The byte limit.
 *
 * @return string The text, shortened when needed.
 */
function syslog_intropage_truncate(string $text, int $bytes): string {
	if (strlen($text) <= $bytes) {
		return $text;
	}

	return rtrim(mb_strcut($text, 0, $bytes, 'UTF-8'));
}

/**
 * Register the Syslog Status panels with Intropage when they changed.
 *
 * Cheap when nothing changed: a stored hash of the definitions and plugin
 * version short-circuits the work, so this is safe to call every poller run.
 *
 * @param bool $force Register even when the stored hash matches.
 *
 * @return void
 */
function syslog_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel') || !function_exists('intropage_get_panel_registrations')) {
		return;
	}

	$panels  = syslog_intropage_panels();
	$version = function_exists('plugin_syslog_version') ? (string) (plugin_syslog_version()['version'] ?? '') : '';
	$hash    = hash('sha256', (string) json_encode($panels) . $version);
	$current = intropage_get_panel_registrations('syslog');

	if (!$force && read_config_option('syslog_intropage_sync', true) === $hash && cacti_sizeof($current) === cacti_sizeof($panels)) {
		return;
	}

	$ok       = true;
	$defined  = [];
	$existing = array_column($current, null, 'panel_id');

	foreach ($panels as $panel) {
		$panel_id  = $panel['panel_id'];
		$defined[] = $panel_id;
		$previous  = $existing[$panel_id] ?? null;

		// Keep a panel an administrator disabled in Intropage disabled.
		if (is_array($previous) && isset($previous['enabled'])) {
			$panel['enabled'] = !empty($previous['enabled']);
		}

		$result = intropage_register_panel($panel);

		if ($result !== true) {
			$ok = false;

			cacti_log('WARNING: Unable to register Intropage panel ' . $panel_id . ': ' . (is_array($result) ? implode(' ', $result) : 'unknown error'), false, 'SYSLOG');
		} elseif (!syslog_intropage_migrate_system_rows($panel_id)) {
			// Leave the hash unsaved so the next poller run retries.
			$ok = false;

			cacti_log('WARNING: Unable to move the shared Intropage data of panel ' . $panel_id . ' to its users', false, 'SYSLOG');
		}
	}

	foreach ($current as $row) {
		$panel_id = (string) ($row['panel_id'] ?? '');

		if ($panel_id !== '' && !in_array($panel_id, $defined, true) && function_exists('intropage_unregister_panel')) {
			intropage_unregister_panel($panel_id);
		}
	}

	if ($ok) {
		set_config_option('syslog_intropage_sync', $hash);
	}
}

/**
 * Move a former system panel to per-user results. Its shared user 0 data row
 * would go on serving every viewer the rendering made without a realm check,
 * but users' dashboards place the panel by that row's id. Each user placing
 * it gets a data row of their own (an existing one is reused), due at once so
 * the poller fills it through the realm-checked update; their placements move
 * to it keeping their position and height, and the shared row and its render
 * cache entries go. Intropage's registration apply only adds the new owner's
 * row. This runs on every sync, not only on the level change, so a failed
 * migration is retried and a completed one is a no-op.
 *
 * @param string $panel_id The Intropage panel id.
 *
 * @return bool True when no shared data row remains.
 */
function syslog_intropage_migrate_system_rows(string $panel_id): bool {
	if (!db_table_exists('plugin_intropage_panel_data')) {
		return true;
	}

	$shared = db_fetch_assoc_prepared('SELECT id, priority, refresh_interval, trend_interval, height
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id = ?',
		[$panel_id, 0]);

	if (!is_array($shared)) {
		return false;
	}

	if (!cacti_sizeof($shared)) {
		return true;
	}

	$own = db_fetch_assoc_prepared('SELECT id, user_id
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id > ?',
		[$panel_id, 0]);

	if (!is_array($own)) {
		return false;
	}

	$own        = array_column($own, 'id', 'user_id');
	$placements = db_table_exists('plugin_intropage_panel_dashboard');
	$cache      = db_table_exists('plugin_intropage_panel_render_cache');
	$ok         = true;

	foreach ($shared as $row) {
		$moved = true;
		$users = $placements ? db_fetch_assoc_prepared('SELECT DISTINCT user_id
			FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?
			AND user_id > ?',
			[(int) $row['id'], 0]) : [];

		foreach (is_array($users) ? $users : [] as $user) {
			$user_id = (int) $user['user_id'];

			if (!isset($own[$user_id])) {
				$inserted = db_execute_prepared("INSERT INTO plugin_intropage_panel_data
					(panel_id, user_id, data, priority, alarm, refresh_interval, trend_interval, height, last_update)
					VALUES (?, ?, '', ?, 'grey', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))",
					[$panel_id, $user_id, $row['priority'], $row['refresh_interval'], $row['trend_interval'], $row['height'], (int) $row['refresh_interval'] + 1]);

				$id = $inserted ? (int) db_fetch_insert_id() : 0;

				if ($id <= 0) {
					$moved = false;

					continue;
				}

				$own[$user_id] = $id;
			}

			// IGNORE: the user may already place their own row on that dashboard.
			$moved = db_execute_prepared('UPDATE IGNORE plugin_intropage_panel_dashboard
				SET panel_id = ?
				WHERE panel_id = ?
				AND user_id = ?',
				[(int) $own[$user_id], (int) $row['id'], $user_id]) && $moved;
		}

		// Keep the shared row while a user's placements could not be moved.
		if (!is_array($users) || !$moved) {
			$ok = false;

			continue;
		}

		if ($placements) {
			$ok = db_execute_prepared('DELETE FROM plugin_intropage_panel_dashboard
				WHERE panel_id = ?',
				[(int) $row['id']]) && $ok;
		}

		if ($cache) {
			$ok = db_execute_prepared('DELETE FROM plugin_intropage_panel_render_cache
				WHERE panel_data_id = ?',
				[(int) $row['id']]) && $ok;
		}

		$ok = db_execute_prepared('DELETE FROM plugin_intropage_panel_data
			WHERE id = ?',
			[(int) $row['id']]) && $ok;
	}

	return $ok;
}

/**
 * Remove the Syslog panels from Intropage and forget the sync hash.
 *
 * @return void
 */
function syslog_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('syslog');
	}

	db_execute_prepared('DELETE FROM settings
		WHERE name = ?',
		['syslog_intropage_sync']);
}

/**
 * The Status card key a registered panel id stands for.
 *
 * @param string $panel_id The Intropage panel id.
 *
 * @return string The card key, or '' when the id is not a Syslog Status panel.
 */
function syslog_intropage_card_key(string $panel_id): string {
	if (!in_array($panel_id, array_column(syslog_intropage_panels(), 'panel_id'), true)) {
		return '';
	}

	return substr($panel_id, strlen('syslog_status_'));
}

/**
 * Map a Status card severity to an Intropage alarm color.
 *
 * @param string $severity The card severity.
 *
 * @return string red, yellow, green or grey.
 */
function syslog_intropage_alarm(string $severity): string {
	switch (strtolower($severity)) {
		case 'crit':
		case 'critical':
		case 'down':
		case 'error':
			return 'red';
		case 'warn':
		case 'warning':
		case 'recovering':
			return 'yellow';
		case 'ok':
		case 'up':
			return 'green';
		default:
			return 'grey';
	}
}

/**
 * A short notice paragraph shown in place of a card body.
 *
 * @param string $text The notice text.
 *
 * @return string The notice HTML.
 */
function syslog_intropage_notice(string $text): string {
	global $config;

	return '<p class="syslogStatusEmpty">' . html_escape($text)
		. ' <a class="linkEditMain" href="' . html_escape(($config['url_path'] ?? '/') . 'plugins/syslog/syslog.php?tab=status') . '">' . __esc('Open Syslog Status', 'syslog') . '</a></p>';
}

/**
 * The stylesheet link for the Syslog panel content. Intropage loads only the
 * shared Card API stylesheet, and css/intropage.css scopes every rule to the
 * .syslogIntropagePanel wrapper so it cannot restyle the Intropage page.
 *
 * @return string The link element.
 */
function syslog_intropage_css_link(): string {
	global $config;

	$version = function_exists('plugin_syslog_version') ? (string) (plugin_syslog_version()['version'] ?? '') : '';

	return "<link rel='stylesheet' href='" . html_escape(($config['url_path'] ?? '/') . 'plugins/syslog/css/intropage.css?v=' . rawurlencode($version)) . "'>";
}

/**
 * Prefix panel content with the stylesheet link and wrap it in the scoping
 * class the stylesheet's rules require.
 *
 * @param string $html The card body or notice HTML.
 *
 * @return string The panel HTML.
 */
function syslog_intropage_wrap(string $html): string {
	return syslog_intropage_css_link() . '<div class="syslogIntropagePanel">' . $html . '</div>';
}

/**
 * Build the panel data and alarm for a rendered card body, falling back to a
 * notice when the panel would not fit the Intropage data column.
 *
 * @param string $html     The rendered card body.
 * @param string $severity The card severity.
 *
 * @return array{data: string, alarm: string}
 */
function syslog_intropage_result(string $html, string $severity): array {
	$data = syslog_intropage_wrap($html);

	if (strlen($data) > SYSLOG_INTROPAGE_MAX_HTML) {
		$data = syslog_intropage_wrap(syslog_intropage_notice(__('This card is too large to show here.', 'syslog')));
	}

	return ['data' => $data, 'alarm' => syslog_intropage_alarm($severity)];
}

/**
 * Make sure the Syslog database is connected and its schema is ready, as the
 * Intropage poller and dashboard do not load the Syslog pages that normally
 * connect it.
 *
 * syslog_connect() can leave $syslog_cnn populated yet return false when the
 * schema repair fails, so its result, not the handle, decides readiness. The
 * result is kept for the rest of the process so the other panels of the same
 * refresh neither query incomplete tables nor retry the repair.
 *
 * @param callable|null $connect The connector; null uses syslog_connect(). A
 *                               connector also discards the remembered result.
 *
 * @return bool True when the Syslog database is ready.
 */
function syslog_intropage_connect(?callable $connect = null): bool {
	static $ready = null;

	if ($connect !== null) {
		$ready = null;
	}

	if ($ready === null) {
		$ready = (bool) ($connect ?? 'syslog_intropage_live_connect')();
	}

	return $ready;
}

/**
 * Connect the Syslog database in a live Cacti process; unit tests pass their
 * own connector to syslog_intropage_connect().
 *
 * @codeCoverageIgnore
 *
 * @return bool The syslog_connect() result.
 */
function syslog_intropage_live_connect(): bool {
	if (!function_exists('syslog_connect')) {
		include_once(dirname(__DIR__) . '/setup.php');
	}

	return syslog_connect();
}

/**
 * The number of rows a panel may show, following Intropage's own panels: the
 * user's "Number of lines" setting, doubled or tripled for taller panels.
 *
 * @param array $panel   The Intropage panel row.
 * @param int   $user_id The user the panel is refreshed for.
 *
 * @return int The row budget.
 */
function syslog_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? get_panel_lines_count((string) ($panel['height'] ?? 'normal'), (int) $user_id) : 5;
}

/**
 * Render a Syslog Status card for Intropage.
 *
 * @param string $key       The card key, or '' for an unknown panel.
 * @param bool   $connected Whether the Syslog database is connected.
 * @param int    $lines     The row budget for the card body.
 *
 * @return array{data: string, alarm: string}
 */
function syslog_intropage_render(string $key, bool $connected, int $lines = 5): array {
	if ($key === '') {
		return syslog_intropage_result(syslog_intropage_notice(__('This Syslog Status card no longer exists.', 'syslog')), 'none');
	}

	if (!$connected) {
		return syslog_intropage_result(syslog_intropage_notice(__('The Syslog database is unavailable.', 'syslog')), 'none');
	}

	if (!in_array($key, syslog_status_available_cards(), true)) {
		return syslog_intropage_result(syslog_intropage_notice(__('This card is not in use on this installation.', 'syslog')), 'none');
	}

	return syslog_intropage_result(syslog_status_card_body($key, $lines), syslog_status_card_severity($key));
}

/**
 * Whether a user holds one of this plugin's realms, directly or through a
 * user group. Works without a session, so the poller can check any user.
 *
 * @param string $file    The realm's file (syslog.php for Syslog User).
 * @param int    $user_id The user to check.
 *
 * @return bool
 */
function syslog_intropage_realm_allowed(string $file, int $user_id): bool {
	$realm = (int) db_fetch_cell_prepared('SELECT id
		FROM plugin_realms
		WHERE plugin = ?
		AND file = ?',
		['syslog', $file]);

	if ($realm <= 0 || $user_id <= 0) {
		return false;
	}

	// Plugin realms are stored in the auth tables offset by 100.
	return (bool) is_realm_allowed($realm + 100, $user_id);
}

/**
 * Intropage update_func shared by every Syslog Status panel.
 *
 * @param array $panel   The Intropage panel row merged with its definition.
 * @param int   $user_id The user the panel is refreshed for (0 for the poller).
 *
 * @return void
 */
function syslog_intropage_update(array $panel, int $user_id): void {
	$key = syslog_intropage_card_key((string) ($panel['panel_id'] ?? ''));

	if ($key !== '' && !syslog_intropage_realm_allowed('syslog.php', $user_id)) {
		$result = syslog_intropage_result(syslog_intropage_notice(__('You do not have permission to view Syslog.', 'syslog')), 'none');
	} else {
		$result = syslog_intropage_render($key, $key !== '' && syslog_intropage_connect(), syslog_intropage_lines($panel, $user_id));
	}

	$panel['data']  = $result['data'];
	$panel['alarm'] = $result['alarm'];

	if (function_exists('save_panel_result')) {
		save_panel_result($panel, $user_id);
	}
}
