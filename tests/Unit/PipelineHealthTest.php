<?php
/* Pipeline evaluation and notification transitions use the real helpers with fake databases. */

function pipeline_health_fixture(): void {
	syslog_test_reset_globals();
	syslog_load_plugin_source('includes/functions.php');
	$GLOBALS['config']['poller_id'] = 1;
	$GLOBALS['syslogdb_default'] = 'health_test';
	$GLOBALS['syslog_incoming_config'] = ['timeField' => 'received_at'];
	$GLOBALS['pipeline_fixture'] = [
		'settings' => ['syslog_enabled' => 'on', 'poller_interval' => '300'],
		'status' => ['last_end_time' => (string) time()],
		'incoming' => ['pending' => '0', 'oldest' => null],
		'outbox' => ['pending' => '0', 'oldest_pending' => ''],
		'mails' => [], 'locks' => [], 'queries' => [], 'logs' => [], 'mail_error' => '', 'lock' => 1,
	];
	test_override('read_config_option', fn ($key) => $GLOBALS['pipeline_fixture']['settings'][$key] ?? '');
	test_override('syslog_db_table_exists', fn () => true);
	test_override('syslog_db_fetch_assoc', function ($sql) {
		$GLOBALS['pipeline_fixture']['queries'][] = $sql;
		if (str_contains($sql, 'remote_cycle_')) return $GLOBALS['pipeline_fixture']['cycles'] ?? [];
		$rows = [];
		foreach ($GLOBALS['pipeline_fixture']['status'] as $key => $value) {
			$rows[] = ['name' => $key, 'value' => $value, 'updated' => time()];
		}
		return $rows;
	});
	test_override('syslog_db_fetch_row', function ($sql) {
		$GLOBALS['pipeline_fixture']['queries'][] = $sql;
		if (str_contains($sql, 'syslog_incoming')) return $GLOBALS['pipeline_fixture']['incoming'];
		if (str_contains($sql, 'syslog_replication_output')) return $GLOBALS['pipeline_fixture']['outbox'];
		return [];
	});
	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params) {
		$GLOBALS['pipeline_fixture']['locks'][] = [$sql, $params];
		return $GLOBALS['pipeline_fixture']['lock'];
	});
	test_override('syslog_db_execute_prepared', function ($sql, $params) {
		if ($params[0] === 'pipeline_health_monitor') {
			if (!empty($GLOBALS['pipeline_fixture']['write_failed'])) return false;
			$GLOBALS['pipeline_fixture']['status'][$params[0]] = $params[1];
		}
		return true;
	});
	test_override('mailer', function (...$args) {
		$GLOBALS['pipeline_fixture']['mails'][] = $args;
		return $GLOBALS['pipeline_fixture']['mail_error'];
	});
	test_override('cacti_log', function ($text) { $GLOBALS['pipeline_fixture']['logs'][] = $text; });
}

it('treats an empty drained queue and recent processing as healthy without writes', function () {
	pipeline_health_fixture();
	$health = syslog_pipeline_health();
	expect($health['state'])->toBe('up')->and($health['issues'])->toBeEmpty()
		->and($GLOBALS['pipeline_fixture']['mails'])->toBeEmpty()
		->and($GLOBALS['__test_db_calls'])->toBeEmpty();
	expect(implode(' ', $GLOBALS['pipeline_fixture']['queries']))->toContain('MIN(`received_at`)')
		->toContain('`health_test`.`syslog_incoming`')->toContain("'partition_maintenance_blocked'");
});

it('detects stalled processing even with an empty queue', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['status']['last_end_time'] = (string) (time() - 1000);
	expect(syslog_pipeline_health()['issues'])->toHaveKey('processing');
});

it('allows three poller intervals before declaring delayed processing', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['poller_interval'] = '600';
	$GLOBALS['pipeline_fixture']['status']['last_end_time'] = (string) (time() - 1000);
	expect(syslog_pipeline_health()['issues'])->toBeEmpty();
});

