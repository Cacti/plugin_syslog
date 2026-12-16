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

final class SyslogMessageApi {
	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $filter
	 * @return array<string,mixed>
	 */
	public static function get(array $context,array $filter,string $sequence): array {
		if (!ctype_digit($sequence) || strlen($sequence) > 20) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		[$from,$params] = self::scope($context,$filter);
		$matches        = syslog_api_rows("SELECT m.seq,m.logtime,m.message,h.host,p.program,m.priority_id,m.facility_id
			$from AND m.seq=? LIMIT 2",[...$params, $sequence]);

		if (count($matches) !== 1) {
			throw new RuntimeException('NOT_FOUND');
		}

		return $matches[0];
	}

	private const LEVELS = [
		'emergency' => 0, 'alert' => 1, 'critical' => 2, 'error' => 3, 'warning' => 4,
		'notice'    => 5, 'info' => 6, 'debug' => 7, 'other' => 8
	];

	/**
	 * @param  array<string, mixed>            $context
	 * @param  array<string, mixed>            $filter
	 * @return array{string, list<mixed>, int}
	 */
	private static function scope(array $context, array $filter): array {
		$limit = $filter['limit'] ?? 100;
		$view  = $filter['view'] ?? 'main';
		$keys  = ['device_id', 'since', 'until', 'view', 'limit', 'severity', 'host', 'program', 'facility_id'];

		if (array_diff_key($filter, array_flip($keys))
			|| !is_int($filter['device_id'] ?? null)
			|| !is_int($filter['since'] ?? null) || !is_int($filter['until'] ?? null)
			|| $filter['since'] < 0 || $filter['since'] >= $filter['until']
			|| !is_int($limit) || $limit < 1 || $limit > 500
			|| !in_array($view, ['main', 'removed'], true)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$params = syslog_api_device($context, $filter['device_id']);
		$db     = syslog_api_database();
		$table  = $view === 'main' ? 'syslog' : 'syslog_removed';
		$sql    = " FROM $db.`$table` AS m
			INNER JOIN $db.syslog_hosts AS h ON h.host_id = m.host_id
			LEFT JOIN $db.syslog_programs AS p ON p.program_id = m.program_id
			WHERE h.host IN (?, ?) AND m.logtime >= FROM_UNIXTIME(?) AND m.logtime < FROM_UNIXTIME(?)";
		$params[] = $filter['since'];
		$params[] = $filter['until'];

		if (array_key_exists('severity', $filter)) {
			$levels = $filter['severity'];

			if (!is_array($levels) || !$levels || cacti_sizeof($levels) > 9) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$bindings = [];

			foreach ($levels as $level) {
				if (!is_string($level) || !isset(self::LEVELS[$level])) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}

				$bindings[] = '?';
				$params[]   = self::LEVELS[$level];
			}

			$sql .= ' AND m.priority_id IN (' . implode(',', $bindings) . ')';
		}

		foreach (['host' => 'h.host', 'program' => 'p.program', 'facility_id' => 'm.facility_id'] as $field => $column) {
			if (array_key_exists($field, $filter)) {
				$value = $filter[$field];

				if ($field === 'facility_id' ? !is_int($value) : !is_string($value)) {
					throw new InvalidArgumentException('INVALID_ARGUMENT');
				}

				$sql .= " AND $column = ?";
				$params[] = $value;
			}
		}

		return [$sql, $params, $limit];
	}

	/**
	 * @param  array<string, mixed> $context
	 * @param  array<string, mixed> $filter
	 * @return array<string, mixed>
	 */
	public static function search(array $context, array $filter): array {
		$grouped = $filter['grouped'] ?? false;
		$cursor  = $filter['cursor'] ?? null;
		unset($filter['grouped'], $filter['cursor']);
		[$from, $params, $limit] = self::scope($context, $filter);

		if (!is_bool($grouped)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$fields = 'h.host, p.program, m.facility_id, m.priority_id, m.message';
		$sql    = $grouped
			? "SELECT $fields, MAX(m.logtime) AS logtime, MIN(m.seq) AS seq, COUNT(*) AS occurrence_count
				$from GROUP BY m.host_id, m.program_id, MD5(m.message), $fields"
			: "SELECT $fields, m.logtime, m.seq $from";

		if ($cursor !== null) {
			if (!is_string($cursor['logtime'] ?? null) || !is_string($cursor['seq'] ?? null)
				|| !ctype_digit($cursor['seq']) || strlen($cursor['seq']) > 20
				|| !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(?:\.\d{1,6})?$/D', $cursor['logtime'])) {
				throw new InvalidArgumentException('INVALID_ARGUMENT');
			}

			$time = $grouped ? 'MAX(m.logtime)' : 'm.logtime';
			$seq  = $grouped ? 'MIN(m.seq)' : 'm.seq';
			$sql .= ($grouped ? ' HAVING ' : ' AND ') . "($time < ? OR ($time = ? AND $seq < CAST(? AS UNSIGNED)))";
			array_push($params, $cursor['logtime'], $cursor['logtime'], $cursor['seq']);
		}

		$rows = syslog_api_rows($sql . ' ORDER BY logtime DESC, seq DESC LIMIT ' . ($limit + 1), $params);
		$next = null;

		if (cacti_sizeof($rows) > $limit) {
			array_pop($rows);
			$last = $rows[$limit - 1];
			$next = ['logtime' => $last['logtime'], 'seq' => (string) $last['seq']];
		}

		return ['rows' => $rows, 'cursor' => $next, 'since' => $filter['since'], 'until' => $filter['until']];
	}

	/**
	 * Count original messages independently of page size and grouping.
	 *
	 * @param array<string, mixed> $context
	 * @param array<string, mixed> $filter
	 */
	public static function count(array $context, array $filter): int {
		[$from, $params] = self::scope($context, $filter);
		$rows            = syslog_api_rows("SELECT COUNT(*) AS total $from", $params);

		if (!$rows) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return (int) $rows[0]['total'];
	}

	/**
	 * @param  array<string, mixed>       $context
	 * @param  array<string, mixed>       $filter
	 * @return list<array<string, mixed>>
	 */
	public static function aggregate(array $context, array $filter, string $dimension): array {
		$column = match ($dimension) {
			'host'        => 'h.host',
			'program'     => 'p.program',
			'facility_id' => 'm.facility_id',
			'severity'    => 'm.priority_id',
			default       => throw new InvalidArgumentException('INVALID_ARGUMENT')
		};

		[$from, $params, $limit] = self::scope($context, $filter);

		return syslog_api_rows("SELECT $column AS bucket, COUNT(*) AS occurrence_count
			$from GROUP BY $column ORDER BY occurrence_count DESC, bucket ASC LIMIT $limit", $params);
	}
}
