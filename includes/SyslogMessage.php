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

/**
 * Read stored messages for one Cacti device, as the Syslog tab would show them.
 *
 * Load the plugin's setup.php and call syslog_connect() first. Pass the user
 * ID of a real account: both methods check that it is enabled, holds the Syslog
 * User realm and may view the device, so the caller does not have to.
 *
 * Neither method throws for a problem a caller can meet. The result's $error is
 * null on success, or one of these codes:
 *
 * - invalid_request:    the device, time window or a filter is not usable
 * - access_denied:      the account is missing, disabled or has no Syslog User
 *                       realm, or Cacti authentication is off
 * - not_found:          the device does not exist or the user may not view it
 * - unresolved_device:  the device's hostname or description is empty, unknown
 *                       or used by another device, so messages cannot be matched
 *                       to it alone
 * - read_failed:        there is no Syslog connection, or a query failed; the
 *                       Cacti log has the details
 */
final class SyslogMessage {
	/** The severities a filter can name, with the priority_id stored for each. */
	public const SEVERITIES = [
		'emergency' => 0, 'alert' => 1, 'critical' => 2, 'error' => 3, 'warning' => 4,
		'notice'    => 5, 'info' => 6, 'debug' => 7, 'other' => 8
	];

	/** The most rows one search returns. */
	public const MAX_LIMIT = 500;

	/** FROM_UNIXTIME() returns NULL past 2038 on older servers, which would look like no messages. */
	private const MAX_TIME = 2147483647;

	/** Local times repeat when clocks go back. This many seconds is more than any such change. */
	private const CLOCK_MARGIN = 10800;

	/** The Unix time of a message. Unlike logtime, it never names two moments. */
	private const EPOCH = 'UNIX_TIMESTAMP(syslog.logtime)';

	/** A Unix time to compare with EPOCH. */
	private const TIME_VALUE = 'CAST(? AS DECIMAL(17, 6))';

	/**
	 * List messages, newest first.
	 *
	 * @param int                  $user_id   The account whose permissions apply
	 * @param int                  $device_id The Cacti device
	 * @param int                  $since     First Unix second to include
	 * @param int                  $until     First Unix second to leave out
	 * @param array<string, mixed> $filter    Any of:
	 *                                        - severity: list of SEVERITIES names
	 *                                        - program: exact program name
	 *                                        - facility_id: stored facility number
	 *                                        - removed: true reads removed messages instead
	 *                                        - grouped: true merges repeated messages
	 *                                        - limit: rows to return, 1 to 500, default 100
	 *                                        - cursor: next_cursor from the previous page
	 */
	public static function search(int $user_id, int $device_id, int $since, int $until, array $filter = []): SyslogMessageSearchResult {
		$limit   = $filter['limit'] ?? 100;
		$removed = $filter['removed'] ?? false;
		$grouped = $filter['grouped'] ?? false;
		$cursor  = $filter['cursor'] ?? null;
		unset($filter['limit'], $filter['grouped'], $filter['cursor']);

		if (!is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT || !is_bool($grouped)) {
			return new SyslogMessageSearchResult([], null, 'invalid_request');
		}

		if ($cursor !== null && (!is_string($cursor)
			|| !preg_match('/^(\d{1,20})@(\d{1,10}(?:\.\d{1,6})?)$/D', $cursor, $position))) {
			return new SyslogMessageSearchResult([], null, 'invalid_request');
		}

		$scope = self::scope($user_id, $device_id, $since, $until, $filter);

		if (is_string($scope)) {
			return new SyslogMessageSearchResult([], null, $scope);
		}

		[$from, $params] = $scope;

		$epoch = self::EPOCH;
		$value = self::TIME_VALUE;

		if ($grouped) {
			// A digest keeps messages apart that the column's collation treats as equal. Use the stored one
			// where there is one, so that the database does not hash and sort the text of every message.
			$digest = syslog_message_digest_ready($removed ? 'syslog_removed' : 'syslog')
				? "IF(syslog.message_digest = '', MD5(syslog.message), syslog.message_digest)"
				: 'MD5(syslog.message)';
			$epoch = "MAX($epoch)";
			$seq   = 'MIN(syslog.seq)';
			$order = 'epoch';
			$sql   = "SELECT MIN(h.host) AS host, MIN(syslog_programs.program) AS program, syslog.facility_id, syslog.priority_id,
				MIN(syslog.message) AS message, FROM_UNIXTIME($epoch) AS logtime, $epoch AS epoch, $seq AS seq, COUNT(*) AS occurrence_count
				$from
				GROUP BY syslog.host_id, syslog.program_id, $digest, syslog.facility_id, syslog.priority_id";
		} else {
			$seq   = 'syslog.seq';
			$order = 'syslog.logtime';
			$sql   = "SELECT h.host, syslog_programs.program, syslog.facility_id, syslog.priority_id,
				syslog.message, syslog.logtime, $epoch AS epoch, $seq AS seq, 1 AS occurrence_count
				$from";
		}

		if (isset($position)) {
			$sql .= ($grouped ? ' HAVING ' : ' AND ') . "($epoch < $value OR ($epoch = $value AND $seq < CAST(? AS UNSIGNED)))";
			array_push($params, $position[2], $position[2], $position[1]);

			if (!$grouped) {
				// Start at the cursor in the index instead of reading the earlier pages again.
				$sql .= ' AND syslog.logtime <= FROM_UNIXTIME(?)';
				$params[] = min(self::MAX_TIME, (int) $position[2] + self::CLOCK_MARGIN);
			}
		}

		// One extra row tells whether there is another page.
		$rows = syslog_db_fetch_assoc_prepared("$sql ORDER BY $order DESC, seq DESC LIMIT " . ($limit + 1), $params);

		if (!is_array($rows)) {
			return new SyslogMessageSearchResult([], null, 'read_failed');
		}

		$more     = count($rows) > $limit;
		$messages = [];

		foreach (array_slice($rows, 0, $limit) as $row) {
			$messages[] = [
				// A sequence is an unsigned BIGINT, which a PHP integer cannot always hold.
				'seq'              => (string) $row['seq'],
				'logtime'          => (string) $row['logtime'],
				'host'             => (string) $row['host'],
				'program'          => (string) $row['program'],
				'facility_id'      => (int) $row['facility_id'],
				'priority_id'      => (int) $row['priority_id'],
				'message'          => (string) $row['message'],
				'occurrence_count' => (int) $row['occurrence_count']
			];
		}

		return new SyslogMessageSearchResult($messages, $more ? $rows[$limit - 1]['seq'] . '@' . $rows[$limit - 1]['epoch'] : null);
	}

