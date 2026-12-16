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
- `SyslogCollectorApi::getHealth($context, $pollerId)` requires Syslog Administration and the local Cacti poller ID. It reports pending rows, oldest age in seconds, last end time, last processed count and a status of `current`, `delayed`, `unknown` or `unavailable`. A failed read yields null measurements.

Malformed inputs raise `InvalidArgumentException('INVALID_ARGUMENT')`. Operational errors use `RuntimeException` with `FORBIDDEN` for realm denial, `NOT_FOUND` for hidden or missing devices and collectors, or `UNAVAILABLE` for a failed Syslog dependency. Values are plain data. Escape them for the destination when rendering.

## Reading and observing state

- `SyslogDeviceApi::resolve($context, 42)` distinguishes `AMBIGUOUS_DEVICE` from `NOT_FOUND`. Use `programs($context, 42, $since, $until)` to list observed programs. `SyslogMessageApi::get($context, $filter, '123')` keeps the time and device restrictions when retrieving a sequence.
- `SyslogAlertApi::getActive($context, 42)` uses threshold state with visible message evidence. Pass the source poller and breach key to `messages`. A trusted collector can call `observe($context, 42)` to persist transitions and dispatch hooks. `history($context, 42, $since, $until, $after)` pages through observed transitions by event ID. Observations start when the adapter runs. They cannot reconstruct a breach that opened and resolved between calls.
- `SyslogCollectorApi::observe($context, $pollerId, $previous)` compares health with the previous observation. `sample($context, 42, $minuteEnd)` returns a metric with a stable ID for a completed minute. The calling adapter owns delivery. Other supported metrics are `messages_received` and `replication_lag`.
- Administrators can read independent retention periods and partition sizes with `SyslogRetentionApi::get($context)` and outbox and recovery state with `SyslogReplicationApi::get($context)`.

## Rules, reports and saved searches

Rule changes require the viewer and administrator realms and must be allowed on the local collector. Use a structured filter document with `SyslogRuleApi::validate($context, 'alert', $document)`. `create($context, 'alert', $name, $document)` creates a disabled rule. Use `update($context, 'alert', $id, $name, $document, true)` to enable it or `disable($context, 'alert', $id)` to stop it. The same calls accept `removal`.

`SyslogReportApi::validate($context, $document)` checks the report compiler. `preview($context, 42, $document)` uses recent stored messages. `save($context, $name, $document, $id)` stores a disabled report, with ID zero for a new definition. Use `get($context, $id)` or `generate($context, 42, $id, $since, $until)`. Administrators can enable a report with `schedule($context, $id, 86400, 3600, $notificationListId)`. The period is daily or weekly in seconds and the offset is seconds after midnight. The existing scheduler runs the stored filter globally. A device restriction on an interactive preview does not become part of that filter.

`SyslogSearchApi::list($context, $after)` includes owned, global and shared searches. Use `save($context, $name, $search, $id)` and `delete($context, $id)` for private searches. An omitted ID creates a search.

## Optional storage and ingestion

Apply [storage.sql](storage.sql) once to the configured Syslog database before using episode observations, history or ingestion. Use InnoDB for the incoming queue so a failed receipt can roll back the insert. An administrator must provision a `syslog_api_providers` row with the enabled plugin name, authorized user ID and a positive queue high-water mark. Preserve receipts for as long as retries are possible.

`SyslogIngestionApi::submit($context, $provider, $records)` accepts up to 500 records and 1 MiB per call. Supply a stable string `id`, integer `device_id`, Unix `timestamp`, `facility_id`, `priority_id` and nonempty `program` and `message` strings. The normal poller registers hosts and programs. Per-row statuses include `accepted`, `duplicate`, `CONFLICT`, `INVALID_ARGUMENT`, `NOT_FOUND` and `BACKPRESSURE`. Honor `retry_after` in seconds and reuse the original IDs. An oversized batch raises `BATCH_TOO_LARGE`.
