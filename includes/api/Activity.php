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

final class SyslogDeviceApi {
	/**
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function resolve(array $context,int $device): array {
		$names = syslog_api_device($context,$device,true);
		$db    = syslog_api_database();
		$rows  = syslog_api_rows("SELECT host_id,host FROM $db.syslog_hosts WHERE host IN (?,?) ORDER BY host_id",$names);

		if (!$rows) {
			throw new RuntimeException('NOT_FOUND');
		}

		return $rows;
	}

	/**
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function programs(array $context,int $device,int $since,int $until): array {
		return SyslogMessageApi::aggregate($context,['device_id'=>$device, 'since'=>$since, 'until'=>$until, 'limit'=>500],'program');
	}
}

final class SyslogAlertApi {
	/**
	 * Resolve threshold membership through the same source identity pair as the viewer.
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function getActive(array $context,int $device): array {
		syslog_api_authorize($context,'Rule Viewer');
		$names  = syslog_api_device($context,$device);
		$db     = syslog_api_database();
		$poller = $context['poller_id'] ?? 0;

		return syslog_api_rows("SELECT DISTINCT s.source_poller_id,s.alert_id,s.breach_key,s.breached_at,s.last_match,s.expires_at
			FROM $db.syslog_threshold_state s JOIN $db.syslog_threshold_messages tm
			ON s.source_poller_id=tm.source_poller_id AND s.breach_key=tm.breach_key
			JOIN $db.syslog m ON m.replication_source_poller_id=tm.source_poller_id AND m.replication_source_event_id=tm.source_event_id
			JOIN $db.syslog_hosts h ON h.host_id=m.host_id
			WHERE h.host IN (?,?) AND s.expires_at>? AND (s.source_poller_id=? OR CAST(? AS SIGNED)=0)
			ORDER BY s.last_match DESC,s.source_poller_id,s.breach_key",[...$names, time(), $poller, $poller]);
	}

	/**
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function messages(array $context,int $device,int $source,string $breach,int $after = 0): array {
		syslog_api_authorize($context,'Rule Viewer');
		$names = syslog_api_device($context,$device);
		$db    = syslog_api_database();

		if (($context['poller_id'] ?? $source) !== $source) {
			throw new RuntimeException('NOT_FOUND');
		}

		return syslog_api_rows("SELECT m.seq,m.logtime,m.message,h.host,m.priority_id FROM $db.syslog_threshold_messages tm
			JOIN $db.syslog m ON m.replication_source_poller_id=tm.source_poller_id AND m.replication_source_event_id=tm.source_event_id
			JOIN $db.syslog_hosts h ON h.host_id=m.host_id WHERE h.host IN (?,?) AND tm.source_poller_id=? AND tm.breach_key=?
			AND m.seq>? ORDER BY m.seq LIMIT 100",[...$names, $source, $breach, $after]);
	}

	/**
	 * Persist observed episodes while their device mapping is available.
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function observe(array $context,int $device): array {
		syslog_api_authorize($context,'Syslog Administration');

		if (syslog_api_connection()->inTransaction()) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$active = self::getActive($context,$device);
		$db     = syslog_api_database();
		$events = [];
		$poller = $context['poller_id'] ?? 0;
		$open   = syslog_api_rows("SELECT b.poller_id AS source_poller_id,b.breach_key,b.alert_id FROM $db.syslog_api_episodes b
			WHERE b.device_id=? AND b.action='triggered' AND (b.poller_id=? OR CAST(? AS SIGNED)=0)
			AND NOT EXISTS (SELECT 1 FROM $db.syslog_api_episodes r WHERE r.breach_key=b.breach_key
				AND r.poller_id=b.poller_id AND r.device_id=b.device_id AND r.action='recovered')
			AND NOT EXISTS (SELECT 1 FROM $db.syslog_threshold_state s WHERE s.source_poller_id=b.poller_id
				AND s.breach_key=b.breach_key AND s.expires_at>?)",[$device, $poller, $poller, time()]);

		foreach (['triggered'=>$active, 'recovered'=>$open] as $action=>$rows) {
			foreach ($rows as $row) {
				$key     = hash('sha256',implode(':',[$device, $row['source_poller_id'], $row['breach_key'], $action]));
				$when    = (int)($row['breached_at'] ?? time());
				$written = syslog_api_write("INSERT INTO $db.syslog_api_episodes
					(event_id,device_id,poller_id,alert_id,breach_key,action,event_time)
					SELECT ?,?,?,?,?,?,? WHERE NOT EXISTS (SELECT 1 FROM $db.syslog_api_episodes WHERE event_id=?)",
					[$key, $device, $row['source_poller_id'], $row['alert_id'], $row['breach_key'], $action, $when, $key]);

				if ($written) {
					$events[] = ['event_id'=>$key, 'action'=>$action, 'time'=>$when];
					api_plugin_hook_function('syslog_alert_' . $action, [
						'event_id'  => $key, 'time' => $when, 'id' => (int) $row['alert_id'],
						'device_id' => $device, 'poller_id' => (int) $row['source_poller_id']
					]);
				}
			}
		}

		return $events;
	}

	/**
	 * @param  array<string,mixed>       $context
	 * @return list<array<string,mixed>>
	 */
	public static function history(array $context,int $device,int $since,int $until,string $after = ''): array {
		syslog_api_authorize($context,'Rule Viewer');
		syslog_api_device($context,$device);
		$db     = syslog_api_database();
		$poller = $context['poller_id'] ?? 0;

		return syslog_api_rows("SELECT event_id,poller_id,alert_id,breach_key,action,event_time FROM $db.syslog_api_episodes
			WHERE device_id=? AND event_time>=? AND event_time<? AND event_id>? AND (poller_id=? OR CAST(? AS SIGNED)=0)
			ORDER BY event_id LIMIT 100",[$device, $since, $until, $after, $poller, $poller]);
	}
}

trait SyslogCollectorMetrics {
	/**
	 * @param  array<string,mixed> $context
	 * @param  array<string,mixed> $previous
	 * @return array<string,mixed>
	 */
	public static function observe(array $context,int $poller,array $previous = []): array {
		$health = self::getHealth($context,$poller);

		if ($health['status'] === 'unavailable') {
			return $health;
		}

		$replication = SyslogReplicationApi::get($context);

		if ($replication['state'] === 'recovering') {
			$health['status'] = 'recovering';
		}

		if (($previous['poller_id'] ?? null) === $poller && $health['status'] !== ($previous['status'] ?? null)) {
			if ($health['status'] === 'delayed') {
				syslog_api_event('syslog_collector_delayed',$poller,(string)$health['last_end'],time());
			} elseif (($previous['status'] ?? null) === 'recovering' && $health['status'] === 'current') {
				syslog_api_event('syslog_replication_recovered',$poller,(string)$health['last_end'],time());
			}
		}

		return $health + ['replication'=>$replication];
	}

	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function sample(array $context,int $device,int $minuteEnd,string $metric = 'critical_messages_per_minute'): array {
		if ($minuteEnd <= 60 || $minuteEnd > time() || $minuteEnd % 60 !== 0
			|| !in_array($metric,['critical_messages_per_minute', 'messages_received', 'replication_lag'],true)) {
			throw new InvalidArgumentException('INVALID_ARGUMENT');
		}

		syslog_api_device($context,$device);
		$poller = $context['poller_id'] ?? (int)$GLOBALS['config']['poller_id'];
		$health = self::getHealth($context,$poller);
		$value  = null;

		if ($health['status'] === 'current' && $health['last_end'] >= $minuteEnd) {
			$filter = ['device_id'=>$device, 'since'=>$minuteEnd - 60, 'until'=>$minuteEnd];
			$value  = match ($metric) {
				'critical_messages_per_minute'=> SyslogMessageApi::count($context,$filter + ['severity'=>['critical']]),
				'messages_received'           => SyslogMessageApi::count($context,$filter),
				'replication_lag'             => SyslogReplicationApi::get($context)['lag_seconds']
			};
		}

		return ['provider'=> 'syslog', 'metric'=>$metric, 'device_id'=>$device, 'interval'=>60, 'timestamp'=>$minuteEnd,
			'units'          => $metric === 'replication_lag' ? 'seconds' : 'messages', 'value'=>$value,
			'sample_id'      => "syslog:$poller:$device:$metric:$minuteEnd"];
	}
}
