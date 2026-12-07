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

include(__DIR__ . '/../../include/cli_check.php');
include_once(__DIR__ . '/setup.php');

if (!syslog_connect()) {
	fwrite(STDERR, "Unable to connect to the Syslog database.\n");
	exit(1);
}

$sli = (int) read_config_option('syslog_last_incoming');
$slt = (int) read_config_option('syslog_last_total');

$line   = syslog_db_fetch_row("SHOW TABLE STATUS LIKE 'syslog_incoming'");
$i_rows = is_array($line) && isset($line['Auto_increment']) ? (int) $line['Auto_increment'] : 0;

$line       = syslog_db_fetch_row("SHOW TABLE STATUS LIKE 'syslog'");
$total_rows = is_array($line) && isset($line['Auto_increment']) ? (int) $line['Auto_increment'] : 0;

set_config_option('syslog_last_incoming', (string) $i_rows);
set_config_option('syslog_last_total', (string) $total_rows);

print 'total:' . ($total_rows - $slt) . ' incoming:' . ($i_rows - $sli);
