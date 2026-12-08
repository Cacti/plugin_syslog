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

// Terminal progress for long-running schema work. Silent unless a CLI script
// turns it on, so web requests and the poller never print anything.

/** Row estimate at which a schema statement is reported as potentially slow. */
const SYSLOG_SCHEMA_PROGRESS_LARGE_ROWS = 10000;

/** Turn terminal progress output on or off for this process. */
function syslog_schema_progress_enable(bool $enabled = true): void {
	$GLOBALS['syslog_schema_progress'] = $enabled;
}

/** Whether terminal progress output is on for this process. */
function syslog_schema_progress_enabled(): bool {
	return !empty($GLOBALS['syslog_schema_progress']);
}

/** Print one timestamped progress line and flush it to the terminal at once. */
function syslog_schema_progress(string $message): void {
	if (!syslog_schema_progress_enabled()) {
		return;
	}

	print '[' . date('H:i:s') . '] ' . $message . PHP_EOL;

	if (ob_get_level() > 0) {
		@ob_flush();
	}

	flush();
}

/** Format an elapsed time as seconds, or minutes and seconds past one minute. */
function syslog_schema_progress_elapsed(float $seconds): string {
	if ($seconds < 60) {
		return sprintf('%.1fs', $seconds);
	}

	$seconds = (int) round($seconds);

	return sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60);
}

/**
 * Run a unit of schema work between a start line and a done or failed line.
 *
 * @template T
 *
 * @param string     $label The step being performed.
 * @param callable():T $work  The work to run.
 * @param string     $table A table the work may rewrite, warned about when it is large.
 *
 * @return T The work's result, unchanged.
 */
function syslog_schema_progress_step(string $label, callable $work, string $table = '') {
	if (!syslog_schema_progress_enabled()) {
		return $work();
	}

	syslog_schema_progress($label . ' ...');

	if ($table !== '') {
		syslog_schema_progress_table_size($table);
	}

	$start  = microtime(true);
	$result = $work();
	$status = $result === false ? 'FAILED after ' : 'done in ';

	syslog_schema_progress('  ' . $status . syslog_schema_progress_elapsed(microtime(true) - $start));

	return $result;
}

/**
 * Label a table create, or a structure check that adds or alters what differs.
 *
 * A check names the columns it covers, so separate checks of one table, such
 * as two migrations each adding columns to syslog_alert, can be told apart.
 *
 * @param string               $table  The table.
 * @param array<string, mixed> $data   The Cacti table definition.
 * @param bool                 $exists Whether the table already exists.
 */
function syslog_schema_progress_table_label(string $table, array $data, bool $exists): string {
	if (!$exists) {
		return 'Creating table: ' . $table;
	}

	$columns = array_column((array) ($data['columns'] ?? []), 'name');

	if (count($columns) > 4) {
		$columns = array_merge(array_slice($columns, 0, 3), [sprintf('%d more columns', count($columns) - 3)]);
	}

	return 'Checking table structure: ' . $table . ($columns ? ' (' . implode(', ', $columns) . ')' : '');
}

/**
 * Describe a schema-changing statement for the terminal, or null for other SQL.
 *
 * @return array{summary:string,table:string}|null
 */
function syslog_schema_progress_describe_sql(string $sql): ?array {
	$flat = trim((string) preg_replace('/\s+/', ' ', $sql));

	if (!preg_match('/^(ALTER|CREATE|DROP|RENAME|OPTIMIZE|TRUNCATE)\b/i', $flat)) {
		return null;
	}

	$table = '';

	if (preg_match('/^(?:ALTER|OPTIMIZE)\s+TABLE\s+(?:`?\w+`?\.)?`?(\w+)`?/i', $flat, $match)) {
		$table = $match[1];
	}

	$summary = strlen($flat) > 120 ? substr($flat, 0, 114) . ' [...]' : $flat;

	return ['summary' => $summary, 'table' => $table];
}

/**
 * Run a SQL statement, reporting it on the terminal when it changes the schema.
 *
 * ALTER and OPTIMIZE statements also report the table's estimated row count,
 * because on a large table they can run for a long time without other output.
 *
 * @param string          $sql  The statement about to run.
 * @param callable():bool $work Runs the statement.
 *
 * @return bool The statement's result.
 */
function syslog_schema_progress_sql(string $sql, callable $work): bool {
	if (!syslog_schema_progress_enabled()) {
		return $work();
	}

	$described = syslog_schema_progress_describe_sql($sql);

	if ($described === null) {
		return $work();
	}

	syslog_schema_progress('Running: ' . $described['summary'] . ' ...');

	if ($described['table'] !== '') {
		syslog_schema_progress_table_size($described['table']);
	}

	$start  = microtime(true);
	$result = $work();

	$status = $result ? 'done in ' : 'FAILED after ';

	syslog_schema_progress('  ' . $status . syslog_schema_progress_elapsed(microtime(true) - $start));

	return $result;
}

/**
 * Record the outcome of a CLI schema upgrade, so the Upgrade Advisor can show it.
 *
 * The plugin version is only stored once an upgrade passes its final table
 * audit, so a failed upgrade leaves no other trace a later page load can read.
 *
 * @param string $status  'running', 'failed' or 'complete'.
 * @param string $version The plugin version being upgraded to.
 * @param string $detail  Why the upgrade failed: 'connect', 'busy', 'migrations' or 'audit'; empty otherwise.
 */
function syslog_schema_upgrade_result_record(string $status, string $version, string $detail = ''): void {
	set_config_option('syslog_schema_upgrade_result', json_encode(['status' => $status, 'version' => $version, 'detail' => $detail, 'time' => time()]));
}

/**
 * The outcome of the last CLI schema upgrade to $version.
 *
 * A run still recorded as running whose process is gone, for example one that
 * hit a fatal error or was killed, is reported as failed with detail 'interrupted'.
 *
 * @param string $version The plugin version being upgraded to.
 * @param bool   $running Whether a schema upgrade process is still registered.
 *
 * @return array{status:string,version:string,detail:string,time:int}|null Null when no run to $version is recorded.
 */
function syslog_schema_upgrade_result(string $version, bool $running): ?array {
	$result = json_decode((string) read_config_option('syslog_schema_upgrade_result', true), true);

	if (!is_array($result) || ($result['version'] ?? '') !== $version || !isset($result['status'])) {
		return null;
	}

	$result += ['detail' => '', 'time' => 0];

	if ($result['status'] === 'running' && !$running) {
		$result = array_merge($result, ['status' => 'failed', 'detail' => 'interrupted']);
	}

	return $result;
}

/** Warn before a statement rewrites a table holding many rows. */
function syslog_schema_progress_table_size(string $table): void {
	global $syslogdb_default;

	// Each statement stays on one line: the child processes that test this file
	// report coverage per line, which multi-line statements would split.
	$sql  = 'SELECT TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?';
	$rows = syslog_db_fetch_cell_prepared($sql, [$syslogdb_default, $table], '', false);

	if (is_numeric($rows) && (int) $rows >= SYSLOG_SCHEMA_PROGRESS_LARGE_ROWS) {
		$warning = '  Table %s holds about %s rows; this step can take a long time. It is still working while no new line appears; SHOW FULL PROCESSLIST shows the running statement.';

		syslog_schema_progress(sprintf($warning, $table, number_format((int) $rows)));
	}
}
