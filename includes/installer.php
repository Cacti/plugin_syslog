<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// Install and uninstall adviser UI.

require_once(__DIR__ . '/progress.php');

/** Row count above which a browser-confirmed upgrade runs in the background. */
function syslog_upgrade_cli_row_threshold(): int {
	return 10000;
}

/**
 * Whether the syslog or syslog_removed table is large enough to upgrade in the background.
 *
 * Large ALTER TABLE statements can outlast the web server and PHP timeouts,
 * so a confirmed browser upgrade of such an install runs
 * <plugin_dir>/cli/syslog_schema.php --upgrade in the background instead. The
 * upgrade adds columns to both tables, and either can be the large one. Each
 * count stops one row past the threshold, so it stays cheap on huge tables.
 *
 * @return bool True when either table holds more rows than the threshold.
 */
function syslog_upgrade_requires_cli(): bool {
	global $syslogdb_default;

	if (!syslog_connect()) {
		return false;
	}

	$threshold = syslog_upgrade_cli_row_threshold();

	foreach (['syslog', 'syslog_removed'] as $table) {
		$exists = syslog_db_fetch_cell_prepared('SELECT COUNT(*)
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = ?
			AND TABLE_NAME = ?',
			[$syslogdb_default, $table]);

		if (empty($exists)) {
			continue;
		}

		$rows = syslog_db_fetch_cell('SELECT COUNT(*) FROM (SELECT 1 FROM `' . $syslogdb_default . '`.`' . $table . '` LIMIT ' . ($threshold + 1) . ') AS syslog_sample');

		if (is_numeric($rows) && (int) $rows > $threshold) {
			return true;
		}
	}

	return false;
}

/** The PHP interpreter configured in Settings > Paths, or 'php' when it is unset. */
function syslog_upgrade_php_binary(): string {
	$php = trim((string) read_config_option('path_php_binary'));

	return $php !== '' ? $php : 'php';
}

/** The schema upgrade script, by absolute path so it runs from any directory. */
function syslog_upgrade_cli_script(): string {
	return dirname(__DIR__) . '/cli/syslog_schema.php';
}

/** The file a background schema upgrade writes its step-by-step progress to. */
function syslog_upgrade_background_log(): string {
	return dirname(cacti_log_file()) . '/syslog_schema_upgrade.log';
}

/**
 * The command that upgrades the Syslog schema from a shell.
 *
 * It runs as the web server user, the one serving this page, because that
 * user owns the Cacti log the CLI bootstrap must write to.
 *
 * @return string The shell command, for example
 *                sudo -u www-data /usr/bin/php /var/www/html/cacti/plugins/syslog/cli/syslog_schema.php --upgrade
 */
function syslog_upgrade_cli_command(): string {
	$command = syslog_upgrade_php_binary() . ' ' . syslog_upgrade_cli_script() . ' --upgrade';
	$user    = '';

	if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
		$account = posix_getpwuid(posix_geteuid());
		$user    = is_array($account) ? (string) ($account['name'] ?? '') : '';
	}

	return ($user !== '' && $user !== 'root') ? 'sudo -u ' . $user . ' ' . $command : $command;
}

/**
 * Whether a schema upgrade registered by cli/syslog_schema.php is still running.
 *
 * A registration older than its timeout, or whose process has exited, is
 * stale. EPERM means the process is alive under another user, as when an
 * administrator started the upgrade from a shell as root. Without posix_kill()
 * the process's /proc entry is checked instead; where /proc cannot be read
 * either, or hides other users' processes, the registration counts as running and its pid is returned in
 * $unknown_pid, so the advisor can say that it cannot tell.
 *
 * @param int $unknown_pid Set to the registered pid when its liveness cannot
 *                         be determined, otherwise 0.
 *
 * @return bool True while a live schema upgrade, or one that cannot be checked, is registered.
 */
