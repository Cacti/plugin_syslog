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

require_once(__DIR__ . '/alarmmanager.php');

$syslog_query_builder = dirname(__DIR__) . '/lib/QueryBuilder.php';

if (file_exists($syslog_query_builder)) {
	require_once $syslog_query_builder;
}

/*
 * Collector health defaults for the Syslog Status tab.
 *
 * These live here rather than in syslog.php because syslog.php dispatches
 * to syslog_status() before execution would reach a define() placed further
 * down that file; functions are hoisted, constants are not (issue #491).
 */

/**
 * Default incoming-backlog age after which the collector looks stale.
 *
 * Matches the poller interval the Status tab refresh defaults to: one
 * missed processing run is worth a warning.
 */
if (!defined('SYSLOG_COLLECTOR_STALE_SECONDS')) {
	define('SYSLOG_COLLECTOR_STALE_SECONDS', 300);
}

/**
 * Default incoming-backlog count after which the collector looks backed up.
 *
 * A few thousand unprocessed messages is normal for a busy collector
 * between poller runs; far more than that suggests the processing path
 * has stopped keeping up.
 */
if (!defined('SYSLOG_COLLECTOR_BACKLOG_THRESHOLD')) {
	define('SYSLOG_COLLECTOR_BACKLOG_THRESHOLD', 10000);
}

/*
 * Load core's process helpers before the shims below. The function_exists()
 * guards only defer to core when lib/poller.php is already loaded; otherwise
 * a later include_once of lib/poller.php (e.g. from syslog_check_upgrade())
 * fatals with "Cannot redeclare cacti_process_still_running()".
 */
global $config;

if (!function_exists('cacti_process_still_running') && isset($config['base_path']) && file_exists($config['base_path'] . '/lib/poller.php')) {
	include_once($config['base_path'] . '/lib/poller.php');
}

/*
 * Compatibility shims for Cacti process helpers.
 *
 * cacti_process_still_running() and cacti_process_kill() were added to Cacti
 * core (lib/poller.php) after the 1.2.31 release and ship in 1.2.32+. This
 * plugin declares compat 1.2.23, so calling them unguarded fataled with
 * "Call to undefined function" on every current release and disabled the
 * plugin. Provide posix_kill() based fallbacks only when core does not supply
 * the helpers; on 1.2.32+ the native implementations are used. The fallbacks
 * mirror the native PID-range validation and procfs command-identity checks so
 * a reused or oversized PID is not mistaken for a live worker or signalled.
 */
if (!function_exists('syslog_compat_pid_is_valid')) {
	/**
	 * Validate a processes.pid value before narrowing it to the signed pid_t
	 * range used by posix_kill(). Mirrors Cacti core cacti_process_pid_is_valid()
	 * for releases that predate it: a positive, in-range integer only. An
	 * oversized value would otherwise reach the kernel as pid_t -1 and signal
	 * every process the poller user can reach.
	 *
	 * @param mixed $pid The PID value to validate.
	 *
	 * @return bool True when the value is a positive, in-range PID.
	 */
	function syslog_compat_pid_is_valid($pid) {
		if (!is_int($pid) && !is_float($pid) && !is_string($pid)) {
			return false;
		}

		$value = (string) $pid;

		if (!preg_match('/\A[0-9]+\z/', $value)) {
			return false;
		}

		$value = ltrim($value, '0');
		$value = $value === '' ? '0' : $value;
		$max   = PHP_OS_FAMILY === 'Windows' && PHP_INT_SIZE >= 8 ? '4294967295' : '2147483647';

		if (strlen($value) > strlen($max) || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
			return false;
		}

		return (int) $value > 0;
	}
}

if (!function_exists('syslog_compat_script_from_cmdline')) {
	/**
	 * Resolve the PHP script path from a NUL-delimited procfs cmdline.
	 *
	 * The first argument ending in .php identifies the running script; it is
	 * resolved through realpath() so two processes started with different
	 * relative paths to the same script still compare equal. Returns false when
	 * the cmdline carries no script argument (for example `php -r`).
	 *
	 * @param string $cmdline The raw /proc/<pid>/cmdline contents.
	 *
	 * @return string|false The resolved script path, or false when absent.
	 */
	function syslog_compat_script_from_cmdline($cmdline) {
		foreach (explode("\0", (string) $cmdline) as $argument) {
			if (preg_match('/\.php\z/i', $argument)) {
				$resolved = realpath($argument);

				return $resolved !== false ? $resolved : $argument;
			}
		}

		return false;
	}
}

if (!function_exists('syslog_compat_pid_identity_matches')) {
	/**
	 * Best-effort check that a live PID shares this caller's command identity,
	 * using procfs cmdline. A dead worker's PID can be reused by an unrelated
	 * process, so bare liveness alone would misreport it as a live worker.
	 *
	 * @param int           $pid    The live PID to compare against the current process.
	 * @param callable|null $reader Optional cmdline reader keyed by PID; defaults to
	 *                              reading /proc/<pid>/cmdline. Injected by tests.
	 *
	 * @return bool|null True/false when identity can be established, null when
	 *                   it cannot (the caller then falls back to bare liveness).
	 */
	function syslog_compat_pid_identity_matches($pid, $reader = null) {
		$pid = (int) $pid;

		if ($pid === getmypid()) {
			return true;
		}

		if ($reader === null) {
			$reader = static function ($target) {
				return @file_get_contents('/proc/' . $target . '/cmdline');
			};
		}

		$self  = $reader(getmypid());
		$other = $reader($pid);

		if ($self === false || $self === '' || $other === false || $other === '') {
			return null;
		}

		$mine   = syslog_compat_script_from_cmdline($self);
		$theirs = syslog_compat_script_from_cmdline($other);

		if ($mine === false || $theirs === false) {
			return null;
		}

		return hash_equals($mine, $theirs);
	}
}

if (!function_exists('cacti_process_still_running')) {
	/**
	 * Determine whether a registered worker PID is still alive and shares this
	 * caller's command identity.
	 *
	 * @param int $pid The PID recorded in the processes table.
	 *
	 * @return bool True when the PID is live, false otherwise.
	 */
	function cacti_process_still_running($pid) {
		if (!syslog_compat_pid_is_valid($pid) || !function_exists('posix_kill')) {
			return false;
		}

		$pid = (int) $pid;

		if (!posix_kill($pid, 0)) {
			return false;
		}

		// A reused PID can belong to an unrelated process. Prefer a command
		// identity match through procfs and fall back to bare liveness only
		// when that identity cannot be determined.
		$identity = syslog_compat_pid_identity_matches($pid);

		if ($identity !== null) {
			return $identity;
		}

		return posix_kill($pid, 0);
	}
}

if (!function_exists('cacti_process_kill')) {
	/**
	 * Send a signal to a worker PID owned by this plugin.
	 *
	 * @param int $pid    The PID to signal.
	 * @param int $signal The signal to send, defaulting to SIGTERM.
	 *
	 * @return bool True when the signal was delivered, false otherwise.
	 */
	function cacti_process_kill($pid, $signal = SIGTERM) {
		// Reject out-of-range PIDs (which posix_kill() would narrow to pid_t -1,
		// signalling every reachable process) and PID 1 before signalling.
		if (!syslog_compat_pid_is_valid($pid) || (int) $pid === 1 || !function_exists('posix_kill')) {
			return false;
		}

		return posix_kill((int) $pid, $signal);
	}
}

/**
 * Allowlisted fields and operators shared by validation and the builder.
 *
 * @return array<string, string> Map of field names to display labels.
 */
function syslog_search_fields(): array {
	return ['message' => 'Message', 'host' => 'Host', 'program' => 'Program',
		'facility'       => 'Facility', 'priority' => 'Priority', 'logtime' => 'Date',
		'seq'            => 'Sequence', 'host_id' => 'Host ID', 'program_id' => 'Program ID',
		'facility_id'    => 'Facility ID', 'priority_id' => 'Priority ID'];
}

/**
 * Database-backed values used by query-builder dropdowns.
 *
 * Facilities and priorities are small, fixed enumerations, so they are safe to
 * preload as full dropdown choices. Programs are intentionally excluded: a busy
 * collector can accumulate an effectively unbounded number of distinct program
 * names, and eagerly loading them all here built a very large choice array that
 * could exhaust the PHP memory limit and fatal (HTTP 503) when rendering the
 * Alert, Removal, and Dashboard editors. The program and program_id fields
 * resolve through the bounded AJAX suggestion endpoint (syslog_search_suggestions)
 * instead, so they never need to be materialized up front.
 *
 * @return array<string, array<int, array<int, string>>> Map of field names to choice arrays.
 */
function syslog_search_choices(): array {
	global $syslogdb_default;
	$choices = [];

	foreach (['facility' => 'syslog_facilities', 'priority' => 'syslog_priorities'] as $field => $table) {
		$choices[$field]         = [];
		$choices[$field . '_id'] = [];

		$records = syslog_db_fetch_assoc("SELECT {$field}_id AS id, $field AS name FROM `$syslogdb_default`.`$table` ORDER BY $field");

		if (!is_array($records)) {
			continue;
		}

		foreach ($records as $record) {
			$choices[$field . '_id'][] = [(string) $record['id'], $record['name'] . ' (' . $record['id'] . ')'];
			$choices[$field][]         = [$record['name'], $record['name']];
		}
	}

	return $choices;
}

/**
 * Bounded suggestions; message/sequence suggestions sample recent records.
 *
 * @param string $field   The field to get suggestions for.
 * @param string $term    The search term.
 * @param string $tab     The current tab.
 * @param string $removal The removal flag.
 *
 * @return array<int, array{value: string, label: string}> Array of suggestion objects.
 */
function syslog_search_suggestions(string $field, string $term, string $tab, string $removal): array {
	global $syslogdb_default;

	if (!isset(syslog_search_fields()[$field]) || $field === 'logtime' || strlen($term) > 1024) {
		return [];
	}
	$pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
	$base    = substr($field, -3) === '_id' ? substr($field, 0, -3) : $field;
	$tables  = ['host' => 'syslog_hosts', 'program' => 'syslog_programs', 'facility' => 'syslog_facilities', 'priority' => 'syslog_priorities'];

	if (isset($tables[$base]) && !($base === 'host' && $tab === 'alerts')) {
		$table   = $tables[$base];
		$records = syslog_db_fetch_assoc_prepared("SELECT $field AS value, $base AS label
			FROM `$syslogdb_default`.`$table`
			WHERE $base LIKE ? ESCAPE '!' OR CAST($field AS CHAR) LIKE ? ESCAPE '!'
			ORDER BY $base LIMIT 30", [$pattern, $pattern]);
	} else {
		if (!in_array($field, ['message', 'seq', 'host'], true)) {
			return [];
		}
		$column  = $field === 'message' && $tab === 'alerts' ? 'logmsg' : $field;
		$tables  = $tab   === 'alerts' ? ['syslog_logs'] : ($removal === '1' ? ['syslog', 'syslog_removed'] : [$removal === '-1' ? 'syslog' : 'syslog_removed']);
		$queries = [];

		foreach ($tables as $table) {
			$queries[] = "SELECT $column AS value FROM (SELECT $column FROM `$syslogdb_default`.`$table` ORDER BY seq DESC LIMIT 1000) AS recent_$table";
		}
		$records = syslog_db_fetch_assoc_prepared('SELECT DISTINCT value, value AS label FROM (' . implode(' UNION ALL ', $queries) . ") AS suggestions WHERE value LIKE ? ESCAPE '!' ORDER BY value LIMIT 30", [$pattern]);
	}

	return array_map(function ($record) {
		return ['value' => (string) $record['value'], 'label' => (string) $record['label']];
	}, $records);
}

/**
 * Get available search operators for a field.
 *
 * @param string $field The field name.
 *
 * @return array<int, string> Array of operator strings.
 */
function syslog_search_operators(string $field): array {
	if ($field === 'logtime') {
		return ['=', '!=', '>', '>=', '<', '<=', 'last', 'during'];
	}

	return $field === 'seq' || substr($field, -3) === '_id' || $field === 'logtime'
		? ['=', '!=', '>', '>=', '<', '<='] : ['contains', '=', '!=', 'like'];
}

/**
 * The date presets of the logtime operators, aligned with Cacti's timespan
 * selector: 'last' holds the rolling spans ("In the last"), 'during' the
 * calendar spans ("In the range").
 *
 * @return array{last: array<string, string>, during: array<string, string>} Preset values and labels.
 */
function syslog_search_time_presets(): array {
	return [
		'last' => [
			'1800'     => __('%d minutes', 30, 'syslog'),
			'3600'     => __('%d hour', 1, 'syslog'),
			'7200'     => __('%d hours', 2, 'syslog'),
			'14400'    => __('%d hours', 4, 'syslog'),
			'21600'    => __('%d hours', 6, 'syslog'),
			'43200'    => __('%d hours', 12, 'syslog'),
			'86400'    => __('%d day', 1, 'syslog'),
			'172800'   => __('%d days', 2, 'syslog'),
			'259200'   => __('%d days', 3, 'syslog'),
			'345600'   => __('%d days', 4, 'syslog'),
			'604800'   => __('%d week', 1, 'syslog'),
			'1209600'  => __('%d weeks', 2, 'syslog'),
			'2592000'  => __('%d days', 30, 'syslog'),
			'1months'  => __('%d month', 1, 'syslog'),
			'2months'  => __('%d months', 2, 'syslog'),
			'3months'  => __('%d months', 3, 'syslog'),
			'4months'  => __('%d months', 4, 'syslog'),
			'6months'  => __('%d months', 6, 'syslog'),
			'1years'   => __('%d year', 1, 'syslog'),
			'2years'   => __('%d years', 2, 'syslog')
		],
		'during' => [
			'day_shift'      => __('Day Shift', 'syslog'),
			'this_day'       => __('This Day', 'syslog'),
			'this_week'      => __('This Week', 'syslog'),
			'this_month'     => __('This Month', 'syslog'),
			'this_year'      => __('This Year', 'syslog'),
			'previous_day'   => __('Previous Day', 'syslog'),
			'previous_week'  => __('Previous Week', 'syslog'),
			'previous_month' => __('Previous Month', 'syslog'),
			'previous_year'  => __('Previous Year', 'syslog')
		]
	];
}

/**
 * The SQL condition for a logtime preset, relative to the database clock like
 * the rest of the search. Calendar spans honor Cacti's First Day of the Week
 * and Day Shift settings.
 *
 * @param string $operator 'last' or 'during'.
 * @param string $value    A preset value of that operator.
 * @param int|null $now    Freeze relative ranges at this Unix timestamp.
 *
 * @return string The condition on syslog.logtime.
 *
 * @throws InvalidArgumentException When the preset is unknown.
 */
function syslog_search_time_sql(string $operator, string $value, ?int $now = null): string {
	$presets = syslog_search_time_presets();
	$clock = $now === null ? 'NOW()' : 'FROM_UNIXTIME(' . $now . ')';
	$today = $now === null ? 'CURDATE()' : 'DATE(' . $clock . ')';

	if (!isset($presets[$operator][$value])) {
		throw new InvalidArgumentException('Invalid date preset.');
	}

	if ($operator === 'last') {
		if (preg_match('/^(\d+)(months|years)$/', $value, $match)) {
			$interval = (int) $match[1] . ($match[2] === 'months' ? ' MONTH' : ' YEAR');
		} else {
			$interval = (int) $value . ' SECOND';
		}

		return '(syslog.logtime BETWEEN DATE_SUB(' . $clock . ', INTERVAL ' . $interval . ') AND ' . $clock . ')';
	}

	// Days counted back from today to the configured first day of the week (0 = Sunday).
	$first = function_exists('read_user_setting') ? (int) read_user_setting('first_weekdayid', 1) : 1;
	$week  = 'DATE_SUB(' . $today . ', INTERVAL (WEEKDAY(' . $today . ') + ' . (8 - max(0, min(6, $first))) . ') % 7 DAY)';
	$month = "CAST(DATE_FORMAT($today, '%Y-%m-01') AS DATE)";
	$year  = 'MAKEDATE(YEAR(' . $today . '), 1)';

	if ($value === 'day_shift') {
		$minutes = function (string $setting, string $default): int {
			$time = function_exists('read_user_setting') ? (string) read_user_setting($setting, $default) : $default;
			$time = preg_match('/^([01]?\d|2[0-3]):([0-5]\d)/', $time, $match) ? $match : explode(':', '0:' . $default);

			return (int) $time[1] * 60 + (int) $time[2];
		};

		$range = [
			$today . ' + INTERVAL ' . $minutes('day_shift_start', '07:00') . ' MINUTE',
			$today . ' + INTERVAL ' . $minutes('day_shift_end', '18:00') . ' MINUTE'
		];
	} else {
		[$when, $unit] = explode('_', $value);
		$start         = ['day' => $today, 'week' => $week, 'month' => $month, 'year' => $year][$unit];
		$step          = ' INTERVAL 1 ' . strtoupper($unit);
		$range         = $when === 'this' ? [$start, $start . ' +' . $step] : [$start . ' -' . $step, $start];
	}

	return '(syslog.logtime >= ' . $range[0] . ' AND syslog.logtime < ' . $range[1] . ')';
}

/**
 * Parse literal message searches. Uppercase operators bind NOT, AND, then OR.
 *
 * @param string $input The search input string.
 *
 * @return array<int|string, mixed>|null The parsed search tree, or null if empty.
 *
 * @throws InvalidArgumentException When the search is too long, too complex, or malformed.
 */
function syslog_parse_logical_search(string $input): ?array {
	if (strlen($input) > 8192) {
		throw new InvalidArgumentException('Search is too long (maximum 8192 bytes).');
	}

	$tokens = [];
	$length = strlen($input);

	for ($i = 0; $i < $length;) {
		if (ctype_space($input[$i])) {
			$i++;

			continue;
		}

		if (preg_match('/\G([a-z_]+)\s+(contains|like|last|during|regex|!=|>=|<=|=|>|<)\s+(?=")/', $input, $match, 0, $i)) {
			if (!isset(syslog_search_fields()[$match[1]]) || !in_array($match[2], syslog_search_operators($match[1]), true)) {
				throw new InvalidArgumentException('Invalid field or operator.');
			}
			$tokens[] = ['field', $match[1], $match[2]];
			$i += strlen($match[0]);

			continue;
		}

		if ($input[$i] == '(' || $input[$i] == ')') {
			$tokens[] = [$input[$i++], ''];
		} elseif ($input[$i] == '"') {
			$value  = '';
			$closed = false;

			for ($i++; $i < $length; $i++) {
				if ($input[$i] == '"') {
					$i++;
					$closed = true;

					break;
				}

				if ($input[$i] == '\\' && $i + 1 < $length && ($input[$i + 1] == '"' || $input[$i + 1] == '\\')) {
					$i++;
				}
				$value .= $input[$i];
			}

			if (!$closed || $value === '') {
				throw new InvalidArgumentException('Use a nonempty phrase with a closing double quote.');
			}
			$tokens[] = ['term', $value];
		} elseif (preg_match('/\G(AND|OR|NOT)(?=\s|[()"]|$)/', $input, $match, 0, $i)) {
			$tokens[] = [$match[1], ''];
			$i += strlen($match[1]);
		} else {
			$start = $i++;

			while ($i < $length && strpos('()"', $input[$i]) === false) {
				if (ctype_space($input[$i - 1]) && preg_match('/\G(AND|OR|NOT)(?=\s|[()"]|$)/', $input, $match, 0, $i)) {
					break;
				}
				$i++;
			}
			$tokens[] = ['term', trim(substr($input, $start, $i - $start))];
		}
	}

	if (!$tokens) {
		return null;
	}

	if (count($tokens) > 256) {
		throw new InvalidArgumentException('Search is too complex (maximum 256 tokens).');
	}
	$position = 0;
	$parse    = function ($minimum = 0, $depth = 0) use (&$parse, &$position, $tokens) {
		if ($depth > 32) {
			throw new InvalidArgumentException('Search nesting is too deep (maximum 32 levels).');
		}
		/** @var array<int, string> $token A token: ['field', name, operator], ['term', value], ['NOT'|'AND'|'OR'|'('|')', '']. */
		$token = $tokens[$position++] ?? ['', ''];

		if ($token[0] == 'NOT') {
			$node = ['NOT', $parse(3, $depth + 1)];
		} elseif ($token[0] == '(') {
			$node = $parse(0, $depth + 1);

			if (($tokens[$position++][0] ?? '') != ')') {
				throw new InvalidArgumentException('Expected a closing parenthesis.');
			}
		} elseif ($token[0] == 'field') {
			$value = $tokens[$position++] ?? [];

			if (($value[0] ?? '') !== 'term') {
				throw new InvalidArgumentException('Expected a quoted field value.');
			}

			if (($token[1] === 'seq' || substr($token[1], -3) === '_id') && !ctype_digit($value[1])) {
				throw new InvalidArgumentException('IDs must be nonnegative integers.');
			}

			if (in_array($token[2], ['last', 'during'], true) && !isset(syslog_search_time_presets()[$token[2]][$value[1]])) {
				throw new InvalidArgumentException('Invalid date preset.');
			}

			if ($token[1] === 'logtime' && !in_array($token[2], ['last', 'during'], true) && (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value[1]) || strtotime($value[1]) === false)) {
				throw new InvalidArgumentException('Use a date in YYYY-MM-DD HH:MM:SS format.');
			}
			$node = ['predicate', $token[1], $token[2], $value[1]];
		} elseif ($token[0] == 'term') {
			$node = $token;
		} else {
			throw new InvalidArgumentException('Expected a search term, NOT, or an opening parenthesis.');
		}

		while (isset($tokens[$position])) {
			$operator   = $tokens[$position][0];
			$precedence = ['OR' => 1, 'AND' => 2][$operator] ?? 0;

			if (!$precedence || $precedence < $minimum) {
				break;
			}
			$position++;
			$node = [$operator, $node, $parse($precedence + 1, $depth + 1)];
		}

		return $node;
	};
	$tree = $parse();

	if ($position != count($tokens)) {
		throw new InvalidArgumentException('Expected AND or OR between terms, or found an extra closing parenthesis.');
	}

	return $tree;
}

/**
 * LOCATE treats wildcard and regex characters literally and uses column collation.
 *
 * @param array<int|string, mixed>|null $tree   The parsed search tree.
 * @param string                        $column The column name ('message' or 'logmsg').
 * @param int|null                      $now    Freeze relative ranges at this Unix timestamp.
 *
 * @return string The SQL WHERE clause fragment.
 *
 * @throws InvalidArgumentException When the tree or column is invalid.
 */
function syslog_logical_search_sql(?array $tree, string $column, ?int $now = null): string {
	if (!in_array($column, ['message', 'logmsg'], true)) {
		throw new InvalidArgumentException('Invalid message column.');
	}

	if ($tree === null) {
		return '';
	}

	if ($tree[0] === 'predicate') {
		global $syslogdb_default;
		[, $field, $operator, $value] = $tree;

		if (!isset(syslog_search_fields()[$field]) || !in_array($operator, syslog_search_operators($field), true)) {
			throw new InvalidArgumentException('Invalid field or operator.');
		}

		if ($field === 'host_id' && $column === 'logmsg') {
			throw new InvalidArgumentException('Host ID is only available for system logs.');
		}

		if ($operator === 'last' || $operator === 'during') {
			return syslog_search_time_sql($operator, (string) $value, $now);
		}
		$target = $field === 'message' ? $column : 'syslog.' . $field;

		if (in_array($field, ['host', 'program', 'facility', 'priority'], true)) {
			if ($field === 'host' && $column === 'logmsg') {
				$target = 'syslog.host';
			} else {
				$table  = ['host' => 'syslog_hosts', 'program' => 'syslog_programs', 'facility' => 'syslog_facilities', 'priority' => 'syslog_priorities'][$field];
				$target = "(SELECT search_lookup.$field FROM `$syslogdb_default`.`$table` AS search_lookup WHERE search_lookup.{$field}_id = syslog.{$field}_id)";
			}
		}

		if ($operator === 'contains') {
			return '(LOCATE(' . db_qstr($value) . ', ' . $target . ') > 0)';
		}
		$operator = ['like' => 'LIKE'][$operator] ?? $operator;

		return '(' . $target . ' ' . $operator . ' ' . db_qstr($value) . ')';
	}

	if ($tree[0] == 'term') {
		return '(LOCATE(' . db_qstr($tree[1]) . ', ' . $column . ') > 0)';
	}

	if ($tree[0] == 'NOT') {
		return '(NOT ' . syslog_logical_search_sql($tree[1], $column, $now) . ')';
	}

	return '(' . syslog_logical_search_sql($tree[1], $column, $now) . ' ' . $tree[0] . ' ' . syslog_logical_search_sql($tree[2], $column, $now) . ')';
}

/**
 * Extract positive terms from a parsed search tree.
 *
 * @param array<int|string, mixed>|null $tree     The parsed search tree.
 * @param bool                          $negative Whether to extract negative terms.
 *
 * @return array<int, string> Array of search terms.
 */
function syslog_logical_positive_terms(?array $tree, bool $negative = false): array {
	if ($tree === null) {
		return [];
	}

	if ($tree[0] === 'predicate') {
		return !$negative && $tree[1] === 'message' && in_array($tree[2], ['contains', '='], true) ? [$tree[3]] : [];
	}

	if ($tree[0] == 'term') {
		return $negative ? [] : [$tree[1]];
	}

	if ($tree[0] == 'NOT') {
		return syslog_logical_positive_terms($tree[1], !$negative);
	}

	return array_merge(syslog_logical_positive_terms($tree[1], $negative), syslog_logical_positive_terms($tree[2], $negative));
}

/**
 * Remove the date clause the page entry logic appends to a search, so saved
 * searches stay dynamic (dates are re-derived each time one is applied).
 *
 * @param string $search The search string.
 * @param mixed  $date1  The start date.
 * @param mixed  $date2  The end date.
 *
 * @return string The search string with auto dates removed.
 */
function syslog_strip_auto_dates(string $search, $date1, $date2): string {
	$d1     = str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $date1);
	$d2     = str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $date2);
	$suffix = 'logtime >= "' . $d1 . '" AND logtime <= "' . $d2 . '"';

	if (substr($search, -strlen($suffix)) === $suffix) {
		$search = substr($search, 0, -strlen($suffix));

		if (substr($search, -5) === ' AND ') {
			$search = substr($search, 0, -5);
		}
	}

	return $search;
}

/**
 * Check a Syslog realm by its Cacti-assigned ID, not a filename mapping.
 *
 * @param string $display The realm's display name.
 *
 * @return bool Whether the current user has permission.
 */
function syslog_realm_allowed(string $display): bool {
	static $realms = [];

	if (empty($realms[$display])) {
		$realms[$display] = db_fetch_assoc_prepared(
			'SELECT id FROM plugin_realms WHERE plugin = ? AND display = ?',
			['syslog', $display]
		);
	}

	foreach (is_array($realms[$display]) ? $realms[$display] : [] as $realm) {
		if (is_realm_allowed((int) $realm['id'] + 100)) {
			return true;
		}
	}

	return false;
}

/**
 * Permission to make saved searches global and to manage other users' global searches.
 *
 * @return bool True if the user has admin permission.
 */
function syslog_saved_search_admin(): bool {
	return syslog_realm_allowed('Syslog Administration');
}

/**
 * Permission to share saved searches with all syslog users.
 *
 * @return bool True if the user has share permission.
 */
function syslog_saved_search_share(): bool {
	return syslog_saved_search_admin() || syslog_realm_allowed('Share Saved Templates');
}

/**
 * The user setting that holds a log view tab's default saved search.
 *
 * @param string $tab The log view tab.
 *
 * @return string The setting name.
 */
function syslog_saved_search_default_setting(string $tab): string {
	return 'syslog_default_search_' . ($tab === 'alerts' ? 'alerts' : 'syslog');
}

/**
 * Make a saved search the user's default for a tab, or stop it being the
 * default. The default is applied when the tab is entered while no search is
 * active in the session.
 *
 * @param int    $id      The saved search id.
 * @param bool   $default Whether it becomes the default.
 * @param string $tab     The log view tab.
 *
 * @return void
 */
function syslog_saved_search_set_default(int $id, bool $default, string $tab): void {
	$setting = syslog_saved_search_default_setting($tab);

	if ($default) {
		set_user_setting($setting, $id);
	} elseif ((int) read_user_setting($setting, 0, true) === $id) {
		set_user_setting($setting, 0);
	}
}

/**
 * Stop a deleted saved search being the default of either log view tab;
 * saved searches are selectable from both.
 *
 * @param int $id The saved search id.
 *
 * @return void
 */
function syslog_saved_search_clear_default(int $id): void {
	foreach (['syslog', 'alerts'] as $tab) {
		syslog_saved_search_set_default($id, false, $tab);
	}
}

/**
 * Permission to manage all dashboards, including other users' shared dashboards.
 *
 * @return bool True if the user has dashboard admin permission.
 */
function syslog_dashboard_admin(): bool {
	return syslog_realm_allowed('Syslog Administration');
}

/**
 * Permission to share dashboards with all syslog users.
 *
 * @return bool True if the user has dashboard share permission.
 */
function syslog_dashboard_share(): bool {
	return syslog_dashboard_admin() || syslog_realm_allowed('Share Dashboards');
}

/**
 * The whitelisted share table and item column per shareable item kind.
 *
 * @param string $item The item kind ('dashboard' or 'saved_search').
 *
 * @return array<int, string>|null [table, column], or null for an unknown kind.
 */
function syslog_share_table(string $item): ?array {
	$tables = [
		'dashboard'    => ['syslog_dashboards_perm', 'dashboard_id'],
		'saved_search' => ['syslog_saved_searches_perm', 'search_id']
	];

	return isset($tables[$item]) ? $tables[$item] : null;
}

/**
 * Cacti group ids the session user is a member of, or the given user.
 *
 * @param int $user_id The user ID, or 0 for the current session user.
 *
 * @return array<int, int> Array of group IDs.
 */
function syslog_user_group_ids(int $user_id = 0): array {
	if ($user_id === 0) {
		$user_id = isset($_SESSION['sess_user_id']) ? (int) $_SESSION['sess_user_id'] : 0;
	}

	if ($user_id <= 0) {
		return [];
	}

	$groups = db_fetch_assoc_prepared('SELECT group_id
		FROM user_auth_group_members
		WHERE user_id = ?',
		[$user_id]);

	if (!is_array($groups) || !cacti_sizeof($groups)) {
		return [];
	}

	$ids = [];

	foreach ($groups as $group) {
		$ids[] = (int) $group['group_id'];
	}

	return $ids;
}

/**
 * Ids of one shareable item kind granted to the current user or one of
 * their groups, plus anything granted to everyone through an 'all' row.
 * Returns [] outside a session or when nothing is granted.
 *
 * @param string $item The item kind.
 *
 * @return array<int, int> Array of item IDs granted to the user.
 */
function syslog_shared_item_ids(string $item): array {
	global $syslogdb_default;

	static $cache = [];

	$user_id = isset($_SESSION['sess_user_id']) ? (int) $_SESSION['sess_user_id'] : 0;

	if ($user_id <= 0) {
		return [];
	}

	if (isset($cache[$item])) {
		return $cache[$item];
	}

	$share_table = syslog_share_table($item);

	if ($share_table === null) {
		return [];
	}

	[$table, $column] = $share_table;

	$group_ids = syslog_user_group_ids($user_id);

	$sql = "SELECT $column AS id
		FROM `$syslogdb_default`.`$table`
		WHERE (type = 'user' AND item_id = ?) OR type = 'all'";
	$params = [$user_id];

	if (cacti_sizeof($group_ids)) {
		$sql .= " OR (type = 'group' AND item_id IN (" . implode(',', array_fill(0, cacti_sizeof($group_ids), '?')) . '))';

		foreach ($group_ids as $group_id) {
			$params[] = $group_id;
		}
	}

	$rows = syslog_db_fetch_assoc_prepared($sql, $params);

	$ids = [];

	if (cacti_sizeof($rows)) {
		foreach ($rows as $row) {
			if (isset($row['id']) && (int) $row['id'] > 0) {
				$ids[] = (int) $row['id'];
			}
		}
	}

	$cache[$item] = $ids;

	return $ids;
}

/**
 * Current grants on one item, shaped for the drop_multi form fields.
 *
 * @param string $item    The item kind.
 * @param int    $item_id The item ID.
 *
 * @return array{users: array<int, array{id: string|int}>, groups: array<int, array{id: string|int}>}
 */
function syslog_fetch_item_shares(string $item, int $item_id): array {
	global $syslogdb_default;

	$shares = ['users' => [], 'groups' => []];

	$share_table = syslog_share_table($item);

	if ($share_table === null || (int) $item_id <= 0) {
		return $shares;
	}

	[$table, $column] = $share_table;

	$rows = syslog_db_fetch_assoc_prepared("SELECT type, item_id
		FROM `$syslogdb_default`.`$table`
		WHERE $column = ?",
		[(int) $item_id]);

	if (cacti_sizeof($rows)) {
		foreach ($rows as $row) {
			if ($row['type'] === 'all') {
				// The 'all' grant shows in both selects of the admin forms.
				$shares['users'][]  = ['id' => 'all'];
				$shares['groups'][] = ['id' => 'all'];
			} else {
				$key = $row['type'] === 'group' ? 'groups' : 'users';

				$shares[$key][] = ['id' => (int) $row['item_id']];
			}
		}
	}

	return $shares;
}

/**
 * Normalize a posted multiselect of user or group ids to unique integers, allowing the 'all' sentinel.
 *
 * @param string $name The request variable name.
 *
 * @return array<int, string|int> Array of IDs with 'all' sentinel allowed.
 */
function syslog_parse_share_ids(string $name): array {
	if (!isset_request_var($name)) {
		return [];
	}

	$raw = get_nfilter_request_var($name);

	if (!is_array($raw)) {
		return [];
	}

	$ids = [];

	foreach ($raw as $id) {
		if ($id === 'all') {
			$ids[] = 'all';
		} elseif ((int) $id > 0) {
			$ids[] = (int) $id;
		}
	}

	return array_values(array_unique($ids));
}

/**
 * Replace the user and group share rows of one item. Unknown ids are kept;
 * they simply never match a real user or group. The 'all' sentinel grants
 * the item to every signed-in user with a single row (item_id 0).
 *
 * @param string            $item    The item kind.
 * @param int               $item_id The item ID.
 * @param array<int|string> $users   Array of user IDs or 'all'.
 * @param array<int|string> $groups  Array of group IDs or 'all'.
 *
 * @return void
 */
function syslog_save_item_shares(string $item, int $item_id, array $users, array $groups): void {
	global $syslogdb_default;

	$share_table = syslog_share_table($item);

	if ($share_table === null || (int) $item_id <= 0) {
		return;
	}

	[$table, $column] = $share_table;

	syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`$table`
		WHERE $column = ?",
		[(int) $item_id]);

	// Duplicates would collide with the composite primary key.
	$users  = array_unique(array_map('strval', $users));
	$groups = array_unique(array_map('strval', $groups));

	$grants = [];

	if (in_array('all', $users, true) || in_array('all', $groups, true)) {
		$grants[] = [(int) $item_id, 'all', 0];
	}

	foreach ($users as $user_id) {
		if ((int) $user_id > 0) {
			$grants[] = [(int) $item_id, 'user', (int) $user_id];
		}
	}

	foreach ($groups as $group_id) {
		if ((int) $group_id > 0) {
			$grants[] = [(int) $item_id, 'group', (int) $group_id];
		}
	}

	foreach ($grants as $grant) {
		syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`$table`
			($column, type, item_id)
			VALUES (?, ?, ?)",
			$grant);
	}
}

/**
 * Format a message value with highlighted search terms.
 *
 * @param string $value  The message value.
 * @param string $filter The filter settings.
 * @param string $href   Optional link href.
 *
 * @return string The formatted HTML output.
 */
function syslog_message_filter_value(string $value, string $filter, string $href = ''): string {
	if (get_request_var('search_mode') != 'logical') {
		return filter_value($value, $filter, $href);
	}
	$terms = syslog_logical_positive_terms($GLOBALS['syslog_search_tree'] ?? null);
	usort($terms, function ($a, $b) { return strlen($b) - strlen($a); });
	$pattern = $terms ? '~(' . implode('|', array_map(function ($term) { return preg_quote($term, '~'); }, $terms)) . ')~iu' : '';
	$parts   = $pattern ? preg_split($pattern, $value, -1, PREG_SPLIT_DELIM_CAPTURE) : [$value];

	if ($parts === false) {
		$parts = [$value];
	}
	$output = '';

	foreach ($parts as $index => $part) {
		$escaped = htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$output .= $index % 2 ? '<span class="filteredValue">' . $escaped . '</span>' : $escaped;
	}

	return $href === '' ? $output : '<a class="linkEditMain" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $output . '</a>';
}

/**
 * Apply a bulk action to selected items.
 *
 * @param array<int, mixed>|false   $selected_items Array of selected item IDs, or false.
 * @param string                    $drp_action     The selected action.
 * @param array<int|string, string> $action_map     Map of actions to function names.
 * @param string                    $export_action  Optional export action name.
 * @param string                    $export_items   Optional export items config.
 *
 * @return void
 */
function syslog_apply_selected_items_action($selected_items, string $drp_action, array $action_map, string $export_action = '', string $export_items = ''): void {
	if ($selected_items != false) {
		if (isset($action_map[$drp_action])) {
			$action_function = $action_map[$drp_action];

			if (function_exists($action_function)) {
				foreach ($selected_items as $selected_item) {
					$action_function($selected_item);
				}
			} else {
				cacti_log("SYSLOG ERROR: Bulk action function '$action_function' not found.", false, 'SYSTEM');
			}
		} elseif ($export_action != '' && $drp_action == $export_action) {
			$_SESSION['exporter'] = rawurlencode(serialize($selected_items));
		}
	}
}

/**
 * Download in a separate browsing context so Cacti's page-unload spinner never starts.
 *
 * @param string $url The URL to load in the iframe.
 *
 * @return void
 */
function syslog_download_frame(string $url = ''): void {
	print "<iframe id='syslog_download' name='syslog_download' hidden title='" . __esc('Syslog download', 'syslog') . "' src='" . html_escape($url === '' ? 'about:blank' : $url) . "'></iframe>";
}

/**
 * Close a native bulk confirmation form, targeting exports at the download frame.
 *
 * @param bool $export Whether this is an export form.
 *
 * @return void
 */
function syslog_export_form_end(bool $export): void {
	global $form_id;

	form_end(false);

	if (!$export) {
		return;
	}
	syslog_download_frame();
	?>
	<script type='text/javascript' <?php print plugin_syslog_csp_nonce(); ?>>
	(function() {
		var form = document.getElementById(<?php print syslog_json_safe($form_id); ?>);
		if (form) form.target = 'syslog_download';
	})();
	</script>
	<?php
}

/**
 * Include syslog plugin JavaScript and CSS assets.
 *
 * @return void
 */
function syslog_include_js(): void {
	global $config;

	// Load the legend palette for the active theme, falling back to the
	// theme-neutral legend.css when the theme ships no dedicated file. The theme
	// name is a user/DB setting, so it is sanitised before it reaches the filesystem.
	$theme      = preg_replace('/[^a-z0-9_-]/i', '', (string) get_selected_theme());
	$legend_css = ($theme !== '' && file_exists(dirname(__DIR__) . '/css/' . $theme . '.css')) ? $theme . '.css' : 'legend.css';
	?>
	<link rel='stylesheet' href='<?php print $config['url_path']; ?>plugins/syslog/css/search.css?v=<?php print filemtime(dirname(__DIR__) . '/css/search.css'); ?>'>
	<link rel='stylesheet' href='<?php print $config['url_path']; ?>plugins/syslog/css/dashboard.css?v=<?php print filemtime(dirname(__DIR__) . '/css/dashboard.css'); ?>'>
	<link rel='stylesheet' href='<?php print $config['url_path']; ?>plugins/syslog/css/<?php print $legend_css; ?>?v=<?php print filemtime(dirname(__DIR__) . '/css/' . $legend_css); ?>'>
	<script type='text/javascript' src='<?php print $config['url_path']; ?>plugins/syslog/js/filter-builder.js?v=<?php print filemtime(dirname(__DIR__) . '/js/filter-builder.js'); ?>' <?php print plugin_syslog_csp_nonce(); ?>></script>
	<script type='text/javascript' src='<?php print $config['url_path']; ?>plugins/syslog/js/dashboard.js?v=<?php print filemtime(dirname(__DIR__) . '/js/dashboard.js'); ?>' <?php print plugin_syslog_csp_nonce(); ?>></script>
	<script type='text/javascript' src='<?php print $config['url_path']; ?>plugins/syslog/js/functions.js?v=<?php print filemtime(dirname(__DIR__) . '/js/functions.js'); ?>' <?php print plugin_syslog_csp_nonce(); ?>></script>
	<?php
}

/**
 * Emit the shared template-page initialisation script used by the Saved
 * Searches and Dashboards management pages.
 *
 * @param bool $show_sharing Whether to wire up the share-with-users/groups
 *                           multiselect controls for an editable record.
 *
 * @return void
 */
function syslog_templates_inline_script(bool $show_sharing): void {
	?>
	<script type='text/javascript' <?php print plugin_syslog_csp_nonce(); ?>>
	$(function() {
		initSyslogTemplates();
		<?php if ($show_sharing) { ?>
		$('#shared_users').multiselect({
			selectedList: 7,
			noneSelectedText: '<?php print __esc('Share with users…', 'syslog'); ?>',
			header: false,
			height: 200,
			menuWidth: 300
		});
		$('#shared_groups').multiselect({
			selectedList: 7,
			noneSelectedText: '<?php print __esc('Share with groups…', 'syslog'); ?>',
			header: false,
			height: 200,
			menuWidth: 300
		});
		<?php } ?>
	});
	</script>
	<?php
}

/**
 * Display the severity legend for the System Logs tab.
 *
 * Renders one rounded, evenly spaced, solid-colour chip per syslog severity.
 * The chips carry the same log* severity classes used for the result rows, so
 * their background colours are supplied by the active theme's legend CSS.
 *
 * @return void
 */
function syslog_syslog_legend(): void {
	html_start_box('', '100%', false, 3, 'center', '');

	$items = [
		'logEmergency' => __('Emergency', 'syslog'),
		'logCritical'  => __('Critical', 'syslog'),
		'logAlert'     => __('Alert', 'syslog'),
		'logError'     => __('Error', 'syslog'),
		'logWarning'   => __('Warning', 'syslog'),
		'logNotice'    => __('Notice', 'syslog'),
		'logInfo'      => __('Info', 'syslog'),
		'logDebug'     => __('Debug', 'syslog'),
	];

	$chip_min = 0;

	foreach ($items as $label) {
		$chip_min = max($chip_min, mb_strlen($label));
	}

	print '<tr class="tableRow"><td>';
	print '<div class="syslogLegend" style="--syslog-chip-min: calc(' . $chip_min . 'ch + 1.5rem)">';

	foreach ($items as $class => $label) {
		print '<div class="syslogLegendItem ' . $class . '">' . html_escape($label) . '</div>';
	}

	print '</div>';
	print '</td></tr>';

	html_end_box(false);
}

/**
 * Display the severity legend for the Alert Logs tab.
 *
 * Mirrors syslog_syslog_legend() with the smaller set of severities carried by
 * alert log rows.
 *
 * @return void
 */
function syslog_log_legend(): void {
	html_start_box('', '100%', false, 3, 'center', '');

	$items = [
		'logAlert'   => __('Alert', 'syslog'),
		'logWarning' => __('Warning', 'syslog'),
		'logInfo'    => __('Informational', 'syslog'),
	];

	$chip_min = 0;

	foreach ($items as $label) {
		$chip_min = max($chip_min, mb_strlen($label));
	}

	print '<tr class="tableRow"><td>';
	print '<div class="syslogLegend" style="--syslog-chip-min: calc(' . $chip_min . 'ch + 1.5rem)">';

	foreach ($items as $class => $label) {
		print '<div class="syslogLegendItem ' . $class . '">' . html_escape($label) . '</div>';
	}

	print '</div>';
	print '</td></tr>';

	html_end_box(false);
}

/**
 * __esc() is not enough inside a <script> block, because the browser does
 * not HTML-decode there. The value has to arrive as a JSON literal.
 *
 * @param mixed $value
 *
 * @return string
 */
function syslog_json_safe($value) {
	return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
}

/**
 * Raise a plain-text message, escaping it only on cores whose raise_message() does not.
 *
 * Cores that ship raise_message_html() escape raise_message() text themselves.
 *
 * @param string $id    The message id.
 * @param string $text  The plain-text message.
 * @param int    $level The MESSAGE_LEVEL_* constant.
 *
 * @return void
 */
function syslog_raise_text_message(string $id, string $text, int $level): void {
	raise_message($id, function_exists('raise_message_html') ? $text : html_escape($text), $level);
}

/**
 * Whether a stored alert notification was generated as HTML.
 *
 * HTML notifications always end with the generated `</html>` envelope, while
 * plain-text notifications always end with their generated separator line, so
 * markup inside device-supplied message text never decides the format.
 *
 * @param string $html The stored notification text.
 *
 * @return bool True if the notification is an HTML document.
 */
function syslog_alert_is_html(string $html): bool {
	return preg_match('~</html>\s*$~i', $html) === 1;
}

/**
 * Whether the main syslog table exists in the Syslog database.
 *
 * @return bool True when the syslog table exists, false otherwise.
 */
function syslog_main_table_exists(): bool {
	global $syslogdb_default;

	return (int) syslog_db_fetch_cell_prepared('SELECT COUNT(*)
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = ?
		AND TABLE_NAME = ?',
		[$syslogdb_default, 'syslog']) > 0;
}

/**
 * Check if edits are allowed based on remote sync configuration.
 *
 * @return bool True if edits are allowed, false otherwise.
 */
function syslog_allow_edits(): bool {
	global $config;

	if (read_config_option('syslog_remote_enabled') == 'on' && read_config_option('syslog_remote_sync_rules') == 'on') {
		if ($config['poller_id'] > 1) {
			return false;
		}
	}

	return true;
}

/**
 * Whether the request is a POST that carries a valid CSRF token.
 *
 * Cacti's csrf-magic validates POST requests only, so a state-changing action
 * reached through GET would bypass the token check.
 *
 * @return bool True for a POST with a valid CSRF token, false otherwise.
 */
function syslog_request_is_post(): bool {
	return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && function_exists('csrf_check') && csrf_check(false);
}

/**
 * Refuse a state-changing request that is not a CSRF-checked POST.
 *
 * Logs the refusal, raises an error message and redirects to $redirect; the
 * caller must stop when this returns true.
 *
 * @param string $redirect The page to return to when the request is refused.
 *
 * @return bool True if the request was refused, false for a CSRF-checked POST.
 */
function syslog_refuse_non_post(string $redirect): bool {
	if (syslog_request_is_post()) {
		return false;
	}

	cacti_log('WARNING: syslog request blocked -- state-changing action ' . basename(strtok($redirect, '?')) . ' was not a CSRF-checked POST', false, 'SYSLOG');
	raise_message('syslog_method_error', __('Invalid request. Please try again.', 'syslog'), MESSAGE_LEVEL_ERROR);
	header('Location: ' . $redirect);

	return true;
}

/**
 * Reset a sort column or direction outside the page's allowlist to its default.
 *
 * Runs before get_order_string(), which places both values in ORDER BY.
 *
 * @param array<int, string> $columns           The sortable column names.
 * @param string             $default_column    The column used when the request names another.
 * @param string             $default_direction The direction used when the request is not ASC or DESC.
 *
 * @return void
 */
function syslog_validate_sort(array $columns, string $default_column, string $default_direction = 'ASC'): void {
	$column = get_request_var('sort_column');

	if (!is_string($column) || !in_array($column, $columns, true)) {
		set_request_var('sort_column', $default_column);
	}

	$direction = get_request_var('sort_direction');
	$direction = is_string($direction) ? strtoupper($direction) : '';

	set_request_var('sort_direction', in_array($direction, ['ASC', 'DESC'], true) ? $direction : $default_direction);
}

/**
 * Whether the current user can change Syslog alarm, removal, or report rules.
 *
 * Rule Administrators are intentionally distinct from Rule Viewers.  Cacti
 * admits viewers to the real page filenames; all writes additionally require
 * this permission-only realm.
 *
 * @return bool True when rule edits are permitted for this user and poller.
 */
function syslog_allow_rule_edits(): bool {
	return syslog_allow_edits() && syslog_realm_allowed('Rule Administrator');
}

/**
 * Whether the current user may write SQL Expression rules and alert commands.
 *
 * Both run with the Syslog database user's rights or as the poller's shell, so
 * they need Syslog Administration and Cacti Settings access, not only the Rule
 * Administrator realm.
 *
 * @return bool True if the user may write SQL Expression rules and commands.
 */
function syslog_allow_privileged_rules(): bool {
	return syslog_allow_rule_edits() && syslog_realm_allowed('Syslog Administration') && is_realm_allowed(15);
}

/**
 * Whether the current user may save a rule with this type and these commands.
 *
 * Users without syslog_allow_privileged_rules() may not save an SQL Expression
 * rule, and may not change an alert's command or recovery command.
 *
 * @param string               $table The rule table: syslog_alert, syslog_remove or syslog_reports.
 * @param mixed                $id    The rule id, or empty for a new rule.
 * @param array<string, mixed> $save  The rule columns about to be saved.
 *
 * @return bool True if the save is allowed.
 */
function syslog_rule_change_allowed(string $table, $id, array $save): bool {
	global $syslogdb_default;

	if (syslog_allow_privileged_rules()) {
		return true;
	}

	if (!in_array($table, ['syslog_alert', 'syslog_remove', 'syslog_reports'], true)) {
		return false;
	}

	$stored = [];

	// An update may omit columns it keeps, such as an import that leaves out
	// the type, so authorize against the stored rule as well.
	if ((int) $id > 0) {
		$stored = syslog_db_fetch_row_prepared('SELECT *
			FROM `' . $syslogdb_default . '`.`' . $table . '`
			WHERE id = ?',
			[(int) $id]);

		if (!is_array($stored)) {
			return false;
		}
	}

	if (($save['type'] ?? $stored['type'] ?? '') === 'sql') {
		return false;
	}

	foreach (array_intersect_key($save, ['command' => true, 'recovery_command' => true]) as $column => $value) {
		if (trim((string) $value) !== trim((string) ($stored[$column] ?? ''))) {
			return false;
		}
	}

	return true;
}

/**
 * The hash an imported object is stored and matched under. A hash that fits
 * the 32 character hash columns is kept as it is, so a row an earlier import
 * stored under it still matches. A longer one, which the column would cut,
 * maps to the first 32 hex characters of its sha256, the same on every
 * import, so importing the file again updates the object instead of adding
 * a copy.
 *
 * @param mixed $hash The hash in the import file.
 *
 * @return string The hash, or an empty string when there is none.
 */
function syslog_import_hash($hash): string {
	$hash = is_scalar($hash) ? (string) $hash : '';

	return mb_strlen($hash) <= 32 ? $hash : substr(hash('sha256', $hash), 0, 32);
}

/**
 * The hash a saved search or dashboard import is stored under, and the row it updates.
 *
 * @param mixed  $hash  The hash in the import file; a file without one gets a new hash.
 * @param string $table The table, with its database.
 * @param string $and   A fixed extra condition on the matching row.
 *
 * @return array{0: string, 1: int} The hash and the id of the matching row, or 0 to add one.
 */
function syslog_import_identity($hash, string $table, string $and = ''): array {
	$hash = syslog_import_hash($hash);

	if ($hash === '') {
		return [generate_hash(), 0];
	}

	return [$hash, (int) syslog_db_fetch_cell_prepared("SELECT id FROM $table WHERE hash = ?$and", [$hash])];
}

/**
 * Map one imported rule to the row to save. The row to update is chosen by
 * hash, never by an id in the file; other elements are kept when they name a
 * column of the table. Like a save from the edit form, the row records the
 * time of the import and the importing user, not the date and user in the file.
 *
 * @param string $table    syslog_alert, syslog_remove or syslog_reports.
 * @param mixed  $contents One imported rule.
 *
 * @return array<string, mixed>
 */
function syslog_rule_import_row(string $table, $contents): array {
	$save = ['id' => 0];

	foreach (is_array($contents) ? $contents : [] as $name => $value) {
		if ($name === 'hash') {
			$save['hash'] = syslog_import_hash($value);
			$save['id']   = $save['hash'] === '' ? 0 : (int) syslog_db_fetch_cell_prepared("SELECT id FROM $table WHERE hash = ?", [$save['hash']]);
		} elseif ($name !== 'id' && syslog_db_column_exists($table, $name)) {
			$save[$name] = $value;
		}
	}

	$save['date'] = time();
	$save['user'] = get_username($_SESSION['sess_user_id'] ?? 0);

	return $save;
}

/**
 * Refuse a rule save the current user may not make, raising the reason.
 *
 * @param string               $table The rule table: syslog_alert, syslog_remove or syslog_reports.
 * @param mixed                $id    The rule id, or empty for a new rule.
 * @param array<string, mixed> $save  The rule columns about to be saved.
 *
 * @return bool True if the save must not proceed.
 */
function syslog_rule_save_refused(string $table, $id, array $save): bool {
	if (!syslog_rule_change_allowed($table, $id, $save)) {
		syslog_raise_text_message('syslog_rule_privileged', __('Only users with both the Syslog Administration and Cacti Settings permissions can save SQL Expression rules or change alert commands.', 'syslog'), MESSAGE_LEVEL_ERROR);

		return true;
	}

	foreach (['command', 'recovery_command'] as $column) {
		if (syslog_command_has_quoted_token((string) ($save[$column] ?? ''))) {
			syslog_raise_text_message('syslog_command_quotes', __('Place substitution tokens such as <MESSAGE> outside quotes and backticks, after a space, =, comma or colon, and never after a backslash. A command with tokens may not use $( ), ${ }, backticks, here-documents or line breaks. Each value is quoted automatically.', 'syslog'), MESSAGE_LEVEL_ERROR);

			return true;
		}
	}

	return false;
}

/**
 * Whether a command template places a substitution token where its quoting fails.
 *
 * Tokens are replaced with single-quoted shell arguments, which only protect
 * the value when the token stands alone: inside "...", '...' or `...`, after a
 * backslash, or glued to shell syntax such as $( the quoting inverts or is
 * consumed, and message text sent by a device reaches the shell. A token is
 * therefore safe only outside quotes and right after the start of the
 * command, whitespace, '=', ',' or ':'. Quote tracking cannot follow nested
 * command substitutions or here-documents, so a template with a token may not
 * use $(, ${, backticks, << or line breaks at all.
 *
 * @param string $template The alert or recovery command template.
 *
 * @return bool True if any token stands in an unsafe position.
 */
function syslog_command_has_quoted_token(string $template): bool {
	if (!preg_match_all('/<(?:ALERTID|HOSTNAME|PRIORITY|FACILITY|MESSAGE|SEVERITY)>/', $template, $matches, PREG_OFFSET_CAPTURE)) {
		return false;
	}

	if (preg_match('/\$[({]|`|<<|[\r\n]/', $template)) {
		return true;
	}

	$quoted = [];
	$quote  = '';
	$length = strlen($template);

	for ($i = 0; $i < $length; $i++) {
		$char       = $template[$i];
		$quoted[$i] = $quote !== '';

		if ($char === '\\' && $quote !== "'") {
			$i++;

			// An escaped character is never a safe token start.
			$quoted[$i] = true;
		} elseif ($quote === '' && ($char === '"' || $char === "'" || $char === '`')) {
			$quote = $char;
		} elseif ($char === $quote) {
			$quote = '';
		}
	}

	foreach ($matches[0] as $match) {
		$offset = $match[1];

		if ($quoted[$offset] || ($offset > 0 && strpos(" \t=,:", $template[$offset - 1]) === false)) {
			return true;
		}
	}

	return false;
}

/**
 * Save Syslog data locally; Cacti owns remote collector replication.
 *
 * @param array<string, mixed> $data    The data to save.
 * @param string               $table   The table name.
 * @param string               $primary The primary key column name.
 *
 * @return void
 */
function syslog_sync_save(array $data, string $table, string $primary = ''): void {
	if (!syslog_allow_edits()) {
		raise_message('syslog_denied', __('Save Failed.  Remote Data Collectors in Sync Mode are not allowed to Save Rules.  Save from the Main Cacti Server instead.', 'syslog'), MESSAGE_LEVEL_ERROR);

		return;
	}

	// Cacti's full replication invokes syslog_replicate_out() for remote rules.
	$id = syslog_sql_save($data, $table, $primary);

	if ($id > 0) {
		raise_message(1);
	} else {
		raise_message(2);
	}
}

/**
 * Convert the markup of a mail body to plain text.
 *
 * @param string $html The text with markup.
 *
 * @return string The text without its tags.
 */
function syslog_strip_markup(string $html): string {
	return strip_tags(str_replace('<br>', "\n", $html));
}

/**
 * Send email alert with optional SMS support.
 *
 * @param string             $to         Recipient email address (may include sms@ addresses).
 * @param array<int, string> $from       Sender email and name as a list: [email, name].
 * @param string             $subject    Email subject.
 * @param string             $message    Email message body (HTML, or plain text when $plain is true).
 * @param string             $smsmessage SMS message body.
 * @param bool               $plain      Whether $message is already plain text, so its '<' is data and not markup.
 *
 * @return bool Whether every mail was accepted.
 */
function syslog_sendemail(string $to, array $from, string $subject, string $message, string $smsmessage = '', bool $plain = false): bool {
	syslog_debug("Sending Alert email to '" . $to . "'");

	$sms    = '';
	$nonsms = '';
	$errors = '';

	// if there are SMS emails, process separately
	if (substr_count($to, 'sms@')) {
		$emails = explode(',', $to);

		if (cacti_sizeof($emails)) {
			foreach ($emails as $email) {
				if (substr_count($email, 'sms@')) {
					$sms .= ($sms != '' ? ', ' : '') . str_replace('sms@', '', trim($email));
				} else {
					$nonsms .= ($nonsms != '' ? ', ' : '') . trim($email);
				}
			}
		}
	} else {
		$nonsms = $to;
	}

	if (strlen($sms) && $smsmessage != '') {
		$errors .= mailer($from, $sms, '', '', '', $subject, '', $smsmessage);
	}

	if (strlen($nonsms)) {
		if (read_config_option('syslog_html') == 'on') {
			$errors .= mailer($from, $nonsms, '', '', '', $subject, $message, __('Please use an HTML Email Client', 'syslog'));
		} else {
			$message = $plain ? $message : syslog_strip_markup($message);
			$errors .= mailer($from, $nonsms, '', '', '', $subject, '', $message, html: false);
		}
	}

	// mailer() returns an empty string when the mail was accepted, and logs why it was not.
	return $errors === '';
}

const SYSLOG_IMPORT_MAX_BYTES       = 5 * 1024 * 1024;
const SYSLOG_IMPORT_VERSION         = 1;
const SYSLOG_RESOLVE_BUDGET_SECONDS = 60;

/**
 * Get import payload from text input or uploaded file.
 *
 * @param string $redirect_url URL to redirect to on error.
 *
 * @return string The import payload.
 *
 * @throws void Exits on error.
 */
function syslog_get_import_xml_payload($redirect_url) {
	$import_text = (string) get_nfilter_request_var('import_text');

	if (strlen($import_text) > SYSLOG_IMPORT_MAX_BYTES) {
		cacti_log('SYSLOG ERROR: Text import payload exceeds the maximum size', false, 'SYSTEM');
		raise_message('syslog_import_size_error', __('Text import payload exceeds the maximum size', 'syslog'), MESSAGE_LEVEL_ERROR);
		header('Location: ' . $redirect_url);
		exit;
	}

	if (trim($import_text) !== '') {
		// textbox input
		return $import_text;
	}

	if (isset($_FILES['import_file']['tmp_name']) &&
		$_FILES['import_file']['tmp_name'] !== 'none' &&
		$_FILES['import_file']['tmp_name'] !== '') {
		// file upload
		$tmp_name = $_FILES['import_file']['tmp_name'];

		if (!isset($_FILES['import_file']['error']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
			raise_message('syslog_import_error', __('Unable to read the uploaded import file. Check the file and upload size limit.', 'syslog'), MESSAGE_LEVEL_ERROR);
			header('Location: ' . $redirect_url);
			exit;
		}

		if (!is_uploaded_file($tmp_name)) {
			raise_message('syslog_import_error', __('Unable to read the uploaded import file. Check the file and upload size limit.', 'syslog'), MESSAGE_LEVEL_ERROR);
			header('Location: ' . $redirect_url);
			exit;
		}

		$import_data = syslog_read_import_file($tmp_name);

		if ($import_data === false) {
			cacti_log('SYSLOG ERROR: Uploaded import file is empty, unreadable, or exceeds the maximum size', false, 'SYSTEM');
			raise_message('syslog_import_error', __('Unable to read the uploaded import file. Check the file and upload size limit.', 'syslog'), MESSAGE_LEVEL_ERROR);
			header('Location: ' . $redirect_url);
			exit;
		}

		return $import_data;
	}

	raise_message('syslog_import_error', __('Select an import file or paste its contents before importing.', 'syslog'), MESSAGE_LEVEL_ERROR);
	header('Location: ' . $redirect_url);
	exit;
}

/**
 * Read import file contents safely.
 *
 * @param string $filename The file path to read.
 *
 * @return string|false The file contents, or false on failure.
 */
function syslog_read_import_file(string $filename) {
	$size = filesize($filename);

	if ($size === false || $size <= 0 || $size > SYSLOG_IMPORT_MAX_BYTES) {
		return false;
	}

	$handle = fopen($filename, 'rb');

	if ($handle === false) {
		return false;
	}

	try {
		return fread($handle, $size);
	} finally {
		fclose($handle);
	}
}

/**
 * syslog_rules_array2json - encode a list of rule rows as a JSON export document
 *
 * @param string                           $table Source rule table, used for uniqueness/version metadata
 * @param array<int, array<string, mixed>> $rules Rule rows (the 'id' key is removed before export)
 *
 * @return string JSON document suitable for download
 */
function syslog_rules_array2json(string $table, array $rules): string {
	$templates = [];

	foreach ($rules as $rule) {
		if (!is_array($rule)) {
			continue;
		}

		unset($rule['id']);

		if (!isset($rule['hash']) || $rule['hash'] === '') {
			cacti_log("SYSLOG WARNING: Exported $table rule is missing a hash", false, 'SYSTEM');
		}

		$templates[] = $rule;
	}

	$encoded = json_encode([
		'version'   => SYSLOG_IMPORT_VERSION,
		'generator' => 'syslog',
		'table'     => $table,
		'templates' => $templates,
	], JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

	// json_encode() only fails on malformed data, which cannot occur here;
	// fall back to an empty string rather than returning false to callers.
	return $encoded === false ? '' : $encoded;
}

/**
 * syslog_parse_rule_import - parse a pasted or uploaded rule import payload
 *
 * Accepts JSON (preferred) or the legacy XML format.  Returns an array of
 * rule arrays keyed by an incremental template index, mirroring the shape
 * previously returned by xml2array() for minimal downstream churn.
 *
 * @param string $payload        Raw import payload.
 * @param string $expected_table Destination object table.
 *
 * @return array<string, array<string, mixed>>|false Parsed templates, or false on failure.
 */
function syslog_parse_rule_import(string $payload, string $expected_table) {
	$trimmed = trim($payload);

	if ($trimmed === '') {
		return false;
	}

	if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
		try {
			$decoded = json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			return false;
		}

		if (!is_array($decoded)) {
			return false;
		}

		if (isset($decoded['table']) && $decoded['table'] !== $expected_table) {
			return false;
		}

		if (isset($decoded['version']) && $decoded['version'] !== SYSLOG_IMPORT_VERSION) {
			return false;
		}

		$templates = [];

		if (isset($decoded['templates']) && is_array($decoded['templates'])) {
			$templates = $decoded['templates'];
		} elseif (isset($decoded[0]) && is_array($decoded[0])) {
			$templates = $decoded;
		}

		$index = 1;
		$out   = [];

		foreach ($templates as $template) {
			if (!is_array($template) || !syslog_import_matches_table($template, $expected_table)) {
				return false;
			}

			$out['template' . $index] = $template;
			$index++;
		}

		return $out;
	}

	// Legacy exports have no table metadata; validate their distinguishing fields.
	if (!in_array($expected_table, ['syslog_alert', 'syslog_remove'], true) ||
		!function_exists('xml2array')) {
		return false;
	}
	$templates = xml2array($payload);

	if (!is_array($templates)) {
		return false;
	}

	foreach ($templates as $template) {
		if (!is_array($template) || !syslog_import_matches_table($template, $expected_table)) {
			return false;
		}
	}

	return $templates;
}

/**
 * Validate object identity even for older exports without table metadata.
 *
 * @param array<string, mixed> $template The template array.
 * @param string               $table    The expected table name.
 *
 * @return bool True if the template matches the table, false otherwise.
 */
function syslog_import_matches_table(array $template, string $table): bool {
	if (!isset($template['name']) || !is_string($template['name']) || trim($template['name']) === '') {
		return false;
	}

	switch ($table) {
		case 'syslog_alert':
			return isset($template['severity'], $template['method'], $template['message']) &&
				in_array((string) $template['method'], ['0', '1'], true) && is_string($template['message']);
		case 'syslog_remove':
			return isset($template['method'], $template['message']) &&
				in_array($template['method'], ['del', 'trans'], true) && is_string($template['message']);
		case 'syslog_saved_searches':
			return isset($template['search']) && is_string($template['search']) && !isset($template['panels']);
		case 'syslog_dashboards':
			return isset($template['panels']) && is_array($template['panels']);
	}

	return false;
}

/**
 * syslog_validate_storage_engine - Normalize a requested storage engine to
 * one of the supported engines.
 *
 * The plugin only supports the InnoDB storage engine and, on MariaDB, the
 * Aria storage engine.  Any other engine, including the MyISAM choice that
 * older installs could make, falls back to InnoDB so table creation can no
 * longer produce tables that the plugin does not support.
 *
 * @param mixed $engine The requested storage engine name.
 *
 * @return string Either 'InnoDB' or 'Aria'.
 */
function syslog_validate_storage_engine($engine) {
	$engine = is_string($engine) ? trim($engine) : '';

	if (stripos($engine, 'aria') !== false) {
		return 'Aria';
	}

	if (stripos($engine, 'innodb') !== false) {
		return 'InnoDB';
	}

	if ($engine !== '') {
		cacti_log("SYSLOG WARNING: Unsupported storage engine '$engine' requested.  Only InnoDB and Aria (MariaDB) are supported; falling back to InnoDB", false, 'SYSLOG');
	}

	return 'InnoDB';
}

/**
 * Whether any Remote Data Collector option requires InnoDB storage.
 *
 * @param array<string, mixed> $options The install options, when supplied.
 *
 * @return bool
 */
function syslog_remote_collector_requires_innodb(array $options = []): bool {
	foreach (['syslog_remote_enabled', 'syslog_remote_sync_rules', 'syslog_remote_store_records'] as $option) {
		$value = array_key_exists($option, $options) ? $options[$option] : read_config_option($option);

		if ($value === 'on') {
			return true;
		}
	}

	return false;
}

/**
 * Resolve the install storage engine, enforcing InnoDB for collector options.
 *
 * @param mixed                $engine  The requested storage engine name.
 * @param array<string, mixed> $options The install options, when supplied.
 *
 * @return string
 */
function syslog_install_storage_engine($engine, array $options = []): string {
	$engine = syslog_validate_storage_engine($engine);

	if (syslog_remote_collector_requires_innodb($options) && $engine !== 'InnoDB') {
		cacti_log('SYSLOG WARNING: Remote Data Collector options require InnoDB storage.  Falling back to InnoDB', false, 'SYSLOG');

		return 'InnoDB';
	}

	return $engine;
}

/**
 * Whether the requested storage engine is compatible with install options.
 *
 * @param mixed                $engine  The requested storage engine name.
 * @param array<string, mixed> $options The install options.
 *
 * @return bool
 */
function syslog_install_storage_engine_is_compatible($engine, array $options = []): bool {
	return !syslog_remote_collector_requires_innodb($options)
		|| syslog_validate_storage_engine($engine) === 'InnoDB';
}

/**
 * syslog_notice_traditional_tables - Raise the deprecation notice for
 * traditional (non-partitioned) Syslog tables.
 *
 * Partitioned tables are the only supported architecture for new installs,
 * but existing traditional installs must keep working.  When the main
 * syslog table exists and is not partitioned, this logs a warning and, on
 * UI pages, raises a message advising the administrator to migrate to a
 * partitioned table.  The notice is throttled to once per day through the
 * 'syslog_traditional_notice' setting so neither the poller log nor the UI
 * banner spams the administrator.
 *
 * @param bool $raise Raise a UI message in addition to logging the warning.
 *
 * @return bool true if the table is traditional, false otherwise.
 */
function syslog_notice_traditional_tables($raise = true) {
	// Nothing to warn about when the tables have not been created yet
	if (!syslog_db_table_exists('syslog', false)) {
		return false;
	}

	if (syslog_is_partitioned()) {
		return false;
	}

	$last_notice = read_config_option('syslog_traditional_notice');

	if ($last_notice != '' && (time() - (int) $last_notice) < 86400) {
		return true;
	}

	set_config_option('syslog_traditional_notice', time());

	cacti_log("WARNING: The 'syslog' table is not partitioned.  Traditional (non-partitioned) tables are deprecated and are no longer available for new installs; migrate to a partitioned table", false, 'SYSLOG');

	if ($raise) {
		raise_message('syslog_traditional_deprecated', __('The Syslog tables are not partitioned.  Traditional (non-partitioned) tables are deprecated, and partitioned tables are required for new installs.  Your data will continue to be collected, but you should migrate the syslog table to a partitioned architecture.', 'syslog'), MESSAGE_LEVEL_WARN);
	}

	return true;
}

/**
 * Creates the plugin status table once per request if it does not exist.
 *
 * @return void
 */
function syslog_status_ensure_table(): void {
	global $syslogdb_default;
	static $checked = false;

	if ($checked) {
		return;
	}

	if (!syslog_db_table_exists('syslog_status', false)) {
		syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_status`
			(`name` varchar(64) NOT NULL default '',
			`value` text NOT NULL,
			`updated` int(16) NOT NULL default '0',
			PRIMARY KEY (`name`))
			ENGINE=InnoDB
			ROW_FORMAT=Dynamic");
	}

	$checked = true;
}

/**
 * Store one status value in the syslog_status table. Invalid names are
 * rejected and logged.
 *
 * @param string                $name  Status field name, matching /^[a-z0-9_]{1,64}$/.
 * @param string|int|float|bool $value Value to store, stringified before insert.
 *
 * @return bool True when the row was written.
 */
function syslog_status_set(string $name, $value): bool {
	global $syslogdb_default;

	if (!preg_match('/^[a-z0-9_]{1,64}$/', $name)) {
		cacti_log("SYSLOG ERROR: Invalid status field '$name'", false, 'SYSLOG');

		return false;
	}

	syslog_status_ensure_table();

	return syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog_status`
		(`name`, `value`, `updated`)
		VALUES (?, ?, ?)
		ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated` = VALUES(`updated`)",
		[$name, (string) $value, time()]);
}

/**
 * Add an amount to a numeric status counter, creating it at the stored
 * current value plus the amount.
 *
 * @param string           $name   Status field name.
 * @param int|float|string $amount Numeric amount to add.
 *
 * @return bool True when the row was written.
 */
function syslog_status_increment(string $name, $amount): bool {
	if (!is_numeric($amount)) {
		return false;
	}

	$status  = syslog_status_get();
	$current = isset($status[$name]) && is_numeric($status[$name]) ? (int) $status[$name] : 0;

	return syslog_status_set($name, $current + (int) $amount);
}

/**
 * Record one polling runtime sample and update the last/min/avg/max/count
 * and sum telemetry fields.
 *
 * @param int|float|string $seconds Elapsed runtime seconds.
 *
 * @return bool True when the samples were written.
 */
function syslog_status_record_runtime($seconds): bool {
	if (!is_numeric($seconds)) {
		return false;
	}

	$seconds = round(max(0, (float) $seconds), 3);
	$status  = syslog_status_get();

	$count = isset($status['polling_runtime_count']) && is_numeric($status['polling_runtime_count']) ? (int) $status['polling_runtime_count'] : 0;
	$sum   = isset($status['polling_runtime_sum']) && is_numeric($status['polling_runtime_sum']) ? (float) $status['polling_runtime_sum'] : 0.0;
	$min   = isset($status['polling_runtime_min']) && is_numeric($status['polling_runtime_min']) ? (float) $status['polling_runtime_min'] : $seconds;
	$max   = isset($status['polling_runtime_max']) && is_numeric($status['polling_runtime_max']) ? (float) $status['polling_runtime_max'] : $seconds;

	$count++;
	$sum += $seconds;
	$min = min($min, $seconds);
	$max = max($max, $seconds);

	syslog_status_set('polling_runtime_last', $seconds);
	syslog_status_set('polling_runtime_min', $min);
	syslog_status_set('polling_runtime_avg', round($sum / $count, 3));
	syslog_status_set('polling_runtime_max', $max);
	syslog_status_set('polling_runtime_count', $count);
	syslog_status_set('polling_runtime_sum', $sum);

	return true;
}

/**
 * Encode the per rule activity of the last poller run as a JSON document.
 *
 * @param array<int, array<string, mixed>> $rules Rules that fired, with 'name' and 'count' keys.
 *
 * @return string JSON document, or an empty string when encoding fails.
 */
function syslog_status_rule_activity_json(array $rules): string {
	$activity = [];

	foreach ($rules as $rule) {
		if (!is_array($rule) || empty($rule['name'])) {
			continue;
		}

		$activity[] = [
			'name'  => (string) $rule['name'],
			'count' => isset($rule['count']) && is_numeric($rule['count']) ? (int) $rule['count'] : 0
		];
	}

	return (string) json_encode($activity);
}

/**
 * The processing phases that carry per phase telemetry.
 *
 * The worker/process path owns the timestamps: each phase records its own
 * start and end wall clock time, duration in seconds, and processed count
 * through syslog_status_record_phase().
 *
 * @return array<int, string> The telemetry phase names.
 */
function syslog_status_phase_names(): array {
	return [
		'partition',
		'references',
		'removal',
		'alerts',
		'transfer',
		'reports'
	];
}

/**
 * Record one processing phase's telemetry in the syslog_status table.
 *
 * The phase entry stores the start timestamp, end timestamp, duration in
 * seconds, and the number of records the phase handled.  Invalid phase
 * names are rejected so the status table stays queryable.
 *
 * @param string     $phase   One of the syslog_status_phase_names() phases.
 * @param int        $start   Unix timestamp the phase began.
 * @param int        $end     Unix timestamp the phase ended.
 * @param float      $seconds Wall clock seconds the phase took.
 * @param int|string $count   Records processed by the phase.
 *
 * @return bool True when the telemetry row was written.
 */
function syslog_status_record_phase(string $phase, int $start, int $end, float $seconds, $count): bool {
	if (!in_array($phase, syslog_status_phase_names(), true)) {
		return false;
	}

	if ($end < $start) {
		return false;
	}

	$telemetry = [
		'start'    => $start,
		'end'      => $end,
		'seconds'  => round(max(0, $seconds), 3),
		'count'    => (int) $count
	];

	return syslog_status_set('phase_' . $phase, (string) json_encode($telemetry));
}

/**
 * Read the recorded per phase telemetry, with empty entries for phases
 * that have never run.
 *
 * @return array<string, array{start:int,end:int,seconds:float,count:int}|null>
 *         Map of phase name to its telemetry document, or null when the
 *         phase has not recorded a run yet.
 */
function syslog_status_phase_telemetry(): array {
	global $syslogdb_default;

	$phases = [];

	foreach (syslog_status_phase_names() as $phase) {
		$phases[$phase] = null;
	}

	$rows = syslog_db_fetch_assoc_prepared("SELECT `name`, `value`
		FROM `$syslogdb_default`.`syslog_status`
		WHERE `name` LIKE 'phase\\_%'",
		[]);

	if (!is_array($rows)) {
		return $phases;
	}

	foreach ($rows as $row) {
		$name = str_replace('phase_', '', (string) $row['name']);

		if (!array_key_exists($name, $phases)) {
			continue;
		}

		$decoded = json_decode((string) $row['value'], true);

		if (!is_array($decoded) || !isset($decoded['start'], $decoded['end'], $decoded['seconds'], $decoded['count'])) {
			continue;
		}

		$phases[$name] = [
			'start'   => (int) $decoded['start'],
			'end'     => (int) $decoded['end'],
			'seconds' => (float) $decoded['seconds'],
			'count'   => (int) $decoded['count']
		];
	}

	return $phases;
}

/**
 * Read the status fields shown on the Syslog Status tab, with defaults for
 * fields that have never been written.
 *
 * @return array<string, string> Map of status field names to values.
 */
function syslog_status_get(): array {
	global $syslogdb_default;

	syslog_status_ensure_table();

	$status = [
		'pipeline_health_monitor'            => '',
		'last_polling_time'                  => '',
		'last_start_time'                    => '',
		'last_end_time'                      => '',
		'last_record_count'                  => '',
		'polling_runtime_last'               => '',
		'polling_runtime_min'                => '',
		'polling_runtime_avg'                => '',
		'polling_runtime_max'                => '',
		'polling_runtime_count'              => '',
		'polling_runtime_sum'                => '',
		'last_alert_rules_processed'         => '',
		'total_alert_rules_processed'        => '',
		'last_delete_rules_processed'        => '',
		'total_delete_rules_processed'       => '',
		'last_alert_rules_fired'             => '',
		'last_delete_rules_fired'            => '',
		'partition_maintenance_last_attempt' => '',
		'partition_maintenance_last_success' => '',
		'partition_maintenance_outcome'      => '',
		'partition_maintenance_blocked'      => '',
		'partition_maintenance_reason'       => '',
		'partition_recovery_progress'        => '',
		'partition_maintenance_history'      => '',
		'replication_state'                  => '',
		'replication_last_success'           => '',
		'replication_last_error'             => '',
		'replication_last_error_time'        => '',
	];

	$rows = syslog_db_fetch_assoc("SELECT `name`, `value`, `updated`
		FROM `$syslogdb_default`.`syslog_status`
		WHERE `name` IN (
			'pipeline_health_monitor',
			'last_polling_time',
			'last_start_time',
			'last_end_time',
			'last_record_count',
			'polling_runtime_last',
			'polling_runtime_min',
			'polling_runtime_avg',
			'polling_runtime_max',
			'polling_runtime_count',
			'polling_runtime_sum',
			'last_alert_rules_processed',
			'total_alert_rules_processed',
			'last_delete_rules_processed',
			'total_delete_rules_processed',
			'last_alert_rules_fired',
			'last_delete_rules_fired',
			'partition_maintenance_last_attempt',
			'partition_maintenance_last_success',
			'partition_maintenance_outcome',
			'partition_maintenance_blocked',
			'partition_maintenance_reason',
			'partition_recovery_progress',
			'partition_maintenance_history',
			'replication_state',
			'replication_last_success',
			'replication_last_error',
			'replication_last_error_time'
		)");

	foreach ($rows as $row) {
		$status[(string) $row['name']] = (string) $row['value'];
	}

	return $status;
}

/** Read pipeline health without changing state or sending notifications. */
function syslog_pipeline_health(): array {
	global $config, $syslogdb_default, $syslog_incoming_config;

	$status  = syslog_status_get();
	$monitor = json_decode($status['pipeline_health_monitor'], true);
	$monitor = is_array($monitor) ? $monitor : [];
	$health  = ['state' => 'up', 'issues' => [], 'checks' => [], 'monitor' => $monitor];

	if (read_config_option('syslog_enabled') !== 'on'
		|| ((int) ($config['poller_id'] ?? 1) > 1 && read_config_option('syslog_remote_enabled') !== 'on')) {
		$health['state']                   = 'disabled';
		$health['monitor']['remotes_seen'] = [];

		return $health;
	}

	$now       = time();
	$interval  = max(60, (int) read_config_option('poller_interval'));
	$delay     = max($interval * 3, (int) read_config_option('syslog_stale_threshold'), 300);
	$limit     = (int) read_config_option('syslog_backlog_threshold');
	$limit     = $limit > 0 ? $limit : 10000;
	$completed = (int) $status['last_end_time'];
	$baseline  = max($completed, (int) ($monitor['first_checked'] ?? 0));

	if (($monitor['signature'] ?? '') === 'disabled:') {
		$baseline = 0;
	}
	$health['checks']['processing'] = $completed === 0 || $baseline === 0
		? __('Waiting for a completed processing run.', 'syslog')
		: __('Processing is completing within the allowed delay.', 'syslog');

	if ($baseline > 0 && $now - $baseline > $delay) {
		$health['issues']['processing'] = __('No processing run has completed for more than %d seconds.', $delay, 'syslog');
	}

	$column   = $syslog_incoming_config['timeField'] ?? 'logtime';
	$incoming = [];

	if (is_string($column) && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column)) {
		// Above the threshold, the exact count and oldest timestamp cannot change the verdict.
		$sample_limit = $limit + 1;
		$incoming     = syslog_db_fetch_row("SELECT COUNT(*) AS pending, UNIX_TIMESTAMP(MIN(`$column`)) AS oldest
			FROM (SELECT `$column` FROM `$syslogdb_default`.`syslog_incoming` LIMIT $sample_limit) AS incoming_sample", false);
	}
	$health['checks']['backlog'] = __('Incoming messages are within the configured limits.', 'syslog');

	if (!isset($incoming['pending']) || !is_numeric($incoming['pending'])) {
		$health['issues']['backlog'] = __('Incoming queue metrics are unavailable.', 'syslog');
	} elseif ((int) $incoming['pending'] > $limit) {
		$health['issues']['backlog'] = __('Incoming backlog of at least %s messages exceeds the limit of %s.', number_format((int) $incoming['pending']), number_format($limit), 'syslog');
	} elseif ((int) $incoming['pending'] > 0) {
		if (!isset($incoming['oldest']) || !is_numeric($incoming['oldest'])) {
			$health['issues']['backlog'] = __('The oldest incoming message timestamp is unavailable.', 'syslog');
		} elseif ($now - (int) $incoming['oldest'] > $delay) {
			$health['issues']['backlog'] = __('Unprocessed messages are older than %d seconds.', $delay, 'syslog');
		}
	}

	$replication                     = syslog_replication_operational_status(true);
	$health['checks']['replication'] = __('Synchronization is not enabled on this collector.', 'syslog');

	if (!empty($replication['enabled'])) {
		$health['checks']['replication'] = __('Synchronization is within the allowed delay.', 'syslog');
		$oldest                          = $replication['oldest_pending_epoch'];

		if ($replication['pending'] === null) {
			$health['issues']['replication'] = __('Synchronization queue metrics are unavailable.', 'syslog');
		} elseif ($replication['pending'] > 0 && $oldest === null) {
			$health['issues']['replication'] = __('The oldest synchronization record timestamp is unavailable.', 'syslog');
		} elseif ($replication['pending'] > 0 && ($replication['last_error'] !== ''
			|| ($oldest !== null && $now - $oldest > $delay))) {
			$health['issues']['replication'] = __('Synchronization has failed or queued records exceed the allowed delay.', 'syslog');
		}
	}

	// Remote collectors record each completed run here; see syslog_replication_heartbeat().
	$pollers = (int) ($config['poller_id'] ?? 1) <= 1 && read_config_option('syslog_remote_enabled') === 'on'
		? db_fetch_assoc("SELECT id, name FROM poller WHERE id > 1 AND disabled = '' ORDER BY id", false)
		: [];
	$seen    = [];

	if (is_array($pollers) && cacti_sizeof($pollers)) {
		// The age is taken on the database clock, which wrote the time.
		$ages    = array_column(syslog_db_fetch_assoc("SELECT `name`, UNIX_TIMESTAMP() - CAST(`value` AS SIGNED) AS age
			FROM `$syslogdb_default`.`syslog_status`
			WHERE `name` LIKE 'remote_cycle_%'", false) ?: [], 'age', 'name');
		$stopped = [];
		$waiting = [];

		foreach ($pollers as $poller) {
			$id        = (int) $poller['id'];
			$age       = $ages['remote_cycle_' . $id] ?? null;
			$seen[$id] = (int) ($monitor['remotes_seen'][$id] ?? $now);

			if ($age === null) {
				$waiting[] = $poller['name'];
			} elseif ((int) $age > $delay && $now - $seen[$id] > $delay) {
				// A remote enabled again, or watched again, first gets the same grace as a new processor.
				$stopped[$id] = $poller['name'];
			}
		}

		if (!$waiting) {
			$health['checks']['remotes'] = __('Every remote collector is completing processing runs.', 'syslog');
		} elseif (cacti_sizeof($waiting) === cacti_sizeof($pollers)) {
			$health['checks']['remotes'] = __('No remote collector has reported a processing run yet: %s.', implode(', ', $waiting), 'syslog');
		} else {
			$health['checks']['remotes'] = __('Every remote collector that has reported is completing processing runs; no run reported yet from %s.', implode(', ', $waiting), 'syslog');
		}

		if ($stopped) {
			$health['issues']['remotes'] = __('Remote collector %s has not reported a completed processing run for more than %d seconds.', implode(', ', $stopped), $delay, 'syslog');
			$health['stopped_remotes']   = array_keys($stopped);
		}
	}

	$health['monitor']['remotes_seen'] = $seen;

	$health['checks']['partition'] = __('Partition maintenance is not blocked.', 'syslog');

	if ((int) ($status['partition_maintenance_blocked'] ?? 0) === 1) {
		$health['issues']['partition'] = __('Partition maintenance is blocked: %s', $status['partition_maintenance_reason'] ?? '', 'syslog');
	}

	if ($health['issues']) {
		$health['state'] = 'down';
	} elseif ($completed === 0 || $baseline === 0) {
		$health['state'] = 'recovering';
	}

	return $health;
}

/**
 * A thold notification list, or an empty array when it is missing or disabled.
 * thold added the enabled column in 1.8 (#563); on older versions every list is
 * enabled, so the column is read from the row instead of named in the query.
 *
 * @return array<string, mixed>
 */
function syslog_notification_list(int $id): array {
	$list = db_fetch_row_prepared('SELECT * FROM plugin_notification_lists WHERE id = ?', [$id]);

	return is_array($list) && ($list['enabled'] ?? 'on') === 'on' ? $list : [];
}

/** Check independently of the Syslog processor; serialize notifications per collector. */
function syslog_pipeline_health_check(): void {
	global $config, $syslogdb_default;

	$lock = 'syslog_health_' . sha1($syslogdb_default . ':' . (int) ($config['poller_id'] ?? 1));

	$poller     = (int) ($config['poller_id'] ?? 1);
	// Command line only, keyed by this host's poller id: a live holder is kept.
	$registered = syslog_task_lock('health', $poller, 0, 300, true);

	if (!($registered ?? (int) syslog_db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [$lock], '', false) === 1)) {
		return;
	}

	try {
		$health  = syslog_pipeline_health();
		$monitor = $health['monitor'];
		$now     = time();
		$keys    = array_keys($health['issues']);
		sort($keys);
		// Name the stopped remotes, so a second one stopping or one recovering is announced too.
		$signature                = $health['state'] . ':' . implode(',', $keys) . (isset($health['stopped_remotes']) ? '=' . implode(',', $health['stopped_remotes']) : '');
		$prior                    = $monitor['signature'] ?? '';
		$monitor['first_checked'] = $prior === 'disabled:' ? $now : ($monitor['first_checked'] ?? $now);
		$monitor['checked']       = $now;
		$monitor['signature']     = $signature;

		if ($signature !== $prior && $health['state'] !== 'disabled' && ($health['issues'] || str_starts_with($prior, 'down:'))) {
			cacti_log('SYSLOG PIPELINE: ' . ($health['issues'] ? implode(' ', $health['issues']) : 'Pipeline recovered'), false, 'SYSLOG');
		}

		$recipients = trim((string) read_config_option('syslog_pipeline_health_email'), ' ,');
		$bcc        = '';
		$list_id    = (int) read_config_option('syslog_pipeline_health_notify');

		if ($list_id > 0 && db_table_exists('plugin_notification_lists')) {
			$list       = syslog_notification_list($list_id);
			$recipients = implode(', ', array_filter([$recipients, trim((string) ($list['emails'] ?? ''), ' ,')]));
			$bcc        = trim((string) ($list['bcc_emails'] ?? ''), ' ,');
		}

		if (($recipients === '' && $bcc === '') || $health['state'] === 'disabled') {
			$monitor['notification'] = 'disabled';
			unset($monitor['notified_signature']);
		} else {
			$notified = $monitor['notified_signature'] ?? '';
			$repeat   = max(300, (int) (read_config_option('syslog_pipeline_health_repeat') ?: 3600));
			$due      = ($health['issues']
				&& ($signature !== $notified || $now - (int) ($monitor['last_notified'] ?? 0) >= $repeat))
				|| (!$health['issues'] && str_starts_with($notified, 'down:'));

			// Bound failed mail retries even if poller hooks overlap or run more often.
			if ($due && $now - (int) ($monitor['last_attempt'] ?? 0) >= 300) {
				$monitor['last_attempt'] = $now;
				$monitor['notification'] = 'pending';

				if (!syslog_status_set('pipeline_health_monitor', (string) json_encode($monitor))) {
					return;
				}
				$subject = __('Syslog pipeline health - collector %d', (int) ($config['poller_id'] ?? 1), 'syslog');
				$message = $health['issues'] ? implode("\n", $health['issues']) : __('The Syslog pipeline has recovered.', 'syslog');
				$from    = [(string) (read_config_option('settings_from_email') ?: 'Cacti@cacti.net'), (string) (read_config_option('settings_from_name') ?: 'Cacti')];

				try {
					$error                   = mailer($from, $recipients, '', $bcc, '', $subject, '', $message, html: false);
					$monitor['notification'] = $error === '' ? 'sent' : 'failed';
				} catch (Throwable $error) {
					$monitor['notification'] = 'failed';
				}

				if ($monitor['notification'] === 'sent') {
					$monitor['notified_signature'] = $signature;
					$monitor['last_notified']      = $now;
				} else {
					cacti_log('SYSLOG PIPELINE: Health notification failed; retrying on a later poller run', false, 'SYSLOG');
				}
			} elseif ($due && ($monitor['notification'] ?? '') !== 'failed') {
				$monitor['notification'] = 'pending';
			} elseif (!isset($monitor['notification']) || $monitor['notification'] === 'disabled') {
				$monitor['notification'] = 'ready';
			}
		}
		syslog_status_set('pipeline_health_monitor', (string) json_encode($monitor));
	} finally {
		if ($registered === null) {
			syslog_db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock], '', false);
		} else {
			syslog_task_unlock('health', $poller);
		}
	}
}

/**
 * syslog_worker_stats_get - Collect the parallel worker statistics shown
 * on the Syslog Status tab.
 *
 * Returns the number of worker processes currently registered in Cacti's
 * process table, the configured maximum, and the per child records
 * handled during the last parallel run.  Per child statistics come from
 * the settings table which lives in the main Cacti database, so the core
 * db helper is required here.
 *
 * @return array Array with running workers, configured workers, and per
 *               child stats keyed by child number
 */
function syslog_worker_stats_get() {
	$stats = [
		'running'  => 0,
		'workers'  => max(1, (int) read_config_option('syslog_max_workers')),
		'children' => [],
	];

	if (!db_table_exists('processes')) {
		return $stats;
	}

	$stats['running'] = (int) db_fetch_cell("SELECT COUNT(*)
		FROM processes
		WHERE tasktype = 'syslog'
		AND taskname = 'child'");

	$rows = db_fetch_assoc("SELECT `name`, `value`
		FROM settings
		WHERE `name` LIKE 'stats_syslog_child_%'");

	if (!is_array($rows)) {
		$rows = [];
	}

	foreach ($rows as $row) {
		$child = (int) str_replace('stats_syslog_child_', '', $row['name']);

		$data = json_decode((string) $row['value'], true);

		if (!is_array($data)) {
			continue;
		}

		$stats['children'][$child] = [
			'child'    => isset($data['child']) ? (int) $data['child'] : $child,
			'run_id'   => isset($data['run_id']) ? (string) $data['run_id'] : '',
			'phase'    => isset($data['phase']) ? (string) $data['phase'] : '',
			'moved'    => isset($data['moved']) ? (int) $data['moved'] : 0,
			'resolved' => isset($data['resolved']) ? (int) $data['resolved'] : 0,
			'runtime'  => isset($data['runtime']) ? (float) $data['runtime'] : 0.0,
		];
	}

	ksort($stats['children']);

	return $stats;
}

/**
 * syslog_aggregate_worker_stats - collect and sum the per child
 * statistics recorded in the settings table, then prune them.
 *
 * The rows are read with a dedicated fresh SELECT instead of
 * read_config_option(): that helper caches values per process, and the
 * master has already read these same keys while waiting out the
 * references phase, where the moved count is always zero.  The cached
 * references numbers would therefore make the transfer total and the
 * 'Records processed' figure on the Syslog Status tab stay at zero.
 * The settings table lives in the main Cacti database, so the core
 * db helper is required here.
 *
 * @param int    $workers The number of workers that may have run
 * @param string $run_id  The run whose reports count, or '' for any run
 * @param string $phase   The phase whose reports count, or '' for any phase
 *
 * @return array Aggregated moved and resolved totals
 */
function syslog_aggregate_worker_stats($workers, $run_id = '', $phase = '') {
	$moved    = 0;
	$resolved = 0;
	$reported = [];

	$rows = syslog_read_on_primary(fn($connection) => db_fetch_assoc("SELECT `name`, `value`
		FROM settings
		WHERE `name` LIKE 'stats_syslog_child_%'", true, $connection));

	if (!is_array($rows)) {
		$rows = [];
	}

	foreach ($rows as $row) {
		$child = (int) str_replace('stats_syslog_child_', '', $row['name']);

		if ($child < 1 || $child > $workers) {
			continue;
		}

		$data = json_decode((string) $row['value'], true);

		// A report from another run or phase is not this phase's result.
		if (is_array($data) && !syslog_worker_report_matches($row['value'], $run_id, $phase)) {
			continue;
		}

		if (!is_array($data)) {
			cacti_log('WARNING: Ignoring malformed Syslog worker statistics.', false, 'SYSLOG');
			$reported[$child] = false;

			continue;
		}

		$moved    += isset($data['moved']) ? (int) $data['moved'] : 0;
		$resolved += isset($data['resolved']) ? (int) $data['resolved'] : 0;
		$reported[$child] = ($data['success'] ?? false) === true;
	}

	// The settings table lives in the main Cacti database, not the
	// syslog database, so the core helper is required here.
	db_execute("DELETE FROM settings
		WHERE name LIKE 'stats_syslog_child_%'");

	$success = $workers > 0;

	for ($worker = 1; $worker <= $workers; $worker++) {
		if (empty($reported[$worker])) {
			$success = false;
		}
	}

	syslog_status_set('last_worker_moved', $moved);
	syslog_status_set('last_worker_resolved', $resolved);

	return ['moved' => $moved, 'resolved' => $resolved, 'success' => $success];
}

/**
 * Whether the syslog table uses native partitioning.
 *
 * @return bool True when the table definition contains a PARTITION clause.
 */
function syslog_is_partitioned(): bool {
	global $syslogdb_default;

	// see if the table is partitioned
	$syntax = syslog_db_fetch_row("SHOW CREATE TABLE `$syslogdb_default`.`syslog`");

	if (is_array($syntax) && substr_count((string) $syntax['Create Table'], 'PARTITION')) {
		return true;
	} else {
		return false;
	}
}

/**
 * This function will manage old data for non-partitioned tables
 *
 * Traditional (non-partitioned) tables are deprecated.  Existing installs
 * continue to operate, but the maintenance pass logs a throttled warning so
 * the administrator is reminded to migrate to partitioned tables.
 *
 * @return int Number of rows deleted from the syslog tables.
 */
function syslog_traditional_manage() {
	global $syslogdb_default, $syslog_cnn;

	syslog_notice_traditional_tables(false);

	/*
	 * The retention cutoff is computed in UTC with gmdate() so it agrees with
	 * the UTC epoch partition boundaries used by syslog_partition_create().
	 * 'logtime' is a MySQL TIMESTAMP compared against integer UTC boundaries
	 * everywhere else, so a local-time cutoff here could shift the prune
	 * window by the server timezone offset and DST transitions.
	 */

	// determine the oldest date to retain
	$days = (int) read_config_option('syslog_retention');

	if ($days <= 0) {
		return 0;
	}

	$retention = gmdate('Y-m-d', time() - (86400 * $days));

	// delete from the main syslog table first
	syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog` WHERE logtime < ?", [$retention]);

	$syslog_deleted = db_affected_rows($syslog_cnn);

	// now delete from the syslog removed table
	syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_removed` WHERE logtime < ?", [$retention]);

	$syslog_deleted += db_affected_rows($syslog_cnn);

	syslog_debug(sprintf('Deleted %5s, Syslog Message(s) (older than %s)', $syslog_deleted, $retention));

	return $syslog_deleted;
}

/**
 * Whether partition maintenance is currently blocked and why.
 *
 * Reads the telemetry written by syslog_partition_manage(), so the Status
 * page can surface the condition without re-deriving it.
 *
 * @return array{blocked: bool, reason: string} Blocked flag and reason text.
 */
function syslog_partition_blocked_state(): array {
	$status = syslog_status_get();

	$blocked = false;

	if (isset($status['partition_maintenance_blocked']) && is_numeric($status['partition_maintenance_blocked'])) {
		$blocked = (int) $status['partition_maintenance_blocked'] === 1;
	}

	return [
		'blocked' => $blocked,
		'reason'  => isset($status['partition_maintenance_reason']) ? (string) $status['partition_maintenance_reason'] : ''
	];
}

/**
 * Return live partition coverage and dMaxValue occupancy for the Status tab.
 * TABLE_ROWS is an engine estimate, so callers must not present it as an exact
 * count. This is read-only and safe to call while maintenance is blocked.
 *
 * @return array<string, array{coverage_start:string,coverage_end:string,partitions:int,dmax_rows:int|float|null,dmax_bytes:int|float|null,granularity:string}>
 */
function syslog_partition_observability(): array {
	global $syslogdb_default;

	$observability = [];

	foreach (['syslog', 'syslog_removed'] as $table) {
		$observability[$table] = [
			'coverage_start' => '',
			'coverage_end'   => '',
			'partitions'     => 0,
			'dmax_rows'      => null,
			'dmax_bytes'     => null,
			'granularity'    => 'day'
		];

		$rows = syslog_db_fetch_assoc_prepared('SELECT partition_name, table_rows, data_length, index_length
			FROM information_schema.PARTITIONS
			WHERE table_schema = ? AND table_name = ?
			ORDER BY partition_ordinal_position',
			[$syslogdb_default, $table]);

		if (!is_array($rows)) {
			continue;
		}

		$dates = [];

		foreach ($rows as $row) {
			$name = (string) ($row['partition_name'] ?? $row['PARTITION_NAME'] ?? '');

			// Daily labels are YYYYMMDD and hourly labels YYYYMMDDHH.
			if (preg_match('/^(?:d(\d{8})|h(\d{10}))$/', $name, $matches) === 1) {
				$dates[] = $matches[1] !== '' ? $matches[1] : $matches[2];

				if ($name[0] === 'h') {
					$observability[$table]['granularity'] = 'hour';
				}
			}

			if ($name !== 'dMaxValue') {
				continue;
			}

			$dmax_rows  = $row['table_rows'] ?? $row['TABLE_ROWS'] ?? null;
			$data       = $row['data_length'] ?? $row['DATA_LENGTH'] ?? null;
			$index      = $row['index_length'] ?? $row['INDEX_LENGTH'] ?? null;

			$observability[$table]['dmax_rows']  = is_numeric($dmax_rows) ? $dmax_rows + 0 : null;
			$observability[$table]['dmax_bytes'] = is_numeric($data) && is_numeric($index) ? $data + $index : null;
		}

		sort($dates, SORT_STRING);
		$observability[$table]['partitions']     = count($dates);
		$observability[$table]['coverage_start'] = $dates[0] ?? '';
		$observability[$table]['coverage_end']   = $dates[count($dates) - 1] ?? '';
	}

	return $observability;
}

/**
 * Persist the latest partition-maintenance outcome and a bounded history.
 *
 * @param bool                 $successful True when both tables reached the configured horizon.
 * @param array<string, array> $recovery   Per-table syslog_partition_recover() results.
 * @param int                  $pruned     Partitions pruned in this run.
 * @param string               $reason     Failure or deferral reason.
 *
 * @return void
 */
function syslog_partition_maintenance_record(bool $successful, array $recovery, int $pruned, string $reason = ''): void {
	$status   = syslog_status_get();
	$now      = time();
	$created  = 0;
	$missing  = 0;
	$progress = [];

	foreach (['syslog', 'syslog_removed'] as $table) {
		$state         = is_array($recovery[$table] ?? null) ? $recovery[$table] : [];
		$table_created = isset($state['created']) && is_numeric($state['created']) ? (int) $state['created'] : 0;
		$table_missing = isset($state['missing']) && is_numeric($state['missing']) ? (int) $state['missing'] : 0;

		$created += $table_created;
		$missing += $table_missing;
		$progress[$table] = [
			'created'   => $table_created,
			'missing'   => $table_missing,
			'deferred'  => !empty($state['retention_deferred']),
			'dmax_risk' => !empty($state['dmax_risk'])
		];
	}

	$event = [
		'time'       => $now,
		'successful' => $successful,
		'created'    => $created,
		'missing'    => $missing,
		'pruned'     => $pruned,
		'reason'     => $reason
	];
	$history   = json_decode($status['partition_maintenance_history'] ?? '', true);
	$history   = is_array($history) ? $history : [];
	$history[] = $event;
	$history   = array_slice($history, -10);

	syslog_status_set('partition_maintenance_last_attempt', $now);
	syslog_status_set('partition_maintenance_outcome', $successful ? 'success' : 'deferred');
	syslog_status_set('partition_recovery_progress', (string) json_encode($progress));
	syslog_status_set('partition_maintenance_history', (string) json_encode($history));

	if ($successful) {
		syslog_status_set('partition_maintenance_last_success', $now);
	}
}

/**
 * syslog_partition_manage - Manage the partitions for both syslog tables.
 *
 * The run is fail-safe: when syslog_partition_report_state() reports an
 * invalid or incomplete partition layout for either table, or when the
 * creation of a required partition fails, every further partition action
 * (creation, retention pruning) is skipped.  Writes continue through the
 * dMaxValue safety partition, which is never removed.
 *
 * Missing future partitions are recovered in bounded steps: at most
 * 'syslog_partition_recover_limit' partitions per table per run are
 * created, so a large gap heals over several poller cycles instead of
 * issuing one long-running ALTER TABLE chain.  Retention pruning only
 * runs once the full future horizon exists again.  A run that stops only at
 * that limit is progress: it logs a NOTE and leaves maintenance unblocked,
 * so the pipeline health stays up.
 *
 * @return int Number of rows removed by partition pruning.
 */
function syslog_partition_manage(): int {
	$syslog_deleted = 0;
	$ahead_days     = syslog_partition_ahead_days();
	syslog_status_set('partition_maintenance_last_attempt', time());

	// Always create partitions ahead of time to avoid midnight races.
	$base_time = time() + 7200;

	// Fail safe: refuse to touch partitions while metadata looks wrong.
	foreach (['syslog', 'syslog_removed'] as $table) {
		if (!syslog_partition_report_state($table)) {
			$reason = __('Partition layout for %s is invalid or incomplete; partition maintenance stopped. Verify the partition metadata with SHOW CREATE TABLE and, if required, rebuild the partitions; writes continue into the dMaxValue safety partition.', $table, 'syslog');

			cacti_log("SYSLOG ERROR: $reason", false, 'SYSLOG');

			syslog_status_set('partition_maintenance_blocked', 1);
			syslog_status_set('partition_maintenance_reason', $reason);
			syslog_partition_maintenance_record(false, [], 0, $reason);

			return 0;
		}
	}

	// Bounded recovery: heal missing future partitions a few at a time. Each
	// table follows its existing layout until cli/upgrade_partitioning.php
	// applies a changed partitioning level.
	$granularity = syslog_partition_layout_granularity('syslog');
	$recovery    = syslog_partition_recover('syslog', $base_time, syslog_partition_ahead_days_for($granularity, $ahead_days), $granularity);

	if ($recovery['stop_reason'] === '') {
		$recovery_removed = syslog_partition_remove('syslog');
	} else {
		$recovery_removed = 0;
	}

	$granularity = syslog_partition_layout_granularity('syslog_removed');
	$recovery2   = syslog_partition_recover('syslog_removed', $base_time, syslog_partition_ahead_days_for($granularity, $ahead_days), $granularity);

	if ($recovery2['stop_reason'] === '') {
		$recovery2_removed = syslog_partition_remove('syslog_removed');
	} else {
		$recovery2_removed = 0;
	}

	$recoveries = ['syslog' => $recovery, 'syslog_removed' => $recovery2];
	$removed    = $recovery_removed + $recovery2_removed;
	$stopped    = array_filter($recoveries, fn ($state) => $state['stop_reason'] !== '');
	$failed     = array_filter($stopped, fn ($state) => !$state['limited']);

	if (!$stopped) {
		// All partitions for both tables are healthy; clear any block.
		syslog_status_set('partition_maintenance_blocked', 0);
		syslog_status_set('partition_maintenance_reason', '');
		syslog_partition_maintenance_record(true, $recoveries, $removed);

		return $removed;
	}

	// Report the first failed recovery, or else the first one still catching up.
	$failed_table    = (string) array_key_first($failed ?: $stopped);
	$recovery_failed = $recoveries[$failed_table];

	$reason = sprintf(
		'%s: %s; %s; %s',
		$failed_table,
		$recovery_failed['stop_reason'],
		__('remaining partition gap: %d partition(s)', $recovery_failed['missing'], 'syslog'),
		$recovery_failed['retention_deferred'] ? __('retention pruning deferred until the future horizon is restored', 'syslog') : __('no retention deferral', 'syslog')
	);

	if ($recovery_failed['dmax_risk']) {
		$reason .= '; ' . __('new records are accumulating in the dMaxValue safety partition', 'syslog');
	}

	// A gap larger than the per-run limit, as after an upgrade, is filled over the next runs: progress, not a fault.
	if (!$failed) {
		cacti_log("SYSLOG NOTE: Partition catch-up for '$failed_table' continues at the next run: $reason", false, 'SYSLOG');

		syslog_status_set('partition_maintenance_blocked', 0);
		syslog_status_set('partition_maintenance_reason', '');
		syslog_partition_maintenance_record(false, $recoveries, $removed, $reason);

		return $removed;
	}

	cacti_log("SYSLOG ERROR: Partition recovery for '$failed_table' stopped early: $reason", false, 'SYSLOG');

	syslog_status_set('partition_maintenance_blocked', 1);
	syslog_status_set('partition_maintenance_reason', $reason);
	syslog_partition_maintenance_record(false, $recoveries, $removed, $reason);

	return $removed;
}

/**
 * syslog_partition_recover - Create missing partitions up to a bounded
 * number per run, stopping safely at the first failure.
 *
 * The future write horizon is what protects retention pruning: only when
 * every partition through the configured ahead-days horizon exists may old
 * partitions be pruned, otherwise data would be dropped without a
 * replacement window.  The dMaxValue partition stays in place as the
 * write-path safety net the whole time.
 *
 * @param string $table       The table to maintain.
 * @param int    $base_time   Base timestamp for the maintenance window.
 * @param int    $ahead_days  Number of future days to maintain.
 * @param string $granularity The table's partitioning level, 'hour' or 'day'.
 *
 * @return array{created: int, missing: int, stop_reason: string, retention_deferred: bool, limited: bool, dmax_risk: bool}
 *         limited is true when the run stopped only at the per-run limit.
 *         Recovery telemetry: partitions created this run, the remaining
 *         gap, why the run stopped, whether retention was deferred, and
 *         whether writes landed in dMaxValue.
 */
function syslog_partition_recover($table, $base_time, $ahead_days, $granularity = 'day') {
	$limit = read_config_option('syslog_partition_recover_limit');

	if (!is_numeric($limit) || (int) $limit < 1) {
		$limit = 3;
	}

	$limit = (int) $limit;

	if ($limit > 31) {
		$limit = 31;
	}

	$created      = 0;
	$missing      = 0;
	$stop         = '';
	$limited      = false;
	$dmax_risk    = false;
	$period       = syslog_partition_periods()[$granularity] ?? 86400;
	$steps        = intdiv((int) $ahead_days * 86400, $period);

	/*
	 * syslog_partition_check() compares a period's boundary with the highest
	 * existing one, so missing periods always form a suffix of the window.
	 * Checking the horizon first keeps the steady state to one check, and a
	 * binary search finds the first gap without probing every hourly period.
	 */
	if (!syslog_partition_check($table, $base_time + $steps * $period, $granularity)) {
		return [
			'created'            => 0,
			'missing'            => 0,
			'stop_reason'        => '',
			'retention_deferred' => false,
			'limited'            => false,
			'dmax_risk'          => false
		];
	}

	$first = 0;
	$last  = $steps;

	while ($first < $last) {
		$middle = intdiv($first + $last, 2);

		if (syslog_partition_check($table, $base_time + $middle * $period, $granularity)) {
			$last = $middle;
		} else {
			$first = $middle + 1;
		}
	}

	$need_ahead = $steps - $first + 1;

	for ($step = $first; $step <= $steps; $step++) {
		$time = $base_time + ($step * $period);

		if ($created >= $limit) {
			$missing = $need_ahead - $created;
			$stop    = __('per run recovery limit reached', 'syslog');
			$limited = true;

			break;
		}

		$missing = $need_ahead - $created;

		if (!syslog_partition_create($table, $time, $create_reason, $granularity)) {
			$stop = $create_reason !== '' ? $create_reason : __('partition creation failed', 'syslog');
			/*
			 * When the next concrete partition is still missing, every new
			 * write lands in dMaxValue until the gap is healed; the
			 * retention prune stays deferred too.
			 */
			$dmax_risk = true;

			break;
		}

		$created++;
	}

	if ($stop === '') {
		$missing = 0;
	}

	return [
		'created'            => $created,
		'missing'            => $missing,
		'stop_reason'        => $stop,
		'retention_deferred' => $stop !== '',
		'limited'            => $limited,
		'dmax_risk'          => $dmax_risk
	];
}

/**
 * Return the configured number of future daily partitions to maintain.
 *
 * @return int Days ahead to pre-create.
 */
function syslog_partition_ahead_days() {
	$ahead_days = read_config_option('syslog_partition_ahead_days');

	if ($ahead_days === '' || !is_numeric($ahead_days)) {
		$ahead_days = 3;
	}

	$ahead_days = (int) $ahead_days;

	if ($ahead_days < 1 || $ahead_days > 7) {
		$ahead_days = 3;
	}

	return $ahead_days;
}

/**
 * Whether the master processing run that launched a transfer worker is still
 * alive. Transfer workers check this before writing, so an orphaned child
 * never writes after its master has gone (for example while a partition
 * rebuild runs). Unlike GET_LOCK()/IS_USED_LOCK(), a local process check does
 * not depend on which cluster node a database connection is routed to.
 *
 * @param int $pid The master processing run's process id.
 *
 * @return bool
 */
function syslog_processing_master_alive(int $pid): bool {
	return $pid > 0 && cacti_process_still_running($pid);
}

/**
 * Whether a live $pid can be a process that borrows the ('syslog', 'master')
 * registration: any PHP process (the poller, syslog_process.php,
 * syslog_batch_transfer.php, syslog_counter.php, syslog_recovery.php and the
 * cli/ scripts all run on the PHP CLI) or a web server running an on-demand
 * table repair. Only used once the holder's registration has expired, to tell
 * a slow holder from an unrelated program that reused the pid.
 *
 * @param int $pid The registered holder's process id.
 *
 * @return bool False only when /proc shows an unrelated program.
 */
function syslog_master_holder_is_peer(int $pid): bool {
	$cmdline = is_readable('/proc/' . $pid . '/cmdline') ? @file_get_contents('/proc/' . $pid . '/cmdline') : false;

	// Without /proc the holder cannot be shown to be unrelated.
	return !is_string($cmdline) || $cmdline === '' || preg_match('#php|apache|httpd#i', basename(explode("\0", $cmdline)[0])) === 1;
}

/**
 * The script file a PHP command line runs, from the arguments after the PHP
 * binary: the value of -f, or the first argument that is not an option. Inline
 * code (-r, -R, -B, -E), interactive or server modes, a script read from
 * standard input and any option not recognised here give null, since a file
 * name among such arguments is only data.
 *
 * @param array<int, string> $args The arguments after the PHP binary.
 *
 * @return string|null The script path as given, or null when there is none.
 */
function syslog_php_cli_script(array $args): ?string {
	for ($i = 0, $count = count($args); $i < $count; $i++) {
		$arg = $args[$i];

		if ($arg === '' || $arg[0] !== '-') {
			return $arg === '' ? null : $arg;
		}

		if (in_array($arg, ['-n', '-e', '-q', '-C', '-H'], true)) {
			continue;
		}

		$flag = substr($arg, 0, 2);

		// Options with a value, attached or as the next argument.
		if (in_array($flag, ['-c', '-d', '-z', '-f'], true)) {
			$value = strlen($arg) > 2 ? substr($arg, 2) : ($args[++$i] ?? '');

			if ($flag === '-f') {
				return $value === '' ? null : $value;
			}

			continue;
		}

		return null;
	}

	return null;
}

/**
 * Whether /proc shows that $pid is a PHP process running the same script file
 * as this process. Its executable must be PHP and the script it runs, resolved
 * against its own working directory, must be the same real path as ours;
 * anything that cannot be read or parsed counts as different, so an ambiguous
 * holder is never signalled. Cacti before 1.2.32 and the plugin's fallback
 * only test that a pid exists, which would signal any program that reused it.
 *
 * @param int $pid The registered holder's process id.
 *
 * @return bool False when the script differs or cannot be established.
 */
function syslog_master_holder_same_script(int $pid): bool {
	$script  = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
	$self    = $script === '' ? false : realpath($script);
	$proc    = '/proc/' . $pid;

	if ($self === false || !@is_dir($proc)) {
		return false;
	}

	$exe     = @readlink($proc . '/exe');
	$cwd     = @readlink($proc . '/cwd');
	$cmdline = is_readable($proc . '/cmdline') ? @file_get_contents($proc . '/cmdline') : false;

	if (!is_string($exe) || !is_string($cwd) || !is_string($cmdline) || stripos(basename($exe), 'php') === false) {
		return false;
	}

	$run = syslog_php_cli_script(array_slice(explode("\0", rtrim($cmdline, "\0")), 1));

	return $run !== null && realpath($run[0] === '/' ? $run : $cwd . '/' . $run) === $self;
}

/**
 * Whether this host registered the ('syslog', 'master') row in $holder, so its
 * pid names a process here. Cacti records the registering host from 1.2.32's
 * process registry on; a row from an older core counts as local, as in core.
 *
 * @param array $holder The processes row.
 *
 * @return bool
 */
function syslog_master_holder_is_local(array $holder): bool {
	return !function_exists('cacti_process_registry_row_is_local') || cacti_process_registry_row_is_local($holder);
}

/**
 * Whether the ('syslog', 'master') registration in $holder may be removed so
 * another process can claim it.
 *
 * A holder within its timeout is kept for as long as its process exists,
 * whatever it runs. When liveness cannot be tested here, because posix_kill()
 * is unavailable or another host registered the entry, only an expired entry
 * is retired, and it is never signalled. An expired holder that /proc shows to
 * run this same script is signalled, as register_process_start() would, but
 * its entry is kept until it has exited; an expired holder that is another PHP
 * or web server process is kept, and logged as an error so the stall is seen;
 * only an exited holder or an unrelated program that reused the pid is retired.
 *
 * @param array $holder The processes row, with 'expired' and 'overdue' columns.
 *
 * @return bool Whether the registration may be retired.
 */
function syslog_master_holder_retirable(array $holder): bool {
	$pid     = (int) $holder['pid'];
	$expired = (bool) $holder['expired'];

	// Null when liveness cannot be tested here; EPERM (1) means the process exists under another user.
	$alive = syslog_master_holder_is_local($holder) && function_exists('posix_kill') ? $pid > 0 && (posix_kill($pid, 0) || posix_get_last_error() === 1) : null;

	// The server can still be running a statement an exited holder started.
	if ($alive === false) {
		syslog_master_holder_end_connection($holder);

		return true;
	}

	// Liveness unknown: retired only once expired, and never signalled.
	if ($alive === null) {
		return $expired;
	}

	if (!$expired) {
		return false;
	}

	if (syslog_master_holder_same_script($pid)) {
		cacti_log(sprintf('ERROR: Syslog master process %d exceeded its %d second timeout and is being ended.', $pid, (int) $holder['timeout']), false, 'SYSLOG');

		cacti_process_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
		syslog_master_holder_end_connection($holder);

		return false;
	}

	if (!syslog_master_holder_is_peer($pid)) {
		return true;
	}

	syslog_master_holder_report_kept($holder);

	return false;
}

/**
 * Log that an expired, live ('syslog', 'master') holder is kept because it
 * cannot be shown to run this script, as on a host without /proc or when the
 * holder belongs to another user. Its registration is not retired: the holder
 * may still be working, and removing the row would let a second master run
 * beside it. Logged once per holder in each run.
 *
 * @param array $holder The processes row, with 'overdue' seconds past its timeout.
 *
 * @return void
 */
function syslog_master_holder_report_kept(array $holder): void {
	static $reported = [];

	$key = $holder['pid'] . ':' . $holder['started'];

	if (isset($reported[$key])) {
		return;
	}

	$reported[$key] = true;

	cacti_log(sprintf('ERROR: Syslog master process %d is %d seconds past its %d second timeout and still running, but it cannot be confirmed to run this script, so it is not ended and Syslog processing waits for it. If it is hung, end process %d (as root if another user started it); the next run then takes over.', (int) $holder['pid'], (int) $holder['overdue'], (int) $holder['timeout'], (int) $holder['pid']), false, 'SYSLOG');
}

/**
 * End the database connection a local master holder recorded, through Cacti's
 * cacti_process_kill_db_connection(), which only ends it while the server has
 * been up since the holder registered. Cores before 1.2.32 record none.
 *
 * @param array $holder The processes row.
 *
 * @return void
 */
function syslog_master_holder_end_connection(array $holder): void {
	if (function_exists('cacti_process_kill_db_connection')) {
		cacti_process_kill_db_connection($holder);
	}
}

/**
 * Claim the ('syslog', 'master') registration that serializes
 * syslog_process.php, syslog_batch_transfer.php, cli/upgrade_partitioning.php,
 * cli/syslog_schema.php and on-demand table repair for one poller.
 *
 * From Cacti 1.2.32 the registry has a unique task key and register_process()
 * reports whether its insert won, so the claim itself is the atomic step. A
 * losing caller only ever retires the exact row (its id, pid and start time) of a
 * holder syslog_master_holder_retirable() allows, then retries the insert, so
 * two callers that both find a stale holder still admit only one. Older Cacti
 * has no unique key, so the same check and the registration run under a named
 * lock instead.
 *
 * Release with syslog_master_release(), which removes only this process's row.
 *
 * @param int $poller_id The poller whose master registration to claim.
 * @param int $timeout   Seconds after which the registration counts as expired.
 *
 * @return bool True when this process now holds the registration.
 */
function syslog_master_claim(int $poller_id, int $timeout): bool {
	if (function_exists('cacti_process_registry_ensure_table') && cacti_process_registry_ensure_table()) {
		return syslog_master_claim_attempt($poller_id, $timeout, true);
	}

	$lock = (int) db_fetch_cell_prepared("SELECT GET_LOCK(CONCAT('syslog-master:', SHA1(CONCAT(DATABASE(), ':', ?))), 5)", [$poller_id]);

	if ($lock !== 1) {
		return false;
	}

	try {
		return syslog_master_claim_attempt($poller_id, $timeout, false);
	} finally {
		db_fetch_cell_prepared("SELECT RELEASE_LOCK(CONCAT('syslog-master:', SHA1(CONCAT(DATABASE(), ':', ?))))", [$poller_id]);
	}
}

/**
 * The body of syslog_master_claim().
 *
 * @param int  $poller_id The poller whose master registration to claim.
 * @param int  $timeout   Seconds after which the registration counts as expired.
 * @param bool $unique    Whether the registry's unique task key admits one
 *                        insert; otherwise the caller holds the named lock.
 *
 * @return bool True when this process now holds the registration.
 */
function syslog_master_claim_attempt(int $poller_id, int $timeout, bool $unique): bool {
	$pid = (int) getmypid();

	// The second attempt follows retiring a holder that is gone.
	for ($attempt = 0; $attempt < 2; $attempt++) {
		if ($unique && register_process('syslog', 'master', $poller_id, $pid, $timeout)) {
			return true;
		}

		// timeout is unsigned, so overdue is computed signed: an unexpired
		// holder's negative value would otherwise be an out-of-range error.
		$holder = db_fetch_row_prepared('SELECT *,
			UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP() AS expired,
			CAST(UNIX_TIMESTAMP() AS SIGNED) - CAST(UNIX_TIMESTAMP(started) AS SIGNED) - CAST(timeout AS SIGNED) AS overdue
			FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?',
			['syslog', 'master', $poller_id]);

		if (!cacti_sizeof($holder)) {
			// The named lock keeps this check and insert together. Older cores'
			// register_process() reports nothing, so read back whether the row is ours.
			if (!$unique) {
				register_process('syslog', 'master', $poller_id, $pid, $timeout);

				return (int) db_fetch_cell_prepared('SELECT COUNT(*)
					FROM processes
					WHERE tasktype = ?
					AND taskname = ?
					AND taskid = ?
					AND pid = ?',
					['syslog', 'master', $poller_id, $pid]) > 0;
			}

			// Released between the insert and this read.
			continue;
		}

		// A row with this pid from another host names a different process.
		if (((int) $holder['pid'] === $pid && syslog_master_holder_is_local($holder)) || !syslog_master_holder_retirable($holder)) {
			return false;
		}

		// The row's own id, where the core has one, with its pid and start time:
		// never a row another caller or host registered after this read.
		$params = ['syslog', 'master', $poller_id, (int) $holder['pid'], $holder['started'], $holder['id'] ?? 0];

		db_execute_prepared('DELETE FROM processes
			WHERE tasktype = ?
			AND taskname = ?
			AND taskid = ?
			AND pid = ?
			AND started = ?' . (isset($holder['id']) ? '
			AND id = ?' : ''),
			isset($holder['id']) ? $params : array_slice($params, 0, 5));
	}

	return false;
}

/**
 * Release a registration taken by syslog_master_claim(). Only this process's
 * row is removed, so a run whose row was retired cannot release its successor.
 *
 * @param int $poller_id The poller whose master registration to release.
 *
 * @return void
 */
function syslog_master_release(int $poller_id): void {
	unregister_process('syslog', 'master', $poller_id, (int) getmypid());
}

/**
 * Hold a Syslog task in Cacti's process registry instead of a named lock.
 *
 * GET_LOCK() belongs to one database server, so two Galera nodes can grant
 * the same lock (#502). From Cacti 1.2.32 the registry is an InnoDB table with
 * a unique task key, and register_process() reports whether its insert won,
 * so one holder is admitted across the cluster. Older Cacti has neither, and
 * the caller keeps its named lock.
 *
 * register_process_start() is not used: it treats a holder running another
 * script as dead and takes over, and signals a holder that outlives its
 * timeout. Here a holder is never signalled. Cacti's poller maintenance
 * removes the entry of a holder that died on this host. An entry older than
 * $timeout seconds is retired as well, so $timeout must exceed the longest
 * legitimate run, except that with $pid_is_local an expired entry is kept
 * while its process still runs and a slow holder is never replaced.
 *
 * $pid_is_local is only for tasks that run from the command line and whose
 * $taskid is this host's poller id: the entry's pid then names a process on
 * this host and can be probed here. A task a web request can take keeps the
 * expiry on age alone, because a PHP-FPM worker's pid outlives the request.
 *
 * @param string $task         Task name, unique among Syslog tasks.
 * @param int    $taskid       The collector whose data the task protects.
 * @param int    $wait         Seconds to wait for another holder; 0 tries once.
 * @param int    $timeout      Seconds after which the entry counts as abandoned.
 * @param bool   $pid_is_local Retire an expired entry only once its process
 *                             has exited.
 *
 * @return bool|null Whether the task was acquired, or null when the caller
 *                   must use its named lock.
 */
function syslog_task_lock(string $task, int $taskid, int $wait, int $timeout, bool $pid_is_local = false): ?bool {
	if (!function_exists('cacti_process_registry_ensure_table') || !cacti_process_registry_ensure_table()) {
		return null;
	}

	$clock    = $GLOBALS['syslog_task_lock_clock'] ?? 'syslog_task_lock_clock';
	$deadline = $clock(0) + $wait;

	while (true) {
		if (register_process('syslog', $task, $taskid, (int) getmypid(), $timeout)) {
			return true;
		}

		if ($pid_is_local) {
			$pid = db_fetch_cell_prepared('SELECT pid FROM processes
				WHERE tasktype = ? AND taskname = ? AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['syslog', $task, $taskid]);

			/* As in cacti_process_registry_prune(): a bare signal-0 probe, where
			 * EPERM also means running; without posix_kill() nothing can be
			 * shown to have exited, so the holder counts as running. */
			$swept = is_numeric($pid) && function_exists('posix_kill') && !cacti_process_signalable((int) $pid)
				&& db_execute_prepared('DELETE FROM processes
					WHERE tasktype = ? AND taskname = ? AND taskid = ? AND pid = ?
					AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
					['syslog', $task, $taskid, (int) $pid]);
		} else {
			$swept = db_execute_prepared('DELETE FROM processes
				WHERE tasktype = ? AND taskname = ? AND taskid = ?
				AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()',
				['syslog', $task, $taskid]);
		}

		if ($swept && db_affected_rows() > 0 && register_process('syslog', $task, $taskid, (int) getmypid(), $timeout)) {
			return true;
		}

		if ($clock(0) >= $deadline) {
			return false;
		}

		$clock(250000);
	}
}

/**
 * Pause, then read the time, for syslog_task_lock(). Unit tests put a fake
 * clock in $GLOBALS['syslog_task_lock_clock'] so a wait costs no real time.
 *
 * @param int $usec Microseconds to pause; 0 only reads the time.
 *
 * @return float The current Unix time.
 */
function syslog_task_lock_clock(int $usec): float {
	usleep($usec);

	return microtime(true);
}

/**
 * Release a task taken by syslog_task_lock(). Only this process's entry is
 * removed, so a holder whose entry was retired cannot release its successor.
 *
 * @param string $task   Task name passed to syslog_task_lock().
 * @param int    $taskid Task id passed to syslog_task_lock().
 *
 * @return void
 */
function syslog_task_unlock(string $task, int $taskid): void {
	unregister_process('syslog', $task, $taskid, (int) getmypid());
}

/**
 * Supported partition sizes, in seconds.
 *
 * @return array<string, int> Partition size keyed by level.
 */
function syslog_partition_periods(): array {
	return ['hour' => 3600, 'day' => 86400];
}

/**
 * The partitioning level chosen in Settings. It is applied to the tables only
 * by cli/upgrade_partitioning.php; maintenance follows the existing layout.
 *
 * @return string 'hour' or 'day'.
 */
function syslog_partition_requested_granularity(): string {
	return read_config_option('syslog_partition_granularity') === 'hour' ? 'hour' : 'day';
}

/**
 * The partitioning level a table actually uses, read from its partition names.
 *
 * @param string $table  The partitioned table.
 * @param bool   $strict Return '' rather than 'day' when the lookup fails.
 *
 * @return string 'hour' when the table has hYYYYMMDDHH partitions, otherwise 'day'.
 */
function syslog_partition_layout_granularity(string $table, bool $strict = false): string {
	global $syslogdb_default;

	$hourly = syslog_db_fetch_cell_prepared("SELECT COUNT(*) FROM information_schema.PARTITIONS
		WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND PARTITION_NAME LIKE 'h%'",
		[$syslogdb_default, $table]);

	if (!is_numeric($hourly) && $strict) {
		return '';
	}

	return is_numeric($hourly) && (int) $hourly > 0 ? 'hour' : 'day';
}

/**
 * Name of the UTC partition that holds a time: hYYYYMMDDHH or dYYYYMMDD.
 *
 * @param string $granularity 'hour' or 'day'.
 * @param int    $time        Epoch seconds.
 *
 * @return string The partition name.
 */
function syslog_partition_name(string $granularity, int $time): string {
	return $granularity === 'hour' ? 'h' . gmdate('YmdH', $time) : 'd' . gmdate('Ymd', $time);
}

/**
 * Days of future partitions to keep for a level. Like MacTrack, hourly tables
 * keep at least two days ahead so splitting the empty dMaxValue stays instant
 * even when maintenance runs late.
 *
 * @param string   $granularity 'hour' or 'day'.
 * @param int|null $ahead_days  The pre-create window, or null for the setting.
 *
 * @return int Days ahead to pre-create.
 */
function syslog_partition_ahead_days_for(string $granularity, ?int $ahead_days = null): int {
	$ahead_days = $ahead_days ?? syslog_partition_ahead_days();

	return $granularity === 'hour' ? max(2, $ahead_days) : $ahead_days;
}

/**
 * Most partitions a table may have on a database server: 8192, or 1024 before
 * MariaDB 10.0.4 and MySQL 5.7.
 *
 * @param string|null $version A VERSION() string, or null to query the Syslog database.
 *
 * @return int The partition limit, dMaxValue included.
 */
function syslog_partition_server_limit(?string $version = null): int {
	$version = $version ?? (string) syslog_db_fetch_cell('SELECT VERSION()');
	$mariadb = stripos($version, 'mariadb') !== false;

	// Some clients report MariaDB as "5.5.5-10.x" for old MySQL replication peers.
	if (preg_match('/^(?:5\.5\.5-)?(\d+\.\d+(?:\.\d+)?)/', $version, $match) !== 1) {
		return 1024;
	}

	return version_compare($match[1], $mariadb ? '10.0.4' : '5.7.0', '>=') ? 8192 : 1024;
}

/**
 * Partitions one table needs: the retained days, today, the pre-create window
 * and dMaxValue.
 *
 * @param string $granularity    'hour' or 'day'.
 * @param int    $retention_days Days of retention; 0 is Indefinite.
 * @param int    $ahead_days     The pre-create window in days.
 *
 * @return int|null The partition count, or null when retention is Indefinite.
 */
function syslog_partition_projected_count(string $granularity, int $retention_days, int $ahead_days): ?int {
	if ($retention_days < 1) {
		return null;
	}

	$per_day = intdiv(86400, syslog_partition_periods()[$granularity] ?? 86400);

	return $per_day * ($retention_days + syslog_partition_ahead_days_for($granularity, $ahead_days) + 1) + 1;
}

/**
 * Explain why a partitioning level, retention and pre-create window cannot be
 * used together on a server, or return an empty string when they fit.
 *
 * @param string     $granularity    'hour' or 'day'.
 * @param int|string $retention_days Days of retention; 0 is Indefinite.
 * @param int|string $ahead_days     The pre-create window in days.
 * @param int        $limit          The server partition limit.
 *
 * @return string The error, or '' when the combination is supported.
 */
function syslog_partition_settings_error(string $granularity, $retention_days, $ahead_days, int $limit): string {
	if (!isset(syslog_partition_periods()[$granularity])) {
		return __('Unknown partitioning level; choose Hourly or Daily.', 'syslog');
	}

	if (!is_numeric($retention_days) || (int) $retention_days < 0) {
		return __('The Syslog retention is invalid.', 'syslog');
	}

	$ahead_days = is_numeric($ahead_days) && (int) $ahead_days >= 1 && (int) $ahead_days <= 7 ? (int) $ahead_days : 3;

	if ($granularity === 'hour' && (int) $retention_days === 0) {
		return __('Hourly partitioning cannot be used with Indefinite retention, which would need an unbounded number of partitions. Choose a retention period or Daily partitioning.', 'syslog');
	}

	$count = syslog_partition_projected_count($granularity, (int) $retention_days, $ahead_days);

	if ($count !== null && $count > $limit) {
		return __('%s partitioning with %s days of retention and a %s day pre-create window needs %s partitions per table, which exceeds this database server\'s limit of %s partitions. Reduce the retention, shorten the pre-create window, or choose Daily partitioning.',
			$granularity === 'hour' ? __('Hourly', 'syslog') : __('Daily', 'syslog'),
			number_format((int) $retention_days), number_format(syslog_partition_ahead_days_for($granularity, $ahead_days)),
			number_format($count), number_format($limit), 'syslog');
	}

	return '';
}

/**
 * The partitioning levels existing message tables use.
 *
 * @param string[] $tables The tables to inspect.
 *
 * @return string[]|null Distinct levels, empty when none of the tables exists,
 *                       or null when a table's level could not be read.
 */
function syslog_partition_existing_layouts(array $tables = ['syslog', 'syslog_removed']): ?array {
	$layouts = [];

	foreach ($tables as $table) {
		if (syslog_db_table_exists($table, false)) {
			$layout = syslog_partition_layout_granularity($table, true);

			if ($layout === '') {
				return null;
			}

			$layouts[] = $layout;
		}
	}

	return array_values(array_unique($layouts));
}

/**
 * Check retention and the pre-create window against the requested level and
 * every level the tables still use. Maintenance follows the existing layout
 * until cli/upgrade_partitioning.php rebuilds it, so both must fit.
 *
 * @param string     $requested      The requested level, 'hour' or 'day'.
 * @param int|string $retention_days Days of retention; 0 is Indefinite.
 * @param int|string $ahead_days     The pre-create window in days.
 * @param int        $limit          The server partition limit.
 * @param string[]   $layouts        The levels the existing tables use.
 *
 * @return string The error, or '' when every level fits.
 */
function syslog_partition_levels_error(string $requested, $retention_days, $ahead_days, int $limit, array $layouts): string {
	$error = syslog_partition_settings_error($requested, $retention_days, $ahead_days, $limit);

	foreach (array_diff($layouts, [$requested]) as $layout) {
		if ($error !== '') {
			break;
		}

		$error = syslog_partition_settings_error($layout, $retention_days, $ahead_days, $limit);

		if ($error !== '') {
			$error = __('The tables still use %s partitions until cli/upgrade_partitioning.php rebuilds them.',
				$layout === 'hour' ? __('Hourly', 'syslog') : __('Daily', 'syslog'), 'syslog') . ' ' . $error;
		}
	}

	return $error;
}

/**
 * Check install or upgrade options against the server partition limit.
 *
 * @param array<string, mixed> $options  The install options.
 * @param int|null             $limit    The server partition limit, or null to query it.
 * @param string[]|null        $layouts  The existing tables' levels, or null to read them.
 *
 * @return string The error, or '' when the options fit.
 */
function syslog_partition_install_error(array $options, ?int $limit = null, ?array $layouts = null): string {
	// A truncate drops and recreates both message tables, so no old layout remains.
	if (($options['upgrade_type'] ?? '') === 'truncate') {
		$layouts = [];
	}

	$layouts = $layouts ?? syslog_partition_existing_layouts();

	if ($layouts === null) {
		return __('The partitioning level of the existing Syslog tables could not be read.', 'syslog');
	}

	return syslog_partition_levels_error(
		// Match syslog_setup_table_new(): a submitted level wins over the saved one.
		isset($options['partitioning']) ? ($options['partitioning'] === 'hour' ? 'hour' : 'day') : syslog_partition_requested_granularity(),
		$options['days'] ?? read_config_option('syslog_retention'),
		read_config_option('syslog_partition_ahead_days'),
		$limit ?? syslog_partition_server_limit(),
		$layouts
	);
}

/**
 * Upper logtime bound added to every message query. Messages cannot be newer
 * than now, so the empty future partitions are always pruned, whatever the
 * filter's own range says.
 *
 * @param int|null $now The current time, for tests.
 *
 * @return string The SQL condition.
 */
function syslog_logtime_upper_bound_sql(?int $now = null): string {
	// Exclusive bound one second ahead keeps fractional seconds of the current second.
	return 'logtime < FROM_UNIXTIME(' . (($now ?? time()) + 1) . ')';
}

/**
 * Validate tables that support partition maintenance.
 *
 * Any value added to the allowlist MUST match ^[a-z_]+$ so it is safe
 * for identifier interpolation in DDL statements (MySQL does not support
 * parameter binding for identifiers).
 *
 * The untyped signature is intentional: security tests assert it exactly.
 *
 * @param mixed $table The table name to validate.
 *
 * @return bool True when the table may be used in partition DDL.
 */
function syslog_partition_table_allowed($table) {
	if (!in_array($table, ['syslog', 'syslog_removed'], true)) {
		return false;
	}

	// Defense-in-depth: reject values unsafe for identifier interpolation.
	if (!preg_match('/^[a-z_]+$/', $table)) {
		return false;
	}

	return true;
}

/**
 * Split the incoming batch into worker slices holding about the same number
 * of rows.
 *
 * Splitting the seq range evenly can leave most rows to one worker, since
 * gaps in the range (rows removed, rows kept from an earlier batch) are not
 * spread evenly. Each boundary is instead the seq of the row at that share
 * of the batch, read in seq order from the status index or, with $retried,
 * the primary key.
 *
 * @param int  $max_seq The highest seq in the batch.
 * @param int  $workers The number of slices wanted.
 * @param bool $retried Include rows kept from a failed transfer (status 2),
 *                      as the transfer round does.
 *
 * @return array An array of ['start' => int, 'end' => int] slices covering the
 *               batch; fewer than $workers when the batch has fewer rows.
 */
function syslog_compute_row_slices(int $max_seq, int $workers, bool $retried = false): array {
	global $syslogdb_default;

	$status = $retried ? 'IN (1, 2)' : '= 1';

	$batch = syslog_db_fetch_row_prepared("SELECT COUNT(*) AS `rows`, MIN(seq) AS `first`
		FROM `$syslogdb_default`.`syslog_incoming`
		WHERE `status` $status
		AND `seq` <= ?",
		[$max_seq]);

	$rows = (int) ($batch['rows'] ?? 0);

	if ($rows === 0) {
		return [];
	}

	$workers = max(1, min($workers, $rows));
	$slices  = [];
	$start   = (int) $batch['first'];

	for ($slice = 1; $slice < $workers; $slice++) {
		$offset = intdiv($slice * $rows, $workers) - 1;
		$end    = (int) syslog_db_fetch_cell_prepared("SELECT seq
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `status` $status
			AND `seq` <= ?
			ORDER BY `seq`
			LIMIT 1 OFFSET $offset",
			[$max_seq]);

		if ($end < $start) {
			return [['start' => (int) $batch['first'], 'end' => $max_seq]];
		}

		$slices[] = ['start' => $start, 'end' => $end];
		$start    = $end + 1;
	}

	$slices[] = ['start' => $start, 'end' => $max_seq];

	return $slices;
}

/**
 * syslog_validate_worker_args - Validate the command line arguments passed
 * to a syslog worker child process before they reach the database layer.
 *
 * All values arrive from the command line, so each is checked against a
 * strict format before use.  Sequence bounds must form a sane inclusive
 * range.
 *
 * @param int    $child     The child process number, must be a positive integer
 * @param string $run_id    A 32 character hex run identifier
 * @param string $phase     Either 'references' or 'transfer'
 * @param int    $seq_start The first seq of the slice (inclusive)
 * @param int    $seq_end   The last seq of the slice (inclusive)
 *
 * @return bool true when all arguments are valid, else false
 */
function syslog_validate_worker_args($child, $run_id, $phase, $seq_start, $seq_end) {
	if (preg_match('/^[1-9][0-9]*$/', (string) $child) !== 1) {
		return false;
	}

	if (preg_match('/^[a-f0-9]{32}$/', (string) $run_id) !== 1) {
		return false;
	}

	if (!in_array($phase, ['references', 'transfer'], true)) {
		return false;
	}

	if (preg_match('/^[0-9]+$/', (string) $seq_start) !== 1 ||
		preg_match('/^[0-9]+$/', (string) $seq_end) !== 1) {
		return false;
	}

	$seq_start = (int) $seq_start;
	$seq_end   = (int) $seq_end;

	// The zero range is the unbounded sentinel reserved for the serial
	// path.  A worker must always be launched with a real slice.
	if ($seq_start <= 0 || $seq_end <= 0) {
		return false;
	}

	return $seq_start <= $seq_end;
}

/**
 * syslog_workers_running - count the parallel worker children registered
 * in Cacti's process table.
 *
 * A child that died without unregistering itself (SIGKILL, OOM kill,
 * database restart) leaves a stale row behind that would otherwise make
 * the master's wait loop block forever.  Stale rows are detected by pid
 * liveness and removed here, with a warning, so the wait always drains.
 *
 * The process table lives in the main Cacti database, not the syslog
 * database, so the core helpers are required here.
 *
 * @return int The number of live, registered workers
 */
function syslog_workers_running() {
	return cacti_sizeof(syslog_workers_running_ids());
}

/**
 * Run one of the master's reads of its workers' state on the primary database.
 *
 * A read/write splitting proxy answers a plain SELECT from a replica, which
 * can miss a live worker's row or still show a finished one, so the master
 * stopped waiting early or removed a live worker's row (#502). Such proxies
 * keep the statements of a transaction on the primary, and a plain read in
 * one takes no locks. If no transaction can start, the read runs as before.
 *
 * The transaction is started and committed on Cacti's connection through PDO,
 * which is passed to the read. Cacti's db_commit_transaction() before 1.2.32
 * commits only when the MariaDB variable @@in_transaction says so, which
 * MySQL lacks, so it would leave the transaction open and the next read could
 * not start one. A transaction the caller already holds is left to the caller.
 *
 * @param callable $read The read, given the connection to use.
 *
 * @return mixed What the read returns.
 */
function syslog_read_on_primary(callable $read) {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	$connection = $database_sessions["$database_hostname:$database_port:$database_default"] ?? false;

	if (!$connection instanceof PDO || $connection->inTransaction() || !$connection->beginTransaction()) {
		return $read($connection);
	}

	try {
		return $read($connection);
	} finally {
		$connection->commit();
	}
}

/**
 * syslog_workers_running_ids - list the child numbers of the live worker
 * children registered in Cacti's process table, removing stale rows as
 * described for syslog_workers_running().
 *
 * @return array<int> The child number of each live, registered worker
 */
function syslog_workers_running_ids() {
	$processes = syslog_read_on_primary(fn($connection) => db_fetch_assoc("SELECT pid, taskid
		FROM processes
		WHERE tasktype = 'syslog'
		AND taskname = 'child'", true, $connection));

	if (!is_array($processes) || !cacti_sizeof($processes)) {
		return [];
	}

	$running = [];

	foreach ($processes as $process) {
		$pid = (int) $process['pid'];

		if (cacti_process_still_running($pid)) {
			$running[] = (int) ($process['taskid'] ?? 0);

			continue;
		}

		cacti_log("WARNING: Syslog worker PID $pid is no longer running, removing its stale process entry", false, 'SYSLOG');

		db_execute("DELETE FROM processes
			WHERE tasktype = 'syslog'
			AND taskname = 'child'
			AND pid = $pid");
	}

	return $running;
}

/**
 * syslog_workers_reported - list the child numbers that recorded their
 * statistics for the current phase.
 *
 * The rows are read from the settings table directly because
 * read_config_option() caches values per process, so a value read while
 * the children were still running would never be seen to change.
 *
 * @param string $run_id The run whose reports count, or '' for any run
 * @param string $phase  The phase whose reports count, or '' for any phase
 *
 * @return array<int> The child number of each worker that reported
 */
function syslog_workers_reported($run_id = '', $phase = '') {
	$rows = syslog_read_on_primary(fn($connection) => db_fetch_assoc("SELECT `name`, `value`
		FROM settings
		WHERE `name` LIKE 'stats_syslog_child_%'", true, $connection));

	$reported = [];

	foreach ((array) $rows as $row) {
		$child = (int) str_replace('stats_syslog_child_', '', (string) $row['name']);

		if ($child > 0 && syslog_worker_report_matches($row['value'] ?? '', $run_id, $phase)) {
			$reported[] = $child;
		}
	}

	return $reported;
}

/**
 * syslog_worker_report_matches - whether a worker's recorded statistics
 * belong to the given run and phase.
 *
 * A child of an earlier run can report after the next run has cleared the
 * statistics rows, so a report counts only for the run and phase that
 * launched it.  An empty run or phase matches any report.
 *
 * @param mixed  $value  The recorded statistics, JSON encoded
 * @param string $run_id The run whose reports count, or '' for any run
 * @param string $phase  The phase whose reports count, or '' for any phase
 *
 * @return bool
 */
function syslog_worker_report_matches($value, $run_id, $phase) {
	$data = json_decode((string) $value, true);

	return ($run_id === '' || (is_array($data) && ($data['run_id'] ?? '') === $run_id))
		&& ($phase === '' || (is_array($data) && ($data['phase'] ?? '') === $phase));
}

/**
 * syslog_wait_workers - wait for the launched worker children to finish.
 *
 * The wait is two staged.  First the master waits, up to a short
 * registration grace, for every launched child to appear in the process
 * table; without this a child that has not registered yet would make the
 * running count look like zero and the master would race ahead exactly as
 * if it had never waited at all.  Then the master polls the process
 * table until all children are done.  Polling starts at a tenth of a
 * second and backs off up to one second so a short burst of records is
 * not delayed by a fixed multi second tick while a long transfer does
 * not spam the process table.  Children that disappear without recording
 * their statistics are warned about after the wait completes.
 *
 * @param int    $expected The number of children that were launched
 * @param string $run_id   The run that launched them, or '' for any run
 * @param string $phase    The phase they run, or '' for any phase
 *
 * @return (void)
 */
function syslog_wait_workers($expected, $run_id = '', $phase = '') {
	// STAGE 1: give every launched child time to register, bounded so a
	// child that crashed before registering cannot stall the master.
	// The grace window stays at ten seconds; the tenth of a second poll
	// just notices registration as soon as it happens.  A child that has
	// already recorded its statistics and unregistered is accounted for
	// too, otherwise a phase that finishes quickly always waits out the
	// whole window.
	$grace_polls = 100;

	for ($i = 0; $i < $grace_polls && syslog_workers_accounted($expected, $run_id, $phase) < $expected; $i++) {
		syslog_debug(sprintf('Waiting for %s Worker(s) to register.', $expected));

		usleep(100000);
	}

	// STAGE 2: wait for the registered children to complete, backing off
	// from a tenth of a second to at most one second between polls
	$interval = 100000;

	while (syslog_workers_running() > 0) {
		syslog_debug(sprintf('%s Worker(s) Running.', syslog_workers_running()));

		usleep($interval);

		$interval = min($interval * 2, 1000000);
	}

	// verify that each child recorded its completion
	$missing = array_values(array_diff(range(1, max(1, $expected)), syslog_workers_reported($run_id, $phase)));

	if ($expected > 0 && cacti_sizeof($missing)) {
		cacti_log('WARNING: Syslog worker(s) exited without recording completion: ' . implode(', ', $missing), false, 'SYSLOG');
	}
}

/**
 * syslog_workers_accounted - count the launched children that are either
 * registered and running or have already recorded their statistics.
 *
 * Child numbers are combined rather than added, because a child is briefly
 * both registered and reported between writing its statistics and
 * unregistering.
 *
 * @param int    $expected The number of children that were launched
 * @param string $run_id   The run that launched them, or '' for any run
 * @param string $phase    The phase they run, or '' for any phase
 *
 * @return int The number of distinct children accounted for
 */
function syslog_workers_accounted($expected, $run_id = '', $phase = '') {
	$children = array_unique(array_merge(syslog_workers_running_ids(), syslog_workers_reported($run_id, $phase)));

	return cacti_sizeof(array_filter($children, function ($child) use ($expected) {
		return $child >= 1 && $child <= $expected;
	}));
}

/**
 * Report suspicious partition metadata after a crash or database restart.
 *
 * This is intentionally read-only. MySQL/MariaDB DDL is atomic, but if the
 * server restarts during maintenance, the next poller run should leave an
 * explicit breadcrumb when metadata is missing or internally inconsistent.
 *
 * @param string $table The table to inspect
 *
 * @return bool true when the visible partition state looks usable.
 */
function syslog_partition_report_state($table) {
	global $syslogdb_default;

	if (!syslog_partition_table_allowed($table)) {
		cacti_log("SYSLOG: partition_report_state called with disallowed table '$table'", false, 'SYSTEM');

		return false;
	}

	if (preg_match('/^[a-zA-Z0-9_$-]{1,64}$/D', $syslogdb_default) !== 1) {
		cacti_log('SYSLOG ERROR: Invalid database name; partition state check aborted', false, 'SYSLOG');

		return false;
	}

	$partitions = syslog_db_fetch_assoc_prepared('SELECT partition_name, partition_description, partition_ordinal_position
		FROM `information_schema`.`partitions`
		WHERE table_schema = ? AND table_name = ?
		ORDER BY partition_ordinal_position',
		[$syslogdb_default, $table]);

	if (!cacti_sizeof($partitions)) {
		cacti_log("SYSLOG WARNING: No partition metadata found for '$table'; maintenance may be recovering from an interrupted DDL or an unexpected table state", false, 'SYSLOG');

		return false;
	}

	$expected_position = 1;
	$maxvalue_count    = 0;
	$previous_boundary = null;
	$valid             = true;

	foreach ($partitions as $partition) {
		$name        = isset($partition['partition_name']) ? $partition['partition_name'] : (isset($partition['PARTITION_NAME']) ? $partition['PARTITION_NAME'] : '');
		$description = isset($partition['partition_description']) ? $partition['partition_description'] : (isset($partition['PARTITION_DESCRIPTION']) ? $partition['PARTITION_DESCRIPTION'] : '');
		$position    = isset($partition['partition_ordinal_position']) ? $partition['partition_ordinal_position'] : (isset($partition['PARTITION_ORDINAL_POSITION']) ? $partition['PARTITION_ORDINAL_POSITION'] : null);

		if ((int) $position !== $expected_position) {
			cacti_log("SYSLOG WARNING: Partition metadata for '$table' has unexpected ordinal position '$position' at expected position '$expected_position'", false, 'SYSLOG');
			$valid = false;
		}

		if (!is_string($name) || preg_match('/^(d\d{8}|h\d{10}|dMaxValue)$/', $name) !== 1) {
			cacti_log("SYSLOG WARNING: Partition metadata for '$table' contains unexpected partition name '$name'", false, 'SYSLOG');
			$valid = false;
		}

		if ($name === 'dMaxValue') {
			$maxvalue_count++;

			if ($expected_position !== cacti_sizeof($partitions)) {
				cacti_log("SYSLOG WARNING: Partition metadata for '$table' has dMaxValue before the last partition; inspect recent ALTER TABLE maintenance", false, 'SYSLOG');
				$valid = false;
			}
		} else {
			if ($description === null || $description === '' || strtoupper((string) $description) === 'MAXVALUE') {
				cacti_log("SYSLOG WARNING: Partition '$name' on '$table' has an unexpected boundary description; inspect recent ALTER TABLE maintenance", false, 'SYSLOG');
				$valid = false;
			} elseif (is_numeric($description)) {
				$boundary = (float) $description;

				if ($previous_boundary !== null && $boundary <= $previous_boundary) {
					cacti_log("SYSLOG WARNING: Partition '$name' on '$table' is not ordered after the previous boundary; inspect recent ALTER TABLE maintenance", false, 'SYSLOG');
					$valid = false;
				}

				$previous_boundary = $boundary;
			}
		}

		$expected_position++;
	}

	if ($maxvalue_count !== 1) {
		cacti_log("SYSLOG WARNING: Partition metadata for '$table' has $maxvalue_count dMaxValue partitions; expected exactly one", false, 'SYSLOG');
		$valid = false;
	}

	return $valid;
}

/**
 * Run a partition ALTER with the session's metadata lock wait capped at 30
 * seconds, as cli/upgrade_partitioning.php does for its DDL, so an ALTER
 * behind a long read fails instead of waiting for the server's
 * lock_wait_timeout (a day by default on MariaDB). MariaDB 11.8 was seen to
 * wait twice the setting before failing a partition ALTER, so about a
 * minute. When the session value cannot be read or changed, the ALTER runs
 * as before.
 *
 * @param string $sql The ALTER TABLE statement.
 *
 * @return bool Whether the ALTER succeeded.
 */
function syslog_partition_alter(string $sql): bool {
	$lock_wait = syslog_db_fetch_cell('SELECT @@SESSION.lock_wait_timeout');

	if (!ctype_digit((string) $lock_wait) || !syslog_db_execute('SET SESSION lock_wait_timeout = 30')) {
		return syslog_db_execute_prepared($sql, []);
	}

	try {
		return syslog_db_execute_prepared($sql, []);
	} finally {
		if (!syslog_db_execute('SET SESSION lock_wait_timeout = ' . (int) $lock_wait)) {
			cacti_log('SYSLOG ERROR: Could not restore the session lock wait after partition maintenance', false, 'SYSLOG');
		}
	}
}

/**
 * Create a new partition for the specified table.
 *
 * @param mixed       $table       The table to rotate.
 * @param int         $time        Assume this time for the partition rotation.
 * @param string|null $reason      Receives an overflow deferral reason, otherwise an empty string.
 * @param string|null $granularity The table's partitioning level, or null to read it.
 *
 * @return bool true on success, false on lock failure or disallowed table.
 */
function syslog_partition_create($table, $time = null, &$reason = null, $granularity = null) {
	global $config, $syslogdb_default;

	$reason = '';

	if (!syslog_partition_table_allowed($table)) {
		return false;
	}

	if (preg_match('/^[a-zA-Z0-9_$-]{1,64}$/D', $syslogdb_default) !== 1) {
		cacti_log('SYSLOG ERROR: Invalid database name; partition create aborted', false, 'SYSLOG');

		return false;
	}

	if ($time === null) {
		$time = time() + 3600;
	}

	// Reject non-numeric, negative, or far-future timestamps; boundary
	// math assumes a non-negative UTC epoch within 64-bit safe range so
	// extreme inputs cannot underflow or overflow to float.
	if (!is_numeric($time) || (int) $time < 0 || (int) $time > 4102444800) {
		cacti_log("SYSLOG ERROR: syslog_partition_create called with invalid time '$time' for table '$table'", false, 'SYSLOG');

		return false;
	}

	$time = (int) $time;

	// Hash to guarantee the lock name stays within MySQL's 64-byte limit.
	$lock_name = substr(hash('sha256', $syslogdb_default . '.syslog_partition_create.' . $table), 0, 60);
	$poller    = (int) ($config['poller_id'] ?? 1);

	/*
	 * 10-second timeout is sufficient: partition maintenance runs once per
	 * poller cycle (typically 5 minutes), so sustained contention is not
	 * expected. A failure is logged so monitoring can detect repeated misses.
	 * Partition maintenance runs only from the command line and the registry
	 * entry is keyed by this host's poller id, so an entry past its 1200
	 * second expiry is retired only once its process has exited.
	 */
	$registered = syslog_task_lock('partition_create_' . $table, $poller, 10, 1200, true);
	$locked     = $registered ?? syslog_db_fetch_cell_prepared('SELECT GET_LOCK(?, 10)', [$lock_name]);

	if ($locked === null) {
		// NULL means the GET_LOCK call itself failed, not just contention.
		cacti_log("SYSLOG: GET_LOCK call failed for partition create on '$table'", false, 'SYSTEM');

		return false;
	}

	if ((int)$locked !== 1) {
		cacti_log("SYSLOG: Unable to acquire partition create lock for '$table'", false, 'SYSTEM');

		return false;
	}

	$success = false;

	try {
		/*
		 * Boundary arithmetic is done in PHP against the UTC epoch so the
		 * result is independent of both the PHP and MySQL session time zones.
		 * $boundary_epoch is the next UTC hour or midnight strictly after
		 * $time; it becomes the VALUES LESS THAN literal for UNIX_TIMESTAMP
		 * partitions and the source for the date string passed to TO_DAYS.
		 */
		$granularity    = $granularity ?? syslog_partition_layout_granularity($table);
		$period         = syslog_partition_periods()[$granularity] ?? 86400;
		$boundary_epoch = (intdiv($time, $period) + 1) * $period;

		if ($boundary_epoch <= 0 || $boundary_epoch <= $time) {
			cacti_log("SYSLOG ERROR: Boundary epoch computation failed for '$table' (time=$time); leaving writes in dMaxValue until maintenance recovers", false, 'SYSLOG');

			return false;
		}

		$cformat        = syslog_partition_name($granularity, $time);
		$boundary_date  = gmdate('Y-m-d', $boundary_epoch);

		if (preg_match('/^(d\d{8}|h\d{10})$/', $cformat) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $boundary_date) !== 1) {
			cacti_log("SYSLOG ERROR: Derived partition values failed format validation for '$table'; leaving writes in dMaxValue until maintenance recovers", false, 'SYSLOG');

			return false;
		}

		$exists = syslog_db_fetch_row_prepared('SELECT *
			FROM `information_schema`.`partitions`
			WHERE table_schema = ?
			AND partition_name = ?
			AND table_name = ?
			ORDER BY partition_ordinal_position',
			[$syslogdb_default, $cformat, $table]);

		if (!cacti_sizeof($exists)) {
			/*
			 * The target partition name is absent, but an existing concrete
			 * partition may already cover this day under a different name or
			 * boundary. Tables carried over from an older schema, or left
			 * inconsistent by an interrupted upgrade, can hold a partition
			 * whose boundary already reaches or exceeds the target while using
			 * a name the lookup above does not match. Splitting dMaxValue only
			 * succeeds when the new boundary is strictly greater than every
			 * existing concrete boundary; otherwise MySQL rejects it with
			 * error 1493 ('VALUES LESS THAN value must be strictly
			 * increasing'), which wedges recovery and parks writes in
			 * dMaxValue indefinitely. Compare the target boundary against the
			 * highest existing boundary first and treat an already-covered day
			 * as a successful no-op instead of emitting a doomed REORGANIZE.
			 */
			$boundary_info = syslog_db_fetch_row_prepared('SELECT
				MAX(CAST(partition_description AS SIGNED)) AS max_boundary,
				MAX(partition_expression) AS partition_expression
				FROM `information_schema`.`partitions`
				WHERE table_schema = ?
				AND table_name = ?
				AND partition_description IS NOT NULL
				AND partition_description != ?',
				[$syslogdb_default, $table, 'MAXVALUE']);

			$max_boundary         = isset($boundary_info['max_boundary']) ? $boundary_info['max_boundary'] : null;
			$partition_expression = isset($boundary_info['partition_expression']) ? (string) $boundary_info['partition_expression'] : '';

			if (stripos($partition_expression, 'to_days') !== false) {
				$target_boundary = syslog_db_fetch_cell_prepared('SELECT TO_DAYS(?)', [$boundary_date]);
			} elseif (stripos($partition_expression, 'unix_timestamp') !== false) {
				$target_boundary = $boundary_epoch;
			} else {
				$target_boundary = null;
			}

			if ($target_boundary !== null && $max_boundary !== null
				&& is_numeric($target_boundary) && is_numeric($max_boundary)
				&& (float) $target_boundary <= (float) $max_boundary) {
				cacti_log("SYSLOG: Partition '$cformat' on '$table' is already covered by an existing partition boundary ($max_boundary); skipping creation", false, 'SYSTEM');

				$success = true;

				return true;
			}

			$overflow = syslog_db_fetch_row_prepared('SELECT TABLE_ROWS AS overflow_rows,
				DATA_LENGTH + INDEX_LENGTH AS overflow_bytes
				FROM information_schema.PARTITIONS
				WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND PARTITION_NAME = ?',
				[$syslogdb_default, $table, 'dMaxValue']);

			if (!isset($overflow['overflow_rows'], $overflow['overflow_bytes'])
				|| !is_numeric($overflow['overflow_rows']) || !is_numeric($overflow['overflow_bytes'])
				|| $overflow['overflow_rows'] < 0 || $overflow['overflow_bytes'] < 0) {
				$reason = __(
					'Automatic partition recovery deferred: dMaxValue size is unavailable; operator intervention required.',
					'syslog'
				);
			} elseif ($overflow['overflow_rows'] > 100000 || $overflow['overflow_bytes'] > 134217728) {
				$reason = __(
					'Automatic partition recovery deferred: dMaxValue has an estimated %s rows and %s bytes; '
					. 'limits are 100000 rows and 134217728 bytes. Operator intervention required.',
					$overflow['overflow_rows'], $overflow['overflow_bytes'], 'syslog'
				);
			}

			// shortcut: estimates and concurrent writes cannot bound ALTER duration; use staged recovery for strict bounds.
			if ($reason !== '') {
				cacti_log("SYSLOG WARNING: $table: $reason", false, 'SYSLOG');

				return false;
			}

			cacti_log("SYSLOG: Creating new partition '$cformat'", false, 'SYSTEM');

			syslog_debug("Creating new partition '$cformat'");

			/*
			 * MySQL does not support parameter binding for DDL identifiers
			 * or partition definitions. $table is safe because it passed
			 * syslog_partition_table_allowed() (two-value allowlist plus
			 * regex guard). $cformat, $boundary_epoch, and $boundary_date
			 * derive from integer arithmetic and gmdate(), so they contain
			 * only digits, hyphens, and the letter 'd' or 'h'.
			 */
			$create_syntax = syslog_db_fetch_row_prepared("SHOW CREATE TABLE `$syslogdb_default`.`$table`");

			if (!cacti_sizeof($create_syntax) || empty($create_syntax['Create Table'])) {
				cacti_log("SYSLOG ERROR: SHOW CREATE TABLE returned no rows for '$table'; leaving writes in dMaxValue until maintenance recovers", false, 'SYSLOG');

				return false;
			}

			$create_sql = $create_syntax['Create Table'];

			if (stripos($create_sql, 'TO_DAYS') !== false && $granularity === 'day') {
				$altered = syslog_partition_alter("ALTER TABLE `$syslogdb_default`.`$table` REORGANIZE PARTITION dMaxValue INTO (
					PARTITION $cformat VALUES LESS THAN (TO_DAYS('$boundary_date')),
					PARTITION dMaxValue VALUES LESS THAN MAXVALUE)");
			} elseif (stripos($create_sql, 'UNIX_TIMESTAMP') !== false) {
				$altered = syslog_partition_alter("ALTER TABLE `$syslogdb_default`.`$table` REORGANIZE PARTITION dMaxValue INTO (
					PARTITION $cformat VALUES LESS THAN ($boundary_epoch),
					PARTITION dMaxValue VALUES LESS THAN MAXVALUE)");
			} else {
				cacti_log("SYSLOG ERROR: Unable to determine partition expression (neither TO_DAYS nor UNIX_TIMESTAMP) for '$table'; leaving writes in dMaxValue until maintenance recovers", false, 'SYSLOG');

				return false;
			}

			if ($altered === false) {
				/*
				 * The required partition could not be created.  Callers stop
				 * maintenance and defer retention pruning; writes continue
				 * into the existing dMaxValue safety partition.
				 */
				cacti_log("SYSLOG ERROR: Failed to create partition '$cformat' on '$table'; leaving writes in dMaxValue until maintenance recovers", false, 'SYSLOG');

				return false;
			}
		}

		$success = true;
	} finally {
		if ($registered === null) {
			syslog_db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock_name]);
		} else {
			syslog_task_unlock('partition_create_' . $table, $poller);
		}
	}

	return $success;
}

/**
 * Remove old partitions for the specified table.
 *
 * The untyped signature is intentional: security tests assert it exactly.
 *
 * @param string $table The name of the table
 *
 * @return int Number of partitions removed.
 */
function syslog_partition_remove($table) {
	global $config, $syslogdb_default;

	if (!syslog_partition_table_allowed($table)) {
		cacti_log("SYSLOG: partition_remove called with disallowed table '$table'", false, 'SYSTEM');

		return 0;
	}

	if (preg_match('/^[a-zA-Z0-9_$-]{1,64}$/D', $syslogdb_default) !== 1) {
		cacti_log('SYSLOG ERROR: Invalid database name; partition remove aborted', false, 'SYSLOG');

		return 0;
	}

	$lock_name  = substr(hash('sha256', $syslogdb_default . '.syslog_partition_remove.' . $table), 0, 60);
	$poller     = (int) ($config['poller_id'] ?? 1);
	// Command line only, keyed by this host's poller id: a live holder is kept.
	$registered = syslog_task_lock('partition_remove_' . $table, $poller, 10, 1200, true);

	$locked = $registered ?? syslog_db_fetch_cell_prepared('SELECT GET_LOCK(?, 10)', [$lock_name]);

	if ($locked === null) {
		cacti_log("SYSLOG: GET_LOCK call failed for partition remove on '$table'", false, 'SYSTEM');

		return 0;
	}

	if ((int)$locked !== 1) {
		cacti_log("SYSLOG: Unable to acquire partition remove lock for '$table'", false, 'SYSTEM');

		return 0;
	}

	$syslog_deleted = 0;

	try {
		$partitions = syslog_db_fetch_assoc_prepared('SELECT PARTITION_NAME, PARTITION_DESCRIPTION, PARTITION_EXPRESSION
			FROM `information_schema`.`partitions`
			WHERE table_schema = ? AND table_name = ?
			ORDER BY partition_ordinal_position',
			[$syslogdb_default, $table]);

		$days = read_config_option('syslog_retention');

		if (!is_array($partitions) || !ctype_digit((string) $days) || (int) $days < 1) {
			return 0;
		}

		// Retention counts today as one UTC calendar day, matching new-table creation.
		$cutoff = max(0, intdiv(time(), 86400) - ((int) $days - 1)) * 86400;
		$day_cutoff = null;

		foreach ($partitions as $partition) {
			$part_name = $partition['PARTITION_NAME'] ?? '';
			$boundary  = $partition['PARTITION_DESCRIPTION'] ?? '';
			$expression = strtolower(str_replace(['`', ' '], '', $partition['PARTITION_EXPRESSION'] ?? ''));

			if ($part_name === 'dMaxValue' || $boundary === 'MAXVALUE') {
				break;
			}

			if (preg_match('/^[a-zA-Z0-9_]+$/', $part_name) !== 1
				|| !ctype_digit((string) $boundary)
				|| !in_array($expression, ['unix_timestamp(logtime)', 'to_days(logtime)'], true)) {
				cacti_log("SYSLOG ERROR: Invalid partition metadata for '$part_name' on '$table'; stopping retention prune", false, 'SYSLOG');

				break;
			}

			$expiry = $cutoff;

			if ($expression === 'to_days(logtime)') {
				if ($day_cutoff === null) {
					$day_cutoff = syslog_db_fetch_cell_prepared('SELECT TO_DAYS(?)', [gmdate('Y-m-d', $cutoff)]);
				}

				if (!ctype_digit((string) $day_cutoff)) {
					cacti_log("SYSLOG ERROR: Unable to compute UTC day cutoff for '$table'; stopping retention prune", false, 'SYSLOG');

					break;
				}

				$expiry = (int) $day_cutoff;
			}

			// The upper boundary is exclusive: keep any partition spanning the cutoff.
			if ((int) $boundary > $expiry) {
				break;
			}

			cacti_log("SYSLOG: Removing expired partition '$part_name'", false, 'SYSTEM');

			// Both identifiers are validated; DDL identifiers cannot be parameterized.
			$result = syslog_partition_alter("ALTER TABLE `$syslogdb_default`.`$table` DROP PARTITION `$part_name`");

			if ($result === false) {
				cacti_log("SYSLOG ERROR: Failed to drop partition '$part_name' from '$table'; aborting further drops", false, 'SYSLOG');

				break;
			}

			$syslog_deleted++;
		}

	} finally {
		if ($registered === null) {
			syslog_db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock_name]);
		} else {
			syslog_task_unlock('partition_remove_' . $table, $poller);
		}
	}

	return $syslog_deleted;
}

/**
 * syslog_partition_check is a read-only SELECT against information_schema.
 * It does not execute DDL, so it does not need the named lock that
 * syslog_partition_create and syslog_partition_remove acquire. External
 * serialization is provided by the poller cycle calling
 * syslog_partition_manage().
 *
 * The untyped signature is intentional: security tests assert it exactly.
 *
 * @param string      $table       The table to check
 * @param int|null    $time        The time to assume for creation verification
 * @param string|null $granularity The table's partitioning level, or null to read it
 *
 * @return bool If it's time to rotate the partition
 */
function syslog_partition_check($table, $time = null, $granularity = null) {
	global $syslogdb_default;

	if (!syslog_partition_table_allowed($table)) {
		return false;
	}

	if (defined('SYSLOG_CONFIG')) {
		include(SYSLOG_CONFIG);
	}

	if ($time === null) {
		$time = time() + 3600;
	}

	$granularity = $granularity ?? syslog_partition_layout_granularity($table);
	$period      = syslog_partition_periods()[$granularity] ?? 86400;

	/*
	 * Decide whether a concrete partition still needs to be created for
	 * $time by comparing boundaries, not partition names. A legacy or
	 * partly-upgraded table can carry partition names that no longer line up
	 * with their upper boundaries, so a name-only comparison both misses real
	 * gaps and flags days an existing boundary already covers. Flagging a
	 * covered day as missing would make recovery spend its bounded per-run
	 * budget on no-op creations and starve the genuine gap. Mirror
	 * syslog_partition_create(): the day needs a new partition only when its
	 * target boundary is strictly greater than every existing concrete
	 * boundary.
	 */
	$partition_expression = syslog_db_fetch_cell_prepared('SELECT partition_expression
		FROM `information_schema`.`partitions`
		WHERE table_schema = ?
		AND table_name = ?
		AND partition_description IS NOT NULL
		AND partition_description != ?
		ORDER BY partition_ordinal_position DESC
		LIMIT 1',
		[$syslogdb_default, $table, 'MAXVALUE']);

	$boundary_epoch = (intdiv((int) $time, $period) + 1) * $period;

	if (stripos((string) $partition_expression, 'to_days') !== false) {
		$target_boundary = syslog_db_fetch_cell_prepared('SELECT TO_DAYS(?)', [gmdate('Y-m-d', $boundary_epoch)]);
	} elseif (stripos((string) $partition_expression, 'unix_timestamp') !== false) {
		$target_boundary = $boundary_epoch;
	} else {
		// Boundary units are unknown (unpartitioned or unreadable metadata):
		// conservatively request creation so a real gap is never ignored.
		// syslog_partition_create() applies the same boundary guard before
		// issuing DDL, so a covered day is still a safe no-op there.
		return true;
	}

	$max_boundary = syslog_db_fetch_cell_prepared('SELECT MAX(CAST(partition_description AS SIGNED))
		FROM `information_schema`.`partitions`
		WHERE table_schema = ?
		AND table_name = ?
		AND partition_description IS NOT NULL
		AND partition_description != ?',
		[$syslogdb_default, $table, 'MAXVALUE']);

	if (!is_numeric($max_boundary) || !is_numeric($target_boundary)) {
		return true;
	}

	return (float) $target_boundary > (float) $max_boundary;
}

/**
 * syslog_get_removal_rule_fields - Trusted field map used to compile
 * structured filter rules for removal processing and editor validation.
 *
 * @param string $table  The syslog table the rule will run against
 * @param string $prefix Optional table alias prefixed to each column
 *
 * @return array The QueryBuilder field definitions
 */
function syslog_get_removal_rule_fields($table = 'syslog_incoming', $prefix = '') {
	global $syslog_incoming_config;

	$column = function ($name) use ($prefix) {
		return $prefix . '`' . $name . '`';
	};

	if ($table === 'syslog_incoming') {
		if (!isset($syslog_incoming_config['programField'])) {
			$syslog_incoming_config['programField'] = 'program';
		}

		foreach (['textField' => 'message', 'hostField' => 'host', 'facilityField' => 'facility_id', 'priorityField' => 'priority_id'] as $setting => $default) {
			if (!isset($syslog_incoming_config[$setting])) {
				$syslog_incoming_config[$setting] = $default;
			}
		}

		return [
			'message'     => ['column' => $column($syslog_incoming_config['textField']), 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
			'host'        => ['column' => $column(syslog_incoming_host_field()), 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
			'program'     => ['column' => $column($syslog_incoming_config['programField']), 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
			'facility_id' => ['column' => $column($syslog_incoming_config['facilityField']), 'operators' => ['=', '!='], 'type' => 'integer'],
			'priority_id' => ['column' => $column($syslog_incoming_config['priorityField']), 'operators' => ['=', '!='], 'type' => 'integer']
		];
	}

	// The syslog (and syslog_removed) tables store normalized id columns.
	return [
		'message'     => ['column' => $column('message'), 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
		'host_id'     => ['column' => $column('host_id'), 'operators' => ['=', '!='], 'type' => 'integer'],
		'program_id'  => ['column' => $column('program_id'), 'operators' => ['=', '!='], 'type' => 'integer'],
		'facility_id' => ['column' => $column('facility_id'), 'operators' => ['=', '!='], 'type' => 'integer'],
		'priority_id' => ['column' => $column('priority_id'), 'operators' => ['=', '!='], 'type' => 'integer']
	];
}

/**
 * syslog_removal_filter_normalize - Rewrite string host/program predicates
 * into their normalized id columns so retroactive processing can compile
 * rules against the syslog table, which stores ids rather than names.
 *
 * @param string $json  The versioned filter document
 * @param string $table The syslog table the rule will run against
 *
 * @return array The translated filter document, or the original document
 */
function syslog_removal_filter_normalize($json, $table) {
	if ($table !== 'syslog' || !class_exists('Cacti\\Syslog\\QueryBuilder')) {
		$document = json_decode($json, true);

		return is_array($document) ? $document : [];
	}

	try {
		$document = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
	} catch (\JsonException $error) {
		return [];
	}

	if (!is_array($document) || !isset($document['conditions'])) {
		return [];
	}

	$maps = [
		'host'    => ['table' => 'syslog_hosts',    'name' => 'host',    'id' => 'host_id'],
		'program' => ['table' => 'syslog_programs', 'name' => 'program', 'id' => 'program_id']
	];

	$resolve = function ($field, $operator, $value) use ($maps) {
		if (!isset($maps[$field])) {
			return null;
		}

		$map   = $maps[$field];
		$value = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $value);

		switch ($operator) {
			case '=':
				$pattern = $value;

				break;
			case '!=':
				$pattern = $value;

				break;
			case 'contains':
				$pattern = '%' . $value . '%';

				break;
			case 'begins':
				$pattern = $value . '%';

				break;
			case 'ends':
				$pattern = '%' . $value;

				break;
			default:
				return null;
		}

		$ids     = [];
		$records = syslog_db_fetch_assoc_prepared("SELECT {$map['id']} AS id
			FROM `{$map['table']}`
			WHERE `{$map['name']}` LIKE ? ESCAPE '!'",
			[$pattern]);

		// A failed lookup must abort the rule: falling back to id 0 would turn
		// a negated condition such as "host != router01" into a match-all.
		if (!is_array($records)) {
			throw new RuntimeException("The {$field} lookup failed.");
		}

		foreach ($records as $record) {
			$ids[] = (string) $record['id'];
		}

		if (!cacti_sizeof($ids)) {
			// Normalized ids are unsigned and start at 1, so 0 matches
			// nothing without tripping the integer value validation.
			$ids[] = '0';
		}

		$rows = [];

		foreach ($ids as $index => $id) {
			$rows[] = [
				'join'     => $index === 0 ? 'AND' : 'OR',
				'negative' => false,
				'field'    => $map['id'],
				'operator' => '=',
				'value'    => $id
			];
		}

		if (cacti_sizeof($rows) === 1) {
			return $rows[0];
		}

		return ['join' => 'AND', 'negative' => false, 'rows' => $rows];
	};

	$walk = function (&$conditions) use (&$walk, $resolve) {
		if (!is_array($conditions)) {
			return;
		}

		foreach ($conditions as $index => $condition) {
			if (!is_array($condition)) {
				continue;
			}

			if (isset($condition['rows'])) {
				$walk($conditions[$index]['rows']);

				continue;
			}

			if (isset($condition['field'], $condition['operator'], $condition['value'])) {
				$replacement = $resolve($condition['field'], $condition['operator'], $condition['value']);

				if (is_array($replacement)) {
					// The replacement is a positive id match, so "!=" becomes a
					// negation; an explicit NOT on a "!=" cancels it out.
					$negative = $condition['negative'] ?? false;

					$replacement['join']     = $condition['join'] ?? 'AND';
					$replacement['negative'] = $condition['operator'] === '!=' && is_bool($negative) ? !$negative : $negative;
					$conditions[$index]      = $replacement;
				}
			}
		}
	};

	try {
		$walk($document['conditions']);
	} catch (RuntimeException $error) {
		cacti_log('SYSLOG ERROR: Removal rule skipped -- ' . $error->getMessage(), false, 'SYSLOG');
		$GLOBALS['syslog_rule_filter_error'] = $error->getMessage();

		return [];
	}

	return $document;
}

/**
 * syslog_query_builder_unavailable - Guard body shared by every structured
 * filter compile: record the reason and hand back an unusable fragment.
 * Hoisted so the partial-deploy degradation stays observable and testable
 * when the QueryBuilder class itself is always loaded in-process.
 *
 * @return array Always an empty array.
 */
function syslog_query_builder_unavailable(): array {
	$GLOBALS['syslog_rule_filter_error'] = 'The structured query builder is unavailable.';

	return [];
}

/**
 * syslog_incoming_facility_condition - Match a legacy "Facility is" rule
 * against the incoming table.
 *
 * Legacy rules store the facility name, but the incoming table stores the
 * numeric facility_id, and MySQL compares a name such as 'local7' with an
 * integer column as 0 (kern). Resolve the name through the reference table
 * so a rule matches its own facility; a rule that already holds an id is
 * compared directly.
 *
 * @param string $facility The facility name, or id, stored with the rule
 *
 * @return array{sql: string, params: array<int, string>} The condition and its bound value
 */
function syslog_incoming_facility_condition(string $facility): array {
	global $syslogdb_default, $syslog_incoming_config;

	$column = '`' . ($syslog_incoming_config['facilityField'] ?? 'facility_id') . '`';

	if (ctype_digit($facility)) {
		return ['sql' => "$column = ?", 'params' => [$facility]];
	}

	return [
		'sql'    => "$column IN (SELECT sf.facility_id FROM `$syslogdb_default`.`syslog_facilities` AS sf WHERE sf.facility = ?)",
		'params' => [$facility]
	];
}

/**
 * syslog_get_removal_rule_sql - Compile a structured filter removal rule
 * into parameterized SQL for the given table.
 *
 * @param array  $remove              The removal rule attributes
 * @param string $table               The syslog table the rule will run against
 * @param string $prefix              Optional table alias prefixed to each column
 * @param mixed  $processing_boundary
 *
 * @return array The SQL and params, or an empty array on failure
 */
function syslog_get_removal_rule_sql(&$remove, $table = 'syslog_incoming', $prefix = '', $processing_boundary = true) {
	global $syslogdb_default;

	if (!class_exists('Cacti\\Syslog\\QueryBuilder')) {
		return syslog_query_builder_unavailable();
	}

	$document = syslog_removal_filter_normalize($remove['message'], $table);

	if (!isset($document['conditions'])) {
		$GLOBALS['syslog_rule_filter_error'] = 'The filter is not valid JSON.';

		return [];
	}

	$document['version'] = 1;

	$json = json_encode($document);

	if ($json === false) {
		$GLOBALS['syslog_rule_filter_error'] = 'The filter could not be encoded.';

		return [];
	}

	try {
		$filter = \Cacti\Syslog\QueryBuilder::compile(
			$json,
			syslog_get_removal_rule_fields($table, $prefix)
		);
	} catch (InvalidArgumentException $error) {
		$GLOBALS['syslog_rule_filter_error'] = $error->getMessage();

		return [];
	}

	if ($table === 'syslog_incoming' && $prefix === '' && $processing_boundary) {
		$filter['params'][] = 1;
		$filter['params'][] = $remove['max_seq'];

		return [
			'sql' => "WHERE ({$filter['sql']})
				AND `status` = ?
				AND `seq` <= ?",
			'params' => $filter['params']
		];
	}

	if ($table === 'syslog_incoming' && $processing_boundary) {
		// Aliased shape for the joined transferal INSERT.
		$filter['params'][] = 1;
		$filter['params'][] = $remove['max_seq'];

		return [
			'sql' => "WHERE ({$filter['sql']})
				AND si.`status` = ?
				AND si.`seq` <= ?",
			'params' => $filter['params']
		];
	}

	return ['sql' => 'WHERE (' . $filter['sql'] . ')', 'params' => $filter['params']];
}

/**
 * How many preview rows the "Test rule" action may return at most.
 *
 * The per-request preview row count is additionally clamped so a single
 * response cannot stream unbounded data.
 */
define('SYSLOG_RULE_PREVIEW_MAX_ROWS', 10);
define('SYSLOG_RULE_PREVIEW_HISTORY_ROWS', 10000);

/**
 * syslog_rule_preview - Run a read-only preview of a rule against the
 * incoming table, with recent stored history as a structured-alert fallback.
 *
 * The rule is compiled through the same QueryBuilder/compiler paths the
 * poller uses, so the preview reflects exactly what the rule would match
 * at processing time.  Only SELECT statements are issued: the preview
 * never saves, enables, disables, deletes, moves, alerts, emails,
 * executes commands, or alters any database data.
 *
 * Legacy 'sql' type rules are only executed under the existing
 * trusted-admin model: they carry hand written SQL stored by
 * administrators with the Syslog Administration realm, the same users
 * who can trigger their execution from the poller anyway.
 *
 * @param array  $rule      The rule attributes: 'type', 'message' and, for
 *                          removal rules, 'method'.  The 'filter' and
 *                          legacy match types are compiled safely.
 * @param string $rule_type Either 'alert', 'removal' or 'report'.
 * @param int    $rows      Maximum number of matching messages to return.
 *
 * @return array{error: string, count: int, rows: array<int, array<string, string>>}
 *         The bounded preview result, or an error message.
 */
function syslog_rule_preview(array $rule, string $rule_type = 'alert', int $rows = 10): array {
	global $syslogdb_default, $syslog_incoming_config;

	$rows = max(1, min($rows, SYSLOG_RULE_PREVIEW_MAX_ROWS));

	if (!in_array($rule_type, ['alert', 'removal', 'report'], true)) {
		return ['error' => __('Unknown rule type.', 'syslog'), 'count' => 0, 'rows' => []];
	}

	$type            = isset($rule['type']) ? (string) $rule['type'] : '';
	$rule['message'] = isset($rule['message']) ? (string) $rule['message'] : '';

	// Reports run against stored messages, not the incoming queue.
	if ($rule_type === 'report') {
		return syslog_report_preview($rule, $rows);
	}

	$sql    = '';
	$params = [];

	if ($type === 'filter') {
		// Structured filter documents: compile through the shared builder.
		if ($rule_type === 'removal') {
			// The removal compiler reads the processing boundary from the
			// rule; a preview matches the whole incoming table.
			$rule['max_seq'] = PHP_INT_MAX;

			$compiled = syslog_get_removal_rule_sql($rule, 'syslog_incoming', '', false);

			if (cacti_sizeof($compiled)) {
				// The removal compiler returns a bare WHERE clause; the
				// preview always selects from the incoming table.
				$sql    = "SELECT * FROM `$syslogdb_default`.`syslog_incoming` " . $compiled['sql'];
				$params = $compiled['params'];
			}
		} else {
			$sql_data = syslog_get_alert_sql($rule, 0, false);

			$sql    = isset($sql_data['sql']) ? (string) $sql_data['sql'] : '';
			$params = isset($sql_data['params']) ? (array) $sql_data['params'] : [];

			// Preview filters intentionally omit the worker-only status and
			// sequence boundaries, so they show records waiting for the next
			// poller pass as well as records currently being processed.
		}
	} else {
		// Legacy match types and hand written SQL.  Every value is bound
		// through a placeholder; only the static WHERE shape is built here
		// and the configured column names come from the plugin config.
		if (!isset($syslog_incoming_config['programField'])) {
			$syslog_incoming_config['programField'] = 'program';
		}

		foreach (['textField' => 'message', 'hostField' => 'host', 'facilityField' => 'facility_id', 'priorityField' => 'priority_id'] as $setting => $default) {
			if (!isset($syslog_incoming_config[$setting])) {
				$syslog_incoming_config[$setting] = $default;
			}
		}

		$incoming_fields = [
			'facility' => $syslog_incoming_config['facilityField'],
			'host'     => syslog_incoming_host_field(),
			'program'  => $syslog_incoming_config['programField'],
		];

		$column = $incoming_fields[$type] ?? $syslog_incoming_config['textField'];

		if (!is_string($column) || preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $column) !== 1) {
			return ['error' => __('The configured incoming field mapping is invalid.', 'syslog'), 'count' => 0, 'rows' => []];
		}

		switch ($type) {
			case 'facility':
				// Facility rules store the facility name; resolve the id.
				$facility_id = syslog_db_fetch_cell_prepared("SELECT facility_id
					FROM `$syslogdb_default`.`syslog_facilities`
					WHERE facility = ?",
					[$rule['message']]);

				if (empty($facility_id)) {
					return ['error' => __('The facility of this rule is not in the reference table yet.', 'syslog'), 'count' => 0, 'rows' => []];
				}

				$sql     = "SELECT * FROM `$syslogdb_default`.`syslog_incoming` WHERE `$column` = ?";
				$params  = [$facility_id];

				break;
			case 'host':
			case 'program':
				$sql     = "SELECT * FROM `$syslogdb_default`.`syslog_incoming` WHERE `$column` = ?";
				$params  = [$rule['message']];

				break;
			case 'messageb':
				$sql     = "SELECT * FROM `$syslogdb_default`.`syslog_incoming` WHERE `$column` LIKE ?";
				$params  = [$rule['message'] . '%'];

				break;
			case 'messagec':
				$sql     = "SELECT * FROM `$syslogdb_default`.`syslog_incoming` WHERE `$column` LIKE ?";
				$params  = ['%' . $rule['message'] . '%'];

				break;
			case 'messagee':
				$sql     = "SELECT * FROM `$syslogdb_default`.`syslog_incoming` WHERE `$column` LIKE ?";
				$params  = ['%' . $rule['message']];

				break;
			case 'sql':
				// Trusted-admin legacy rules: hand written WHERE clause.
				$sql     = "SELECT * FROM `$syslogdb_default`.`syslog_incoming` WHERE (" . $rule['message'] . ')';
				$params  = [];

				break;
			default:
				return ['error' => __('Unknown rule match type.', 'syslog'), 'count' => 0, 'rows' => []];
		}
	}

	if ($sql === '') {
		$error = isset($GLOBALS['syslog_rule_filter_error']) && $GLOBALS['syslog_rule_filter_error'] !== ''
			? (string) $GLOBALS['syslog_rule_filter_error']
			: __('The rule did not compile to a query.', 'syslog');

		return ['error' => $error, 'count' => 0, 'rows' => []];
	}

	// Only a bounded SELECT may run: wrap the compiled WHERE in a COUNT
	// subquery and a LIMIT sample ordered by the newest records.
	$count = syslog_db_fetch_cell_prepared("SELECT COUNT(*) FROM ($sql) AS preview", $params);

	if (!is_numeric($count)) {
		return [
			'error' => __('The preview query could not be evaluated.', 'syslog'),
			'count' => 0,
			'rows'  => []
		];
	}

	$history = false;
	if ((int) $count === 0 && $rule_type === 'alert' && $type === 'filter' && syslog_db_table_exists('syslog', false)) {
		// Reuse normalized host/program matching; never reinterpret hand-written SQL.
		$compiled = syslog_get_removal_rule_sql($rule, 'syslog', 's.', false);
		if (!$compiled) {
			return ['error' => __('The historical preview filter could not be compiled.', 'syslog'), 'count' => 0, 'rows' => []];
		}
		$limit = SYSLOG_RULE_PREVIEW_HISTORY_ROWS;
		$sql = "SELECT s.*, h.host, p.program
			FROM (SELECT * FROM `$syslogdb_default`.`syslog` ORDER BY seq DESC LIMIT $limit) AS s
			LEFT JOIN `$syslogdb_default`.`syslog_hosts` AS h ON h.host_id = s.host_id
			LEFT JOIN `$syslogdb_default`.`syslog_programs` AS p ON p.program_id = s.program_id
			{$compiled['sql']}";
		$params = $compiled['params'];
		$count = syslog_db_fetch_cell_prepared("SELECT COUNT(*) FROM ($sql) AS preview", $params);
		if (!is_numeric($count)) {
			return ['error' => __('The historical preview query could not be evaluated.', 'syslog'), 'count' => 0, 'rows' => []];
		}
		$history = true;
	}

	$sample = syslog_db_fetch_assoc_prepared("$sql ORDER BY seq DESC LIMIT $rows", $params);

	if (!is_array($sample)) {
		return [
			'error' => __('The preview sample could not be read.', 'syslog'),
			'count' => (int) $count,
			'rows'  => []
		];
	}

	$time_field = !$history && isset($syslog_incoming_config['timeField']) ? $syslog_incoming_config['timeField'] : 'logtime';
	$text_field = !$history && isset($syslog_incoming_config['textField']) ? $syslog_incoming_config['textField'] : 'message';

	$out = [];

	foreach ($sample as $record) {
		$out[] = [
			'seq'     => isset($record['seq']) ? (string) $record['seq'] : '',
			'logtime' => isset($record[$time_field]) ? (string) $record[$time_field] : '',
			'host'    => isset($record['host']) ? (string) $record['host'] : '',
			'program' => isset($record['program']) ? (string) $record['program'] : '',
			'message' => isset($record[$text_field]) ? (string) $record[$text_field] : ''
		];
	}

	$result = ['error' => '', 'count' => (int) $count, 'rows' => $out];
	if ($rule_type === 'alert' && $type === 'sql') {
		$result['notice'] = __('SQL Expression previews check only queued incoming messages. Already processed messages are not searched. Testing does not send alarms.', 'syslog');
	}
	if ($history) {
		$result['history_limit'] = SYSLOG_RULE_PREVIEW_HISTORY_ROWS;
	}
	return $result;
}

/**
 * Handle the editor's "Test rule" POST: authorize, validate CSRF, compile
 * the rule from the submitted form values, and return a bounded preview.
 *
 * The action is strictly read-only.  It is additionally gated on the
 * editor realms so a user without the rule pages cannot reach the
 * compiler with arbitrary filter documents.
 *
 * @param string $rule_type Either 'alert', 'removal' or 'report'.
 *
 * @return string A JSON document with the preview result, or an error.
 */
function syslog_rule_test_action(string $rule_type): string {
	if (!syslog_realm_allowed('Rule Viewer') || !syslog_allow_rule_edits()) {
		cacti_log('WARNING: syslog rule preview blocked -- missing rule realm', false, 'SYSLOG');

		return (string) json_encode(['error' => __('Permission denied.', 'syslog')]);
	}

	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'syslog')]);
	}

	if (!function_exists('csrf_check') || !csrf_check(false)) {
		return (string) json_encode(['error' => __('Invalid request. Please try again.', 'syslog')]);
	}

	$type = (string) get_nfilter_request_var('type');
	$name = trim((string) get_nfilter_request_var('name'));

	if ($type === 'sql' && !syslog_allow_privileged_rules()) {
		cacti_log('WARNING: syslog rule preview blocked -- SQL Expression rules need Syslog Administration and Settings permission', false, 'SYSLOG');

		return (string) json_encode(['error' => __('Only users with both the Syslog Administration and Cacti Settings permissions can test SQL Expression rules.', 'syslog')]);
	}

	// The filter builder syncs its conditions into the message textarea
	// before the form posts; SQL expressions arrive in the same field.
	$message = (string) get_nfilter_request_var('message');

	if ($message === '') {
		return (string) json_encode(['error' => __('The rule has no match expression to test.', 'syslog')]);
	}

	if (mb_strlen($message) > 8192) {
		return (string) json_encode(['error' => __('The match expression is too long to test.', 'syslog')]);
	}

	$preview_rows = get_filter_request_var('preview_rows', FILTER_VALIDATE_INT);

	if ($preview_rows === false || $preview_rows === null || $preview_rows < 1) {
		$preview_rows = 10;
	}

	$rule = [
		'type'    => $type,
		'message' => $message,
		'name'    => $name
	];

	$result = syslog_rule_preview($rule, $rule_type, (int) $preview_rows);

	// Escape every returned message cell against XSS before the client
	// renders it; the JSON encoder alone is not an HTML escape.
	$encoded = syslog_json_safe($result);

	return (string) $encoded;
}

/**
 * Describe a versioned filter document in plain English for the rule lists.
 *
 * @param string $json The stored rule text.
 *
 * @return array{summary: string, hover: string} A one-line summary and the indented hover markup, or the raw text and '' when the text is not a filter document.
 */
function syslog_filter_rule_display(string $json): array {
	$document = json_decode($json, true);

	if (!is_array($document) || !isset($document['conditions']) || !is_array($document['conditions'])) {
		return ['summary' => $json, 'hover' => ''];
	}

	$fields    = syslog_search_fields();
	$operators = ['contains' => __('contains', 'syslog'), 'begins' => __('begins with', 'syslog'), 'ends' => __('ends with', 'syslog')];
	$choices   = null;
	$lines     = [];
	$found     = false;

	$walk = function (array $conditions, int $depth) use (&$walk, &$lines, &$choices, &$found, $fields, $operators): string {
		$parts = [];

		foreach ($conditions as $condition) {
			if (!is_array($condition)) {
				continue;
			}

			$prefix = cacti_sizeof($parts) ? (is_string($condition['join'] ?? null) && strtoupper($condition['join']) === 'OR' ? __('OR', 'syslog') : __('AND', 'syslog')) . ' ' : '';
			$prefix .= !empty($condition['negative']) ? __('NOT', 'syslog') . ' ' : '';

			if (isset($condition['rows']) && is_array($condition['rows'])) {
				$lines[] = [$depth, $prefix . '('];
				$inner   = $walk($condition['rows'], $depth + 1);
				$lines[] = [$depth, ')'];
				$parts[] = $prefix . '(' . $inner . ')';
			} elseif (is_string($condition['field'] ?? null) && is_string($condition['operator'] ?? null) && isset($condition['value']) && is_scalar($condition['value'])) {
				$field = $condition['field'];
				$value = (string) $condition['value'];

				if ($field === 'facility_id' || $field === 'priority_id') {
					// shortcut: two reference lookups per list row that uses facility/priority (the lists can show all rows); cache per request if rule counts grow into the hundreds.
					$choices ??= array_map(fn ($list) => array_column($list, 1, 0), syslog_search_choices());
					$label   = $fields[substr($field, 0, -3)] ?? $field;
					$value   = $choices[$field][$value] ?? $value;
				} else {
					$label = $fields[$field] ?? $field;
					$value = '"' . $value . '"';
				}

				$text    = $prefix . $label . ' ' . ($operators[$condition['operator']] ?? $condition['operator']) . ' ' . $value;
				$lines[] = [$depth, $text];
				$parts[] = $text;
				$found   = true;
			}
		}

		return implode(' ', $parts);
	};

	$summary = $walk($document['conditions'], 0);

	if (!$found) {
		return ['summary' => $json, 'hover' => ''];
	}

	$hover = array_map(fn ($line) => str_repeat('&nbsp;', 4 * $line[0]) . html_escape($line[1]), $lines);

	return ['summary' => $summary, 'hover' => implode('<br>', $hover)];
}

/**
 * Human readable one-line summary of a versioned filter document for list pages.
 *
 * @param string $json The versioned filter document.
 *
 * @return string The summary, or the raw string when not a filter document.
 */
function syslog_filter_rule_summary($json) {
	return syslog_filter_rule_display((string) $json)['summary'];
}

/**
 * Print the "Search String" cell of an Alert, Removal or Report rule list row.
 *
 * @param array $rule The rule row; uses its type, message and id.
 *
 * @return void
 */
function syslog_rule_search_cell(array $rule): void {
	$display = $rule['type'] === 'filter' ? syslog_filter_rule_display((string) $rule['message']) : ['summary' => (string) $rule['message'], 'hover' => ''];
	$max     = (int) read_config_option('max_title_length') ?: 80;

	// Trim before escaping so an entity is never cut in half.
	$text = title_trim($display['summary'], $max);

	if ($display['hover'] === '' && $text !== $display['summary']) {
		$display['hover'] = html_escape($display['summary']);
	}

	$summary = html_escape($text);

	// The tooltip renders the decoded title as HTML, so the already-escaped hover is escaped once more. Cacti's html_escape() never double-encodes.
	$title = htmlspecialchars($display['hover'], ENT_QUOTES | ENT_HTML5, 'UTF-8');

	form_selectable_cell($summary, $rule['id'], '', '', $title);
}

/**
 * Apply every enabled removal rule against the given table, either deleting
 * matching records or transferring them to the syslog_removed table.
 *
 * @param string $table   The table to process ('syslog' or 'syslog_incoming').
 * @param int    $max_seq The highest incoming sequence number to consider.
 * @param int    $rule_id Limit processing to this removal rule, or 0 for every enabled rule.
 *
 * @return array{removed: int, xferred: int} Counts of removed and transferred records.
 */
function syslog_remove_items($table, $max_seq, $rule_id = 0) {
	global $config, $syslog_cnn, $syslog_incoming_config;
	global $syslogdb_default;

	syslog_debug('-------------------------------------------------------------------------------------');
	syslog_debug('Processing Removal Rules...');

	if ($rule_id > 0) {
		$rows = syslog_db_fetch_assoc_prepared("SELECT *
			FROM `$syslogdb_default`.`syslog_remove`
			WHERE enabled = 'on'
			AND id = ?",
			[$rule_id]);
	} elseif ($table == 'syslog') {
		$rows = syslog_db_fetch_assoc("SELECT *
			FROM `$syslogdb_default`.`syslog_remove`
			WHERE enabled = 'on'");
	} else {
		$rows = syslog_db_fetch_assoc("SELECT *
			FROM `$syslogdb_default`.`syslog_remove`
			WHERE enabled='on'");
	}

	syslog_debug(sprintf('Found   %5s - Removal Rule(s) to process', cacti_sizeof($rows)));
	syslog_status_set('last_delete_rules_processed', cacti_sizeof($rows));
	syslog_status_increment('total_delete_rules_processed', cacti_sizeof($rows));

	$removed = 0;
	$xferred = 0;
	$fired   = [];

	if ($table == 'syslog_incoming') {
		$total = syslog_db_fetch_cell_prepared("SELECT COUNT(*)
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `status` = 1
			AND `seq` <= ?",
			[$max_seq]);
	} else {
		$total = 0;
	}

	if (cacti_sizeof($rows)) {
		foreach ($rows as $remove) {
			$sql_where = '';
			$params    = [];

			// The transferal INSERT joins the incoming table with an
			// alias, so the shared WHERE would be ambiguous there while
			// the plain DELETE needs unqualified columns.  Compile both
			// shapes up front and track them separately.
			$insert_where  = '';
			$insert_params = [];

			if ($remove['type'] == 'filter') {
				if ($table == 'syslog_incoming') {
					$remove['max_seq'] = $max_seq;

					$compiled = syslog_get_removal_rule_sql($remove, $table);

					if (cacti_sizeof($compiled)) {
						$sql_where = $compiled['sql'];
						$params    = $compiled['params'];
					} else {
						syslog_debug("Removal Rule '" . $remove['name'] . "' filter is invalid: " . ($GLOBALS['syslog_rule_filter_error'] ?? 'unknown error'));
					}

					if ($remove['method'] != 'del') {
						$insert_compiled = syslog_get_removal_rule_sql($remove, $table, 'si.');

						if (cacti_sizeof($insert_compiled)) {
							$insert_where  = $insert_compiled['sql'];
							$insert_params = $insert_compiled['params'];
						} else {
							$insert_where  = '';
							$insert_params = [];
						}
					}
				} else {
					$compiled = syslog_get_removal_rule_sql($remove, $table);

					if (cacti_sizeof($compiled)) {
						$sql_where = $compiled['sql'];
						$params    = $compiled['params'];
					} else {
						syslog_debug("Removal Rule '" . $remove['name'] . "' filter is invalid: " . ($GLOBALS['syslog_rule_filter_error'] ?? 'unknown error'));
					}
				}
			} elseif ($remove['type'] == 'facility') {
				if ($table == 'syslog_incoming') {
					$facility  = syslog_incoming_facility_condition((string) $remove['message']);
					$sql_where = 'WHERE ' . $facility['sql'] . '
						AND `status` = 1
						AND `seq` <= ?';

					$params   = $facility['params'];
					$params[] = $max_seq;
				} else {
					$facility_id = syslog_db_fetch_cell_prepared("SELECT facility_id
						FROM `$syslogdb_default`.`syslog_facilities`
						WHERE facility = ?",
						[$remove['message']]);

					if (!empty($facility_id)) {
						$sql_where = 'WHERE facility_id = ?';
						$params[]  = $facility_id;
					}
				}
			} elseif ($remove['type'] == 'program') {
				if ($table == 'syslog_incoming') {
					$sql_where = 'WHERE `program` = ?
						AND `status` = 1
						AND `seq` <= ?';

					$params[] = $remove['message'];
					$params[] = $max_seq;
				} else {
					$program_id = syslog_db_fetch_cell_prepared("SELECT program_id
						FROM `$syslogdb_default`.`syslog_programs`
						WHERE program = ?", [$remove['message']]);

					if (!empty($program_id)) {
						$sql_where = 'WHERE program_id = ?';
						$params[]  = $program_id;
					}
				}
			} elseif ($remove['type'] == 'host') {
				if ($table == 'syslog_incoming') {
					$sql_where = 'WHERE `host` = ?
						AND `status` = 1
						AND `seq` <= ?';

					$params[] = $remove['message'];
					$params[] = $max_seq;
				} else {
					$host_id = syslog_db_fetch_cell_prepared("SELECT host_id
						FROM `$syslogdb_default`.`syslog_hosts`
						WHERE host = ?",
						[$remove['message']]);

					if (!empty($host_id)) {
						$sql_where = 'WHERE host_id = ?';
						$params[]  = $host_id;
					}
				}
			} elseif ($remove['type'] == 'messageb') {
				if ($table == 'syslog_incoming') {
					$sql_where = 'WHERE `' . $syslog_incoming_config['textField'] . '` LIKE ?
						AND `status` = 1
						AND `seq` <= ?';

					$params[] = $remove['message'] . '%';
					$params[] = $max_seq;
				} else {
					$sql_where = 'WHERE message LIKE ?';
					$params[]  = $remove['message'] . '%';
				}
			} elseif ($remove['type'] == 'messagec') {
				if ($table == 'syslog_incoming') {
					$sql_where = 'WHERE `' . $syslog_incoming_config['textField'] . '` LIKE ?
						AND `status` = 1
						AND `seq` <= ?';

					$params[] = '%' . $remove['message'] . '%';
					$params[] = $max_seq;
				} else {
					$sql_where = 'WHERE message LIKE ?';
					$params[]  = '%' . $remove['message'] . '%';
				}
			} elseif ($remove['type'] == 'messagee') {
				if ($table == 'syslog_incoming') {
					$sql_where = 'WHERE `' . $syslog_incoming_config['textField'] . '` LIKE ?
						AND `status` = 1
						AND `seq` <= ?';

					$params[] = '%' . $remove['message'];
					$params[] = $max_seq;
				} else {
					$sql_where = 'WHERE message LIKE ?';
					$params[]  = '%' . $remove['message'];
				}
			} elseif ($remove['type'] == 'sql') {
				if ($table == 'syslog_incoming') {
					$sql_where = 'WHERE (' . $remove['message'] . ')
						AND `status` = 1
						AND `seq` <= ?';

					$params[] = $max_seq;
				} else {
					$sql_where = 'WHERE (' . $remove['message'] . ')';
				}
			}

			if ($sql_where != '') {
				$transaction_started = false;
				$move_failed         = false;
				$messages_xferred    = 0;
				$messages_removed    = 0;

				if ($remove['method'] != 'del') {
					if (!syslog_db_execute('START TRANSACTION')) {
						cacti_log("SYSLOG ERROR: Unable to start transaction for removal rule '" . $remove['name'] . "'", false, 'SYSLOG');

						continue;
					}

					$transaction_started = true;

					if ($table == 'syslog_incoming') {
						if ($remove['type'] == 'filter') {
							// Filter rules compile an alias-qualified WHERE
							// for this joined INSERT separately.
							if ($insert_where == '') {
								syslog_db_execute('ROLLBACK');

								continue;
							}

							$move_failed = !syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog_removed`
								(logtime, priority_id, facility_id, program_id, host_id, message, message_digest, threshold_breached, replication_source_poller_id, replication_source_event_id)
								SELECT si.logtime, si.priority_id, si.facility_id, sp.program_id, sh.host_id, si.message, MD5(si.message), si.threshold_breached, {$config['poller_id']}, si.seq
								FROM `$syslogdb_default`.`syslog_incoming` AS si
								INNER JOIN `$syslogdb_default`.`syslog_hosts` AS sh
								ON sh.host = si.host
								INNER JOIN `$syslogdb_default`.`syslog_programs` AS sp
								ON sp.program = si.program $insert_where", $insert_params);
						} else {
							// The shared WHERE names host and program unqualified, which
							// the joined reference tables would make ambiguous, so it
							// filters the staging rows before the join.
							$move_failed = !syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog_removed`
								(logtime, priority_id, facility_id, program_id, host_id, message, message_digest, threshold_breached, replication_source_poller_id, replication_source_event_id)
								SELECT si.logtime, si.priority_id, si.facility_id, sp.program_id, sh.host_id, si.message, MD5(si.message), si.threshold_breached, {$config['poller_id']}, si.seq
								FROM (SELECT * FROM `$syslogdb_default`.`syslog_incoming` $sql_where) AS si
								INNER JOIN `$syslogdb_default`.`syslog_hosts` AS sh
								ON sh.host = si.host
								INNER JOIN `$syslogdb_default`.`syslog_programs` AS sp
								ON sp.program = si.program", $params);
						}
					} else {
						$move_failed = !syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog_removed`
							(logtime, priority_id, facility_id, program_id, host_id, message, message_digest, threshold_breached, replication_source_poller_id, replication_source_event_id)
							SELECT logtime, priority_id, facility_id, program_id, host_id, message, MD5(message), threshold_breached, replication_source_poller_id, replication_source_event_id
							FROM `$syslogdb_default`.`syslog` $sql_where", $params);
					}

					if ($move_failed) {
						syslog_db_execute('ROLLBACK');
						cacti_log("SYSLOG ERROR: Rolled back removal rule '" . $remove['name'] . "' after archive insert failed", false, 'SYSLOG');

						continue;
					}

					$messages_xferred = db_affected_rows($syslog_cnn);
				}

				if ($table == 'syslog_incoming' && $remove['method'] != 'del') {
					$replication_where  = $remove['type'] == 'filter' ? $insert_where : $sql_where;
					$replication_params = $remove['type'] == 'filter' ? $insert_params : $params;

					if (!syslog_replication_enqueue_incoming($replication_where, $replication_params, 'syslog_removed')) {
						syslog_db_execute('ROLLBACK');
						cacti_log("SYSLOG ERROR: Rolled back removal rule '" . $remove['name'] . "' after replication outbox insert failed", false, 'SYSLOG');

						continue;
					}
				}

				if ($table == 'syslog_incoming') {
					$move_failed = !syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_incoming` $sql_where", $params);
				} else {
					$move_failed = !syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog` $sql_where", $params);
				}

				if ($move_failed) {
					if ($transaction_started) {
						syslog_db_execute('ROLLBACK');
						cacti_log("SYSLOG ERROR: Rolled back removal rule '" . $remove['name'] . "' after delete failed", false, 'SYSLOG');
					}

					continue;
				}

				$messages_removed = db_affected_rows($syslog_cnn);

				if ($transaction_started && !syslog_db_execute('COMMIT')) {
					syslog_db_execute('ROLLBACK');
					cacti_log("SYSLOG ERROR: Unable to commit transaction for removal rule '" . $remove['name'] . "'", false, 'SYSLOG');

					continue;
				}

				$xferred += $messages_xferred;
				$removed += $messages_removed;

				if (($messages_xferred + $messages_removed) > 0) {
					syslog_debug(sprintf("Matched %5s - Record(s) for Removal Rule '%s'", $messages_removed, $remove['name']));

					$fired[] = [
						'name'  => $remove['name'],
						'count' => $messages_xferred + $messages_removed
					];
				}
			}
		}
	}

	syslog_status_set('last_delete_rules_fired', syslog_status_rule_activity_json($fired));

	syslog_debug(sprintf('Removed %5s - Record(s) from ' . $table, $removed));
	syslog_debug(sprintf('Xferred %5s - Record(s) to the syslog_removed table', $xferred));

	return ['removed' => $removed, 'xferred' => $xferred];
}

/**
 * Sets the CSS class for each alert log row of the syslog table as it is
 * displayed. The classes reuse the same Kiwi-style pastel tints that the
 * main syslog table applies per priority, so both tables share one look.
 *
 * @param mixed $severity  The alert severity of the row.
 * @param mixed $tip_title The row tooltip title (unused, kept for compatibility).
 *
 * @return void
 */
function syslog_log_row_color($severity, $tip_title): void {
	$class = '';

	switch($severity) {
		case '':
		case '0':
			$class = 'logInfo';

			break;
		case '1':
			$class = 'logWarning';

			break;
		case '2':
			$class = 'logAlert';

			break;
	}

	print "<tr class='tableRow selectable syslogRow $class'>\n";
}

/**
 * Returns the CSS class for a syslog priority level as it is displayed.
 *
 * @param mixed $priority The syslog priority level (0-7).
 *
 * @return string The CSS class name, empty for an unknown priority.
 */
function syslog_priority_class($priority): string {
	switch($priority) {
		case '0':
			$class = 'logEmergency';

			break;
		case '1':
			$class = 'logAlert';

			break;
		case '2':
			$class = 'logCritical';

			break;
		case '3':
			$class = 'logError';

			break;
		case '4':
			$class = 'logWarning';

			break;
		case '5':
			$class = 'logNotice';

			break;
		case '6':
			$class = 'logInfo';

			break;
		case '7':
			$class = 'logDebug';

			break;
	}

	return $class ?? '';
}

/**
 * Prints the opening row tag with the priority CSS class for each row of
 * the syslog table as it is displayed. It supports both the legacy as well
 * as the new approach to controlling these colors.
 *
 * @param mixed $priority The syslog priority level of the row.
 * @param mixed $message  The syslog message (unused, kept for compatibility).
 *
 * @return string Always an empty string, kept for legacy row composition.
 */
function syslog_row_color($priority, $message): string {
	$priority_class = syslog_priority_class($priority);
	print "<tr class='tableRow selectable syslogRow syslog-detail-row " . html_escape($priority_class) . "'>";

	return '';
}

/**
 * Render compact metadata labels without changing the surrounding table theme.
 *
 * @param mixed  $value The facility or priority value to display.
 * @param string $type  The label type ('priority' or 'facility').
 *
 * @return string The formatted HTML label.
 */
function syslog_metadata_label($value, string $type): string {
	$value    = (string) $value;
	$class    = $type === 'priority' ? 'syslogSeverity' : 'syslogFacility';
	$modifier = preg_replace('/[^a-z]/', '', strtolower($value));

	return '<span class="' . $class . ' ' . $class . '-' . html_escape($modifier) . '">' . html_escape($value) . '</span>';
}

/**
 * Render a displayed device or program value as a direct filter action.
 *
 * @param mixed  $value The displayed value to render as a filter button.
 * @param string $field The field the filter applies to.
 *
 * @return string The formatted HTML filter button.
 */
function syslog_value_filter_button($value, string $field): string {
	$value = (string) $value;

	if ($value === '') {
		return html_escape(__('Unknown', 'syslog'));
	}
	$class = 'syslogValueFilter';

	if ($field === 'host') {
		$class .= ' syslogHostLabel';
	}

	if ($field === 'program') {
		$class .= ' syslogProgramLabel';
	}

	if ($field === 'priority') {
		$class .= ' syslogSeverity syslogSeverity-' . html_escape(preg_replace('/[^a-z]/', '', strtolower($value)));
	}

	return '<button type="button" class="' . $class . '" data-filter-field="' . html_escape($field) . '" data-filter-value="' . html_escape($value) . '">' . html_escape($value) . '</button>';
}

/**
 * Build the SQL host filter clauses from the current host request filter.
 * The resulting clauses are returned through the $hostfilter and
 * $hostfilter_log globals.
 *
 * @param mixed $tab The current tab (unused, kept for compatibility).
 *
 * @return void
 */
function sql_hosts_where($tab) {
	global $hostfilter, $hostfilter_log, $syslog_incoming_config;
	global $syslogdb_default;

	$hostfilter     = '';
	$hostfilter_log = '';
	$hosts_array    = [];
	$host_ids       = [];

	if (!isempty_request_var('host') && get_nfilter_request_var('host') != 'null') {
		$hostarray = explode(',', trim(get_nfilter_request_var('host')));

		if ($hostarray[0] != '0') {
			foreach ($hostarray as $host_id) {
				input_validate_input_number($host_id);

				if ($host_id > 0) {
					$host_ids[] = (int) $host_id;

					$log_host = syslog_db_fetch_cell_prepared("SELECT host
						FROM `$syslogdb_default`.`syslog_hosts`
						WHERE host_id = ?",
						[$host_id]);

					if (!empty($log_host)) {
						$hosts_array[] = db_qstr($log_host);
					}
				}
			}

			if (cacti_sizeof($hosts_array)) {
				$hostfilter_log = ' host IN(' . implode(',', $hosts_array) . ')';
			}

			// Host id 0 does not exist: a filter without a usable id matches nothing.
			$hostfilter .= ' host_id IN(' . implode(',', $host_ids ?: [0]) . ')';
		}
	}
}

/**
 * Prefix values that spreadsheet applications could interpret as formulas.
 * Non-string values are returned unchanged for callers that preserve types.
 *
 * Only literal spaces are stripped before the check; a leading tab or CR is
 * itself a formula trigger in some importers and must stay detectable as
 * the first character rather than being treated as skippable whitespace.
 *
 * @param  mixed $value Value destined for CSV output.
 * @return mixed Sanitized CSV value.
 */
function syslog_csv_safe($value) {
	if (!is_string($value) || $value === '') {
		return $value;
	}

	if (str_starts_with($value, "'")) {
		return $value;
	}

	$stripped = ltrim($value, ' ');

	if ($stripped === '') {
		return $value;
	}

	if (preg_match('/^[=+\-@\t\r]/', $stripped) === 1) {
		return "'" . $value;
	}

	return $value;
}

/**
 * Stream the current syslog or alert log view to the browser as a CSV file
 * download.
 *
 * @param mixed $tab The current tab ('syslog' or an alert log tab).
 *
 * @return void
 */
function syslog_export($tab) {
	if (!empty($GLOBALS['syslog_search_error'])) {
		http_response_code(400);
		header('Content-Type: text/plain; charset=UTF-8');
		print $GLOBALS['syslog_search_error'];

		return;
	}

	global $syslog_incoming_config, $severities;
	global $syslogdb_default;

	if (defined('SYSLOG_CONFIG')) {
		include(SYSLOG_CONFIG);
	}

	if ($tab == 'syslog') {
		header('Content-type: application/excel');
		header('Content-Disposition: attachment; filename=syslog_view-' . date('Y-m-d',time()) . '.csv');

		$sql_where  = '';
		$messages   = get_syslog_messages($sql_where, 100000, $tab);

		$hosts = array_rekey(
			syslog_db_fetch_assoc("SELECT host_id, host
				FROM `$syslogdb_default`.`syslog_hosts`"),
			'host_id', 'host'
		);

		$facilities = array_rekey(
			syslog_db_fetch_assoc("SELECT facility_id, facility
				FROM `$syslogdb_default`.`syslog_facilities`"),
			'facility_id', 'facility'
		);

		$priorities = array_rekey(
			syslog_db_fetch_assoc("SELECT priority_id, priority
				FROM `$syslogdb_default`.`syslog_priorities`"),
			'priority_id', 'priority'
		);

		$programs = array_rekey(
			syslog_db_fetch_assoc("SELECT program_id, program
				FROM `$syslogdb_default`.`syslog_programs`"),
			'program_id', 'program'
		);

		$fp = fopen('php://output', 'w');

		if ($fp === false) {
			return;
		}

		// PHP 8.4 deprecates fputcsv() without an explicit $escape; '' matches the
		// upcoming default and emits RFC 4180 CSV for messages containing backslashes.
		$line = ['host', 'facility', 'priority', 'program', 'date', 'message'];

		fputcsv($fp, $line, ',', '"', '');

		if (cacti_sizeof($messages)) {
			foreach ($messages as $message) {
				if (isset($facilities[$message['facility_id']])) {
					$facility = $facilities[$message['facility_id']];
				} else {
					$facility = 'Unknown';
				}

				if (isset($programs[$message['program_id']])) {
					$program = $programs[$message['program_id']];
				} else {
					$program = 'Unknown';
				}

				if (isset($priorities[$message['priority_id']])) {
					$priority = $priorities[$message['priority_id']];
				} else {
					$priority = 'Unknown';
				}

				if (isset($hosts[$message['host_id']])) {
					$host = $hosts[$message['host_id']];
				} else {
					$host = 'Unknown';
				}

				$logmsg = $message[$syslog_incoming_config['textField']];

				$line = [
					syslog_csv_safe($host),
					syslog_csv_safe(ucfirst($facility)),
					syslog_csv_safe(ucfirst($priority)),
					syslog_csv_safe(ucfirst($program)),
					$message['logtime'],
					syslog_csv_safe($logmsg)
				];

				fputcsv($fp, $line, ',', '"', '');
			}
		}

		fclose($fp);
	} else {
		header('Content-type: application/excel');
		header('Content-Disposition: attachment; filename=alert_log_view-' . date('Y-m-d',time()) . '.csv');

		$sql_where  = '';
		$messages   = get_syslog_messages($sql_where, 100000, $tab);

		$line = ['date', 'device', 'severity', 'alertname', 'message', 'count', 'facility', 'priority'];

		$fp = fopen('php://output', 'w');

		if ($fp === false) {
			return;
		}

		fputcsv($fp, $line, ',', '"', '');

		if (cacti_sizeof($messages)) {
			foreach ($messages as $message) {
				if (isset($severities[$message['severity']])) {
					$severity = $severities[$message['severity']];
				} else {
					$severity = 'Unknown';
				}

				$line = [
					$message['logtime'],
					syslog_csv_safe($message['host']),
					syslog_csv_safe($severity),
					syslog_csv_safe($message['name']),
					syslog_csv_safe($message['logmsg']),
					$message['count'],
					syslog_csv_safe(ucfirst($message['facility'])),
					syslog_csv_safe(ucfirst($message['priority']))
				];

				fputcsv($fp, $line, ',', '"', '');
			}
		}

		fclose($fp);
	}
}

/**
 * Print a debug message to the console when debugging is enabled.
 *
 * @param string $message The debug message to print.
 *
 * @return void
 */
function syslog_debug(string $message): void {
	global $debug;

	if ($debug) {
		print date('H:i:s') . ' SYSLOG DEBUG: ' . trim($message) . PHP_EOL;
	}
}

/**
 * The database session's clock time for a Unix time, as TIMESTAMP columns such
 * as logtime are written and compared. Cacti sets the session time zone from
 * the poller's, which can differ from PHP's: the CLI often runs in UTC, and a
 * time from date() was then stored hours away from when the alarm fired.
 *
 * @param int $epoch Unix time.
 *
 * @return string 'Y-m-d H:i:s' in the database session's time zone.
 */
function syslog_db_time(int $epoch): string {
	return (string) syslog_db_fetch_cell_prepared('SELECT FROM_UNIXTIME(?)', [$epoch]);
}

/**
 * The hosts an alarm matched, for a log line or a text message: each host up
 * to five, then how many more.
 *
 * @param array<int, mixed> $hosts The matched hosts.
 *
 * @return string
 */
function syslog_alarm_host_names(array $hosts): string {
	$hosts = array_values(array_unique(array_map('strval', $hosts)));
	$names = implode(', ', array_slice($hosts, 0, 5));

	return count($hosts) > 5 ? sprintf('%s (+%d)', $names, count($hosts) - 5) : $names;
}

/**
 * Log a triggered alert to the syslog_logs table and notify the host alarm
 * hook. Both single message alerts and threshold alerts are supported. An
 * Individual alert on a System level rule is one alarm for the run, stored
 * with its last matching message, and names every host that matched.
 *
 * @param mixed                $alert_id   The alert rule ID.
 * @param mixed                $alert_name The alert rule name.
 * @param mixed                $severity   The alert severity.
 * @param array<string, mixed> $msg        The matching syslog message record.
 * @param int                  $count      The number of matching messages.
 * @param string               $html       The HTML body for the alert log entry.
 * @param array<int, mixed>    $hosts      The hosts to associate with the alarm; for a single
 *                                         message alert, by default the message's host.
 *
 * @return int|false The sequence of the new alert log entry, or false on failure.
 */
function syslog_log_alert($alert_id, $alert_name, $severity, array $msg, int $count = 1, $html = '', $hosts = []) {
	global $config, $severities;

	if ($count <= 1) {
		$save['seq']         = '';
		$save['alert_id']    = $alert_id;
		$save['logseq']      = $msg['seq'];
		$save['logtime']     = $msg['logtime'];
		$save['logmsg']      = $msg['message'];
		$save['host']        = $msg['host'];
		$save['facility_id'] = $msg['facility_id'];
		$save['priority_id'] = $msg['priority_id'];
		$save['count']       = 1;
		$save['html']        = $html;

		$id = 0;
		$id = syslog_sql_save($save, 'syslog_logs', 'seq');

		$save['seq']        = $id;
		$save['alert_name'] = $alert_name;
		$hosts              = array_values(array_unique($hosts ?: [$msg['host']]));

		// A System level rule raises one alarm for matches from several hosts.
		foreach ($hosts as $host) {
			$save['host'] = $host;
			api_plugin_hook_function('syslog_update_hostsalarm', $save);
		}

		cacti_log("WARNING: The Syslog Alert '$alert_name' with Severity '" . $severities[$severity] . "', has been Triggered on " . (count($hosts) > 1 ? 'Hosts' : 'Host') . " '" . syslog_alarm_host_names($hosts) . "', and Sequence '$id'", false, 'SYSLOG');

		return $id;
	} else {
		$save['seq']         = '';
		$save['alert_id']    = $alert_id;
		$save['logseq']      = 0;
		$save['logtime']     = syslog_db_time(time());
		$save['logmsg']      = $alert_name;
		$save['host']        = count($hosts) === 1 ? reset($hosts) : 'N/A';
		$save['facility_id'] = $msg['facility_id'];
		$save['priority_id'] = $msg['priority_id'];
		$save['count']       = $count;
		$save['html']        = $html;

		$id = 0;
		$id = syslog_sql_save($save, 'syslog_logs', 'seq');

		$save['seq']         = $id;
		$save['alert_name']  = $alert_name;

		if (cacti_sizeof($hosts)) {
			foreach ($hosts as $host) {
				$save['host'] = $host;
				api_plugin_hook_function('syslog_update_hostsalarm', $save);
			}
		}

		cacti_log("WARNING: The Syslog Instance Alert '$alert_name' with Severity '" . $severities[$severity] . "', has been Triggered, Count was '" . $count . "', and Sequence '$id'", false, 'SYSLOG');

		return $id;
	}
}

/**
 * Move or remove syslog messages that match the enabled removal rules. Only
 * allowlisted table names are accepted.
 *
 * @param string $from_table The source table name.
 * @param string $to_table   The destination table name.
 *
 * @return array{removed: int, xferred: int} The number of records removed and transferred.
 */
function syslog_manage_items($from_table, $to_table) {
	global $config, $syslog_cnn, $syslog_incoming_config;
	global $syslogdb_default;

	/*
	 * Table names are interpolated into DDL/DML below because MySQL does
	 * not bind identifiers. Reject anything outside the static allowlist
	 * so a future caller cannot turn this into a SQL injection surface.
	 */
	$allowed_tables = ['syslog', 'syslog_incoming', 'syslog_removed'];

	if (!in_array($from_table, $allowed_tables, true) || !in_array($to_table, $allowed_tables, true)) {
		cacti_log("SYSLOG ERROR: syslog_manage_items called with disallowed tables from='$from_table' to='$to_table'", false, 'SYSLOG');

		return ['removed' => 0, 'xferred' => 0];
	}

	// Select filters to work on
	$rows = syslog_db_fetch_assoc("SELECT * FROM `$syslogdb_default`.`syslog_remove` WHERE enabled = 'on'");

	syslog_debug(sprintf('Found   %5s - Removal Rule(s) to process', cacti_sizeof($rows)));
	syslog_status_set('last_delete_rules_processed', cacti_sizeof($rows));
	syslog_status_increment('total_delete_rules_processed', cacti_sizeof($rows));

	$removed = 0;
	$xferred = 0;
	$total   = 0;
	$fired   = [];

	if (cacti_sizeof($rows)) {
		foreach ($rows as $remove) {
			syslog_debug('Processing Rule  - ' . $remove['message']);

			$sql_sel = '';
			$sql_dlt = '';
			$where   = '';
			$params  = [$remove['message']];

			if ($remove['type'] == 'facility') {
				$where = "facility_id IN
					(SELECT distinct facility_id FROM `$syslogdb_default`.`syslog_facilities`
					WHERE facility = ?)";
			} elseif ($remove['type'] == 'host') {
				$where = "host_id in
					(SELECT distinct host_id FROM `$syslogdb_default`.`syslog_hosts`
					WHERE host = ?)";
			} elseif ($remove['type'] === 'program') {
				$where = "program_id IN
					(SELECT program_id FROM `$syslogdb_default`.`syslog_programs`
					WHERE program = ?)";
			} elseif ($remove['type'] === 'filter') {
				$compiled = syslog_get_removal_rule_sql($remove, 'syslog');

				if (!$compiled) {
					continue;
				}

				$where  = substr($compiled['sql'], strlen('WHERE '));
				$params = $compiled['params'];
			} elseif ($remove['type'] == 'messageb') {
				$where  = 'message LIKE ?';
				$params = [$remove['message'] . '%'];
			} elseif ($remove['type'] == 'messagec') {
				$where  = 'message LIKE ?';
				$params = ['%' . $remove['message'] . '%'];
			} elseif ($remove['type'] == 'messagee') {
				$where  = 'message LIKE ?';
				$params = ['%' . $remove['message']];
			} elseif ($remove['type'] === 'sql') {
				// The expression is the rule itself and has nothing to bind.
				$where  = '(' . $remove['message'] . ')';
				$params = [];
			}

			if ($where !== '') {
				if ($remove['method'] != 'del') {
					$sql_sel = "SELECT seq FROM `$syslogdb_default`.`$from_table`
						WHERE $where";
				} else {
					$sql_dlt = "DELETE FROM `$syslogdb_default`.`$from_table`
						WHERE $where";
				}
			}

			if ($sql_sel != '' || $sql_dlt != '') {
				$debugm = '';

				// process the removal rule first
				if ($sql_sel != '') {
					$move_count = 0;
					// first insert, then delete
					$move_records = syslog_db_fetch_assoc_prepared($sql_sel, $params);
					syslog_debug(sprintf('Found   %5s - Message(s)', cacti_sizeof($move_records)));

					if (cacti_sizeof($move_records)) {
						$messages_moved = 0;

						// seq is BIGINT UNSIGNED: keep the decimal strings, which a PHP integer could
						// narrow to a different message, and drop anything that is not one.
						$seqs = array_filter(array_map('strval', array_column($move_records, 'seq')), 'ctype_digit');

						// Chunked so a rule matching a large history cannot exceed max_allowed_packet.
						foreach (array_chunk($seqs, 10000) as $seq_chunk) {
							$all_seq = implode(', ', $seq_chunk);

							if (!syslog_db_execute('START TRANSACTION')) {
								cacti_log("SYSLOG ERROR: Unable to start transaction for removal rule '" . $remove['message'] . "'", false, 'SYSLOG');

								break;
							}

							if (!syslog_db_execute("INSERT INTO `$syslogdb_default`.`$to_table`
								(facility_id, priority_id, host_id, program_id, logtime, message, message_digest, threshold_breached, replication_source_poller_id, replication_source_event_id)
								(SELECT facility_id, priority_id, host_id, program_id, logtime, message, MD5(message), threshold_breached, replication_source_poller_id, replication_source_event_id
								FROM `$syslogdb_default`.`$from_table`
								WHERE seq IN (" . $all_seq . '))')) {
								syslog_db_execute('ROLLBACK');
								cacti_log("SYSLOG ERROR: Rolled back removal rule '" . $remove['message'] . "' after move insert failed", false, 'SYSLOG');

								break;
							}

							$chunk_moved = db_affected_rows($syslog_cnn);

							if ($chunk_moved > 0) {
								if (!syslog_db_execute("DELETE FROM `$syslogdb_default`.`$from_table`
									WHERE seq IN ($all_seq)")) {
									syslog_db_execute('ROLLBACK');
									cacti_log("SYSLOG ERROR: Rolled back removal rule '" . $remove['message'] . "' after move delete failed", false, 'SYSLOG');

									break;
								}
							}

							if (!syslog_db_execute('COMMIT')) {
								syslog_db_execute('ROLLBACK');
								cacti_log("SYSLOG ERROR: Unable to commit transaction for removal rule '" . $remove['message'] . "'", false, 'SYSLOG');

								break;
							}

							$messages_moved += $chunk_moved;
						}

						$xferred += $messages_moved;
						$move_count = $messages_moved;

						if ($messages_moved > 0) {
							$fired[] = [
								'name'  => $remove['name'],
								'count' => $messages_moved
							];
						}
					}

					$debugm = sprintf('Moved   %5s - Message(s)', $move_count);
				}

				if ($sql_dlt != '') {
					// now delete the remainder that match
					syslog_db_execute_prepared($sql_dlt, $params);
					$deleted = db_affected_rows($syslog_cnn);
					$removed += $deleted;
					$debugm   = sprintf('Deleted %5s Message(s)', $removed);

					if ($deleted > 0) {
						$fired[] = [
							'name'  => $remove['name'],
							'count' => $deleted
						];
					}
				}

				syslog_debug($debugm);
			}
		}
	}

	syslog_status_set('last_delete_rules_fired', syslog_status_rule_activity_json($fired));

	return ['removed' => $removed, 'xferred' => $xferred];
}

/**
 * get_hash_syslog - returns the current unique hash for an alert
 *
 * @param mixed $id
 * @param mixed $table
 *
 * @return string 128-bit hexadecimal hash
 */
function get_hash_syslog($id, $table) {
	$hash = syslog_db_fetch_cell_prepared('SELECT hash
		FROM ' . $table . '
		WHERE id = ?',
		[$id]);

	if (empty($hash)) {
		return generate_hash();
	}

	if (preg_match('/[a-fA-F0-9]{32}/', $hash)) {
		return $hash;
	} else {
		return generate_hash();
	}
}

/**
 * Recursively render an array of item values as one indented XML tag per key.
 *
 * @param array<string|int, mixed> $array The array to convert.
 *
 * @return string The XML fragment.
 */
function syslog_ia2xml(array $array): string {
	$xml = '';

	if (cacti_sizeof($array)) {
		foreach ($array as $key=>$value) {
			if (is_array($value)) {
				$xml .= "\t<$key>" . syslog_ia2xml($value) . "</$key>\n";
			} else {
				$xml .= "\t<$key>" . html_escape((string) $value) . "</$key>\n";
			}
		}
	}

	return $xml;
}

/**
 * Wrap an array of item values in a numbered XML tag block.
 *
 * @param array<string|int, mixed> $array The array to convert.
 * @param string                   $tag   The tag name to wrap the data in.
 *
 * @return string The XML fragment.
 */
function syslog_array2xml(array $array, string $tag = 'template'): string {
	static $index = 1;

	$xml = "<$tag$index>\n" . syslog_ia2xml($array) . "</$tag$index>\n";

	$index++;

	return $xml;
}

/**
 * syslog_execute_ticket_command - run the configured ticketing command for an alert
 *
 * @param array  $alert         The alert row from syslog_alert table
 * @param array  $hostlist      Hostnames matched by the alert
 * @param string $error_message sprintf template used if exec() returns non-zero
 *
 * @return void
 */
function syslog_execute_ticket_command($alert, $hostlist, $error_message) {
	if (syslog_alarmmanager_selected($alert)) {
		return;
	}
	$command = read_config_option('syslog_ticket_command');

	if ($command != '') {
		$command = trim($command);
	}

	if ($alert['open_ticket'] == 'on' && $command != '') {
		// trim surrounding quotes so paths like "/usr/bin/cmd" resolve correctly
		$cparts     = preg_split('/\s+/', trim($command)) ?: [''];
		$executable = trim($cparts[0], '"\'');

		if (cacti_sizeof($cparts) && is_executable($executable)) {
			$command = $command .
				' --alert-name=' . cacti_escapeshellarg(clean_up_name($alert['name'])) .
				' --severity=' . cacti_escapeshellarg($alert['severity']) .
				' --hostlist=' . cacti_escapeshellarg(implode(',', $hostlist)) .
				' --message=' . cacti_escapeshellarg($alert['message']);

			$output = [];
			$return = 0;

			exec($command, $output, $return);

			if ($return !== 0) {
				cacti_log(sprintf($error_message, $alert['name'], $return, implode(', ', $output)), false, 'SYSLOG');
			}
		} else {
			$reason = (strpos($executable, DIRECTORY_SEPARATOR) === false)
				? 'PATH-based lookups are not supported; use an absolute path'
				: 'file not found or not marked executable';
			cacti_log("SYSLOG ERROR: Ticket command is not executable: '$command' -- $reason", false, 'SYSTEM');
		}
	}
}

/**
 * syslog_execute_alert_command - run the per-alert shell command for a matched result
 *
 * @param array  $alert    The alert row from syslog_alert table
 * @param array  $results  The matched syslog result row
 * @param string $hostname Resolved hostname for the source device
 *
 * @return bool True when the command exits successfully.
 */
function syslog_execute_alert_command($alert, $results, $hostname, string $event = 'breach'): bool {
	if (syslog_alarmmanager_selected($alert)) {
		return true;
	}
	/* alert_replace_variables() escapes each substituted token (<ALERTID>,
	 * <HOSTNAME>, <PRIORITY>, <FACILITY>, <MESSAGE>, <SEVERITY>) with
	 * cacti_escapeshellarg(). The command template itself comes from admin
	 * configuration ($alert['command']) and is trusted at that boundary.
	 * Do not introduce additional substitution paths that bypass this escaping. */
	$label = $event === 'clear' ? 'Recovery' : 'Alert';

	// That escaping is inverted inside quotes, so never run such a template.
	if (syslog_command_has_quoted_token((string) $alert['command'])) {
		cacti_log("SYSLOG ERROR: $label command for Alert '" . $alert['name'] . "' not run: a substitution token such as <MESSAGE> is inside quotes or backticks, after a backslash, joined to other shell syntax, or in a command that uses $( ), \${ }, here-documents or line breaks. Place it after a space, =, comma or colon in a simple command; its value is quoted automatically", false, 'SYSLOG');

		return false;
	}

	$command = alert_replace_variables($alert, $results, $hostname);

	// trim surrounding quotes so paths like "/usr/bin/cmd" resolve correctly
	$cparts     = preg_split('/\s+/', trim($command)) ?: [''];
	$executable = trim($cparts[0], '"\'');

	$output = [];
	$return = 0;

	if (cacti_sizeof($cparts) && is_executable($executable)) {
		$environment = [
			'SYSLOG_EVENT'     => $event,
			'SYSLOG_BREACH_ID' => $alert['_threshold_state']['breach_key'] ?? '',
			'SYSLOG_ALERT_ID'  => (string) $alert['id'],
			'SYSLOG_HOSTNAME'  => $hostname,
			'SYSLOG_POLLER_ID' => (string) ($alert['_threshold_state']['source_poller_id'] ?? ($GLOBALS['config']['poller_id'] ?? 1))
		];
		$previous = [];

		foreach ($environment as $name => $value) {
			$previous[$name] = getenv($name);
			putenv($name . '=' . $value);
		}

		try {
			exec($command, $output, $return);
		} finally {
			foreach ($previous as $name => $value) {
				putenv($value === false ? $name : $name . '=' . $value);
			}
		}

		if ($return !== 0 && !empty($output)) {
			cacti_log('SYSLOG NOTICE: ' . $label . ' command output: ' . implode(', ', $output), true, 'SYSTEM');
		}

		if ($return !== 0) {
			cacti_log(sprintf('ERROR: %s command failed.  Alert:%s, Exit:%s, Output:%s', $label, $alert['name'], $return, implode(', ', $output)), false, 'SYSLOG');
		}

		return $return === 0;
	} else {
		$reason = (strpos($executable, DIRECTORY_SEPARATOR) === false)
			? 'PATH-based lookups are not supported; use an absolute path'
			: 'file not found or not marked executable';
		cacti_log("SYSLOG ERROR: $label command is not executable: '$command' -- $reason", false, 'SYSTEM');
	}

	return false;
}

/**
 * syslog_process_alerts - Process each of the Syslog Alerts
 *
 * Syslog Alerts come in essentially 4 types
 *
 * System Wide non-threshold alerts - These alerts are simply alerts that match the pattern defined by the alert
 * System Wide threshold alerts     - These alerts are syslog messages that both match the pattern and have more than the
 *                                    threshold amount within the configured rolling window (or collector cycle when unset)
 * Host based non-threshold alerts  - Alerts that happen on a per host basis, so you can alert for each host that the syslog message
 *                                    occurred to.
 * Host based threshold alerts      - Like the system level alert, it's an alert that happens more than x times per host.
 *
 * The advantage and reason for having host based alerts is that it allows you to target ticket generation for a specific host
 * and more importantly, to be able to have a separate re-alert cycles for that very same message as there can be similar messages
 * happening all the time at the system level, so it's hard to target a single host for re-alert rules.
 *
 * @param int $max_seq The max_seq to process
 *
 * @return array An array of the number of alerts processed and the number of alerts generated
 */
/**
 * Return true when a day expression contains the given ISO weekday (1=Mon).
 */
function syslog_alert_schedule_day_matches(string $expression, int $weekday): bool {
	$days       = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7, '1' => 1, '2' => 2, '3' => 3, '4' => 4, '5' => 5, '6' => 6, '7' => 7];
	$expression = strtolower(trim($expression));

	if ($expression === '*') {
		return true;
	}

	foreach (explode(',', $expression) as $part) {
		$range = array_map('trim', explode('-', $part, 2));
		$start = $days[substr($range[0], 0, 3)] ?? 0;
		$end   = $days[substr($range[1] ?? $range[0], 0, 3)] ?? 0;

		if ($start && $end && (($start <= $end && $weekday >= $start && $weekday <= $end) || ($start > $end && ($weekday >= $start || $weekday <= $end)))) {
			return true;
		}
	}

	return false;
}

/**
 * Determine whether a local-time maintenance schedule is active.
 * Schedules contain one or more "days HH:MM-HH:MM" windows, separated by
 * newlines or semicolons; overnight windows apply to the following morning.
 */
function syslog_alert_schedule_is_active(string $schedule, ?int $timestamp = null): bool {
	if (trim($schedule) === '') {
		return false;
	}

	$timestamp = $timestamp ?? time();
	$weekday   = (int) date('N', $timestamp);
	$minute    = ((int) date('G', $timestamp) * 60) + (int) date('i', $timestamp);

	foreach (preg_split('/[;\r\n]+/', $schedule) ?: [] as $window) {
		if (!preg_match('/^\s*([^\s]+)\s+(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})\s*$/', $window, $matches)) {
			continue;
		}
		$start = ((int) $matches[2] * 60) + (int) $matches[3];
		$end   = ((int) $matches[4] * 60) + (int) $matches[5];

		if ($start > 1439 || $end > 1439) {
			continue;
		}

		if ($start <= $end && syslog_alert_schedule_day_matches($matches[1], $weekday) && $minute >= $start && $minute <= $end) {
			return true;
		}

		if ($start > $end && (($minute >= $start && syslog_alert_schedule_day_matches($matches[1], $weekday)) || ($minute <= $end && syslog_alert_schedule_day_matches($matches[1], $weekday === 1 ? 7 : $weekday - 1)))) {
			return true;
		}
	}

	return false;
}

/** Build a single maintenance window from the day and time form controls. */
function syslog_alert_maintenance_window(string $days, string $start, string $end): string {
	if ($days === '0' || !preg_match('/^[1-7](,[1-7])*$/', $days) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $start) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $end) || $start === $end) {
		return '';
	}

	return "$days $start-$end";
}

/** Return true while a valid local one-time maintenance interval is active. */
function syslog_alert_datetime_window_is_active(string $start, string $end, ?int $timestamp = null): bool {
	if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $end)) {
		return false;
	}
	$start_time = strtotime($start);
	$end_time   = strtotime($end);
	$timestamp  = $timestamp ?? time();

	return $start_time !== false && $end_time !== false && $end_time > $start_time && $timestamp >= $start_time && $timestamp <= $end_time;
}

/**
 * Check cooldown and duplicate state for a rule notification.
 *
 * @return array{allowed:bool,scope_key:string,dedup_hash:string}
 */
function syslog_alert_suppression_check(array $alert, string $hostname, array $matches): array {
	$scope_key = $hostname !== '' ? $hostname : 'system';
	// The sender chooses the message text, so each part is serialized with its
	// length: text in one message cannot imitate a second match. 40 digits fit
	// the column; a record from an older version only ends its window early.
	$messages  = array_unique(array_map(static fn ($match) => serialize([(string) ($match['host'] ?? ''), (string) ($match['message'] ?? '')]), $matches));
	sort($messages, SORT_STRING);
	$dedup_hash     = substr(hash('sha256', serialize($messages)), 0, 40);
	$cooldown_value = (int) ($alert['cooldown_minutes'] ?? -1);
	$dedup_value    = (int) ($alert['deduplication_minutes'] ?? -1);
	$cooldown       = $cooldown_value >= 0 ? $cooldown_value : (int) read_config_option('syslog_alert_cooldown_minutes');
	$dedup          = $dedup_value >= 0 ? $dedup_value : (int) read_config_option('syslog_alert_deduplication_minutes');
	$now            = time();

	if ($cooldown > 0) {
		$last_sent = (int) syslog_db_fetch_cell_prepared('SELECT MAX(last_sent) FROM syslog_alert_suppression WHERE alert_id = ? AND scope_key = ?', [$alert['id'], $scope_key]);

		if ($last_sent > $now - ($cooldown * 60)) {
			return ['allowed' => false, 'scope_key' => $scope_key, 'dedup_hash' => $dedup_hash];
		}
	}

	if ($dedup > 0) {
		$last_sent = (int) syslog_db_fetch_cell_prepared('SELECT last_sent FROM syslog_alert_suppression WHERE alert_id = ? AND scope_key = ? AND dedup_hash = ?', [$alert['id'], $scope_key, $dedup_hash]);

		if ($last_sent > $now - ($dedup * 60)) {
			return ['allowed' => false, 'scope_key' => $scope_key, 'dedup_hash' => $dedup_hash];
		}
	}

	return ['allowed' => true, 'scope_key' => $scope_key, 'dedup_hash' => $dedup_hash];
}

/** Record a notification after it has been sent. */
function syslog_alert_suppression_record(array $alert, array $state): void {
	syslog_db_execute_prepared('INSERT INTO syslog_alert_suppression (alert_id, scope_key, dedup_hash, last_sent) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE last_sent = VALUES(last_sent)', [$alert['id'], $state['scope_key'], $state['dedup_hash'], time()]);
}

/** Return whether this alert's configured maintenance window is active. */
function syslog_alert_maintenance_is_active(array $alert): bool {
	$mode = $alert['maintenance_mode'] ?? 'inherit';

	if ($mode === 'disabled') {
		return false;
	}

	if ($mode === 'custom') {
		return syslog_alert_datetime_window_is_active((string) ($alert['maintenance_datetime_start'] ?? ''), (string) ($alert['maintenance_datetime_end'] ?? ''))
			|| syslog_alert_schedule_is_active(syslog_alert_maintenance_window((string) ($alert['maintenance_days'] ?? ''), (string) ($alert['maintenance_start'] ?? ''), (string) ($alert['maintenance_end'] ?? '')));
	}

	return syslog_alert_datetime_window_is_active((string) read_config_option('syslog_alert_maintenance_datetime_start'), (string) read_config_option('syslog_alert_maintenance_datetime_end'))
		|| syslog_alert_schedule_is_active(syslog_alert_maintenance_window((string) read_config_option('syslog_alert_maintenance_days'), (string) read_config_option('syslog_alert_maintenance_start'), (string) read_config_option('syslog_alert_maintenance_end')));
}

/**
 * Return the column that holds the hostname in the syslog_incoming table.
 *
 * Releases before 4.11 shipped config_local.php.dist with hostField set to
 * 'host_id', which is not a syslog_incoming column; the staging table has
 * always stored the hostname in 'host'. Treat that stale value as 'host'.
 *
 * @return string
 */
function syslog_incoming_host_field(): string {
	global $syslog_incoming_config;

	$field = $syslog_incoming_config['hostField'] ?? 'host';

	return ($field === '' || $field === 'host_id') ? 'host' : (string) $field;
}

/**
 * Limit an alert query by active device-wide handling rules.
 *
 * A pass-through priority of Critical (2), for example, permits priorities
 * Emergency through Critical even if the host is muted or in maintenance.
 * A rule applies by hostname to every alert definition, not merely one rule.
 *
 * @return array{sql:string,params:array<int,int>}
 */
function syslog_device_rule_sql(bool $maintenance_active): array {
	global $syslogdb_default, $syslog_incoming_config;
	$host_field     = syslog_incoming_host_field();
	$priority_field = $syslog_incoming_config['priorityField'] ?? 'priority_id';
	$now            = time();
	// Qualify the outer staging columns explicitly: an unqualified `host`
	// inside these correlated EXISTS resolves to dr.host (the innermost
	// scope wins), which turns the mute filter into a silent tautology.
	$active_mute  = "(dr.mute_mode = 'indefinite' OR (dr.mute_mode = 'until' AND dr.mute_until > ?))";
	$pass_through = "(dr.pass_through_priority >= 0 AND COALESCE(`syslog_incoming`.`$priority_field`, 99) <= dr.pass_through_priority)";
	$mute_filter  = "\n\t\t\t\tAND NOT EXISTS (SELECT 1 FROM `$syslogdb_default`.`syslog_device_rule` AS dr WHERE dr.host = `syslog_incoming`.`$host_field` AND dr.enabled = 'on' AND NOT $pass_through AND $active_mute)";

	if ($maintenance_active) {
		// Normal maintenance still mutes every device.  Only an explicit device
		// exception may admit a record, so the absence of a device rule is not
		// accidentally treated as an exception.
		$maintenance_filter = "\n\t\t\t\tAND EXISTS (SELECT 1 FROM `$syslogdb_default`.`syslog_device_rule` AS dr WHERE dr.host = `syslog_incoming`.`$host_field` AND dr.enabled = 'on' AND (dr.allow_maintenance = 'on' OR $pass_through))";
	} else {
		$maintenance_filter = '';
	}

	return [
		'sql'    => $maintenance_filter . $mute_filter,
		'params' => [$now]
	];
}

/** Convert a configured threshold window to seconds; zero preserves per-cycle counting. */
function syslog_alert_window_seconds(array $alert): int {
	$units = ['minute' => 60, 'hour' => 3600, 'day' => 86400];
	$value = (string) ($alert['threshold_window'] ?? '0');
	$unit  = $alert['threshold_unit'] ?? 'minute';

	if (!ctype_digit($value) || (float) $value > 4294967295 || !isset($units[$unit])) {
		return 0;
	}

	return (int) $value * $units[$unit];
}

/** Hash the rule settings that define a threshold episode. */
function syslog_threshold_rule_hash(array $alert): string {
	$settings = array_intersect_key($alert, array_flip(['type', 'message', 'level', 'num', 'threshold_window', 'threshold_unit', 'threshold_recovery_minutes', 'threshold_recovery_unit', 'recovery_command', 'alarm_destination', 'date']));

	return substr(hash('sha256', json_encode($settings)), 0, 40);
}

/** Recover quiet breaches without scanning or rewriting message history. */
function syslog_threshold_recover(?int $now = null): void {
	global $config;
	$now    = $now ?? time();
	$source = max(1, (int) ($config['poller_id'] ?? 1));
	$ended  = "(s.expires_at <= ? OR a.id IS NULL OR a.enabled <> 'on' OR a.method <> 1 OR s.rule_date <> a.date)";

	if (!syslog_db_execute('START TRANSACTION')) {
		return;
	}
	$queries = [
		["INSERT INTO syslog_threshold_recovery_queue (source_poller_id, breach_key, alert_id, rule_date, context, available_at)
			SELECT s.source_poller_id, s.breach_key, s.alert_id, s.rule_date, JSON_SET(s.recovery_context, '$.cleared_at', s.expires_at), ?
			FROM syslog_threshold_state AS s JOIN syslog_alert AS a ON a.id = s.alert_id
			WHERE s.source_poller_id = ? AND s.expires_at <= ? AND a.enabled = 'on' AND a.method = 1
			AND s.rule_date = a.date AND s.recovery_context IS NOT NULL AND ((a.alarm_destination = 'syslog' AND COALESCE(a.recovery_command, '') <> '') OR (a.alarm_destination = 'alarmmanager' AND '" . (read_config_option('syslog_alarmmanager_enabled') === 'on' ? 'on' : '') . "' = 'on'))
			ON DUPLICATE KEY UPDATE breach_key = VALUES(breach_key)", [$now, $source, $now]],
		["DELETE c FROM syslog_alert_counts AS c JOIN syslog_threshold_state AS s ON s.alert_id = c.alert_id AND s.scope_key = c.scope_key LEFT JOIN syslog_alert AS a ON a.id = s.alert_id WHERE s.source_poller_id = ? AND $ended", [$source, $now]],
		["DELETE m FROM syslog_threshold_state AS s JOIN syslog_threshold_messages AS m ON m.source_poller_id = s.source_poller_id AND m.breach_key = s.breach_key LEFT JOIN syslog_alert AS a ON a.id = s.alert_id WHERE (s.source_poller_id = ? AND $ended) OR s.expires_at <= ?", [$source, $now, $now]],
		["DELETE s FROM syslog_threshold_state AS s LEFT JOIN syslog_alert AS a ON a.id = s.alert_id WHERE (s.source_poller_id = ? AND $ended) OR s.expires_at <= ?", [$source, $now, $now]]
	];

	foreach ($queries as [$sql, $params]) {
		if (!syslog_db_execute_prepared($sql, $params)) {
			syslog_db_execute('ROLLBACK');

			return;
		}
	}

	if (!syslog_db_execute('COMMIT')) {
		syslog_db_execute('ROLLBACK');
	}
}

/** Deliver only origin-owned clears; the connection lock also covers slow commands. */
function syslog_threshold_deliver_recoveries(?int $now = null): void {
	global $config, $syslogdb_default;
	$now    = $now ?? time();
	$source = max(1, (int) ($config['poller_id'] ?? 1));
	$lock   = 'syslog-clear:' . sha1($syslogdb_default . ':' . $source);
	// Commands have no time limit. Delivery runs only from the command line and
	// $source is this host's poller id, so an entry past its 1200 second expiry
	// is retired only once its process has exited: a slow command never lets a
	// second run deliver the same recoveries again.
	$registered = syslog_task_lock('recovery', $source, 0, 1200, true);

	if (!($registered ?? (int) syslog_db_fetch_cell_prepared('SELECT GET_LOCK(?, 0)', [$lock]) === 1)) {
		return;
	}

	try {
		if (!syslog_db_execute_prepared("DELETE q FROM syslog_threshold_recovery_queue AS q LEFT JOIN syslog_alert AS a ON a.id = q.alert_id
			WHERE q.source_poller_id = ? AND (a.id IS NULL OR a.enabled <> 'on' OR a.method <> 1 OR a.date <> q.rule_date OR ((a.alarm_destination = 'alarmmanager' OR COALESCE(a.recovery_command, '') = '') AND (a.alarm_destination <> 'alarmmanager' OR '" . (read_config_option('syslog_alarmmanager_enabled') === 'on' ? 'on' : '') . "' <> 'on')))", [$source])) {
			return;
		}
		$pending = syslog_db_fetch_assoc_prepared('SELECT breach_key, context, attempts FROM syslog_threshold_recovery_queue WHERE source_poller_id = ? AND available_at <= ? ORDER BY available_at, breach_key LIMIT 25', [$source, $now]);

		foreach ($pending ?: [] as $row) {
			$context = json_decode($row['context'], true);

			if (is_array($context['alert'] ?? null) && is_array($context['results'] ?? null)
				&& is_array($context['hostlist'] ?? null) && is_string($context['hostname'] ?? null)
				&& isset($context['alert']['id'], $context['alert']['name'], $context['alert']['message'], $context['alert']['severity'], $context['alert']['command'],
					$context['alert']['_threshold_state']['breach_key'], $context['alert']['_threshold_state']['source_poller_id'],
					$context['results']['message'], $context['results']['priority_id'], $context['results']['facility_id'])) {
				$forwarded = true;
				if (syslog_alarmmanager_selected($context['alert']) && !empty($context['alarmmanager_accepted']) && isset($context['alarmmanager_matches'], $context['cleared_at']) && read_config_option('syslog_alarmmanager_enabled') === 'on') {
					$forwarded = syslog_alarmmanager_forward($context['alert'], $context['alarmmanager_matches'], 0, true, (int) $context['cleared_at']);
				}
				alert_setup_environment($context['alert'], $context['results'], $context['hostlist'], $context['hostname']);
				$command_done = trim($context['alert']['command']) === '' || syslog_execute_alert_command($context['alert'], $context['results'], $context['hostname'], 'clear');
				if ($command_done && $forwarded) {
					syslog_db_execute_prepared('DELETE FROM syslog_threshold_recovery_queue WHERE source_poller_id = ? AND breach_key = ?', [$source, $row['breach_key']]);

					continue;
				}
			} else {
				cacti_log('SYSLOG ERROR: Invalid threshold recovery context for breach ' . $row['breach_key'], false, 'SYSLOG');
			}
			$delay = min(3600, 60 * (2 ** min(6, (int) $row['attempts'])));
			syslog_db_execute_prepared('UPDATE syslog_threshold_recovery_queue SET attempts = attempts + 1, available_at = ? WHERE source_poller_id = ? AND breach_key = ?', [$now + $delay, $source, $row['breach_key']]);
		}
	} finally {
		if ($registered === null) {
			syslog_db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', [$lock]);
		} else {
			syslog_task_unlock('recovery', $source);
		}
	}
}

/** Count a batch, open one breach, and extend its timer on every subsequent match. */
function syslog_threshold_evaluate(array &$alert, int $batch_count, string $hostname = '', ?int $now = null): int {
	global $config;
	unset($alert['_threshold_state']);

	if ((int) $alert['method'] !== 1 || $batch_count <= 0) {
		return $batch_count;
	}
	$now    = $now ?? time();
	$source = max(1, (int) ($config['poller_id'] ?? 1));
	$scope  = (int) $alert['level'] === 1 ? $hostname : '';
	$hash   = syslog_threshold_rule_hash($alert);
	$state  = syslog_db_fetch_row_prepared('SELECT * FROM syslog_threshold_state WHERE source_poller_id = ? AND alert_id = ? AND scope_key = ?', [$source, $alert['id'], $scope]);

	if ($state === false) {
		return 0;
	}

	// Preserve an undelivered clear if transactional recovery failed this cycle.
	if ($state && (int) $state['expires_at'] <= $now && $state['rule_hash'] === $hash && !empty($state['recovery_context'])) {
		return 0;
	}

	if ($state && ((int) $state['expires_at'] <= $now || $state['rule_hash'] !== $hash)) {
		if (!syslog_db_execute_prepared('DELETE FROM syslog_alert_counts WHERE alert_id = ? AND scope_key = ?', [$alert['id'], $scope])) {
			return 0;
		}

		if (!syslog_db_execute_prepared('DELETE FROM syslog_threshold_messages WHERE source_poller_id = ? AND breach_key = ?', [$source, $state['breach_key']])) {
			return 0;
		}

		if (!syslog_db_execute_prepared('DELETE FROM syslog_threshold_state WHERE source_poller_id = ? AND alert_id = ? AND scope_key = ?', [$source, $alert['id'], $scope])) {
			return 0;
		}
		$state = [];
	}
	$count = syslog_alert_window_count($alert, $batch_count, $hostname, $now);

	if ($count <= 0 || (!$state && $count < (int) $alert['num'])) {
		return $count;
	}
	$new     = !$state;
	$key     = $state['breach_key'] ?? bin2hex(random_bytes(16));
	$expires = $now + max(60, syslog_alert_window_seconds([
		'threshold_window' => $alert['threshold_recovery_minutes'] ?? 5,
		'threshold_unit'   => $alert['threshold_recovery_unit'] ?? 'minute'
	]));

	if (!syslog_db_execute_prepared('INSERT INTO syslog_threshold_state (source_poller_id, alert_id, scope_key, rule_hash, rule_date, breach_key, breached_at, last_match, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE rule_hash = VALUES(rule_hash), rule_date = VALUES(rule_date), breach_key = VALUES(breach_key), breached_at = VALUES(breached_at), last_match = VALUES(last_match), expires_at = VALUES(expires_at)', [$source, $alert['id'], $scope, $hash, (int) ($alert['date'] ?? 0), $key, $new ? $now : ($state['breached_at'] ?? null), $now, $expires])) {
		return 0;
	}
	$alert['_threshold_state'] = ['source_poller_id' => $source, 'breach_key' => $key, 'new_breach' => $new];

	return $count;
}

/**
 * The stored messages and their program names, for the Syslog tab and SyslogMessage.
 *
 * @param bool $removed Read the removed messages instead of the kept ones
 * @param bool $hosts   Join the sender names as well, leaving out messages without one
 *
 * @return string FROM and JOIN clauses, with the messages aliased as syslog
 */
function syslog_message_source(bool $removed, bool $hosts = false): string {
	global $syslogdb_default;

	$table = $removed ? 'syslog_removed' : 'syslog';
	$from  = "FROM `$syslogdb_default`.`$table` AS syslog
		LEFT JOIN `$syslogdb_default`.`syslog_programs` AS syslog_programs
		ON syslog.program_id = syslog_programs.program_id";

	if ($hosts) {
		$from .= " INNER JOIN `$syslogdb_default`.`syslog_hosts` AS h ON h.host_id = syslog.host_id";
	}

	return $from;
}

/** Indexed active-state lookup; NULL identities from older history display No. */
function syslog_message_breach_sql(): string {
	global $syslogdb_default;

	return "EXISTS (SELECT 1 FROM `$syslogdb_default`.`syslog_threshold_messages` AS tm JOIN `$syslogdb_default`.`syslog_threshold_state` AS ts ON ts.source_poller_id = tm.source_poller_id AND ts.breach_key = tm.breach_key WHERE tm.source_poller_id = syslog.replication_source_poller_id AND tm.source_event_id = syslog.replication_source_event_id AND ts.expires_at > UNIX_TIMESTAMP())";
}

/** Fetch active state for an entire replication batch, avoiding per-message queries. */
function syslog_threshold_replication_states(array $events) {
	$where  = [];
	$params = [];

	foreach ($events as $event) {
		if (!empty($event['threshold_breached'])) {
			$where[]  = '(m.source_poller_id = ? AND m.source_event_id = ?)';
			$params[] = $event['source_poller_id'];
			$params[] = $event['source_event_id'];
		}
	}

	if (!$where) {
		return [];
	}
	$rows = syslog_db_fetch_assoc_prepared('SELECT m.source_event_id, s.source_poller_id, s.alert_id, s.scope_key, s.rule_hash, s.rule_date, s.breach_key, s.breached_at, s.last_match, s.expires_at FROM syslog_threshold_messages AS m JOIN syslog_threshold_state AS s ON s.source_poller_id = m.source_poller_id AND s.breach_key = m.breach_key WHERE s.expires_at > UNIX_TIMESTAMP() AND (' . implode(' OR ', $where) . ')', $params);

	if ($rows === false) {
		return false;
	}
	$result = [];

	foreach ($rows as $row) {
		$result[$row['source_poller_id'] . ':' . $row['source_event_id']][] = $row;
	}

	return $result;
}

/** Import an origin collector's active episode and its event association. */
function syslog_threshold_accept_central(array $event, $central, string $database): bool {
	foreach ($event['threshold_states'] ?? [] as $state) {
		if (!db_execute_prepared("DELETE m FROM `$database`.`syslog_threshold_state` AS s JOIN `$database`.`syslog_threshold_messages` AS m ON m.source_poller_id = s.source_poller_id AND m.breach_key = s.breach_key WHERE s.source_poller_id = ? AND s.alert_id = ? AND s.scope_key = ? AND s.breach_key <> ? AND s.last_match <= ?", [$event['source_poller_id'], $state['alert_id'], $state['scope_key'], $state['breach_key'], $state['last_match']], true, $central)) {
			return false;
		}

		if (!db_execute_prepared("INSERT INTO `$database`.`syslog_threshold_state` (source_poller_id, alert_id, scope_key, rule_hash, rule_date, breach_key, breached_at, last_match, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE rule_hash = IF(VALUES(last_match) >= last_match, VALUES(rule_hash), rule_hash), rule_date = IF(VALUES(last_match) >= last_match, VALUES(rule_date), rule_date), breached_at = IF(VALUES(last_match) >= last_match, VALUES(breached_at), breached_at), breach_key = IF(VALUES(last_match) >= last_match, VALUES(breach_key), breach_key), expires_at = IF(VALUES(last_match) >= last_match, VALUES(expires_at), expires_at), last_match = GREATEST(last_match, VALUES(last_match))", [$event['source_poller_id'], $state['alert_id'], $state['scope_key'], $state['rule_hash'], $state['rule_date'], $state['breach_key'], $state['breached_at'] ?? null, $state['last_match'], $state['expires_at']], true, $central)
			|| !db_execute_prepared("INSERT IGNORE INTO `$database`.`syslog_threshold_messages` (source_poller_id, source_event_id, breach_key) SELECT source_poller_id, ?, breach_key FROM `$database`.`syslog_threshold_state` WHERE source_poller_id = ? AND breach_key = ?", [$event['source_event_id'], $event['source_poller_id'], $state['breach_key']], true, $central)) {
			return false;
		}
	}

	return true;
}

/** Persist one batch count and return the rolling total for this reporting scope. */
function syslog_alert_window_count(array $alert, int $count, string $hostname = '', ?int $now = null): int {
	$seconds = syslog_alert_window_seconds($alert);

	if ((int) $alert['method'] !== 1 || $seconds === 0 || $count <= 0) {
		return $count;
	}

	$now = $now ?? time();
	// A changed match definition or window must not inherit counts from the old rule.
	$hash  = syslog_threshold_rule_hash($alert);
	$scope = (int) $alert['level'] === 1 ? $hostname : '';

	if (!syslog_db_execute_prepared('DELETE FROM syslog_alert_counts WHERE alert_id = ? AND (observed_at <= ? OR rule_hash <> ?)', [$alert['id'], $now - $seconds, $hash])) {
		return 0;
	}

	if (!syslog_db_execute_prepared('INSERT INTO syslog_alert_counts (alert_id, rule_hash, scope_key, observed_at, matches) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE matches = matches + VALUES(matches)', [$alert['id'], $hash, $scope, $now, $count])) {
		return 0;
	}

	return (int) syslog_db_fetch_cell_prepared('SELECT SUM(matches) FROM syslog_alert_counts WHERE alert_id = ? AND rule_hash = ? AND scope_key = ? AND observed_at > ? AND observed_at <= ?', [$alert['id'], $hash, $scope, $now - $seconds, $now]);
}

function syslog_process_alerts($max_seq) {
	global $syslogdb_default;

	$syslog_alarms = 0;
	$syslog_alerts = 0;
	$fired         = [];

	syslog_threshold_recover();
	syslog_threshold_deliver_recoveries();

	// Retire counts for deleted, disabled, and per-cycle rules even on quiet collectors.
	syslog_db_execute("DELETE c FROM syslog_alert_counts AS c LEFT JOIN syslog_alert AS a ON a.id = c.alert_id
		WHERE a.id IS NULL OR a.enabled <> 'on' OR a.method <> 1 OR a.threshold_window = 0
		OR c.observed_at <= UNIX_TIMESTAMP() - a.threshold_window * CASE a.threshold_unit WHEN 'day' THEN 86400 WHEN 'hour' THEN 3600 ELSE 60 END");

	// send out the alerts
	$alerts = syslog_db_fetch_assoc("SELECT *
		FROM `$syslogdb_default`.`syslog_alert`
		WHERE enabled = 'on'");

	if (cacti_sizeof($alerts)) {
		$syslog_alerts = cacti_sizeof($alerts);
	}

	syslog_debug('-------------------------------------------------------------------------------------');
	syslog_debug('Processing Alerts...');
	syslog_debug('-------------------------------------------------------------------------------------');

	syslog_debug(sprintf('Found   %5s - Alert Rule(s) to process', $syslog_alerts));
	syslog_status_set('last_alert_rules_processed', $syslog_alerts);
	syslog_status_increment('total_alert_rules_processed', $syslog_alerts);

	if (cacti_sizeof($alerts)) {
		// Phase 1 - compile every rule once and evaluate all rule conditions
		// together in a single scan of the staging table.  One scan per rule
		// does not scale with the number of enabled alert rules.
		$compiled   = [];
		$sums       = [];
		$counts     = [];
		$all_params = [];

		foreach ($alerts as $alert) {
			$sql_data = syslog_get_alert_sql($alert, $max_seq, true, true);

			if (!cacti_sizeof($sql_data) || $sql_data['sql'] == '') {
				syslog_debug(sprintf('Error       - Unable to determine SQL for Alert \'%s\'', $alert['name']));

				$compiled[] = null;

				continue;
			}

			$maintenance_active = syslog_alert_maintenance_is_active($alert);
			$device_rule        = syslog_device_rule_sql($maintenance_active);
			$index              = cacti_sizeof($compiled);

			$compiled[$index] = [
				'alert'         => $alert,
				'cond'          => $sql_data['sql'],
				'cond_params'   => $sql_data['params'],
				'device_sql'    => $device_rule['sql'],
				'device_params' => $device_rule['params']
			];

			$sums[]     = 'SUM(CASE WHEN (' . $sql_data['sql'] . $device_rule['sql'] . ") THEN 1 ELSE 0 END) AS m$index";
			$all_params = array_merge($all_params, $sql_data['params'], $device_rule['params']);
		}

		if (cacti_sizeof($sums)) {
			$count_sql =
				"SELECT\n\t\t\t\t" . implode(",\n\t\t\t\t", $sums) . "\n" .
				"\t\t\t\tFROM `$syslogdb_default`.`syslog_incoming`\n" .
				"\t\t\t\tWHERE `status` = 1\n\t\t\t\tAND `seq` <= ?";

			$all_params[] = $max_seq;

			$rows = syslog_db_fetch_assoc_prepared($count_sql, $all_params);
			$row  = isset($rows[0]) ? $rows[0] : [];

			if ($rows === false) {
				// One rule that does not compile must not silence the others.
				foreach ($compiled as $index => $rule) {
					if ($rule === null) {
						continue;
					}

					$single = syslog_db_fetch_cell_prepared("SELECT COUNT(*)
						FROM `$syslogdb_default`.`syslog_incoming`
						WHERE ({$rule['cond']}{$rule['device_sql']})
						AND `status` = 1
						AND `seq` <= ?",
						array_merge($rule['cond_params'], $rule['device_params'], [$max_seq]));

					if ($single !== false) {
						$row["m$index"] = $single;
					}
				}
			}

			foreach ($compiled as $index => $rule) {
				if ($rule === null) {
					continue;
				}

				$counts[$index] = isset($row["m$index"]) ? (int)$row["m$index"] : 0;
			}
		}

		// Phase 2 - only rules whose consolidated count can trigger fetch
		// their matching records; the rest skip their staging scan entirely.
		foreach ($compiled as $index => $rule) {
			if ($rule === null) {
				continue;
			}

			$alert    = $rule['alert'];
			$count    = isset($counts[$index]) ? $counts[$index] : 0;
			$sql      = '';
			$params   = [];

			// we roll up statistics depending on the level
			if ($alert['level'] == 1) {
				$groupBy = ' GROUP BY host';
			} else {
				$groupBy = '';
			}

			// Windowed thresholds accumulate across polls, so a batch below
			// the per-cycle threshold still contributes to the window and
			// may complete a breach in progress; only legacy per-cycle
			// rules may skip their evaluation entirely.
			if ($alert['level'] != 1 && $alert['method'] == '1'
				&& (int) ($alert['threshold_window'] ?? 0) == 0
				&& $count < $alert['num']) {
				syslog_debug(sprintf('Skipping     - Alert \'%s\' below threshold (%d of %d)', $alert['name'], $count, $alert['num']));

				continue;
			}

			if ($alert['level'] == 1 && $count == 0) {
				syslog_debug(sprintf('Skipping     - Alert \'%s\' has no matching records', $alert['name']));

				continue;
			}

			$sql_data = syslog_get_alert_sql($alert, $max_seq);

			if (!cacti_sizeof($sql_data) || $sql_data['sql'] == '') {
				continue;
			}

			$sql    = $sql_data['sql'];
			$params = $sql_data['params'];
			$sql .= $rule['device_sql'];
			$params = array_merge($params, $rule['device_params']);

			if ($sql != '') {
				if ($alert['level'] == '1') {
					$th_sql  = preg_replace('/^SELECT \*/', 'SELECT host, COUNT(*) AS count', $sql, 1);
					$results = syslog_db_fetch_assoc_prepared($th_sql . $groupBy, $params);

					if (cacti_sizeof($results)) {
						foreach ($results as $result) {
							$aparams   = $params;
							$aparams[] = $result['host'];

							$asql = $sql . ' AND host = ?';

							$result['count'] = syslog_threshold_evaluate($alert, (int) $result['count'], $result['host']);
							$triggered       = syslog_process_alert($alert, $asql, $aparams, $result['count'], $result['host']);
							$syslog_alarms += $triggered;

							if ($triggered > 0) {
								$fired[$alert['name']] = ($fired[$alert['name']] ?? 0) + $triggered;
							}
						}
					}
				} elseif ($alert['method'] == '1') {
					// the consolidated Phase 1 count is the same number the
					// per-rule COUNT(*) scan would return; keep it instead
					// of scanning the staging table a second time
					$count = isset($counts[$index]) ? (int) $counts[$index] : (int) syslog_db_fetch_cell_prepared(preg_replace('/^SELECT \*/', 'SELECT COUNT(*)', $sql, 1) . $groupBy, $params);
					// Windowed thresholds need every cycle's count recorded,
					// and their state machine decides what may fire, so
					// evaluation must run even below the per-cycle threshold.
					$count     = syslog_threshold_evaluate($alert, $count);
					$triggered = $count > 0 ? syslog_process_alert($alert, $sql, $params, $count) : 0;
					$syslog_alarms += $triggered;

					if ($triggered > 0) {
						$fired[$alert['name']] = ($fired[$alert['name']] ?? 0) + $triggered;
					}
				} else {
					// method 0 fires on any match; skip the matching-record
					// fetch when the consolidated count already proved zero
					$at        = $count > 0 ? null : [];
					$triggered = syslog_process_alert($alert, $sql, $params, 0, '', $at);
					$syslog_alarms += $triggered;

					if ($triggered > 0) {
						$fired[$alert['name']] = ($fired[$alert['name']] ?? 0) + $triggered;
					}
				}
			}
		}
	}

	$activity = [];

	foreach ($fired as $name => $count) {
		$activity[] = ['name' => $name, 'count' => $count];
	}

	syslog_status_set('last_alert_rules_fired', syslog_status_rule_activity_json($activity));

	return ['syslog_alerts' => $syslog_alerts, 'syslog_alarms' => $syslog_alarms];
}

/** Mark this batch's matching messages when a threshold is reached. */
function syslog_mark_threshold_messages(array $alert, int $count, array $matches): bool {
	if ((int) $alert['method'] !== 1 || $count <= 0 || ($count < (int) $alert['num'] && empty($alert['_threshold_state']))) {
		return true;
	}

	if ($matches && !empty($alert['_threshold_state']) && (syslog_alarmmanager_selected($alert) ? read_config_option('syslog_alarmmanager_enabled') === 'on' : trim($alert['recovery_command'] ?? '') !== '')) {
		$state = $alert['_threshold_state'];
		$context = json_encode([
			'alert' => ['id' => $alert['id'], 'name' => $alert['name'], 'severity' => $alert['severity'], 'message' => $alert['message'], 'alarm_destination' => $alert['alarm_destination'] ?? 'syslog', 'method' => $alert['method'], 'num' => $alert['num'], 'command' => $alert['recovery_command'] ?? '', '_threshold_state' => $state],
			'results' => ['priority_id' => $matches[0]['priority_id'], 'facility_id' => $matches[0]['facility_id'], 'message' => $matches[0]['message']],
			'alarmmanager_matches' => [$matches[0]],
			'hostname' => (int) $alert['level'] === 1 ? $matches[0]['host'] : '',
			'hostlist' => array_values(array_unique(array_column($matches, 'host')))
		], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

		if (!syslog_db_execute_prepared('UPDATE syslog_threshold_state SET recovery_context = ? WHERE source_poller_id = ? AND breach_key = ? AND recovery_context IS NULL', [$context, $state['source_poller_id'], $state['breach_key']])) {
			return false;
		}
	}

	foreach (array_chunk(array_column($matches, 'seq'), 1000) as $sequences) {
		if (!empty($alert['_threshold_state'])) {
			$state  = $alert['_threshold_state'];
			$values = implode(',', array_fill(0, count($sequences), '(?, ?, ?)'));
			$params = [];

			foreach ($sequences as $sequence) {
				array_push($params, $state['source_poller_id'], $sequence, $state['breach_key']);
			}

			if (!syslog_db_execute_prepared('INSERT IGNORE INTO syslog_threshold_messages (source_poller_id, source_event_id, breach_key) VALUES ' . $values, $params)) {
				return false;
			}
		}

		$placeholders = implode(',', array_fill(0, count($sequences), '?'));

		if (!syslog_db_execute_prepared("UPDATE syslog_incoming SET threshold_breached = 1 WHERE status = 1 AND seq IN ($placeholders)", $sequences)) {
			cacti_log('SYSLOG ERROR: Unable to mark threshold-breaching messages for alert ' . (int) $alert['id'], false, 'SYSLOG');

			return false;
		}
	}

	return true;
}

/**
 * syslog_process_alert - Process the Alert and generate notifications, execute commands, etc.
 *
 * @param array      $alert    The alert to process
 * @param string     $sql      The SQL to search for the Alert
 * @param array      $params   The SQL parameters to be prepared into the SQL
 * @param int        $count    In the case of a threshold alert, the number of occurrents
 *                             of hosts with occurrences that were encountered through
 *                             pre-processing the message
 * @param string     $hostname The hostname that this alert rule is for
 * @param array|null $at       Pre-fetched matching records; an empty array means
 *                             zero matches are known and the fetch is skipped, and
 *                             null fetches the records from $sql/$params
 *
 * @return int 1 if the alert triggered, else 0
 */
function syslog_process_alert($alert, $sql, $params, $count, $hostname = '', $at = null) {
	global $config, $severities, $syslog_levels;

	if (!empty($alert['_threshold_state']) && !$alert['_threshold_state']['new_breach'] && (int) $alert['repeat_alert'] <= 0) {
		$matches = syslog_db_fetch_assoc_prepared($sql, $params);
		syslog_mark_threshold_messages($alert, (int) $count, $matches ?: []);

		return 0;
	}

	include_once($config['base_path'] . '/lib/reports.php');

	$messese  = '';
	$smsalert = '';

	$alert_count   = 0;
	$syslog_alarms = 0;
	$hostlist      = [];
	$max_alerts    = (int) read_config_option('syslog_maxrecords');
	$rows_shown    = 0;
	$report_tag    = false;
	$theme         = false;
	$format_ok     = false;

	syslog_debug('-------------------------------------------------------------------------------------');
	syslog_debug(sprintf('Processing    - %s', $alert['name']));

	if (read_config_option('syslog_html') == 'on') {
		$html      = true;
		$format_ok = reports_load_format_file(read_config_option('syslog_format_file'), $output, $report_tag, $theme);

		syslog_debug('Format/CSS ' . ($format_ok ? 'Ok' : 'Not Ok') . ' - Report Tag ' . ($report_tag ? 'included' : 'missing'));
	} else {
		$html = false;
	}

	/**
	 * format the from Email address
	 */
	$from_email = read_config_option('settings_from_email');

	if ($from_email == '') {
		$from_email = 'Cacti@cacti.net';
	}

	$from_name  = read_config_option('settings_from_name');

	if ($from_name == '') {
		$from_name = 'Cacti Reporting';
	}

	$from = [$from_email, $from_name];

	/**
	 * format the destination Email addresses
	 */
	$alert['email'] = trim($alert['email'], ', ');

	if ($alert['notify'] > 0) {
		$additional = (string) (syslog_notification_list((int) $alert['notify'])['emails'] ?? '');

		if ($additional != '') {
			$alert['email'] .= ', ' . trim($additional, ' ,');
		}
	}

	/**
	 * process the alert now.
	 */
	if (($alert['method'] == '1' && ($count >= $alert['num'] || !empty($alert['_threshold_state']))) || $alert['method'] == '0') {
		if ($at === null) {
			$at = syslog_db_fetch_assoc_prepared($sql, $params);
		}
		// an empty $at means the caller already knows there are no matches

		if (!syslog_mark_threshold_messages($alert, (int) $count, $at ?: [])) {
			return 0;
		}

		/**
		 * get a date for the repeat alert
		 */
		if ($alert['repeat_alert']) {
			$date = syslog_db_time(time() - (int) ($alert['repeat_alert'] * read_config_option('poller_interval')));
		} else {
			$date = '';
		}

		/**
		 * The finalized email or test message.
		 */
		$message  = '';

		/**
		 * A list of all messages from the alert
		 */
		$results = [];

		syslog_debug(sprintf('Found   %5s - Matching Records.', cacti_sizeof($at)));

		if (cacti_sizeof($at)) {
			if ($html) {
				if (!$format_ok) {
					$message .= "<style type='text/css'>";
					$message .= file_get_contents($config['base_path'] . '/plugins/syslog/css/syslog.css');
					$message .= '</style>';
				}

				if ($alert['method'] == '1') {
					if ($alert['body'] == '') {
						if ($hostname != '') {
							$message .= '<h1>' . __esc('Cacti Syslog Threshold Alert \'%s\' for Host \'%s\'', $alert['name'], $hostname, 'syslog') . '</h1>';
						} else {
							$message .= '<h1>' . __esc('Cacti Syslog Threshold Alert \'%s\'', $alert['name'], 'syslog') . '</h1>';
						}
					} else {
						$message .= '<table class="cactiTable"><tr><td>' . nl2br(html_escape($alert['body'])) . '</td></tr></table>';
					}

					$message .= '<table class="cactiTable">';
					$message .= '<tr class="header_row tableHeader">
						<th>' . __('Alert Name', 'syslog') . '</th>
						<th>' . __('Severity', 'syslog') . '</th>
						<th>' . __('Threshold', 'syslog') . '</th>
						<th>' . __('Count', 'syslog') . '</th>
						<th>' . __('Match String', 'syslog') . '</th>
					</tr>';

					$message .= '<tr><td>' . html_escape($alert['name']) . '</td>';
					$message .= '<td>' . $severities[$alert['severity']] . '</td>';
					$message .= '<td>' . $alert['num'] . '</td>';
					$message .= '<td>' . (int) $count . '</td>';
					$message .= '<td>' . html_escape(($alert['type'] ?? '') === 'filter' ? syslog_filter_rule_summary($alert['message']) : $alert['message']) . '</td></tr></table><br>';
				} else {
					if ($alert['body'] == '') {
						if ($hostname != '') {
							$message .= '<h1>' . __esc('Cacti Syslog Alert \'%s\' for Host \'%s\'', $alert['name'], $hostname, 'syslog') . '</h1>';
						} else {
							$message .= '<h1>' . __esc('Cacti Syslog Alert \'%s\'', $alert['name'], 'syslog') . '</h1>';
						}
					} else {
						$message .= '<table class="cactiTable"><tr><td>' . nl2br(html_escape($alert['body'])) . '</td></tr></table>';
					}
				}

				$message .= '<table class="cactiTable">';
				$message .= '<tr class="header_row tableHeader">
					<th>' . __('Hostname', 'syslog') . '</th>
					<th>' . __('Date', 'syslog') . '</th>
					<th>' . __('Severity', 'syslog') . '</th>
					<th>' . __('Level', 'syslog') . '</th>
					<th>' . __('Message', 'syslog') . '</th>
				</tr>';
			} else {
				if ($alert['method'] == '1') {
					if ($alert['body'] == '') {
						$message .= '---------------------------------------------------------------------' . PHP_EOL . PHP_EOL;

						if ($hostname != '') {
							$message .= __('WARNING: A Syslog Threshold Alert has Been Triggered for Host \'%s\'', $hostname, 'syslog') . PHP_EOL . PHP_EOL;
						} else {
							$message .= __('WARNING: A Syslog Threshold Alert has Been Triggered', 'syslog') . PHP_EOL . PHP_EOL;
						}
					} else {
						$message .= '---------------------------------------------------------------------' . PHP_EOL . PHP_EOL;
						$message .= syslog_strip_markup($alert['body']) . PHP_EOL;
					}

					$message .= __('Name:', 'syslog') . ' ' . html_escape($alert['name']) . PHP_EOL;
					$message .= __('Severity:', 'syslog') . ' ' . $severities[$alert['severity']] . PHP_EOL;
					$message .= __('Threshold:', 'syslog') . ' ' . $alert['num'] . PHP_EOL;
					$message .= __('Count:', 'syslog') . ' ' . (int) $count . PHP_EOL;
					// Plain text: escape only '<' in a Filter Builder rule, so its quotes and & stay readable.
					$message .= __('Message String:', 'syslog') . ' ' . (($alert['type'] ?? '') === 'filter' ? str_replace('<', '&lt;', syslog_filter_rule_summary($alert['message'])) : html_escape($alert['message'])) . PHP_EOL;
				} else {
					if ($alert['body'] == '') {
						if ($hostname != '') {
							$message .= __esc('Cacti Syslog Alert \'%s\' for Host \'%s\'', $alert['name'], $hostname, 'syslog');
						} else {
							$message .= __esc('Cacti Syslog Alert \'%s\'', $alert['name'], 'syslog');
						}
					} else {
						$message .= '---------------------------------------------------------------------' . PHP_EOL . PHP_EOL;
						$message .= syslog_strip_markup($alert['body']);
					}
				}
			}

			$plogged = false;
			$flogged = false;

			foreach ($at as $a) {
				$hostlist[]         = $a['host'];
				$results['message'] = (isset($results['message']) ? $results['message'] . ', ' : '') . $a['message'];

				if (isset($results['priority_id']) && $results['priority_id'] != $a['priority_id'] && !$plogged) {
					cacti_log(sprintf('Alert \'%s\' has more than one priority id, last one experienced will be leveraged', $alert['name']), false, 'SYSLOG');
					$plogged = true;
				}

				if (isset($results['facility_id']) && $results['facility_id'] != $a['facility_id'] && !$flogged) {
					cacti_log(sprintf('Alert \'%s\' has more than one facility id, last one experienced will be leveraged', $alert['name']), false, 'SYSLOG');
					$flogged = true;
				}

				$results['priority_id'] = $a['priority_id'];
				$results['facility_id'] = $a['facility_id'];

				if ($max_alerts < 1 || $rows_shown < $max_alerts) {
					$rows_shown++;

					if ($html) {
						$message .= '<tr>
							<td>' . html_escape($a['host']) . '</td>
							<td>' . $a['logtime'] . '</td>
							<td>' . $severities[$alert['severity']] . '</td>
							<td>' . $syslog_levels[$a['priority_id']] . '</td>
							<td>' . html_escape($a['message']) . '</td>
						</tr>';
					} else {
						$message .= '---------------------------------------------------------------------' . PHP_EOL . PHP_EOL;
						$message .= __('Hostname:', 'syslog') . ' ' . $a['host'] . PHP_EOL;
						$message .= __('Date:', 'syslog') . ' ' . $a['logtime'] . PHP_EOL;
						$message .= __('Severity:', 'syslog') . ' ' . $severities[$alert['severity']] . PHP_EOL . PHP_EOL;
						$message .= __('Level:', 'syslog') . ' ' . $syslog_levels[$a['priority_id']] . PHP_EOL . PHP_EOL;
						$message .= __('Message:', 'syslog') . ' ' . PHP_EOL . $a['message'] . PHP_EOL;
					}
				}
			}

			$hostlist = array_unique($hostlist);

			$syslog_alarms++;
			$alert_count++;

			$send  = true;
			$found = false;

			/**
			 * If this is a repeat alert type threshold, then check to
			 * see if it's time to re-alert.
			 */
			if ($alert['repeat_alert'] > 0) {
				if ($hostname != '') {
					// Alarms copied from Remote Data Collectors do not hold back this collector's own.
					$found = syslog_db_fetch_cell_prepared('SELECT COUNT(*)
						FROM syslog_logs
						WHERE alert_id = ?
						AND logtime > ?
						AND host = ?
						AND replication_source_event_id IS NULL',
						[$alert['id'], $date, $hostname]);
				} else {
					// System alarms store a matching host or 'N/A'. Any local alarm for the rule counts.
					$found = syslog_db_fetch_cell_prepared('SELECT COUNT(*)
						FROM syslog_logs
						WHERE alert_id = ?
						AND logtime > ?
						AND replication_source_event_id IS NULL',
						[$alert['id'], $date]);
				}
			}

			if ($found) {
				$send = false;
			}

			$suppression_state = syslog_alert_suppression_check($alert, $hostname, $at);

			if ($send && !$suppression_state['allowed']) {
				$send = false;
				syslog_debug("Alert Rule '" . $alert['name'] . "' notification suppressed by cooldown or duplicate detection");
			}

			if ($html) {
				$message .= '</table>';
			} else {
				$message .= '---------------------------------------------------------------------' . PHP_EOL . PHP_EOL;
			}

			if ($html) {
				if ($format_ok) {
					if ($report_tag) {
						$message = str_replace('<REPORT>', $message, $output);
					} else {
						$message = $output . $message . '</body></html>';
					}
				} else {
					$message = '<html><body>' . $message . '</body></html>';
				}

				// The Alert Log viewer identifies HTML alerts by this closing envelope.
				if (!syslog_alert_is_html($message)) {
					$message .= '</html>';
				}
			}

			/**
			 * This is a Traditional syslog alert where all matching messages
			 * will be reported in the notification.
			 */
			if ($alert['method'] == '0') {
				/**
				 * Without matching records the alert body and the matched
				 * message record would be undefined, so do not alert.
				 */
				if ($send && isset($a)) {
					$sequence = syslog_log_alert($alert['id'], $alert['name'], $alert['severity'], $a, 1, $message, $hostlist);

					$smsalert = __('Sev:', 'syslog') . $severities[$alert['severity']] . __(', Host:', 'syslog') . syslog_alarm_host_names($hostlist ?: [$a['host']]) . __(', URL:', 'syslog') . read_config_option('base_url', true) . '/plugins/syslog/syslog.php?tab=current&id=' . $sequence;

					/**
					 * Send the Email notification
					 */
					if (!syslog_alarmmanager_forward($alert, $at, (int) $count) && ($alert['email'] != '' || $smsalert != '')) {
						syslog_sendemail(trim($alert['email']), $from, __esc('Event Alert - %s', $alert['name'], 'syslog'), $message, $smsalert, !$html);
					}

					alert_setup_environment($alert, $results, $hostlist, $hostname);

					/**
					 * Open a ticket if this options have been selected.
					 */
					syslog_execute_ticket_command($alert, $hostlist, 'ERROR: Ticket Command Failed.  Alert:%s, Exit:%s, Output:%s');

					if (trim($alert['command']) != '') {
						syslog_execute_alert_command($alert, $results, $hostname);
					}
				}
			} elseif ($alert['method'] == 1) {
				if ($send) {
					$sequence = syslog_log_alert($alert['id'], $alert['name'], $alert['severity'], $at[0], (int) $count, $message, $hostlist);
					$smsalert = __('Sev:', 'syslog') . $severities[$alert['severity']] . __(', Count:', 'syslog') . (int) $count . __(', URL:', 'syslog') . read_config_option('base_url', true) . '/plugins/syslog/syslog.php?tab=current&id=' . $sequence;

					if (!syslog_alarmmanager_forward($alert, $at, (int) $count) && $alert['email'] != '') {
						syslog_sendemail(trim($alert['email']), $from, __esc('Event Alert - %s', $alert['name'], 'syslog'), $message, $smsalert, !$html);
					}

					alert_setup_environment($alert, $results, $hostlist, $hostname);

					syslog_execute_ticket_command($alert, $hostlist, 'ERROR: Command Failed.  Alert:%s, Exit:%s, Output:%s');

					if (trim($alert['command']) != '') {
						syslog_execute_alert_command($alert, $results, $hostname);
					}
				}
			}

			if ($send) {
				syslog_alert_suppression_record($alert, $suppression_state);
			}

			syslog_debug("Alert Rule '" . $alert['name'] . "' has been triggered");
		}
	}

	return $alert_count;
}

/**
 * syslog_approx_sql - Fill the placeholders of a prepared statement with its
 * params, for display when the statement fails.
 *
 * A '?' inside a quoted string literal is not a placeholder, and placeholders
 * left over once the params run out stay as they are.  Neither throws, unlike
 * vsprintf(), which an SQL Expression rule containing a literal '?' made fail
 * with a ValueError.
 *
 * @param string           $sql    The prepared statement
 * @param array<int,mixed> $params The params bound to its placeholders
 *
 * @return string The statement with the params filled in
 */
function syslog_approx_sql(string $sql, array $params): string {
	$params = array_values($params);
	$index  = 0;

	return (string) preg_replace_callback('/\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|\?/s', function ($match) use ($params, &$index) {
		return ($match[0] === '?' && array_key_exists($index, $params)) ? (string) $params[$index++] : $match[0];
	}, $sql);
}

/**
 * syslog_get_alert_sql - Get the SQL and params for the alert to
 * checi.
 *
 * @param array $alert               The alert attributes to process
 * @param int   $max_seq             The max sequence
 * @param bool  $processing_boundary Include the status/seq processing gate
 * @param bool  $condition_only      Return only the WHERE condition and its
 *                                   params, without SELECT/columns/boundary
 *
 * @return array The SQL and the prepared array for the SQL
 */
function syslog_get_alert_sql(&$alert, $max_seq, $processing_boundary = true, $condition_only = false) {
	global $syslogdb_default, $syslog_incoming_config;

	if (defined('SYSLOG_CONFIG')) {
		include(SYSLOG_CONFIG);
	}

	if (!isset($syslog_incoming_config['programField'])) {
		$syslog_incoming_config['programField'] = 'program';
	}

	foreach (['textField' => 'message', 'hostField' => 'host', 'facilityField' => 'facility_id', 'priorityField' => 'priority_id'] as $setting => $default) {
		if (!isset($syslog_incoming_config[$setting])) {
			$syslog_incoming_config[$setting] = $default;
		}
	}

	$params = [];
	$sql    = '';

	if ($condition_only) {
		// Bare WHERE condition and its params, without the processing
		// boundary.  Lets the caller evaluate many rules in one staging
		// scan and apply `status`/`seq` gating a single time.
		switch ($alert['type']) {
			case 'filter':
				if (!class_exists('Cacti\\Syslog\\QueryBuilder')) {
					return syslog_query_builder_unavailable();
				}
				$fields = [
					'message'     => ['column' => '`' . $syslog_incoming_config['textField'] . '`', 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
					'host'        => ['column' => '`' . syslog_incoming_host_field() . '`', 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
					'program'     => ['column' => '`' . $syslog_incoming_config['programField'] . '`', 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
					'facility_id' => ['column' => '`' . $syslog_incoming_config['facilityField'] . '`', 'operators' => ['=', '!='], 'type' => 'integer'],
					'priority_id' => ['column' => '`' . $syslog_incoming_config['priorityField'] . '`', 'operators' => ['=', '!='], 'type' => 'integer']
				];

				try {
					$filter = \Cacti\Syslog\QueryBuilder::compile($alert['message'], $fields);
				} catch (InvalidArgumentException $error) {
					$GLOBALS['syslog_rule_filter_error'] = $error->getMessage();

					return [];
				}

				return ['sql' => "({$filter['sql']})", 'params' => $filter['params']];
			case 'facility':
				return syslog_incoming_facility_condition((string) $alert['message']);
			case 'messageb':
				return ['sql' => "`{$syslog_incoming_config['textField']}` LIKE ?", 'params' => [$alert['message'] . '%']];
			case 'messagec':
				return ['sql' => "`{$syslog_incoming_config['textField']}` LIKE ?", 'params' => ['%' . $alert['message'] . '%']];
			case 'messagee':
				return ['sql' => "`{$syslog_incoming_config['textField']}` LIKE ?", 'params' => ['%' . $alert['message']]];
			case 'host':
				return ['sql' => '`' . syslog_incoming_host_field() . '` = ?', 'params' => [$alert['message']]];
			case 'program':
				return ['sql' => "`{$syslog_incoming_config['programField']}` = ?", 'params' => [$alert['message']]];
			case 'sql':
				return ['sql' => "({$alert['message']})", 'params' => []];
			default:
				return [];
		}
	}

	if ($alert['type'] == 'filter') {
		if (!class_exists('Cacti\\Syslog\\QueryBuilder')) {
			return syslog_query_builder_unavailable();
		}
		$fields = [
			'message'     => ['column' => '`' . $syslog_incoming_config['textField'] . '`', 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
			'host'        => ['column' => '`' . syslog_incoming_host_field() . '`', 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
			'program'     => ['column' => '`' . $syslog_incoming_config['programField'] . '`', 'operators' => ['contains', 'begins', 'ends', '=', '!=']],
			'facility_id' => ['column' => '`' . $syslog_incoming_config['facilityField'] . '`', 'operators' => ['=', '!='], 'type' => 'integer'],
			'priority_id' => ['column' => '`' . $syslog_incoming_config['priorityField'] . '`', 'operators' => ['=', '!='], 'type' => 'integer']
		];

		try {
			$filter = \Cacti\Syslog\QueryBuilder::compile($alert['message'], $fields);
		} catch (InvalidArgumentException $error) {
			$GLOBALS['syslog_rule_filter_error'] = $error->getMessage();

			return [];
		}

		$sql = "SELECT *
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE ({$filter['sql']})";

		if ($processing_boundary) {
			$filter['params'][] = 1;
			$filter['params'][] = $max_seq;
			$sql .= "\n\t\t\t\tAND `status` = ?\n\t\t\t\tAND `seq` <= ?";
		}

		return ['sql' => $sql, 'params' => $filter['params']];
	}

	if ($alert['type'] == 'facility') {
		$facility = syslog_incoming_facility_condition((string) $alert['message']);

		$sql = "SELECT *
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE {$facility['sql']}
			AND `status` = 1
			AND `seq` <= ?";

		$params   = $facility['params'];
		$params[] = $max_seq;
	} elseif ($alert['type'] == 'messageb') {
		$sql = "SELECT *
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `{$syslog_incoming_config['textField']}` LIKE ?
			AND `status` = 1
			AND `seq` <= ?";

		$params[] = $alert['message'] . '%';
		$params[] = $max_seq;
	} elseif ($alert['type'] == 'messagec') {
		$sql = "SELECT *
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `{$syslog_incoming_config['textField']}` LIKE ?
			AND `status` = 1
			AND `seq` <= ?";

		$params[] = '%' . $alert['message'] . '%';
		$params[] = $max_seq;
	} elseif ($alert['type'] == 'messagee') {
		$sql = "SELECT *
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `{$syslog_incoming_config['textField']}` LIKE ?
			AND `status` = 1
			AND `seq` <= ?";

		$params[] = '%' . $alert['message'];
		$params[] = $max_seq;
	} elseif ($alert['type'] == 'host') {
		$sql = "SELECT *
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `" . syslog_incoming_host_field() . "` = ?
			AND `status` = 1
			AND `seq` <= ?";

		$params[] = $alert['message'];
		$params[] = $max_seq;
	} elseif ($alert['type'] == 'program') {
		$sql = "SELECT *
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `{$syslog_incoming_config['programField']}` = ?
			AND `status` = 1
			AND `seq` <= ?";

		$params[] = $alert['message'];
		$params[] = $max_seq;
	} elseif ($alert['type'] == 'sql') {
		$sql = "SELECT *
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE ({$alert['message']})
			AND `status` = 1
			AND `seq` <= ?";

		$params[] = $max_seq;
	}

	return ['sql' => $sql, 'params' => $params];
}

/**
 * syslog_preprocess_incoming_records - Generate a max_seq to allow moving of
 * records to done table and mark incoming records with the max_seq and
 * then normalize program names and strip configured domains before processing.
 *
 * @return array{max_seq: int, incoming: int} The maximum sequence id, allowing
 *                                            syslog messages that come in randomly to be differentiated
 *                                            between messages to process and messages to be left till the
 *                                            next polling cycle, and the number of incoming records found.
 */
function syslog_preprocess_incoming_records(): array {
	global $syslogdb_default;

	// Status 0 is new, 1 is in this cycle's batch, and 2 is already alerted on and waiting for a transfer retry.
	$max_seq = syslog_db_fetch_cell("SELECT MAX(seq)
		FROM `$syslogdb_default`.`syslog_incoming`
		WHERE status IN (0, 1, 2)");

	if ($max_seq > 0) {
		// flag all records with the status = 1 prior to moving
		syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming`
			SET `status` = 1
			WHERE `status` = 0
			AND `seq` <= ?",
			[$max_seq]);

		syslog_debug('Max Sequence ID = ' . $max_seq);
		syslog_debug('-------------------------------------------------------------------------------------');

		$syslog_incoming = syslog_db_fetch_cell_prepared("SELECT COUNT(seq)
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `status` = 1
			AND `seq` <= ?",
			[$max_seq]);

		syslog_debug(sprintf('Found   %5s - New Message(s) to process', $syslog_incoming));

		// strip domains if we have requested to do so
		syslog_strip_incoming_domains($max_seq);

		if (!syslog_strip_incoming_programs($max_seq)) {
			cacti_log('ERROR: Unable to normalize incoming program names; this batch will be retried.', false, 'SYSLOG');

			return ['max_seq' => 0, 'incoming' => 0];
		}

		api_plugin_hook('plugin_syslog_before_processing');

		return ['max_seq' => (int) $max_seq, 'incoming' => (int) $syslog_incoming];
	}

	return ['max_seq' => 0, 'incoming' => 0];
}

/**
 * Strip boundary parentheses and square brackets before program reference lookup.
 * Batch distinct names without requiring REGEXP_REPLACE or loading every message.
 *
 * @param int $max_seq The incoming batch's maximum sequence ID.
 *
 * @return bool Whether every matching program name was normalized.
 */
function syslog_strip_incoming_programs(int $max_seq): bool {
	global $syslogdb_default;

	do {
		$programs = syslog_db_fetch_assoc_prepared("SELECT DISTINCT program
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `status` = 1 AND `seq` <= ?
			AND (HEX(SUBSTR(program, 1, 1)) IN (HEX('('), HEX(')'), HEX('['), HEX(']'))
				OR HEX(SUBSTR(program, -1, 1)) IN (HEX('('), HEX(')'), HEX('['), HEX(']')))
			LIMIT 250", [$max_seq]);

		if ($programs === false) {
			return false;
		}

		if (!$programs) {
			return true;
		}

		$cases = [];
		$params = [];
		$names = [];

		foreach ($programs as $program) {
			$cases[] = 'WHEN ? THEN ?';
			$params[] = $program['program'];
			$params[] = trim($program['program'], '()[]');
			$names[] = $program['program'];
		}

		if (!syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming`
			SET program = CASE program " . implode(' ', $cases) . " ELSE program END
			WHERE `status` = 1 AND `seq` <= ?
			AND program IN (" . implode(', ', array_fill(0, count($names), '?')) . ')',
			array_merge($params, [$max_seq], $names))) {
			return false;
		}
	} while (count($programs) === 250);

	return true;
}

/**
 * syslog_strip_incoming_domains - If syslog is setup to strip DNS domain name suffixes do that
 * prior to processing the records.
 *
 * @param int $max_seq The max_seq records to process
 *
 * @return void
 */
function syslog_strip_incoming_domains($max_seq) {
	global $syslogdb_default;

	foreach (explode(',', (string) read_config_option('syslog_domains')) as $domain) {
		$domain = trim($domain, " \t.");

		if ($domain === '') {
			continue;
		}

		// Remove only a whole trailing ".domain" so subdomains and look-alike names survive.
		$suffix = '.' . $domain;
		$length = mb_strlen($suffix);

		syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming`
			SET host = LEFT(host, CHAR_LENGTH(host) - ?)
			WHERE RIGHT(host, ?) = ?
			AND CHAR_LENGTH(host) > ?
			AND `status` = 1
			AND `seq` <= ?",
			[$length, $length, $suffix, $length, $max_seq]);
	}
}

/**
 * Return the canonical text of an IPv4 or IPv6 address, or false when the
 * sender name is not an address literal.
 *
 * IPv6 text is normalized (lower case, compressed, no brackets) so that one
 * address arriving in several spellings is stored under one host name. A zone
 * suffix such as %eth0 is kept as sent.
 *
 * @param string $name The host name as sent by the remote system
 *
 * @return string|false The canonical address text, or false for a name
 */
function syslog_host_address(string $name) {
	if (preg_match('/^\[?([^\]%]+)(%[A-Za-z0-9_.-]+)?\]?$/', trim($name), $match) !== 1 || !filter_var($match[1], FILTER_VALIDATE_IP)) {
		return false;
	}

	$zone = $match[2] ?? '';

	// Only an IPv6 address can carry a zone.
	if ($zone !== '' && strpos($match[1], ':') === false) {
		return false;
	}

	return inet_ntop(inet_pton($match[1])) . $zone;
}

/**
 * Whether a host name has an address record. Looks for A and AAAA records so a
 * sender that only has an IPv6 address counts, and falls back to the system
 * resolver, which also reads the hosts file.
 *
 * @param string   $name    The host name to look up
 * @param callable $records Returns the A and AAAA records for a name, like dns_get_record()
 * @param callable $legacy  Returns the IPv4 address for a name, or the name itself, like gethostbyname()
 *
 * @return bool True when the name resolves
 */
function syslog_host_has_address(string $name, ?callable $records = null, ?callable $legacy = null): bool {
	$records ??= 'dns_get_record';
	$legacy  ??= 'gethostbyname';

	// A failed query is an answer here, not a PHP warning for the Cacti log.
	set_error_handler(static fn() => true);

	try {
		$found = $records($name, DNS_A | DNS_AAAA);
	} finally {
		restore_error_handler();
	}

	if (is_array($found) && cacti_sizeof($found)) {
		return true;
	}

	return $name != $legacy($name);
}

/**
 * Point the unprocessed messages of one sender name at another name.
 *
 * @param string $from      The name currently stored
 * @param string $to        The name to store
 * @param int    $max_seq   The max_seq for syslog_incoming messages to process
 * @param int    $seq_start Optional first seq of a slice (0 for no bound)
 * @param int    $seq_end   Optional last seq of a slice (0 for no bound)
 *
 * @return void
 */
function syslog_set_incoming_host(string $from, string $to, $max_seq, $seq_start = 0, $seq_end = 0): void {
	global $syslogdb_default;

	if ($seq_start > 0 && $seq_end > 0) {
		syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming`
			SET host = ?
			WHERE host = ?
			AND `status` = 1
			AND `seq` BETWEEN ? AND ?",
			[$to, $from, $seq_start, $seq_end]);
	} else {
		syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming`
			SET host = ?
			WHERE host = ?
			AND `status` = 1
			AND `seq` <= ?",
			[$to, $from, $max_seq]);
	}
}

/**
 * Check if the hostname is in the cacti hosts table
 * Some devices only send IP addresses in syslog messages, and may not be in the DNS
 * however they may be in the cacti hosts table as monitored devices.
 *
 * @param string $host      The hostname to check
 * @param int    $max_seq   The max_seq for syslog_incoming messages to process
 * @param int    $seq_start Optional first seq of a slice (0 for no bound)
 * @param int    $seq_end   Optional last seq of a slice (0 for no bound)
 *
 * @return bool True if the host exists in the Cacti database, false otherwise
 */
function syslog_check_cacti_hosts($host, $max_seq, $seq_start = 0, $seq_end = 0) {
	global $syslogdb_default;

	if (empty($host)) {
		return false;
	}

	// Check if the host exists in cacti by hostname and get the description
	$cacti_host = db_fetch_row_prepared('SELECT DISTINCT description
		FROM host
		WHERE hostname = ?
		LIMIT 1',
		[$host]);

	if (cacti_sizeof($cacti_host) && !empty($cacti_host['description'])) {
		if ($seq_start > 0 && $seq_end > 0) {
			syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming`
				SET host = ?
				WHERE host = ?
				AND `status` = 1
				AND `seq` BETWEEN ? AND ?",
				[$cacti_host['description'], $host, $seq_start, $seq_end]);
		} else {
			syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming`
				SET host = ?
				WHERE host = ?
				AND `status` = 1
				AND `seq` <= ?",
				[$cacti_host['description'], $host, $max_seq]);
		}

		return true;
	}

	return false;
}

/**
 * syslog_update_reference_tables - There are many values in the syslog plugin
 * that for the purposes of reducing the size of the syslog table are normalized
 * the columns includes the facility, the priority, and the hostname.
 *
 * This function will add those new hostnames to the various reference tables
 * and assign an id to each of them.  This way the syslog table can be optimized
 * for size as much as possible.
 *
 * @param int $max_seq The max_seq for syslog_incoming messages to process
 *
 * @return void
 */
/**
 * syslog_message_digest_ready - whether both archived message tables carry
 * the digest grouping column.  Checked once per request and used by the
 * grouped viewer and its row counts to fall back to the message column
 * while the schema upgrade has not run yet.
 *
 * @param string $table Optional single table to check
 *
 * @return bool
 */
function syslog_message_digest_ready(string $table = ''): bool {
	static $ready_cache = [];

	$tables = $table != '' ? [$table] : ['syslog', 'syslog_removed'];

	foreach ($tables as $check_table) {
		if (!isset($ready_cache[$check_table])) {
			$ready_cache[$check_table] = syslog_db_table_exists($check_table, false)
				&& syslog_db_column_exists($check_table, 'message_digest', false);
		}
	}

	foreach ($tables as $check_table) {
		if (!$ready_cache[$check_table]) {
			return false;
		}
	}

	return true;
}

/**
 * Backfill at most one bounded primary-key range per archived table.
 *
 * Progress is plugin-owned and independent of later archival inserts. Restart
 * the older settings-based migration once, since it could skip failed batches.
 *
 * @param int $rows_per_run Maximum sequence range per table and call.
 *
 * @return int Remaining sequence span, or -1 when progress could not be saved.
 */
function syslog_backfill_message_digest(int $rows_per_run = 50000): int {
	global $syslogdb_default;

	if ($rows_per_run < 1) {
		return -1;
	}

	syslog_status_ensure_table();
	$remaining = 0;

	foreach (['syslog', 'syslog_removed'] as $table) {
		if (!syslog_db_table_exists($table, false)
			|| !syslog_db_column_exists($table, 'message_digest', false)) {
			continue;
		}

		$option = 'digest_backfill_' . $table;
		$saved  = syslog_db_fetch_cell_prepared("SELECT COALESCE((SELECT value FROM `$syslogdb_default`.`syslog_status` WHERE name = ?), '')", [$option]);

		if ($saved === false) {
			return -1;
		}

		if ($saved === '' || $saved === null) {
			$target = syslog_db_fetch_cell("SELECT COALESCE(MAX(seq), 0) FROM `$syslogdb_default`.`$table`");

			if ($target === false) {
				return -1;
			}

			$state = ['cursor' => 0, 'target' => (int) $target];

			if (!syslog_status_set($option, json_encode($state))) {
				return -1;
			}
		} else {
			$state = json_decode($saved, true);

			if (!is_array($state) || !isset($state['cursor'], $state['target'])
				|| !is_int($state['cursor']) || !is_int($state['target'])
				|| $state['cursor'] < 0 || $state['target'] < $state['cursor']) {
				return -1;
			}
		}

		if ($state['cursor'] >= $state['target']) {
			continue;
		}

		$stop = min($state['cursor'] + $rows_per_run, $state['target']);

		if (!syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`$table`
			SET `message_digest` = MD5(`message`)
			WHERE `seq` > ? AND `seq` <= ? AND `message_digest` = ''", [$state['cursor'], $stop])) {
			return -1;
		}

		$state['cursor'] = $stop;

		if (!syslog_status_set($option, json_encode($state))) {
			return -1;
		}

		$remaining += $state['target'] - $stop;
	}

	return $remaining;
}

function syslog_update_reference_tables($max_seq): bool {
	syslog_debug('-------------------------------------------------------------------------------------');
	syslog_debug('Updating Reference Tables from New Syslog Records');

	// Validate and resolve hostnames - check DNS first, then Cacti, then mark invalid
	syslog_resolve_incoming_hosts($max_seq);

	// Upsert the normalized reference values
	return syslog_normalize_reference_tables($max_seq);
}

/**
 * The name an unresolved host is stored under: 'unresolved-' and the name as
 * received. The host columns hold 64 characters, and the database would cut a
 * longer name, so two long names that differ only at the end would become
 * one. A name that does not fit keeps its start and ends in 8 hex characters
 * of the received name's hash instead.
 *
 * @param string $host The hostname as received.
 *
 * @return string At most 64 characters.
 */
function syslog_unresolved_host_name(string $host): string {
	$name = 'unresolved-' . $host;

	if (mb_strlen($name, 'UTF-8') <= 64) {
		return $name;
	}

	return mb_substr($name, 0, 55, 'UTF-8') . '-' . substr(hash('sha256', $host), 0, 8);
}

/**
 * syslog_resolve_incoming_hosts - Validate and resolve the hostnames of
 * incoming syslog records.  DNS is attempted first, then the Cacti hosts
 * table, and finally the hostname is prefixed with 'unresolved-'.  The
 * warning for an unresolved host is logged only while syslog_hosts does not
 * list it yet, not on every run.
 *
 * When seq bounds are supplied, only records inside the inclusive seq
 * slice are updated which allows parallel workers to operate on disjoint
 * slices without touching each other's rows.
 *
 * @param int $max_seq   The max_seq for syslog_incoming messages to process
 * @param int $seq_start Optional first seq of a slice (0 for no bound)
 * @param int $seq_end   Optional last seq of a slice (0 for no bound)
 * @param int $budget_seconds Seconds after which DNS lookups stop for this call;
 *                            hosts not found in Cacti are then left as received
 * @param callable|null $dns_records Replacement for dns_get_record(), used by tests
 *
 * @return int The number of distinct hosts resolved
 */
function syslog_resolve_incoming_hosts($max_seq, $seq_start = 0, $seq_end = 0, $budget_seconds = SYSLOG_RESOLVE_BUDGET_SECONDS, ?callable $dns_records = null) {
	global $syslogdb_default;

	if (read_config_option('syslog_resolve_hostname') != 'on') {
		return 0;
	}

	if ($seq_start > 0 && $seq_end > 0) {
		$hosts = syslog_db_fetch_assoc_prepared("SELECT DISTINCT host
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `status` = 1
			AND `seq` BETWEEN ? AND ?",
			[$seq_start, $seq_end]);
	} else {
		$hosts = syslog_db_fetch_assoc_prepared("SELECT DISTINCT host
			FROM `$syslogdb_default`.`syslog_incoming`
			WHERE `status` = 1
			AND `seq` <= ?",
			[$max_seq]);
	}

	if (!is_array($hosts)) {
		return 0;
	}

	$resolved_count = 0;
	$deadline       = microtime(true) + $budget_seconds;
	$dns_skipped    = false;

	foreach ($hosts as $host) {
		if (!isset($host['host']) || empty($host['host'])) {
			continue;
		}

		$resolved  = false;
		$dns_asked = false;
		$address   = syslog_host_address($host['host']);

		if ($address !== false) {
			// An address needs no lookup. A device in Cacti may still give it a
			// better name, matched as sent first and then in canonical form.
			if (!syslog_check_cacti_hosts($host['host'], $max_seq, $seq_start, $seq_end)) {
				if ($address !== $host['host']) {
					syslog_set_incoming_host($host['host'], $address, $max_seq, $seq_start, $seq_end);
				}

				syslog_check_cacti_hosts($address, $max_seq, $seq_start, $seq_end);
			}

			$resolved_count++;

			continue;
		}

		// Check if hostname resolves via DNS (only if DNS is enabled). Senders
		// choose these names, so lookups stop once the time budget is spent.
		if (read_config_option('syslog_no_dns') != 'on') {
			if (microtime(true) >= $deadline) {
				$dns_skipped = true;
			} else {
				$dns_asked = true;

				if (syslog_host_has_address($host['host'], $dns_records)) {
					// DNS resolved successfully
					$resolved = true;
				}
			}
		}

		// Check if hostname exists in Cacti hosts table (only if not already resolved via DNS)
		if (!$resolved) {
			$resolved = syslog_check_cacti_hosts($host['host'], $max_seq, $seq_start, $seq_end);
		}

		// Without a DNS answer the name cannot be called unresolved
		if (!$resolved && !$dns_asked && read_config_option('syslog_no_dns') != 'on') {
			continue;
		}

		// If not resolved via DNS or found in Cacti, prefix the hostname
		if (!$resolved) {
			// A failed reference write leaves the resolved batch for retry.
			// Always try real hostnames first, including those with this prefix.
			if ($host['host'] === 'unknown' || str_starts_with($host['host'], 'unresolved-')
				|| db_fetch_row_prepared('SELECT id FROM host WHERE description = ? LIMIT 1', [$host['host']])) {
				continue;
			}

			$unresolved_host = syslog_unresolved_host_name($host['host']);

			// Warn once: the host list keeps the name while the host sends, and drops it with retention.
			if (!syslog_db_fetch_cell_prepared("SELECT COUNT(*) FROM `$syslogdb_default`.`syslog_hosts` WHERE host = ?", [$unresolved_host])) {
				cacti_log("SYSLOG WARNING: Hostname '" . $host['host'] . "' could not be resolved via DNS or found in Cacti hosts table, marking as '" . $unresolved_host . "'", false, 'SYSLOG');
			}

			syslog_set_incoming_host($host['host'], $unresolved_host, $max_seq, $seq_start, $seq_end);
		} else {
			$resolved_count++;
		}
	}

	if ($dns_skipped) {
		cacti_log('SYSLOG WARNING: Hostname resolution budget of ' . $budget_seconds . ' seconds was spent; remaining hostnames were left as received', false, 'SYSLOG');
	}

	return $resolved_count;
}

/**
 * syslog_normalize_reference_tables - Upsert the normalized reference
 * values (programs, hosts, host facilities) for all incoming records in
 * scope.  This is a set-based operation and is intentionally performed
 * by the master process only when running in parallel mode to avoid
 * InnoDB concurrent ON DUPLICATE KEY deadlocks.
 *
 * @param int $max_seq The max_seq for syslog_incoming messages to process
 *
 * @return bool
 */
function syslog_normalize_reference_tables($max_seq): bool {
	global $syslogdb_default;

	// Include rows kept for a transfer retry, whose references the transfer joins on.
	if (!syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming`
		SET host = COALESCE(host, 'unknown'), program = COALESCE(program, 'unknown')
		WHERE `status` IN (1, 2) AND `seq` <= ?
		AND (host IS NULL OR program IS NULL)",
		[$max_seq])) {
		return false;
	}

	if (!syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog_programs`
		(program, last_updated)
		SELECT DISTINCT program, NOW()
		FROM `$syslogdb_default`.`syslog_incoming`
		WHERE `status` IN (1, 2)
		AND `seq` <= ?
		ON DUPLICATE KEY UPDATE
			program = VALUES(program),
			last_updated = VALUES(last_updated)",
		[$max_seq])) {
		return false;
	}

	if (!syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog_hosts`
		(host, last_updated)
		SELECT DISTINCT host, NOW() AS last_updated
		FROM `$syslogdb_default`.`syslog_incoming`
		WHERE `status` IN (1, 2)
		AND `seq` <= ?
		ON DUPLICATE KEY UPDATE
			host = VALUES(host),
			last_updated = NOW()",
		[$max_seq])) {
		return false;
	}

	if (!syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog_host_facilities`
		(host_id, facility_id)
		SELECT host_id, facility_id
		FROM (
			(
				SELECT DISTINCT host, facility_id
				FROM `$syslogdb_default`.`syslog_incoming`
				WHERE `status` IN (1, 2)
				AND facility_id IS NOT NULL
				AND `seq` <= ?
			) AS s
			INNER JOIN `$syslogdb_default`.`syslog_hosts` AS sh
			ON s.host = sh.host
		)
		ON DUPLICATE KEY UPDATE
			host_id = VALUES(host_id),
			last_updated = NOW()",
		[$max_seq])) {
		return false;
	}

	return true;
}

/**
 * Whether this process is a configured Syslog Remote Poller.  Main and
 * ordinary remote collectors never create an outbox backlog.
 *
 * @return bool
 */
function syslog_replication_is_enabled(): bool {
	global $config;

	return isset($config['poller_id']) && (int) $config['poller_id'] > 1
		&& read_config_option('syslog_remote_enabled') === 'on';
}

/** Whether an administrator opted into persistent remote history. */
function syslog_remote_store_records(): bool {
	return read_config_option('syslog_remote_store_records') === 'on';
}

/**
 * Retain a local history copy only while the Main Collector cannot accept it.
 *
 * This keeps remote search available through an outage without maintaining a
 * second permanent copy after successful central delivery.
 */
function syslog_replication_should_retain_local_history(): bool {
	return syslog_replication_is_enabled()
		&& !syslog_remote_store_records()
		&& !syslog_replication_delivery_is_online();
}

/** Remove only locally retained outage copies after central receipt. */
function syslog_replication_cleanup_local_history(array $events): bool {
	global $syslogdb_default;

	if (syslog_remote_store_records()) {
		return true;
	}

	$clauses = [];
	$params  = [];

	foreach ($events as $event) {
		if (($event['disposition'] ?? '') !== 'syslog') {
			continue;
		}

		$clauses[] = '(replication_source_poller_id = ? AND replication_source_event_id = ?)';
		$params[]  = (int) $event['source_poller_id'];
		$params[]  = (int) $event['source_event_id'];
	}

	return empty($clauses) || syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog` WHERE " . implode(' OR ', $clauses), $params);
}

/**
 * Add a portable incoming event to the plugin-owned outbox.  Callers run
 * this inside the same transaction as the local archival disposition.
 * INSERT IGNORE makes retries idempotent on (source_poller_id, source_event_id).
 *
 * @param string           $where       A WHERE clause scoped to syslog_incoming AS si.
 * @param array<int,mixed> $params      Prepared-statement values for $where.
 * @param string           $disposition syslog or syslog_removed.
 *
 * @return bool
 */
function syslog_replication_enqueue_incoming(string $where, array $params, string $disposition): bool {
	global $config, $syslogdb_default;

	if (!syslog_replication_is_enabled()) {
		return true;
	}

	if (!in_array($disposition, ['syslog', 'syslog_removed'], true)) {
		return false;
	}

	return syslog_db_execute_prepared("INSERT IGNORE INTO `$syslogdb_default`.`syslog_replication_output`
		(source_poller_id, source_event_id, facility_id, priority_id, program, logtime, host, message, threshold_breached, disposition)
		SELECT ?, si.seq, si.facility_id, si.priority_id, si.program, si.logtime, si.host, si.message, si.threshold_breached, ?
		FROM `$syslogdb_default`.`syslog_incoming` AS si $where",
		array_merge([(int) $config['poller_id'], $disposition], $params));
}

/** Record concise, non-sensitive operational replication failure metadata. */
function syslog_replication_record_error(string $message): void {
	$message = preg_replace('/[\r\n]+/', ' ', $message) ?? '';
	syslog_status_set('replication_last_error', substr($message, 0, 255));
	syslog_status_set('replication_last_error_time', time());
}

/** Read on-demand, indexed operational status for this local collector. */
function syslog_replication_operational_status(bool $bounded = false): array {
	global $syslogdb_default;

	if (!syslog_replication_is_enabled()) {
		return ['enabled' => false];
	}

	// The backlog index starts with acknowledged_at, created_at; health only needs the oldest pending row.
	$queue = $bounded
		? "(SELECT created_at FROM `$syslogdb_default`.`syslog_replication_output`
			WHERE acknowledged_at IS NULL ORDER BY created_at LIMIT 1) AS pending_sample"
		: "`$syslogdb_default`.`syslog_replication_output`";
	$row = syslog_db_fetch_row("SELECT COUNT(*) AS pending, MIN(created_at) AS oldest_pending,
		UNIX_TIMESTAMP(MIN(created_at)) AS oldest_pending_epoch FROM $queue", false);
	$lease = syslog_db_fetch_row("SELECT acquired_at, heartbeat_at FROM `$syslogdb_default`.`syslog_replication_recovery`
		WHERE name = 'recovery'", false);
	$status = syslog_status_get();

	return [
		'enabled'              => true,
		'state'                => syslog_replication_get_state(),
		'pending'              => isset($row['pending']) ? (int) $row['pending'] : null,
		'oldest_pending'       => (string) ($row['oldest_pending'] ?? ''),
		'oldest_pending_epoch' => isset($row['oldest_pending_epoch']) ? (int) $row['oldest_pending_epoch'] : null,
		'recovery_active'      => !empty($lease) && isset($lease['heartbeat_at']) && (int) $lease['heartbeat_at'] >= time() - SYSLOG_REPLICATION_RECOVERY_LEASE_SECONDS,
		'recovery_started'     => (string) ($lease['acquired_at'] ?? ''),
		'last_success'         => $status['replication_last_success'] ?? '',
		'last_error'           => $status['replication_last_error'] ?? '',
		'last_error_time'      => $status['replication_last_error_time'] ?? '',
	];
}

/**
 * Read the latest accepted batch for every remote collector on the Main
 * Collector. The summary table is updated within the central receipt
 * transaction, avoiding historical syslog-table scans on the Status tab.
 *
 * @return array<int,array<string,mixed>>
 */
function syslog_replication_collector_status(): array {
	global $config, $syslogdb_default;

	if ((int) ($config['poller_id'] ?? 1) > 1
		|| !syslog_db_table_exists('syslog_replication_collectors', false)) {
		return [];
	}

	$collectors = syslog_db_fetch_assoc("SELECT rc.source_poller_id,
		rc.last_batch_count, UNIX_TIMESTAMP(rc.last_received) AS last_received
		FROM `$syslogdb_default`.`syslog_replication_collectors` AS rc
		ORDER BY rc.last_received DESC, rc.source_poller_id ASC", false);

	if (!is_array($collectors) || !cacti_sizeof($collectors)) {
		return [];
	}

	// The poller table lives in the Cacti database, which may differ from the
	// dedicated Syslog database, so resolve hostnames over the Cacti connection.
	$poller_ids = array_values(array_unique(array_map('intval', array_column($collectors, 'source_poller_id'))));
	$hostnames  = [];
	$pollers    = db_fetch_assoc_prepared('SELECT id, hostname FROM poller WHERE id IN (' . implode(',', array_fill(0, cacti_sizeof($poller_ids), '?')) . ')', $poller_ids, false);

	if (is_array($pollers)) {
		foreach ($pollers as $poller) {
			$hostnames[(int) $poller['id']] = $poller['hostname'];
		}
	}

	foreach ($collectors as &$collector) {
		$collector['hostname'] = $hostnames[(int) $collector['source_poller_id']] ?? null;
	}
	unset($collector);

	return $collectors;
}

/** Default records per Main Collector delivery transaction. Payloads may contain 2KiB messages. */
if (!defined('SYSLOG_REPLICATION_BATCH_SIZE')) {
	define('SYSLOG_REPLICATION_BATCH_SIZE', 1000);
}

/** Return the administrator-selected records per Main Collector delivery transaction. */
function syslog_replication_batch_size(): int {
	$records = (int) read_config_option('syslog_replication_batch_size');
	$allowed = [100, 250, 500, 1000, 2500, 5000];

	return in_array($records, $allowed, true) ? $records : SYSLOG_REPLICATION_BATCH_SIZE;
}

/**
 * Return whether Cacti has a usable Main Collector connection. Cacti's
 * recovery mode still has a live central connection; its Boost backlog does
 * not determine the separate Syslog synchronization state.
 *
 * @return bool
 */
function syslog_replication_delivery_is_online(): bool {
	global $config, $remote_db_cnn_id;

	if (!empty($GLOBALS['syslog_replication_connection_failed'])
		|| !syslog_replication_is_enabled() || !isset($remote_db_cnn_id) || !is_object($remote_db_cnn_id)) {
		return false;
	}

	$connection = defined('CACTI_CONNECTION') ? CACTI_CONNECTION : ($config['connection'] ?? 'offline');

	return in_array($connection, ['online', 'recovery'], true);
}

/**
 * Return the Main Collector Syslog database connection and schema.
 *
 * @return array{connection:object,database:string}|false Main database target or false when unavailable.
 */
function syslog_replication_main_database() {
	global $database_default, $database_type, $remote_db_cnn_id;
	global $syslog_replication_main_db_default, $syslog_replication_main_db_hostname;
	global $syslog_replication_main_db_username, $syslog_replication_main_db_password;
	global $syslog_replication_main_db_type, $syslog_replication_main_db_port;
	global $syslog_replication_main_db_retries, $syslog_replication_main_db_ssl;
	global $syslog_replication_main_db_ssl_key, $syslog_replication_main_db_ssl_cert;
	global $syslog_replication_main_db_ssl_ca;

	$database = (string) ($syslog_replication_main_db_default ?? $database_default ?? '');

	if (!preg_match('/^[A-Za-z0-9_$-]+$/', $database)) {
		return false;
	}

	if (!empty($syslog_replication_main_db_hostname)) {
		if (!array_key_exists('syslog_replication_main_db_connection', $GLOBALS)) {
			$GLOBALS['syslog_replication_main_db_connection'] = syslog_db_connect_real(
				$syslog_replication_main_db_hostname,
				$syslog_replication_main_db_username ?? '',
				$syslog_replication_main_db_password ?? '',
				$database,
				$syslog_replication_main_db_type ?? $database_type ?? 'mysql',
				$syslog_replication_main_db_port ?? '3306',
				$syslog_replication_main_db_retries ?? 5,
				$syslog_replication_main_db_ssl ?? false,
				$syslog_replication_main_db_ssl_key ?? '',
				$syslog_replication_main_db_ssl_cert ?? '',
				$syslog_replication_main_db_ssl_ca ?? ''
			);
		}
		$connection = $GLOBALS['syslog_replication_main_db_connection'];
	} else {
		$connection = $remote_db_cnn_id ?? false;
	}

	if (!is_object($connection)) {
		return false;
	}

	return ['connection' => $connection, 'database' => $database];
}

/**
 * Check for pending plugin-owned replication work without counting a possibly
 * large backlog. Main and ordinary remote collectors have no Syslog state.
 *
 * @return bool
 */
function syslog_replication_has_backlog(): bool {
	global $syslogdb_default;

	if (!syslog_replication_is_enabled()) {
		return false;
	}

	return (bool) syslog_db_fetch_cell("SELECT 1 FROM `$syslogdb_default`.`syslog_replication_output` LIMIT 1", '', false);
}

/**
 * Derive the current Syslog synchronization state from Cacti connectivity and
 * the durable outbox. A null state means this collector does not participate.
 *
 * @return string|null online, offline, recovery, or null when not applicable
 */
function syslog_replication_get_state(): ?string {
	if (!syslog_replication_is_enabled()) {
		return null;
	}

	if (!syslog_replication_delivery_is_online()) {
		return 'offline';
	}

	global $config;
	$connection = defined('CACTI_CONNECTION') ? CACTI_CONNECTION : ($config['connection'] ?? 'offline');

	return $connection === 'recovery' && syslog_replication_has_backlog() ? 'recovery' : 'online';
}

/**
 * Record on the Main Collector that this remote collector completed a run.
 *
 * Record receipts alone cannot tell a stopped remote collector from one that
 * has no messages, so the Main Collector's pipeline health reads this instead.
 *
 * @return bool Whether the Main Collector recorded the run.
 */
function syslog_replication_heartbeat(): bool {
	global $config, $syslogdb_default;

	$main     = syslog_replication_main_database();
	$recorded = false;

	if ($main !== false) {
		// A table or row lock on the Main Collector, such as a backup's, must not hold up this collector's run.
		$waits   = db_fetch_row('SELECT @@SESSION.lock_wait_timeout AS table_wait, @@SESSION.innodb_lock_wait_timeout AS row_wait', false, $main['connection']);
		$limited = ctype_digit((string) ($waits['table_wait'] ?? '')) && ctype_digit((string) ($waits['row_wait'] ?? ''))
			&& db_execute('SET SESSION lock_wait_timeout = 5, innodb_lock_wait_timeout = 5', false, $main['connection']);
		$recorded  = (bool) db_execute_prepared("INSERT INTO `{$main['database']}`.`syslog_status` (`name`, `value`, `updated`)
			VALUES (?, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
			ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated` = VALUES(`updated`)",
			['remote_cycle_' . (int) $config['poller_id']], false, $main['connection']);

		if ($limited) {
			db_execute('SET SESSION lock_wait_timeout = ' . (int) $waits['table_wait'] . ', innodb_lock_wait_timeout = ' . (int) $waits['row_wait'], false, $main['connection']);
		}
	}

	// Log only when recording starts failing or works again.
	$failed = syslog_db_fetch_cell("SELECT `value` FROM `$syslogdb_default`.`syslog_status` WHERE `name` = 'heartbeat_failed'") === '1';

	if ($recorded === $failed) {
		cacti_log($recorded
			? 'NOTE: The Main Collector is recording the processing runs of this collector again'
			: 'WARNING: Unable to record a processing run of this collector on the Main Collector, which reports this collector as stopped until it works; check that the remote delivery account can write to syslog_status there', false, 'SYSLOG');
		syslog_status_set('heartbeat_failed', $recorded ? '0' : '1');
	}

	return $recorded;
}

/**
 * Persist only the last observed state to suppress outage log storms. The
 * state itself remains derived and restart-safe from connectivity plus outbox.
 *
 * @return string|null
 */
/** Mark a failed central operation unavailable for the current process only. */
function syslog_replication_mark_connection_failure(): void {
	$GLOBALS['syslog_replication_connection_failed'] = true;
}

function syslog_replication_record_state(): ?string {
	$state = syslog_replication_get_state();

	if ($state === null) {
		return null;
	}

	$status = syslog_status_get();
	$prior  = $status['replication_state'] ?? '';

	if ($prior === $state) {
		return $state;
	}

	syslog_status_set('replication_state', $state);

	if ($state === 'offline') {
		cacti_log('SYSLOG: Central synchronization unavailable; local processing and outbox retention continue', false, 'SYSLOG');
	} elseif ($state === 'recovery') {
		cacti_log('SYSLOG: Central synchronization entering recovery with pending outbox backlog', false, 'SYSLOG');
	} else {
		cacti_log('SYSLOG: Central synchronization recovered; Syslog outbox is empty', false, 'SYSLOG');
	}

	return $state;
}

/** Recovery execution limits; defaults retain the original conservative behavior. */
if (!defined('SYSLOG_REPLICATION_RECOVERY_DEFAULT_RECORDS_PER_RUN')) {
	define('SYSLOG_REPLICATION_RECOVERY_DEFAULT_RECORDS_PER_RUN', 2000);
	define('SYSLOG_REPLICATION_RECOVERY_DEFAULT_DELAY_MS', 100);
	define('SYSLOG_REPLICATION_RECOVERY_LEASE_SECONDS', 300);
}

/** Return the administrator-selected bounded recovery budget in records. */
function syslog_replication_recovery_records_per_run(): int {
	$records = (int) read_config_option('syslog_replication_recovery_records_per_run');
	$allowed = [500, 1000, 2000, 3000, 5000, 10000];

	return in_array($records, $allowed, true) ? $records : SYSLOG_REPLICATION_RECOVERY_DEFAULT_RECORDS_PER_RUN;
}

/** Return the administrator-selected pause between bounded central batches. */
function syslog_replication_recovery_batch_delay_us(): int {
	$milliseconds = (int) read_config_option('syslog_replication_recovery_batch_delay_ms');
	$allowed      = [0, 25, 50, 100, 250, 500, 1000];

	if (!in_array($milliseconds, $allowed, true)) {
		$milliseconds = SYSLOG_REPLICATION_RECOVERY_DEFAULT_DELAY_MS;
	}

	return $milliseconds * 1000;
}

/** Atomically acquire the local plugin-owned recovery lease. */
function syslog_replication_recovery_acquire(string $token): bool {
	global $syslogdb_default;

	if (!syslog_replication_delivery_is_online()) {
		return false;
	}

	$now   = time();
	$stale = $now - SYSLOG_REPLICATION_RECOVERY_LEASE_SECONDS;

	if (!syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog_replication_recovery`
		(name, owner_token, acquired_at, heartbeat_at, pid) VALUES ('recovery', ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE
			owner_token = IF(heartbeat_at < ?, VALUES(owner_token), owner_token),
			acquired_at = IF(heartbeat_at < ?, VALUES(acquired_at), acquired_at),
			heartbeat_at = IF(heartbeat_at < ?, VALUES(heartbeat_at), heartbeat_at),
			pid = IF(heartbeat_at < ?, VALUES(pid), pid)",
		[$token, $now, $now, (int) getmypid(), $stale, $stale, $stale, $stale])) {
		return false;
	}

	$owner = syslog_db_fetch_cell("SELECT owner_token FROM `$syslogdb_default`.`syslog_replication_recovery` WHERE name = 'recovery'", '', false);

	return hash_equals($token, (string) $owner);
}

/** Refresh an owned lease without extending another worker's ownership. */
function syslog_replication_recovery_heartbeat(string $token): bool {
	global $syslogdb_default;

	if (!syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_replication_recovery`
		SET heartbeat_at = ? WHERE name = 'recovery' AND owner_token = ?", [time(), $token])) {
		return false;
	}

	$owner = syslog_db_fetch_cell("SELECT owner_token FROM `$syslogdb_default`.`syslog_replication_recovery` WHERE name = 'recovery'", '', false);

	return hash_equals($token, (string) $owner);
}

/** Release only this worker's lease. Crashes are recovered through expiry. */
function syslog_replication_recovery_release(string $token): void {
	global $syslogdb_default;
	syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_replication_recovery`
		WHERE name = 'recovery' AND owner_token = ?", [$token], false);
}

/**
 * Converge the outbox within a finite worker budget. Each iteration delegates
 * to the Phase 2 primitive; no local transaction is held over central I/O.
 * A zero-result nonempty batch is retained as a visible poison/failure and
 * pauses the worker rather than creating a tight retry loop.
 *
 * @return int Number of acknowledged records in this execution.
 */
function syslog_replication_recovery_run(): int {
	if (syslog_replication_get_state() !== 'recovery') {
		return 0;
	}

	$token = bin2hex(random_bytes(16));

	if (!syslog_replication_recovery_acquire($token)) {
		cacti_log('SYSLOG: Recovery worker skipped; an active lease already owns backlog convergence', false, 'SYSLOG');

		return 0;
	}

	$accepted = 0;
	cacti_log('SYSLOG: Recovery worker acquired lease', false, 'SYSLOG');

	try {
		$records_budget = syslog_replication_recovery_records_per_run();
		$max_batches    = (int) ceil($records_budget / syslog_replication_batch_size());
		$batch_delay_us = syslog_replication_recovery_batch_delay_us();

		for ($batch = 0; $batch < $max_batches; $batch++) {
			if (!syslog_replication_delivery_is_online()) {
				cacti_log('SYSLOG: Recovery worker paused because Main is unavailable', false, 'SYSLOG');

				break;
			}

			if (!syslog_replication_has_backlog()) {
				cacti_log('SYSLOG: Recovery worker completed; Syslog outbox is empty', false, 'SYSLOG');

				break;
			}

			if (!syslog_replication_recovery_heartbeat($token)) {
				break;
			}

			// A batch larger than the remaining budget would overshoot the per-run maximum.
			$delivered = syslog_replication_deliver_online($records_budget - $accepted);

			if ($delivered <= 0) {
				cacti_log('SYSLOG ERROR: Recovery worker retained the oldest unaccepted batch; retry will occur on a future execution', false, 'SYSLOG');

				break;
			}
			$accepted += $delivered;

			if ($batch_delay_us > 0) {
				usleep($batch_delay_us);
			}
		}
	} finally {
		syslog_replication_recovery_release($token);
	}

	if ($accepted > 0 && syslog_replication_has_backlog()) {
		cacti_log('SYSLOG: Recovery worker execution budget reached after ' . $accepted . ' records; a future execution will continue', false, 'SYSLOG');
	}

	return $accepted;
}

/** Return whether a non-stale local recovery lease already exists. */
function syslog_replication_recovery_is_active(): bool {
	global $syslogdb_default;
	$heartbeat = syslog_db_fetch_cell("SELECT heartbeat_at FROM `$syslogdb_default`.`syslog_replication_recovery` WHERE name = 'recovery'", '', false);

	return is_numeric($heartbeat) && (int) $heartbeat >= time() - SYSLOG_REPLICATION_RECOVERY_LEASE_SECONDS;
}

/** Start a detached recovery worker only when this collector has backlog. */
function syslog_replication_start_recovery_worker(): bool {
	global $config;

	if (syslog_replication_get_state() !== 'recovery' || syslog_replication_recovery_is_active()) {
		return false;
	}

	$php = (string) read_config_option('path_php_binary');

	if ($php === '') {
		cacti_log('SYSLOG ERROR: Recovery worker was not started because path_php_binary is empty', false, 'SYSLOG');

		return false;
	}

	exec_background($php, ' -q ' . cacti_escapeshellarg($config['base_path'] . '/plugins/syslog/syslog_recovery.php'));

	return true;
}

/**
 * Digest of the parts of an outbox event that never change between attempts.
 *
 * @param array<string,mixed> $event
 *
 * @return string
 */
function syslog_replication_event_digest(array $event): string {
	return hash('sha256', implode("\0", [
		// The outbox can gain millisecond precision between two attempts.
		number_format((float) $event['logtime_epoch'], 6, '.', ''),
		(string) $event['facility_id'], (string) $event['priority_id'],
		(string) $event['program'], (string) $event['host'], (string) $event['message']
	]));
}

/**
 * Whether the Main Collector's existing receipt belongs to this event, and not
 * to an earlier event with the same number.
 *
 * Receipts stored before the digest existed are compared with the archived
 * message. When that message is gone too, an event queued after the receipt was
 * accepted cannot be the one it was written for.
 *
 * @param array<string,mixed> $event
 * @param PDO                 $central
 * @param string              $database
 *
 * @return bool|null Null when the Main Collector could not be read.
 */
function syslog_replication_receipt_is_for(array $event, $central, string $database): ?bool {
	$digest   = (string) ($event['event_digest'] ?? '');
	$identity = [(int) $event['source_poller_id'], (int) $event['source_event_id']];

	// A locking read sees what another session committed after this transaction began.
	$receipt = db_fetch_row_prepared('SELECT UNIX_TIMESTAMP(accepted_at) AS accepted_epoch' . ($digest === '' ? '' : ', event_digest') . "
		FROM `$database`.`syslog_replication_receipts`
		WHERE source_poller_id = ? AND source_event_id = ?
		FOR UPDATE", $identity, true, $central);

	if (!cacti_sizeof($receipt)) {
		return null;
	}

	if ($digest !== '' && (string) $receipt['event_digest'] !== '') {
		return hash_equals((string) $receipt['event_digest'], $digest);
	}

	$found = false;

	foreach (['syslog', 'syslog_removed'] as $table) {
		// A second either way allows for a Main Collector that stores whole seconds.
		$archived = db_fetch_row_prepared("SELECT COUNT(*) AS copies,
			SUM(logtime BETWEEN FROM_UNIXTIME(?) - INTERVAL 1 SECOND AND FROM_UNIXTIME(?) + INTERVAL 1 SECOND
				AND LEFT(message, 255) = LEFT(?, 255)) AS matches
			FROM `$database`.`$table`
			WHERE replication_source_poller_id = ? AND replication_source_event_id = ?",
			array_merge([$event['logtime_epoch'], $event['logtime_epoch'], $event['message']], $identity), true, $central);

		if (!cacti_sizeof($archived)) {
			return null;
		}

		if ((int) $archived['matches'] > 0) {
			return true;
		}

		$found = $found || (int) $archived['copies'] > 0;
	}

	return !$found && (int) ($event['queued_epoch'] ?? 0) <= (int) $receipt['accepted_epoch'];
}

/** Days the Main Collector keeps a receipt after its event left the outbox, in case an old copy of the outbox is restored. */
if (!defined('SYSLOG_REPLICATION_RECEIPT_DAYS')) {
	define('SYSLOG_REPLICATION_RECEIPT_DAYS', 7);
}

/**
 * Remove this Remote Data Collector's old receipts from the Main Collector.
 *
 * An event waits in the outbox for as long as the Main Collector is away, so
 * age alone cannot show that a receipt is no longer needed. Only the remote
 * collector knows, so it removes its own receipts and keeps those of events
 * that are still queued.
 *
 * @return int The number of receipts removed.
 */
function syslog_replication_prune_receipts(): int {
	global $config, $syslogdb_default;

	$main = syslog_replication_delivery_is_online() ? syslog_replication_main_database() : false;

	if ($main === false) {
		return 0;
	}

	$receipts = "`{$main['database']}`.`syslog_replication_receipts`";
	$where    = 'source_poller_id = ? AND accepted_at < CURRENT_TIMESTAMP - INTERVAL ' . SYSLOG_REPLICATION_RECEIPT_DAYS . ' DAY';
	$poller   = (int) $config['poller_id'];
	$pruned   = 0;

	for ($batch = 0; $batch < 20; $batch++) {
		$old = db_fetch_assoc_prepared("SELECT source_event_id FROM $receipts
			WHERE $where ORDER BY accepted_at LIMIT 1000", [$poller], true, $main['connection']);

		if (!cacti_sizeof($old)) {
			break;
		}

		$ids    = array_map('intval', array_column($old, 'source_event_id'));
		$queued = syslog_db_fetch_assoc_prepared("SELECT source_event_id FROM `$syslogdb_default`.`syslog_replication_output`
			WHERE source_poller_id = ? AND source_event_id IN (" . implode(',', array_fill(0, cacti_sizeof($ids), '?')) . ')',
			array_merge([$poller], $ids));

		if ($queued === false) {
			break;
		}

		$done = array_values(array_diff($ids, array_map('intval', array_column($queued, 'source_event_id'))));

		// The age is checked again: another run may just have reused a receipt for a new event.
		if (!cacti_sizeof($done) || !db_execute_prepared("DELETE FROM $receipts
			WHERE $where AND source_event_id IN (" . implode(',', array_fill(0, cacti_sizeof($done), '?')) . ')',
			array_merge([$poller], $done), true, $main['connection'])) {
			break;
		}

		$pruned += db_affected_rows($main['connection']);
	}

	return $pruned;
}

/**
 * Archive one portable outbox record on the Main Collector. This writes
 * directly to historical tables, so central alerts and removal rules do not
 * run again.
 *
 * @param array<string,mixed> $event
 * @param PDO                 $central
 * @param string              $database
 *
 * @return bool
 */
function syslog_replication_accept_central(array $event, $central, string $database): bool {
	if (!in_array($event['disposition'], ['syslog', 'syslog_removed'], true)) {
		cacti_log('SYSLOG ERROR: Replication event has an invalid disposition', false, 'SYSLOG');

		return false;
	}

	// Empty while the Main Collector's receipts have no digest column yet.
	$digest = (string) ($event['event_digest'] ?? '');

	$receipt = db_execute_prepared("INSERT IGNORE INTO `$database`.`syslog_replication_receipts`
		(source_poller_id, source_event_id, disposition" . ($digest === '' ? '' : ', event_digest') . ') VALUES (?, ?, ?' . ($digest === '' ? '' : ', ?') . ')',
		array_merge([(int) $event['source_poller_id'], (int) $event['source_event_id'], $event['disposition']], $digest === '' ? [] : [$digest]), true, $central);

	if (!$receipt) {
		return false;
	}

	if (db_affected_rows($central) === 0) {
		$accepted = syslog_replication_receipt_is_for($event, $central, $database);

		// The receipt was committed with its archive row in an earlier attempt,
		// including the ambiguous 'commit succeeded, response lost' case.
		if ($accepted !== false) {
			return $accepted === true;
		}

		// A recreated queue numbers its events from 1 again. The outbox holds one
		// event per number, so the earlier event is no longer waiting there and
		// its receipt can be reused.
		if (!db_execute_prepared("UPDATE `$database`.`syslog_replication_receipts`
			SET disposition = ?, accepted_at = CURRENT_TIMESTAMP" . ($digest === '' ? '' : ', event_digest = ?') . '
			WHERE source_poller_id = ? AND source_event_id = ?',
			array_merge([$event['disposition']], $digest === '' ? [] : [$digest], [(int) $event['source_poller_id'], (int) $event['source_event_id']]), true, $central)) {
			return false;
		}
	}

	if (!db_execute_prepared("INSERT INTO `$database`.`syslog_replication_collectors`
		(source_poller_id, last_batch_id, last_batch_count, last_received)
		VALUES (?, ?, 1, NOW())
		ON DUPLICATE KEY UPDATE
			last_batch_count = IF(last_batch_id = VALUES(last_batch_id), last_batch_count + 1, 1),
			last_batch_id = VALUES(last_batch_id),
			last_received = VALUES(last_received)",
		[(int) $event['source_poller_id'], (string) $event['delivery_batch_id']], true, $central)) {
		return false;
	}

	// A queued event may predate normalization on the remote collector.
	$event['host']    ??= 'unknown';
	$event['program'] ??= 'unknown';

	if (!db_execute_prepared("INSERT INTO `$database`.`syslog_programs` (program, last_updated)
		VALUES (?, NOW()) ON DUPLICATE KEY UPDATE last_updated = VALUES(last_updated)", [$event['program']], true, $central)
		|| !db_execute_prepared("INSERT INTO `$database`.`syslog_hosts` (host, last_updated)
		VALUES (?, NOW()) ON DUPLICATE KEY UPDATE last_updated = VALUES(last_updated)", [$event['host']], true, $central)) {
		return false;
	}

	if (!syslog_threshold_accept_central($event, $central, $database)) {
		return false;
	}

	$table = $event['disposition']; // validated fixed identifiers, never caller SQL
	// The central database may run an older plugin schema, so the digest
	// column is only written when that table already carries it.  The
	// threshold flag and replication identity are newer required columns
	// and must never be dropped on the digest path.
	$digest_col = db_column_exists($table, 'message_digest', false, $central) ? ', message_digest' : '';
	$digest_val = $digest_col === '' ? '' : ', ?';

	$params = [$event['logtime_epoch'], $event['priority_id'], $event['facility_id'], $event['message'],
		isset($event['threshold_breached']) ? (int) (bool) $event['threshold_breached'] : null,
		$event['source_poller_id'], $event['source_event_id'], $event['program'], $event['host']];

	if ($digest_val !== '') {
		array_splice($params, 4, 0, [md5($event['message'])]);
	}

	return db_execute_prepared("INSERT INTO `$database`.`$table`
		(logtime, priority_id, facility_id, program_id, host_id, message$digest_col, threshold_breached, replication_source_poller_id, replication_source_event_id)
		SELECT FROM_UNIXTIME(?), ?, ?, sp.program_id, sh.host_id, ?$digest_val, ?, ?, ?
		FROM `$database`.`syslog_programs` AS sp
		INNER JOIN `$database`.`syslog_hosts` AS sh
		WHERE sp.program = ? AND sh.host = ?",
		$params, true, $central);
}

/**
 * Copy the alarms this Remote Data Collector raised to the Main Collector's
 * Alert Log, oldest first and one batch a run, so alarms from every collector
 * can be viewed there. The Main Collector keeps each alarm once by its source
 * key, so resending after a lost response is harmless, and the cursor moves
 * only past alarms it accepted.
 *
 * @return int The number of alarms sent.
 */
function syslog_replication_deliver_alert_log(): int {
	global $config, $syslogdb_default;

	if (!syslog_replication_delivery_is_online()) {
		return 0;
	}

	$main = syslog_replication_main_database();

	// The Main Collector adds the source key at its next processing run after an upgrade.
	if ($main === false || !db_fetch_cell_prepared('SELECT COUNT(*) FROM information_schema.STATISTICS
		WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ? AND NON_UNIQUE = 0',
		[$main['database'], 'syslog_logs', 'replication_source'], '', false, $main['connection'])) {
		return 0;
	}

	$sent = (int) syslog_db_fetch_cell("SELECT `value` FROM `$syslogdb_default`.`syslog_status` WHERE `name` = 'alert_log_sent_seq'");

	// A recreated table numbers its alarms from 1 again, so start over unless
	// the cursor still names the alarm that was sent; the Main Collector keeps
	// each alarm once.
	if ($sent > 0) {
		$sent_time = (string) syslog_db_fetch_cell_prepared("SELECT UNIX_TIMESTAMP(logtime) FROM `$syslogdb_default`.`syslog_logs` WHERE seq = ?", [$sent]);

		if ($sent_time === '' || $sent_time !== (string) syslog_db_fetch_cell("SELECT `value` FROM `$syslogdb_default`.`syslog_status` WHERE `name` = 'alert_log_sent_time'")) {
			$sent = 0;
		}
	}

	$alarms = syslog_db_fetch_assoc_prepared("SELECT l.seq, a.hash, l.logseq, UNIX_TIMESTAMP(l.logtime) AS logtime_epoch,
		l.logmsg, l.host, l.facility_id, l.priority_id, l.`count`, l.html
		FROM `$syslogdb_default`.`syslog_logs` AS l
		LEFT JOIN `$syslogdb_default`.`syslog_alert` AS a
		ON a.id = l.alert_id
		WHERE l.seq > ?
		ORDER BY l.seq
		LIMIT " . syslog_replication_batch_size(), [$sent]);

	if (empty($alarms)) {
		return 0;
	}

	$count     = 0;
	$sent_time = '';

	// A rule keeps its hash on every collector, while its id can differ without Rules Sync.
	foreach ($alarms as $alarm) {
		if (!db_execute_prepared("INSERT IGNORE INTO `{$main['database']}`.`syslog_logs`
			(alert_id, logseq, logtime, logmsg, host, facility_id, priority_id, `count`, html,
			replication_source_poller_id, replication_source_event_id)
			VALUES (COALESCE((SELECT id FROM `{$main['database']}`.`syslog_alert` WHERE hash = ? AND hash != '' LIMIT 1), 0),
			?, FROM_UNIXTIME(?), ?, ?, ?, ?, ?, ?, ?, ?)",
			[(string) $alarm['hash'], $alarm['logseq'], $alarm['logtime_epoch'], $alarm['logmsg'], $alarm['host'],
				$alarm['facility_id'], $alarm['priority_id'], $alarm['count'], $alarm['html'],
				(int) $config['poller_id'], $alarm['seq']], true, $main['connection'])) {
			break;
		}

		$sent      = (int) $alarm['seq'];
		$sent_time = (string) $alarm['logtime_epoch'];
		$count++;
	}

	if ($count > 0) {
		syslog_status_set('alert_log_sent_time', $sent_time);
		syslog_status_set('alert_log_sent_seq', $sent);
	}

	// Log only when sending starts failing or works again.
	$failed = syslog_db_fetch_cell("SELECT `value` FROM `$syslogdb_default`.`syslog_status` WHERE `name` = 'alert_log_failed'") === '1';

	if (($count === count($alarms)) === $failed) {
		cacti_log($failed
			? 'NOTE: The Main Collector is accepting the alarms of this collector again'
			: 'WARNING: The Main Collector did not accept an alarm of this collector, which is sent again at the next run; check that the remote delivery account can write to syslog_logs there', false, 'SYSLOG');
		syslog_status_set('alert_log_failed', $failed ? '0' : '1');
	}

	return $count;
}

/**
 * Deliver one bounded oldest-first outbox batch. Central acceptance is one
 * transaction: any failure rolls back the whole batch and retains its local
 * rows. Exact identities are deleted only after a confirmed central commit.
 *
 * @param int $limit Deliver at most this many records; 0 uses the batch size alone.
 *
 * @return int
 */
function syslog_replication_deliver_online(int $limit = 0): int {
	global $syslogdb_default, $syslog_cnn;

	if (!syslog_replication_delivery_is_online()) {
		return 0;
	}

	$main_database = syslog_replication_main_database();

	if ($main_database === false) {
		syslog_replication_mark_connection_failure();
		syslog_replication_record_error('Main Collector Syslog database connection is unavailable');
		cacti_log('SYSLOG ERROR: Main Collector Syslog database connection is unavailable; retaining local outbox', false, 'SYSLOG');

		return 0;
	}
	$central  = $main_database['connection'];
	$database = $main_database['database'];

	$events = syslog_db_fetch_assoc("SELECT source_poller_id, source_event_id, facility_id, priority_id, program,
		UNIX_TIMESTAMP(logtime) AS logtime_epoch, UNIX_TIMESTAMP(created_at) AS queued_epoch, host, message, threshold_breached, disposition
		FROM `$syslogdb_default`.`syslog_replication_output`
		ORDER BY created_at ASC, source_poller_id ASC, source_event_id ASC
		LIMIT " . ($limit > 0 ? min($limit, syslog_replication_batch_size()) : syslog_replication_batch_size()));

	if (empty($events)) {
		return 0;
	}

	$threshold_states = syslog_threshold_replication_states($events);

	if ($threshold_states === false) {
		return 0;
	}
	$batch_id = bin2hex(random_bytes(16));

	// The Main Collector may run an older schema until its own upgrade.
	$has_digest = (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
		[$database, 'syslog_replication_receipts', 'event_digest'], '', true, $central);

	foreach ($events as &$event) {
		$event['delivery_batch_id'] = $batch_id;
		$event['event_digest']      = $has_digest ? syslog_replication_event_digest($event) : '';
		$event['threshold_states']  = $threshold_states[$event['source_poller_id'] . ':' . $event['source_event_id']] ?? [];
	}
	unset($event);

	if (!db_execute('START TRANSACTION', true, $central)) {
		syslog_replication_mark_connection_failure();
		syslog_replication_record_error('Unable to begin central replication transaction');
		cacti_log('SYSLOG ERROR: Unable to begin central replication transaction; retaining local outbox', false, 'SYSLOG');

		return 0;
	}

	foreach ($events as $event) {
		if (!syslog_replication_accept_central($event, $central, $database)) {
			syslog_replication_mark_connection_failure();
			db_execute('ROLLBACK', false, $central);
			syslog_replication_record_error('Main Collector rejected replication batch');
			cacti_log('SYSLOG ERROR: Main Collector rejected replication batch; retaining local outbox', false, 'SYSLOG');

			return 0;
		}
	}

	if (!db_execute('COMMIT', true, $central)) {
		syslog_replication_mark_connection_failure();
		db_execute('ROLLBACK', false, $central);
		syslog_replication_record_error('Central replication commit was not confirmed');
		cacti_log('SYSLOG ERROR: Central replication commit was not confirmed; retaining local outbox for idempotent retry', false, 'SYSLOG');

		return 0;
	}

	if (!syslog_replication_cleanup_local_history($events)) {
		syslog_replication_record_error('Unable to remove temporary local history after central delivery');
		cacti_log('SYSLOG ERROR: Main Collector accepted replication batch but temporary local history cleanup failed; retry is safe', false, 'SYSLOG');

		return 0;
	}

	$clauses = [];
	$params  = [];

	foreach ($events as $event) {
		$clauses[] = '(source_poller_id = ? AND source_event_id = ?)';
		$params[]  = (int) $event['source_poller_id'];
		$params[]  = (int) $event['source_event_id'];
	}

	if (!syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_replication_output` WHERE " . implode(' OR ', $clauses), $params)) {
		syslog_replication_record_error('Local replication acknowledgement failed');
		cacti_log('SYSLOG ERROR: Main Collector accepted replication batch but local acknowledgement failed; retry is safe', false, 'SYSLOG');

		return 0;
	}

	$acknowledged = db_affected_rows($syslog_cnn);

	if ($acknowledged > 0) {
		syslog_status_set('replication_last_success', time());
		syslog_status_set('replication_last_error', '');
	}

	return $acknowledged;
}

/**
 * syslog_incoming_to_syslog - Move incoming syslog records to the syslog table
 *
 * Once all Alerts have been processed, we need to move entries first to
 * the syslog table, and then after which we can perform various
 * removal rules against them.
 *
 * When seq bounds are supplied, only records within the inclusive seq
 * slice are transferred which allows parallel workers to operate on
 * disjoint slices. Incoming rows are deleted only after their source
 * identity is present in history or the durable replication outbox.
 *
 * @param int $max_seq   The max_seq for rows in the syslog table
 * @param int $seq_start Optional first seq of a slice (0 for no bound)
 * @param int $seq_end   Optional last seq of a slice (0 for no bound)
 *
 * @return array{moved:int,stale:int,success:bool} Transfer totals and completion status
 */
function syslog_incoming_to_syslog($max_seq, $seq_start = 0, $seq_end = 0) {
	global $config, $syslogdb_default, $syslog_cnn;

	$slice_where = '';
	$slice_param = [];

	if ($seq_start > 0 && $seq_end > 0) {
		$slice_where = ' AND si.`seq` BETWEEN ? AND ?';
		$slice_param = [$seq_start, $seq_end];
	}

	if (!syslog_db_execute('START TRANSACTION')) {
		cacti_log('SYSLOG ERROR: Unable to start incoming transfer transaction', false, 'SYSLOG');

		return ['moved' => 0, 'stale' => 0, 'success' => false];
	}

	// Lock the incoming slice so overlapping retries cannot archive it twice.
	if (!syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_incoming` AS si
		SET si.status = si.status
		WHERE si.status IN (1, 2) AND si.seq <= ? $slice_where", array_merge([$max_seq], $slice_param))) {
		syslog_db_execute('ROLLBACK');
		cacti_log('SYSLOG ERROR: Unable to lock incoming transfer rows', false, 'SYSLOG');

		return ['moved' => 0, 'stale' => 0, 'success' => false];
	}

	// Bound archive lookups to this slice's logtimes so they probe only matching partitions;
	// without bounds the lookups stay exact, just slower. The bounds are local-time text, which
	// names two instants in the hour repeated when daylight saving ends, so widen them by an
	// hour each way; the exact logtime comparison still decides what matches.
	$bounds         = syslog_db_fetch_row_prepared("SELECT MIN(si.logtime) AS low, MAX(si.logtime) AS high
		FROM `$syslogdb_default`.`syslog_incoming` AS si
		WHERE si.status IN (1, 2) AND si.seq <= ? $slice_where", array_merge([$max_seq], $slice_param));
	$logtime_range  = isset($bounds['low'], $bounds['high']) ? [$bounds['low'], $bounds['high']] : [];
	$archived_range = $logtime_range ? ' AND archived.logtime BETWEEN ? - INTERVAL 1 HOUR AND ? + INTERVAL 1 HOUR' : '';
	$receipt_range  = $logtime_range ? ' AND receipt.logtime BETWEEN ? - INTERVAL 1 HOUR AND ? + INTERVAL 1 HOUR' : '';

	if (syslog_replication_is_enabled()) {
		$replication_where = 'WHERE si.`status` IN (1, 2) AND si.`seq` <= ?' . $slice_where;

		if (!syslog_replication_enqueue_incoming($replication_where, array_merge([$max_seq], $slice_param), 'syslog')) {
			syslog_db_execute('ROLLBACK');
			cacti_log('SYSLOG ERROR: Rolled back transfer after replication outbox insert failed', false, 'SYSLOG');

			return ['moved' => 0, 'stale' => 0, 'success' => false];
		}
	}

	$retain_local_history = syslog_replication_should_retain_local_history();

	if (!$retain_local_history && syslog_replication_is_enabled() && !syslog_remote_store_records()) {
		$archived = true;
	} else {
		$archived = syslog_db_execute_prepared("INSERT INTO `$syslogdb_default`.`syslog`
			(logtime, priority_id, facility_id, program_id, host_id, message, message_digest, threshold_breached, replication_source_poller_id, replication_source_event_id)
			SELECT logtime, priority_id, facility_id, program_id, host_id, message, MD5(message), threshold_breached, replication_source_poller_id, replication_source_event_id
			FROM (
				SELECT si.logtime, si.priority_id, si.facility_id, sp.program_id, sh.host_id,
					si.message, si.threshold_breached,
					? AS replication_source_poller_id, si.seq AS replication_source_event_id
				FROM `$syslogdb_default`.`syslog_incoming` AS si
				INNER JOIN `$syslogdb_default`.`syslog_hosts` AS sh
				ON sh.host = si.host
				INNER JOIN `$syslogdb_default`.`syslog_programs` AS sp
				ON sp.program = si.program
				LEFT JOIN `$syslogdb_default`.`syslog` AS archived
				ON archived.replication_source_poller_id = ?
				AND archived.replication_source_event_id = si.seq
				AND archived.logtime = si.logtime$archived_range
				WHERE archived.seq IS NULL
				AND si.`status` IN (1, 2)
				AND si.`seq` <= ?
				$slice_where
			) AS merge",
			array_merge([(int) $config['poller_id'], (int) $config['poller_id']], $logtime_range, [$max_seq], $slice_param));
	}

	if (!$archived) {
		syslog_db_execute('ROLLBACK');

		cacti_log('SYSLOG ERROR: Unable to archive incoming records', false, 'SYSLOG');

		return ['moved' => 0, 'stale' => 0, 'success' => false];
	}

	$moved = $retain_local_history || !syslog_replication_is_enabled() || syslog_remote_store_records()
		? db_affected_rows($syslog_cnn)
		: 0;

	syslog_debug('-------------------------------------------------------------------------------------');
	syslog_debug('Moving or Removing Processed Records');

	syslog_debug(sprintf('Moved   %5s - Message(s) to the syslog table', $moved));

	// A successful INSERT can skip rows whose reference joins did not match.
	$receipt_table  = syslog_replication_is_enabled() ? 'syslog_replication_output' : 'syslog';
	$receipt_poller = syslog_replication_is_enabled() ? 'source_poller_id' : 'replication_source_poller_id';
	$receipt_event  = syslog_replication_is_enabled() ? 'source_event_id' : 'replication_source_event_id';
	$deleted = syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_incoming`
		WHERE `status` IN (1, 2)
		AND `seq` <= ?" . ($seq_start > 0 && $seq_end > 0 ? ' AND `seq` BETWEEN ? AND ?' : '') . "
		AND EXISTS (
			SELECT 1 FROM `$syslogdb_default`.`$receipt_table` AS receipt
			WHERE receipt.`$receipt_poller` = ?
			AND receipt.`$receipt_event` = syslog_incoming.seq
			AND receipt.logtime = syslog_incoming.logtime$receipt_range
		)", array_merge([$max_seq], $slice_param, [(int) $config['poller_id']], $logtime_range));

	syslog_debug(sprintf('Deleted %5s - Already Processed Message(s) from incoming', db_affected_rows($syslog_cnn)));

	if (!$deleted) {
		syslog_db_execute('ROLLBACK');

		cacti_log('SYSLOG ERROR: Unable to delete archived incoming records', false, 'SYSLOG');

		return ['moved' => 0, 'stale' => 0, 'success' => false];
	}

	if (!syslog_db_execute('COMMIT')) {
		syslog_db_execute('ROLLBACK');
		cacti_log('SYSLOG ERROR: Unable to confirm incoming transfer commit; retry is safe', false, 'SYSLOG');

		return ['moved' => 0, 'stale' => 0, 'success' => false];
	}

	return ['moved' => $moved, 'stale' => 0, 'success' => true];
}

/**
 * syslog_postprocess_tables - Remove stale records and optimize tables after
 * message processing has been completed.
 *
 * @return void
 */
function syslog_postprocess_tables() {
	global $syslogdb_default, $syslog_cnn;

	syslog_debug('-------------------------------------------------------------------------------------');
	syslog_debug('Post Processing/Maintenance of Syslog Tables');
	syslog_debug('-------------------------------------------------------------------------------------');

	/*
	 * Like syslog_traditional_manage(), reference-table retention is computed
	 * in UTC so it agrees with the UTC partition boundaries and cannot drift
	 * with the server timezone or DST transitions.
	 */
	$alert_days = (int) read_config_option('syslog_alert_retention');
	$days       = (int) read_config_option('syslog_retention');

	if ($alert_days > 0) {
		$delete_date = gmdate('Y-m-d H:i:s', time() - $alert_days * 86400);
		api_plugin_hook_function('syslog_delete_hostsalarm', $delete_date);

		syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_logs`
			WHERE logtime < ?",
			[$delete_date]);

		syslog_debug(sprintf('Deleted %5s - Syslog alarm log Record(s)', db_affected_rows($syslog_cnn)));
	}

	if ($days > 0) {
		$delete_date = gmdate('Y-m-d H:i:s', time() - $days * 86400);

		syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_hosts`
			WHERE last_updated < ?",
			[$delete_date]);

		syslog_debug(sprintf('Deleted %5s - Syslog Host Record(s)', db_affected_rows($syslog_cnn)));

		syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_programs`
			WHERE last_updated < ?",
			[$delete_date]);

		syslog_debug(sprintf('Deleted %5s - Old programs from programs table', db_affected_rows($syslog_cnn)));

		syslog_db_execute_prepared("DELETE FROM `$syslogdb_default`.`syslog_host_facilities`
			WHERE last_updated < ?",
			[$delete_date]);

		syslog_debug(sprintf('Deleted %5s - Syslog Host/Facility Record(s)', db_affected_rows($syslog_cnn)));
	}

	// OPTIMIZE THE TABLES ONCE A DAY, JUST TO HELP CLEANUP
	if (date('G') == 0 && date('i') < 5) {
		syslog_debug('Optimizing Tables');

		if (!syslog_is_partitioned()) {
			syslog_db_execute("OPTIMIZE TABLE
				`$syslogdb_default`.`syslog_incoming`,
				`$syslogdb_default`.`syslog`,
				`$syslogdb_default`.`syslog_remove`,
				`$syslogdb_default`.`syslog_removed`,
				`$syslogdb_default`.`syslog_alert`");
		} else {
			syslog_db_execute("OPTIMIZE TABLE
				`$syslogdb_default`.`syslog_incoming`,
				`$syslogdb_default`.`syslog_remove`,
				`$syslogdb_default`.`syslog_alert`");
		}
	}
}

/**
 * Return a report's send time in seconds after midnight. Rows created with
 * the old '00:00' column default, and hand-written import XML, use HH:MM.
 *
 * @param mixed $timepart
 *
 * @return int
 */
function syslog_report_timepart_seconds($timepart): int {
	$timepart = trim((string) $timepart);

	if (preg_match('/^(\d{1,2}):(\d{2})$/', $timepart, $match)) {
		$seconds = (int) $match[1] * 3600 + (int) $match[2] * 60;
	} else {
		$seconds = (int) $timepart;
	}

	return max(0, min(86400, $seconds));
}

/**
 * syslog_process_reports - Processes all syslog reports scheduled to run
 *
 * @return array An array of total and sent reports
 */
function syslog_process_reports() {
	global $config, $syslogdb_default, $syslog_cnn, $forcer;

	include_once($config['base_path'] . '/lib/reports.php');

	syslog_debug('-------------------------------------------------------------------------------------');
	syslog_debug('Processing Reports...');
	syslog_debug('-------------------------------------------------------------------------------------');

	$report_tag = false;
	$theme      = false;
	$format_ok  = false;
	$from_email = read_config_option('settings_from_email');

	if ($from_email == '') {
		$from_email = 'Cacti@cacti.net';
	}

	$from_name  = read_config_option('settings_from_name');

	if ($from_name == '') {
		$from_name = 'Cacti Reporting';
	}

	$from = [$from_email, $from_name];

	if (read_config_option('syslog_html') == 'on') {
		$html      = true;
		$format_ok = reports_load_format_file(read_config_option('syslog_format_file'), $output, $report_tag, $theme);

		syslog_debug('Format/CSS ' . ($format_ok ? 'Ok' : 'Not Ok') . ' - Report Tag ' . ($report_tag ? 'included' : 'missing'));
	} else {
		$html = false;
	}

	// Lets run the reports
	$reports = syslog_db_fetch_assoc("SELECT *
		FROM `$syslogdb_default`.`syslog_reports`
		WHERE enabled = 'on'");

	$total_reports = cacti_sizeof($reports);
	$sent_reports  = 0;

	syslog_debug('We have ' . $total_reports . ' Reports in the database to check');

	if (cacti_sizeof($reports)) {
		$total_reports = cacti_sizeof($reports);

		foreach ($reports as $report) {
			syslog_debug('-------------------------------------------------------------------------------------');
			syslog_debug(sprintf('Processing    - %s', $report['name']));

			$base_start_time = syslog_report_timepart_seconds($report['timepart']);
			$last_run_time   = $report['lastsent'];
			$time_span       = $report['timespan'];
			$seconds_offset  = (int) read_config_option('cron_interval');

			$current_time = time();

			if (empty($last_run_time)) {
				$start = strtotime(date('Y-m-d 00:00', $current_time)) + $base_start_time;

				if ($current_time > $start) {
					// if timer expired within a polling interval, then poll
					if (($current_time - $seconds_offset) < $start) {
						$next_run_time = $start;
					} else {
						$next_run_time = $start + 3600 * 24;
					}
				} else {
					$next_run_time = $start;
				}
			} else {
				$next_run_time = strtotime(date('Y-m-d 00:00', $last_run_time)) + $base_start_time + $time_span;
			}

			$time_till_next_run = $next_run_time - $current_time;

			if ($time_till_next_run < 0 || $forcer) {
				syslog_debug('Next Send     - Now');
				syslog_debug('Creating Report...');

				$reptext = '';

				$params = [];
				$sql    = syslog_get_report_sql($report, $params);

				if ($sql != '') {
					// The database converts the times, as it does logtime (see syslog_db_time()).
					$sql .= ' AND logtime BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?)';
					$sql .= ' ORDER BY logtime DESC';
					$items = syslog_db_fetch_assoc_prepared($sql, array_merge($params, [$current_time - $time_span, $current_time]));

					syslog_debug('We have ' . cacti_sizeof($items) . ' items for the Report');

					$classes = ['even', 'odd'];

					if (cacti_sizeof($items)) {
						$i = 0;

						foreach ($items as $item) {
							$class = $classes[$i % 2];

							$reptext .= '<tr class="' . $class . '">
								<td class="host">' . html_escape($item['host']) . '</td>
								<td class="date">' . $item['logtime'] . '</td>
								<td class="message">' . html_escape($item['message']) . '</td>
							</tr>';

							$i++;
						}
					}

					if ($reptext != '') {
						$message = '';

						if (!$format_ok) {
							$message  = '<style type="text/css">';
							$message .= file_get_contents($config['base_path'] . '/plugins/syslog/css/syslog.css');
							$message .= '</style>';
						}

						$message .= '<h1>Cacti Syslog Report - ' . html_escape($report['name']) . '</h1>';
						$message .= '<hr>';
						$message .= '<p>' . nl2br(html_escape($report['body'])) . '</p>';
						$message .= '<hr>';

						$message .= '<table class="cactiTable">';

						$message .= '<tr class="header_row tableHeader">
							<th>' . __('Host', 'syslog') . '</th>
							<th>' . __('Date', 'syslog') . '</th>
							<th>' . __('Message', 'syslog') . '</th>
						</tr>';

						$message .= $reptext;

						$message .= '</table>';

						$smsalert  = '';

						if ($html) {
							if ($format_ok) {
								if ($report_tag) {
									$message = str_replace('<REPORT>', $message, $output);
								} else {
									$message = $output . $message . '</body></html>';
								}
							} else {
								$message = '<html><body>' . $message . '</body></html>';
							}
						}

						// Send to the report's notification list too, as alerts do, unless the list is disabled in thold.
						if ((int) ($report['notify'] ?? 0) > 0 && db_table_exists('plugin_notification_lists')) {
							$list            = (string) (syslog_notification_list((int) $report['notify'])['emails'] ?? '');
							$report['email'] = implode(', ', array_filter([trim((string) $report['email'], ' ,'), trim($list, ' ,')], static fn (string $part): bool => $part !== ''));
						}

						// The address may be NULL (an import without <email>); sending to it would end the poller run and disable the plugin.
						// Separators alone leave no address either, as for alerts.
						$to = trim((string) $report['email'], " \t\n\r\0\x0B,");

						if ($to === '') {
							cacti_log("SYSLOG WARNING: Report '" . $report['name'] . "' has no email address, so it was not sent", false, 'SYSLOG');
						} else {
							if (syslog_sendemail($to, $from, __esc('Event Report - %s', $report['name'], 'syslog'), $message, $smsalert)) {
								$sent_reports++;
							}
						}
					}

					// Record the run only once its query has succeeded, so a failure retries next poll.
					if ($items !== false) {
						syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_reports`
							SET lastsent = ?
							WHERE id = ?",
							[$current_time, $report['id']]);
					} else {
						cacti_log("SYSLOG ERROR: Report '" . $report['name'] . "' query failed; it will be retried on the next poll", false, 'SYSLOG');

						// A first run has no earlier send to schedule from, so date it
						// one period back; the next poll then finds it due again.
						if (empty($last_run_time)) {
							syslog_db_execute_prepared("UPDATE `$syslogdb_default`.`syslog_reports`
								SET lastsent = ?
								WHERE id = ?",
								[$current_time - $time_span, $report['id']]);
						}
					}
				}
			} else {
				syslog_debug('Next Send     - ' . date('Y-m-d H:i:s', $next_run_time));
			}
		}
	}

	return ['total_reports' => $total_reports, 'sent_reports' => $sent_reports];
}

/**
 * syslog_get_report_sql - Return the SQL syntax for the report query
 *
 * The match value is returned through $params for every type except a SQL
 * expression, which is the rule itself.
 *
 * @param array<string, mixed> $report The report to process, passed by reference
 * @param array<int, mixed>    $params Set to the bind values of the returned SQL
 * @param string               $source The table, or derived table, to read; the stored syslog table by default
 *
 * @return string The SQL, empty for an unknown report type or a filter that does not compile
 */
function syslog_get_report_sql(&$report, &$params = [], string $source = '') {
	global $syslogdb_default;

	$sql    = '';
	$params = [];
	$source = $source !== '' ? $source : "`$syslogdb_default`.`syslog`";

	if ($report['type'] == 'messageb') {
		$sql = "SELECT sl.*, sh.host
			FROM $source AS sl
			INNER JOIN `$syslogdb_default`.`syslog_hosts` AS sh
			ON sl.host_id = sh.host_id
			WHERE message LIKE ?";
		$params = [$report['message'] . '%'];
	}

	if ($report['type'] == 'messagec') {
		$sql = "SELECT sl.*, sh.host
			FROM $source AS sl
			INNER JOIN `$syslogdb_default`.`syslog_hosts` AS sh
			ON sl.host_id = sh.host_id
			WHERE message LIKE ?";
		$params = ['%' . $report['message'] . '%'];
	}

	if ($report['type'] == 'messagee') {
		$sql = "SELECT sl.*, sh.host
			FROM $source AS sl
			INNER JOIN `$syslogdb_default`.`syslog_hosts` AS sh
			ON sl.host_id = sh.host_id
			WHERE message LIKE ?";
		$params = ['%' . $report['message']];
	}

	if ($report['type'] == 'host') {
		$sql = "SELECT sl.*, sh.host
			FROM $source AS sl
			INNER JOIN `$syslogdb_default`.`syslog_hosts` AS sh
			ON sl.host_id = sh.host_id
			WHERE sh.host = ?";
		$params = [$report['message']];
	}

	if ($report['type'] == 'facility') {
		$sql = "SELECT sl.*, sf.facility
			FROM $source AS sl
			INNER JOIN `$syslogdb_default`.`syslog_facilities` AS sf
			ON sl.facility_id = sf.facility_id
			WHERE sf.facility = ?";
		$params = [$report['message']];
	}

	if ($report['type'] == 'program') {
		$sql = "SELECT sl.*, sp.program
			FROM $source AS sl
			INNER JOIN `$syslogdb_default`.`syslog_programs` AS sp
			ON sl.program_id = sp.program_id
			WHERE sp.program = ?";
		$params = [$report['message']];
	}

	if ($report['type'] == 'filter') {
		// The stored table keeps host and program ids; the compiler resolves names to ids.
		$compiled = syslog_get_removal_rule_sql($report, 'syslog', 'sl.', false);

		if (cacti_sizeof($compiled)) {
			$sql = "SELECT sl.*, sh.host, sp.program
				FROM $source AS sl
				LEFT JOIN `$syslogdb_default`.`syslog_hosts` AS sh
				ON sl.host_id = sh.host_id
				LEFT JOIN `$syslogdb_default`.`syslog_programs` AS sp
				ON sl.program_id = sp.program_id
				" . $compiled['sql'];
			$params = $compiled['params'];
		}
	}

	if ($report['type'] == 'sql') {
		// Hand written expressions may qualify columns with the table name. The
		// names are resolved in the select list, not joined, so unqualified
		// columns such as host_id in the expression stay unambiguous.
		$sql = "SELECT syslog.*,
			(SELECT sh.host FROM `$syslogdb_default`.`syslog_hosts` AS sh WHERE sh.host_id = syslog.host_id) AS host,
			(SELECT sp.program FROM `$syslogdb_default`.`syslog_programs` AS sp WHERE sp.program_id = syslog.program_id) AS program
			FROM $source AS syslog
			WHERE (" . $report['message'] . ')';
	}

	return $sql;
}

/**
 * syslog_report_preview - Run a read-only preview of a report rule against the
 * most recent stored messages, using the same query the report sends.
 *
 * @param array<string, mixed> $rule The report attributes: 'type' and 'message'.
 * @param int                  $rows Maximum number of matching messages to return.
 *
 * @return array{error: string, count: int, rows: array<int, array<string, string>>, notice?: string}
 *         The bounded preview result, or an error message.
 */
function syslog_report_preview(array $rule, int $rows): array {
	global $syslogdb_default;

	$limit  = SYSLOG_RULE_PREVIEW_HISTORY_ROWS;
	$params = [];
	$sql    = syslog_get_report_sql($rule, $params, "(SELECT * FROM `$syslogdb_default`.`syslog` ORDER BY seq DESC LIMIT $limit)");

	if ($sql === '') {
		$error = isset($GLOBALS['syslog_rule_filter_error']) && $GLOBALS['syslog_rule_filter_error'] !== ''
			? (string) $GLOBALS['syslog_rule_filter_error']
			: __('The rule did not compile to a query.', 'syslog');

		return ['error' => $error, 'count' => 0, 'rows' => []];
	}

	$count = syslog_db_fetch_cell_prepared("SELECT COUNT(*) FROM ($sql) AS preview", $params);

	if (!is_numeric($count)) {
		return ['error' => __('The preview query could not be evaluated.', 'syslog'), 'count' => 0, 'rows' => []];
	}

	// Legacy match types select only some of the names, so resolve both here.
	$sample = syslog_db_fetch_assoc_prepared("SELECT preview.*,
		(SELECT sh.host FROM `$syslogdb_default`.`syslog_hosts` AS sh WHERE sh.host_id = preview.host_id LIMIT 1) AS preview_host,
		(SELECT sp.program FROM `$syslogdb_default`.`syslog_programs` AS sp WHERE sp.program_id = preview.program_id LIMIT 1) AS preview_program
		FROM ($sql) AS preview ORDER BY logtime DESC LIMIT $rows", $params);

	if (!is_array($sample)) {
		return ['error' => __('The preview sample could not be read.', 'syslog'), 'count' => (int) $count, 'rows' => []];
	}

	$out = [];

	foreach ($sample as $record) {
		$out[] = [
			'seq'     => (string) ($record['seq'] ?? ''),
			'logtime' => (string) ($record['logtime'] ?? ''),
			'host'    => (string) (($record['host'] ?? '') !== '' ? $record['host'] : ($record['preview_host'] ?? '')),
			'program' => (string) (($record['program'] ?? '') !== '' ? $record['program'] : ($record['preview_program'] ?? '')),
			'message' => (string) ($record['message'] ?? '')
		];
	}

	return [
		'error'  => '',
		'count'  => (int) $count,
		'rows'   => $out,
		'notice' => __('Report previews search the most recent %d stored messages; the report itself covers its whole time window. Testing does not send email.', $limit, 'syslog')
	];
}

/**
 * generate a Cacti log message and save settings in the settings table for use
 * by various graph templates
 *
 * @param float $start_time The start time of the polling process
 * @param int   $deleted    The number of syslog messages deleted
 * @param int   $incoming   The number of syslog incoming messages
 * @param int   $removed    The number of syslog messages removed
 * @param int   $xferred    The number of syslog messages transferred
 * @param int   $alerts     The number of alerts processed
 * @param int   $alarms     The number of alerts triggered
 * @param int   $reports    The number of reports sent
 *
 * @return void
 */
function syslog_process_log(float $start_time, $deleted, $incoming, $removed, $xferred, $alerts, $alarms, $reports): void {
	global $database_default, $debug;

	// record the end time
	$end_time = microtime(true);

	$stats =
		' Time:' . round($end_time - $start_time,2) .
		' Deletes:' . $deleted .
		' Incoming:' . $incoming .
		' Removes:' . $removed .
		' XFers:' . $xferred .
		' Alerts:' . $alerts .
		' Alarms:' . $alarms .
		' Reports:' . $reports;

	cacti_log('SYSLOG STATS:' . $stats, false, 'SYSTEM');

	syslog_debug('-------------------------------------------------------------------------------------');

	if ($debug) {
		syslog_debug($stats);
	} else {
		print date('H:m:s') . ' SYSLOG NOTE: ' . $stats . PHP_EOL;
	}

	set_config_option('syslog_stats',
		'time:' . round($end_time - $start_time,2) .
		' deletes:' . $deleted .
		' incoming:' . $incoming .
		' removes:' . $removed .
		' xfers:' . $xferred .
		' alerts:' . $alerts .
		' alarms:' . $alarms .
		' reports:' . $reports
	);
}

/**
 * syslog_log_child_statistics - log the statistics of a completed worker
 * child process following the boost poller's per child stats format.
 *
 * The master's aggregate 'SYSLOG STATS' line only shows the cycle total,
 * so under parallel processing this per process line attributes the work
 * to each worker, mirroring 'BOOST STATS: Time:... ProcessNumber:N ...'.
 *
 * @param float $start    The child process start time from microtime()
 * @param int   $child    The child process number
 * @param int   $moved    The records the child transferred
 * @param int   $resolved The hostnames the child resolved
 *
 * @return void
 */
function syslog_log_child_statistics($start, $child, $moved, $resolved) {
	$end = microtime(true);

	$cacti_stats = sprintf(
		'Time:%01.2f ' .
		'ProcessNumber:%s ' .
		'Records:%s ' .
		'Resolved:%s',
		round($end - $start, 2),
		$child,
		$moved,
		$resolved
	);

	cacti_log('SYSLOG STATS: ' . $cacti_stats, false, 'SYSTEM');
}

/**
 * syslog_init_variables - initialize key variables on first pass of a run
 * of the syslog plugin.  This function should not have to run more than
 * once during the syslog plugins lifecycle.
 *
 * @return void
 */
function syslog_init_variables() {
	$syslog_retention = read_config_option('syslog_retention');
	$alert_retention  = read_config_option('syslog_alert_retention');
	$ahead_days       = read_config_option('syslog_partition_ahead_days');

	if ($syslog_retention == '' || $syslog_retention < 0 || $syslog_retention > 365) {
		set_config_option('syslog_retention', '30');
	}

	if ($alert_retention == '' || $alert_retention < 0 || $alert_retention > 365) {
		set_config_option('syslog_alert_retention', '30');
	}

	if ($ahead_days == '' || !is_numeric($ahead_days) || $ahead_days < 1 || $ahead_days > 7) {
		set_config_option('syslog_partition_ahead_days', '3');
	}

	if (substr((string) read_config_option('base_url'), 0, 4) != 'http') {
		if (read_config_option('force_https') == 'on') {
			$prefix = 'https://';
		} else {
			$prefix = 'http://';
		}

		set_config_option('base_url', $prefix . read_config_option('base_url'));
	}
}

/**
 * alert_setup_environment - set's up the environment for a syslog alert
 *
 * @param array<string, mixed> $alert    The alert definition
 * @param array<string, mixed> $results  The matched syslog result row
 * @param array<int, string>   $hostlist The list of hosts that match for the alert
 * @param string               $hostname The hostname in the case of a host level alert
 *
 * @return void
 */
function alert_setup_environment(&$alert, $results, $hostlist = [], $hostname = '') {
	global $severities, $syslog_levels, $syslog_facilities;

	putenv('ALERT_ALERTID=' . cacti_escapeshellarg($alert['id']));
	putenv('ALERT_NAME=' . cacti_escapeshellarg(clean_up_name($alert['name'])));
	putenv('ALERT_MESSAGE=' . cacti_escapeshellarg($alert['message']));

	putenv('ALERT_SEVERITY=' . cacti_escapeshellarg($alert['severity']));
	putenv('ALERT_SEVERITY_TEXT=' . cacti_escapeshellarg($severities[$alert['severity']]));

	putenv('ALERT_PRIORITY=' . cacti_escapeshellarg($syslog_levels[$results['priority_id']]));
	putenv('ALERT_FACILITY=' . cacti_escapeshellarg($syslog_facilities[$results['facility_id']]));

	putenv('ALERT_HOSTLIST=' . cacti_escapeshellarg(implode(',', $hostlist)));
	putenv('ALERT_HOSTNAME=' . cacti_escapeshellarg($hostname));

	putenv('ALERT_MESSAGES=' . cacti_escapeshellarg(trim(str_replace("\0", ' ', $results['message']))));
}

/**
 * alert_replace_variables - add command line parameter to the syslog command
 *   or ticket opening script
 *
 * @param array<string, mixed> $alert    The alert definition
 * @param array<string, mixed> $results  The matched syslog result row
 * @param string               $hostname The hostname in the case of a host level alert
 *
 * @return string The command and it'a arguments escaped
 */
function alert_replace_variables($alert, $results, $hostname = '') {
	global $severities, $syslog_levels, $syslog_facilities;

	// One pass: a substituted value that contains another token must not be
	// expanded again, or the later value lands inside the earlier quotes.
	return strtr((string) $alert['command'], [
		'<ALERTID>'  => cacti_escapeshellarg($alert['id']),
		'<HOSTNAME>' => cacti_escapeshellarg($hostname),
		'<PRIORITY>' => cacti_escapeshellarg($syslog_levels[$results['priority_id']]),
		'<FACILITY>' => cacti_escapeshellarg($syslog_facilities[$results['facility_id']]),
		'<MESSAGE>'  => cacti_escapeshellarg($results['message']),
		'<SEVERITY>' => cacti_escapeshellarg($severities[$alert['severity']])
	]);
}

/**
 * Preserve a bounded set of rendered group filters for subsequent detail requests.
 *
 * @param array  $messages       The displayed group summaries.
 * @param string $sql_where      The compiled search and date-range predicates.
 * @param int    $trim           The displayed message trim setting.
 * @param array  $recommendations Recommendation availability keyed by summary row.
 *
 * @return string The opaque, session-owned filter context.
 */
function syslog_group_context(array $messages, string $sql_where, int $trim, array $recommendations): string {
	$groups = [];

	foreach ($messages as $key => $message) {
		if (($message['occurrence_count'] ?? 0) > 1) {
			$groups[$key] = [
				'source' => $message['mtype'],
				'id' => $message['latest_seq'],
				'logtime' => $message['logtime'],
				'available' => $recommendations[$key]
			];
		}
	}

	$token = bin2hex(random_bytes(16));
	$_SESSION['syslog_group_contexts'][$token] = ['where' => $sql_where, 'trim' => $trim, 'groups' => $groups];
	$_SESSION['syslog_group_contexts'] = array_slice($_SESSION['syslog_group_contexts'], -5, null, true);

	return $token;
}

/**
 * Fetch one bounded page of a group's messages within the active search predicates.
 *
 * @param array  $group      The grouped message row.
 * @param string $sql_where  The compiled message search clause.
 * @param string $breach_sql The compiled threshold-breach expression.
 * @param int    $offset     The zero-based detail-page offset.
 *
 * @return array|false The matching rows, or false on a database error.
 */
function syslog_group_detail_messages(array $group, string $sql_where, string $breach_sql, int $offset = 0): array|false {
	global $syslogdb_default;

	$group_where = $sql_where === '' ? 'WHERE ' : 'WHERE (' . substr($sql_where, 6) . ') AND ';
	$digest = syslog_message_digest_ready();
	$group_where .= 'syslog.host_id = ? AND syslog.program_id = ? AND syslog.facility_id = ? AND syslog.priority_id = ? AND ' .
		($digest ? "IF(syslog.message_digest = '', MD5(syslog.message), syslog.message_digest) = MD5(?)" : 'syslog.message = ?');
	$params = [$group['host_id'], $group['program_id'], $group['facility_id'], $group['priority_id'], $group['message']];

	return syslog_db_fetch_assoc_prepared("SELECT syslog.seq, syslog.logtime, syslog.message, $breach_sql AS threshold_breached,
		(SELECT host FROM `$syslogdb_default`.`syslog_hosts` AS sh WHERE sh.host_id = syslog.host_id) AS host,
		syslog_programs.program,
		(SELECT facility FROM `$syslogdb_default`.`syslog_facilities` AS sf WHERE sf.facility_id = syslog.facility_id) AS facility,
		(SELECT priority FROM `$syslogdb_default`.`syslog_priorities` AS sp WHERE sp.priority_id = syslog.priority_id) AS priority
		FROM `$syslogdb_default`.`" . (($group['mtype'] === 'main') ? 'syslog' : 'syslog_removed') . "` AS syslog
		LEFT JOIN `$syslogdb_default`.`syslog_programs` AS syslog_programs ON syslog.program_id = syslog_programs.program_id
		$group_where
		ORDER BY syslog.logtime DESC, syslog.seq DESC
		LIMIT 51 OFFSET " . $offset, $params);
}

/**
 * Resolve a detail page exclusively from its server-owned filter context.
 *
 * @param string $token  The rendered view's context token.
 * @param string $group  The rendered summary index.
 * @param string $offset The zero-based page offset.
 *
 * @return array The bounded page or an explicit error.
 */
function syslog_group_details_page(string $token, string $group, string $offset = '0'): array {
	global $syslogdb_default;

	$context = $_SESSION['syslog_group_contexts'][$token] ?? null;

	if (!$context || !isset($context['groups'][$group]) || !ctype_digit($offset)
		|| filter_var($offset, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => PHP_INT_MAX - 51]]) === false) {
		return ['error' => __('Grouped results are unavailable or expired. Refresh the results and try again.', 'syslog')];
	}

	$anchor = $context['groups'][$group];
	$table = $anchor['source'] === 'main' ? 'syslog' : 'syslog_removed';
	$where = $context['where'] === '' ? 'WHERE ' : 'WHERE (' . substr($context['where'], 6) . ') AND ';
	$record = syslog_db_fetch_row_prepared("SELECT syslog.host_id, syslog.program_id, syslog.facility_id, syslog.priority_id, syslog.message
		FROM `$syslogdb_default`.`$table` AS syslog
		$where syslog.seq = ? AND syslog.logtime = ?
		LIMIT 1", [$anchor['id'], $anchor['logtime']]);

	if ($record === false) {
		return ['error' => __('Group messages could not be loaded.', 'syslog')];
	}

	if (!$record) {
		return ['error' => __('Grouped results are unavailable or expired. Refresh the results and try again.', 'syslog')];
	}

	$record['mtype'] = $anchor['source'];
	$messages = syslog_group_detail_messages($record, $context['where'], syslog_message_breach_sql(), (int) $offset);

	if ($messages === false) {
		return ['error' => __('Group messages could not be loaded.', 'syslog')];
	}

	return [
		'rows' => array_slice($messages, 0, 50),
		'more' => cacti_sizeof($messages) > 50,
		'source' => $anchor['source'],
		'available' => $anchor['available'],
		'trim' => $context['trim']
	];
}

/**
 * Render a bounded page of group members using the normal message controls.
 *
 * @param array  $messages  The detail-page records.
 * @param string $source    The stored or removed table name.
 * @param int    $trim      The message trim setting.
 * @param bool   $available Whether the group has a recommendation.
 *
 * @return string The escaped detail row HTML.
 */
function syslog_group_detail_rows(array $messages, string $source, int $trim, bool $available): string {
	ob_start();

	foreach ($messages as $message) {
		print "<tr class='tableRow syslogRow syslogRowOpen syslogGroupMember'>";
		form_selectable_cell(html_escape($message['logtime']), $message['seq'], '', 'left');
		print "<td class='nowrap left'>" . syslog_value_filter_button($message['host'] ?? '', 'host') . '</td>';
		print "<td class='nowrap left'>" . syslog_value_filter_button($message['program'] ?? '', 'program') . '</td>';
		form_selectable_cell(syslog_recommendation_indicator($available), $message['seq'], '20px', 'center syslogRecommendation');
		form_selectable_cell(syslog_message_button($message['message'], $message['host'] ?? '', $message['program'] ?? '', $message['facility'] ?? '', $message['priority'] ?? '', $message['logtime'], $message['seq'], $source, $trim), $message['seq'], '', 'left syslogMessage');
		form_selectable_cell(syslog_metadata_label($message['facility'] ?? '', 'facility'), $message['seq'], '', 'left');
		print "<td class='nowrap left'>" . syslog_value_filter_button($message['priority'] ?? '', 'priority') . '</td>';
		form_selectable_cell(!empty($message['threshold_breached']) ? __('Yes', 'syslog') : __('No', 'syslog'), $message['seq'], '1%', 'center');
		form_selectable_cell('', $message['seq'], '', 'right');
		print '</tr>';
	}

	return ob_get_clean();
}

/**
 * Render untrusted log text as an accessible details trigger.
 *
 * @param string     $message  The log message text.
 * @param string     $device   The device (host) name.
 * @param string     $program  The program name.
 * @param string     $facility The facility name.
 * @param string     $severity The severity (priority) text.
 * @param string     $received The logtime of the record.
 * @param int|string $id       The sequence id of the record, 0 when unknown.
 * @param string     $source   The table the record came from.
 *
 * @return string The details trigger button HTML.
 */
function syslog_message_button($message, $device, $program, $facility, $severity, $received, $id = 0, $source = '', int $trim = 0): string {
	$details            = compact('device', 'program', 'facility', 'severity', 'received');
	$details['message'] = (string) $message;
	$details['rules']   = syslog_message_rule_links($id, $source, $received, $device);

	// The flyout asks the server for the full record by table and sequence id.
	if (in_array($source, SYSLOG_MESSAGE_DETAIL_SOURCES, true) && ctype_digit((string) $id) && (int) $id > 0) {
		$details['id']     = (string) $id;
		$details['source'] = $source;
	}

	// The details keep the complete message whatever the row shows.
	$class = 'syslogMessageOpen' . ($trim < 0 ? ' syslogMessageWrap' : '');

	return '<button type="button" class="' . $class . '" aria-controls="syslog_message_details" aria-expanded="false" data-message="' .
		html_escape(json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE)) . '">' . html_escape(syslog_trim_message($details['message'], $trim)) . '</button>';
}

/**
 * The message Trim choices of the log view: fit the column with an ellipsis
 * (0), show all text wrapped (-1), or cut after a number of characters.
 *
 * @return array<int, string> Trim values and labels.
 */
function syslog_trim_options(): array {
	$options = [0 => __('Fit Column', 'syslog'), -1 => __('All Text', 'syslog')];

	foreach ([30, 50, 75, 100, 150, 300] as $chars) {
		$options[$chars] = __('%d Chars', $chars, 'syslog');
	}

	return $options;
}

/**
 * Cut a message after the chosen number of characters for display.
 *
 * @param string $message The message text.
 * @param int    $trim    The Trim value; 0 and below keep the whole text.
 *
 * @return string The text to show in the row.
 */
function syslog_trim_message(string $message, int $trim): string {
	if ($trim <= 0 || mb_strlen($message, 'UTF-8') <= $trim) {
		return $message;
	}

	return rtrim(mb_substr($message, 0, $trim, 'UTF-8')) . '…';
}

/**
 * The tables the message details flyout can read a record from, keyed as the
 * log view's mtype column names them: stored ('main') and removed ('remove')
 * messages, and the alert log ('alert').
 */
define('SYSLOG_MESSAGE_DETAIL_SOURCES', ['main', 'remove', 'alert']);

/**
 * syslog_message_details - Look up one syslog record for the message details
 * flyout, with the recommendations that match its message.
 *
 * @param string     $source  'main' (syslog), 'remove' (syslog_removed) or 'alert' (syslog_logs).
 * @param int|string $id      The sequence id of the record.
 * @param string     $logtime Optional logtime of the record, which lets partitioned tables prune.
 *
 * @return array<string, mixed> 'found' false for an unknown source, id or record; otherwise the
 *                              record, rule editor links and matching recommendations.
 */
function syslog_message_details(string $source, $id, string $logtime = ''): array {
	global $syslogdb_default;

	if (!in_array($source, SYSLOG_MESSAGE_DETAIL_SOURCES, true) || !ctype_digit((string) $id) || (int) $id < 1) {
		return ['found' => false];
	}

	$params = [(int) $id];

	if ($source === 'alert') {
		$row = syslog_db_fetch_row_prepared("SELECT l.seq, l.logtime, l.logmsg AS message, l.host, l.count,
			sp.program, sf.facility, spr.priority, sa.name AS alert
			FROM `$syslogdb_default`.`syslog_logs` AS l
			LEFT JOIN `$syslogdb_default`.`syslog_programs` AS sp ON sp.program_id = l.program_id
			LEFT JOIN `$syslogdb_default`.`syslog_facilities` AS sf ON sf.facility_id = l.facility_id
			LEFT JOIN `$syslogdb_default`.`syslog_priorities` AS spr ON spr.priority_id = l.priority_id
			LEFT JOIN `$syslogdb_default`.`syslog_alert` AS sa ON sa.id = l.alert_id
			WHERE l.seq = ?
			LIMIT 1", $params);
	} else {
		$table = $source === 'main' ? 'syslog' : 'syslog_removed';
		$where = 's.seq = ?';

		if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/', $logtime)) {
			$where   .= ' AND s.logtime = ?';
			$params[] = $logtime;
		}

		$row = syslog_db_fetch_row_prepared("SELECT s.seq, s.logtime, s.message, s.threshold_breached,
			sh.host, sp.program, sf.facility, spr.priority
			FROM `$syslogdb_default`.`$table` AS s
			LEFT JOIN `$syslogdb_default`.`syslog_hosts` AS sh ON sh.host_id = s.host_id
			LEFT JOIN `$syslogdb_default`.`syslog_programs` AS sp ON sp.program_id = s.program_id
			LEFT JOIN `$syslogdb_default`.`syslog_facilities` AS sf ON sf.facility_id = s.facility_id
			LEFT JOIN `$syslogdb_default`.`syslog_priorities` AS spr ON spr.priority_id = s.priority_id
			WHERE $where
			LIMIT 1", $params);
	}

	if (!is_array($row) || !cacti_sizeof($row)) {
		return ['found' => false];
	}

	$record = [
		'id'       => (string) $row['seq'],
		'source'   => $source,
		'received' => (string) $row['logtime'],
		'device'   => (string) ($row['host'] ?? ''),
		'program'  => (string) ($row['program'] ?? ''),
		'facility' => (string) ($row['facility'] ?? ''),
		'severity' => (string) ($row['priority'] ?? ''),
		'message'  => (string) $row['message'],
		'breached' => !empty($row['threshold_breached']),
		'alert'    => (string) ($row['alert'] ?? ''),
		'count'    => isset($row['count']) ? (int) $row['count'] : null
	];

	$recommendations = [];

	if (function_exists('syslog_recommendations_lookup')) {
		$recommendations = syslog_recommendations_format(syslog_recommendations_lookup($record['message'], 3, $record['device'], $record['program']));
	}

	return [
		'found'           => true,
		'record'          => $record,
		'rules'           => syslog_message_rule_links($record['id'], $source, $record['received'], $record['device']),
		'recommendations' => $recommendations
	];
}

/**
 * Reset out-of-range rows/page request values to their defaults, so that
 * rows=0 cannot divide by zero in html_nav_bar() and a negative rows or
 * page cannot build a negative SQL LIMIT. Call after validate_store_request_vars().
 *
 * @return void
 */
function syslog_clamp_paging(): void {
	$rows = (int) get_request_var('rows');

	if ($rows === 0 || $rows < -2) {
		set_request_var('rows', '-1');
	}

	if ((int) get_request_var('page') < 1) {
		set_request_var('page', '1');
	}
}

/**
 * Whether the log views skip counting every matching record, which can be
 * very expensive on large installations.
 *
 * @return bool True when the Skip Total Row Count setting is on.
 */
function syslog_row_count_disabled(): bool {
	return read_config_option('syslog_skip_row_count') == 'on';
}

/**
 * syslog_uncounted_page - Page through records without a total row count.
 *
 * The query fetched one row more than a page holds, so a surplus row shows
 * that a further page exists. The surplus row is dropped from $records, and
 * the returned total and page_count drive Cacti's html_nav_bar(): it offers
 * Next only while the total reaches a full page, and a first page that holds
 * everything still reports its exact count.
 *
 * @param array<int, mixed> $records The fetched records, trimmed to one page.
 * @param int               $rows    The records shown per page.
 * @param int               $page    The current page, starting at 1.
 *
 * @return array{total: int, page_count: bool} The html_nav_bar() total and page_count arguments.
 */
function syslog_uncounted_page(array &$records, int $rows, int $page): array {
	$more = cacti_sizeof($records) > $rows;

	if ($more) {
		$records = array_slice($records, 0, $rows);
	}

	$shown = cacti_sizeof($records);

	if ($page <= 1 && !$more) {
		return ['total' => $shown, 'page_count' => true];
	}

	return ['total' => $more ? $rows : min($shown, $rows - 1), 'page_count' => false];
}

/**
 * The JSON document the message details flyout requests through
 * syslog.php?action=message_details.
 *
 * @param string     $source  The table of the record; see syslog_message_details().
 * @param int|string $id      The sequence id of the record.
 * @param string     $logtime Optional logtime of the record.
 *
 * @return string The JSON document, with the localized recommendation labels.
 */
function syslog_message_details_json(string $source, $id, string $logtime = ''): string {
	$details = syslog_message_details($source, $id, $logtime);

	if (function_exists('syslog_recommendations_labels')) {
		$details['labels'] = syslog_recommendations_labels();
	}

	return (string) json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Only main-table records can seed the existing rule editors.
 *
 * @param int|string $id       The sequence id of the record.
 * @param string     $source   The table the record came from.
 * @param string     $received The logtime of the record.
 * @param mixed      $host
 *
 * @return array<string, string> Map of action name to rule editor URL.
 */
function syslog_message_rule_links($id, $source, $received, $host = ''): array {
	$links = [];

	if ($source !== 'main' || !ctype_digit((string) $id) || (int) $id < 1) {
		return $links;
	}

	$query = http_build_query(['id' => $id, 'action' => 'newedit', 'type' => '0', 'date' => $received]);

	if (syslog_realm_allowed('Rule Viewer') && syslog_allow_rule_edits()) {
		foreach (['alarm' => 'syslog_alerts.php', 'removal' => 'syslog_removal.php'] as $action => $page) {
			$links[$action] = $page . '?' . $query;
		}
	}

	if ($host !== '' && syslog_allow_rule_edits()) {
		$links['device'] = 'syslog_device_rules.php?' . http_build_query(['action' => 'edit', 'host' => $host]);
	}

	return $links;
}

/**
 * Dates nested in authored groups must not gain a second implicit time range.
 *
 * @param array<int|string, mixed>|null $tree The parsed search tree.
 *
 * @return bool True when the tree contains a logtime predicate.
 */
function syslog_search_has_time($tree): bool {
	if (!is_array($tree) || !isset($tree[0])) {
		return false;
	}

	if ($tree[0] === 'predicate') {
		return ($tree[1] ?? null) === 'logtime';
	}

	if ($tree[0] === 'NOT') {
		return syslog_search_has_time(is_array($tree[1] ?? null) ? $tree[1] : null);
	}

	if ($tree[0] === 'AND' || $tree[0] === 'OR') {
		return syslog_search_has_time(is_array($tree[1] ?? null) ? $tree[1] : null)
			|| syslog_search_has_time(is_array($tree[2] ?? null) ? $tree[2] : null);
	}

	return false;
}
