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

namespace SyslogUpgradeFailureTest;

// Isolate the connection, permission and filesystem work. Keep the migration
// code and its schema helpers on the plugin's normal database test doubles.
function syslog_connect(): bool { return true; }
function syslog_upgrade_hook_module_paths(): void {}
function syslog_upgrade_recommendations_realm(): void {}
function syslog_upgrade_create_permission_realms(): bool { return true; }
function syslog_upgrade_saved_search_realm(): void {}
function syslog_upgrade_dashboard_realm(): void {}
function syslog_upgrade_rule_permissions(): void {}
function syslog_upgrade_consolidate_rule_realms(): bool { return true; }
function syslog_upgrade_device_rule_realm(): void {}
function syslog_upgrade_explicit_realm_grants(): bool { return true; }
function syslog_dashboard_seed_default(): void {}
function syslog_prune_files(): void {}
function syslog_determine_config(): void {}
function syslog_intropage_sync(bool $force = false): void {
	test_call_override('syslog_intropage_sync', [$force], null);
}

function syslog_create_partitioned_syslog_table($engine = 'InnoDB', $days = 30, $ahead_days = 3, $precision = 'sec', $granularity = 'day'): bool {
	return test_call_override('syslog_create_partitioned_syslog_table', func_get_args(), true);
}

beforeEach(function () {
	syslog_load_plugin_source('includes/functions.php');
	syslog_load_plugin_source('includes/schema.php');

	$this->database = $GLOBALS['syslogdb_default'] ?? null;
	$this->connection = $GLOBALS['syslog_cnn'] ?? null;
	$this->levels = $GLOBALS['syslog_levels'] ?? null;
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['syslogdb_default'] = 'syslogdb';
	$GLOBALS['syslog_cnn'] = new \stdClass();

	if (!function_exists(__NAMESPACE__ . '\\syslog_check_upgrade')) {
		$setup = plugin_test_read_source('setup.php');
		$schema = plugin_test_read_function_source('syslog_setup_table_new');

		$fixture = '<?php namespace ' . __NAMESPACE__ . ";\n";

		foreach (['syslog_check_upgrade', 'plugin_syslog_install', 'syslog_execute_update', 'syslog_setup_table_new'] as $name) {
			$source = $name === 'syslog_setup_table_new' ? $schema : $setup;
			preg_match('/^function ' . $name . '\(.*?^}/ms', $source, $match);
			// The bootstrap already declares Cacti's poller functions.
			$body = str_replace("include_once(\$config['base_path'] . '/lib/poller.php');", '', $match[0]);
			$body = str_replace(['__DIR__', 'SYSLOG_CONFIG'], [var_export(dirname(__DIR__, 2), true), 'SYSLOG_TEST_INSTALL_CONFIG'], $body);
			$fixture .= $body . "\n";
		}

		// Load the four local functions together so they share the fixture doubles.
		$directory = sys_get_temp_dir() . '/syslog-upgrade-' . bin2hex(random_bytes(12));
		$path = $directory . '/upgrade.php';

		if (!mkdir($directory, 0700)) {
			throw new \RuntimeException('Unable to create the upgrade fixture directory');
		}

		try {
			if (file_put_contents($path, $fixture) !== strlen($fixture)) {
				throw new \RuntimeException('Unable to write the upgrade fixture');
			}

			require $path;
		} finally {
			if (is_file($path)) {
				unlink($path);
			}

			rmdir($directory);
		}
	}
});

afterEach(function () {
	$GLOBALS['syslogdb_default'] = $this->database;
	$GLOBALS['syslog_cnn'] = $this->connection;
	$GLOBALS['syslog_levels'] = $this->levels;
	syslog_test_reset_globals();
});

it('stops an upgrade at a failed migration without recording or replicating the new version', function (bool $record) {
	$steps = [];
	$fail = 0;
	$recorded = false;
	$replicated = false;
	$probe = static function (string $label) use (&$steps, &$fail): bool {
		$steps[] = $label;

		return cacti_sizeof($steps) !== $fail;
	};

	test_override('db_fetch_cell_prepared', static fn() => '4.0');
	test_override('db_execute_prepared', static function ($sql) use (&$recorded, $probe) {
		if (str_contains($sql, 'UPDATE plugin_config SET version')) {
			$recorded = $probe($sql);

			return $recorded;
		}

		return true;
	});
	test_override('api_plugin_replicate_config', static function () use (&$replicated) {
		$replicated = true;
	});
	test_override('syslog_db_table_exists', static fn() => true);
	test_override('syslog_db_column_exists', static fn($table, $column) => $column !== 'message_digest');
	test_override('syslog_db_fetch_cell_prepared', static fn($sql) => str_contains($sql, 'COLUMN_TYPE') ? 'varchar' : 1);
	test_override('syslog_db_add_column', static fn($table, $column) => $probe($table . '.' . $column['name']));
	test_override('db_update_table', static fn($table, $data) => $probe($table . '.' . $data['columns'][0]['name']));
	test_override('syslog_db_fetch_assoc', static fn($sql) => $probe($sql) ? [['id' => 1, 'timepart' => '07:30']] : false);
	test_override('syslog_db_execute', $probe);
	test_override('syslog_db_execute_prepared', $probe);

	// Capture the successful path first so each individual operation fails
	// once, including successive alterations of the same table.
	expect(syslog_check_upgrade(true, $record))->toBeTrue()
		->and($recorded)->toBe($record)
		->and($replicated)->toBeTrue()
		->and($steps)->not->toBeEmpty();

	$baseline = $steps;

	foreach ($baseline as $index => $label) {
		$steps = [];
		$fail = $index + 1;
		$recorded = $replicated = false;

		expect([$label, syslog_check_upgrade(true, $record), $recorded, $replicated])
			->toBe([$label, false, false, false]);
	}
})->with(['web' => [true], 'CLI deferred version' => [false]]);

