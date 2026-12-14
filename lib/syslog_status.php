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
 * Syslog Status card data and rendering, shared by the Syslog Status tab
 * (syslog.php) and the Intropage panels (includes/intropage.php).
 */

/**
 * Format a unix timestamp for the status tab, or 'Never' when it is unset.
 *
 * @param string $value The raw status value.
 *
 * @return string The formatted timestamp.
 */
function syslog_status_format_time(string $value): string {
	if ($value === '' || !is_numeric($value) || (int) $value <= 0) {
		return __('Never', 'syslog');
	}

	return date('Y-m-d H:i:s', (int) $value);
}

/**
 * Format a runtime in seconds for the status tab, or 'Never' when it is unset.
 *
 * @param string $value The raw status value.
 *
 * @return string The formatted runtime.
 */
function syslog_status_format_seconds(string $value): string {
	if ($value === '' || !is_numeric($value)) {
		return __('Never', 'syslog');
	}

	return number_format((float) $value, 3) . ' ' . __('seconds', 'syslog');
}

/**
 * Format a counter for the status tab, or '0' when it is unset.
 *
 * @param string $value The raw status value.
 *
 * @return string The formatted counter.
 */
function syslog_status_format_count(string $value): string {
	return $value === '' || !is_numeric($value) ? '0' : number_format((int) $value);
}

/**
 * Summarize the rules that fired during the last poller run.
 *
 * @param string $value JSON document of rule activity, or an empty string.
 *
 * @return string Comma separated list of rule names with their counts.
 */
function syslog_status_format_rule_activity(string $value): string {
	$rules = json_decode((string) $value, true);

	if (!is_array($rules) || !cacti_sizeof($rules)) {
		return __('None', 'syslog');
	}

	$items = [];

	foreach ($rules as $rule) {
		if (!is_array($rule) || empty($rule['name'])) {
			continue;
		}

		$count   = isset($rule['count']) && is_numeric($rule['count']) ? (int) $rule['count'] : 0;
		$items[] = sprintf('%s (%s)', $rule['name'], number_format($count));
	}

	return cacti_sizeof($items) ? implode(', ', $items) : __('None', 'syslog');
}

/**
 * Read live collector health metrics for the Syslog Status tab.
 *
 * Every metric is queried against the real Syslog database connection
 * with the configured incoming-table field mappings.  When a query
 * cannot be answered, the metric reads 'Unavailable' rather than an
 * invented value.
 *
 * @return array{
 *   last_received: string,
 *   oldest_age: string,
 *   backlog: string,
 *   processed: string,
 *   warning: bool,
 *   warning_text: string
 * } Collector health metrics with formatted values and a warning flag.
 */
