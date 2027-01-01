## ChangeLog

[All published release notes](https://github.com/Cacti/plugin_syslog/blob/develop/docs/RELEASE_HISTORY.md)

[Version 5.0 release notes and upgrade guidance](https://github.com/Cacti/plugin_syslog/blob/develop/docs/RELEASE_NOTES_5.0.md) · [Contributors and change history](https://github.com/Cacti/plugin_syslog/blob/develop/docs/COMMITS_5.0.md)

--- 5.1 ---

* security#543: Keep each host and message separate when duplicate alerts are detected; an alert inside its duplicate window can notify once more after the upgrade
* security#543: Pass the match values of removal rules and saved reports as bound parameters, and accept only positive ids in the host filter
* security#543: Answer 404 for test scripts opened over the web, and let tests/seed_syslog.php write only with --confirm=<database>
* issue#502: Read the processing master's worker state on the primary database, so a read/write splitting proxy such as MaxScale no longer makes the master report running workers as failed or remove the registration of a worker that just finished
* issue#518: The Upgrade Advisor counts syslog_removed as well as syslog against the background upgrade threshold, so a large syslog_removed table beside a small syslog table is no longer upgraded inside the web request
* issue#614: A schema upgrade no longer fails with "Duplicate key name 'replication_source'" when another session finishes building the same index first, and page loads and the poller no longer repair the schema while cli/syslog_schema.php is upgrading it
* issue#534: Show one picker for each user and group sharing field in dashboards and saved searches
* issue#619: Mark remote Data Collectors for a sync after Syslog is enabled, so they do not keep it disabled
* issue#536: Add the missing replication source index on syslog and syslog_removed during upgrades from 4.x, which made message transfer scan the whole archive for every incoming row; the schema CLI audit now reports the index when it is missing
* issue#538: Fix Strip Domains: trim each listed domain, remove only the matching trailing domain instead of everything after the first dot, stop matching look-alike names such as notexample.com, and ignore empty entries that stripped every host
* issue#539: Limit the message transfer's duplicate checks to the incoming batch's time range so they read only the matching partitions instead of every partition, with an hour of margin each side so the hour repeated when daylight saving ends is still covered
* issue#540: Remove Everything uninstall now also deletes the Syslog settings on the Main and Remote Data Collectors, so a reinstall no longer inherits old options and processing cursors
* issue#541: Keep processing and alerts running after the 5.x files replace 4.x and before the upgrade runs; hooks that still name setup.php are moved to their modules on the next poller run instead of being skipped silently
* issue#541: Remove the dead top_graph_refresh hook left behind by 4.x during upgrade, and register the settings page date picker hook that 4.x never had
* issue#541: Move hooks off setup.php during cli/syslog_schema.php --upgrade too; after a CLI upgrade from 4.x, processing stayed stopped until the plugin was disabled and enabled again
* issue#541: Fix the first cli/syslog_schema.php --upgrade from 4.x failing with "Duplicate column name 'threshold_window'"; repair and upgrade no longer use Cacti's cached column checks
* issue#542: Ignore an id element in imported removal rules and reports, as alert import already does, so an import cannot overwrite an unrelated rule
* issue#542: Store report send times as seconds with a 0 default instead of the string '00:00', which logged a PHP warning on every poller cycle and left the Send Time column blank; the upgrade and report import convert HH:MM values
* issue#542: Fix the "thrie" typo in the Remote Data Collector Rules Sync description
* issue#542: Make the "45 Minutes" alert re-alert choice wait 45 minutes instead of 40; the upgrade moves existing rules to the corrected value
* issue#544: A report with no email address no longer ends the poller run when it comes due; Cacti then disabled the plugin and all syslog processing stopped. The report is skipped with a warning
* issue#545: Alert rules no longer fire a second time on messages whose transfer to the syslog table failed and was retried; the processor marks the rows its alerts have checked and the retry only transfers them
* issue#547: Pipeline health on the Main Data Collector now reports a remote collector that has stopped processing; each remote collector records its completed runs on the Main Data Collector, so a stopped remote is no longer shown as Healthy and a quiet one is not reported. Each remote that stops or recovers is announced, a remote that has never reported is listed without an alarm, and a remote enabled again gets a grace period
* issue#548: With Remote Data Collector Rules Sync on, a rule change on the Main Data Collector now marks the remote collectors for a sync, so Cacti copies the rules at its next poller run instead of at the next scheduled Full Sync (every 2 hours by default); each collector also keeps its own report send times when the rules are copied, and staging tables left by an interrupted copy are removed
* issue#549: Parallel processing workers now each get about the same number of incoming messages; the seq range was split evenly, so a few old queued messages far below the batch left nearly all of it to one worker. The README notes that the workers' transfers only overlap with innodb_autoinc_lock_mode = 2
* issue#550: A Remote Data Collector now delivers to the Main Data Collector database set by the `$syslog_replication_main_db_*` settings in the Syslog plugin's config.php; they were ignored, and received messages went to the Cacti database instead
* issue#551: A report whose email address holds only commas or spaces is skipped with a warning, as one with no address is; it was passed to the mailer, which refused it, and the report was counted as sent
* issue#552: Reports are now also sent to their Notification List, as alerts are, unless the list is disabled in thold; the list was saved with the report but never read, so a report with only a list was not sent. After upgrading, a report that had a list saved earlier starts mailing that list
* issue#553: Rules Sync now records the rules each remote collector last received and marks only the remotes that are out of date, so a remote whose sync failed is marked again, with a growing wait up to its Sync Interval, until one succeeds; remotes set to sync manually are no longer marked or named in the log
* issue#554: Alerts are no longer mailed to a Notification List that is disabled in thold, which skips such lists
* issue#555: A report is counted as sent only when the mailer accepts it; one refused, for example for an address separated by semicolons, was counted as sent
* issue#558: Plain-text Syslog alert and report emails no longer fail on Cacti 1.3, whose mailer() takes its headers as an array
* issue#563: Keep mailing Notification Lists with thold versions before 1.8, which have no enabled column; alerts, reports and the pipeline health mail failed to read the list there
* issue#564: Quote the saved search grouping column so saved searches can be saved, re-saved, applied and edited on MySQL 8, and show an error when a saved search cannot be stored instead of appearing to save it
* issue#570: Store threshold alarm times, the re-alert check bound and the report window in the database session's time zone, so threshold alarms are no longer logged hours away from when they fired when PHP and the poller use different time zones
* issue#571: Store an imported rule, saved search or dashboard hash longer than 32 characters under a stable shortened hash, so importing the same file again updates the earlier import instead of adding another copy
* issue#572: Retire the 4.x Plugin -> Syslog Administration realm on upgrade, moving its grants to the new realms, so users granted only the new realms can open the rule and dashboard pages and Cacti no longer logs realm collision warnings
* issue#574: Log partition catch-up after an upgrade as a note and keep pipeline health up while the per-run recovery limit closes the gap, instead of logging an error and reporting partition maintenance as blocked
* issue#575: Keep long unresolved hostnames distinct within the 64 character host column and warn about each unresolved host once instead of on every run
* issue#576: List every match of a System level Individual alert in its notification, up to Max Report Records, and name every matched host in the log line and SMS text
* issue#577: Make the alert suppression_schedule column nullable so alert rule inserts that leave it out no longer fail in strict SQL mode
* issue#578: Record the import time and the importing user on imported alert, removal and report rules instead of the file's values or none
* issue#579: Submit the report import page as a plain form so it no longer throws a script error on load, and return a failed report import to the Report page with its header and error message
* issue#580: Direct CLI users to Plugin Management to choose which Syslog data to remove. The CLI previously tried to display the web advisor and crashed
* issue#582: Give a new install's report body the same empty default as an upgrade, so a report saved without a body no longer mails the text 0
* issue#583: Ask Cacti to sync Remote Data Collectors after Syslog is installed, enabled or upgraded, so the remotes run Syslog within one poller interval instead of staying disabled until the next full sync
* issue#589: Honor the Re-Alert Cycle for System rules when an alarm records a device name or several devices match
* issue#595: Keep message and alert retention independent and preserve message identities during transfer and recovery
* issue#597: Stop on failed schema changes before recording an upgrade and retain indefinite installation settings
* issue#599: Preserve valid sort, page, filter and graph settings across viewer changes
* issue#604: Stabilize the inert-script HTTP test with an available port and complete responses, and make unreadable process-command-line coverage deterministic
* issue: The Alert, Removal and Report rule lists show a Filter Builder rule as readable text that keeps its AND/OR, NOT and grouping, with the full rule on hover, instead of raw JSON or a flat list
* issue: Threshold alert emails show a Filter Builder rule as readable text instead of raw JSON
* issue#623: Plain-text alert emails keep every event unchanged when a message or host name contains `<`; only the markup in the alert's own body is removed, and the Alert Log stores that same text
* issue#625: A rebuilt Remote Data Collector no longer loses its new messages: the Main Data Collector's receipts now identify the message as well as its number, so a reused number is stored as a new message and a message sent again after a lost response is still stored once, also with receipts from before the upgrade
* issue#625: Each Remote Data Collector removes its replication receipts older than 7 days from the Main Data Collector, in batches and never for a message still in its outbox; they were kept forever. A delivery account with limited privileges now also needs SELECT, UPDATE and DELETE on syslog_replication_receipts, and SELECT on syslog and syslog_removed. Grant these before you upgrade: without them delivery stops at the first repeated message, nothing is lost, and it continues once they are granted
* feature#537: Make the Remote Data Collector delivery batch size a setting; it was fixed at 100 records per poller cycle, so busy collectors could never drain their outbox; it now defaults to 1000
* feature#569: Show alarms raised on Remote Data Collectors in the Main Collector Alert Log; each remote copies its new alarms to the Main Collector exactly once, in batches, and retries after a failed delivery
* feature#601: Search and count the messages stored for one device from a script with cli/search_messages.php, or from another plugin with the SyslogMessage class, under a Cacti user's permissions

--- 5.0.1 ---

* security#529: Intropage panels for the Syslog Status cards are now per-user panels that show Syslog data only to users with the Syslog User realm, instead of one system rendering shown to anyone granted the panel in Intropage; when existing installs re-register, users' dashboard placements move to their own panel rows (keeping position and height) before the shared rendering is removed, and panels disabled in Intropage stay disabled
* feature#524: Share the Syslog Status cards with Intropage: register them as Intropage panels (per user, checked against the Syslog User realm) named `syslog_status_<card>` when Intropage is installed; panels register on install, re-sync on each main data collector poller run and unregister on uninstall, and show a "not in use" notice where a card does not apply. The Status card renderers move from syslog.php to lib/syslog_status.php so both share them
* feature#528: Add an Emerald theme stylesheet (css/emerald.css) that matches the Emerald core theme's www.cacti.net palette

--- 5.0 ---

* security: Require a CSRF-checked POST for saving, bulk actions and imports on the Alert, Removal, Report and Device Alert Rule pages and the Saved Search and Dashboard administration pages, and for saved search, dashboard and view default changes on the Syslog page; a GET request now changes nothing
* security: Refuse saved search template and dashboard saves and deletes on a Remote Data Collector whose rules are synchronized from the main data collector, as imports already were
* security: Reset a list sort column or direction that is not one of the page's sortable columns, or ASC or DESC, to the page default before it reaches ORDER BY
* security: Accept only parseable custom dates on the Syslog page, normalize them to timestamps and quote them in the message query, and no longer build an empty `sa.id=` condition on the Alert Log
* security: Show a stored alert notification on the Alert Log as escaped text, or for HTML alerts in a sandboxed frame that cannot run script, so syslog message text sent by a device can no longer run script in the viewer's browser
* security: Escape the rule owner on the Alert, Removal and Report Rule lists, the facility on the Alert Log, and the alert and report Email Body Text in HTML notifications, which is now shown as plain text with its line breaks
* security: Refuse a Syslog database name in the Syslog config file that contains characters other than letters, digits, `_`, `$` and `-`, and look for the syslog table through a bound information_schema query
* security: Allow only users with both the Syslog Administration and Cacti Settings permissions to save, import or test SQL Expression rules, or to set or change an alert's command or recovery command, including imports that update a stored SQL rule without naming its type; Rule Administrators keep every other rule edit, including rules whose stored command they leave unchanged
* security: Refuse to save, and never run, an alert or recovery command that places a substitution token such as `<MESSAGE>` inside quotes or backticks, after a backslash, or joined to other shell syntax such as `$(`, where the automatic quoting of its value is inverted or consumed and syslog message text could reach the shell; tokens must follow the start of the command, a space, `=`, a comma or a colon, a command with tokens may not use `$( )`, `${ }`, here-documents or line breaks, and the Cacti log names the alert whose command was skipped
* security: Remove the recommendation catalogues derived from network vendors' documentation (Arista, Cisco, Dell, Fortinet, HPE, Huawei, Juniper, MikroTik, Nokia, NVIDIA and Palo Alto Networks) together with their build entries and documentation, because that documentation is not licensed for redistribution with the plugin. No catalogue is loaded automatically any more; earlier 5.0 builds loaded the Cisco catalogue once on install or upgrade. Records already imported into a database are not deleted: to remove them, filter the Recommendations page by vendor and use the Delete action
* security: Add the Cacti request nonce to plugin script tags so pages comply with the Content-Security-Policy nonce migration
* security: Defuse spreadsheet formulas in CSV output while retaining `fputcsv()` quoting
* security: Escape HTML and JavaScript output contexts and restrict callback dispatch to bare identifiers
* security: Escape stored removal and report rule names in all bulk-action confirmations
* security: Limit pasted and uploaded XML rule imports to 5 MiB before parsing
* security: Require POST and CSRF validation for unused-host purge operations
* security: Substitute alert command tokens in a single pass so values containing a token name are not expanded again
* issue#513: A removal rule whose host or program lookup fails is now skipped with an error instead of turning a negated condition such as `host != router01` into a match of every message; the "SQL Syntax Entered is invalid", "Pre-processed SQL" and "filter is invalid" rule save messages are shown as plain text on every Cacti version
* issue#509: A report records its last-sent time only after its query succeeds, so a failed run, including a report's first run, is retried on the next poll instead of skipping that report period
* issue#510: CI sets the permissions of the Syslog plugin's config.php instead of setting Cacti's config.php a second time
* issue#517: A Syslog processing master that is past its timeout but cannot be identified as the same script, because the host has no /proc or the process belongs to another user, is still never signalled or replaced, but each run it blocks now logs an ERROR naming its process id, how far past its timeout it is, and that ending that process lets the next run take over; syslog_process.php also logs a NOTE, at medium verbosity or with --debug, when it skips a poll because another task such as syslog_batch_transfer.php holds the master registration
* issue#518: The Upgrade Advisor no longer starts a background schema upgrade when the web server user cannot create or write `syslog_schema_upgrade.log`, and says which file to make writable and the shell command to run instead; a launch that does not start names the progress log only if it exists; and without the posix extension in the web server's PHP, a registered upgrade is checked through /proc, or, where that cannot be read either, the advisor says it cannot tell whether the upgrade still runs and gives the shell command that clears a stale registration, instead of showing a dead upgrade as running for up to 24 hours
* issue#509: A Rows value of 0 or below -2, or a Page below 1, is reset to the default on every list page instead of dividing by zero or building a negative SQL `LIMIT`; Save Filter Settings no longer lists the retired Facility, Priority and Program dropdowns, which the page never sends, and instead clears their stored defaults, which would otherwise be re-applied to every new search as a hidden condition; autocomplete list items no longer throw a jQuery `TypeError` when bound; the upgrade from very old schemas no longer fails under `NO_ZERO_DATE`; syslog_batch_transfer.php now exits when the plugin is disabled or the database is unreachable and holds the processing lock so it never runs beside syslog_process.php; syslog_process.php, syslog_batch_transfer.php, cli/upgrade_partitioning.php, cli/syslog_schema.php and on-demand table repair now claim that lock in a single atomic registry insert and release only their own entry, so none takes it from a running holder (newer Cacti cores only recognise a holder that runs the same script) and two that start together cannot both run; and removal rules move matched messages in batches of 10,000 so a large match no longer exceeds `max_allowed_packet`
* issue#508: Fix PHP 8 fatal errors: a failed `SHOW TABLES` check during install, repair or the uninstall advisor no longer throws a `TypeError`; saving an SQL Expression Alert or Report rule that contains a literal `?` no longer throws a `ValueError`; a missing or non-numeric Report Frequency or Send Time no longer throws a `TypeError`, and a Report is only saved with a Daily or Weekly Frequency; failed lookups for search choices, hostname resolution and notification lists no longer iterate over `false`; and syslog_counter.php tolerates missing table status and stores its counters with set_config_option().
* issue#491: Syslog Status no longer fails with "Undefined constant SYSLOG_COLLECTOR_STALE_SECONDS" (and Cacti no longer disables the plugin) when Collector Staleness Threshold or Collector Backlog Threshold is set to Default; both defaults (300 seconds, 10000 messages) are now defined in `includes/functions.php` before the Status tab is drawn
* issue#484: Mark the syslog search help string in `syslog.php` as `no-php-format` and update `locales/po/cacti.pot` so the literal `%` in `LIKE` syntax is not flagged as a PHP format specifier
* issue#480: Split the syslog upgrade notice in `includes/installer.php` into separate balanced `<p>` translation strings, regenerate `locales/po/cacti.pot`, and remove orphan `locales/LC_MESSAGES/ka.mo`
* issue#479: With more than one Syslog Processing Process, the master no longer waits out the full ten second registration window on each phase when its workers have already finished or exited
* issue#479: Replace the GET_LOCK()-based Syslog processing lock with Cacti's process registry so transfer workers no longer stop writing when their database connection is routed to a different cluster node; the master, partition rebuilds and on-demand table repair now coordinate through register_process_start('syslog','master',...) and workers verify the master by process id
* issue#502: On Cacti 1.2.32 and later, the pipeline health check, partition creation and removal, threshold recovery delivery, rule synchronization and default dashboard seeding coordinate through Cacti's process registry instead of GET_LOCK(), so each stays exclusive on a database cluster where named locks are granted per node; earlier Cacti versions keep the named locks
* issue#472: Purge Syslog Devices (Utilities) crashed with "Call to undefined function syslog_db_execute()" because the hook never connected to the Syslog database; it now connects first, reports connection failures, qualifies the Syslog database, and uses NOT EXISTS so a NULL host_id no longer prevents purging
* issue#473: Syslog Status: choosing a card in Add card now appends it (Cacti's select2 dropdowns report changes through jQuery, which the card controller's native listener missed), and the Refresh interval is saved per user through a callback and refreshes the cards in place instead of reloading the page
* issue#473: Bound every log query at the current time so empty future partitions are always pruned, whatever the filter's own date range
* issue#473: The partition rebuild CLI now refuses to start while Syslog processing is enabled and holds a database lock that syslog_process.php also takes (on a connection of its own, so nested locks cannot release it); copies stored and removed messages without seq into a replacement whose AUTO_INCREMENT starts above the original high-water mark; verifies each 50,000-row batch by checksum and checkpoints it for resumable retries; widens the incoming queue in place to keep its sequence identities; and refuses legacy DATETIME history before changing anything
* issue#458: Initialize and validate the active tab before saving view defaults, avoiding a TypeError that disables Syslog and stops processing
* issue#459: Explain that SQL Expression rule previews search only queued incoming messages, so an empty preview is not mistaken for an alert-processing failure
* issue#459: Legacy "Facility is" removal and alert rules compared the facility name (for example `local7`) with the numeric `facility_id` column of the incoming table, which MySQL evaluates as facility 0 (kern). Removal rules therefore discarded or transferred kern messages instead of their own facility, and facility alerts never fired. The name is now resolved through the facility reference table, as the rule preview, rule editor and stored-table removal already did. `syslog_process.php --debug` now names each removal rule that matched and how many messages it took, and notes host-level alerts skipped for having no matches, so a removal rule that takes messages before an alert sees them is visible
* issue#461: Fit message previews to the available column width instead of cutting them to 100 characters
* issue#456: Avoid PHP 8.6 deprecation warnings during schema checks by using object IDs for the connection cache key
* issue#440: Remember only a successful table creation (not updates of existing tables) when avoiding repeated schema operations, so schema drift on an existing table, such as a narrowed owner column, is still detected and repaired within the same request
* issue#451: Treat the stale hostField value 'host_id' (shipped in config_local.php.dist since 2022) as the syslog_incoming 'host' column, and correct config_local.php.dist, so the device-rule mute/maintenance filter and host alerts no longer fail with "Unknown column 'syslog_incoming.host_id'" during alert processing
* issue#452, issue#453: Resolve remote collector hostnames from the Cacti poller table over the Cacti connection instead of joining it on the Syslog connection, and tolerate a failed query, so the Syslog Status and Dashboard tabs no longer throw a TypeError that disabled the plugin when the Syslog tables live in a separate database
* issue#440: Avoid repeating successful schema operations and seed the default dashboard after schema setup, preventing duplicate table creation during installation and upgrade
* issue#199: Duplicate Partition name errors
* issue#250: Fix date filter persistence by validating before shift_span detection
* issue#252: hardening: escape device hostname output in syslog view; parameterize alert API functions
* issue#256: hardening: prevent CSV formula injection and malformed CSV output in exports
* issue#258: Execute CREATE TABLE SQL correctly during replication sync
* issue#259: hardening: require POST and a CSRF token for the purge syslog devices utility
* issue#260: hardening: replace eval-based callback execution in syslog autocomplete JS
* issue#262: Harden CSV exports and XML import payload handling
* issue#278: Extract alert command execution into shared helper in functions.php; command tokenization now uses preg_split (handles tabs and consecutive spaces); /bin/sh fallback for non-executable command templates removed (use absolute paths with execute bit set)
* issue#278: Extract duplicated alert command execution paths in syslog_process_alerts
* issue#298: syslog poller: lock timeout, signal handler, and earlier partition rotation
* issue#300: Syslog table drop with no apparent reason
* issue#317: Defer automatic partition reorganization when overflow estimates exceed 100,000 rows or 128 MiB, or cannot be read; preserve the safety partition and report the reason through maintenance health.
* issue#317: Expire partitions by their actual UTC upper boundaries instead of partition count, preserving cutoff-spanning partitions and supporting legacy TO_DAYS layouts.
* issue#317: Make incoming transfers transactional, lock overlapping slices, and skip existing source identities on retry to prevent duplicate local archival.
* issue#317: Preserve unarchived incoming messages regardless of age, retry crash-stranded rows, and require a matching history or durable outbox identity before removing incoming data.
* issue#317: Compute syslog and reference-table retention cutoffs in UTC with gmdate() so they agree with the integer UTC epoch partition boundaries and cannot drift with the server timezone or DST transitions
* issue#434: Stop partition recovery from wedging with MySQL error 1493 ('VALUES LESS THAN value must be strictly increasing') when an existing partition boundary already covers the day being created. Both syslog_partition_check() and syslog_partition_create() decided a daily partition was missing purely by name, so a table carried over from an older TO_DAYS schema, or left inconsistent by an interrupted 4.2-to-4.11 upgrade, would repeatedly emit a REORGANIZE of dMaxValue that MySQL rejected, leaving writes parked in the dMaxValue safety partition. Both now compare the target boundary against the highest existing concrete boundary, so already-covered days no longer count as missing, no longer consume the bounded per-run recovery budget, and are treated as a successful no-op, while genuine gaps are still created
* issue: Syslog pages are readable in every Cacti theme again: dashboard chart labels, legends and donut titles follow the theme text color instead of the SVG default black (unreadable on Dark, Deepness, Sunrise and Paper Plane); Status cards and toolbar take the theme's text color when the page text would vanish on the page background (Sunrise); Paper Plane no longer paints log messages and host, program and severity pills as grey button blocks; muted status labels follow a re-themed parent; and the time-series x-axis shows only the time for single-day ranges and thins its ticks so the labels no longer overlap; donut panels with more than six slices put the legend below the chart and drop the centre title, which the panel header already shows and a small donut clipped
* issue: Load Cacti's lib/poller.php before the process-helper compatibility shims so a later include of it (for example during plugin upgrade checks) no longer fatals with "Cannot redeclare cacti_process_still_running()" on Cacti 1.2.32+
* issue: Tombstone the replaced cli/updatedb_convert_ms.php so upgrades remove it; it truncated the message tables and failed on legacy TO_DAYS partitioned tables. Use cli/upgrade_partitioning.php --convert-ms instead
* issue: Keep log column resizing within the results area on both log tabs, preserve message ellipsis, and use an accessible Font Awesome export button
* issue: Load grouped message details only on expansion, 50 at a time, preserving the displayed query's date range and filters instead of rendering every occurrence into hidden rows
* issue: Place Cancel before an active submit-type Save button in Save Search As, support Enter through a separate dialog form and the existing callback, and show a Font Awesome refresh glyph that spins only while results callbacks are running
* issue: Remove message-row and lightbulb hover tooltips, keep details in the click-open flyout, and fix the recommendation column at 20 pixels with a centered header
* issue: Remove recommendation callbacks on message hover, show a theme-aware lightbulb before messages with matching recommendations, and include the CSRF token in the details flyout's fallback POST
* issue: Trim leading and trailing parentheses and square brackets from incoming program names before reference lookup and rule processing
* issue: Align the saved-search Default label beneath Name and use Cacti's toggle switch, restore full-message hover tooltips alongside the details flyout, and retain the active search and date range when fetching grouped message details
* issue: Cache populated Syslog realm ID lookups per display name for the current request while continuing to check the current user's permissions on each call
* issue: Creating an Alert or Removal rule with the SQL Expression match type failed in the browser with "An invalid form control is not focusable" because the hidden Filter Builder's required fields still took part in form validation; the hidden builder is now disabled
* issue: Exercise the grouped-message detail query directly in regression tests without dynamic code evaluation or interpolated fixture table names, and cover unavailable or failing gzip operations
* issue: Keep a leading `%` as a literal part of a Cisco recommendation identifier; it must match the message word as written instead of being silently added or removed
* issue: Re-importing a full Recommendations export rejected the 860 bundled records whose identifiers contain characters such as `|`, `#` or brackets (an over-strict identifier check). Imports now accept any identifier without spaces, write each rejected record to the Cacti log with its position, identifier and reason plus a one-line summary, and warn about identifiers that can never match a message
* issue: SQL Expression report emails showed an empty Host column and logged PHP "Undefined array key" warnings; the report query now resolves host and program names
* issue: The Alert and Removal rule filter panel no longer shows the Dark theme's tiled jQuery UI background in Dark and Deepness, and Deepness gets its own Syslog surface colors instead of Dark's (Deepness reuses Dark's jQuery UI styles, which the Syslog views sample)
* issue: The rule Test preview dialogs on the Alert, Removal and Report Rules pages are no longer modal, so the rule can be edited while the preview stays open
* issue: Theme fixes: in Midwinter the rule Filter Builder text and buttons inherited the theme's mid-grey text at about 3.5:1 contrast and now use Midwinter's own palette (including its light color mode); in Paper Plane, whose buttons are light text on a dark fill, the Syslog search builder's add buttons were white on white and now fall back to the body text color; the rule Filter Builder no longer overflows the form column on the rule edit pages
* issue: Clicking a host or program on the log view, or Filter by device or program in the message details, reloaded the whole page, and clicking the same host again added a duplicate condition. Filters now apply as a callback into the page, values already limiting the search are marked and are not added twice, and the search, clear and refresh actions also reload as callbacks (exports still download through a hidden frame)
* issue: Dragging a column edge on the log view did nothing and then sorted the column. The message column claimed all spare width under the automatic table layout, which ignored the dragged widths, and releasing the drag over the header text counted as a sort click. The log tables now use the fixed layout so resized widths hold, the message column absorbs the change instead of the neighbouring column, and the click that ends a resize no longer sorts
* issue: Filter Builder conditions such as `Host != router01` or `Program != sshd` on Report Rules and retroactive removal against stored messages selected only the excluded host or program, because mapping names to ids dropped the negation
* issue: Opening one of the log view's menus (Manage, View options) or dropdowns left any others open, so several could be open at once; opening one now closes the rest, and clicking elsewhere on the page closes them all
* issue: Testing a Filter Builder report after visiting the Alert or Removal Rules page could send the previous page's conditions; Test now uses the builder that belongs to the form being tested
* issue: The grouped Count column now shows thousands separators for the current language
* issue: The log view's action and menu controls (Search, Clear, Refresh, Export, Save and the Manage menu) are now real `<button>` elements of equal height; Search uses the active theme's primary button colors instead of a fixed green, and Results limit is renamed Rows and sits on the action row to save vertical space
* issue: The System Logs and Alert Logs tables always showed a horizontal scroll bar: the column-resize handle of the last header cell sits 5px outside the table and overflowed the results area. In Midwinter the results area also collapsed to zero width beside the theme's floated tab bar, pushing the whole table off the page
* issue: Apply the Max Report Records setting to threshold alert messages
* issue: Archive host and program removal rules without an ambiguous column error
* issue: Automatically repair collector-local schema before remote Syslog queries and processing after reinstall; keep failed message queries from disabling the plugin with a return-type error
* issue: Backport the PHP 8.0 syntax that prevented the Syslog pages from parsing under a PHP 7.4 web server (match() expressions, union type declarations such as string|false and int|string, and mixed type declarations) across includes/functions.php, syslog.php, syslog_reports.php and syslog_removal.php; includes/functions.php loads on every page, so on PHP 7.4 the file failed to compile and the page returned a blank 503 while the CLI poller on a newer PHP kept working. The documented parameter/return types are retained in the PHPDoc blocks, restoring the declared 1.2.23 compatibility floor
* issue: Bound digest backfill to the registered master and a fixed migration range, retaining the last durable cursor when a batch or progress write fails
* issue: Check sender names with A and AAAA records, accept IPv4 and IPv6 addresses without a lookup and store IPv6 addresses in one canonical form
* issue: Correct validation error when creating an Alert Rule
* issue: Count equal retained and removed log totals correctly and remove all plugin-owned tables during uninstall-all
* issue: Create dashboard, status, saved-search and share tables with a string primary key on Cacti older than 1.2.32, whose db_table_create() fataled on an array primary key, so the 4.2 to 4.11 upgrade completes on the 1.2.23+ compatibility floor
* issue: Don't use MyISAM for non-analytical tables
* issue: Drop the syslog_saved_searches table during a full uninstall; it was previously left behind
* issue: Evaluate the remaining alert rules when one rule fails to compile instead of silencing all of them
* issue: Fix a fresh install with "Indefinite" retention (days = 0) never creating today's concrete partition, since the off-by-one fix in the historical loop bound would otherwise start the loop one day before today; the starting bound is now clamped so today's partition is always created
* issue: Fix an off-by-one in partitioned syslog table creation that over-provisioned one extra historical partition, causing the first retention prune after install to immediately drop a freshly created partition
* issue: Fix date filter not being respected when searching
* issue: Fix DOM race condition and dropdown rendering in modals
* issue: Fix PHP 8.2+ compatibility
* issue: Fix Statistics page redirecting to logs
* issue: Fix upgrade-time "Unknown column 'hash' in 'WHERE'" errors by guarding hash backfill queries with syslog_db_column_exists(); existing saved searches, dashboards, alerts, removal rules, and reports now get hash values backfilled before later upgrade steps reference the column
* issue: Group the All records dashboard queries per log table so panels show every host, program and time bucket
* issue: Keep alert, removal and report rules when the upgrade type Truncate is chosen; it now discards stored messages only
* issue: Keep asterisks inside a host-level alert rule expression intact when the grouped query is built
* issue: Make HTML escaping behavior explicit across PHP 8 versions
* issue: Make the Dashboard tab theme-aware so its labels and the empty-state and panel cards follow the active Cacti theme instead of a baked light palette (unreadable on dark themes), order the Add Panel and Dashboard Name dialog buttons so Save sits to the right of Cancel, and rebuild the Syslog Status tab with native Cacti sub-header boxes and cactiTable rows
* issue: Make the System Logs view theme-aware across the Cacti theme fleet by moving the dark-surface row, label, details, and search-panel palette out of the shared css/search.css and into each dark theme's css/<theme>.css (dark, deepness, midwinter, sunrise), so themes beyond dark and midwinter no longer render light row tints under the theme's light text; correct paper-plane to the light palette to match its light data tables and add css/<theme>.css for the remaining packaged themes (cacti, carrot, hollyberry, raspberry)
* issue: Making changes to support Cacti 1.3
* issue: Pass a boolean (not the integer 1) to api_plugin_register_hook()'s $enable argument so the hook registration stays type-correct under Cacti 1.3's strict bool type-hint (the int only coerces while the file lacks declare(strict_types=1))
* issue: Polyfill cacti_process_still_running() and cacti_process_kill() so the poller does not fatal on Cacti releases older than 1.2.32, where those core helpers do not yet exist; the fallbacks validate the PID range and confirm command identity through procfs like the native helpers
* issue: Reject imported alert rules whose match type produces no query
* issue: Remove all plugin-owned tables from remote collectors through Cacti's native API when uninstalling all Syslog data
* issue: Repair missing tables automatically on the main collector as well as remotes, and skip processing when schema repair fails
* issue: Repair plugin integration CI, execute regression tests, and reject empty import files safely
* issue: Report dashboard write failures and roll back partial deletes, copies and panel ordering changes
* issue: Reprocess only the selected removal rule instead of every enabled rule
* issue: Resolve Cacti 1.2.x main-poller default database connections explicitly for Syslog rule replication
* issue: Restore the incoming-to-syslog archive INSERT so its outer SELECT no longer redeclares a second unbound poller_id placeholder (SQLSTATE HY093 "Invalid parameter number" made every transfer fail with "Unable to archive incoming records") and reads the derived table's columns instead of the out-of-scope syslog_incoming alias
* issue: Route rule imports to the configured Syslog database and publish complete remote rule snapshots with source-aware schema transfer and failure-safe replacement
* issue: Show the Syslog Status card refresh glyph again by using Font Awesome's fa-sync-alt (the bundled Font Awesome 6 no longer renders the Font Awesome 4 fa-refresh alias)
* issue: Stop hostname lookups after a time budget per processing run so senders cannot stall the poller
* issue: Stop preloading every distinct program into the query-builder choice list; on a busy collector the unbounded SELECT over syslog_programs built a very large choice array that could exhaust the PHP memory limit and fatal (HTTP 503) when opening the Alert, Removal and Dashboard editors, while the Report editor (which does not use the filter builder) kept working. The program and program_id fields already resolve through the bounded AJAX suggestion endpoint, so only the small facility and priority enumerations are preloaded now
* issue: Suppress automatic schema repair during plugin lifecycle operations and while Syslog is disabled or uninstalled; stop stale processor launches before they can recreate removed tables
* issue: The install advisor for Syslog was broken in current Cacti releases
* issue: Treat an empty incoming queue as drained rather than missing data, and evaluate stale queued messages even when new messages continue arriving
* issue: Use integer UTC partition boundaries and preserve `dMaxValue` as a fail-safe write partition
* issue: Validate imported alert rules like edited ones and ignore row ids in import files
* issue: Validate imported saved search templates like edited ones
* issue: Widen rule owner columns to the 50 character Cacti username limit through the standard schema upgrade helper
* feature#473: Add an Hourly or Daily (default) Partitioning Level under the renamed Data Retention and Partitioning settings, the install advisor (replacing the unused Partitions per Day option) and silent install options. A changed level takes effect only when cli/upgrade_partitioning.php (or its new --partition=hourly|daily option) rebuilds the tables; until then maintenance follows the existing layout and Settings and Status show the change as pending. Hourly tables keep at least two days of partitions ahead so dMaxValue reorganizations stay instant
* feature#473: Refuse to save Syslog settings, install, or rebuild when retention, pre-create window and partitioning level need more partitions than the database server supports (8192, or 1024 before MariaDB 10.0.4 and MySQL 5.7), or when Hourly is combined with Indefinite retention
* feature#46: Add Recommendations. A vendor-neutral `syslog_recommendations` table maps a message identifier (a Cisco `%FACILITY-SEV-MNEMONIC`, a Juniper `RPD_OSPF_NBRDOWN`, and so on) to an explanation and a recommended action. Hovering over a row in the Syslog tab now asks the server for a matching recommendation and shows its explanation and recommended action in the tooltip. Console > Syslog Settings > Recommendations (Syslog Administration realm) adds, edits and deletes records and imports and exports them as JSON, using field names drawn from Sigma and the Elastic Common Schema so catalogues from other suppliers can be converted.
* feature#325: Add an install-time timestamp precision choice for the logtime column. New MariaDB installs default to millisecond TIMESTAMP(3), which preserves sub-second ordering and still RANGE partition-prunes; MySQL installs are fixed to second precision because MySQL cannot prune a fractional partitioned column, and an explicit millisecond request on MySQL is rejected. Upgrades never migrate the schema automatically; switch an existing MariaDB install with cli/upgrade_partitioning.php --convert-ms during a maintenance window. README documents forwarder configuration (rsyslog, Cisco, Juniper, Arista, syslog-ng) for delivering sub-second timestamps
* feature: `cli/syslog_schema.php --repair` and `--upgrade` now print each step as it runs, from the first database connection on: numbered phases, each table create (`Creating table: X`) and each table structure check (`Checking table structure: X (columns)`, which adds or alters only what differs and names the columns it covers), each ALTER/CREATE/DROP statement and column addition the plugin runs directly, with its elapsed time, and a warning before a structure check or statement on a table of 10,000 or more rows that it can run for a long time, so a long alter on a large table no longer looks like a hang. The script registers in Cacti's process table, refusing a second concurrent repair or upgrade, and records its outcome in the Cacti log
* feature: When the syslog table holds more than 10,000 records, the browser Upgrade Advisor says so and a confirmed upgrade runs `cli/syslog_schema.php --upgrade` in the background with the configured PHP binary, so web server and PHP time limits cannot interrupt it. A message confirms the background upgrade started and names the file its progress is written to (`syslog_schema_upgrade.log` beside the Cacti log). While it runs the advisor disables Upgrade and refuses another upgrade, including a posted confirmation, and a Refresh button finishes enabling the plugin once it is complete. The new plugin version is recorded only after the command line upgrade passes its final table check, so a failed or unfinished background upgrade is never reported as complete; the advisor shows why the last upgrade failed, or that its process stopped before finishing, until an upgrade succeeds. The advisor also shows the equivalent shell command for administrators who prefer to run it themselves
* feature: Add collector scripts in contrib/recommendations/vendors/ that build Arista, Cisco, Dell, Fortinet, HPE, Huawei, Juniper, Nokia, NVIDIA and Palo Alto Networks recommendation catalogues from each vendor's published documentation, for import on a site's own Recommendations page. They obey robots.txt and use browser-saved documents where a vendor does not allow scripted downloads; the catalogues remain under the vendor's terms and are not redistributable. See docs/VENDOR_COLLECTORS.md
* feature: Add a manually importable, hand-written Linux recommendation catalogue in docs/linux-curated.json.gz: 70 pattern recommendations with recommended actions for kernel memory, lockup, crash, hardware, storage, filesystem, RAID, network, time, authentication, security-module, systemd and logging messages, built from contrib/recommendations/linux-curated.json, whose sample messages the unit tests replay
* feature: Among matching pattern recommendations, the details flyout now shows those with a recommended action first, so curated advice wins over description-only records whichever catalogue was imported first; patterns are now stored exactly as written instead of having surrounding spaces trimmed
* feature: Add a manually importable Linux pattern recommendation catalogue in docs/linux-wazuh.json.gz with 411 records converted from 315 rules of the Wazuh 4.14.11 ruleset (GPL-2.0), covering core Linux services, mail, network services and databases; contrib/recommendations/extract_wazuh_rules.py converts the rules and decoders, and build_catalogues.py now keeps the regex and program fields
* feature: Add pattern recommendations. A recommendation may carry a PCRE pattern (`regex`) and an optional syslog program (`program`, which may start or end with a `*` wildcard); it is then matched by the pattern instead of its identifier, after identifier matches, and applies to every sender except a Cacti device recognised as a different vendor. Patterns are validated on save and import (they must compile, be at most 1,024 characters and not match an empty message), run under a reduced PCRE backtracking limit, and are loaded once per request (at most 2,000, within PHP's compiled-pattern cache). Flagging a page of messages runs at most 200,000 pattern evaluations, and a failed pattern load reports that recommendations could not be loaded. The Recommendations page gains Pattern and Program fields, a Pattern column and a Match By filter; import and export carry the new fields only for records that use them. Upgrades add the `regex` and `program` columns to `syslog_recommendations`
* feature: Add a manually importable Linux recommendation catalogue in docs/linux.json.gz with the 102 entries of systemd's journal message catalog (v262.2), keyed on the journal MESSAGE_ID that rsyslog or syslog-ng forwarders can append to the message; contrib/recommendations/extract_systemd_catalog.py converts the catalog for build_catalogues.py, and devices whose sysDescr or template mentions Linux but no network vendor are now recognised as Linux for recommendation scoping
* feature: Recommendations are matched only against the sending device's vendor (and vendor-neutral records) when the syslog host is a Cacti device whose vendor is recognised from its SNMP sysDescr or device template and has records; other hosts match every vendor, except that all-digit identifiers then match only vendor-neutral records
* feature: Preserve legacy DATETIME logtime history (including TO_DAYS partitioned tables) in cli/upgrade_partitioning.php with --source-time-zone=<zone>. Before any change the zone must be known to PHP/Cacti and the Syslog database, both must agree on its offsets across the stored history, and every value must exist in it. Stored and removed messages are then renamed and copied in verified batches in that zone, and a retry must reuse the same zone
* feature: Add a data-preserving partition rebuild CLI with optional --convert-ms, verified 50,000-row batch copies, interrupted-copy recovery, and database-size, extra-disk-space and several-hour maintenance warnings
* feature: Standardize both schema and partition CLI help with Cacti-style version banners and options, separate maintenance warnings, and replace the unreleased millisecond converter with --convert-ms
* feature: Report Rules gain the Filter Builder (previously listed but never shown) and a Test button that previews matches against the most recent stored messages; Filter Builder reports are compiled to bound SQL and processed like the other match types
* feature: The Recommendations Import button, filters and import submission now run as callbacks instead of full page loads, like the other Syslog Settings pages; the list explains how recommendations are matched
* feature: The Report Rules Message Match String is a resizable text area, taller for SQL Expressions
* feature: Accept .json and .json.gz recommendation imports, and export gzip-compressed JSON by default
* feature: Add a Skip Total Row Count general setting for large installations. When it is on, the System Logs and Alert Logs tabs no longer count every matching record; the page reads one record beyond the page and offers Previous and Next until the last page
* feature: Clicking a System Logs or Alert Logs row opens a Message details flyout on the right, in the style of the active theme. It requests the record from the server (`syslog.php?action=message_details`, which returns JSON for stored, removed and alert log records) and shows its details, the full message, the matching recommendations and the rule and filter actions. The flyout survives the page's auto refresh, and Copy link produces a `details=` address that reopens the record
* feature: Date conditions follow Cacti's timespan selector: In the last gains 30 minutes to 2 years presets, and the new In the range operator selects Day Shift, This Day/Week/Month/Year or Previous Day/Week/Month/Year, honoring the user's First Weekday and the Day Shift settings
* feature: Restore the Trim selector beside Refresh: Fit Column, All Text (wrapped) or 30 to 300 characters, saved with Save Settings
* feature: Saved searches can be marked Default in the Save prompt, which is no longer modal. The default search of each tab is applied the first time the tab is opened in a session with no filter set; saving another default replaces it and deleting it clears it
* feature: Add a 'Test rule' action to the Alert and Removal rule editors: a read-only preview compiled through the existing QueryBuilder and parameterized SQL paths returns the matching count plus a bounded sample of escaped messages, without saving, enabling, deleting, alerting, emailing, executing commands, or altering any data; the action respects realms and CSRF protection
* feature: Add a Dashboard tab with per-user dashboards of chart panels: timeseries (line/area/bar) and breakdown (donut by host, program, facility, or priority) panels chart System Logs and Alert Logs through the same logical search DSL as the log viewer; panels can start from a saved search and every write re-verifies dashboard ownership
* feature: Add a fail-safe for partition maintenance: when the partition metadata for the syslog or syslog_removed table is invalid or incomplete, or a required partition cannot be created, all partition creation and retention pruning stops, the dMaxValue safety partition is never dropped, and the blocked condition with its remediation step is logged and shown on the Syslog Status page
* feature: Add a manifest.json that drives upgrade-time "housecleaning": when genuinely upgrading from an older version, syslog_prune_files() (run from the shared syslog_check_upgrade() path so every version-aware entry point - the plugin upgrade hook, the re-enable path and cli/syslog_schema.php - cleans up) removes files and directories that older layouts shipped but that have since moved or been deleted (for example the old top-level database.php/functions.php now living under includes/), so a stale module can no longer redeclare a function and fatal the plugin on load after an upgrade. User-data paths (config.php, config_local.php) and VCS metadata (including .git/.md descendants nested under a tombstoned directory) are never touched, tombstones reached through a symlinked parent or that resolve outside the plugin are refused, a fresh install or same-version repair leaves the dev-only tests/ tree intact, and a CI check (tests/bin/validate-manifest.php) keeps the manifest's expected-file list from drifting
* feature: Add a right-edge resize strip so panel width can be dragged directly (ew-resize) instead of only the small corner grip
* feature: Add a Syslog-owned durable replication outbox for configured Remote Data Collectors; processed events are delivered idempotently to the Main Collector for centralized viewing, retained through outages, and retried during recovery, while intentionally discarded records remain unreplicated
* feature: Add an All Users / All Groups option to the Shared With Users and Shared With Groups selects of the admin Dashboards and Saved Search Templates pages: a single stored "all" grant makes the item visible to every signed-in user, instead of selecting each account one by one
* feature: Add an auto-refresh interval dropdown and a manual refresh glyph to the Syslog Status toolbar (mirroring the intropage refresh concept); the interval persists through the page's auto-reload and the refresh glyphs spin while their cards reload
* feature: Add an optional Recovery command to threshold alert rules, with correlated breach/clear script context and durable collector-owned clear retries
* feature: Add bounded multi-day partition recovery: a new 'Partition Recovery Limit' setting caps how many missing partitions are created per table per poller run so large gaps heal over several cycles; retention pruning stays deferred until the future write horizon is restored, and each blocked run reports the remaining gap, the stop reason, and whether writes are accumulating in dMaxValue
* feature: Add collector health metrics to the Syslog Status tab: last received log timestamp, oldest unprocessed incoming message age, current incoming backlog, records processed in the latest run, and a warning when data looks stale or the backlog exceeds the new 'Collector Staleness' and 'Collector Backlog Threshold' settings; unavailable metrics read as Unavailable instead of invented values
* feature: Add dashboard sharing, gated by a new "Share Dashboards" user and group permission realm: owners with the permission can share a dashboard with all syslog users, shared dashboards are view-only for other users and offer "Save as my copy" to clone one into their own list, and administrators manage every dashboard (including those of deleted users) from a new Console page under Syslog Settings
* feature: Add Device Alert Rules for device-wide alert handling: administrators can pause a device's non-exempt alerts until a selected time or indefinitely, choose a priority threshold that always passes through device pauses and maintenance windows, and allow all device alerts during maintenance for critical devices
* feature: Add drag-and-drop panel reordering: drag a panel header and drop it above or below another panel; the placement line previews the target and the server renumbers positions gaplessly
* feature: Add JSON export and a matching Import form to the Saved Search Templates and Dashboards admin pages, and give both pages the same filter/header bar (search, rows, Go, Clear, Import) used on Alert Rules, Removal Rules, and Reports
* feature: Add message grouping functionality to collapse duplicate syslog messages and display occurrence counts
* feature: Add optional Alarm Manager forwarding per alert rule, retain Syslog Alarming as the default and fallback, and preserve threshold episode recovery behavior.
* feature: Add parallel syslog processing: a new 'Maximum Syslog Processing Processes' setting splits hostname resolution and incoming message transfer across worker processes on disjoint seq ranges, following Cacti's boost poller model, with signal-safe teardown and single-process fallback
* feature: Add per phase processing telemetry: the poller records start time, end time, duration, and processed count for partition maintenance, reference updates, removal rules, alert evaluation, incoming transfer, and report processing through the syslog_status table; the Syslog Status tab shows the latest phase timings and highlights the slowest phase
* feature: Add per-user and per-group dashboard and saved-search sharing to the admin Dashboards and Saved Search Templates pages with Cacti's jQuery multiselect widget: grants are stored in new syslog_dashboards_perm and syslog_saved_searches_perm tables, granted dashboards and searches appear to their users in a new "Shared With Me" group of the viewer's selects, and share rows are cleared when their item is deleted
* feature: Add poller-driven pipeline health alerts for stalled processing, incoming backlogs, remote synchronization failures or delays, and blocked partition maintenance; expand the existing Status health card with check results and email delivery status, with optional problem, reminder, and recovery notifications
* feature: Add Refresh button to reload the current results page without resetting the filter or pagination
* feature: Add Remote Data Collector processing, rules-sync, and record-storage options to the setup advisor; reject Aria selections whenever any collector option is enabled
* feature: Add saved searches: store named filter definitions (conditions plus record type and grouping), apply them from a dropdown, and manage them with New/Edit/Delete/Save As; a new 'Syslog Saved Searches Admin' realm gates Make Global. Saved searches keep the date range dynamic (last day by default)
* feature: Allow filtering the log view by clicking a device or program in the results
* feature: Allow the use of Aria Storage Engine for MariaDB databases
* feature: Allow users to share saved searches with each other, gated by a new 'Syslog Saved Searches Share' realm; admins get a Console search admin page to manage all saved searches, and the delete button for global searches is hidden from unauthorized users (new realms added to upgrade)
* feature: Bring the visual Filter Builder to Removal Rules with the same styling as Alert Rules; legacy string, host, program, and facility match types plus SQL Expression remain unchanged
* feature: Collapse the System Logs filter panel by default and recoup vertical space with tighter result-row padding and message line-height; a saved expanded preference or an active search error still opens the panel
* feature: Converge the Syslog Status cards and the user chart Dashboards on the shared Cacti dashboarding Card API (js/cards.js + css/cards.css), so both render with the standardized .cc* card chrome (drag/keyboard reorder, show more/less, maximize, refresh, remove) and the bundle stays byte-identical across plugins for promotion into Cacti core; the Status-tab controller moves out of js/functions.js into a thin js/syslog_dashboard.js adapter over the shared controller, and the chart panels adopt the same chrome while keeping their continuous drag-resize
* feature: Deprecate the Statistics tab and remove statistics data collection and database setup
* feature: Deprecate traditional (non-partitioned) tables: new installs always create partitioned tables and only offer InnoDB and Aria storage engines; existing traditional installs keep working with a notice advising migration
* feature: Enhanced hostname validation to resolve against Cacti host table when DNS lookup fails, replacing hostname with Cacti host description
* feature: Extend the Syslog Status tab with per-table partition date coverage, estimated dMaxValue occupancy and size, last successful maintenance, recovery progress, and a bounded recent-maintenance history
* feature: Group all syslog permission realms under their own "Syslog" section on the User and Group Permissions pages, as the audit plugin does, instead of the generic Plugin Permissions section; this also moves the Share Saved Templates and Share Dashboards realms, which previously fell under the generic section
* feature: Improve message readability: label facility, host, and program columns,
* feature: Keep all SonarCloud-reported lines within the 120-character limit by reflowing long SQL calls, ternaries, mappings and misaligned PHPDoc comment blocks, and associate the Device Alert Rule filter controls (Search, Enabled, Rules) with accessible labels
* feature: Let administrators reassign the owner of a dashboard or saved search template from the admin edit pages through an owner dropdown instead of the read-only owner display
* feature: Let users drag the Syslog Status cards by a header handle to reorder them; the chosen order is saved per-user in the settings_user table and restored on the next visit
* feature: Log per worker SYSLOG STATS lines in the boost poller style (Time, ProcessNumber, Records, Resolved) so parallel processing work is attributable per process in the Cacti log
* feature: Make dashboard panels resizable: drag the corner handle to span up to three grid columns and set the chart height; sizes persist per panel and dialog saves keep a user's custom sizing
* feature: Manage the Syslog Status cards like intropage panels: per-card header tools show more / show less (only for cards that support it), open the card in a large dialog, refresh its data in place, or remove it; an "Add card" catalogue lists any cards not on the page and injects them back on demand, and the whole layout (which cards are present, their order and expanded state) is saved per-user in a single settings_user row
* feature: Rebuild the search area: support custom searches, allow users to hide/show the search box, add date range presets, and move the row limit into the search area; redirect-only buttons (Alerts, Removals, Reports) removed
* feature: Refactor JavaScript by consolidating inline code from PHP files into centralized js/functions.js
* feature: Repaint the Syslog Status card headers with the active theme's native html_start_box title bar (sampled from the live cactiTableTitle at runtime) instead of a flat surface tint so they match Cacti on every theme, widen the card grid from 6 to 8 columns, drop the card corner radius, and give each header one of four translucent severity overlays - a neutral grey "no severity" default plus intropage's good / warning / error palette (#94b36b / #ff8f1e / #cc0000)
* feature: Replace the inline Delete buttons on the admin Dashboards and Saved Search Templates pages with Cacti's standard selection checkboxes and bulk actions dropdown, matching the Alert Rules page: deleting now asks for confirmation, lists the selected items, and runs through the shared selected-items dispatch helper
* feature: Restyle the System Logs and Alert Logs severity legends as rounded, evenly spaced, solid-colour chips that line up with the Thold status legends, with theme-appropriate backgrounds loaded from a per-theme css/<theme>.css file (falling back to a theme-neutral css/legend.css)
* feature: Show parallel worker activity on the Syslog Status tab: worker processes currently running and the records and hostnames each worker handled during the last parallel run
* feature: Use TEXT for message columns previously limited to VARCHAR(2048), including existing installations
* docs: Add a NOTICE file and a SPDX `.license` file for every recommendation catalogue, and `copyright`, `license`, `license_url` and `source` fields in each catalogue's JSON
* docs: Add a Recommendation sources and licensing table to the README naming, for every bundled catalogue, its vendor, source, copyright holder and license, and how it was obtained
* dev: Bundle css/card-widgets.css, a byte-identical copy of the Cacti core Card API chart-widget stylesheet (Cacti/cacti#9322, Cacti/cacti#9323), and load it only on cores that do not ship include/css/card-widgets.css, so card bodies can use the shared .cc* chart widgets, including the CSS-only progress ring, on older cores
* dev: Sync js/cards.js with the Cacti core Card API controller (Cacti/cacti#8928): defer a card refresh until an in-flight grow or shrink settles so it no longer reverts the resize, target drops by row start so a taller card no longer captures a drop in a later row and a dragged card alone in its row no longer jumps up a row, and bind the add-card control once so a re-initialised grid receives added cards

--- 4.2 ---

* issue#184: Unable to remove messages by expression from 'program' column
* issue#208: Uncaught ValueError: escapeshellarg()
* issue#211: Device Filter missing devices
* issue#216: Documentation correction for rsyslogd config for version above 2.4
* issue#217: Fixing Removal Rule SQL issue
* issue#218: SQL errors when deleting messages
* issue#220: Error when creating an Alert Rules based on program name
* issue#222: PHP Deprecation Errors in PHP 8.2

--- 4.1 ---

* issue#185: Wrong column specification on cleanup query
* issue#186: Wrong connection in functions.php
* issue#189: Issues with undefined variable in traditional table maintenance
* issue#193: Fix command execution
* issue#196: Undefined variable $ignore
* issue#205: function syslog_strip_incoming_domains($uniqueID)
* feature: Provide better messaging if the Data Collector is in offline mode

--- 4.0 ---

* issue#65: MySQL failures due to large amount of syslog data
* issue#108: Add Body Text to Alert email
* issue#135: Syslog plugin will break remote collectors if DB is not present
* issue#146: Support Email address distribution lists
* issue#151: Syslog 3.1 has a hardcoded path for sh which causes issues running other scripts
* issue#160: PHP 8 Support
* issue#166: Allow Syslog to pass hostname for the threshold type reporting
* issue: Fix oversight in database connection handling around default values identified in PHP 8.1.2 testing
* issue: Make the syslog processing routine more readable
* issue: Removal of partition issues incorrect message
* feature#181: For Regex Message Processing Rules test the regex at save time and inform user if it's syntactically correct
* feature: Support a local Syslog config file when Syslog is designed to work independently from the main Cacti server.
* feature: Support both system and host level re-alert cycles and command execution
* feature: Support process interlocking using the Cacti process registration functions
* feature: Support the replication of the main Cacti Syslog rules to Remote Data Collectors
* feature: Support using Cacti Format CSS files to construct Alert and Report messages.
* feature: Support using the Thold notification lists if Thold is installed on the system

--- 3.2 ---

* issue#114: Message Column missing
* issue#154: When removing a rule, wrong database connection is used
* issue#155: Wrong database connection is used resulting in missing table errors
* issue#159: Sync 'syslog' schema cross Traditional/Partitioned mode to avoid audit issue
* issue#161: Message column does not follow RFC 5424

--- 3.1 ---

* issue#140: The indicator is not removed upon completion when export syslog
* issue#141: Import syslog - Alert rule has error
* issue#142: Syslog save button can not work well

--- 3.0 ---

* issue#122: Apply Cacti#3191 for XSS exposure (CVE-2020-7106)
* issue#124: Feature request: Syslog Search for message NOT containing something
* issue#128: The syslog alert email is not sent if the Reporting Method is set to threshold.
* issue#132: Cacti log shows syslog error when setting the "Re-Alert Cycle" in Alert Rules settings
* issue#133: Saving Settings on the Syslog Tab are not retained in latest Cacti
* feature#134: Syslog Search to include Program column - Reports
* feature: Migrate all Syslog Images to Fontawesome Glyphs

--- 2.9 ---

* issue#120: SQL syntax error for syslog when click browser back button
* issue: Internationalization issues on console
* issue: Syslog stats not reporting properly

--- 2.8 ---

* issue#115: Some field where not corrected following the version change
* issue#116: Background process fail to operate syslog_coming table; syslog_process.php fail if current workdir is not CACTI_TOP
* issue#117: Export of rules does not work when using db other than Cacti

--- 2.7 ---

* issue#110: Syslog Alerts cause DB errors
* issue#111: Can not load host table when use different syslog server

--- 2.6 ---

* issue#104: When filtering, syslog incorrectly thinks the Cacti hosts table does not exist
* issue#107: Removal rule not using correct DB when using $use_cacti_db = false;
* issue#109: Should merge CVE-2020-7106 solution to syslog plugin
* issue: Massive performance improvement in statistics page rendering

--- 2.5 ---

* issue#87: Program data is not sync with syslog_incoming under PHP 7.2
* issue#88: Provide text color to indicate device status in Cacti
* issue#96: Syslog filtering does not work with some international characters
* issue#99: Re-Alert Cycle (Alert Rules) is wrong in case of 1 minute poller interval
* issue#100: Fix odd/even classes generation in report
* issue#101: Alert rule SQL Expression not working as expected
* issue#102: Syslog statistics filter problem - select program
* issue#103: Allow syslog to use rsyslog new tizezone sensitive timestamps instead of legacy date/time

--- 2.4 ---

* issue: Resolving issues with nav level cache being set incorrectly

--- 2.3 ---

* issue#90: Can not show correct info when choose device filter in Syslog > Alert Log page
* issue#91: Page become blank after collecting multiple host syslog info
* issue#94: Stored XSS in syslog_removal.php
* issue#95: Syslog Hosts and Syslog Programs table looses sync with data

--- 2.2 ---

* issue#66: Filter for All Programs can not work well
* issue#67: SQL error after choose device
* issue#69: Cirtical and Alert filter can not work well
* issue#71: Export alert log has sql error
* issue#72: Graph Template not workable after import by cli/import_template.php
* issue#73: Gap to Cacti 1.x: Syslog missed to support database ssl
* issue#74: New Requirement: another new hook 'syslog_update_hostsalarm'
* issue#76: New Requirement: background install syslog plugin with pre-defined options
* issue#77: Fixed: PHP Notice undefined variable
* issue#78: Misc issue about syslog_alerts->log->host
* issue#79: PHP 7.2 supporting to remove deprecated each()
* issue#80: Syslog plugin auto disabled after import an alert rule
* issue#81: php error when enter a value in Program filter and click go
* issue#82: Syslog can not deal with with single quotation
* issue#83: Change device filter can not return correct value in syslog- alert rule page
* issue#84: All Programs not show anything using Classic theme
* issue#86: No color for emergency item
* issue#89: plugins/syslog/syslog_reports.php:89: Undefined variable '$id'
* feature: Allow for reprocess message per rule


--- 2.1 ---

* issue#17: Compatibility with remote database
* issue#18: Issues with syslog statistics display
* issue#19: Removal rules issues
* issue#20: Issues viewing removed records
* issue#23: Threshold rule alert format issues
* issue#30: Syslog page slows when too many programs are in the programs table
* issue#32: Export of Syslog records not functional
* issue#38: Enhance the documentation to discuss config.php.dist and doco site
* issue#40: Adds hostname column to emailed reports
* issue: Cleanup formatting of Threshold messaging and viewing
* issue: SQL for matching Cacti host incorrect
* issue: Syslog Reports were not functional

--- 2.0 ---

* feature: Compatibility with Cacti 1.0

--- 1.30 ---

* issue: Remove syslog 'message' from Log message to prvent deadlock on cacti log syslog processing
* feature: Allow Processing of Removal Rules on Main Syslog Table
* feature: Allow purging of old host entries
* feature: Allow Statistics to be disabled
* feature: Cleanup UI irregularities

--- 1.22 ---

* issue: Correct issue where 'warning' is used instead of 'warn' on log insert
* issue: Issue with Plugin Realm naming
* issue: Resizing a page on IE6 caused a loop on the syslog page
* issue: Strip domain does not always work as expected
* issue: Upgrade script does not properly handle all conditions

--- 1.21 ---

* issue: Fix timespan selector
* issue: Reintroduce Filter time range view
* issue: Syslog Statistics Row Counter Invalid
* feature: Provide option to tag invalid hosts

--- 1.20 ---

* issue: Message column was date column
* issue: sort fields interfering with one another between syslog and alarm tabs
* feature: Limit re-alert cycles to the max log retention
* feature: Make the default timespan 30 minutes for performance reasons
* feature: Provide host based statistics tab
* feature: Support generic help desk integration.  Requires customer script
* feature: Support re-alert cycles for all alert type

--- 1.10 ---

* issue: Can not add disabled alarm/removal/report rule
* issue: Emergency Logs were not being highlighted correctly
* issue: Legend had Critical and Alert reversed.
* issue: Minor issue with wrong db function being called.
* issue: Partitioning was writing always to the dMaxValue partition
* issue: Syslog filter can cause SQL errors
* issue: Wrong page redirect links.
* feature: Allow Plugins to extend filtering
* feature: Allow Syslog to Strip Domains Suffix's.
* feature: Make compatible with earlier versions of Cacti.

--- 1.07 ---

* issue: Don't process a removal rule if it's not enabled.
* issue: Don't process a report if it's not enabled.
* issue: Don't process an alert if it's not enabled.
* issue: Rearchitect to improve support multiple databases

--- 1.06 ---

* issue#1854: Error found in Cacti Log
* issue#1871: Priority dropdown labels in syslog.php for "All Priorities" set to incorrect priority id
* issue#1872: Priorities drop drown to show specific value
* issue: Hex Errors Upon Install
* issue: Only show one facility in the dropdown

--- 1.05 ---

* issue: Don't show actions if you don't have permissions
* issue: Fix page refresh dropdown bug
* issue: Remove poorly defined security settings
* feature: Re-add refresh settings to syslog

--- 1.04 ---

* issue#1824: Syslog icon is not shown in graph view
* issue: Exporting to CSV not working properly
* issue: Link on Alarm Log does not properly redirect to 'current' tab
* issue: Remove deprecated split() command
* issue: Unselecting all hosts results in SQL error

--- 1.03 ---

* issue: Fix creating alarms and removals from the syslog tab
* issue: Fix issue with individual syslog html messages
* issue: Fix syslog removal UI with respect to rule type's
* feature: Add alarm host and counts to sms messages

--- 1.02 ---

* feature: Add syslog database functions to mitigate issues with same system installs

--- 1.01 ---

* issue#1785: revision 1086 can not save reports when using separate syslog mysql database
* issue#1788: missing closing quote in syslog_alerts.php
* feature: Add alert commands by popular demand

--- 1.0 ---

* feature: Add Alert Severity to Alarms
* feature: Add HTML e-Mail capability with CSS
* feature: Add Removal Rules to simply move log messages to a lower priority table
* feature: Add Reporting capability
* feature: Add Threshold Alarms
* feature: Add Walter Zorn's tooltip to syslog messages (www.walterzorn.com)
* feature: Allow editing of Alerts, Removal Rules and Reports
* feature: Allow Removal Rules to be filtered from the UI
* feature: Allow specification of foreground/background colors from UI
* feature: Allow the syslog page to be sorted
* feature: Display Alert Log history from the UI
* feature: Move Altering and Removal menu's to the Console
* feature: Normalize the syslog table for performance reasons
* feature: Priorities are now >= behavior from syslog interface
* feature: Support MySQL partitioning for MySQL 5.1 and above for performance reasons
* feature: Support SMS e-mail messages
* feature: Turn images to buttons
* feature: Use more Javascript on the Syslog page

--- 0.5.2 ---

* issue: Fix a few image errors
* issue: Fixes to make syslog work properly when using the Superlinks plugin

--- 0.5.1 ---

* issue: More 0.8.7 Compatibility fixes

--- 0.5 ---

* issue#46: Event text colors (black) when setup a event color in black
* issue#47: Change the Priority and Levels to be in Ascending order
* issue: Fix Cacti 0.8.7 compatibility
* issue: Fix for improper display of html entities in the syslog message (thanks dagonet)
* issue: Fix pagination of Alerts and Removal Rules
* issue: Fixes for errors when using removal rules
* issue: Lots of code / html cleanup for faster pages loads (use a little CSS also)
* issue: Minor fix for error that would sometimes cause Syslog to not be processed
* issue: Update SQL to include indexes
* feature: Add ability to create Reports
* feature: Add option for From Email address and From Display Name
* feature: Alert email now uses the Alert Name in the subject
* feature: Allow access for the guest account
* feature: Change name to syslog, from haloe
* feature: Modified Message retrieval function to better make use of indexes, which greatly speeds it up
* feature: Use mailer options from the Settings Plugin
* feature: Use new "api_user_realm_auth" from Plugin Architecture
* feature: When adding a removal rule, only that rule will execute immediately, instead of rerunning all rules

--- 0.4 ---

* issue#34: Fix for shadow.gif file error in httpd logs.
* issue#36: Syslog plugin causes duplicates if multiple log processors are running at once
* issue#37: Option for max time to save syslog events
* issue: Removed some debugging code

--- 0.3 ---

* issue: Fixed a typo in the removal code
* issue: Fixed an issue with "message" being hard coded
* feature: Add Debugging to the Processing Code (/debug)
* feature: Move Processing code to its own file

--- 0.2 ---

* issue#10: Remove use of CURRENT_TIMESTAMP so that Mysql 3.x works again
* issue#13: Fix issues with database names with uncommon characters by enclosing in back-ticks
* issue: Fixed a minor error that caused the graphs page to not refresh
* issue: Modified SQL query in syslog processor to speed things up greatly

--- 0.1 ---

* feature: Initial release

-----------------------------------------------
Copyright (c) 2004-2026 - The Cacti Group, Inc.