it('gives a new processor a grace period but detects failure to ever complete', function () {
	pipeline_health_fixture();
	unset($GLOBALS['pipeline_fixture']['status']['last_end_time']);
	syslog_pipeline_health_check();
	expect(syslog_pipeline_health()['issues'])->toBeEmpty();
	$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode(['first_checked' => time() - 1000]);
	expect(syslog_pipeline_health()['issues'])->toHaveKey('processing');
});

it('detects old queued events even when fresh messages are arriving', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['incoming'] = ['pending' => 10, 'oldest' => time() - 1000];
	expect(syslog_pipeline_health()['issues'])->toHaveKey('backlog');
});

it('reports queued events when the oldest message timestamp is unavailable', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['incoming'] = ['pending' => 10, 'oldest' => null];
	expect(syslog_pipeline_health()['issues']['backlog'])->toContain('timestamp is unavailable');
});

it('uses the configured backlog threshold', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_backlog_threshold'] = '1000';
	$GLOBALS['pipeline_fixture']['incoming'] = ['pending' => 1001, 'oldest' => time()];
	expect(syslog_pipeline_health()['issues']['backlog'])->toContain('1,001')->toContain('1,000');
});

it('never reports unavailable metrics or unsafe column mappings as healthy', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['incoming'] = false;
	expect(syslog_pipeline_health()['issues']['backlog'])->toContain('unavailable');
	$GLOBALS['syslog_incoming_config']['timeField'] = 'bad`; DROP TABLE syslog';
	$GLOBALS['pipeline_fixture']['queries'] = [];
	expect(syslog_pipeline_health()['issues']['backlog'])->toContain('unavailable');
	expect(implode(' ', $GLOBALS['pipeline_fixture']['queries']))->not->toContain('DROP TABLE');
});

it('detects failed and delayed remote delivery without treating ordinary recovery as failure', function () {
	pipeline_health_fixture();
	$GLOBALS['config']['poller_id'] = 2;
	$GLOBALS['config']['connection'] = 'offline';
	$GLOBALS['pipeline_fixture']['settings']['syslog_remote_enabled'] = 'on';
	$GLOBALS['pipeline_fixture']['outbox'] = ['pending' => 1, 'oldest_pending' => '2099-01-01 00:00:00', 'oldest_pending_epoch' => time()];
	expect(syslog_pipeline_health()['issues'])->toBeEmpty();
	$GLOBALS['pipeline_fixture']['outbox']['oldest_pending_epoch'] = time() - 1000;
	expect(syslog_pipeline_health()['issues'])->toHaveKey('replication');
	$GLOBALS['pipeline_fixture']['outbox']['oldest_pending_epoch'] = time();
	$GLOBALS['pipeline_fixture']['status']['replication_last_error'] = 'Central commit failed';
	expect(syslog_pipeline_health()['issues'])->toHaveKey('replication');
	$GLOBALS['pipeline_fixture']['outbox']['pending'] = null;
	expect(syslog_pipeline_health()['issues']['replication'])->toContain('unavailable');
});

it('reports queued replication records when the oldest timestamp is invalid', function () {
	pipeline_health_fixture();
	$GLOBALS['config']['poller_id'] = 2;
	$GLOBALS['pipeline_fixture']['settings']['syslog_remote_enabled'] = 'on';
	$GLOBALS['pipeline_fixture']['outbox'] = ['pending' => 10, 'oldest_pending' => 'not-a-timestamp'];
	expect(syslog_pipeline_health()['issues']['replication'])->toContain('timestamp is unavailable');
});

it('reports blocked partition maintenance with its reason', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['status']['partition_maintenance_blocked'] = '1';
	$GLOBALS['pipeline_fixture']['status']['partition_maintenance_reason'] = 'DDL failed';
	expect(syslog_pipeline_health()['issues']['partition'])->toContain('DDL failed');
});