	/**
	 * Count the messages a search with the same arguments would page through.
	 * Repeated messages count each time, and there is no limit.
	 *
	 * @param int                  $user_id   The account whose permissions apply
	 * @param int                  $device_id The Cacti device
	 * @param int                  $since     First Unix second to include
	 * @param int                  $until     First Unix second to leave out
	 * @param array<string, mixed> $filter    severity, program, facility_id and removed, as for search()
	 */
	public static function count(int $user_id, int $device_id, int $since, int $until, array $filter = []): SyslogMessageCountResult {
		$scope = self::scope($user_id, $device_id, $since, $until, $filter);

		if (is_string($scope)) {
			return new SyslogMessageCountResult(null, $scope);
		}

		$rows = syslog_db_fetch_assoc_prepared("SELECT COUNT(*) AS total $scope[0]", $scope[1]);

		if (!is_array($rows) || !isset($rows[0]['total'])) {
			return new SyslogMessageCountResult(null, 'read_failed');
		}

		return new SyslogMessageCountResult((int) $rows[0]['total']);
	}

	/**
	 * Check the caller and build the one FROM and WHERE that both methods use.
	 *
	 * @param array<string, mixed> $filter
	 *
	 * @return array{string, list<int|string>}|string The SQL and its values, or an error code
	 */
	private static function scope(int $user_id, int $device_id, int $since, int $until, array $filter): array|string {
		global $syslog_cnn;

		if ($user_id < 1 || $device_id < 1 || $since < 0 || $since >= $until || $until > self::MAX_TIME
			|| array_diff_key($filter, ['severity' => 1, 'program' => 1, 'facility_id' => 1, 'removed' => 1])) {
			return 'invalid_request';
		}

		$removed = $filter['removed'] ?? false;
		$where   = '';
		$values  = [];

		if (!is_bool($removed)) {
			return 'invalid_request';
		}

		if (isset($filter['severity'])) {
			if (!is_array($filter['severity']) || !$filter['severity']) {
				return 'invalid_request';
			}

			foreach ($filter['severity'] as $name) {
				if (!is_string($name) || !isset(self::SEVERITIES[$name])) {
					return 'invalid_request';
				}

				$values[] = self::SEVERITIES[$name];
			}

			$where .= ' AND syslog.priority_id IN (' . implode(', ', array_fill(0, count($values), '?')) . ')';
		}

		if (isset($filter['program'])) {
			if (!is_string($filter['program'])) {
				return 'invalid_request';
			}

			$where .= ' AND syslog_programs.program = ?';
			$values[] = $filter['program'];
		}

		if (isset($filter['facility_id'])) {
			if (!is_int($filter['facility_id'])) {
				return 'invalid_request';
			}

			$where .= ' AND syslog.facility_id = ?';
			$values[] = $filter['facility_id'];
		}

		if (!self::isAllowed($user_id)) {
			return 'access_denied';
		}

		$names = self::deviceNames($user_id, $device_id);

		if (is_string($names)) {
			return $names;
		}

		// Without a connection the database functions would fall back to the Cacti database.
		if (!is_object($syslog_cnn)) {
			return 'read_failed';
		}

		// The exact test is on the Unix time, because local times repeat when clocks go back. The wider
		// test on the column itself is what lets the database use its index and skip partitions.
		return [
			syslog_message_source($removed, true) . '
			WHERE h.host IN (?, ?)
			AND syslog.logtime >= FROM_UNIXTIME(?) AND syslog.logtime <= FROM_UNIXTIME(?)
			AND ' . self::EPOCH . ' >= ' . self::TIME_VALUE . ' AND ' . self::EPOCH . ' < ' . self::TIME_VALUE . $where,
			[...$names, max(0, $since - self::CLOCK_MARGIN), min(self::MAX_TIME, $until + self::CLOCK_MARGIN), $since, $until, ...$values]
		];
	}

