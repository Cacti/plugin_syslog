# Internal Syslog API v1

After Cacti has authenticated the caller and loaded the plugin setup, use the normal Syslog connection. A trusted adapter must supply the current user ID or an authorized service account. Never take it from form input. Use `web`, `cli` or `poller` as the source. A positive integer `poller_id` is required for pollers and optional elsewhere. It restricts device selection.

```php
$file = $config['base_path'] . '/plugins/syslog/includes/api.php';

if (!api_plugin_is_enabled('syslog') || !is_file($file)) {
	return;
}

require_once $file;

if (!in_array('messages.search', syslog_api_capabilities()['operations'], true) || !syslog_connect()) {
	return;
}

$context = ['user_id' => $userId, 'source' => 'cli'];
$end = time();
$filter = ['device_id' => 42, 'since' => $end - 3600, 'until' => $end, 'severity' => ['error', 'critical']];
$page = SyslogMessageApi::search($context, $filter + ['limit' => 50]);
$total = SyslogMessageApi::count($context, $filter);
$counts = SyslogMessageApi::aggregate($context, $filter, 'program');
```

The three calls share a half-open Unix-second window and the Syslog User realm. Each requires one visible device with an unambiguous hostname and description. The Cacti connection resolves both names before the configured Syslog connection reads messages. Results exclude unresolved names. Callers must handle the normal connection setup failure before invoking the API.

- `view` defaults to `main`. Select `removed` separately. Both use logical tables across partitions. Exact `host`, `program`, integer `facility_id` and a list of lower-case severity names are optional.
- `search` returns `rows`, `since`, `until` and a nullable `cursor`. Pass the returned cursor with the same filters and window. Rows sort by descending time and sequence. With `grouped => true` each group carries its latest time, minimum sequence and `occurrence_count`. The cursor does not freeze changing data. Restart a window to include late arrivals.
- `count` counts original messages. `aggregate` returns `bucket` and `occurrence_count` grouped by host, program, facility_id or numeric severity. The limit defaults to 100 and ranges from 1 to 500. Only search accepts a cursor and grouping.
- `SyslogRuleApi::preview($context, 42, 'alert', $document)` accepts an alert or removal structured filter document, using the existing rule compiler. It returns `count` and up to ten sample `rows` from incoming data for that device. Both rule realms and local rule editing must be available. No rule runs or saves.
- `SyslogCollectorApi::getHealth($context, $pollerId)` requires Syslog Administration and the local Cacti poller ID. It reports pending rows, oldest age in seconds, last end time, last processed count and a status of `current`, `delayed`, `unknown` or `unavailable`. A failed read yields null measurements and the most recent successful end time seen in this PHP process for that database and collector, if known. The rate is the number of processed messages per second of poller runtime. If the runtime is unavailable, the API uses the elapsed whole seconds between start and finish. A zero-length interval returns a null rate.

Malformed inputs raise `InvalidArgumentException('INVALID_ARGUMENT')`. Operational errors use `RuntimeException` with `FORBIDDEN` for realm denial, `NOT_FOUND` for hidden or missing devices and collectors, or `UNAVAILABLE` for a failed Syslog dependency. Values are plain data. Escape them for the destination when rendering.

## Reading and observing state

- `SyslogDeviceApi::resolve($context, 42)` distinguishes `AMBIGUOUS_DEVICE` from `NOT_FOUND`. Use `programs($context, 42, $since, $until)` to list observed programs. `SyslogMessageApi::get($context, $filter, '123')` keeps the time and device restrictions when retrieving a sequence.
- `SyslogAlertApi::getActive($context, 42)` uses threshold state with visible message evidence. Pass the source poller and breach key to `messages`. A trusted collector can call `observe($context, 42)` to persist transitions and dispatch hooks. Run this outside any caller transaction. The hook and the history row share one event ID. `history($context, 42, $since, $until, $after)` pages through observed transitions by event ID. Observations start when the adapter runs. They cannot reconstruct a breach that opened and resolved between calls.
- `SyslogCollectorApi::observe($context, $pollerId, $previous)` compares health with the previous observation. `sample($context, 42, $minuteEnd)` returns a metric with a stable ID for a completed minute. The calling adapter owns delivery. Other supported metrics are `messages_received` and `replication_lag`.
- Administrators can read independent retention periods and partition sizes with `SyslogRetentionApi::get($context)` and outbox and recovery state with `SyslogReplicationApi::get($context)`. Its `last_ack` is the last successful delivery time in Unix seconds, even after acknowledged rows have left the outbox.