it('sends one problem notification and one recovery notification without duplicate polling emails', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_email'] = 'ops@example.test';
	$GLOBALS['pipeline_fixture']['incoming'] = ['pending' => 20000, 'oldest' => time()];
	syslog_pipeline_health_check();
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(1);
	$monitor = json_decode($GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'], true);
	$monitor['last_attempt'] -= 301;
	$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode($monitor);
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 0;
	syslog_pipeline_health_check();
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(2)
		->and($GLOBALS['pipeline_fixture']['mails'][1][7])->toContain('recovered');
	expect($GLOBALS['pipeline_fixture']['locks'][1][0])->toContain('RELEASE_LOCK');
});

it('retries failed mail after five minutes without claiming success', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_email'] = 'ops@example.test';
	$GLOBALS['pipeline_fixture']['incoming'] = ['pending' => 20000, 'oldest' => time()];
	$GLOBALS['pipeline_fixture']['mail_error'] = 'SMTP unavailable';
	syslog_pipeline_health_check();
	syslog_pipeline_health_check();
	$monitor = json_decode($GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'], true);
	expect($monitor['notification'])->toBe('failed')->and($monitor)->not->toHaveKey('last_notified')
		->and($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(1);
	$monitor['last_attempt'] -= 301;
	$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode($monitor);
	$GLOBALS['pipeline_fixture']['mail_error'] = '';
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(2);
	expect(json_decode($GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'], true)['notification'])->toBe('sent');
});

it('reminds for ongoing problems only after the configured interval', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings'] += ['syslog_pipeline_health_email' => 'ops@example.test', 'syslog_pipeline_health_repeat' => '900'];
	$GLOBALS['pipeline_fixture']['incoming'] = ['pending' => 20000, 'oldest' => time()];
	syslog_pipeline_health_check();
	$monitor = json_decode($GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'], true);
	$monitor['last_attempt'] -= 901;
	$monitor['last_notified'] -= 901;
	$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode($monitor);
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(2);
});

it('keeps a due notification pending while the retry cooldown is active', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_email'] = 'ops@example.test';
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 20000;
	$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode([
		'signature' => 'up:',
		'notified_signature' => 'previous:issue',
		'last_attempt' => time(),
		'notification' => 'ready',
	]);

	syslog_pipeline_health_check();

	$monitor = json_decode($GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'], true);
	expect($monitor['notification'])->toBe('pending')
		->and($GLOBALS['pipeline_fixture']['mails'])->toBeEmpty();
});

it('checks and logs health with email disabled', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['incoming'] = ['pending' => 20000, 'oldest' => time()];
	syslog_pipeline_health_check();
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['logs'])->toHaveCount(1)
		->and($GLOBALS['pipeline_fixture']['mails'])->toBeEmpty();
});

it('does not alert for intentionally disabled processing and gives re-enablement a grace period', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings'] += ['syslog_pipeline_health_email' => 'ops@example.test'];
	$GLOBALS['pipeline_fixture']['settings']['syslog_enabled'] = '';
	$GLOBALS['pipeline_fixture']['status']['last_end_time'] = (string) (time() - 1000);
	syslog_pipeline_health_check();
	expect(syslog_pipeline_health()['state'])->toBe('disabled')->and($GLOBALS['pipeline_fixture']['mails'])->toBeEmpty();
	$GLOBALS['pipeline_fixture']['settings']['syslog_enabled'] = 'on';
	syslog_pipeline_health_check();
	expect(syslog_pipeline_health()['issues'])->toBeEmpty();
});

it('skips notifications when another monitor owns the lock', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['lock'] = 0;
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['queries'])->toBeEmpty()->and($GLOBALS['pipeline_fixture']['mails'])->toBeEmpty();
});

it('runs the monitor from the independent poller before launching the processor', function () {
	$source = plugin_test_read_source('includes/processing.php');
	expect(strpos($source, 'syslog_pipeline_health_check();'))->toBeLessThan(strpos($source, 'exec_background($command_string, $extra_args);'));
	expect($source)->toContain("cacti_escapeshellarg(\$config['base_path'] . '/plugins/syslog/syslog_process.php')");
});


