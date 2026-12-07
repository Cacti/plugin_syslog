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

require_once(__DIR__ . '/progress.php');

/**
 * syslog_db_connect_real - makes a connection to the database server
 *
 * @param string     $host        The hostname of the database server,
 *                                'localhost' if the database server is running
 *                                on this machine
 * @param string     $user        The username to connect to the database server as
 * @param string     $pass        The password to connect to the database server with
 * @param string     $db_name     The name of the database to connect to
 * @param string     $db_type     The type of database server to connect to, only 'mysql' is currently supported
 * @param int|string $port        The database port.  Defaults to 3306
 * @param int|string $retries     The number a time the server should attempt to connect before failing
 * @param bool       $db_ssl      true or false, is the database using ssl
 * @param string     $db_ssl_key  The path to the ssl key file
 * @param string     $db_ssl_cert The path to the ssl cert file
 * @param string     $db_ssl_ca   The path to the ssl ca file
 *
 * @return PDO|false connection for success, or bool false for error
 */
function syslog_db_connect_real($host, $user, $pass, $db_name, $db_type, $port = '3306', $retries = 20, $db_ssl = false,
	$db_ssl_key = '', $db_ssl_cert = '', $db_ssl_ca = '') {
	return db_connect_real($host, $user, $pass, $db_name, $db_type, (int) $port, (int) $retries, $db_ssl, $db_ssl_key, $db_ssl_cert, $db_ssl_ca);
}

/**
 * syslog_db_close - closes the open connection
 *
 * @param PDO $syslog_cnn The connection object to connect to
 *
 * @return bool the result of the close command
 */
function syslog_db_close($syslog_cnn): bool {
	return db_close($syslog_cnn);
}

/**
 * syslog_db_execute - run an sql query and do not return any output
 *
 * @param string $sql The sql query to execute
 * @param bool   $log Whether to log error messages, defaults to true
 *
 * @return bool true for success, false for error
 */
function syslog_db_execute($sql, $log = true): bool {
	global $syslog_cnn;

	return syslog_schema_progress_sql((string) $sql, static fn(): bool => (bool) db_execute($sql, $log, $syslog_cnn));
}

/**
 * syslog_db_execute_prepared - run an sql query and do not return any output
 *
 * @param string           $sql   The sql query to execute
 * @param array<int,mixed> $parms The sql params for the prepare
 * @param bool             $log   Whether to log error messages, defaults to true
 *
 * @return bool true for success, false for error
 */
function syslog_db_execute_prepared($sql, $parms = [], $log = true): bool {
	global $syslog_cnn;

	return syslog_schema_progress_sql((string) $sql, static fn(): bool => (bool) db_execute_prepared($sql, $parms, $log, $syslog_cnn));
}

/**
 * syslog_db_fetch_cell - run a 'select' sql query and return the first column of the
 * first row found
 *
 * @param string $sql      The sql query to execute
 * @param string $col_name Use this column name instead of the first one
 * @param bool   $log      Whether to log error messages, defaults to true
 *
 * @return mixed The output of the sql query as a single variable
 */
function syslog_db_fetch_cell($sql, $col_name = '', $log = true) {
	global $syslog_cnn;

	return db_fetch_cell($sql, $col_name, $log, $syslog_cnn);
}

/**
 * syslog_db_fetch_cell_prepared - run a 'select' sql query and return the first column of the
 * first row found
 *
 * @param string           $sql      The sql query to execute
 * @param array<int,mixed> $params   An array of parameters
 * @param string           $col_name Use this column name instead of the first one
 * @param bool             $log      Whether to log error messages, defaults to true
 *
 * @return mixed The output of the sql query as a single variable
 */
function syslog_db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true) {
	global $syslog_cnn;

	return db_fetch_cell_prepared($sql, $params, $col_name, $log, $syslog_cnn);
}

/**
 * syslog_db_fetch_row - run a 'select' sql query and return the first row found
 *
 * @param string $sql The sql query to execute
 * @param bool   $log Whether to log error messages, defaults to true
 *
 * @return array<string, mixed>|false The first row of the result as a hash
 */
function syslog_db_fetch_row($sql, $log = true) {
	global $syslog_cnn;

	return db_fetch_row($sql, $log, $syslog_cnn);
}

/**
 * syslog_db_fetch_row_prepared - run a 'select' sql query and return the first row found
 *
 * @param string           $sql    The sql query to execute
 * @param array<int,mixed> $params An array of parameters
 * @param bool             $log    Whether to log error messages, defaults to true
 *
 * @return array<string, mixed>|false The first row of the result as a hash
 */
function syslog_db_fetch_row_prepared($sql, $params = [], $log = true) {
	global $syslog_cnn;

	return db_fetch_row_prepared($sql, $params, $log, $syslog_cnn);
}

/**
 * syslog_db_fetch_assoc - run a 'select' sql query and return all rows found
 *
 * @param string $sql The sql query to execute
 * @param bool   $log Whether to log error messages, defaults to true
 *
 * @return list<array<string, mixed>>|false The entire result set as a multi-dimensional hash
 */
