<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// Poller and replication callbacks.

require_once(dirname(__DIR__) . '/setup.php');

/**
 * Replicate the Syslog rules tables to a remote data collector.
 *
 * @param array<string, mixed> $data The replication data provided by Cacti,
 *                                   containing the remote poller id, the remote
 *                                   connection id and the replication class.
 *
 * @return array<string, mixed> The replication data, unmodified.
 */
function syslog_replicate_out($data) {
	global $syslog_cnn;

	if (syslog_connect() && read_config_option('syslog_remote_enabled') == 'on'
		&& read_config_option('syslog_remote_sync_rules') == 'on' && $data['class'] == 'all') {
		$copied = [];

		foreach (['syslog_alert', 'syslog_device_rule', 'syslog_remove', 'syslog_reports'] as $table) {
			$rows = syslog_db_fetch_assoc("SELECT * FROM `$table` ORDER BY `id`");

			if (!syslog_replace_data($table, $rows, $data['rcnn_id'], $syslog_cnn, (int) $data['remote_poller_id'])) {
				cacti_log("ERROR: Unable to replicate Syslog rule table $table", false, 'REPLICATE');

				return $data;
			}

			$copied[$table] = $rows;
		}

		// Record what this remote now has, so syslog_flag_rule_sync() asks again if a sync fails or misses a change.
		syslog_status_set('rules_synced_' . (int) $data['remote_poller_id'], syslog_rule_checksum($copied));
	}

	return $data;
}

/**
 * Fingerprint rule tables, leaving out the report send times that each
 * collector keeps for itself.
 *
 * @param array<string, array> $tables Rows of each rule table, in id order.
 *
 * @return string The SHA-256 fingerprint.
 */
function syslog_rule_checksum(array $tables): string {
	foreach ($tables as &$rows) {
		foreach ($rows as &$row) {
			unset($row['lastsent']);
		}
	}

	return hash('sha256', json_encode($tables));
}

/**
 * Ask Cacti to sync each remote data collector whose rules are out of date.
 *
 * Cacti copies the rule tables, through syslog_replicate_out(), only in a Full
 * Sync, which it runs on each remote's Sync Interval (2 hours by default). A
 * Full Sync records the rules it copied to each remote; when the main
 * collector's rules differ, this marks that remote as needing a sync, and
 * Cacti's next poller run starts it in the background. The processor itself
 * never connects to a remote. Cacti clears the mark even when it cannot reach
 * the remote, so a remote still out of date is marked again after 5 minutes,
 * then after twice as long each time, up to its Sync Interval.
 * Remotes set to sync manually, which Cacti does not sync on a mark, are left
 * alone.
 *
 * @return int The number of remote data collectors marked.
 */
