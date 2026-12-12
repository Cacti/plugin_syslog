# Cacti Syslog Plugin - AI Coding Instructions

## Priority Guidelines
When generating code for this repository:
1. **Version Compatibility**: This is a Cacti plugin (`syslog`, version 5.0.1) targeting Cacti 1.2.x (compat `1.2.23`); CI validates PHP 8.2-8.4.
2. **Context Files**: Prioritize patterns and standards defined in this file (`AGENTS.md`).
3. **Codebase Patterns**: When context files don't provide specific guidance, scan the codebase for established patterns.
4. **Architectural Consistency**: Maintain plugin-based architecture extending Cacti core.
5. **Code Quality**: Prioritize security, maintainability, and compatibility in all generated code.

## Technology Stack

### Core Technologies
- **PHP**: 8.1+ (CI matrix runs 8.2, 8.3, 8.4).
- **Platform**: Cacti Plugin Architecture (Cacti 1.2.x).
- **Database**: MySQL/MariaDB, InnoDB engine, optionally partitioned (`syslog`, `syslog_removed`).

### Key Dependencies
- Cacti core framework (`api_plugin_*`, `db_*`, `read_config_option()`, `get_filter_request_var()`, etc.).
- This plugin's own `syslog_db_*` wrapper layer (`includes/database.php`) instead of core `db_*` for syslog tables.
- Optional: `gettext` for internationalization.