function syslog_status_collector_health(): array {
	global $syslogdb_default, $syslog_incoming_config;

	if (!isset($syslog_incoming_config['timeField'])) {
		$syslog_incoming_config['timeField'] = 'logtime';
	}

	$time_field   = $syslog_incoming_config['timeField'];
	$id_field     = isset($syslog_incoming_config['id']) ? $syslog_incoming_config['id'] : 'seq';

	// Column identifiers come from the plugin config file, not user input,
	// but they are interpolated into SQL so they are strictly validated.
	foreach ([$time_field, $id_field] as $column) {
		if (!is_string($column) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column) !== 1) {
			return syslog_status_collector_unavailable();
		}
	}

	$warning     = false;
	$warn_parts  = [];

	// Last received log timestamp: the newest incoming row by time field.
	$last_received_raw = syslog_db_fetch_cell("SELECT MAX(`$time_field`)
		FROM `$syslogdb_default`.`syslog_incoming`");

	$last_received  = __('Unavailable', 'syslog');
	$oldest_seconds = null;

	if (is_string($last_received_raw) && $last_received_raw !== '' && $last_received_raw !== 'NULL') {
		$epoch = strtotime($last_received_raw);

		if ($epoch !== false) {
			$last_received = date('Y-m-d H:i:s', $epoch);
		}
	}

	// Oldest unprocessed incoming log age, and the incoming backlog count.
	$oldest_raw = syslog_db_fetch_cell("SELECT MIN(`$time_field`)
		FROM `$syslogdb_default`.`syslog_incoming`");

	$oldest_age = __('Unavailable', 'syslog');

	if (is_string($oldest_raw) && $oldest_raw !== '' && $oldest_raw !== 'NULL') {
		$oldest_epoch = strtotime($oldest_raw);

		if ($oldest_epoch !== false) {
			$age = time() - $oldest_epoch;

			if ($age >= 0) {
				$oldest_seconds = $age;
				$oldest_age     = syslog_status_format_age($age);
			}
		}
	}

	$backlog_raw = syslog_db_fetch_cell("SELECT COUNT(*)
		FROM `$syslogdb_default`.`syslog_incoming`");

	$backlog = __('Unavailable', 'syslog');

	if (is_numeric($backlog_raw)) {
		$backlog = number_format((int) $backlog_raw);
	}

	// Records processed in the latest processing run.
	$status      = syslog_status_get();
	$processed   = syslog_status_format_count($status['last_record_count']);

	// Warning state: stale data or an oversized backlog.
	$stale_threshold     = (int) read_config_option('syslog_stale_threshold');
	$backlog_threshold   = (int) read_config_option('syslog_backlog_threshold');

	if ($stale_threshold <= 0) {
		$stale_threshold = SYSLOG_COLLECTOR_STALE_SECONDS;
	}

	if ($backlog_threshold <= 0) {
		$backlog_threshold = SYSLOG_COLLECTOR_BACKLOG_THRESHOLD;
	}

	if (is_numeric($backlog_raw) && (int) $backlog_raw > 0 && $oldest_seconds !== null && $oldest_seconds > $stale_threshold) {
		$warning      = true;
		$warn_parts[] = __('unprocessed messages are %s old', syslog_status_format_age($oldest_seconds), 'syslog');
	}

	if (is_numeric($backlog_raw) && (int) $backlog_raw > $backlog_threshold) {
		$warning      = true;
		$warn_parts[] = __('incoming backlog of %s messages', number_format((int) $backlog_raw), 'syslog');
	}

	return [
		'last_received' => $last_received,
		'oldest_age'    => $oldest_age,
		'backlog'       => $backlog,
		'processed'     => $processed,
		'warning'       => $warning,
		'warning_text'  => cacti_sizeof($warn_parts) ? implode('; ', $warn_parts) : ''
	];
}

/**
 * Provide the all-unavailable collector health shape for broken configs.
 *
 * @return array The collector health array with every metric unavailable.
 */
function syslog_status_collector_unavailable(): array {
	$unavailable = __('Unavailable', 'syslog');

	return [
		'last_received' => $unavailable,
		'oldest_age'    => $unavailable,
		'backlog'       => $unavailable,
		'processed'     => '0',
		'warning'       => false,
		'warning_text'  => ''
	];
}

/**
 * Format a duration in seconds as a compact human-readable age.
 *
 * @param int $seconds The age in seconds.
 *
 * @return string The formatted age, for example '3h 12m'.
 */
function syslog_status_format_age(int $seconds): string {
	if ($seconds < 60) {
		return $seconds . ' ' . __('seconds', 'syslog');
	}

	$parts = [];

	$days = intdiv($seconds, 86400);
	$rest = $seconds % 86400;

	if ($days > 0) {
		$parts[] = $days . ' ' . ($days === 1 ? __('day', 'syslog') : __('days', 'syslog'));
	}

	$hours = intdiv($rest, 3600);
	$rest %= 3600;

	if ($hours > 0) {
		$parts[] = $hours . ' ' . ($hours === 1 ? __('hour', 'syslog') : __('hours', 'syslog'));
	}

	$minutes = intdiv($rest, 60);

	if ($minutes > 0 || !cacti_sizeof($parts)) {
		$parts[] = $minutes . ' ' . ($minutes === 1 ? __('minute', 'syslog') : __('minutes', 'syslog'));
	}

	return implode(' ', array_slice($parts, 0, 2));
}

/**
 * Read live storage metrics only when rendering the status tab.
 *
 * @return array<string, string> Map of storage labels to formatted values.
 */
function syslog_status_storage(): array {
	global $syslogdb_default, $syslog_retentions, $syslog_alert_retentions;

	$incoming = syslog_db_fetch_cell("SELECT COUNT(*) FROM `$syslogdb_default`.`syslog_incoming`");
	$bytes    = syslog_db_fetch_cell_prepared('SELECT DATA_LENGTH + INDEX_LENGTH
		FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
		[$syslogdb_default, 'syslog']);

	$size = syslog_status_format_bytes($bytes);

	$retention       = read_config_option('syslog_retention');
	$alert_retention = read_config_option('syslog_alert_retention');

	return [
		__('Rows in syslog_incoming', 'syslog')            => is_numeric($incoming) ? number_format((int) $incoming) : __('Unavailable', 'syslog'),
		__('Syslog table size (data + indexes)', 'syslog') => $size,
		__('Syslog retention', 'syslog')                   => $syslog_retentions[$retention] ?? __('Unavailable', 'syslog'),
		__('Alert retention', 'syslog')                    => $syslog_alert_retentions[$alert_retention]
			?? __('Unavailable', 'syslog')
	];
}

/** Format a byte count for the Status tab, or Unavailable when unknown. */
function syslog_status_format_bytes($bytes): string {
	if (!is_numeric($bytes) || $bytes < 0) {
		return __('Unavailable', 'syslog');
	}

	$units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
	$unit  = 0;

	while ($bytes >= 1024 && $unit < count($units) - 1) {
		$bytes /= 1024;
		$unit++;
	}

	return number_format((float) $bytes, $unit === 0 ? 0 : 2) . ' ' . $units[$unit];
}

/** Format a dYYYYMMDD or hYYYYMMDDHH partition label as an ISO date or hour. */
function syslog_status_format_partition_date(string $date): string {
	if (preg_match('/^\d{8}(\d{2})?$/', $date, $match) !== 1) {
		return __('Unavailable', 'syslog');
	}

	return substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2) . (isset($match[1]) ? ' ' . $match[1] . ':00' : '');
}

/** Return a readable summary of the persisted per-table recovery state. */
function syslog_status_format_partition_progress(string $value): string {
	$progress = json_decode($value, true);

	if (!is_array($progress)) {
		return __('No recovery activity recorded yet.', 'syslog');
	}

	$parts = [];

	foreach (['syslog' => 'syslog', 'syslog_removed' => 'syslog_removed'] as $key => $label) {
		$state = $progress[$key] ?? null;

		if (!is_array($state)) {
			continue;
		}

		$parts[] = sprintf(
			'%s: %d %s, %d %s%s',
			$label,
			(int) ($state['created'] ?? 0),
			__('created', 'syslog'),
			(int) ($state['missing'] ?? 0),
			__('remaining', 'syslog'),
			empty($state['deferred']) ? '' : ' — ' . __('retention deferred', 'syslog')
		);
	}

	return cacti_sizeof($parts) ? implode('; ', $parts) : __('No recovery activity recorded yet.', 'syslog');
}

/**
 * Metadata for every Status card keyed by its stable id, in default order:
 * title, column span (of 8) and whether it supports show-more/less (expandable).
 * A card may also carry an optional 'state' ('up' | 'recovering' | 'down') that
 * syslog_status_render_card() turns into a themed header variant for flagging
 * anomalous cards; left unset, the header renders in the neutral grey ('none')
 * no-severity style.
 * Availability (some cards exist only on a Main Collector or when distributed
 * synchronization is enabled) is applied by syslog_status_available_cards().
 *
 * @return array<string, array{title: string, span: int, expandable: bool, state?: string}>
 */
function syslog_status_card_meta(): array {
	return [
		'latest_run'         => ['title' => __('Latest processing run', 'syslog'),                 'span' => 2, 'expandable' => true],
		'replication'        => ['title' => __('Distributed synchronization', 'syslog'),           'span' => 2, 'expandable' => false],
		'remote_collectors'  => ['title' => __('Remote collector receipts', 'syslog'),             'span' => 2, 'expandable' => true],
		'storage'            => ['title' => __('Storage and retention', 'syslog'),                 'span' => 2, 'expandable' => false],
		'partition_health'   => ['title' => __('Partition health', 'syslog'),                      'span' => 4, 'expandable' => false],
		'maintenance'        => ['title' => __('Partition maintenance activity', 'syslog'),        'span' => 2, 'expandable' => false],
		'maintenance_recent' => ['title' => __('Recent partition maintenance activity', 'syslog'), 'span' => 4, 'expandable' => true],
		'collector_health'   => ['title' => __('Pipeline health', 'syslog'),                       'span' => 4, 'expandable' => false],
		'workers'            => ['title' => __('Parallel workers', 'syslog'),                      'span' => 2, 'expandable' => false],
		'worker_processes'   => ['title' => __('Worker processes', 'syslog'),                      'span' => 2, 'expandable' => true],
		'phases'             => ['title' => __('Processing phases', 'syslog'),                     'span' => 4, 'expandable' => true],
		'rules'              => ['title' => __('Rule activity', 'syslog'),                         'span' => 2, 'expandable' => true],
	];
}

/**
 * The card keys available in this environment, in default order. 'replication'
 * needs distributed synchronization enabled; 'remote_collectors' only exists on
 * a Main Collector (poller id <= 1).
 *
 * @return string[]
 */
function syslog_status_available_cards(): array {
	global $config;

	$replication = syslog_status_replication();
	$main        = (int) ($config['poller_id'] ?? 1) <= 1;
	$available   = [];

	foreach (array_keys(syslog_status_card_meta()) as $key) {
		if ($key === 'replication' && empty($replication['enabled'])) {
			continue;
		}

		if ($key === 'remote_collectors' && !$main) {
			continue;
		}

		$available[] = $key;
	}

	return $available;
}

/**
 * Memoized processing-status telemetry for the duration of the request.
 *
 * @return array
 */
function syslog_status_data(): array {
	static $data = null;

	if ($data === null) {
		$data = syslog_status_get();
	}

	return $data;
}

/**
 * Memoized parallel-worker statistics for the duration of the request.
 *
 * @return array
 */
function syslog_status_workers(): array {
	static $workers = null;

	if ($workers === null) {
		$workers = syslog_worker_stats_get();
	}

	return $workers;
}

/**
 * Memoized distributed-synchronization operational status for the request.
 *
 * @return array
 */
function syslog_status_replication(): array {
	static $replication = null;

	if ($replication === null) {
		$replication = syslog_replication_operational_status();
	}

	return $replication;
}

/** Share the same live health snapshot between the card header and body. */
function syslog_status_pipeline(): array {
	static $health = null;

	return $health ??= syslog_pipeline_health();
}

/**
 * Render the inner body HTML of a single Status card.
 *
 * @param string   $key   The card identifier.
 * @param int|null $limit Optional row budget for the whole body (see
 *                        syslog_status_limit_rows()); null renders every row.
 *
 * @return string The card body HTML (empty for an unknown key).
 */
function syslog_status_card_body(string $key, ?int $limit = null): string {
	$status       = syslog_status_data();
	$worker_stats = syslog_status_workers();

	$kv = function (string $label, string $value): void {
		print '<tr><th class="syslogStatusKvLabel">' . html_escape($label) . '</th><td>' . html_escape($value) . '</td></tr>';
	};

	ob_start();

	switch ($key) {
		case 'latest_run':
			print '<table class="syslogStatusTable syslogStatusKv"><tbody>';
			$kv(__('Records processed', 'syslog'), syslog_status_format_count($status['last_record_count']));
			$kv(__('Polling runtime', 'syslog'), syslog_status_format_seconds($status['polling_runtime_last']));
			$kv(__('Started', 'syslog'), syslog_status_format_time($status['last_start_time']));
			$kv(__('Finished', 'syslog'), syslog_status_format_time($status['last_end_time']));
			$kv(__('Minimum runtime', 'syslog'), syslog_status_format_seconds($status['polling_runtime_min']));
			$kv(__('Average runtime', 'syslog'), syslog_status_format_seconds($status['polling_runtime_avg']));
			$kv(__('Maximum runtime', 'syslog'), syslog_status_format_seconds($status['polling_runtime_max']));
			print '</tbody></table>';

			break;
		case 'replication':
			$replication = syslog_status_replication();
			print '<table class="syslogStatusTable syslogStatusKv"><tbody>';

			foreach ([
				__('State', 'syslog')                           => strtoupper((string) $replication['state']),
				__('Queued Recovery Records', 'syslog')         => $replication['pending'] === null ? __('Unavailable', 'syslog') : number_format((int) $replication['pending']),
				__('Oldest pending', 'syslog')                  => $replication['oldest_pending'] !== '' ? (string) $replication['oldest_pending'] : __('None', 'syslog'),
				__('Last successful synchronization', 'syslog') => syslog_status_format_time((string) $replication['last_success']),
				__('Recovery worker', 'syslog')                 => !empty($replication['recovery_active']) ? __('Active', 'syslog') : __('Inactive', 'syslog'),
				__('Last synchronization error', 'syslog')      => $replication['last_error'] !== '' ? $replication['last_error'] : __('None', 'syslog')
			] as $label => $value) {
				$kv($label, (string) $value);
			}
			print '</tbody></table>';

			break;
		case 'remote_collectors':
			$remote_collectors = syslog_replication_collector_status();
			print '<table class="syslogStatusTable"><thead><tr><th>' . html_escape(__('Remote Poller', 'syslog')) . '</th><th>' . html_escape(__('Last Batch Count', 'syslog')) . '</th><th>' . html_escape(__('Last Record Received', 'syslog')) . '</th></tr></thead><tbody>';

			if (cacti_sizeof($remote_collectors)) {
				foreach ($remote_collectors as $collector) {
					print '<tr><th scope="row">' . html_escape(!empty($collector['hostname']) ? $collector['hostname'] : __('Unknown remote poller', 'syslog')) . '</th><td>' . html_escape(number_format((int) $collector['last_batch_count'])) . '</td><td>' . html_escape(syslog_status_format_time((string) $collector['last_received'])) . '</td></tr>';
				}
			} else {
				print '<tr><td colspan="3" class="syslogStatusEmpty">' . __esc('No remote collector records have been received yet.', 'syslog') . '</td></tr>';
			}
			print '</tbody></table>';

			break;
		case 'storage':
			print '<table class="syslogStatusTable syslogStatusKv"><tbody>';

			foreach (syslog_status_storage() as $label => $value) {
				$kv((string) $label, (string) $value);
			}
			print '</tbody></table>';
			$partition_block = syslog_partition_blocked_state();

			if ($partition_block['blocked']) {
				print '<p class="syslogStatusNote"><span class="syslogStatusNoteLabel">' . __esc('Partition maintenance blocked', 'syslog') . ':</span> ' . html_escape($partition_block['reason'] !== '' ? $partition_block['reason'] : __('Partition maintenance is stopped; writes continue into the dMaxValue safety partition.', 'syslog')) . '</p>';
			}

			break;
		case 'partition_health':
			print '<table class="syslogStatusTable"><thead><tr><th>' . html_escape(__('Table', 'syslog')) . '</th><th>' . html_escape(__('Date coverage', 'syslog')) . '</th><th>' . html_escape(__('dMaxValue rows (estimated)', 'syslog')) . '</th><th>' . html_escape(__('dMaxValue size', 'syslog')) . '</th></tr></thead><tbody>';
			$partition_health = syslog_partition_observability();

			foreach (['syslog', 'syslog_removed'] as $table) {
				$health   = $partition_health[$table] ?? [];
				$coverage = !empty($health['coverage_start']) && !empty($health['coverage_end']) ? syslog_status_format_partition_date((string) $health['coverage_start']) . ' — ' . syslog_status_format_partition_date((string) $health['coverage_end']) . ' (' . number_format((int) $health['partitions']) . ')' : __('Unavailable', 'syslog');
				print '<tr><th scope="row">' . html_escape($table) . '</th><td>' . html_escape($coverage) . '</td><td>' . html_escape(isset($health['dmax_rows']) && $health['dmax_rows'] !== null ? number_format((float) $health['dmax_rows']) : __('Unavailable', 'syslog')) . '</td><td>' . html_escape(syslog_status_format_bytes($health['dmax_bytes'] ?? null)) . '</td></tr>';
			}
			print '</tbody></table>';
			$levels    = ['hour' => __('Hourly', 'syslog'), 'day' => __('Daily', 'syslog')];
			$requested = syslog_partition_requested_granularity();
			$actives   = [];

			foreach (['syslog', 'syslog_removed'] as $table) {
				$actives[$table] = ($partition_health[$table]['granularity'] ?? 'day') === 'hour' ? 'hour' : 'day';
			}

			// After a partly failed rebuild the two tables can differ; show both.
			$label = count(array_unique($actives)) === 1 ? $levels[$actives['syslog']]
				: implode(', ', array_map(fn($table) => $table . ': ' . $levels[$actives[$table]], array_keys($actives)));

			print '<p class="syslogStatusNote"><span class="syslogStatusNoteLabel">' . __esc('Partitioning level', 'syslog') . ':</span> ' . html_escape($label);

			if (array_diff($actives, [$requested])) {
				print ' — ' . html_escape(__('%s is selected in Settings and takes effect after cli/upgrade_partitioning.php rebuilds the tables.', $levels[$requested], 'syslog'));
			}

			print '</p>';

			break;
		case 'maintenance':
			print '<table class="syslogStatusTable syslogStatusKv"><tbody>';
			$kv(__('Last attempt', 'syslog'), syslog_status_format_time($status['partition_maintenance_last_attempt']));
			$kv(__('Last successful maintenance', 'syslog'), syslog_status_format_time($status['partition_maintenance_last_success']));
			$kv(__('Latest outcome', 'syslog'), $status['partition_maintenance_outcome'] === 'success' ? __('Complete', 'syslog') : ($status['partition_maintenance_outcome'] === 'deferred' ? __('Deferred', 'syslog') : __('Never', 'syslog')));
			$kv(__('Recovery progress', 'syslog'), syslog_status_format_partition_progress($status['partition_recovery_progress']));
			print '</tbody></table>';

			break;
		case 'maintenance_recent':
			print '<table class="syslogStatusTable"><thead><tr><th>' . html_escape(__('When', 'syslog')) . '</th><th>' . html_escape(__('Outcome', 'syslog')) . '</th><th>' . html_escape(__('Recovery', 'syslog')) . '</th><th>' . html_escape(__('Details', 'syslog')) . '</th></tr></thead><tbody>';
			$history = json_decode($status['partition_maintenance_history'], true);

			if (!is_array($history) || !cacti_sizeof($history)) {
				print '<tr><td colspan="4" class="syslogStatusEmpty">' . __esc('No partition maintenance activity recorded yet. Activity appears after the next poller run.', 'syslog') . '</td></tr>';
			} else {
				foreach (array_reverse($history) as $event) {
					print '<tr><td>' . html_escape(syslog_status_format_time((string) ($event['time'] ?? ''))) . '</td><td>' . html_escape(!empty($event['successful']) ? __('Complete', 'syslog') : __('Deferred', 'syslog')) . '</td><td>' . html_escape(__('%d created, %d remaining, %d pruned', (int) ($event['created'] ?? 0), (int) ($event['missing'] ?? 0), (int) ($event['pruned'] ?? 0), 'syslog')) . '</td><td>' . html_escape((string) ($event['reason'] ?? '') !== '' ? (string) $event['reason'] : __('No action required.', 'syslog')) . '</td></tr>';
				}
			}
			print '</tbody></table>';

			break;
		case 'collector_health':
			$pipeline = syslog_status_pipeline();
			$labels   = [
				'processing'  => __('Processing', 'syslog'), 'backlog' => __('Incoming backlog', 'syslog'),
				'replication' => __('Synchronization', 'syslog'), 'remotes' => __('Remote collectors', 'syslog'),
				'partition'   => __('Partition maintenance', 'syslog')
			];
			print '<table class="syslogStatusTable syslogStatusKv"><tbody>';
			$states = [
				'up'       => __('Healthy', 'syslog'), 'down' => __('Attention required', 'syslog'),
				'disabled' => __('Processing disabled', 'syslog'), 'recovering' => __('Waiting for processing', 'syslog')
			];
			$kv(__('Health', 'syslog'), $states[$pipeline['state']]);

			foreach ($pipeline['checks'] as $check => $detail) {
				$kv($labels[$check], $pipeline['issues'][$check] ?? $detail);
			}
			$monitor       = $pipeline['monitor'];
			$notifications = [
				'disabled' => __('Disabled', 'syslog'), 'ready' => __('Ready', 'syslog'), 'sent' => __('Sent', 'syslog'),
				'failed'   => __('Failed; retry pending', 'syslog'), 'pending' => __('Pending; next poller check', 'syslog')
			];
			$kv(__('Last health check', 'syslog'), syslog_status_format_time((string) ($monitor['checked'] ?? '')));
			$kv(__('Email notifications', 'syslog'), $notifications[$monitor['notification'] ?? ''] ?? __('Not checked yet', 'syslog'));
			$kv(__('Last notification sent', 'syslog'), syslog_status_format_time((string) ($monitor['last_notified'] ?? '')));
			print '</tbody></table>';
			$health = syslog_status_collector_health();
			print '<table class="syslogStatusTable syslogStatusKv"><tbody>';
			$kv(__('Last received log', 'syslog'), (string) $health['last_received']);
			$kv(__('Oldest unprocessed message', 'syslog'), (string) $health['oldest_age']);
			$kv(__('Incoming backlog', 'syslog'), (string) $health['backlog']);
			$kv(__('Records processed in latest run', 'syslog'), (string) $health['processed']);
			print '</tbody></table>';

			break;
		case 'workers':
			print '<table class="syslogStatusTable syslogStatusKv"><tbody>';
			$kv(__('Worker processes running', 'syslog'), syslog_status_format_count($worker_stats['running']));
			$kv(__('Configured worker processes', 'syslog'), syslog_status_format_count($worker_stats['workers']));
			print '</tbody></table>';

			break;
		case 'worker_processes':
			print '<table class="syslogStatusTable"><thead><tr><th>' . html_escape(__('Process', 'syslog')) . '</th><th>' . html_escape(__('Records handled', 'syslog')) . '</th><th>' . html_escape(__('Hosts resolved', 'syslog')) . '</th><th>' . html_escape(__('Runtime', 'syslog')) . '</th></tr></thead><tbody>';

			if (cacti_sizeof($worker_stats['children'])) {
				foreach ($worker_stats['children'] as $child) {
					print '<tr><th scope="row">' . html_escape(syslog_status_format_count($child['child'])) . '</th><td>' . html_escape(syslog_status_format_count($child['moved'])) . '</td><td>' . html_escape(syslog_status_format_count($child['resolved'])) . '</td><td>' . html_escape(syslog_status_format_seconds($child['runtime'])) . '</td></tr>';
				}
			} else {
				print '<tr><td colspan="4" class="syslogStatusEmpty">' . __esc('No per process statistics recorded yet.  Worker statistics appear after the first parallel run.', 'syslog') . '</td></tr>';
			}
			print '</tbody></table>';

			break;
		case 'phases':
			print '<table class="syslogStatusTable"><thead><tr><th>' . html_escape(__('Phase', 'syslog')) . '</th><th>' . html_escape(__('Started', 'syslog')) . '</th><th>' . html_escape(__('Duration', 'syslog')) . '</th><th>' . html_escape(__('Records', 'syslog')) . '</th></tr></thead><tbody>';
			$phase_telemetry = syslog_status_phase_telemetry();
			$phase_labels    = [
				'partition'  => __('Partition maintenance', 'syslog'),
				'references' => __('Reference updates', 'syslog'),
				'removal'    => __('Removal rules', 'syslog'),
				'alerts'     => __('Alert evaluation', 'syslog'),
				'transfer'   => __('Incoming transfer', 'syslog'),
				'reports'    => __('Report processing', 'syslog')
			];
			$slowest_phase   = '';
			$slowest_seconds = -1.0;

			foreach ($phase_telemetry as $phase => $telemetry) {
				if ($telemetry === null) {
					continue;
				}

				if ($telemetry['seconds'] > $slowest_seconds) {
					$slowest_seconds = $telemetry['seconds'];
					$slowest_phase   = $phase;
				}
			}
			$any_phase = false;

			foreach ($phase_telemetry as $phase => $telemetry) {
				if ($telemetry === null) {
					continue;
				}
				$any_phase = true;
				print '<tr><th scope="row">' . html_escape($phase_labels[$phase] ?? $phase) . ($phase === $slowest_phase ? ' <em>(' . __esc('slowest', 'syslog') . ')</em>' : '') . '</th><td>' . html_escape(syslog_status_format_time((string) $telemetry['start'])) . '</td><td>' . html_escape(syslog_status_format_seconds((string) $telemetry['seconds'])) . '</td><td>' . html_escape(syslog_status_format_count((string) $telemetry['count'])) . '</td></tr>';
			}

			if (!$any_phase) {
				print '<tr><td colspan="4" class="syslogStatusEmpty">' . __esc('No phase timings recorded yet.  Phase timings appear after the next poller run.', 'syslog') . '</td></tr>';
			}
			print '</tbody></table>';

			break;
		case 'rules':
			print '<table class="syslogStatusTable"><thead><tr><th>' . html_escape(__('Rules processed', 'syslog')) . '</th><th>' . html_escape(__('Last run', 'syslog')) . '</th><th>' . html_escape(__('Total', 'syslog')) . '</th></tr></thead><tbody>';

			foreach (['alert' => __('Alert rules', 'syslog'), 'delete' => __('Delete rules', 'syslog')] as $type => $label) {
				print '<tr><th scope="row">' . html_escape($label) . '</th><td>' . html_escape(syslog_status_format_count($status['last_' . $type . '_rules_processed'])) . '</td><td>' . html_escape(syslog_status_format_count($status['total_' . $type . '_rules_processed'])) . '</td></tr>';
				print '<tr><td colspan="3" class="syslogStatusRuleDetail"><span class="syslogStatusNoteLabel">' . __esc('Fired last run', 'syslog') . ':</span> ' . html_escape(syslog_status_format_rule_activity($status['last_' . $type . '_rules_fired'])) . '</td></tr>';
			}
			print '</tbody></table>';

			break;
	}

	$html = (string) ob_get_clean();

	return $limit === null ? $html : syslog_status_limit_rows($html, $limit);
}

/**
 * Fit a rendered card body into a row budget.
 *
 * Every table header, table row and note paragraph counts as one row. When
 * the body does not fit, notes are dropped first, then table rows are cut
 * (the first table keeps at least one data row and later tables are dropped
 * once the budget is spent), and one "+N more" line linking to the Status
 * tab is appended; that line is part of the budget.
 *
 * @param string $html  The card body from syslog_status_card_body().
 * @param int    $limit The row budget.
 *
 * @return string The body, unchanged when it already fits.
 */
function syslog_status_limit_rows(string $html, int $limit): string {
	global $config;

	preg_match_all('#<table\b.*?</table>|<p\b.*?</p>#s', $html, $matches);

	$blocks = [];
	$total  = 0;

	foreach ($matches[0] as $block) {
		if (strncmp($block, '<table', 6) !== 0) {
			$blocks[] = ['note' => $block];
			$total++;

			continue;
		}

		$split = strpos($block, '<tbody>') + 7;

		preg_match_all('#<tr\b.*?</tr>#s', substr($block, $split), $rows);

		$head     = strpos($block, '<thead>') !== false ? 1 : 0;
		$blocks[] = ['open' => substr($block, 0, $split), 'head' => $head, 'rows' => $rows[0]];
		$total   += $head + count($rows[0]);
	}

	if ($total <= $limit) {
		return $html;
	}

	$budget = $limit - 1;
	$hidden = 0;
	$first  = true;
	$out    = '';

	foreach ($blocks as $block) {
		if (isset($block['note'])) {
			$hidden++;

			continue;
		}

		$room = $budget - $block['head'];
		$show = $first ? max(1, $room) : max(0, $room);
		$show = min($show, count($block['rows']));

		if ($show > 0) {
			$out .= $block['open'] . implode('', array_slice($block['rows'], 0, $show)) . '</tbody></table>';
			$budget -= $block['head'] + $show;
		}

		$hidden += count($block['rows']) - $show;
		$first   = false;
	}

	return $out . '<p class="syslogStatusMore"><a class="linkEditMain" href="' . html_escape(($config['url_path'] ?? '/') . 'plugins/syslog/syslog.php?tab=status') . '">'
		. html_escape(__('+%s more', number_format($hidden), 'syslog')) . '</a></p>';
}

/**
 * The header severity of a Status card: 'up', 'warn' (recovering), 'down', or
 * the neutral 'none' for cards that carry no state.
 *
 * @param string $key The card identifier.
 *
 * @return string The card severity.
 */
function syslog_status_card_severity(string $key): string {
	$meta  = syslog_status_card_meta();
	$state = $meta[$key]['state'] ?? '';

	if ($key === 'collector_health') {
		$state = syslog_status_pipeline()['state'];
	}

	$state = preg_replace('/[^a-z]/', '', strtolower((string) $state));

	return ($state === 'recovering') ? 'warn' : (($state === 'up' || $state === 'down') ? $state : 'none');
}

/**
 * Render a complete Status card (section, header toolbar and body) for $key.
 *
 * @param string $key      The card identifier.
 * @param bool   $expanded Whether the card opens in its expanded (show-more) state.
 *
 * @return string The card HTML, or '' for an unknown/unavailable key.
 */
function syslog_status_render_card(string $key, bool $expanded = false): string {
	$meta = syslog_status_card_meta();

	if (!isset($meta[$key]) || !in_array($key, syslog_status_available_cards(), true)) {
		return '';
	}

	$def   = $meta[$key];
	$tools = '';

	if ($def['expandable']) {
		$tools .= '<button type="button" class="ccTool" data-tool="expand" aria-label="' . __esc('Show more', 'syslog') . '" title="' . __esc('Show more', 'syslog') . '"><i class="fa fa-chevron-down" aria-hidden="true"></i></button>';
		$tools .= '<button type="button" class="ccTool" data-tool="collapse" aria-label="' . __esc('Show less', 'syslog') . '" title="' . __esc('Show less', 'syslog') . '"><i class="fa fa-chevron-up" aria-hidden="true"></i></button>';
	}
	$tools .= '<button type="button" class="ccTool" data-tool="maximize" aria-label="' . __esc('Open in a dialog', 'syslog') . '" title="' . __esc('Open in a dialog', 'syslog') . '"><i class="fa fa-window-maximize" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="refresh" aria-label="' . __esc('Refresh', 'syslog') . '" title="' . __esc('Refresh', 'syslog') . '"><i class="fa fa-sync-alt" aria-hidden="true"></i></button>';
	$tools .= '<button type="button" class="ccTool" data-tool="remove" aria-label="' . __esc('Remove from page', 'syslog') . '" title="' . __esc('Remove from page', 'syslog') . '"><i class="fa fa-times" aria-hidden="true"></i></button>';

	$classes = 'ccCard ccW' . (int) $def['span'];

	if ($def['expandable']) {
		$classes .= ' ccCardExpandable';
	}

	if ($expanded) {
		$classes .= ' ccCardExpanded';
	}

	$severity = syslog_status_card_severity($key);

	return '<section class="' . $classes . '" data-card="' . html_escape($key) . '" data-severity="' . $severity . '"'
		. ($def['expandable'] ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '">'
		. '<header class="ccCardHeader">'
		. '<button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'syslog') . '"><i class="fa fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle">' . html_escape($def['title']) . '</h2>'
		. '<span class="ccTools">' . $tools . '</span>'
		. '</header>'
		. '<div class="ccCardBody">' . syslog_status_card_body($key) . '</div>'
		. '</section>';
}