function syslog_flag_rule_sync(): int {
	global $syslogdb_default;

	if (read_config_option('syslog_remote_enabled') != 'on' || read_config_option('syslog_remote_sync_rules') != 'on') {
		return 0;
	}

	$tables = [];

	foreach (['syslog_alert', 'syslog_device_rule', 'syslog_remove', 'syslog_reports'] as $table) {
		$tables[$table] = syslog_db_fetch_assoc("SELECT * FROM `$syslogdb_default`.`$table` ORDER BY `id`");

		if (!is_array($tables[$table])) {
			return 0;
		}
	}

	$checksum = syslog_rule_checksum($tables);
	$state    = array_column(syslog_db_fetch_assoc("SELECT `name`, `value`, `updated`
		FROM `$syslogdb_default`.`syslog_status`
		WHERE `name` LIKE 'rules\\_synced\\_%' OR `name` LIKE 'rules\\_marked\\_%'") ?: [], null, 'name');

	// The same remotes Cacti's poller_replicate_check() syncs when marked.
	$pollers = db_fetch_assoc_prepared("SELECT id, name, IFNULL(sync_interval, ?) AS sync_interval
		FROM poller
		WHERE id > 1
		AND disabled = ''
		AND sync_interval != 0
		AND IFNULL(requires_sync, '') != 'on'
		AND dbhost NOT IN ('localhost', '127.0.0.1', '')",
		[(int) read_config_option('poller_sync_interval') ?: 7200]);
	$marked  = [];

	foreach (is_array($pollers) ? $pollers : [] as $poller) {
		$synced = $state['rules_synced_' . $poller['id']] ?? null;
		$mark   = $state['rules_marked_' . $poller['id']] ?? null;
		$tries  = 1;

		if (($synced['value'] ?? '') === $checksum) {
			continue;
		}

		// Each mark that did not bring a sync doubles the wait, from 5 minutes up to the Sync Interval.
		[$marked_sum, $marked_tries] = array_pad(explode(':', (string) ($mark['value'] ?? '')), 2, '1');

		if ($marked_sum === $checksum) {
			$tries = max(1, (int) $marked_tries);

			if (time() - (int) $mark['updated'] < min(300 * 2 ** min($tries - 1, 10), max(300, (int) $poller['sync_interval']))) {
				continue;
			}

			$tries++;
		}

		if (db_execute_prepared("UPDATE poller SET requires_sync = 'on' WHERE id = ?", [$poller['id']])) {
			syslog_status_set('rules_marked_' . $poller['id'], $checksum . ':' . $tries);
			$marked[] = $poller['name'];
		}
	}

	if ($marked) {
		cacti_log('NOTE: The Syslog rules on Remote Data Collector(s) ' . implode(', ', $marked) . ' are out of date; Cacti will sync them at the next poller run', false, 'SYSLOG');
	}

	return cacti_sizeof($marked);
}

/**
 * Pull the authoritative rule snapshot from Cacti's local replicated tables.
 *
 * @return bool Whether every rule table was synchronized successfully.
 */
function syslog_replicate_in(): bool {
	global $local_db_cnn_id, $syslog_cnn;

	if (!syslog_connect()) {
		return false;
	}

	if (read_config_option('syslog_remote_enabled') == 'on' && read_config_option('syslog_remote_sync_rules') == 'on'
		&& $syslog_cnn !== $local_db_cnn_id) {
		foreach (['syslog_alert', 'syslog_device_rule', 'syslog_remove', 'syslog_reports'] as $table) {
			$rows = db_fetch_assoc("SELECT * FROM `$table`", true, $local_db_cnn_id);

			if (!syslog_replace_data($table, $rows)) {
				return false;
			}
		}
	}

	return true;
}

/**
 * Poller bottom hook, launches the Syslog message processing process.
 *
 * @return void
 */
function syslog_poller_bottom(): void {
	global $config;

	if (!api_plugin_is_enabled('syslog')) {
		return;
	}

	// Intropage runs on the main data collector only.
	if ((int) ($config['poller_id'] ?? 1) <= 1) {
		include_once(dirname(__DIR__) . '/includes/intropage.php');
		syslog_intropage_sync();

		// Set when the plugin was installed or enabled; it is enabled by now.
		if (read_config_option('syslog_remote_sync_pending', true) === 'on') {
			require_once(dirname(__DIR__) . '/includes/installer.php');

			if (syslog_request_remote_sync() !== null) {
				set_config_option('syslog_remote_sync_pending', '');
			}
		}
	}

	if (syslog_config_safe()) {
		if (!syslog_connect()) {
			cacti_log('ERROR: Syslog database or schema is unavailable; skipping processing.', false, 'SYSLOG');

			return;
		}
		syslog_pipeline_health_check();
		syslog_status_set('last_polling_time', time());

		$command_string = (string) read_config_option('path_php_binary');
		$extra_args     = ' -q ' . cacti_escapeshellarg($config['base_path'] . '/plugins/syslog/syslog_process.php');
		exec_background($command_string, $extra_args);
	} else {
		cacti_log('WARNING: You have installed the Syslog plugin, but you have not properly set a config.php or config_local.php', false, 'POLLER');
	}
}

/**
 * Publish a complete rule snapshot, including an empty table, atomically.
 *
 * Cacti's replicate_out_table() reads schema from its default connection.
 * Explicit connections here also support a dedicated main Syslog database.
 *
 * @param string      $table  Allowlisted plugin-owned rule table.
 * @param array|false $data   Source rows; false must never clear a table.
 * @param object|null $target Destination, defaulting to the local Syslog DB.
 * @param object|null $source Schema source, defaulting to Cacti's local DB.
 * @param int|null    $poller Collector that owns $target, defaulting to this one.
 *
 * @return bool Whether the full snapshot was published.
 */
function syslog_replace_data($table, &$data, $target = null, $source = null, $poller = null): bool {
	global $config, $syslog_cnn, $local_db_cnn_id;

	if (!in_array($table, ['syslog_alert', 'syslog_device_rule', 'syslog_remove', 'syslog_reports'], true)
		|| !is_array($data)) {
		return false;
	}

	$target = $target ?? $syslog_cnn;
	$source = $source ?? $local_db_cnn_id;

	if (!is_object($target) || !is_object($source)) {
		return false;
	}

	if ($target === $source) {
		return true;
	}

	$create     = db_fetch_row("SHOW CREATE TABLE `$table`", true, $source);
	$create_sql = is_array($create) ? ($create['Create Table'] ?? $create["CREATE TABLE `$table`"] ?? '') : '';
	$stage      = $table . '_sync_' . bin2hex(random_bytes(6));
	$backup     = $stage . '_old';
	$create_sql = preg_replace(
		'/^CREATE TABLE `' . preg_quote($table, '/') . '`/',
		'CREATE TABLE `' . $stage . '`',
		$create_sql,
		1,
		$replaced
	);

	if ($replaced !== 1) {
		return false;
	}

	if ($data && (!isset($data[0]) || !is_array($data[0]) || !$data[0])) {
		return false;
	}

	$columns = $data ? array_keys($data[0]) : [];

	foreach ($columns as $column) {
		if (!is_string($column) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column)) {
			return false;
		}
	}

	foreach ($data as $row) {
		if (!is_array($row) || array_keys($row) !== $columns) {
			return false;
		}
	}

	$lock       = 'syslog_rule_snapshot_' . $table;
	$poller     = (int) ($poller ?? $config['poller_id'] ?? 1);
	$registered = syslog_task_lock('rules_' . $table, $poller, 5, 300);

	if (!($registered ?? db_fetch_cell_prepared('SELECT GET_LOCK(?, 5)', [$lock], '', true, $target))) {
		return false;
	}

	try {
		// Staging tables from a copy whose connection dropped; the lock keeps live copies out.
		$leftovers = db_fetch_assoc_prepared('SELECT TABLE_NAME AS `name`
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME LIKE ?
			AND CREATE_TIME < NOW() - INTERVAL 10 MINUTE',
			[$table . '\_sync\_%'],
			true,
			$target);

		foreach (is_array($leftovers) ? $leftovers : [] as $leftover) {
			if (preg_match('/^' . $table . '_sync_[0-9a-f]{12}(_old)?$/', $leftover['name'])) {
				db_execute('DROP TABLE IF EXISTS `' . $leftover['name'] . '`', true, $target);
			}
		}

		if (!db_execute($create_sql, true, $target)) {
			return false;
		}

		foreach (array_chunk($data, 250) as $rows) {
			$values = [];
			$params = [];

			foreach ($rows as $row) {
				$values[] = '(' . implode(', ', array_fill(0, cacti_sizeof($columns), '?')) . ')';
				$params   = array_merge($params, array_values($row));
			}

			if (!db_execute_prepared(
				"INSERT INTO `$stage` (`" . implode('`, `', $columns) . '`) VALUES ' . implode(', ', $values),
				$params,
				true,
				$target
			)) {
				return false;
			}
		}

		$exists = db_fetch_cell_prepared(
			'SELECT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?)',
			[$table],
			'',
			true,
			$target
		);

		if ($exists === false) {
			return false;
		}

		// Each collector records when it sent its own reports.
		if ($exists && $table === 'syslog_reports' && in_array('lastsent', $columns, true)
			&& !db_execute("UPDATE `$stage` AS s
				INNER JOIN `$table` AS t
				ON t.id = s.id
				SET s.lastsent = t.lastsent", true, $target)) {
			return false;
		}

		$rename = $exists ? "`$table` TO `$backup`, " : '';

		return db_execute("RENAME TABLE $rename`$stage` TO `$table`", true, $target);
	} finally {
		db_execute("DROP TABLE IF EXISTS `$stage`, `$backup`", true, $target);

		if ($registered === null) {
			db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock], '', true, $target);
		} else {
			syslog_task_unlock('rules_' . $table, $poller);
		}
	}
}
