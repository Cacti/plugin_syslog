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

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/api/Storage.php';
require_once __DIR__ . '/api/Definitions.php';
require_once __DIR__ . '/api/Activity.php';
require_once __DIR__ . '/api/Messages.php';
require_once __DIR__ . '/api/Collector.php';

/** @return array{version: int, operations: list<string>} */
function syslog_api_capabilities(): array {
	return ['version' => 1, 'operations' => ['messages.search', 'messages.count', 'messages.aggregate', 'rules.preview', 'collector.health',
		'messages.get', 'devices.resolve', 'devices.programs', 'alerts.active', 'alerts.messages', 'alerts.observe', 'alerts.history',
		'rules.validate', 'rules.create', 'rules.update', 'rules.disable', 'reports.save', 'reports.get', 'reports.schedule', 'reports.generate',
		'reports.validate', 'reports.preview', 'ingestion.submit', 'retention.get', 'replication.get', 'searches.list', 'searches.save', 'searches.delete',
		'collector.observe', 'collector.sample']];
}

/**
 * Validate the identity supplied by a trusted Cacti adapter. The source
 * describes the caller and never increases the user's permissions.
 *
 * @param array<string, mixed> $context
 */
function syslog_api_user(array $context): int {
	if (array_diff_key($context, ['user_id' => true, 'source' => true, 'poller_id' => true])
		|| !is_int($context['user_id'] ?? null) || $context['user_id'] < 1
		|| !in_array($context['source'] ?? null, ['web', 'cli', 'poller'], true)
		|| (($context['source'] === 'poller' || array_key_exists('poller_id', $context))
			&& (!is_int($context['poller_id'] ?? null) || $context['poller_id'] < 1))) {
		throw new InvalidArgumentException('INVALID_ARGUMENT');
	}

	return $context['user_id'];
}

/** @param array<string, mixed> $context */
function syslog_api_authorize(array $context, string $realm): int {
	$user = syslog_api_user($context);
	$id   = (int) db_fetch_cell_prepared('SELECT id FROM plugin_realms WHERE plugin = ? AND display = ?', ['syslog', $realm]);

	// Cacti keeps a disabled account's realms, so the realm alone still accepts it.
	if ($id < 1 || !(int) read_config_option('auth_method') || !is_realm_allowed($id + 100, $user)
		|| !db_fetch_cell_prepared("SELECT id FROM user_auth WHERE id = ? AND enabled = 'on'", [$user])) {
		throw new RuntimeException('FORBIDDEN');
	}

	return $user;
}

/** Use the session opened by syslog_connect() outside the read-only operation. */
function syslog_api_database(): string {
	global $syslog_cnn, $syslogdb_default;

	if (!is_object($syslog_cnn) || !is_string($syslogdb_default)
		|| !preg_match('/^[a-zA-Z0-9_$-]{1,64}$/D', $syslogdb_default)) {
		throw new RuntimeException('UNAVAILABLE');
	}

	return '`' . $syslogdb_default . '`';
}

/**
 * @param  list<mixed>                $params
 * @return list<array<string, mixed>>
 */
function syslog_api_rows(string $sql, array $params): array {
	try {
		$rows = syslog_db_fetch_assoc_prepared($sql, $params, false);
	} catch (Throwable $error) {
		throw new RuntimeException('UNAVAILABLE');
	}

	if (!is_array($rows)) {
		throw new RuntimeException('UNAVAILABLE');
	}

	return $rows;
}

/**
 * The resolver can replace a hostname with its Cacti description. Reject a
 * shared name even when only one of two Cacti devices is visible.
 *
 * @param  array<string, mixed>        $context
 * @return array{0: string, 1: string}
 */
function syslog_api_device(array $context, int $device, bool $distinguish = false): array {
	$user = syslog_api_authorize($context, 'Syslog User');

	if ($device < 1 || !is_device_allowed($device, $user)) {
		throw new RuntimeException('NOT_FOUND');
	}

	$rows = db_fetch_assoc_prepared('SELECT h.hostname, h.description, h.poller_id, EXISTS (
			SELECT 1 FROM host AS other
			WHERE other.id <> h.id AND (
				other.hostname IN (h.hostname, h.description)
				OR other.description IN (h.hostname, h.description)
			)
		) AS ambiguous FROM host AS h WHERE h.id = ?', [$device]);

	if (!is_array($rows)) {
		throw new RuntimeException('UNAVAILABLE');
	}

	if (!$rows || (isset($context['poller_id']) && (int) $rows[0]['poller_id'] !== $context['poller_id'])) {
		throw new RuntimeException('NOT_FOUND');
	}

	if (!empty($rows[0]['ambiguous'])) {
		throw new RuntimeException($distinguish ? 'AMBIGUOUS_DEVICE' : 'NOT_FOUND');
	}

	$names = [$rows[0]['hostname'], $rows[0]['description']];

	foreach ($names as $name) {
		if (!is_string($name) || trim($name) === '' || strtolower($name) === 'unknown' || str_starts_with(strtolower($name), 'unresolved-')) {
			throw new RuntimeException('NOT_FOUND');
		}
	}

	return $names;
}