it('does not send email when the retry state cannot be persisted', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_email'] = 'ops@example.test';
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 20000;
	$GLOBALS['pipeline_fixture']['write_failed'] = true;
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toBeEmpty()
		->and($GLOBALS['pipeline_fixture']['locks'][1][0])->toContain('RELEASE_LOCK');
});

it('keeps mail exceptions from blocking processing and releases the monitor lock', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_email'] = 'ops@example.test';
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 20000;
	test_override('mailer', function () { throw new RuntimeException('Mail transport failed'); });
	syslog_pipeline_health_check();
	expect(json_decode($GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'], true)['notification'])->toBe('failed')
		->and($GLOBALS['pipeline_fixture']['locks'][1][0])->toContain('RELEASE_LOCK');
});

it('renders pipeline problems and notification status in the existing Status card with escaped details', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['status']['partition_maintenance_blocked'] = '1';
	$GLOBALS['pipeline_fixture']['status']['partition_maintenance_reason'] = '<script>alert(1)</script>';
	$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode(['checked' => time(), 'notification' => 'failed']);
	require_once dirname(__DIR__, 2) . '/lib/syslog_status.php';
	$GLOBALS['pipeline_fixture']['queries'] = [];
	syslog_status_card_meta();
	expect($GLOBALS['pipeline_fixture']['queries'])->toBeEmpty();
	$html = syslog_status_render_card('collector_health');
	expect(syslog_status_card_meta()['collector_health']['title'])->toBe('Pipeline health')
		->and(syslog_status_card_meta()['collector_health'])->not->toHaveKey('state')
		->and($html)->toContain('data-severity="down"')->toContain('Attention required')->toContain('Partition maintenance')
		->toContain('Failed; retry pending')->toContain('Last health check')
		->toContain('&lt;script&gt;')->not->toContain('<script>');
});

it('uses an enabled notification list without requiring explicit recipients and preserves BCC', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_notify'] = '7';
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 20000;
	test_override('db_table_exists', fn ($table) => $table === 'plugin_notification_lists');
	test_override('db_fetch_row_prepared', function ($sql, $params) {
		expect($sql)->toContain('plugin_notification_lists');
		expect($params)->toBe([7]);
		return ['id' => 7, 'emails' => 'list@example.test', 'bcc_emails' => 'private@example.test', 'enabled' => 'on'];
	});
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(1)
		->and($GLOBALS['pipeline_fixture']['mails'][0][1])->toBe('list@example.test')
		->and($GLOBALS['pipeline_fixture']['mails'][0][3])->toBe('private@example.test');
});

it('combines explicit addresses with the current list membership on each check', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings'] += ['syslog_pipeline_health_notify' => '7', 'syslog_pipeline_health_email' => ' extra@example.test, '];
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 20000;
	$list_email = 'old@example.test';
	test_override('db_table_exists', fn () => true);
	test_override('db_fetch_row_prepared', function () use (&$list_email) { return ['emails' => $list_email, 'enabled' => 'on']; });
	syslog_pipeline_health_check();
	$list_email = 'new@example.test';
	$monitor = json_decode($GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'], true);
	$monitor['last_attempt'] -= 3601;
	$monitor['last_notified'] -= 3601;
	$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode($monitor);
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'][0][1])->toBe('extra@example.test, old@example.test')
		->and($GLOBALS['pipeline_fixture']['mails'][1][1])->toBe('extra@example.test, new@example.test');
});

it('supports a BCC-only notification list', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_notify'] = '7';
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 20000;
	test_override('db_table_exists', fn () => true);
	test_override('db_fetch_row_prepared', fn () => ['emails' => '', 'bcc_emails' => 'private@example.test', 'enabled' => 'on']);
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(1)
		->and($GLOBALS['pipeline_fixture']['mails'][0][1])->toBe('')
		->and($GLOBALS['pipeline_fixture']['mails'][0][3])->toBe('private@example.test');
});

