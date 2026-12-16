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
