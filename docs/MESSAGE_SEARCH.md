# Searching messages from a script or plugin

The Syslog tab's messages are also available to other code on the same Cacti
server, one device at a time. Use the command from a shell or a script, and the
PHP class from another plugin. Both only read.

## Command

```sh
php plugins/syslog/cli/search_messages.php --user-id=25 --device-id=42 --severity=error,critical
```

This prints the last hour's matching messages as JSON, newest first. `--count`
prints only the total, `--grouped` merges repeated messages, and `--removed`
reads the messages that removal rules moved away. Run it with `--help` for every
option. On an error it prints the code and the reason to standard error and
exits with status 1.

To read the next page, pass `--cursor` with the `next_cursor` of the last one,
`--since` and `--until` with the values it printed, and the same other options.

`--user-id` is the Cacti user whose permissions apply. The command finds only
what that user could see.

## PHP class

```php
$file = $config['base_path'] . '/plugins/syslog/includes/SyslogMessage.php';

if (!api_plugin_is_enabled('syslog') || !is_file($file)) {
	return;
}

require_once $config['base_path'] . '/plugins/syslog/setup.php';

if (!syslog_connect()) {
	return;
}

require_once $file;

$until  = time();
$result = SyslogMessage::search($user_id, 42, $until - 3600, $until, ['severity' => ['error', 'critical']]);

if ($result->error !== null) {
	// One of the codes below.
	return;
}

foreach ($result->messages as $message) {
	print $message['logtime'] . ' ' . html_escape($message['message']) . '<br>';
}
```

| Method | Returns |
| --- | --- |
| `SyslogMessage::search($user_id, $device_id, $since, $until, $filter)` | `SyslogMessageSearchResult` with `messages`, `next_cursor` and `error` |
| `SyslogMessage::count($user_id, $device_id, $since, $until, $filter)` | `SyslogMessageCountResult` with `count` and `error` |

`$since` and `$until` are Unix times. A message logged exactly at `$until` is
left out, so adjoining windows never count a message twice.

Both methods accept these filters. An unknown filter is an error.

| Filter | Value |
| --- | --- |
| `severity` | A list of `emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info`, `debug` and `other` |
| `program` | The exact program name |
| `facility_id` | The stored facility number |
| `removed` | `true` to read the removed messages instead |

`search()` also accepts:

| Filter | Value |
| --- | --- |
| `grouped` | `true` to merge messages that are the same in every field but the time |
| `limit` | Messages to return, from 1 to 500. The default is 100 |
| `cursor` | `next_cursor` from the previous page, with the same other arguments |

Each message has `seq`, `logtime`, `host`, `program`, `facility_id`,
`priority_id`, `message` and `occurrence_count`. `logtime` is in the time zone of
the Syslog database connection, so an hour repeats when its clocks go back. The
order and the pages are by the actual time. The text is as the device sent it, so
escape it for the place you show it. Messages that arrive late can fall on a page
you have already read; search the window again to include them.

## Permissions

Both methods check the account you pass: it must be enabled, hold the Syslog User
realm and be allowed to view the device. Pass the ID of the signed-in user, or of
an account set up for a scheduled task. Never take it from the request.

## Errors

`error` is `null` on success. A failed `count()` returns a `null` count, not zero.

| Code | Meaning |
| --- | --- |
| `invalid_request` | The device, time window or a filter is not usable |
| `access_denied` | The account is missing, disabled or has no Syslog User realm, or Cacti authentication is off |
| `not_found` | The device does not exist or the user may not view it |
| `unresolved_device` | The device's hostname or description is empty, unknown or used by another device, so messages cannot be matched to it alone |
| `read_failed` | There is no Syslog connection, or a query failed. The Cacti log has the details |