it('does not notify through a missing or disabled list and keeps explicit recipients working without Thold', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_notify'] = '7';
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 20000;
	test_override('db_table_exists', fn () => true);
	test_override('db_fetch_row_prepared', fn () => []);
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toBeEmpty();
	test_override('db_fetch_row_prepared', fn () => ['emails' => 'list@example.test', 'bcc_emails' => '', 'enabled' => '']);
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toBeEmpty();
	test_override('db_table_exists', fn () => false);
	test_override('db_fetch_row_prepared', function () { throw new RuntimeException('Must not query a missing Thold table'); });
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_email'] = 'extra@example.test';
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(1)
		->and($GLOBALS['pipeline_fixture']['mails'][0][1])->toBe('extra@example.test');
});

it('mails a list from thold before 1.8, which has no enabled or BCC column (#563)', function () {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_notify'] = '7';
	$GLOBALS['pipeline_fixture']['incoming']['pending'] = 20000;
	test_override('db_table_exists', fn () => true);
	// A query naming a column the old table lacks fails.
	test_override('db_fetch_row_prepared', fn ($sql) => preg_match('/enabled|bcc_emails/', $sql) ? false : ['id' => 7, 'emails' => 'list@example.test']);
	syslog_pipeline_health_check();
	expect($GLOBALS['pipeline_fixture']['mails'][0][1])->toBe('list@example.test');
});

it('offers existing notification lists and a None choice in pipeline settings', function () {
	pipeline_health_fixture();
	$source = plugin_test_read_source('includes/settings.php');
	$start = strpos($source, '$notification_lists =');
	$end = strpos($source, '$temp =', $start);
	test_override('db_table_exists', fn () => true);
	test_override('db_fetch_assoc', fn () => [['id' => 7, 'name' => 'Operations']]);
	eval(substr($source, $start, $end - $start));
	preg_match("/'syslog_pipeline_health_notify' => \\[.*?\\n\\t\\t\\],/s", $source, $match);
	$fields = eval('return [' . $match[0] . '];');
	$field = $fields['syslog_pipeline_health_notify'];
	expect($field['method'])->toBe('drop_array')->and($field['default'])->toBe('0')
		->and($field['array'])->toBe([0 => 'None', 7 => 'Operations']);
	test_override('db_table_exists', fn () => false);
	test_override('db_fetch_assoc', function () { throw new RuntimeException('Must not query missing notification lists'); });
	eval(substr($source, $start, $end - $start));
	expect($notification_lists)->toBe([0 => 'None']);
	syslog_test_reset_globals();
});

it('bounds automatic queue queries and uses the replication backlog index order', function () {
	pipeline_health_fixture();
	$GLOBALS['config']['poller_id'] = 2;
	$GLOBALS['pipeline_fixture']['settings']['syslog_remote_enabled'] = 'on';
	syslog_pipeline_health();
	$sql = implode(' ', $GLOBALS['pipeline_fixture']['queries']);
	expect($sql)->toContain('LIMIT 10001) AS incoming_sample')
		->toContain('WHERE acknowledged_at IS NULL ORDER BY created_at LIMIT 1')
		->toContain('UNIX_TIMESTAMP(MIN(created_at)) AS oldest_pending_epoch');
});

it('passes lock logging flags in the database helper logging argument', function () {
	pipeline_health_fixture();
	$locks = [];
	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params, $column, $log) use (&$locks) {
		$locks[] = [$sql, $column, $log];
		return 1;
	});

	syslog_pipeline_health_check();

	expect($locks)->toBe([
		['SELECT GET_LOCK(?, 0)', '', false],
		['SELECT RELEASE_LOCK(?)', '', false]
	]);
});

/** Remotes 3, 4 and 5 are enabled; $ages are seconds since each one's last recorded run. */
function remote_health_fixture(array $ages, ?array $seen = null): void {
	pipeline_health_fixture();
	$GLOBALS['pipeline_fixture']['settings']['syslog_remote_enabled'] = 'on';
	remote_health_ages($ages);
	$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode(['remotes_seen' => $seen ?? [3 => time() - 5000, 4 => time() - 5000, 5 => time() - 5000]]);
	test_override('db_fetch_assoc', fn () => [['id' => 3, 'name' => 'branch office'], ['id' => 4, 'name' => 'datacenter'], ['id' => 5, 'name' => 'lab']]);
}

