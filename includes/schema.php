<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/progress.php');

// Schema and migration helpers.

/**
 * Whether Cacti core's db_table_create() accepts an array primary key.
 *
 * Cacti core mishandled an array primary key in db_table_create() before the
 * 1.2.32 release: a typo passed implode() the glue string concatenated with
 * the array instead of the column list, so creating a table with an array
 * primary fataled with "implode(): Argument #1 must be of type array, string
 * given". The fix shipped in 1.2.32, so earlier releases (back to the
 * plugin's 1.2.23 floor) need the string workaround on table creation.
 *
 * @return bool True when the running Cacti is 1.2.32 or newer.
 */
function syslog_cacti_db_array_primary_safe(): bool {
	global $config;

	if (isset($config['cacti_version']) && $config['cacti_version'] !== '') {
		$version = (string) $config['cacti_version'];
	} elseif (defined('CACTI_VERSION')) {
		$version = (string) CACTI_VERSION;
	} else {
		// Unknown version: assume the string workaround is still required.
		return false;
	}

	return version_compare($version, '1.2.32', '>=');
}

/**
 * Plugin wrapper around Cacti's db_update_table() that keeps table creation
 * working on every supported Cacti release.
 *
 * When a table does not yet exist on a Cacti older than 1.2.32, the array
 * primary key is rewritten to the back-tick joined string form the create
 * path accepts, dodging the core implode() typo. The array form is preserved
 * when the table already exists (db_update_table() reconciles the primary
 * with array_diff(), which requires an array) and on Cacti 1.2.32+ where the
 * create path is fixed.
 *
 * @param string       $table         The table to create or update.
 * @param array        $data          The Cacti table definition array.
 * @param bool         $removecolumns Whether to drop columns not in $data.
 * @param bool         $log           Whether to log failures.
 * @param object|false $db_conn       The database connection to use.
 *
 * @return bool True on success, false on failure.
 */
function syslog_db_update_table($table, $data, $removecolumns = false, $log = true, $db_conn = false) {
	global $syslog_cnn;

	static $applied = [];

	// Core caches missing tables even after CREATE, so a second db_update_table()
	// in this request would try to create the table again. Only a successful
	// creation is remembered; updates of existing tables always run so schema
	// drift is still repaired (connect and upgrade can overlap).
	$connection = is_object($db_conn) ? $db_conn : $syslog_cnn;
	$key        = (is_object($connection) ? spl_object_id($connection) : 'default') . ':' . $table;
	$definition = [$connection, $data, $removecolumns];
	$exists     = syslog_db_table_exists($table, false);

	if ($exists && isset($applied[$key]) && $applied[$key] === $definition) {
		return true;
	}

	if (isset($data['primary']) && is_array($data['primary'])
		&& !syslog_cacti_db_array_primary_safe()
		&& !$exists) {
		$data['primary'] = implode('`,`', $data['primary']);
	}

	$result = syslog_schema_progress_step(syslog_schema_progress_table_label((string) $table, (array) $data, $exists),
		static fn() => db_update_table($table, $data, $removecolumns, $log, $db_conn), $exists ? (string) $table : '');

	if ($result && !$exists) {
		$applied[$key] = $definition;
	} else {
		unset($applied[$key]);
	}

	return $result;
}

/**
 * Ensure message columns use TEXT storage.
 *
 * This type-aware migration runs from Cacti's configuration hook and alters
 * only columns that do not already use TEXT.
 *
 * @return bool
 */
function syslog_ensure_message_text(): bool {
	global $syslogdb_default;

	$tables = [
		'syslog'                    => 'TEXT NOT NULL',
		'syslog_removed'            => 'TEXT NOT NULL',
		'syslog_incoming'           => 'TEXT NOT NULL',
		'syslog_replication_output' => 'TEXT NOT NULL',
		'syslog_reports'            => 'TEXT DEFAULT NULL',
	];

	foreach ($tables as $table => $definition) {
		if (!syslog_db_table_exists($table, false)) {
			continue;
		}

		$type = syslog_db_fetch_cell_prepared(
			'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = \'message\'',
			[$syslogdb_default, $table],
			'',
			false
		);

		if (strtolower((string) $type) !== 'text'
			&& !syslog_db_execute("ALTER TABLE `$syslogdb_default`.`$table` MODIFY COLUMN `message` $definition")) {
			return false;
		}
	}

	return true;
}

/**
 * Add the digest grouping key to the archived message tables.
 *
 * Grouped views and their row counts key their results by this 32 byte
 * digest of the message instead of the full TEXT column, which keeps the
 * temporary tables used for grouping small.  Rows stored before the
 * column existed carry the empty default and fall back to computing
 * MD5(message) per row until the bounded backfill reaches them, so the
 * queries stay correct at every point of the migration.
 *
 * @return bool
 */
function syslog_ensure_message_digest_columns(): bool {
	global $syslogdb_default;

	foreach (['syslog', 'syslog_removed'] as $table) {
		if (syslog_db_table_exists($table, false)
			&& !syslog_db_column_exists($table, 'message_digest', false)) {
			if (!syslog_db_add_column($table, [
				'name'    => 'message_digest',
				'type'    => 'char(32)',
				'NULL'    => false,
				'default' => '',
				'after'   => 'message'
			], false)) {
				return false;
			}
		}
	}

	return true;
}
function syslog_ensure_replication_storage_engine(): bool {
	global $config, $syslogdb_default;

	if (!isset($config['poller_id']) || (int) $config['poller_id'] <= 1 || !syslog_remote_collector_requires_innodb()) {
		return true;
	}

	foreach (['syslog_incoming', 'syslog', 'syslog_removed'] as $table) {
		$engine = syslog_db_fetch_cell_prepared(
			'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
			[$syslogdb_default, $table],
			'',
			false
		);

		if (!is_string($engine) || $engine === '') {
			return false;
		}

		if (strcasecmp($engine, 'InnoDB') !== 0
			&& !syslog_db_execute("ALTER TABLE `$syslogdb_default`.`$table` ENGINE=InnoDB ROW_FORMAT=DYNAMIC")) {
			return false;
		}
	}

	return true;
}