it('stops the poller before accepting messages if the replication storage check fails', function () {
	$source = plugin_test_read_source('syslog_process.php');
	$guard = strpos($source, '!syslog_ensure_replication_storage_engine()');
	$processing = strpos($source, 'syslog_resolve_incoming_hosts(');
	expect($guard)->not->toBeFalse()
		->and($processing)->not->toBeFalse()
		->and($guard)->toBeLessThan($processing)
		->and(substr($source, $guard, strpos($source, '}', $guard) - $guard))->toContain('syslog_master_release(', 'exit(1)');
});

it('requires a successful engine check before a remote can process messages', function ($engine, bool $alter, bool $ready, int $writes) {
	$GLOBALS['config']['poller_id'] = 2;
	$calls = [];
	test_override('read_config_option', static fn($name) => $name === 'syslog_remote_enabled' ? 'on' : '');
	test_override('syslog_db_fetch_cell_prepared', static fn($sql, $params) => $params[1] === 'syslog' ? $engine : 'InnoDB');
	test_override('syslog_db_execute', static function ($sql) use (&$calls, $alter) {
		$calls[] = $sql;

		return $alter;
	});

	expect(syslog_ensure_replication_storage_engine())->toBe($ready)
		->and($calls)->toHaveCount($writes);
})->with([
	'already transactional' => ['InnoDB', true, true, 0],
	'conversion completed'  => ['Aria', true, true, 1],
	'conversion failed'     => ['Aria', false, false, 1],
	'engine unreadable'     => [false, true, false, 0]
]);

it('reports unattended install success only after accepting the options and preserves indefinite retention', function () {
	$fixture = tempnam(sys_get_temp_dir(), 'syslog-options-');
	define('SYSLOG_TEST_INSTALL_CONFIG', $fixture);
	$saved = [];
	$sync = [];
	$settings = $GLOBALS['settings'] ?? null;
	$GLOBALS['settings'] = ['syslog' => []];

	test_override('read_config_option', static function ($name) use (&$saved) {
		return $saved[$name] ?? '';
	});
	test_override('set_config_option', static function ($name, $value) use (&$saved) {
		$saved[$name] = $value;

		return true;
	});
	test_override('syslog_intropage_sync', static function ($force) use (&$sync) {
		$sync[] = $force;
	});

	try {
		file_put_contents($fixture, '<?php $syslog_install_options = ["engine" => "Aria", "syslog_remote_enabled" => "on"];');
		expect(plugin_syslog_install())->toBeFalse()
			->and($sync)->toBeEmpty();

		file_put_contents($fixture, '<?php $syslog_install_options = ["engine" => "InnoDB", "days" => "0", "logtime_precision" => "sec"];');
		test_override('syslog_create_partitioned_syslog_table', static fn() => false);
		expect(plugin_syslog_install())->toBeFalse()
			->and($sync)->toBeEmpty();

		test_override('syslog_create_partitioned_syslog_table', static fn() => true);
		expect(plugin_syslog_install())->toBeTrue()
			->and($sync)->toBe([true])
			->and($saved['syslog_install_days'])->toBe('0')
			->and($saved['syslog_retention'])->toBe('0');
	} finally {
		$GLOBALS['settings'] = $settings;
		unlink($fixture);
	}
});

it('uses saved indefinite retention when repairing without a current retention setting', function ($days) {
	$created = [];
	test_override('read_config_option', static fn($name) => [
		'syslog_install_days' => $days,
		'syslog_install_logtime_precision' => 'sec'
	][$name] ?? '');
	test_override('syslog_create_partitioned_syslog_table', static function ($engine, $retention) use (&$created) {
		$created[] = (int) $retention;

		return true;
	});

	expect(syslog_setup_table_new([], true))->toBeTrue()
		->and($created)->toBe([0]);
})->with([0, '0']);
