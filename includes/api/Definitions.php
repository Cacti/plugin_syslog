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

/** @param array<string,mixed> $context */
function syslog_api_editor(array $context): int {
	syslog_api_authorize($context,'Rule Viewer');
	$user = syslog_api_authorize($context,'Rule Administrator');

	if (!syslog_allow_edits()) {
		throw new RuntimeException('FORBIDDEN');
	}

	return $user;
}

trait SyslogRuleValidation {
	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $document
	 */
	public static function validate(array $context,string $kind,array $document): bool {
		syslog_api_editor($context);
		$rule  = ['type'=>'filter', 'message'=>json_encode($document) ?: ''];
		$prior = $GLOBALS['syslog_rule_filter_error'] ?? null;

		try {
			return match ($kind) {
				'alert'  => !empty(syslog_get_alert_sql($rule,0,false,true)['sql']),
				'removal'=> !empty(syslog_get_removal_rule_sql($rule,'syslog_incoming','',false)['sql']),
				default  => throw new InvalidArgumentException('INVALID_ARGUMENT')
			};
		} finally {
			$GLOBALS['syslog_rule_filter_error'] = $prior;
		}
	}
}

final class SyslogReportApi {
	/**
	 * @param array<string,mixed> $context
	 * @param array<string,mixed> $document
	 */
	public static function validate(array $context,array $document): bool {
		syslog_api_editor($context);
		$prior = $GLOBALS['syslog_rule_filter_error'] ?? null;

		try {
			$rule = ['type'=>'filter', 'message'=>json_encode($document) ?: ''];

			return !empty(syslog_get_report_sql($rule));
		} finally {
			$GLOBALS['syslog_rule_filter_error'] = $prior;
		}
	}

	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function get(array $context,int $id): array {
		syslog_api_authorize($context,'Rule Viewer');
		$db   = syslog_api_database();
		$rows = syslog_api_rows("SELECT id,name,message,timespan,timepart,enabled,lastsent FROM $db.syslog_reports WHERE id=? AND type='filter'",[$id]);

		if (!$rows) {
			throw new RuntimeException('NOT_FOUND');
		}

		return $rows[0];
	}

	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $document
	 * @return array<string,mixed>
	 */
	public static function preview(array $context,int $device,array $document,int $limit = 10): array {
		return self::run($context,$device,$document,0,2147483647,$limit,true);
	}

	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function generate(array $context,int $device,int $id,int $since,int $until,int $limit = 100): array {
		$row = self::get($context,$id);

		return self::run($context,$device,json_decode($row['message'],true) ?: [],$since,$until,$limit,false);
	}

	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $document
	 * @return array<string,mixed>
	 */
	private static function run(array $context,int $device,array $document,int $since,int $until,int $limit,bool $preview): array {
		syslog_api_authorize($context,'Rule Viewer');
		$names = syslog_api_device($context,$device);
		$db    = syslog_api_database();

		if ($since < 0 || $until <= $since || $limit < 1 || $limit > ($preview ? SYSLOG_RULE_PREVIEW_MAX_ROWS : 500)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$rule   = ['type'=>'filter', 'message'=>json_encode($document) ?: ''];
		$source = "SELECT m.* FROM $db.syslog m JOIN $db.syslog_hosts h ON h.host_id=m.host_id
			WHERE h.host IN (?,?)";
		$source .= $preview ? ' ORDER BY m.seq DESC LIMIT ' . SYSLOG_RULE_PREVIEW_HISTORY_ROWS : ' AND m.logtime>=FROM_UNIXTIME(?) AND m.logtime<FROM_UNIXTIME(?)';
		$params = [];
		$sql    = syslog_get_report_sql($rule,$params,"($source)");

		if ($sql === '') {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		$params = $preview ? [...$names, ...$params] : [...$names, $since, $until, ...$params];
		$count  = syslog_api_rows("SELECT COUNT(*) AS matches_found FROM ($sql) report_rows",$params);

		if (!$count) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return ['count'=>(int)$count[0]['matches_found'], 'rows'=>syslog_api_rows("$sql ORDER BY sl.logtime DESC,sl.seq DESC LIMIT $limit",$params)];
	}
}

final class SyslogSearchApi {
	/**
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function list(array $context,int $after = 0): array {
		$user   = syslog_api_authorize($context,'Syslog User');
		$db     = syslog_api_database();
		$groups = syslog_user_group_ids($user);
		$params = [$after, get_username($user), $user];
		$grant  = "(p.type='user' AND p.item_id=?) OR p.type='all'";

		if ($groups) {
			$grant .= " OR (p.type='group' AND p.item_id IN (" . implode(',',array_fill(0,count($groups),'?')) . '))';
			array_push($params,...$groups);
		}

		return syslog_api_rows("SELECT s.id,s.name,s.search,s.removal,s.`grouping`,s.is_global FROM $db.syslog_saved_searches s
			WHERE s.id>? AND (s.`user`=? OR s.is_global='on' OR EXISTS (SELECT 1 FROM $db.syslog_saved_searches_perm p
			WHERE p.search_id=s.id AND ($grant))) ORDER BY s.id LIMIT 100",$params);
	}
}