function syslog_db_fetch_assoc($sql, $log = true) {
	global $syslog_cnn;

	return db_fetch_assoc($sql, $log, $syslog_cnn);
}

/**
 * syslog_db_fetch_assoc_prepared - run a 'select' sql query and return all rows found
 *
 * @param string           $sql    The sql query to execute
 * @param array<int,mixed> $params An array of parameters
 * @param bool             $log    Whether to log error messages, defaults to true
 *
 * @return list<array<string, mixed>>|false The entire result set as a multi-dimensional hash
 */
function syslog_db_fetch_assoc_prepared($sql, $params = [], $log = true) {
	global $syslog_cnn;

	return db_fetch_assoc_prepared($sql, $params, $log, $syslog_cnn);
}

/**
 * syslog_db_fetch_insert_id - get the last insert_id or auto incriment
 *
 * @return int The id of the last auto incriment row that was created
 */
function syslog_db_fetch_insert_id(): int {
	global $syslog_cnn;

	return db_fetch_insert_id($syslog_cnn);
}

/**
 * syslog_db_replace - replaces the data contained in a particular row
 *
 * @param string               $table_name  The name of the table to make the replacement in
 * @param array<string, mixed> $array_items An array containing each column -> value mapping in the row
 * @param string|array<string> $keyCols     The name of the column containing the primary key
 *
 * @return int|false The auto incriment id column (if applicable), or false for error
 */
function syslog_db_replace($table_name, $array_items, $keyCols) {
	global $syslog_cnn;

	return db_replace($table_name, $array_items, $keyCols, $syslog_cnn);
}

/**
 * syslog_sql_save - saves data to an sql table
 *
 * @param array<string, mixed>|string $array_items An array containing each column -> value mapping in the row
 * @param string                      $table_name  The name of the table to make the replacement in
 * @param string|array<string>        $key_cols    The primary key(s)
 * @param bool                        $autoinc     Is the primary key autoinc
 *
 * @return int|false The auto incriment id column (if applicable)
 */
function syslog_sql_save($array_items, $table_name, $key_cols = 'id', $autoinc = true) {
	global $syslog_cnn;

	/**
	 * The Syslog connection's default database is always the Syslog database
	 * (use_cacti_db connects to $database_default, a separate config connects
	 * to $syslogdb_default), so the qualifier is redundant here. Cacti 1.2.31
	 * rejects qualified names in db_get_table_column_types() via
	 * db_is_safe_identifier(), which made every sql_save() on a qualified
	 * table fail with "Column ... does not exist". The unqualified name also
	 * keeps sql_save()'s own db_table_exists() check on the same database.
	 */
	if (is_string($table_name) && preg_match("/^[`]{0,1}[\w_]+[`]{0,1}\.[`]{0,1}(?<table>[\w_]+)[`]{0,1}$/", $table_name, $matches)) {
		$table_name = $matches['table'];
	}

	return sql_save($array_items, $table_name, $key_cols, $autoinc, $syslog_cnn);
}

/**
 * syslog_db_table_exists - checks whether a table exists
 *
 * @param string $table The name of the table
 * @param bool   $log   Whether to log error messages, defaults to true
 *
 * @return bool true if the table exists, false otherwise
 */
function syslog_db_table_exists($table, $log = true): bool {
	global $syslog_cnn;

	preg_match("/([`]{0,1}(?<database>[\w_]+)[`]{0,1}\.){0,1}[`]{0,1}(?<table>[\w_]+)[`]{0,1}/", $table, $matches);

	if ($matches !== false && array_key_exists('table', $matches)) {
		$sql = 'SHOW TABLES LIKE \'' . $matches['table'] . '\'';

		return (bool) db_fetch_cell($sql, '', $log, $syslog_cnn);
	}

	return false;
}

/**
 * syslog_db_column_exists - checks whether a column exists in a table
 *
 * @param string $table  The name of the table
 * @param string $column The name of the column
 * @param bool   $log    Whether to log error messages, defaults to true
 *
 * @return bool true if the column exists, false otherwise
 */
function syslog_db_column_exists($table, $column, $log = true): bool {
	global $syslog_cnn;

	return db_column_exists($table, $column, $log, $syslog_cnn);
}

/**
 * syslog_db_add_column - adds a column to a table
 *
 * @param string               $table  The name of the table
 * @param array<string, mixed> $column The column definition
 * @param bool                 $log    Whether to log error messages, defaults to true
 *
 * @return bool true if the column was added, false otherwise
 */
function syslog_db_add_column($table, $column, $log = true): bool {
	global $syslog_cnn;

	$add = static fn(): bool => (bool) db_add_column($table, $column, $log, $syslog_cnn);

	// db_add_column() skips an existing column, so only a real addition is reported.
	if (!syslog_schema_progress_enabled() || syslog_db_column_exists($table, $column['name'], false)) {
		return $add();
	}

	return syslog_schema_progress_sql('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column['name'] . '`', $add);
}

/**
 * syslog_db_affected_rows - return the number of rows affected by the last transaction
 *
 * @return int|false The number of rows affected by the last transaction, or false on error
 */
function syslog_db_affected_rows() {
	global $syslog_cnn;

	return db_affected_rows($syslog_cnn);
}
