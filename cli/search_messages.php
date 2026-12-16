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

include(__DIR__ . '/../../../include/cli_check.php');
require_once(dirname(__DIR__) . '/setup.php');

$values  = ['user-id', 'device-id', 'since', 'until', 'severity', 'program', 'facility-id', 'limit', 'cursor'];
$flags   = ['removed', 'grouped', 'count'];
$options = [];

foreach (array_slice($_SERVER['argv'], 1) as $argument) {
	if (in_array($argument, ['--help', '-H', '-h'], true)) {
		syslog_search_display_help();
		exit(0);
	}

	if (in_array($argument, ['--version', '-V', '-v'], true)) {
		syslog_search_display_version();
		exit(0);
	}

	[$name, $value] = explode('=', $argument, 2) + [1 => null];
	$name           = substr($name, 2);

	// A mistyped filter must stop the command. Ignoring it would print other messages than asked for.
	if (!str_starts_with($argument, '--') || isset($options[$name])
		|| !($value === null ? in_array($name, $flags, true) : in_array($name, $values, true))) {
		fwrite(STDERR, "ERROR: Unknown, repeated or incomplete argument: $argument" . PHP_EOL);
		exit(1);
	}

	$options[$name] = $value ?? true;
}

$now     = time();
$numbers = ['since' => $now - 3600, 'until' => $now];

foreach (['user-id', 'device-id', 'since', 'until', 'facility-id', 'limit'] as $name) {
	if (!isset($options[$name])) {
		continue;
	}

	$numbers[$name] = filter_var($options[$name], FILTER_VALIDATE_INT);

	if ($numbers[$name] === false) {
		fwrite(STDERR, "ERROR: --$name needs a whole number." . PHP_EOL);
		exit(1);
	}
}

if (!isset($numbers['user-id'], $numbers['device-id'])) {
	fwrite(STDERR, 'ERROR: --user-id and --device-id are required.' . PHP_EOL);
	exit(1);
}

// The default window moves with the clock, so a later page of it would miss messages.
if (isset($options['cursor']) && !isset($options['since'], $options['until'])) {
	fwrite(STDERR, 'ERROR: --cursor needs the --since and --until of the first page.' . PHP_EOL);
	exit(1);
}

$filter = ['removed' => isset($options['removed'])];

if (isset($options['severity'])) {
	$filter['severity'] = explode(',', $options['severity']);
}

if (isset($options['program'])) {
	$filter['program'] = $options['program'];
}

if (isset($numbers['facility-id'])) {
	$filter['facility_id'] = $numbers['facility-id'];
}

// This command only reads, so leave a schema that needs work to the utilities that repair it.
define('SYSLOG_DEFER_SCHEMA_REPAIR', true);

if (!syslog_connect()) {
	fwrite(STDERR, 'ERROR: Unable to connect to the Syslog database.' . PHP_EOL);
	exit(1);
}

require_once(dirname(__DIR__) . '/includes/SyslogMessage.php');

if (isset($options['count'])) {
	if (array_intersect_key($options, ['grouped' => 1, 'limit' => 1, 'cursor' => 1])) {
		fwrite(STDERR, 'ERROR: --count takes no --grouped, --limit or --cursor.' . PHP_EOL);
		exit(1);
	}

	$result = SyslogMessage::count($numbers['user-id'], $numbers['device-id'], $numbers['since'], $numbers['until'], $filter);
	$output = ['since' => $numbers['since'], 'until' => $numbers['until'], 'count' => $result->count];
} else {
	$filter['grouped'] = isset($options['grouped']);

	if (isset($numbers['limit'])) {
		$filter['limit'] = $numbers['limit'];
	}

	if (isset($options['cursor'])) {
		$filter['cursor'] = $options['cursor'];
	}

	$result = SyslogMessage::search($numbers['user-id'], $numbers['device-id'], $numbers['since'], $numbers['until'], $filter);
	$output = ['since' => $numbers['since'], 'until' => $numbers['until'], 'messages' => $result->messages, 'next_cursor' => $result->next_cursor];
}

if ($result->error !== null) {
	$reasons = [
		'invalid_request'   => 'The time window or a filter is not valid.',
		'access_denied'     => 'The user is missing, disabled or has no Syslog User permission, or Cacti authentication is off.',
		'not_found'         => 'The device does not exist or the user may not view it.',
		'unresolved_device' => 'The device needs a hostname and a description that no other device uses.',
		'read_failed'       => 'The Syslog messages could not be read. See the Cacti log.'
	];

	fwrite(STDERR, "ERROR: $result->error: " . $reasons[$result->error] . PHP_EOL);
	exit(1);
}

// JSON escapes control characters, so a message cannot send any to the terminal.
print json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;

/** Print the command's name and the plugin version. */
function syslog_search_display_version(): void {
	$version = plugin_syslog_version();
	print 'Syslog Message Search Utility, Version ' . trim($version['version']) . ', ' . COPYRIGHT_YEARS . PHP_EOL;
}

/** Print the options. */
function syslog_search_display_help(): void {
	syslog_search_display_version();

	print PHP_EOL . 'usage: search_messages.php --user-id=<id> --device-id=<id> [--since=<time>] [--until=<time>]' . PHP_EOL;
	print '    [--severity=<names>] [--program=<name>] [--facility-id=<id>] [--removed]' . PHP_EOL;
	print '    [--grouped] [--limit=<rows>] [--cursor=<cursor>] | [--count]' . PHP_EOL . PHP_EOL;
	print 'Prints the messages stored for one device as JSON, newest first. Changes nothing.' . PHP_EOL . PHP_EOL;
	print 'Required:' . PHP_EOL;
	print '    --user-id     - The Cacti user whose permissions apply.' . PHP_EOL;
	print '    --device-id   - The Cacti device.' . PHP_EOL . PHP_EOL;
	print 'Optional:' . PHP_EOL;
	print '    --since       - First Unix time to include. Defaults to an hour ago.' . PHP_EOL;
	print '    --until       - First Unix time to leave out. Defaults to now.' . PHP_EOL;
	print '    --severity    - One or more of emergency, alert, critical, error, warning,' . PHP_EOL;
	print '                    notice, info, debug and other, separated by commas.' . PHP_EOL;
	print '    --program     - The exact program name.' . PHP_EOL;
	print '    --facility-id - The stored facility number.' . PHP_EOL;
	print '    --removed     - Read the removed messages instead.' . PHP_EOL;
	print '    --grouped     - Show a repeated message once, with the number of occurrences.' . PHP_EOL;
	print '    --limit       - Messages to print, from 1 to 500. Defaults to 100.' . PHP_EOL;
	print '    --cursor      - The next_cursor of the previous page. Needs --since and --until,' . PHP_EOL;
	print '                    and the same other options.' . PHP_EOL;
	print '    --count       - Print only how many messages match.' . PHP_EOL;
	print '    --version     - Display version information.' . PHP_EOL;
	print '    --help        - Display this help.' . PHP_EOL . PHP_EOL;
}