function remote_health_ages(array $ages): void {
	$GLOBALS['pipeline_fixture']['cycles'] = array_map(fn ($id, $age) => ['name' => "remote_cycle_$id", 'age' => (string) $age], array_keys($ages), $ages);
}

it('reports an enabled remote collector that stopped completing processing runs', function () {
	// Collector 9 is disabled or deleted in Cacti, so its old run is ignored.
	remote_health_fixture([3 => 1000, 4 => 0, 5 => 10, 9 => 5000]);

	$health = syslog_pipeline_health();

	expect($health['state'])->toBe('down')
		->and($health['issues']['remotes'])->toBe('Remote collector branch office has not reported a completed processing run for more than 900 seconds.')
		->and($health['stopped_remotes'])->toBe([3])
		->and(implode("\n", $GLOBALS['pipeline_fixture']['queries']))->toContain('UNIX_TIMESTAMP() - CAST(`value` AS SIGNED) AS age');

	remote_health_ages([3 => 0, 4 => 0, 5 => 10]);
	$health = syslog_pipeline_health();

	expect($health['state'])->toBe('up')
		->and($health['checks']['remotes'])->toBe('Every remote collector is completing processing runs.');
});

it('lists remote collectors that have never reported without raising an alarm', function () {
	remote_health_fixture([3 => 0]);

	$health = syslog_pipeline_health();

	expect($health['state'])->toBe('up')
		->and($health['checks']['remotes'])->toBe('Every remote collector that has reported is completing processing runs; no run reported yet from datacenter, lab.');

	remote_health_fixture([]);

	expect(syslog_pipeline_health()['checks']['remotes'])->toBe('No remote collector has reported a processing run yet: branch office, datacenter, lab.');
});

it('gives a remote collector enabled or watched again a grace period', function () {
	remote_health_fixture([3 => 5000, 4 => 0, 5 => 0], []);

	$health = syslog_pipeline_health();

	expect($health['issues'])->toBeEmpty()
		->and($health['monitor']['remotes_seen'][3])->toBeGreaterThanOrEqual(time() - 1);

	remote_health_fixture([3 => 5000, 4 => 0, 5 => 0], [3 => time() - 1000, 4 => time() - 1000, 5 => time() - 1000]);

	expect(syslog_pipeline_health()['stopped_remotes'])->toBe([3]);

	$GLOBALS['pipeline_fixture']['settings']['syslog_enabled'] = '';

	expect(syslog_pipeline_health()['monitor']['remotes_seen'])->toBe([]);
});