## Project Context
This is the **Syslog Plugin** for Cacti, a PHP-based network monitoring and graphing tool. It collects, stores, and analyzes syslog messages from network devices.
- **Language:** PHP (compatible with Cacti's supported versions).
- **Database:** MySQL/MariaDB.
- **Framework:** Cacti Plugin Architecture.

## Project Structure
```
plugin_syslog/
├── setup.php                  # Compatibility facade, lifecycle and upgrade orchestration
├── includes/                  # Owned setup modules: schema, processing, settings, UI hooks
├── includes/database.php       # syslog_db_* wrapper layer (dual-database support)
├── includes/functions.php      # Core logic: search DSL, CSV export, partitions, alerts
├── syslog.php                   # Main UI entry point (System Logs / Alert Logs tabs)
├── syslog_alerts.php            # Alert rule administration
├── syslog_removal.php           # Removal rule administration
├── syslog_reports.php           # Report rule administration
├── syslog_saved_searches.php    # Shared/admin saved-search templates
├── syslog_process.php           # CLI poller: ingest syslog_incoming -> syslog
├── syslog_counter.php / syslog_batch_transfer.php  # CLI maintenance scripts
├── config.php.dist              # Template for dedicated syslog database config
├── js/functions.js               # Client-side search/UI logic
├── css/search.css                # Search UI styling
├── locales/                      # gettext .po/.mo translation catalogs
├── template/                     # Cacti graph template XML
└── tests/                        # Pest test suite (tests/Security, tests/Unit) run against Cacti's vendor tree
```

## Architecture & Data Flow
- **Dual Database Support:** The plugin can store data in the main Cacti database OR a dedicated syslog database.
  - **Critical:** ALWAYS use the `syslog_db_*` wrapper functions (defined in `includes/database.php`) for all database operations. NEVER use standard Cacti `db_*` functions directly for syslog tables, as they will fail if a dedicated database is configured.
- **Integration:** `setup.php` is the compatibility bootstrap; Cacti hooks are
  registered there but point at the module that owns each callback.
- **Poller Integration:** Background processes (`syslog_process.php`, `syslog_removal.php`) are triggered by Cacti's poller or run independently.
- **Syslog Reception:** Syslog messages are directly inserted into `syslog_incoming` table syslog_process.php then processes them.

## Critical Developer Workflows

### Database Interactions
- **Read:** `syslog_db_fetch_assoc($sql)`, `syslog_db_fetch_cell($sql)`
- **Write:** `syslog_db_execute($sql)`, `syslog_db_execute_prepared($sql, $params)`
- **Connection:** Managed via `$syslog_cnn` global.
- **Schema:** Table creation is defined in `includes/schema.php` (`syslog_setup_table_new`); upgrade orchestration is in `setup.php`.
- **New Tables:** Whenever adding a Syslog table, you MUST update `cli/syslog_schema.php` in the same change. Include the table in its required-table list with the correct main/remote collector scope so `--audit` detects its absence, and ensure `--repair` and `--upgrade` can create it. Update the CLI schema regression checks accordingly.

### Cacti Integration Patterns
- **Hooks:** Register hooks in `plugin_syslog_install()` in `setup.php`, but
  point each registration to the owning module (for example,
  `includes/navigation.php` for `syslog_show_tab`).
- **Permissions:** Register realms in `setup.php`.
  - Example: `api_plugin_register_realm('syslog', 'syslog.php', 'Syslog User', 1);`
- **UI:** Follow Cacti's UI patterns (top tabs, breadcrumbs, filter bars).

### Configuration
- **Config File:** `config.php` (derived from `config.php.dist`).
- **Globals:** The plugin relies heavily on global variables:
  - `$config`: Cacti configuration.
  - `$syslogdb_default`: Name of the syslog database.
  - `$syslog_cnn`: Database connection resource.

## Naming Conventions

### Function Names
- **Plugin lifecycle/hook-registration functions** MUST be prefixed `plugin_syslog_`: `plugin_syslog_install()`, `plugin_syslog_uninstall()`, `plugin_syslog_upgrade()`, `plugin_syslog_version()`.
- **Public rule-save APIs** use the `api_syslog_` prefix: `api_syslog_alert_save()`, `api_syslog_removal_save()`, `api_syslog_report_save()`.
- **All other functions** MUST be prefixed `syslog_`: `syslog_connect()`, `syslog_db_execute_prepared()`, `syslog_search_fields()`.
- Match the existing prefix used by the function you are editing; do not introduce a fourth naming scheme.

### Database Tables
Tables use a bare `syslog`/`syslog_removed` name or a `syslog_` prefix (NOT `plugin_syslog_`):
```
syslog, syslog_removed, syslog_incoming, syslog_hosts, syslog_programs,
syslog_facilities, syslog_priorities, syslog_alert, syslog_remove,
syslog_reports, syslog_saved_searches, syslog_host_facilities, syslog_logs
```

### Variables and Constants
- Use snake_case for variables: `$syslogdb_default`, `$syslog_cnn`, `$current_tab`.
- Constants are SCREAMING_SNAKE_CASE: `SYSLOG_IMPORT_MAX_BYTES`.

## Code Style

### Indentation and Formatting
- **Tabs**: Use tabs (not spaces) for indentation throughout all PHP files.
- **Braces**: Opening brace on the same line for functions and control structures.
- **Spacing**: Space after control structure keywords (`if`, `foreach`, `while`).

### File Headers
ALL PHP files MUST include the standard GPL v2 license header used throughout this repository:
```php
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
```

### JavaScript

- **Scope:** These rules apply to new JavaScript and to the code you are editing. Existing files such as `js/cards.js`, `js/dashboard.js`, `js/syslog_dashboard.js`, and `js/functions.js` still use native DOM APIs heavily. Do not rewrite existing code only to comply. Vendored and third-party libraries are exempt and must not be modified. This includes anything bundled with Cacti core, such as apexcharts and infobubble.
- In new or edited code, use jQuery for DOM selection and manipulation, and always reference it through the `$` alias, for example `$('#id')`, `$('.class').addClass('active')`, and `$(document).on('click', '.selector', handler)`.
- In new or edited code, do not use native DOM APIs to select or manipulate elements (`document.getElementById()`, `document.querySelector()`/`querySelectorAll()`, `getElementsByClassName()`, `innerHTML`, `classList`, `element.style`, `addEventListener()`, and similar), and do not write the long-form `jQuery(...)` in place of `$`.
- **Untrusted data:** Insert untrusted or user-supplied plain text with `.text()`, and set form control values with `.val()`. Pass untrusted values to `.attr()` only for fixed, inert attributes such as `title`, `alt`, or `aria-label`, with one exception: an untrusted URL may be assigned to `href` on an `<a>` element or `src` on an `<img>` element, but only after it is validated against an allowed scheme (for example `https:` or `http:`, never `javascript:` or `data:`) and, where appropriate, an allowed origin. Never put untrusted values in event-handler attributes (`onclick`, `onerror`, and the other `on*` attributes), `style`, or `srcdoc`, because the browser interprets those values as code. Keep the URLs of scripts, stylesheets, iframes, objects, and form `action` targets under application control. Never build them from untrusted input, because an allowed `https:` scheme does not make the fetched content safe. Use `.html()` only with markup that was already escaped server-side by Cacti's helpers (for example `html_escape()`). `$(el).html(userData)` is the same XSS sink as `innerHTML`.
- **jQuery version:** Use the jQuery bundled with Cacti core. Do not add, vendor, or load from a CDN another copy of jQuery or jQuery UI. Cacti `develop` ships jQuery 4.x and Cacti 1.2.x ships jQuery 3.x, so write code that runs on both. Avoid the APIs removed in jQuery 4, such as `$.trim()`, `$.isArray()`, `$.isFunction()`, `$.isNumeric()`, `$.type()`, `$.parseJSON()`, and `$.now()`. Use native equivalents instead, such as `String.prototype.trim()`, `Array.isArray()`, `typeof`, `JSON.parse()`, and `Date.now()`.

## Security Standards

### SQL Query Security
**ALWAYS use `syslog_db_*_prepared()` or `db_qstr()`** for values headed into SQL - never concatenate raw request input:
```php
// CORRECT
syslog_db_fetch_row_prepared('SELECT * FROM `syslog_hosts` WHERE host_id = ?', [$host_id]);
$sql .= ' AND host = ' . db_qstr($host);

// WRONG - never do this
syslog_db_fetch_row("SELECT * FROM syslog_hosts WHERE host_id = $host_id");
```
Table/column names can't be bound as parameters; when they must be interpolated (DDL, dynamic identifiers), validate them against a fixed allowlist or a strict regex first (see `syslog_partition_table_allowed()` in `functions.php`).

### Input Validation
- Use Cacti's request-var helpers with explicit filters: `get_filter_request_var('id', FILTER_VALIDATE_INT)`, `get_nfilter_request_var()` for values that must reach the DB layer unfiltered but quoted.
- Check realm permissions before privileged actions: `api_plugin_user_realm_auth('syslog_alerts.php')`.
- Require `POST` + `csrf_check()` for any state-changing action (see `syslog_utilities_action('purge_syslog_hosts')` in `setup.php`).

`get_filter_request_var()` (and its `gfrv()` shorthand, where available) uses
`FILTER_VALIDATE_INT` by default when called with only the `$name` argument.
Valid nonzero integer input is returned as an integer (the implementation preserves
`'0'` as a string), while invalid non-empty input is rejected. A cast to `(int)` is
redundant when the result is only used for string output (e.g. `print`/`echo`, string
concatenation, embedding in HTML/JS); cast only when the value is genuinely used in an
integer/numeric context (e.g. arithmetic, strict `===` comparisons).

### Output Escaping
- Escape HTML with `html_escape()`; escape values embedded in `<script>` blocks with `syslog_json_safe()` (adds `JSON_HEX_TAG|AMP|APOS|QUOT`), never plain `json_encode()`.
- Defuse CSV formula injection on every exported cell with `syslog_csv_safe()` before `fputcsv()`.

## Coding Conventions
- **Localization:** Wrap all user-facing strings in `__('string', 'syslog')`. The second argument `'syslog'` is the text domain.
- **Error Handling:** Use `raise_message($id)` or `raise_message('id', 'message', MESSAGE_LEVEL_*)` for UI feedback.
- **Remote Pollers:** Logic for syncing rules to remote pollers is handled in `functions.php` (e.g., `syslog_sync_save`). Check `read_config_option('syslog_remote_enabled')`.

## Clean as You Code
- **Refactoring:** When touching legacy code, modernize it where safe (e.g., replace `array()` with `[]`, improve variable naming).
- **Type Safety:** Add type hints to function arguments and return types where possible, ensuring backward compatibility with supported PHP versions.
- **Cleanup:** Remove unused variables and commented-out code blocks found in the modified sections.

## `setup.php` Module Boundaries

- Keep `setup.php` as the compatibility facade: lifecycle entry points,
  `plugin_syslog_version()`, `syslog_check_upgrade()` and its realm/permission
  orchestration, `syslog_connect()`, and config-file discovery only.
- Load modules lazily with `require_once` at the lifecycle or callback boundary
  that needs them. Do not eagerly load every `includes/*.php` module from
  `setup.php`; Cacti hook registration already identifies and loads the owning
  callback module.
- Put schema creation and migrations in `includes/schema.php`; retain
  `includes/database.php` as the `syslog_db_*` wrapper layer.
- Put poller and replication callbacks in `includes/processing.php`; settings
  hooks in `includes/settings.php`; tabs/navigation/graph buttons in
  `includes/navigation.php`; install adviser UI in `includes/installer.php`;
  and utilities callbacks in `includes/utilities.php`.
- Preserve public function names, signatures, SQL, and include order during a
  move. Never combine a function move with a hook-path change or logic change.
- Source-inspection tests must use the central function-owner map in
  `tests/bootstrap-unit.php`; update that map in the same commit as a move.

## DBA & Query Optimization
- **Query Analysis:** Always review SQL queries for performance. Suggest indexes if filtering by non-indexed columns.
- **Prepared Statements:** Prefer `syslog_db_execute_prepared` over string concatenation for security and performance.
- **Optimization:** Identify and suggest improvements for N+1 query problems or inefficient joins, especially in poller-related scripts (`syslog_process.php`).

## Common Pitfalls to Avoid

### ❌ NEVER Do This
```php
// Don't concatenate SQL queries
$sql = "SELECT * FROM syslog_hosts WHERE host_id = $id";  // WRONG

// Don't use core db_* functions on syslog tables
db_fetch_assoc("SELECT * FROM syslog");  // WRONG - breaks with a dedicated syslog DB

// Don't use hardcoded strings for UI
print 'Permission issue';  // WRONG

// Don't use spaces for indentation
    if ($condition) {  // WRONG (spaces used)

// Don't wire up state-changing actions to plain GET links
// <a href='utilities.php?action=purge_syslog_hosts'>  WRONG - CSRF-able
```

### ✅ ALWAYS Do This
```php
// Use prepared statements via the syslog_db_* wrapper
syslog_db_fetch_row_prepared('SELECT * FROM `syslog_hosts` WHERE host_id = ?', [$id]);  // CORRECT

// Translate all user-facing strings
print __('Permission issue', 'syslog');  // CORRECT

// Use tabs for indentation
	if ($condition) {  // CORRECT (tabs used)

// Gate state-changing actions behind POST + csrf_check()
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_check(false)) { /* ... */ }  // CORRECT
```

## Version Control

### Changelog Maintenance
Document all changes in `CHANGELOG.md` under `--- develop ---`, prefixed by type:
```markdown
--- develop ---

* feature: Add saved searches: store named filter definitions...
* security: Require POST and CSRF validation for unused-host purge operations
* issue#262: Harden CSV exports and XML import payload handling
```

### Commit Messages
- Use descriptive commit messages; reference issue/PR numbers when applicable (`fix: ... (#339)`).
- Group related changes logically; prefer one concern per commit.
- Run `php -l` on changed files, and add/update the relevant Pest test under `tests/Security` or `tests/Unit` before committing.

## Key Files
- `setup.php`: Plugin installation, hook registration, and schema updates.
- `includes/database.php`: Database abstraction layer wrappers (`syslog_db_*`).
- `config.php.dist`: Template for database configuration.
- `includes/functions.php`: Core logic and utility functions.
- `syslog.php`: Main UI entry point.

## CI & Dependency Baselines

- Do not commit a `composer.json` or `composer.lock` in this plugin's own repo root — the shared CI workflow installs Pest/dev dependencies into Cacti's own Composer-managed vendor tree (checked out alongside the plugin). Use Cacti's `composer.json`, not a plugin-local one.
- Do not add a plugin-local `.phpstan.neon`/`phpstan.neon` or `.php-cs-fixer.php`/`.php-cs-fixer.dist.php` — lint/static-analysis steps run against Cacti's own config from the Cacti core checkout, targeting this plugin's directory. Use the Cacti version, not a plugin-local config.
- Prefer Cacti's `cacti_count()`/`cacti_sizeof()` wrappers over the raw `count()`/`sizeof()` builtins in new or edited code.

## Internationalization (i18n)

- Translatable strings are managed with GNU gettext via `locales/build_gettext.sh`. `locales/po/cacti.pot` is the source template; Weblate owns syncing the per-language `.po`/`.mo` files from it.
- **Never commit the per-language `.po` or compiled `.mo` files** (`locales/po/*.po`, `locales/LC_MESSAGES/*.mo`) in a plugin PR. Weblate is the sole owner of those catalogs, and regenerating them here produces spurious diffs and merge conflicts. `locales/po/cacti.pot` is the ONLY translation artifact a PR may add or modify.
- When a pull request adds or changes a string wrapped in `__()`/`__n()`/`__esc()`/`__x()`/`__xn()`/`__gettext()`, run `locales/build_gettext.sh` before pushing and stage `locales/po/cacti.pot` only. `build_gettext.sh` also rewrites the `.po`/`.mo` files as a side effect — revert those before committing (`git checkout -- locales/po/*.po locales/LC_MESSAGES`), or run only the `xgettext` step that targets `cacti.pot`.

## References
- [Cacti main repo](https://github.com/Cacti/cacti/tree/1.2.x)
- [Cacti documentation](https://www.github.com/Cacti/documentation)
- `README.md` for feature descriptions
- `CHANGELOG.md` for version history

## Security & Quality Conventions

These conventions apply across the Cacti plugin fleet and should be followed whenever touching
existing code or adding new code, not just in dedicated cleanup passes:

- **No hardcoded third-party hosts.** Never hardcode a third-party IP address, hostname, or URL
  in plugin code (even for tooling/download helpers). Expose it as a plugin setting instead, with
  secure-by-default values (e.g. an SSL-verification setting that defaults to verify-on).
- **Prepared statements over `db_qstr()`.** Build dynamic `WHERE` clauses using the
  `$sql_where`/`$sql_params` prepared-statement pattern, not string concatenation via `db_qstr()`.
- **Use `html_escape_request_var()`.** Prefer it over the `html_escape(get_request_var(...))` call
  chain.
- **Harden `unserialize()`.** Always pass `['allow_classes' => false]` as the second argument.
- **i18n text domain.** Every `__()`/`__esc()` call must include this plugin's text domain as the
  final argument, except when deliberately comparing against a literal, untranslated Cacti-core
  label.
- **Plugin table-creation API.** Use `api_plugin_db_table_create()`/`api_plugin_db_add_column()`
  (from Cacti core's `lib/plugins.php`) instead of raw `CREATE TABLE`/`ALTER TABLE ... ADD COLUMN`.
  Both are idempotent (safe no-ops when already applied), so the same call can run unconditionally
  from both the install AND upgrade paths.
- **PHPDoc shape.** Every function gets a PHPDoc block: a one-line description, a blank comment
  line, `@param` lines, a blank comment line, then `@return`. Infer parameter/return types from
  actual usage; don't change the function's real type-hints in the same pass (let static analysis
  flag mismatches separately). Skip vendored third-party library files.

## graphify

This project has a knowledge graph at graphify-out/ with god nodes, community structure, and cross-file relationships.

When the user types `/graphify`, use the installed graphify skill or instructions before doing anything else.

Rules:
- For codebase questions, first run `graphify query "<question>"` when graphify-out/graph.json exists. Use `graphify path "<A>" "<B>"` for relationships and `graphify explain "<concept>"` for focused concepts. These return a scoped subgraph, usually much smaller than GRAPH_REPORT.md or raw grep output.
- Dirty graphify-out/ files are expected after hooks or incremental updates; dirty graph files are not a reason to skip graphify. Only skip graphify if the task is about stale or incorrect graph output, or the user explicitly says not to use it.
- If graphify-out/wiki/index.md exists, use it for broad navigation instead of raw source browsing.
- Read graphify-out/GRAPH_REPORT.md only for broad architecture review or when query/path/explain do not surface enough context.
- After modifying code, run `graphify update .` to keep the graph current (AST-only, no API cost).
