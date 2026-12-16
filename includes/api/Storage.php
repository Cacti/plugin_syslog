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

/** @internal */
function syslog_api_connection(): PDO {
	global $syslog_cnn;

	if (!$syslog_cnn instanceof PDO) {
		throw new RuntimeException('UNAVAILABLE');
	}

	return $syslog_cnn;
}

/** @param array<mixed> $params */
function syslog_api_write(string $sql,array $params): int {
	// Never let a missing dedicated handle fall back to Cacti's connection.
	syslog_api_connection();

	try {
		if (!syslog_db_execute_prepared($sql, $params, false)) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$count = syslog_db_affected_rows();

		if ($count === false) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return (int) $count;
	} catch (Throwable $error) {
		throw new RuntimeException('UNAVAILABLE');
	}
}

function syslog_api_atomic(callable $work): mixed {
	$db = syslog_api_connection();

	if ($db->inTransaction()) {
		throw new RuntimeException('UNAVAILABLE');
	}

	try {
		if (!$db->beginTransaction()) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$result = $work();

		if (!$db->commit()) {
			throw new RuntimeException('UNAVAILABLE');
		}

		return $result;
	} catch (Throwable $error) {
		if (syslog_api_connection()->inTransaction()) {
			$db->rollBack();
		}

		throw $error instanceof PDOException ? new RuntimeException('UNAVAILABLE') : $error;
	}
}

/** @internal */
function syslog_api_event(string $hook,int $id,string $event,int $time): void {
	api_plugin_hook_function($hook,['event_id'=>hash('sha256',"$hook:$id:$event"), 'time'=>$time, 'id'=>$id]);
}

final class SyslogIngestionApi {
	/**
	 * Validate first, then enqueue in the same transaction as the receipt.
	 *
	 * @param  array<string,mixed>       $context
	 * @param  list<array<string,mixed>> $records
	 * @return list<array<string,mixed>>
	 */
	public static function submit(array $context,string $provider,array $records): array {
		$user = syslog_api_authorize($context,'Syslog User');

		if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$provider) || !api_plugin_is_enabled($provider)) {
			throw new RuntimeException('FORBIDDEN');
		}

		if (count($records) > 500 || strlen(json_encode($records,JSON_INVALID_UTF8_SUBSTITUTE) ?: '') > 1048576) {
			throw new InvalidArgumentException('BATCH_TOO_LARGE');
		}

		global $syslogdb_default;
		$db      = syslog_api_database();
		$engines = syslog_api_rows("SELECT TABLE_NAME FROM information_schema.TABLES
			WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ('syslog_incoming','syslog_api_receipts','syslog_api_providers')
			AND ENGINE='InnoDB'", [$syslogdb_default]);

		if (count($engines) !== 3) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$columns = [];

		foreach (['hostField'=> 'host', 'timeField'=>'logtime', 'programField'=>'program', 'facilityField'=>'facility_id',
			'priorityField'     => 'priority_id', 'textField'=>'message'] as $key=> $default) {
			$columns[] = syslog_api_column($key,$default);
		}

		return syslog_api_atomic(static function () use ($user,$context,$provider,$records,$db,$columns) {
			syslog_api_write("UPDATE $db.syslog_api_providers SET high_water=high_water WHERE provider=? AND user_id=?",[$provider, $user]);
			$grant = syslog_api_rows("SELECT high_water FROM $db.syslog_api_providers WHERE provider=? AND user_id=?",[$provider, $user]);

			if (!$grant) {
				throw new RuntimeException('FORBIDDEN');
			}

			$count = syslog_api_rows("SELECT COUNT(*) AS pending FROM $db.syslog_incoming",[]);

			if (!$count) {
				throw new RuntimeException('UNAVAILABLE');
			}

			$pending  = (int) $count[0]['pending'];
			$result   = [];
			$hosts    = [];
			$keys     = [];
			$receipts = [];
			$writes   = [];

			// The grant row above serializes deliveries for this provider.
			// Load at most 500 receipts once, including retries within this batch.
			foreach ($records as $record) {
				if (is_array($record) && is_string($record['id'] ?? null)) {
					$keys[] = hash('sha256', $provider . ':' . $record['id']);
				}
			}

			if ($keys) {
				$markers  = implode(',', array_fill(0, count($keys), '?'));
				$existing = syslog_api_rows("SELECT receipt,seq,digest FROM $db.syslog_api_receipts WHERE receipt IN ($markers)", $keys);
				$receipts = array_column($existing, null, 'receipt');
			}

			foreach ($records as $record) {
				$id = is_array($record) ? ($record['id'] ?? null) : null;

				if (!is_string($id) || $id === '' || strlen($id) > 128 || !is_int($record['device_id'] ?? null)
					|| !is_int($record['timestamp'] ?? null) || $record['timestamp'] < 1 || $record['timestamp'] > 2147483647
					|| !is_string($record['program'] ?? null) || $record['program'] === '' || strlen($record['program']) > 40
					|| !is_string($record['message'] ?? null) || $record['message'] === '' || strlen($record['message']) > 65535
					|| !is_int($record['priority_id'] ?? null) || $record['priority_id'] < 0 || $record['priority_id'] > 7
					|| !is_int($record['facility_id'] ?? null) || $record['facility_id'] < 0 || $record['facility_id'] > 23
					|| !preg_match('//u',$record['message'] . $record['program'] . $id)) {
					$result[] = ['status'=>'INVALID_ARGUMENT'];

					continue;
				}

				try {
					$hosts[$record['device_id']] ??= syslog_api_device($context, $record['device_id']);
					[$host] = $hosts[$record['device_id']];
				} catch (RuntimeException $error) {
					if ($error->getMessage() !== 'NOT_FOUND') {
						throw $error;
					}

					$result[] = ['id'=>$id, 'status'=>'NOT_FOUND'];

					continue;
				}

				$key    = hash('sha256',$provider . ':' . $id);
				$values = [$host, date('Y-m-d H:i:s',$record['timestamp']), $record['program'], $record['facility_id'], $record['priority_id'], $record['message']];
				// Hash the provider's input, independent of local time and mutable host mappings.
				$digest = hash('sha256', serialize([$record['device_id'], $record['timestamp'], $record['program'],
					$record['facility_id'], $record['priority_id'], $record['message']]));
				$old = $receipts[$key] ?? null;

				if ($old) {
					// The original prototype stored a digest of the resolved queue row.
					$same     = $old['digest'] === $digest || $old['digest'] === hash('sha256', serialize([$record['device_id'], $values]));
					$result[] = ['id'=>$id, 'status'=>$same ? 'duplicate' : 'CONFLICT', 'seq'=>(string)$old['seq']];
				} elseif ($pending >= (int)$grant[0]['high_water']) {
					$result[] = ['id'=>$id, 'status'=>'BACKPRESSURE', 'retry_after'=>60];
				} elseif (strlen($host) > 64) {
					$result[] = ['id'=>$id, 'status'=>'INVALID_ARGUMENT'];
				} else {
					syslog_api_write("INSERT INTO $db.syslog_incoming (" . implode(',',$columns) . ') VALUES (?,?,?,?,?,?)',$values);
					$seq            = (string)syslog_api_connection()->lastInsertId();
					$receipts[$key] = ['digest' => $digest, 'seq' => $seq];
					$writes[]       = [$key, $provider, $digest, $seq, time()];
					$result[]       = ['id'=>$id, 'status'=>'accepted', 'seq'=>$seq];
					$pending++;
				}
			}

			// Bound the driver's parameter buffers while keeping every chunk
			// inside the same queue transaction.
			foreach (array_chunk($writes, 50) as $chunk) {
				$values = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?)'));
				syslog_api_write("INSERT INTO $db.syslog_api_receipts (receipt,provider,digest,seq,received) VALUES $values",
					array_merge(...$chunk));
			}

			return $result;
		});
	}
}