it('announces each remote collector that stops or recovers while another stays stopped', function () {
	remote_health_fixture([3 => 1000, 4 => 0, 5 => 0]);
	$GLOBALS['pipeline_fixture']['settings']['syslog_pipeline_health_email'] = 'ops@example.test';
	$check = function (array $ages): void {
		remote_health_ages($ages);
		$monitor = json_decode($GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'], true);
		$monitor['last_attempt'] = time() - 301;
		$GLOBALS['pipeline_fixture']['status']['pipeline_health_monitor'] = json_encode($monitor);
		syslog_pipeline_health_check();
	};

	$check([3 => 1000, 4 => 0, 5 => 0]);
	$check([3 => 1000, 4 => 1000, 5 => 0]);
	$check([3 => 0, 4 => 1000, 5 => 0]);
	$check([3 => 0, 4 => 1000, 5 => 0]);

	$logs = array_values(array_filter($GLOBALS['pipeline_fixture']['logs'], fn ($line) => str_starts_with($line, 'SYSLOG PIPELINE')));

	expect($logs)->toHaveCount(3)
		->and($logs[0])->toContain('Remote collector branch office has not')
		->and($logs[1])->toContain('Remote collector branch office, datacenter has not')
		->and($logs[2])->toContain('Remote collector datacenter has not')
		->and($GLOBALS['pipeline_fixture']['mails'])->toHaveCount(3);
});

it('checks remote collector runs only on the main collector with remote collection on', function (int $poller, string $remote) {
	remote_health_fixture([3 => 5000]);
	$GLOBALS['config']['poller_id'] = $poller;
	$GLOBALS['pipeline_fixture']['settings']['syslog_remote_enabled'] = $remote;

	expect(syslog_pipeline_health()['checks'])->not->toHaveKey('remotes');
})->with([
	'remote collection off' => [1, ''],
	'on a remote collector' => [3, 'on'],
]);

it('records each remote collector run on the main collector without waiting on its locks', function () {
	pipeline_health_fixture();
	$GLOBALS['config']['poller_id'] = 3;
	$GLOBALS['database_default']   = 'cacti';
	$GLOBALS['remote_db_cnn_id']   = new stdClass();
	$calls = [];
	test_override('db_fetch_row', fn () => ['table_wait' => '86400', 'row_wait' => '50']);
	test_override('db_execute', function ($sql, $log, $connection) use (&$calls) {
		$calls[] = [$sql, $connection];

		return true;
	});
	test_override('db_execute_prepared', function ($sql, $params, $log, $connection) use (&$calls) {
		$calls[] = [$sql, $params, $connection];

		return true;
	});

	expect(syslog_replication_heartbeat())->toBeTrue()
		->and($calls[0])->toBe(['SET SESSION lock_wait_timeout = 5, innodb_lock_wait_timeout = 5', $GLOBALS['remote_db_cnn_id']])
		->and($calls[1][0])->toContain('INSERT INTO `cacti`.`syslog_status`')
		->and($calls[1][1])->toBe(['remote_cycle_3'])
		->and($calls[1][2])->toBe($GLOBALS['remote_db_cnn_id'])
		->and($calls[2])->toBe(['SET SESSION lock_wait_timeout = 86400, innodb_lock_wait_timeout = 50', $GLOBALS['remote_db_cnn_id']])
		->and($GLOBALS['pipeline_fixture']['logs'])->toBe([]);
});

it('logs once when a remote collector cannot record its runs and once when it can again', function () {
	pipeline_health_fixture();
	$GLOBALS['config']['poller_id'] = 3;
	$GLOBALS['database_default']   = 'cacti';
	$GLOBALS['remote_db_cnn_id']   = new stdClass();
	$GLOBALS['heartbeat_ok']       = false;
	$GLOBALS['heartbeat_failed']   = '';
	test_override('db_fetch_row', fn () => ['table_wait' => '86400', 'row_wait' => '50']);
	test_override('db_execute_prepared', fn () => $GLOBALS['heartbeat_ok']);
	test_override('syslog_db_fetch_cell', fn () => $GLOBALS['heartbeat_failed']);
	test_override('syslog_db_execute_prepared', function ($sql, $params) {
		if ($params[0] === 'heartbeat_failed') {
			$GLOBALS['heartbeat_failed'] = $params[1];
		}

		return true;
	});

	expect(syslog_replication_heartbeat())->toBeFalse();
	expect(syslog_replication_heartbeat())->toBeFalse();
	$GLOBALS['heartbeat_ok'] = true;
	expect(syslog_replication_heartbeat())->toBeTrue();
	expect(syslog_replication_heartbeat())->toBeTrue();
	$GLOBALS['remote_db_cnn_id'] = null;
	expect(syslog_replication_heartbeat())->toBeFalse();

	expect($GLOBALS['pipeline_fixture']['logs'])->toHaveCount(3)
		->and($GLOBALS['pipeline_fixture']['logs'][0])->toContain('WARNING: Unable to record a processing run of this collector')
		->and($GLOBALS['pipeline_fixture']['logs'][1])->toContain('NOTE: The Main Collector is recording the processing runs of this collector again')
		->and($GLOBALS['pipeline_fixture']['logs'][2])->toContain('WARNING: Unable to record');
});