/** Create the device-wide alert handling rules table on all Syslog collectors. */
function syslog_create_device_rule_table(): bool {
	global $syslogdb_default;

	return syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_device_rule` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`host` varchar(64) NOT NULL,
		`enabled` char(2) NOT NULL DEFAULT 'on',
		`mute_mode` varchar(16) NOT NULL DEFAULT 'none',
		`mute_until` int(10) unsigned NOT NULL DEFAULT '0',
		`pass_through_priority` int(10) NOT NULL DEFAULT '-1',
		`allow_maintenance` char(2) NOT NULL DEFAULT '',
		`notes` varchar(255) NOT NULL DEFAULT '',
		`user` varchar(50) NOT NULL DEFAULT '',
		`date` int(10) unsigned NOT NULL DEFAULT '0',
		PRIMARY KEY (`id`),
		UNIQUE KEY `host` (`host`),
		KEY `enabled` (`enabled`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic");
}

/**
 * Create the recommendations table when it does not exist.
 *
 * @return bool
 */
function syslog_create_recommendations_table(): bool {
	global $syslogdb_default;

	return syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_recommendations` (
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`vendor` varchar(64) NOT NULL DEFAULT '',
		`identifier` varchar(190) NOT NULL DEFAULT '',
		`component` varchar(64) NOT NULL DEFAULT '',
		`severity` tinyint(3) unsigned DEFAULT NULL,
		`message` text,
		`explanation` text,
		`recommended_action` text,
		`reference` text,
		`regex` varchar(1024) NOT NULL DEFAULT '',
		`program` varchar(64) NOT NULL DEFAULT '',
		`last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
		PRIMARY KEY (`id`),
		UNIQUE KEY `vendor_identifier` (`vendor`, `identifier`),
		KEY `identifier` (`identifier`),
		KEY `regex` (`regex`(1)))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic
		COMMENT='Syslog message recommendations'");
}

/** Create or update saved-search storage. */
function syslog_ensure_saved_search_tables(): bool {
	global $syslog_cnn;

	return syslog_db_update_table('syslog_saved_searches', [
		'type'    => 'InnoDB',
		'columns' => [
			['name' => 'id', 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true],
			['name' => 'hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''],
			['name' => 'name', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''],
			['name' => 'search', 'type' => 'text', 'NULL' => false],
			['name' => 'removal', 'type' => 'int(10)', 'NULL' => false, 'default' => '1'],
			['name' => 'grouping', 'type' => 'int(10)', 'NULL' => false, 'default' => '0'],
			['name' => 'user', 'type' => 'varchar(50)', 'NULL' => false, 'default' => ''],
			['name' => 'is_global', 'type' => 'char(2)', 'NULL' => false, 'default' => ''],
			['name' => 'date', 'type' => 'int(16)', 'NULL' => false, 'default' => '0']
		],
		'primary' => ['id'],
		'keys'    => [['name' => 'owner', 'columns' => ['user']]]
	], false, true, $syslog_cnn);
}

/** Create or update share-grant tables. */
function syslog_ensure_share_tables(): bool {
	global $syslog_cnn;

	foreach (['syslog_dashboards_perm' => 'dashboard_id', 'syslog_saved_searches_perm' => 'search_id'] as $table => $id) {
		if (!syslog_db_update_table($table, [
			'type'    => 'InnoDB',
			'columns' => [
				['name' => $id, 'type' => 'int(10)', 'NULL' => false, 'default' => '0'],
				['name' => 'type', 'type' => 'varchar(5)', 'NULL' => false, 'default' => ''],
				['name' => 'item_id', 'type' => 'int(10)', 'NULL' => false, 'default' => '0']
			],
			'primary' => [$id, 'type', 'item_id']
		], false, true, $syslog_cnn)) {
			return false;
		}
	}

	return true;
}

/** Create or update dashboard storage. */
function syslog_ensure_dashboard_tables(): bool {
	global $syslog_cnn;

	if (!syslog_db_update_table('syslog_dashboards', [
		'type'    => 'InnoDB',
		'columns' => [
			['name' => 'id', 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true],
			['name' => 'hash', 'type' => 'varchar(32)', 'NULL' => false, 'default' => ''],
			['name' => 'name', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''],
			['name' => 'user', 'type' => 'varchar(50)', 'NULL' => false, 'default' => ''],
			['name' => 'is_global', 'type' => 'char(2)', 'NULL' => false, 'default' => ''],
			['name' => 'date', 'type' => 'int(16)', 'NULL' => false, 'default' => '0'],
			['name' => 'updated', 'type' => 'int(16)', 'NULL' => false, 'default' => '0']
		],
		'primary' => ['id'],
		'keys'    => [['name' => 'owner', 'columns' => ['user']]]
	], false, true, $syslog_cnn)) {
		return false;
	}

	if (!syslog_db_update_table('syslog_dashboard_panels', [
		'type'    => 'InnoDB',
		'columns' => [
			['name' => 'id', 'type' => 'int(10)', 'NULL' => false, 'auto_increment' => true],
			['name' => 'dashboard_id', 'type' => 'int(10)', 'NULL' => false, 'default' => '0'],
			['name' => 'title', 'type' => 'varchar(128)', 'NULL' => false, 'default' => ''],
			['name' => 'expression', 'type' => 'text', 'NULL' => false],
			['name' => 'source', 'type' => 'varchar(16)', 'NULL' => false, 'default' => 'syslog'],
			['name' => 'removal', 'type' => 'int(10)', 'NULL' => false, 'default' => '1'],
			['name' => 'kind', 'type' => 'varchar(16)', 'NULL' => false, 'default' => 'timeseries'],
			['name' => 'chart', 'type' => 'varchar(16)', 'NULL' => false, 'default' => 'line'],
			['name' => 'field', 'type' => 'varchar(16)', 'NULL' => false, 'default' => 'host'],
			['name' => 'interval', 'type' => 'varchar(16)', 'NULL' => false, 'default' => 'dashboard'],
			['name' => 'timespan', 'type' => 'varchar(16)', 'NULL' => false, 'default' => 'dashboard'],
			['name' => 'top_n', 'type' => 'int(10)', 'NULL' => false, 'default' => '10'],
			['name' => 'width', 'type' => 'smallint(5)', 'unsigned' => true, 'NULL' => false, 'default' => '1'],
			['name' => 'height', 'type' => 'smallint(5)', 'unsigned' => true, 'NULL' => false, 'default' => '0'],
			['name' => 'position', 'type' => 'int(10)', 'NULL' => false, 'default' => '0'],
			['name' => 'date', 'type' => 'int(16)', 'NULL' => false, 'default' => '0']
		],
		'primary' => ['id'],
		'keys'    => [['name' => 'dashboard', 'columns' => ['dashboard_id']]]
	], false, true, $syslog_cnn)) {
		return false;
	}

	return true;
}

/** Create or update status storage. */
function syslog_ensure_status_table(): bool {
	global $syslog_cnn;

	return syslog_db_update_table('syslog_status', [
		'type'    => 'InnoDB',
		'columns' => [
			['name' => 'name', 'type' => 'varchar(64)', 'NULL' => false, 'default' => ''],
			['name' => 'value', 'type' => 'text', 'NULL' => false],
			['name' => 'updated', 'type' => 'int(16)', 'NULL' => false, 'default' => '0']
		],
		'primary' => ['name']
	], false, true, $syslog_cnn);
}

/**
 * Create the durable, Syslog-owned remote collector replication outbox.
 *
 * source_poller_id/source_event_id is the immutable distributed identity.
 * The portable payload uses incoming-table values rather than local
 * host/program surrogate IDs. Delivery is intentionally deferred.
 *
 * @return bool
 */
function syslog_create_replication_output_table(): bool {
	global $syslogdb_default;

	// The outbox carries the original event logtime and is archived on the
	// Main Collector by an exact logtime match, so it must share the message
	// tables' precision or milliseconds would be lost and the match would fail.
	$logtime_col = syslog_logtime_sql_type(syslog_resolve_logtime_precision());

	return syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_replication_output` (
		`source_poller_id` int(10) unsigned NOT NULL COMMENT 'Originating Cacti data collector ID',
		`source_event_id` bigint unsigned NOT NULL COMMENT 'Immutable local syslog_incoming sequence',
		`facility_id` int(10) unsigned default NULL COMMENT 'Portable syslog facility value',
		`priority_id` int(10) unsigned default NULL COMMENT 'Portable syslog priority value',
		`program` varchar(40) default NULL COMMENT 'Source program text',
		`logtime` $logtime_col COMMENT 'Original event timestamp',
		`host` varchar(64) default NULL COMMENT 'Source host text',
		`message` TEXT NOT NULL COMMENT 'Source message text',
		`threshold_breached` tinyint(1) unsigned DEFAULT NULL,
		`disposition` varchar(16) NOT NULL COMMENT 'Local archival target: syslog or syslog_removed',
		`created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Outbox creation time',
		`acknowledged_at` timestamp NULL DEFAULT NULL COMMENT 'Reserved for future destination acknowledgement',
		`attempts` int(10) unsigned NOT NULL DEFAULT '0' COMMENT 'Reserved for future delivery retries',
		PRIMARY KEY (`source_poller_id`, `source_event_id`),
		KEY `backlog` (`acknowledged_at`, `created_at`, `source_poller_id`, `source_event_id`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic");
}

/**
 * Create the Main Collector receipt boundary for remote Syslog delivery.
 *
 * The partitioned history tables deliberately retain their existing keys:
 * MySQL requires every unique key on a partitioned table to include the
 * partitioning column. A small unpartitioned receipt table therefore owns
 * distributed idempotency and is committed with the archival insert.
 *
 * @return bool
 */
function syslog_create_replication_receipts_table(): bool {
	global $config, $syslogdb_default;

	if (isset($config['poller_id']) && (int) $config['poller_id'] > 1) {
		return true;
	}

	return syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_replication_receipts` (
		`source_poller_id` int(10) unsigned NOT NULL,
		`source_event_id` bigint unsigned NOT NULL,
		`disposition` varchar(16) NOT NULL,
		`accepted_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
		`event_digest` char(64) DEFAULT NULL COMMENT 'Tells apart events that reuse a sequence',
		PRIMARY KEY (`source_poller_id`, `source_event_id`),
		KEY `accepted_at` (`accepted_at`),
		KEY `replication_source` (`source_poller_id`, `accepted_at`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic");
}

/** Create main-collector telemetry for the latest batch from each remote poller. */
function syslog_create_replication_collectors_table(): bool {
	global $config, $syslogdb_default;

	if (isset($config['poller_id']) && (int) $config['poller_id'] > 1) {
		return true;
	}

	return syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_replication_collectors` (
		`source_poller_id` int(10) unsigned NOT NULL,
		`last_batch_id` char(32) NOT NULL,
		`last_batch_count` int(10) unsigned NOT NULL DEFAULT '0',
		`last_received` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY (`source_poller_id`),
		KEY `last_received` (`last_received`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic");
}

/** Create the plugin-owned, expiring local recovery-worker lease table. */
function syslog_create_replication_recovery_table(): bool {
	global $syslogdb_default;

	return syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_replication_recovery` (
		`name` varchar(32) NOT NULL,
		`owner_token` char(32) NOT NULL,
		`acquired_at` int(10) unsigned NOT NULL,
		`heartbeat_at` int(10) unsigned NOT NULL,
		`pid` int(10) unsigned NOT NULL DEFAULT '0',
		PRIMARY KEY (`name`),
		KEY `heartbeat_at` (`heartbeat_at`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic");
}

/**
 * Report whether the Syslog database server is MariaDB (as opposed to MySQL).
 *
 * Millisecond (fractional second) logtime storage relies on MariaDB being able
 * to RANGE partition a TIMESTAMP(3) column by UNIX_TIMESTAMP(logtime) and still
 * prune partitions.  MySQL rejects that partition function on a fractional
 * column, so millisecond precision is only ever offered on MariaDB.
 *
 * @return bool True when the server identifies itself as MariaDB.
 */
function syslog_db_is_mariadb(): bool {
	syslog_connect();

	$database = syslog_db_fetch_row('SHOW GLOBAL VARIABLES LIKE "version"');
	$version  = is_array($database) && isset($database['Value']) ? (string) $database['Value'] : '';

	return stripos($version, 'mariadb') !== false;
}

/**
 * Return the SQL column definition for the logtime column at a given precision.
 *
 * 'ms' yields a millisecond TIMESTAMP(3); anything else yields a second
 * granularity TIMESTAMP, matching the historical definition.  The result is a
 * pure string so it can be interpolated into CREATE/ALTER statements.
 *
 * @param string $precision Either 'ms' for TIMESTAMP(3) or 'sec' for TIMESTAMP.
 *
 * @return string The column type and default clause, without the column name.
 */
function syslog_logtime_sql_type(string $precision): string {
	if ($precision === 'ms') {
		return "timestamp(3) NOT NULL DEFAULT '0000-00-00 00:00:00.000'";
	}

	return "timestamp NOT NULL DEFAULT '0000-00-00 00:00:00'";
}

/**
 * Detect the logtime precision of an existing table from its real column type.
 *
 * The actual schema is authoritative on upgrade: a fractional column type
 * (for example timestamp(3)) means 'ms', anything else means 'sec'.
 *
 * @param string $table The table whose logtime column should be inspected.
 *
 * @return string 'ms', 'sec', or '' when the column could not be read.
 */
function syslog_detect_logtime_precision(string $table): string {
	global $syslogdb_default;

	$type = syslog_db_fetch_cell_prepared(
		'SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = \'logtime\'',
		[$syslogdb_default, $table],
		'',
		false
	);

	$type = strtolower((string) $type);

	if ($type === '') {
		return '';
	}

	return (strpos($type, 'timestamp(') !== false || strpos($type, 'datetime(') !== false) ? 'ms' : 'sec';
}

/**
 * Resolve the effective logtime precision for table creation and storage.
 *
 * The existing syslog table is authoritative so an upgrade never silently
 * migrates the schema, even if the configured precision changed (that switch is
 * an explicit CLI operation, optionally preserving data). For a fresh install the
 * requested value (or stored setting) is used, defaulting to 'ms', and is
 * clamped to 'sec' on MySQL where fractional partitioning cannot prune.
 *
 * @param string $requested The requested precision ('ms'/'sec'), or '' to use
 *                          the stored setting / default.
 *
 * @return string Either 'ms' or 'sec'.
 */
function syslog_resolve_logtime_precision(string $requested = ''): string {
	if (syslog_db_table_exists('syslog', false)) {
		$detected = syslog_detect_logtime_precision('syslog');

		if ($detected !== '') {
			return $detected;
		}
	}

	if ($requested === '') {
		$requested = (string) read_config_option('syslog_install_logtime_precision');
	}

	$precision = ($requested === 'sec') ? 'sec' : 'ms';

	// MySQL cannot RANGE partition-prune a fractional TIMESTAMP(3); only
	// MariaDB supports millisecond logtime storage.
	if ($precision === 'ms' && !syslog_db_is_mariadb()) {
		$precision = 'sec';
	}

	return $precision;
}

/**
 * Create the partitioned Syslog table, including past and future partitions.
 *
 * @param string           $engine     The storage engine to create the table with.
 * @param float|int|string $days       The number of days of retention to provision.
 * @param int|string|false $ahead_days The number of days of partitions to create
 *                                     ahead of today, or false when unconfigured.
 * @param string           $precision  The logtime precision, 'ms' for TIMESTAMP(3)
 *                                     or 'sec' for TIMESTAMP (the default).
 * @param string           $granularity The partitioning level, 'hour' or 'day' (the default).
 *
 * @return bool
 */
function syslog_create_partitioned_syslog_table($engine = 'InnoDB', $days = 30, $ahead_days = 3, $precision = 'sec', $granularity = 'day'): bool {
	global $config, $syslogdb_default, $syslog_levels;

	if (!syslog_connect()) {
		return false;
	}

	$engine = syslog_validate_storage_engine($engine);

	// Guard the partition loop against non-numeric or extreme values: a
	// crafted 'days' option would otherwise loop indefinitely or emit a
	// very large DDL statement.
	$days = (int) $days;

	if ($days < 0 || $days > 365) {
		$days = 30;
	}

	if (!is_numeric($ahead_days) || (int) $ahead_days < 1 || (int) $ahead_days > 7) {
		$ahead_days = 3;
	}

	$ahead_days = (int) $ahead_days;

	// Inlined rather than delegated to syslog_logtime_sql_type() so this
	// function's body stays self-contained for the source-extraction tests.
	if ($precision === 'ms') {
		$logtime_col = "timestamp(3) NOT NULL DEFAULT '0000-00-00 00:00:00.000'";
	} else {
		$logtime_col = "timestamp NOT NULL DEFAULT '0000-00-00 00:00:00'";
	}

	if (stripos($engine, 'aria') !== false) {
		$row_format = 'ROW_FORMAT=Page';
	} else {
		$row_format = 'ROW_FORMAT=Dynamic';
	}

	$sql = "CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog` (
		facility_id int(10) unsigned default NULL,
		priority_id int(10) unsigned default NULL,
		program_id int(10) unsigned default NULL,
		host_id int(10) unsigned default NULL,
		logtime $logtime_col,
		message TEXT NOT NULL,
		message_digest char(32) NOT NULL default '',
		threshold_breached tinyint(1) unsigned DEFAULT NULL,
		seq bigint unsigned NOT NULL auto_increment,
		replication_source_poller_id int(10) unsigned default NULL,
		replication_source_event_id bigint unsigned default NULL,
		PRIMARY KEY(seq, logtime),
		INDEX `seq` (`seq`),
		INDEX `replication_source` (`replication_source_poller_id`, `replication_source_event_id`),
		INDEX logtime (logtime),
		INDEX program_id (program_id),
		INDEX host_id (host_id),
		INDEX priority_id (priority_id),
		INDEX facility_id (facility_id))
		ENGINE=$engine
		$row_format
		PARTITION BY RANGE (UNIX_TIMESTAMP(logtime))\n";

	$now = time();

	$parts = '';

	/*
	 * Partition boundaries are integer epochs computed in PHP and injected
	 * as numeric literals. This keeps both MySQL and PHP session time zones
	 * out of the equation: each boundary is the next UTC hour or midnight
	 * after the labeled period.
	 *
	 * $days counts today as one of the retained days, so history starts at
	 * UTC midnight $days - 1 days ago (today plus $days - 1 prior days =
	 * $days total). This matches the UTC calendar cutoff in
	 * syslog_partition_remove(), so the initial oldest partition still
	 * contains retained events.
	 *
	 * $days = 0 is a valid "Indefinite" retention setting (never pruned by
	 * syslog_partition_remove(), which only prunes when $days > 0); history
	 * then starts today, so today's concrete partitions always exist.
	 * Hourly tables keep at least two days ahead, like maintenance does.
	 */
	$period  = $granularity === 'hour' ? 3600 : 86400;
	$ahead   = $granularity === 'hour' ? max(2, $ahead_days) : $ahead_days;
	$today   = intdiv($now, 86400) * 86400;
	$current = intdiv($now, $period) * $period;

	for ($start = $today - max($days - 1, 0) * 86400; $start <= $current + $ahead * 86400; $start += $period) {
		$name = $granularity === 'hour' ? 'h' . gmdate('YmdH', $start) : 'd' . gmdate('Ymd', $start);

		$parts .= ($parts !== '' ? ",\n" : '(') . ' PARTITION ' . $name . ' VALUES LESS THAN (' . ($start + $period) . ')';
	}

	$parts .= ",\nPARTITION dMaxValue VALUES LESS THAN MAXVALUE);";

	return syslog_db_execute($sql . $parts);
}

/**
 * Create the Syslog database tables, dropping existing ones on truncate.
 *
 * @param array<string, mixed> $options The install options, either from the
 *                                      request, saved settings, or the Syslog
 *                                      config file.
 *
 * @return bool
 */
function syslog_setup_table_new(array $options, bool $repair = false): bool {
	global $config, $settings, $syslogdb_default, $syslog_levels, $syslog_cnn;

	if (!syslog_connect()) {
		return false;
	}

	$tables  = [];

	$syslog_levels = [
		0 => 'emerg',
		1 => 'crit',
		2 => 'alert',
		3 => 'err',
		4 => 'warn',
		5 => 'notice',
		6 => 'info',
		7 => 'debug',
		8 => 'other'
	];

	// Set default if they are not set.
	if (!cacti_sizeof($options)) {
		$options['upgrade_type'] = read_config_option('syslog_install_upgrade_type');
		$options['engine']       = read_config_option('syslog_install_engine');
		$options['db_type']      = read_config_option('syslog_install_db_type');
		$options['days']         = read_config_option('syslog_install_days');

		if (empty($options['upgrade_type'])) {
			$options['upgrade_type'] = 'upgrade';
		}

		if (empty($options['engine'])) {
			$options['engine'] = 'InnoDB';
		}

		if (empty($options['db_type'])) {
			$options['db_type'] = 'part';
		}
	}

	// Partitioned tables are the only supported architecture.  Traditional
	// (non-partitioned) tables are deprecated, so the 'trad' architecture
	// silently upgrades to partitioned table creation no matter how the
	// options were supplied (request, saved settings, or legacy config.php).
	if (!isset($options['db_type']) || $options['db_type'] != 'part') {
		if (isset($options['db_type']) && $options['db_type'] == 'trad') {
			cacti_log("SYSLOG WARNING: The 'trad' database architecture setting is deprecated.  Partitioned tables are the only supported architecture; creating partitioned tables", false, 'SYSLOG');
		}

		$options['db_type'] = 'part';
	}

	// validate some simple information
	$truncate     = !$repair && isset($options['upgrade_type']) && $options['upgrade_type'] == 'truncate';
	$engine       = syslog_install_storage_engine(isset($options['engine']) ? $options['engine'] : 'InnoDB', $options);
	$syslogexists = syslog_main_table_exists();

	// Aria is only supported on MariaDB.  If a legacy setting requests Aria
	// on MySQL, fall back to InnoDB so table creation cannot fail.
	if (stripos($engine, 'aria') !== false) {
		$database = syslog_db_fetch_row('SHOW GLOBAL VARIABLES LIKE "version"');
		$version  = is_array($database) && isset($database['Value']) ? (string) $database['Value'] : '';

		if (stripos($version, 'mariadb') === false) {
			cacti_log('SYSLOG WARNING: Aria storage engine requested on a non-MariaDB database.  Falling back to InnoDB', false, 'SYSLOG');

			$engine = 'InnoDB';
		}
	}

	// Partition retention days are required for partitioned table creation
	// regardless of how the options were supplied.  '0' is a valid value
	// (Indefinite retention) and must not be coerced.
	if (!isset($options['days']) || !is_numeric($options['days']) || (int) $options['days'] < 0) {
		$options['days'] = 30;
	}

	// Resolve the effective logtime precision.  On upgrade the existing
	// schema is authoritative (never auto-migrated here); on a fresh install
	// the requested/stored value is used, defaulting to millisecond on
	// MariaDB and clamped to second precision on MySQL.
	$precision   = syslog_resolve_logtime_precision(isset($options['logtime_precision']) ? (string) $options['logtime_precision'] : '');
	$logtime_col = syslog_logtime_sql_type($precision);

	// set table construction settings for the remote pollers
	$granularity = ($options['partitioning'] ?? read_config_option('syslog_partition_granularity')) === 'hour' ? 'hour' : 'day';

	// Repair recreates missing tables under the current settings, so their
	// history follows the effective retention, not the install-time value.
	if ($repair) {
		$retention = read_config_option('syslog_retention');

		if (is_numeric($retention) && (int) $retention >= 0) {
			$options['days'] = (int) $retention;
		}
	}

	if (!$repair) {
		set_config_option('syslog_install_upgrade_type', empty($options['upgrade_type']) ? '' : $options['upgrade_type'], true);
		set_config_option('syslog_install_engine',       $engine, true);
		set_config_option('syslog_install_db_type',      empty($options['db_type']) ? '' : $options['db_type'], true);
		set_config_option('syslog_install_days',         $options['days'], true);
		set_config_option('syslog_install_logtime_precision', $precision, true);
		set_config_option('syslog_partition_granularity', $granularity, true);
	}

	if ($truncate) {
		if (!syslog_db_execute("DROP TABLE IF EXISTS `$syslogdb_default`.`syslog`")) {
			return false;
		}
	}

	// The syslog table is created partitioned; the helper also selects the
	// matching ROW_FORMAT for the chosen engine. Check the plan against the
	// server's partition limit before creating a missing table.
	$plan_error = '';

	if (!$syslogexists || $truncate) {
		$plan_error = syslog_partition_settings_error($granularity, $options['days'], read_config_option('syslog_partition_ahead_days'), syslog_partition_server_limit());
	}

	if ($plan_error !== '') {
		cacti_log('SYSLOG ERROR: The syslog table was not created. ' . $plan_error, false, 'SYSLOG');

		return false;
	}

	if (!syslog_create_partitioned_syslog_table($engine, $options['days'], read_config_option('syslog_partition_ahead_days'), $precision, $granularity)) {
		return false;
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_alert` (
		`id` int(10) NOT NULL auto_increment,
		`hash` varchar(32) NOT NULL default '',
		`name` varchar(255) NOT NULL default '',
		`severity` int(10) UNSIGNED NOT NULL default '0',
		`method` int(10) unsigned NOT NULL default '0',
		`level` int(10) unsigned NOT NULL default '0',
		`num` int(10) unsigned NOT NULL default '1',
		`threshold_window` int(10) unsigned NOT NULL default '0',
		`threshold_unit` varchar(6) NOT NULL default 'minute',
		`threshold_recovery_minutes` int(10) unsigned NOT NULL default '5',
		`threshold_recovery_unit` varchar(6) NOT NULL default 'minute',
		`type` varchar(16) NOT NULL default '',
		`enabled` CHAR(2) default 'on',
		`repeat_alert` int(10) unsigned NOT NULL default '0',
		`cooldown_minutes` int(10) NOT NULL default '-1',
		`deduplication_minutes` int(10) NOT NULL default '-1',
		`suppression_schedule` text default NULL,
		`maintenance_mode` varchar(16) NOT NULL default 'inherit',
		`maintenance_days` varchar(32) NOT NULL default '1,2,3,4,5',
		`maintenance_start` char(5) NOT NULL default '00:00',
		`maintenance_end` char(5) NOT NULL default '00:00',
		`maintenance_datetime_start` varchar(16) NOT NULL default '',
		`maintenance_datetime_end` varchar(16) NOT NULL default '',
		`alarm_destination` varchar(16) NOT NULL default 'syslog',
		`open_ticket` CHAR(2) default '',
		`message` TEXT NOT NULL,
		`body` VARCHAR(8192) NOT NULL default '',
		`user` varchar(50) NOT NULL default '',
		`date` int(16) NOT NULL default '0',
		`email` varchar(255) default NULL,
		`notify` int(10) unsigned NOT NULL default '0',
		`command` varchar(255) default NULL,
		`recovery_command` varchar(255) default NULL,
		`notes` varchar(255) default NULL,
		PRIMARY KEY (id))
		ENGINE=InnoDB")) {
		return false;
	}

	if ($truncate) {
		if (!syslog_db_execute("DROP TABLE IF EXISTS `$syslogdb_default`.`syslog_incoming`")) {
			return false;
		}
		if (!syslog_db_execute("DROP TABLE IF EXISTS `$syslogdb_default`.`syslog_replication_output`")) {
			return false;
		}
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_incoming` (
		facility_id int(10) unsigned default NULL,
		priority_id int(10) unsigned default NULL,
		program varchar(40) default NULL,
		logtime $logtime_col,
		host varchar(64) default NULL,
		message TEXT NOT NULL,
		threshold_breached tinyint(1) unsigned DEFAULT NULL,
		seq bigint unsigned NOT NULL auto_increment,
		`status` tinyint(4) NOT NULL default '0',
		PRIMARY KEY (seq),
		INDEX program (program),
		INDEX `status` (`status`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic")) {
		return false;
	}

	if (!syslog_create_alert_counts_table()) {
		return false;
	}
	if (!syslog_create_replication_output_table()) {
		return false;
	}
	if (!syslog_create_replication_receipts_table()) {
		return false;
	}
	if (!syslog_create_replication_collectors_table()) {
		return false;
	}
	if (!syslog_create_replication_recovery_table()) {
		return false;
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_alert_suppression` (
		`alert_id` int(10) unsigned NOT NULL,
		`scope_key` varchar(255) NOT NULL,
		`dedup_hash` char(40) NOT NULL,
		`last_sent` int(10) unsigned NOT NULL default '0',
		PRIMARY KEY (`alert_id`, `scope_key`, `dedup_hash`),
		INDEX `last_sent` (`last_sent`))
		ENGINE=InnoDB")) {
		return false;
	}

	if (stripos($engine, 'aria') !== false) {
		$row_format = 'ROW_FORMAT=Page';
	} else {
		$row_format = 'ROW_FORMAT=Dynamic';
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_remove` (
		id int(10) NOT NULL auto_increment,
		`hash` varchar(32) NOT NULL default '',
		name varchar(255) NOT NULL default '',
		`type` varchar(16) NOT NULL default '',
		enabled CHAR(2) DEFAULT 'on',
		method CHAR(5) DEFAULT 'del',
		message TEXT NOT NULL,
		`user` varchar(50) NOT NULL default '',
		`date` int(16) NOT NULL default '0',
		notes varchar(255) default NULL,
		PRIMARY KEY (id))
		ENGINE=$engine
		$row_format")) {
		return false;
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_reports` (
		id int(10) NOT NULL auto_increment,
		`hash` varchar(32) NOT NULL default '',
		name varchar(255) NOT NULL default '',
		`type` varchar(16) NOT NULL default '',
		enabled CHAR(2) DEFAULT 'on',
		timespan int(16) NOT NULL default '0',
		timepart int(10) unsigned NOT NULL default '0',
		lastsent int(16) NOT NULL default '0',
		body varchar(8192) NOT NULL default '',
		message TEXT default NULL,
		`user` varchar(50) NOT NULL default '',
		`date` int(16) NOT NULL default '0',
		email varchar(255) default NULL,
		notify int(10) unsigned NOT NULL default '0',
		notes varchar(255) default NULL,
		PRIMARY KEY (id))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic")) {
		return false;
	}
	if (!syslog_db_update_table('syslog_reports', [
		'columns' => [['name' => 'body', 'type' => 'varchar(8192)', 'NULL' => false, 'default' => '', 'after' => 'lastsent']],
		'primary' => ['id']
	], false, true, $syslog_cnn)) {
		return false;
	}

	if (!syslog_ensure_status_table()) {
		return false;
	}

	if ($truncate) {
		if (!syslog_db_execute("DROP TABLE IF EXISTS `$syslogdb_default`.`syslog_hosts`")) {
			return false;
		}
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_programs` (
		`program_id` int(10) unsigned NOT NULL auto_increment,
		`program` VARCHAR(40) NOT NULL,
		`last_updated` TIMESTAMP NOT NULL default CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP,
		PRIMARY KEY (`program`),
		INDEX host_id (`program_id`),
		INDEX last_updated (`last_updated`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic
		COMMENT='Contains all programs currently in the syslog table'")) {
		return false;
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_hosts` (
		`host_id` int(10) unsigned NOT NULL auto_increment,
		`host` VARCHAR(64) NOT NULL,
		`last_updated` TIMESTAMP NOT NULL default CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP,
		PRIMARY KEY (`host`),
		INDEX host_id (`host_id`),
		INDEX last_updated (`last_updated`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic
		COMMENT='Contains all hosts currently in the syslog table'")) {
		return false;
	}

	$facilities_exists = syslog_db_table_exists('syslog_facilities', false);

	if (!$repair) {
		if (!syslog_db_execute("DROP TABLE IF EXISTS `$syslogdb_default`.`syslog_facilities`")) {
			return false;
		}
		$facilities_exists = false;
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_facilities` (
		`facility_id` int(10) unsigned NOT NULL,
		`facility` varchar(10) NOT NULL,
		`last_updated` TIMESTAMP NOT NULL default CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP,
		PRIMARY KEY  (`facility_id`),
		INDEX last_updated (`last_updated`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic")) {
		return false;
	}

	if (!$facilities_exists) {
		if (!syslog_db_execute("INSERT INTO `$syslogdb_default`.`syslog_facilities` (facility_id, facility) VALUES
		(0,'kern'), (1,'user'), (2,'mail'), (3,'daemon'), (4,'auth'), (5,'syslog'), (6,'lpd'), (7,'news'),
		(8,'uucp'), (9,'crond'), (10,'authpriv'), (11,'ftpd'), (12,'ntpd'), (13,'logaudit'), (14,'logalert'),
		(15,'crond'), (16,'local0'), (17,'local1'), (18,'local2'), (19,'local3'), (20,'local4'), (21,'local5'),
		(22,'local6'), (23,'local7')")) {
			return false;
		}
	}

	$priorities_exists = syslog_db_table_exists('syslog_priorities', false);

	if (!$repair) {
		if (!syslog_db_execute("DROP TABLE IF EXISTS `$syslogdb_default`.`syslog_priorities`")) {
			return false;
		}
		$priorities_exists = false;
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_priorities` (
		`priority_id` int(10) unsigned NOT NULL,
		`priority` varchar(10) NOT NULL,
		`last_updated` TIMESTAMP NOT NULL default CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP,
		PRIMARY KEY (`priority_id`),
		INDEX last_updated (`last_updated`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic")) {
		return false;
	}

	if (!$priorities_exists) {
		if (!syslog_db_execute("INSERT INTO `$syslogdb_default`.`syslog_priorities` (priority_id, priority) VALUES
		(0,'emerg'), (1,'alert'), (2,'crit'), (3,'err'), (4,'warning'), (5,'notice'), (6,'info'), (7,'debug'), (8,'other')")) {
			return false;
		}
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_host_facilities` (
		`host_id` int(10) unsigned NOT NULL,
		`facility_id` int(10) unsigned NOT NULL,
		`last_updated` TIMESTAMP NOT NULL default CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP,
		PRIMARY KEY  (`host_id`,`facility_id`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic")) {
		return false;
	}

	if ($truncate) {
		if (!syslog_db_execute("DROP TABLE IF EXISTS `$syslogdb_default`.`syslog_removed`")) {
			return false;
		}
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_removed` LIKE `$syslogdb_default`.`syslog`")) {
		return false;
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_logs` (
		alert_id int(10) unsigned not null default '0',
		logseq bigint unsigned NOT NULL,
		logtime TIMESTAMP NOT NULL default '0000-00-00 00:00:00',
		logmsg varchar(1024) default NULL,
		host varchar(64) default NULL,
		facility_id int(10) unsigned default NULL,
		priority_id int(10) unsigned default NULL,
		program_id int(10) unsigned default NULL,
		count integer unsigned NOT NULL default '0',
		html blob default NULL,
		seq bigint unsigned NOT NULL auto_increment,
		replication_source_poller_id int(10) unsigned default NULL,
		replication_source_event_id bigint unsigned default NULL,
		PRIMARY KEY (seq),
		UNIQUE INDEX `replication_source` (`replication_source_poller_id`, `replication_source_event_id`, `logtime`),
		INDEX `logseq` (`logseq`),
		INDEX `program_id` (`program_id`),
		INDEX `alert_id` (`alert_id`),
		INDEX `host` (`host`),
		INDEX `logtime` (`logtime`),
		INDEX `priority_id` (`priority_id`),
		INDEX `facility_id` (`facility_id`))
		ENGINE=InnoDB
		ROW_FORMAT=Dynamic")) {
		return false;
	}

	if (!syslog_ensure_saved_search_tables()) {
		return false;
	}
	if (!syslog_ensure_share_tables()) {
		return false;
	}
	if (!syslog_ensure_dashboard_tables()) {
		return false;
	}
	if (!syslog_create_device_rule_table()) {
		return false;
	}
	if (!syslog_create_recommendations_table()) {
		return false;
	}

	if (!$repair) {
		syslog_dashboard_seed_default();
	}

	if (!$repair) {
		if (!isset($settings['syslog'])) {
			syslog_config_settings();
		}

		foreach ($settings['syslog'] as $name => $values) {
			if (isset($values['default']) && db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', [$name]) === false) {
				set_config_option($name, $values['default']);
			}
		}
		set_config_option('syslog_install_upgrade_type', 'upgrade');
	}

	return true;
}

/** Create collector-local threshold counts and active-episode storage. */
function syslog_create_alert_counts_table(): bool {
	global $syslogdb_default;

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_alert_counts` (
		`alert_id` int(10) unsigned NOT NULL,
		`rule_hash` char(40) NOT NULL,
		`scope_key` varchar(64) NOT NULL,
		`observed_at` bigint unsigned NOT NULL,
		`matches` bigint unsigned NOT NULL,
		PRIMARY KEY (`alert_id`, `rule_hash`, `scope_key`, `observed_at`),
		INDEX `observed_at` (`observed_at`)) ENGINE=InnoDB")) {
		return false;
	}
	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_threshold_state` (
		`source_poller_id` int(10) unsigned NOT NULL,
		`alert_id` int(10) unsigned NOT NULL,
		`scope_key` varchar(64) NOT NULL,
		`rule_hash` char(40) NOT NULL,
		`rule_date` bigint unsigned NOT NULL,
		`breach_key` char(32) NOT NULL,
		`breached_at` bigint unsigned DEFAULT NULL,
		`recovery_context` mediumtext DEFAULT NULL,
		`last_match` bigint unsigned NOT NULL,
		`expires_at` bigint unsigned NOT NULL,
		PRIMARY KEY (`source_poller_id`, `alert_id`, `scope_key`),
		UNIQUE KEY `episode` (`source_poller_id`, `breach_key`),
		KEY `expires_at` (`expires_at`)) ENGINE=InnoDB")) {
		return false;
	}
	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_threshold_messages` (
		`source_poller_id` int(10) unsigned NOT NULL,
		`source_event_id` bigint unsigned NOT NULL,
		`breach_key` char(32) NOT NULL,
		PRIMARY KEY (`source_poller_id`, `source_event_id`, `breach_key`),
		KEY `episode` (`source_poller_id`, `breach_key`)) ENGINE=InnoDB")) {
		return false;
	}

	if (!syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`syslog_threshold_recovery_queue` (
		`source_poller_id` int(10) unsigned NOT NULL,
		`breach_key` char(32) NOT NULL,
		`alert_id` int(10) unsigned NOT NULL,
		`rule_date` bigint unsigned NOT NULL,
		`context` mediumtext NOT NULL,
		`attempts` int(10) unsigned NOT NULL DEFAULT 0,
		`available_at` bigint unsigned NOT NULL,
		PRIMARY KEY (`source_poller_id`, `breach_key`),
		KEY `available_at` (`source_poller_id`, `available_at`)) ENGINE=InnoDB")) {
		return false;
	}

	return true;
}

/** Complete an interrupted install or upgrade without dropping existing data. */
function syslog_ensure_table_structures(): bool {
	global $config, $syslog_cnn, $syslogdb_default;

	require_once(__DIR__ . '/settings.php');

	$tables = [
		'syslog', 'syslog_alert', 'syslog_incoming', 'syslog_alert_suppression', 'syslog_alert_counts',
		'syslog_threshold_state', 'syslog_threshold_messages', 'syslog_threshold_recovery_queue',
		'syslog_remove', 'syslog_reports', 'syslog_status', 'syslog_programs',
		'syslog_hosts', 'syslog_facilities', 'syslog_priorities', 'syslog_host_facilities',
		'syslog_removed', 'syslog_logs', 'syslog_device_rule', 'syslog_recommendations',
		'syslog_replication_output', 'syslog_replication_recovery'
	];

	if ((int) $config['poller_id'] <= 1) {
		$tables[] = 'syslog_replication_receipts';
		$tables[] = 'syslog_replication_collectors';
	}
	$rebuilt = false;

	foreach ($tables as $table) {
		if (!syslog_db_table_exists($table, false)) {
			// A partition rebuild renames the message tables while it is
			// registered as the ('syslog', 'master') process; never recreate a
			// table underneath it. If this process is not already that master,
			// register as it so a concurrent run or rebuild excludes us.
			$borrowed = empty($GLOBALS['syslog_master_registered']);

			if ($borrowed && !syslog_master_claim((int) $config['poller_id'], 1200)) {
				cacti_log("NOTE: Missing Syslog table '$table' was not repaired while a processing run or partition rebuild is active.", false, 'SYSLOG');

				return false;
			}

			if ($borrowed) {
				$GLOBALS['syslog_master_registered'] = true;

				// A fatal error skips the finally below, and a web worker outlives its request.
				register_shutdown_function('unregister_process', 'syslog', 'master', (int) $config['poller_id'], getmypid());
			}

			try {
				if (!syslog_setup_table_new([], true)) {
					return false;
				}
			} finally {
				if ($borrowed) {
					syslog_master_release((int) $config['poller_id']);
					unset($GLOBALS['syslog_master_registered']);
				}
			}

			$rebuilt = true;

			break;
		}
	}

	// Append the column so eligible servers can add it instantly; do not backfill history.
	foreach (['syslog', 'syslog_removed', 'syslog_incoming', 'syslog_replication_output'] as $table) {
		if (!syslog_db_add_column($table, [
			'name' => 'threshold_breached', 'type' => 'tinyint(1)', 'unsigned' => true, 'NULL' => true
		])) {
			return false;
		}
	}

	foreach (['syslog', 'syslog_removed', 'syslog_logs'] as $table) {
		foreach (['replication_source_poller_id' => 'int(10)', 'replication_source_event_id' => 'bigint'] as $name => $type) {
			if (!syslog_db_add_column($table, ['name' => $name, 'type' => $type, 'unsigned' => true, 'NULL' => true])) {
				return false;
			}
		}

		// The Main Collector keeps each alarm a Remote Data Collector sends once; the time
		// tells a remote's reused alarm numbers apart after it is reinstalled.
		$index = $table === 'syslog_logs'
			? 'ADD UNIQUE INDEX `replication_source` (`replication_source_poller_id`, `replication_source_event_id`, `logtime`)'
			: 'ADD INDEX `replication_source` (`replication_source_poller_id`, `replication_source_event_id`)';

		if (!syslog_replication_source_index_exists($table)
			&& !syslog_replication_source_index_add($table, "ALTER TABLE `$syslogdb_default`.`$table` $index")) {
			return false;
		}
	}

	// Receipts stored before the digest existed keep NULL and are compared with the archived message.
	if ((int) $config['poller_id'] <= 1) {
		if (!syslog_db_add_column('syslog_replication_receipts', ['name' => 'event_digest', 'type' => 'char(64)', 'NULL' => true])) {
			return false;
		}

		// Each remote collector removes its own old receipts through this index.
		if (!syslog_replication_source_index_exists('syslog_replication_receipts')
			&& !syslog_replication_source_index_add('syslog_replication_receipts', "ALTER TABLE `$syslogdb_default`.`syslog_replication_receipts` ADD INDEX `replication_source` (`source_poller_id`, `accepted_at`)")) {
			return false;
		}
	}

	if (!syslog_db_add_column('syslog_threshold_state', ['name' => 'breached_at', 'type' => 'bigint', 'unsigned' => true, 'NULL' => true])) {
		return false;
	}

	if (!syslog_db_add_column('syslog_threshold_state', ['name' => 'recovery_context', 'type' => 'mediumtext', 'NULL' => true])) {
		return false;
	}

	// Pattern recommendations; existing records stay identifier records.
	foreach ([['name' => 'regex', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => ''],
		['name' => 'program', 'type' => 'varchar(64)', 'NULL' => false, 'default' => '']] as $column) {
		if (!syslog_db_add_column('syslog_recommendations', $column)) {
			return false;
		}
	}

	$regex_index = syslog_db_fetch_cell_prepared(
		'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
		[$syslogdb_default, 'syslog_recommendations', 'regex'],
		'',
		false
	);

	if (!(int) $regex_index
		&& !syslog_db_execute("ALTER TABLE `$syslogdb_default`.`syslog_recommendations` ADD INDEX `regex` (`regex`(1))")) {
		return false;
	}

	// Repair these columns even when the installed plugin version is unchanged.
	if (syslog_db_update_table('syslog_alert', ['columns' => [
		['name' => 'threshold_window', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'num'],
		['name' => 'threshold_unit', 'type' => 'varchar(6)', 'NULL' => false, 'default' => 'minute', 'after' => 'threshold_window'],
		['name' => 'threshold_recovery_minutes', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '5', 'after' => 'threshold_unit'],
		['name' => 'threshold_recovery_unit', 'type' => 'varchar(6)', 'NULL' => false, 'default' => 'minute', 'after' => 'threshold_recovery_minutes'],
		['name' => 'alarm_destination', 'type' => 'varchar(16)', 'NULL' => false, 'default' => 'syslog'],
		['name' => 'recovery_command', 'type' => 'varchar(255)', 'NULL' => true]
	], 'primary' => ['id']], false, true, $syslog_cnn) === false) {
		return false;
	}

	if (!$rebuilt && (!syslog_ensure_status_table()
		|| !syslog_ensure_saved_search_tables()
		|| !syslog_ensure_share_tables()
		|| !syslog_ensure_dashboard_tables())) {
		return false;
	}

	// Match the 50-character username limit in supported Cacti 1.2 releases.
	foreach (['syslog_alert', 'syslog_remove', 'syslog_reports', 'syslog_device_rule'] as $table) {
		if (syslog_db_update_table($table, ['columns' => [
			['name' => 'user', 'type' => 'varchar(50)', 'NULL' => false, 'default' => '']
		], 'primary' => ['id']], false, true, $syslog_cnn) === false) {
			return false;
		}
	}

	if (!syslog_ensure_message_digest_columns()) {
		return false;
	}

	$tables = array_merge($tables, [
		'syslog_saved_searches', 'syslog_saved_searches_perm',
		'syslog_dashboards', 'syslog_dashboards_perm', 'syslog_dashboard_panels'
	]);

	foreach ($tables as $table) {
		if (!syslog_db_table_exists($table, false)) {
			cacti_log("SYSLOG ERROR: Schema upgrade did not create $table", false, 'SYSLOG');

			return false;
		}
	}

	return true;
}

/**
 * Return whether a table has the replication source index.
 *
 * The transfer's duplicate check probes it once per incoming row, and alarms
 * from Remote Data Collectors are kept once each by it, so schema repair adds
 * it and the schema CLI audit requires it. On the Main Collector's receipts it
 * finds the old receipts of one remote collector.
 *
 * @param string $table syslog, syslog_removed, syslog_logs or syslog_replication_receipts.
 *
 * @return bool
 */
function syslog_replication_source_index_exists(string $table): bool {
	global $syslogdb_default;

	return (bool) syslog_db_fetch_cell_prepared(
		'SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
		[$syslogdb_default, $table, 'replication_source'],
		'',
		false
	);
}

/**
 * Add the replication source index to a table.
 *
 * Another session can be building the same index, for example a poller run
 * repairing the schema beside cli/syslog_schema.php: until it commits the
 * index is not listed, and this statement then fails on the name it took.
 * The index existing afterwards is the result wanted, so that is no error.
 * Core keeps the failed statement's error in $database_last_error, which the
 * CLI audit treats as a failure, so the value from before the ALTER is put
 * back; an earlier real error is kept.
 *
 * @param string $table syslog, syslog_removed, syslog_logs or syslog_replication_receipts.
 * @param string $sql   The ALTER TABLE statement that adds the index.
 *
 * @return bool Whether the table has the index.
 */
function syslog_replication_source_index_add(string $table, string $sql): bool {
	return syslog_schema_progress_sql($sql, static function () use ($table, $sql): bool {
		global $syslog_cnn, $database_last_error;

		$previous_error = $database_last_error ?? '';

		if (db_execute($sql, false, $syslog_cnn)) {
			return true;
		}

		if (syslog_replication_source_index_exists($table)) {
			$database_last_error = $previous_error;

			return true;
		}

		cacti_log("SYSLOG ERROR: Unable to add the replication_source index to $table: " . ($database_last_error ?? 'unknown error'), false, 'SYSTEM');

		return false;
	});
}