final class SyslogRetentionApi {
	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function get(array $context): array {
		global $syslogdb_default, $config;
		syslog_api_authorize($context,'Syslog Administration');

		if (isset($context['poller_id']) && $context['poller_id'] !== (int) $config['poller_id']) {
			throw new RuntimeException('NOT_FOUND');
		}

		syslog_api_database();
		$result = [];

		foreach (['messages'=>'syslog_retention', 'alerts'=>'syslog_alert_retention'] as $name=>$option) {
			$value = read_config_option($option);

			if (!ctype_digit((string)$value)) {
				throw new RuntimeException('UNAVAILABLE');
			}

			$result[$name] = ['days'=>(int)$value, 'indefinite'=>(int)$value === 0];
		}

		$result['storage'] = syslog_api_rows("SELECT TABLE_NAME,PARTITION_NAME,PARTITION_DESCRIPTION,
			DATA_LENGTH+INDEX_LENGTH AS bytes FROM information_schema.PARTITIONS
			WHERE TABLE_SCHEMA=? AND TABLE_NAME IN ('syslog','syslog_removed','syslog_logs','syslog_incoming')
			ORDER BY TABLE_NAME,PARTITION_ORDINAL_POSITION",[$syslogdb_default]);

		return $result;
	}
}

final class SyslogReplicationApi {
	/**
	 * @param  array<string,mixed> $context
	 * @return array<string,mixed>
	 */
	public static function get(array $context): array {
		global $config;
		$poller = (int)$config['poller_id'];
		syslog_api_authorize($context,'Syslog Administration');

		if (($context['poller_id'] ?? $poller) !== $poller) {
			throw new RuntimeException('NOT_FOUND');
		}

		$db   = syslog_api_database();
		$rows = syslog_api_rows("SELECT COUNT(*) AS pending, UNIX_TIMESTAMP(MIN(created_at)) AS oldest,
			(SELECT `value` FROM $db.syslog_status WHERE name='replication_last_success') AS last_success,
			(SELECT heartbeat_at FROM $db.syslog_replication_recovery WHERE name='recovery') AS heartbeat
			FROM $db.syslog_replication_output WHERE source_poller_id=? AND acknowledged_at IS NULL",[$poller]);

		if (!$rows) {
			throw new RuntimeException('UNAVAILABLE');
		}

		$row    = $rows[0];
		$active = (int)$row['heartbeat'] >= time() - SYSLOG_REPLICATION_RECOVERY_LEASE_SECONDS;
		$state  = $active ? 'recovery' : syslog_replication_get_state();

		return ['poller_id'=> $poller, 'state'=>$state                            === 'recovery' ? 'recovering' : $state,
			'pending'         => (int)$row['pending'], 'lag_seconds'=>$row['oldest'] === null ? null : max(0,time() - (int)$row['oldest']),
			'last_ack'        => (int) $row['last_success'] ?: null, 'last_success'=>$row['last_success'], 'heartbeat'=>$row['heartbeat']];
	}
}
