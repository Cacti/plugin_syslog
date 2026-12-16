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

/** Validate configured identifiers independently of caller input. */
function syslog_api_column(string $key, string $default): string {
	global $syslog_incoming_config;

	$column = $syslog_incoming_config[$key] ?? $default;

	if (!is_string($column) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $column)) {
		throw new RuntimeException('UNAVAILABLE');
	}

	return '`' . $column . '`';
}

final class SyslogRuleApi {
	use SyslogRuleValidation;

	/**
	 * Preview a structured alert or removal filter for one authorized device.
	 *
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $document
	 * @return array<string, mixed>
	 */
	public static function preview(array $context, int $device, string $kind, array $document, int $limit = 10): array {
		syslog_api_authorize($context, 'Rule Viewer');
		syslog_api_authorize($context, 'Rule Administrator');

		if (!syslog_allow_edits()) {
			throw new RuntimeException('FORBIDDEN');
		}

		$names   = syslog_api_device($context, $device);
		$db      = syslog_api_database();
		$message = json_encode($document);

		if (!$message || $limit < 1 || $limit > SYSLOG_RULE_PREVIEW_MAX_ROWS
			|| !in_array($kind, ['alert', 'removal'], true)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$host    = syslog_api_column('hostField', 'host');
		$time    = syslog_api_column('timeField', 'logtime');
		$text    = syslog_api_column('textField', 'message');
		$program = syslog_api_column('programField', 'program');
		$id      = syslog_api_column('id', 'seq');
		$rule    = ['type' => 'filter', 'message' => $message];
		$prior   = $GLOBALS['syslog_rule_filter_error'] ?? null;

		try {
			if ($kind === 'alert') {
				$compiled  = syslog_get_alert_sql($rule, 0, false, true);
				$condition = $compiled['sql'] ?? '';
			} else {
				$compiled  = syslog_get_removal_rule_sql($rule, 'syslog_incoming', '', false);
				$condition = substr($compiled['sql'] ?? '', strlen('WHERE '));
			}
		} finally {
			$GLOBALS['syslog_rule_filter_error'] = $prior;
		}

		if ($condition === '') {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$from   = " FROM $db.syslog_incoming WHERE $host IN (?, ?) AND ($condition)";
		$params = array_merge($names, $compiled['params']);
		$count  = syslog_api_rows('SELECT COUNT(*) AS matches_found' . $from, $params);

		if (!$count) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$sample = syslog_api_rows("SELECT $id AS seq, $time AS logtime, $host AS host,
			$program AS program, $text AS message $from ORDER BY $id DESC LIMIT $limit", $params);

		return ['count' => (int) $count[0]['matches_found'], 'rows' => $sample];
	}
}

final class SyslogCollectorApi {
	use SyslogCollectorMetrics;

	/** @var array<string,int|null> Last successful end timestamp per configured database and collector. */
	private static array $last = [];

	/**
	 * @param  array<string, mixed> $context
	 * @return array<string, mixed>
	 */
	public static function getHealth(array $context, int $poller): array {
		global $config, $syslogdb_default;

		syslog_api_authorize($context, 'Syslog Administration');

		if ($poller < 1 || $poller !== (int) $config['poller_id'] || ($context['poller_id'] ?? $poller) !== $poller) {
			throw new RuntimeException('NOT_FOUND');
		}

		$key = $poller . ':' . (is_string($syslogdb_default) ? $syslogdb_default : '');

		try {
			$db    = syslog_api_database();
			$field = syslog_api_column('timeField', 'logtime');
			$rows  = syslog_api_rows("SELECT COUNT(*) AS pending,
				UNIX_TIMESTAMP(MIN($field)) AS oldest,
				(SELECT `value` FROM $db.syslog_status WHERE name = ?) AS last_end,
				(SELECT `value` FROM $db.syslog_status WHERE name = ?) AS processed,
				(SELECT `value` FROM $db.syslog_status WHERE name = ?) AS started,
				(SELECT `value` FROM $db.syslog_status WHERE name = ?) AS runtime
				FROM $db.syslog_incoming", ['last_end_time', 'last_record_count', 'last_start_time', 'polling_runtime_last']);

			if (!$rows) {
				throw new RuntimeException('UNAVAILABLE');
			}
		} catch (RuntimeException $error) {
			return ['poller_id' => $poller, 'status' => 'unavailable', 'pending' => null, 'messages_per_second'=>null,
				'oldest_seconds'   => null, 'last_end' => self::$last[$key] ?? null, 'processed' => null];
		}

		$row    = $rows[0];
		$end    = (int) $row['last_end'];
		$now    = time();
		$age    = $row['oldest'] !== null ? max(0, $now - (int) $row['oldest']) : null;
		$stale  = (int) read_config_option('syslog_stale_threshold') ?: SYSLOG_COLLECTOR_STALE_SECONDS;
		$status = !$end ? 'unknown' : (($now - $end > $stale || $age > $stale) ? 'delayed' : 'current');

		self::$last[$key] = $end ?: null;
		$runtime          = (float) $row['runtime'];

		if (!$runtime && !empty($row['started'])) {
			$runtime = $end - (int) $row['started'];
		}

		$processed = is_numeric($row['processed']) ? (int) $row['processed'] : null;

		return [
			'poller_id'           => $poller, 'status' => $status, 'pending' => (int) $row['pending'],
			'messages_per_second' => $end && $runtime > 0 && $processed !== null ? $processed / $runtime : null,
			'oldest_seconds'      => $age, 'last_end' => $end ?: null, 'processed' => $processed
		];
	}
}