function syslog_upgrade_background_running(int &$unknown_pid = 0): bool {
	$unknown_pid = 0;

	if (!db_table_exists('processes')) {
		return false;
	}

	$process = db_fetch_row_prepared('SELECT pid, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(started) AS age, timeout
		FROM processes
		WHERE tasktype = ?
		AND taskname = ?
		AND taskid = ?',
		['syslog', 'schema_upgrade', 1]);

	if (!cacti_sizeof($process) || (int) $process['age'] > (int) $process['timeout'] || (int) $process['pid'] <= 0) {
		return false;
	}

	$pid = (int) $process['pid'];

	if (function_exists('posix_kill')) {
		return posix_kill($pid, 0) || posix_get_last_error() === 1;
	}

	// /proc lists every user's processes where init's entry is visible; with
	// hidepid, or no /proc, another user's upgrade would look like it had exited.
	if (@is_dir('/proc/1')) {
		return @is_dir('/proc/' . $pid);
	}

	$unknown_pid = $pid;

	return true;
}

/**
 * Describe why a CLI schema upgrade failed, from the code it recorded.
 *
 * @param string $detail 'connect', 'busy', 'migrations', 'audit' or 'interrupted'.
 */
function syslog_upgrade_failure_reason(string $detail): string {
	switch ($detail) {
		case 'connect':
			return __('it could not connect to the Syslog database', 'syslog');
		case 'busy':
			return __('a Syslog processing run, batch transfer or partition rebuild was still active', 'syslog');
		case 'migrations':
			return __('a schema migration failed', 'syslog');
		case 'audit':
			return __('the final table check found missing tables or a database error', 'syslog');
		case 'interrupted':
			return __('the upgrade process stopped before it finished', 'syslog');
		default:
			return __('of an unknown error', 'syslog');
	}
}

/** Whether the installed plugin version has reached $current, as a finished upgrade records. */
function syslog_upgrade_recorded(string $current): bool {
	$installed = db_fetch_cell_prepared('SELECT version
		FROM plugin_config
		WHERE directory = ?',
		['syslog']);

	return $installed !== false && version_compare((string) $installed, $current, '>=');
}

/**
 * Start cli/syslog_schema.php --upgrade in the background and report whether it started.
 *
 * The script registers itself in Cacti's process table, which refuses a second
 * concurrent run, so the check here only avoids a needless launch. The launch
 * is confirmed by waiting briefly for that registration, or for the new
 * version when a small upgrade finishes at once.
 *
 * @param string $current The plugin version being upgraded to.
 *
 * @return bool True when the background upgrade is running or has already finished.
 */