## Rules, reports and saved searches

Use `SyslogRuleApi::validate($context, 'alert', $document)` to check a structured alert filter. The same call accepts `removal`. Validation requires the viewer and administrator realms and local editing permission. It does not change the rule.

`SyslogReportApi::validate($context, $document)` checks the report compiler. `preview($context, 42, $document)` uses recent stored messages. Use `get($context, $id)` to read a saved filter report or `generate($context, 42, $id, $since, $until)` for a bounded device report. Generation returns a count and at most 500 records in the requested window.

`SyslogSearchApi::list($context, $after)` returns up to 100 owned, global and shared searches with IDs greater than `$after`. Use the existing Syslog administration pages to change rules, reports, schedules and searches.

## Storage and ingestion

The normal install and schema upgrade create the [API tables](storage.sql) on main and remote collectors. Use `php cli/syslog_schema.php --audit` to check an existing installation and `php cli/syslog_schema.php --upgrade` to install missing tables. Ingestion requires InnoDB for the provider, receipt and incoming tables so a failed receipt can roll back the insert. An administrator must provision a `syslog_api_providers` row with the enabled plugin name, authorized user ID and a positive queue high-water mark. Preserve receipts for as long as retries are possible.

`SyslogIngestionApi::submit($context, $provider, $records)` accepts up to 500 records and 1 MiB per call. Supply a stable string `id`, integer `device_id`, Unix `timestamp`, `facility_id`, `priority_id` and nonempty `program` and `message` strings. The normal poller registers hosts and programs. Per-row statuses include `accepted`, `duplicate`, `CONFLICT`, `INVALID_ARGUMENT`, `NOT_FOUND` and `BACKPRESSURE`. Honor `retry_after` in seconds and reuse the original IDs. An oversized batch raises `BATCH_TOO_LARGE`.


## Saving and retrying a batch

Use the provider registered by the administrator on the configured collector. Keep the same event ID and payload on retry. The API serializes calls for a provider, checks current device access within the call, and stores the receipt and incoming row in one transaction. A caller with an active transaction must finish it first. A rejected commit raises `UNAVAILABLE`. If confirmation is lost, retry the original IDs to learn whether a receipt exists. Duplicate IDs with the same content return the original queue sequence. A different payload for an existing ID returns `CONFLICT`. New receipts compare the original integer timestamp and device ID so a time zone change or a renamed device does not change the result. The caller must still have access to that device. Receipts created by the earlier prototype remain recognizable when the resolved host and local time match the original queue row.

```php
$records = [[
    'id' => 'event-42', 'device_id' => 42, 'timestamp' => 1700000000,
    'facility_id' => 3, 'priority_id' => 4,
    'program' => 'cron', 'message' => 'scheduled',
]];
$receipts = SyslogIngestionApi::submit($context, 'example', $records);
```

A provider can submit at most 500 records and one MiB per call. The high-water mark measures queue rows across all providers. The queue can still change concurrently through other providers or the normal syslog receiver. Check the per-row status before removing local work.

## Verification

Use the Cacti test harness described in the repository workflow. Run `tests/Unit/InternalApiTest.php` for caller, message, preview, retention and retry contracts. To run `tests/E2E/InternalApiDatabaseTest.php`, set `SYSLOG_TEST_MYSQL_DSN` and `SYSLOG_TEST_MYSQL_PASSWORD` for a disposable MySQL or MariaDB server. The database tests create and drop isolated, randomly named databases. They cover both a shared connection and a dedicated connection, compare the viewer with the API across a partition boundary, and check receipt rollback and replay.
