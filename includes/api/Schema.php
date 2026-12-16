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
 * Install the same three InnoDB tables on main and remote collectors.
 * Only the plugin's packaged DDL is read, and every table is qualified
 * because the active Cacti database may differ from the Syslog database.
 *
 * @return bool Whether all of the required tables could be created
 */
function syslog_create_api_tables(): bool {
	global $syslogdb_default;

	$ddl    = file_get_contents(__DIR__ . '/storage.sql');
	$tables = ['syslog_api_providers', 'syslog_api_receipts', 'syslog_api_episodes'];

	foreach (explode(';', trim((string) $ddl, " \t\r\n;")) as $statement) {
		$table  = array_shift($tables);
		$prefix = 'CREATE TABLE IF NOT EXISTS ' . $table;

		if (!$table || !str_starts_with(trim($statement), $prefix . ' (')
			|| !syslog_db_execute("CREATE TABLE IF NOT EXISTS `$syslogdb_default`.`$table`" . substr(trim($statement), strlen($prefix)))) {
			return false;
		}
	}

	return !$tables;
}