function syslog_upgrade_launch_background(string $current): bool {
	if (syslog_upgrade_background_running()) {
		raise_message('syslog_upgrade_running', __('A Syslog schema upgrade is already running in the background. Once it is complete, click Refresh on the Upgrade Advisor to finish enabling the plugin.', 'syslog'), MESSAGE_LEVEL_INFO);

		return true;
	}

	$php = syslog_upgrade_php_binary();

	if (!is_executable($php)) {
		raise_message('syslog_upgrade_php', __('The Syslog schema upgrade could not start in the background because the PHP Binary Path in Settings > Paths is not set to an executable file. Run %s from a shell instead.', html_escape(syslog_upgrade_cli_command()), 'syslog'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	$log = syslog_upgrade_background_log();

	// The shell opens the log before it starts PHP, and runs nothing when it cannot.
	if (file_exists($log) ? !is_writable($log) : !is_writable(dirname($log))) {
		cacti_log('SYSLOG ERROR: The schema upgrade was not started in the background because the web server user cannot write ' . $log, false, 'SYSTEM');
		raise_message('syslog_upgrade_log', __('The Syslog schema upgrade could not start in the background because the web server user cannot create or write its progress log %s. Make that file, or its directory, writable by the web server user, or run %s from a shell instead.', html_escape($log), html_escape(syslog_upgrade_cli_command()), 'syslog'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	$launched = time();

	exec_background($php, '-q ' . cacti_escapeshellarg(syslog_upgrade_cli_script()) . ' --upgrade', '> ' . cacti_escapeshellarg($log) . ' 2>&1');

	$started = false;

	for ($wait = 0; $wait < 50 && !$started; $wait++) {
		usleep(100000);
		$running = syslog_upgrade_background_running();
		$result  = syslog_schema_upgrade_result($current, $running);
		$started = $running || syslog_upgrade_recorded($current) || ($result !== null && $result['time'] >= $launched);
	}

	if (!$started) {
		// Name the progress log only when the launch created it.
		if (file_exists($log)) {
			cacti_log('SYSLOG ERROR: The schema upgrade launched in the background did not start; see ' . $log, false, 'SYSTEM');
			raise_message('syslog_upgrade_failed', __('The Syslog schema upgrade was launched in the background but did not start. Check %s and the Cacti log, or run %s from a shell.', html_escape($log), html_escape(syslog_upgrade_cli_command()), 'syslog'), MESSAGE_LEVEL_ERROR);
		} else {
			cacti_log('SYSLOG ERROR: The schema upgrade launched in the background did not start and created no progress log', false, 'SYSTEM');
			raise_message('syslog_upgrade_failed', __('The Syslog schema upgrade was launched in the background but did not start, and no progress log was created. Check the Cacti log, or run %s from a shell.', html_escape(syslog_upgrade_cli_command()), 'syslog'), MESSAGE_LEVEL_ERROR);
		}

		return false;
	}

	// A small upgrade can already have finished, and failed, within the wait.
	if (!$running && ($result['status'] ?? '') === 'failed' && $result['time'] >= $launched) {
		raise_message('syslog_upgrade_failed', __('The Syslog schema upgrade failed because %s, so the plugin was not upgraded. Check %s and the Cacti log.', syslog_upgrade_failure_reason((string) $result['detail']), html_escape($log), 'syslog'), MESSAGE_LEVEL_ERROR);

		return false;
	}

	cacti_log('SYSLOG: The schema upgrade to version ' . $current . ' was started in the background; its progress is written to ' . $log, false, 'SYSTEM');
	raise_message('syslog_upgrade_started', __('The Syslog schema upgrade was started successfully in the background. Its progress is written to %s. Once it is complete, click Refresh on the Upgrade Advisor to finish enabling the plugin.', html_escape($log), 'syslog'), MESSAGE_LEVEL_INFO);

	return true;
}

/**
 * Decide whether a plugin re-enable may upgrade the schema in this request.
 *
 * Without a confirmation the Upgrade Advisor is shown, and the request ends.
 * A confirmed upgrade of a large syslog table, or one requested while a
 * background upgrade is running, is handed to the background instead, so the
 * plugin stays disabled until a later re-enable finds the new version recorded.
 *
 * @param string $installed The installed plugin version.
 * @param string $current   The plugin version being upgraded to.
 *
 * @return bool True when the caller may run the upgrade in this request.
 */
function syslog_upgrade_confirm(string $installed, string $current): bool {
	$unknown_pid = 0;
	$running     = syslog_upgrade_background_running($unknown_pid);
	$background  = $running || syslog_upgrade_requires_cli();

	if (!isset_request_var('syslog_upgrade_confirm')) {
		syslog_upgrade_advisor($installed, $current, $background, $running, syslog_schema_upgrade_result($current, $running), $unknown_pid);
	}

	if (!$background) {
		return true;
	}

	syslog_upgrade_launch_background($current);

	return false;
}

/**
 * Confirm an existing plugin upgrade without sending it through Cacti's install action.
 *
 * @param string $installed   The installed plugin version.
 * @param string $current     The plugin version being upgraded to.
 * @param bool   $background  Whether a confirmed upgrade runs in the background.
 * @param bool   $running     Whether a background upgrade is already running; the
 *                            Upgrade button is then disabled in favour of Refresh.
 * @param ?array $result      The last CLI upgrade's outcome from syslog_schema_upgrade_result();
 *                            a failure stays shown until a later upgrade succeeds.
 * @param int    $unknown_pid The registered upgrade's pid when this PHP cannot tell
 *                            whether it is still running, otherwise 0.
 */
function syslog_upgrade_advisor(string $installed, string $current, bool $background = false, bool $running = false, ?array $result = null, int $unknown_pid = 0): void {
	top_header();
	print "<table align='center' width='80%'><tr><td>";
	html_start_box(__('Syslog Upgrade Advisor', 'syslog'), '100%', false, 3, 'center', '');
	print '<tr><td>' . __('Upgrade Syslog from %s to %s? Existing messages and rules will be preserved. Schema changes may take time.', html_escape($installed), html_escape($current), 'syslog') . '</td></tr>';

	$log = html_escape(syslog_upgrade_background_log());

	if (!$running && ($result['status'] ?? '') === 'failed') {
		print "<tr><td class='textError'>" . __('The last Syslog schema upgrade to %s failed at %s because %s, so the plugin was not upgraded. Check %s and the Cacti log, correct the cause, then click Upgrade to try again.', html_escape($current), date('Y-m-d H:i:s', (int) $result['time']), syslog_upgrade_failure_reason((string) $result['detail']), $log, 'syslog') . '</td></tr>';
	}

	if ($unknown_pid > 0) {
		print "<tr><td class='textError'>" . __('A Syslog schema upgrade is registered as process %s, but the PHP serving this page has neither posix_kill() nor a readable /proc, so it cannot tell whether that process is still running, and another upgrade cannot be started here. If it is running, wait for it to finish, then click Refresh. If no such process is running, the upgrade was interrupted: run %s from a shell, with a PHP that has the posix extension, which replaces the stale registration and upgrades the schema, then click Refresh.', $unknown_pid, '<code>' . html_escape(syslog_upgrade_cli_command()) . '</code>', 'syslog') . '</td></tr>';
	} elseif ($running) {
		print "<tr><td class='textError'>" . __('A Syslog schema upgrade is running in the background, so another upgrade cannot be started. Its progress is written to %s. Once it is complete, click Refresh to finish enabling the plugin.', $log, 'syslog') . '</td></tr>';
	} elseif ($background) {
		print "<tr><td class='textWarning'>" . __('The syslog or syslog_removed table holds more than %s records, so clicking Upgrade runs the upgrade in the background, where web server and PHP time limits cannot interrupt it. Its progress is written to %s, and no other upgrade can be started while it runs. Once it is complete, click Refresh to finish enabling the plugin.', number_format(syslog_upgrade_cli_row_threshold()), $log, 'syslog') . '</td></tr>';
	}

	print '<tr><td><strong>' . __('Note:', 'syslog') . '</strong> ' . __('You can also upgrade from a shell, which avoids web server timeouts on large tables. Run it as the web server user so it can write to the Cacti log: %s', '<code>' . html_escape(syslog_upgrade_cli_command()) . '</code>', 'syslog') . '</td></tr>';

	html_end_box();
	print "<form id='syslog_install' action='plugins.php' method='post'>";
	form_hidden_box('mode', 'enable', '');
	form_hidden_box('id', 'syslog', '');

	if (!$running) {
		form_hidden_box('syslog_upgrade_confirm', '1', '');
	}

	syslog_confirm_button('install', 'plugins.php', 1, true, $running);
	print '</td></tr></table>';
	bottom_footer();
	exit;
}

/**
 * Display the install/upgrade advisor form.
 *
 * @param int                  $syslog_exists     Whether the Syslog table already exists.
 * @param array<string, mixed> $submitted_options The rejected install options to redisplay.
 *
 * @return void
 */
function syslog_install_advisor(int $syslog_exists, array $submitted_options = []): void {
	global $config, $syslog_retentions;

	top_header();

	syslog_config_arrays();

	$fields_syslog_update = [
		'upgrade_type' => [
			'method'        => 'drop_array',
			'friendly_name' => __('What upgrade/install type do you wish to use', 'syslog'),
			'description'   => __('When you have very large tables, performing a Truncate will be much quicker.  If you are concerned about archive data, you can choose either Inline, which will freeze your browser for the period of this upgrade, or background, which will create a background process to bring your old syslog data from a backup table to the new syslog format.  Again this process can take several hours.  A Truncate discards the stored syslog and removed messages only; alert, removal and report rules are always kept.', 'syslog'),
			'value'         => 'truncate',
			'array'         => [
				'truncate'   => __('Truncate Syslog Table', 'syslog'),
				'inline'     => __('Inline Upgrade', 'syslog'),
				'background' => __('Background Upgrade', 'syslog')
			]
		],
		'engine' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Database Storage Engine', 'syslog'),
			'description'   => __('The storage engine for the analytical tables.  Only InnoDB and, on MariaDB, Aria storage engines are supported.  Any Remote Data Collector option requires InnoDB; incompatible combinations cannot be submitted.', 'syslog'),
			'value'         => isset($submitted_options['engine']) ? $submitted_options['engine'] : 'innodb',
			'array'         => [
				'innodb' => __('InnoDB Storage', 'syslog'),
				'aria'   => __('Aria Storage', 'syslog')
			]
		],
		'logtime_precision' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Timestamp Precision', 'syslog'),
			'description'   => __('Millisecond precision stores sub-second syslog timestamps in a TIMESTAMP(3) column and is only available on MariaDB.  Second precision uses a standard TIMESTAMP column.  On a production system, use cli/upgrade_partitioning.php --convert-ms during a maintenance window to convert existing messages without discarding them.', 'syslog'),
			'value'         => isset($submitted_options['logtime_precision']) ? $submitted_options['logtime_precision'] : 'ms',
			'array'         => [
				'ms'  => __('Millisecond - TIMESTAMP(3) (MariaDB only)', 'syslog'),
				'sec' => __('Second - TIMESTAMP', 'syslog')
			]
		],
		'syslog_remote_header' => [
			'method'        => 'spacer',
			'friendly_name' => __('Remote Message Processing', 'syslog')
		],
		'syslog_remote_enabled' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Enable Remote Data Collector Message Processing', 'syslog'),
			'description'   => __('If your Remote Data Collectors have their own Syslog databases and process their messages independently, check this checkbox.  By checking this Checkbox, your Remote Data Collectors will need to maintain their own \'config_local.php\' file in order to inform Syslog to use an independent database for message display and processing.  Please use the template file \'config_local.php.dist\' for this purpose.  WARNING: Syslog tables will be automatically created as soon as this option is enabled.', 'syslog'),
			'value'         => $submitted_options ? (isset($submitted_options['syslog_remote_enabled']) ? 'on' : '') : read_config_option('syslog_remote_enabled')
		],
		'syslog_remote_sync_rules' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Remote Data Collector Rules Sync', 'syslog'),
			'description'   => __('If your Remote Data Collectors have their own Syslog databases and process their messages independently, check this checkbox if you wish the Main Cacti databases Alerts, Removal and Report rules to be sent to the Remote Cacti System.', 'syslog'),
			'value'         => $submitted_options ? (isset($submitted_options['syslog_remote_sync_rules']) ? 'on' : '') : read_config_option('syslog_remote_sync_rules')
		],
		'syslog_remote_store_records' => [
			'method'        => 'checkbox',
			'friendly_name' => __('Store Records on Remote Collector', 'syslog'),
			'description'   => __('Keep processed messages in the remote collector syslog table after they have been delivered to the Main Collector. When disabled, records are retained locally only while the Main Collector is unavailable and are removed after confirmed recovery delivery.', 'syslog'),
			'value'         => $submitted_options ? (isset($submitted_options['syslog_remote_store_records']) ? 'on' : '') : read_config_option('syslog_remote_store_records')
		],
		'db_type' => [
			'method' => 'hidden',
			'value'  => 'part'
		],
		'days' => [
			'method'        => 'drop_array',
			'friendly_name' => __('Retention Policy', 'syslog'),
			'description'   => __('Choose how many days of Syslog values you wish to maintain in the database.', 'syslog'),
			'value'         => '30',
			'array'         => $syslog_retentions
		],
		'mode' => [
			'method' => 'hidden',
			'value'  => 'install'
		],
		'install' => [
			'method' => 'hidden',
			'value'  => 'true'
		],
		'id' => [
			'method' => 'hidden',
			'value'  => 'syslog'
		]
	];

	$fields_syslog_update['partitioning'] = [
		'method'        => 'drop_array',
		'friendly_name' => __('Partitioning Level', 'syslog'),
		'description'   => __('The size of each partition of the syslog and syslog_removed tables.  Daily is recommended.  Hourly requires a finite retention, and the retention and partitioning level together must fit the database server\'s partition limit.  To change the level later, change it in Settings and run cli/upgrade_partitioning.php.', 'syslog'),
		'value'         => isset($submitted_options['partitioning']) ? $submitted_options['partitioning'] : 'day',
		'array'         => [
			'day'  => __('Daily', 'syslog'),
			'hour' => __('Hourly', 'syslog')
		]
	];

	if ($syslog_exists) {
		$type = __('Upgrade', 'syslog');
	} else {
		$type = __('Install', 'syslog');
	}

	syslog_connect();
	$database = syslog_db_fetch_row('SHOW GLOBAL VARIABLES LIKE "version"');

	// remove Aria as a storage engine if this is mysql
	if (!is_array($database) || !isset($database['Value']) || stripos($database['Value'], 'mariadb') === false) {
		unset($fields_syslog_update['engine']['array']['aria']);

		// Millisecond (TIMESTAMP(3)) logtime storage is only supported on
		// MariaDB; force second precision on MySQL.
		$fields_syslog_update['logtime_precision'] = [
			'method' => 'hidden',
			'value'  => 'sec'
		];
	} elseif (!isset($submitted_options['engine'])) {
		$fields_syslog_update['engine']['value'] = 'aria';
	}

	if (!$submitted_options && syslog_remote_collector_requires_innodb()) {
		$fields_syslog_update['engine']['value'] = 'innodb';
	}

	print "<table align='center' width='80%'><tr><td>";
	html_start_box(__('Syslog %s Advisor', $type, 'syslog'), '100%', false, 3, 'center', '');
	print '<tr><td>';

	if ($syslog_exists) {
		unset($fields_syslog_update['logtime_precision']);
		print "<h2 style='color:red;'>" . __('WARNING: Syslog Upgrade is Time Consuming!!!', 'syslog') . '</h2>';
		print '<p>' . __('The upgrade of the \'main\' syslog table can be a very time consuming process.  As such, it is recommended that you either reduce the size of your syslog table prior to upgrading, or choose the background option.', 'syslog') . '</p>';
		print '<p>' . __('If you choose the background option, your legacy syslog table will be renamed, and a new syslog table will be created.  Then, an upgrade process will be launched in the background.  Again, this background process can take quite a bit of time to complete.  However, your data will be preserved.', 'syslog') . '</p>';
		print '<p>' . __('Regardless of your choice, all existing removal and alert rules will be maintained during the upgrade process.', 'syslog') . '</p>';
		print '<p>' . __('Press <b>\'Upgrade\'</b> to proceed with the upgrade, or <b>\'Cancel\'</b> to return to the Plugins menu.', 'syslog') . '</p></td></tr>';
	} else {
		unset($fields_syslog_update['upgrade_type']);
		print '<p>' . __('You have several options to choose from when installing Syslog.  The first is the Database Architecture.  Partitioned tables are the only supported architecture as they prevent the size of the tables from becoming excessive thus slowing queries.  Traditional non-partitioned tables are deprecated and are no longer offered for new installs.', 'syslog') . '</p><p>' . __('You can also set the database storage engine for the analytical tables syslog and syslog_remove.  Only the InnoDB storage engine and, on MariaDB, the Aria storage engine are supported.  If using MariaDB, we recommend the Aria Storage Engine when no Remote Data Collector options are enabled; collector options require InnoDB.', 'syslog') . '</p>';
		print '<p>' . __('You can also choose the timestamp precision.  Millisecond precision (TIMESTAMP(3)) preserves sub-second ordering of incoming messages and is only available on MariaDB; MySQL installs use second precision.  This cannot be changed in place later without destroying the stored messages.', 'syslog') . '</p>';
		print '<p id=\'syslog_engine_compatibility_notice\' role=\'status\' style=\'display:none;color:#000;font-weight:bold;\'>' . __('Aria storage is unavailable while any Remote Data Collector option is enabled. InnoDB has been selected.', 'syslog') . '</p>';
		print '<p>' . __('You can also select the retention duration.  Please keep in mind that if you have several hosts logging to syslog, this table can become quite large.', 'syslog') . '</p></td></tr>';
	}
	html_end_box();

	print "<form id='syslog_install' action='plugins.php' method='get'>";

	html_start_box(__('Syslog %s Settings', $type, 'syslog'), '100%', false, 3, 'center', '');

	draw_edit_form([
		'config' => ['no_form_tag' => true],
		'fields' => inject_form_variables($fields_syslog_update, [])]
	);

	?>
	<script type='text/javascript' <?php print plugin_syslog_csp_nonce(); ?>>
	$(function() {
		var remoteOptions = $('#syslog_remote_enabled, #syslog_remote_sync_rules, #syslog_remote_store_records');
		var engine = $('#engine');
		var aria = engine.find('option[value="aria"]');
		var form = $('#syslog_install');
		var compatibilityNotice = $('#syslog_engine_compatibility_notice');

		function updateStorageEngine() {
			var remoteEnabled = remoteOptions.is(':checked');

			if (remoteEnabled) {
				if (engine.find('option[value="aria"]').length) {
					aria = engine.find('option[value="aria"]').detach();
				}
				engine.val('innodb');
				compatibilityNotice.show();
			} else {
				if (aria.length && !engine.find('option[value="aria"]').length) {
					engine.append(aria);
				}
				compatibilityNotice.hide();
			}
		}

		remoteOptions.on('change', updateStorageEngine);
		engine.on('change', updateStorageEngine);
		form.on('submit', function(event) {
			updateStorageEngine();

			if (remoteOptions.is(':checked') && engine.val() === 'aria') {
				event.preventDefault();
				event.stopImmediatePropagation();
				compatibilityNotice.show();
				engine.focus();
			}
		});
		updateStorageEngine();
	});
	</script>
	<?php

	html_end_box();
	syslog_confirm_button('install', 'plugins.php', $syslog_exists);
	print '</td></tr></table>';

	bottom_footer();
	exit;
}

/**
 * Ask Cacti to sync every Remote Data Collector at the next poller run.
 *
 * Cacti copies the plugin state to Remote Data Collectors before it enables a
 * plugin, so they keep Syslog disabled until a sync. The first poller run after
 * an install or enable calls this, so they get the enabled plugin with the next.
 *
 * @return int|null The number of Remote Data Collectors marked, or null when
 *                  they could not be marked.
 */
function syslog_request_remote_sync(): ?int {
	global $config;

	if ((int) ($config['poller_id'] ?? 1) !== 1) {
		return 0;
	}

	// The remotes Cacti's poller_replicate_check() syncs when marked.
	if (!db_execute("UPDATE poller SET requires_sync = 'on'
		WHERE id > 1
		AND disabled = ''
		AND sync_interval != 0
		AND dbhost NOT IN ('localhost', '127.0.0.1', '')")) {
		return null;
	}

	$marked = (int) db_affected_rows();

	if ($marked > 0) {
		cacti_log("NOTE: Cacti will sync the Syslog plugin to $marked Remote Data Collector(s) at the next poller run", false, 'SYSLOG');
	}

	return $marked;
}

/**
 * Remove every Syslog setting from the Main and enabled Remote Data Collectors.
 *
 * Leftover options and processing cursors would otherwise silently configure
 * a later reinstall. Cacti's settings replication never deletes remote rows.
 *
 * @return void
 */
function syslog_uninstall_remove_settings(): void {
	global $config;

	if (!function_exists('poller_connect_to_remote')) {
		include_once($config['base_path'] . '/lib/poller.php');
	}

	db_execute_prepared('DELETE FROM settings WHERE name LIKE ?', ['syslog\\_%']);

	$pollers = db_fetch_assoc('SELECT id FROM poller WHERE id > 1 AND disabled = ""');

	foreach (is_array($pollers) ? $pollers : [] as $poller) {
		$rcnn_id = poller_connect_to_remote($poller['id']);

		if ($rcnn_id !== false) {
			db_execute_prepared('DELETE FROM settings WHERE name LIKE ?', ['syslog\\_%'], false, $rcnn_id);
		}
	}
}

/**
 * Display the uninstall advisor form.
 *
 * @return void
 */
function syslog_uninstall_advisor(): void {
	global $config, $syslogdb_default;

	syslog_connect();

	$syslog_exists = syslog_main_table_exists();

	top_header();

	$fields_syslog_update = [
		'uninstall_method' => [
			'method'        => 'drop_array',
			'friendly_name' => __('What uninstall method do you want to use?', 'syslog'),
			'description'   => __('When uninstalling syslog, you can remove everything, or only components, just in case you plan on re-installing in the future.', 'syslog'),
			'value'         => 'all',
			'array'         => ['all' => __('Remove Everything (Logs, Tables, Settings)', 'syslog'), 'syslog' => __('Syslog Data Only', 'syslog')],
		],
		'mode' => [
			'method' => 'hidden',
			'value'  => 'uninstall'
		],
		'uninstall' => [
			'method' => 'hidden',
			'value'  => 'true'
		],
		'id' => [
			'method' => 'hidden',
			'value'  => 'syslog'
		]
	];

	form_start('plugins.php');

	print "<table align='center' width='80%'><tr><td>";

	html_start_box(__('Syslog Uninstall Preferences', 'syslog'), '100%', false, 3, 'center', '');

	draw_edit_form([
		'config' => [],
		'fields' => inject_form_variables($fields_syslog_update, [])]
	);

	html_end_box();

	syslog_confirm_button('uninstall', 'plugins.php', $syslog_exists);

	print '</td></tr></table>';

	bottom_footer();
	exit;
}

/**
 * Display the confirm and cancel buttons for the install/uninstall forms.
 *
 * @param string $action        The action being confirmed, either 'install' or 'uninstall'.
 * @param string $cancel_url    The URL to load when the action is cancelled.
 * @param int    $syslog_exists Whether the Syslog table already exists.
 * @param bool   $full_page     Whether the form posts back to the plugins page in full.
 * @param bool   $disabled      Whether the action button is shown but cannot be used; a
 *                              Refresh button then re-checks the upgrade state instead.
 *
 * @return void
 */
function syslog_confirm_button(string $action, string $cancel_url, int $syslog_exists, bool $full_page = false, bool $disabled = false): void {
	if ($action == 'install') {
		if ($syslog_exists) {
			$value = __('Upgrade', 'syslog');
		} else {
			$value = __('Install', 'syslog');
		}
	} else {
		$value = __('Uninstall', 'syslog');
	}

	?>
	<table align='center' width='100%'>
		<tr>
			<td class='saveRow' align='right'>
				<input id='<?php print ($syslog_exists ? 'return' : 'cancel')?>' type='button' value='<?php print __('Cancel', 'syslog'); ?>'>
				<input id='<?php print $action; ?>' type='submit' value='<?php print $value; ?>'<?php print $disabled ? ' disabled' : ''; ?>>
				<?php if ($disabled) { ?>
				<input id='refresh' type='button' value='<?php print __esc('Refresh', 'syslog'); ?>' title='<?php print __esc('Check again whether the background upgrade has finished, and finish enabling the plugin if it has', 'syslog'); ?>'>
				<?php } ?>
				<script type='text/javascript' <?php print plugin_syslog_csp_nonce(); ?>>
				$(function() {
					$('#syslog_install').submit(function(event) {
						event.preventDefault();
						<?php if ($disabled) { ?>
						return;
						<?php } ?>
						<?php if ($full_page) { ?>
						submitPageUsingPost('plugins.php?mode=enable&id=syslog&syslog_upgrade_confirm=1');
						return;
						<?php } ?>

						/* set the URL */
						var strURL = $(this).attr('action');
						strURL += (strURL.indexOf('?') >= 0 ? '&':'?') + 'header=false';

						/* ensure that the csrf magic is appended */
						var json = $(this).serializeObject();
						json.__csrf_magic = csrfMagicToken;

						if (typeof postUrl == 'function') {
							postUrl({url: strURL}, json);
						} else {
							loadPageUsingPost(strURL, json);
						}
					});

					// Re-run the enable request without a confirmation: once the
					// background upgrade has stored the new version the advisor is skipped
					// and the plugin is enabled; otherwise the advisor shows again.
					$('#refresh').click(function() {
						submitPageUsingPost('plugins.php?mode=enable&id=syslog');
					});

					$('#cancel, #return').click(function() {
						loadPageNoHeader('plugins.php?header=false');
					});
				});
				</script>
			</td>
		</tr>
	</table>
	</form>
	<?php
}