	/** Check for an enabled account that holds the Syslog User realm, directly or through a group. */
	private static function isAllowed(int $user_id): bool {
		if ((int) read_config_option('auth_method') === 0) {
			return false;
		}

		// Cacti keeps a disabled account's realms, so check the account too.
		if (!db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id = ? AND enabled = 'on'", [$user_id])) {
			return false;
		}

		// More than one realm can list the page, and a grant on any of them opens it.
		$realms = db_fetch_assoc_prepared("SELECT id FROM plugin_realms WHERE plugin = 'syslog' AND FIND_IN_SET('syslog.php', file)");

		foreach (is_array($realms) ? $realms : [] as $realm) {
			if (is_realm_allowed((int) $realm['id'] + 100, $user_id)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find the names Syslog can have stored for a device. The resolver may replace
	 * a hostname with the Cacti description, so either one has to be unique.
	 *
	 * @return array{string, string}|string The hostname and description, or an error code
	 */
	private static function deviceNames(int $user_id, int $device_id): array|string {
		if (!is_device_allowed($device_id, $user_id)) {
			return 'not_found';
		}

		$rows = db_fetch_assoc_prepared('SELECT h.hostname, h.description, EXISTS (
				SELECT 1 FROM host AS other
				WHERE other.id <> h.id AND (
					other.hostname IN (h.hostname, h.description)
					OR other.description IN (h.hostname, h.description)
				)
			) AS shared
			FROM host AS h
			WHERE h.id = ?', [$device_id]);

		if (!is_array($rows)) {
			return 'read_failed';
		}

		if (!$rows) {
			return 'not_found';
		}

		$names = [(string) $rows[0]['hostname'], (string) $rows[0]['description']];

		foreach ($names as $name) {
			$name = strtolower(trim($name));

			if ($rows[0]['shared'] || $name === '' || $name === 'unknown' || str_starts_with($name, 'unresolved-')) {
				return 'unresolved_device';
			}
		}

		return $names;
	}
}

/**
 * One page of messages from SyslogMessage::search().
 *
 * Each message has seq (a string of digits), logtime (in the time zone of the
 * Syslog database connection), host, program, facility_id, priority_id, message
 * and occurrence_count. In a grouped search, logtime is the latest and seq the
 * lowest of the group. The text is as received: escape it for where you show it.
 */
final class SyslogMessageSearchResult {
	/**
	 * @param list<array<string, int|string>> $messages    Empty when nothing matched or there is an error
	 * @param string|null                     $next_cursor Pass it as the cursor filter for the next page; null on the last page
	 * @param string|null                     $error       Null on success, or a code listed on SyslogMessage
	 */
	public function __construct(
		public array $messages,
		public ?string $next_cursor = null,
		public ?string $error = null
	) {
	}
}

/** The total from SyslogMessage::count(). */
final class SyslogMessageCountResult {
	/**
	 * @param int|null    $count Null when there is an error, so that a failed read is not taken for no messages
	 * @param string|null $error Null on success, or a code listed on SyslogMessage
	 */
	public function __construct(
		public ?int $count,
		public ?string $error = null
	) {
	}
}
