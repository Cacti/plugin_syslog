<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Syslog recommendations: a vendor-neutral knowledge base that maps a message
 * identifier (a Cisco %FACILITY-SEV-MNEMONIC, a Juniper RPD_OSPF_NBRDOWN, ...)
 * to an explanation and a recommended action. The syslog viewer looks a row up
 * when it is hovered; the console page imports, exports and edits the records.
 *
 * Interchange format (JSON). The field names follow the vocabulary of existing
 * rule and event catalogues so data converts easily: Sigma (title/description/
 * level/references), the Elastic Common Schema (event.code/event.severity) and
 * the Cisco/Juniper message references (explanation/recommended action).
 *
 *   {
 *     "format": "syslog-recommendations",
 *     "version": 1,
 *     "recommendations": [
 *       {
 *         "vendor": "Cisco", "identifier": "%LINK-3-UPDOWN", "component": "LINK",
 *         "severity": "error", "message": "Interface [chars], changed state to [chars]",
 *         "explanation": "...", "recommended_action": "...", "reference": "https://..."
 *       },
 *       {
 *         "vendor": "Linux", "identifier": "wazuh-5710", "regex": "Failed password for invalid user",
 *         "program": "sshd", "explanation": "..."
 *       }
 *     ]
 *   }
 *
 * A record with a "regex" is a pattern record: it is matched by that PCRE
 * pattern (and, when "program" is set, the message's program) instead of by
 * its identifier, which then only names it. "regex" and "program" are
 * optional and omitted from records that do not use them.
 */

const SYSLOG_RECOMMENDATIONS_FORMAT    = 'syslog-recommendations';
const SYSLOG_RECOMMENDATIONS_VERSION   = 1;
const SYSLOG_RECOMMENDATIONS_SEED_FILE = 'docs/cisco.json.gz';
const SYSLOG_RECOMMENDATIONS_MAX_BYTES = 64 * 1024 * 1024;
const SYSLOG_RECOMMENDATIONS_MAX_TEXT  = 20000;
const SYSLOG_RECOMMENDATIONS_SEED_FLAG = 'syslog_recommendations_seeded';

// Lookup scope meaning "records of every vendor"; a NUL byte cannot occur in a vendor name.
const SYSLOG_RECOMMENDATIONS_ANY_VENDOR = "\0*";

// The shape of a "word" in a syslog message that the recommendation lookup compares with
// identifiers: an optional literal leading %, then letters, digits and _ . - /
// starting and ending with a letter, digit or underscore. The percent sign is
// retained when matching. Numeric event IDs and short codes qualify. Identifiers
// outside this shape can be stored and exported (the bundled data has some, such
// as %ASA|PIX-3-331001 or %FCDD-SLOT#-3-LOG_FCDD_ERR), but can never match a
// message until they are edited.
const SYSLOG_RECOMMENDATIONS_IDENTIFIER = '%?[A-Za-z0-9_](?:[A-Za-z0-9_.\/-]*[A-Za-z0-9_])?';

// The same shape as a POSIX expression for SQL REGEXP, which MySQL 5.7, MySQL 8
// and MariaDB all accept (no non-capturing groups or escapes).
const SYSLOG_RECOMMENDATIONS_IDENTIFIER_SQL = '^%?[A-Za-z0-9_]([A-Za-z0-9_./-]*[A-Za-z0-9_])?$';

// Pattern records. A pattern is stored without delimiters and wrapped in a
// control character that validation forbids inside it, so no escaping is needed.
const SYSLOG_RECOMMENDATIONS_REGEX_DELIMITER = "\x01";
const SYSLOG_RECOMMENDATIONS_MAX_REGEX       = 1024;

// Kept well below PHP's compiled-pattern cache (4,096 entries) so a page
// does not recompile every pattern for every row.
const SYSLOG_RECOMMENDATIONS_MAX_PATTERNS    = 2000;

// Backtracking budget per pattern and message: a catastrophic pattern fails
// quickly as "no match" instead of stalling the page.
const SYSLOG_RECOMMENDATIONS_BACKTRACK_LIMIT = 100000;

// Pattern evaluations allowed when flagging one page of messages, so a very
// large page (Show All) cannot run millions of evaluations in one request.
const SYSLOG_RECOMMENDATIONS_MAX_PATTERN_CHECKS = 200000;

/**
 * Syslog severity names indexed by their RFC 5424 number.
 *
 * @return array<int, string> The severity names.
 */
function syslog_recommendation_severity_names(): array {
	return [
		0 => __('Emergency', 'syslog'),
		1 => __('Alert', 'syslog'),
		2 => __('Critical', 'syslog'),
		3 => __('Error', 'syslog'),
		4 => __('Warning', 'syslog'),
		5 => __('Notice', 'syslog'),
		6 => __('Informational', 'syslog'),
		7 => __('Debug', 'syslog')
	];
}

/**
 * Convert a severity from an import (number, syslog keyword or Sigma level) to 0-7.
 *
 * @param mixed $value The raw severity.
 *
 * @return int|null The syslog severity, or null when it is empty or unknown.
 */
function syslog_recommendation_severity($value): ?int {
	if (is_int($value) || (is_string($value) && preg_match('/^[0-7]$/', trim($value)))) {
		$value = (int) $value;

		return $value >= 0 && $value <= 7 ? $value : null;
	}

	if (!is_string($value)) {
		return null;
	}

	$map = [
		'emergency' => 0, 'emerg' => 0, 'panic' => 0,
		'alert'     => 1,
		'critical'  => 2, 'crit' => 2,
		'error'     => 3, 'err' => 3, 'high' => 3,
		'warning'   => 4, 'warn' => 4, 'medium' => 4,
		'notice'    => 5, 'low' => 5,
		'informational' => 6, 'information' => 6, 'info' => 6,
		'debug'     => 7
	];

	return $map[strtolower(trim($value))] ?? null;
}

/**
 * Remove control characters and cap the length of an imported text value.
 *
 * @param mixed $value The raw value.
 * @param int   $max   The maximum number of characters to keep.
 *
 * @return string The cleaned text.
 */
function syslog_recommendation_text($value, int $max = SYSLOG_RECOMMENDATIONS_MAX_TEXT): string {
	if (is_array($value)) {
		$value = implode("\n", array_filter($value, 'is_scalar'));
	}

	if (!is_scalar($value)) {
		return '';
	}

	$value = (string) $value;
	$value = preg_replace('/[^\P{C}\n\t]/u', '', str_replace("\r\n", "\n", $value)) ?? '';
	$value = trim($value);

	return function_exists('mb_substr') ? mb_substr($value, 0, $max, 'UTF-8') : substr($value, 0, $max);
}

/**
 * Normalize one imported or edited recommendation to the table columns.
 *
 * Besides the native field names, the common names used by other catalogues
 * are accepted (name/code/event_code, description/cause, action/resolution,
 * level, references). The optional "regex" and "program" keys are only added
 * to the result when they are set.
 *
 * @param array<string, mixed> $input  The raw record.
 * @param string|null          $reason Set to why the record was rejected.
 *
 * @return array<string, mixed>|null The normalized record, or null when it is unusable.
 */
function syslog_recommendation_normalize(array $input, ?string &$reason = null): ?array {
	$reason = null;
	$pick   = static function (array $keys) use ($input) {
		foreach ($keys as $key) {
			if (isset($input[$key]) && $input[$key] !== '' && $input[$key] !== []) {
				return $input[$key];
			}
		}

		return '';
	};

	$identifier = rtrim(syslog_recommendation_text($pick(['identifier', 'name', 'code', 'event_code', 'mnemonic']), 191), ": \t");

	if ($identifier === '') {
		$reason = __('the identifier is empty', 'syslog');
	} elseif (strlen($identifier) > 190) {
		$reason = __('the identifier is longer than 190 characters', 'syslog');
	} elseif (preg_match('/\s/u', $identifier)) {
		$reason = __('the identifier contains spaces or line breaks', 'syslog');
	}

	if ($reason !== null) {
		return null;
	}

	$record = [
		'vendor'             => syslog_recommendation_text($pick(['vendor', 'supplier', 'manufacturer']), 64),
		'identifier'         => $identifier,
		'component'          => syslog_recommendation_text($pick(['component', 'facility']), 64),
		'severity'           => syslog_recommendation_severity($pick(['severity', 'level', 'priority'])),
		'message'            => syslog_recommendation_text($pick(['message', 'template', 'pattern'])),
		'explanation'        => syslog_recommendation_text($pick(['explanation', 'description', 'cause'])),
		'recommended_action' => syslog_recommendation_text($pick(['recommended_action', 'action', 'resolution', 'remediation'])),
		'reference'          => syslog_recommendation_text($pick(['reference', 'references', 'url', 'link']))
	];

	// A record with nothing to show a user is not a recommendation.
	if ($record['explanation'] === '' && $record['recommended_action'] === '') {
		$reason = __('it has neither an explanation nor a recommended action', 'syslog');

		return null;
	}

	$regex   = is_scalar($input['regex'] ?? null) ? trim((string) $input['regex']) : '';
	$program = syslog_recommendation_text($input['program'] ?? '', 65);

	if ($regex !== '') {
		$reason = syslog_recommendation_regex_error($regex);

		if ($reason !== null) {
			return null;
		}
		$record['regex'] = $regex;
	}

	if ($program !== '') {
		if ($regex === '') {
			$reason = __('a program is only used together with a pattern', 'syslog');
		} elseif (strlen($program) > 64 || preg_match('/\s/u', $program)) {
			$reason = __('the program is longer than 64 characters or contains spaces', 'syslog');
		} elseif (!preg_match('/^\*?[^*]+\*?$/D', $program)) {
			$reason = __('the program may only have a * wildcard at its start or end', 'syslog');
		}

		if ($reason !== null) {
			return null;
		}
		$record['program'] = $program;
	}

	return $record;
}

/**
 * Whether a message's syslog program satisfies a record's program.
 *
 * The record's program is compared ignoring case. A leading * accepts any
 * start and a trailing * any end, so postfix* matches postfix/smtpd and
 * *systemd* matches systemd-logind.
 *
 * @param string $wanted  The record's program, lower case.
 * @param string $program The message's program, lower case.
 *
 * @return bool True when the program matches.
 */
function syslog_recommendation_program_matches(string $wanted, string $program): bool {
	$prefix = $wanted !== '' && $wanted[0] === '*';
	$suffix = strlen($wanted) > 1 && substr($wanted, -1) === '*';
	$core   = substr($wanted, $prefix ? 1 : 0, strlen($wanted) - ($prefix ? 1 : 0) - ($suffix ? 1 : 0));

	if ($prefix && $suffix) {
		return str_contains($program, $core);
	}

	if ($prefix) {
		return str_ends_with($program, $core);
	}

	if ($suffix) {
		return str_starts_with($program, $core);
	}

	return $program === $core;
}

/**
 * Check that a pattern can be stored and matched safely.
 *
 * @param string $regex The PCRE pattern, without delimiters.
 *
 * @return string|null Why the pattern is unusable, or null when it is valid.
 */
function syslog_recommendation_regex_error(string $regex): ?string {
	if (strlen($regex) > SYSLOG_RECOMMENDATIONS_MAX_REGEX) {
		return __('the pattern is longer than %d characters', SYSLOG_RECOMMENDATIONS_MAX_REGEX, 'syslog');
	}

	if (preg_match('/[\x00-\x1f\x7f]/', $regex)) {
		return __('the pattern contains control characters or line breaks (write them as escapes such as \t)', 'syslog');
	}

	// Compile errors are expected here; keep them out of the PHP and Cacti logs.
	set_error_handler(static fn (): bool => true);

	try {
		$result = preg_match(syslog_recommendation_regex($regex), '');
	} finally {
		restore_error_handler();
	}

	if ($result === false) {
		return __('the pattern is not a valid regular expression', 'syslog');
	}

	if ($result === 1) {
		return __('the pattern matches an empty message, so it would match every message', 'syslog');
	}

	return null;
}

/**
 * Wrap a stored pattern in its delimiters.
 *
 * @param string $regex The PCRE pattern, without delimiters.
 *
 * @return string The pattern ready for preg_match().
 */
function syslog_recommendation_regex(string $regex): string {
	return SYSLOG_RECOMMENDATIONS_REGEX_DELIMITER . $regex . SYSLOG_RECOMMENDATIONS_REGEX_DELIMITER;
}

/**
 * Whether a stored record can ever match a message: a pattern record always
 * can (its pattern was validated), an identifier record only when the
 * identifier has the shape of a message word.
 *
 * @param array<string, mixed> $record The normalized record or table row.
 *
 * @return bool True when the lookup can find it.
 */
function syslog_recommendation_can_match(array $record): bool {
	return (string) ($record['regex'] ?? '') !== '' || syslog_recommendation_matchable((string) ($record['identifier'] ?? ''));
}

/**
 * Whether an identifier can ever match a word of a syslog message.
 *
 * @param string $identifier The stored identifier.
 *
 * @return bool True when the recommendation lookup can find it.
 */
function syslog_recommendation_matchable(string $identifier): bool {
	return strlen($identifier) <= 190 && preg_match('/^' . SYSLOG_RECOMMENDATIONS_IDENTIFIER . '$/D', $identifier) === 1;
}

/**
 * Write one Cacti log line for every record an import rejected.
 *
 * @param list<array{index: int, identifier: string, reason: string}> $rejected The rejected records.
 *
 * @return void
 */
function syslog_recommendations_log_rejected(array $rejected): void {
	foreach ($rejected as $r) {
		cacti_log(sprintf("WARNING: Recommendation import rejected record %d (identifier '%s'): %s",
			$r['index'], $r['identifier'], $r['reason']), false, 'SYSLOG');
	}
}

/**
 * Parse an uploaded or pasted recommendations document.
 *
 * Accepts the envelope shown at the top of this file or a bare JSON list of
 * records.
 *
 * @param string $payload The raw JSON text.
 *
 * @return array{records: list<array<string, mixed>>, invalid: int, rejected: list<array{index: int, identifier: string, reason: string}>}|false
 *         The usable records, the number of rejected ones with the position, identifier and reason of each,
 *         or false when the document is not a recommendations file.
 */
function syslog_recommendations_parse(string $payload) {
	$payload = trim(preg_replace('/^\xEF\xBB\xBF/', '', $payload) ?? '');

	if ($payload === '' || ($payload[0] !== '{' && $payload[0] !== '[')) {
		return false;
	}

	try {
		$decoded = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
	} catch (JsonException $e) {
		return false;
	}

	if (isset($decoded['recommendations'])) {
		if (isset($decoded['format']) && $decoded['format'] !== SYSLOG_RECOMMENDATIONS_FORMAT) {
			return false;
		}

		if (isset($decoded['version']) && $decoded['version'] !== SYSLOG_RECOMMENDATIONS_VERSION) {
			return false;
		}
		$items = $decoded['recommendations'];
	} elseif ($decoded === array_values($decoded)) {
		$items = $decoded;
	} else {
		return false;
	}

	if (!is_array($items)) {
		return false;
	}

	$records  = [];
	$rejected = [];

	foreach (array_values($items) as $position => $item) {
		$reason = null;
		$record = is_array($item) ? syslog_recommendation_normalize($item, $reason) : null;

		if ($record === null) {
			$id = is_array($item) ? ($item['identifier'] ?? $item['name'] ?? $item['code'] ?? $item['event_code'] ?? '') : '';

			$rejected[] = [
				'index'      => $position + 1,
				'identifier' => is_scalar($id) ? substr((string) $id, 0, 200) : '',
				'reason'     => $reason ?? __('it is not a JSON object', 'syslog')
			];
		} else {
			$records[] = $record;
		}
	}

	return ['records' => $records, 'invalid' => count($rejected), 'rejected' => $rejected];
}

/**
 * Store records, either keeping or replacing those that already exist.
 *
 * A record is the same as an existing one when vendor and identifier match.
 *
 * @param list<array<string, mixed>> $records   Normalized records.
 * @param bool                       $overwrite Replace existing records instead of skipping them.
 *
 * @return array{imported: int, updated: int, skipped: int, failed: int} The outcome counts.
 */
function syslog_recommendations_store(array $records, bool $overwrite): array {
	$result = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];

	$columns = 'vendor, identifier, component, severity, message, explanation, recommended_action, reference, regex, program';
	$sql     = "INSERT INTO syslog_recommendations ($columns) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

	if ($overwrite) {
		$sql .= ' ON DUPLICATE KEY UPDATE component = VALUES(component), severity = VALUES(severity),
			message = VALUES(message), explanation = VALUES(explanation),
			recommended_action = VALUES(recommended_action), reference = VALUES(reference),
			regex = VALUES(regex), program = VALUES(program)';
	} else {
		$sql = str_replace('INSERT INTO', 'INSERT IGNORE INTO', $sql);
	}

	foreach ($records as $r) {
		$params = [$r['vendor'], $r['identifier'], $r['component'], $r['severity'], $r['message'],
			$r['explanation'], $r['recommended_action'], $r['reference'], $r['regex'] ?? '', $r['program'] ?? ''];

		if (!syslog_db_execute_prepared($sql, $params)) {
			$result['failed']++;
			cacti_log(sprintf("WARNING: Recommendation import could not store '%s' (vendor '%s'); see the database error above",
				$r['identifier'], $r['vendor']), false, 'SYSLOG');

			continue;
		}

		// MySQL reports 1 for an insert, 2 for a changed duplicate and 0 for no change.
		$affected = (int) syslog_db_affected_rows();

		if ($affected === 1) {
			$result['imported']++;
		} elseif ($affected === 2) {
			$result['updated']++;
		} else {
			$result['skipped']++;
		}
	}

	return $result;
}

/**
 * Convert a table row to its export form.
 *
 * @param array<string, mixed> $row The table row.
 *
 * @return array<string, mixed> The exported record.
 */
function syslog_recommendation_export_record(array $row): array {
	$record = [
		'vendor'             => (string) $row['vendor'],
		'identifier'         => (string) $row['identifier'],
		'component'          => (string) $row['component'],
		'severity'           => $row['severity'] === null ? null : (int) $row['severity'],
		'message'            => (string) $row['message'],
		'explanation'        => (string) $row['explanation'],
		'recommended_action' => (string) $row['recommended_action'],
		'reference'          => (string) $row['reference']
	];

	foreach (['regex', 'program'] as $field) {
		if ((string) ($row[$field] ?? '') !== '') {
			$record[$field] = (string) $row[$field];
		}
	}

	return $record;
}

/**
 * Stream recommendations as a JSON document, never holding the full set in memory.
 *
 * @param string            $where  An SQL WHERE clause (with leading WHERE) over syslog_recommendations, or ''.
 * @param array<int, mixed> $params The bind values for $where.
 * @param bool             $compressed Whether to emit gzip-compressed JSON.
 *
 * @return void
 */
function syslog_recommendations_export(string $where = '', array $params = [], bool $compressed = false): void {
	$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE |
		JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT;

	$context = $compressed ? deflate_init(ZLIB_ENCODING_GZIP) : null;

	if ($context === false) {
		throw new RuntimeException('Unable to initialize recommendation export compression');
	}

	$write = static function (string $text, bool $finish = false) use ($context): void {
		$output = $context === null ? $text : deflate_add($context, $text, $finish ? ZLIB_FINISH : ZLIB_NO_FLUSH);

		if ($output === false) {
			throw new RuntimeException('Unable to compress recommendation export');
		}

		print $output;
	};

	$write('{' . "\n");
	$write('    "format": ' . json_encode(SYSLOG_RECOMMENDATIONS_FORMAT) . ",\n");
	$write('    "version": ' . SYSLOG_RECOMMENDATIONS_VERSION . ",\n");
	$write('    "recommendations": [');

	$last  = 0;
	$first = true;
	$glue  = $where === '' ? 'WHERE' : $where . ' AND';

	do {
		$rows = syslog_db_fetch_assoc_prepared(
			"SELECT * FROM syslog_recommendations $glue id > ? ORDER BY id LIMIT 500",
			array_merge($params, [$last])
		);
		$rows = is_array($rows) ? $rows : [];

		foreach ($rows as $row) {
			$last  = (int) $row['id'];
			$json  = (string) json_encode(syslog_recommendation_export_record($row), $flags);
			$json  = preg_replace('/^/m', '        ', $json) ?? $json;
			$write(($first ? "\n" : ",\n") . $json);
			$first = false;
		}
	} while (count($rows) === 500);

	$write(($first ? '' : "\n    ") . "]\n}\n", true);
}

/**
 * Read plain or gzip-compressed JSON, limiting both stored and expanded sizes.
 *
 * @param string $path The file to read.
 *
 * @return string|false The contents, or false when the file is unusable.
 */
function syslog_recommendations_read_file(string $path) {
	clearstatcache(true, $path);
	$size = is_file($path) && is_readable($path) ? filesize($path) : false;

	if ($size === false || $size <= 0 || $size > SYSLOG_RECOMMENDATIONS_MAX_BYTES) {
		return false;
	}

	$payload = file_get_contents($path, false, null, 0, SYSLOG_RECOMMENDATIONS_MAX_BYTES + 1);

	if ($payload !== false && substr($payload, 0, 2) === "\x1f\x8b") {
		if (!function_exists('inflate_init')) {
			return false;
		}

		$context = inflate_init(ZLIB_ENCODING_GZIP);

		if ($context === false) {
			return false;
		}

		$expanded = '';
		$length   = strlen($payload);

		for ($offset = 0; $offset < $length; $offset += 8192) {
			$chunk = @inflate_add($context, substr($payload, $offset, 8192), ZLIB_SYNC_FLUSH);

			if ($chunk === false || strlen($expanded) + strlen($chunk) > SYSLOG_RECOMMENDATIONS_MAX_BYTES) {
				return false;
			}

			$expanded .= $chunk;

			if (inflate_get_status($context) === ZLIB_STREAM_END) {
				break;
			}
		}

		if (inflate_get_status($context) !== ZLIB_STREAM_END || inflate_get_read_len($context) !== $length) {
			return false;
		}

		$payload = $expanded;
	}

	return $payload === false || $payload === '' || strlen($payload) > SYSLOG_RECOMMENDATIONS_MAX_BYTES ? false : $payload;
}

/**
 * Read an import from the pasted text or the uploaded file field.
 *
 * @return string|false The payload, or false when nothing usable was provided.
 */
function syslog_recommendations_read_payload() {
	$text = (string) get_nfilter_request_var('import_text');

	if (trim($text) !== '') {
		return strlen($text) <= SYSLOG_RECOMMENDATIONS_MAX_BYTES ? $text : false;
	}

	$file = $_FILES['import_file'] ?? null;
	$path = is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK
		&& preg_match('/\.json(?:\.gz)?$/iD', (string) ($file['name'] ?? ''))
		&& is_uploaded_file((string) ($file['tmp_name'] ?? ''))
		? (string) $file['tmp_name'] : '';

	return $path === '' ? false : syslog_recommendations_read_file($path);
}

/**
 * Pull the candidate message identifiers out of a syslog message.
 *
 * A candidate is a word that looks like a message code: it starts with a
 * letter (optionally after a leading %) and may contain digits, underscores,
 * dashes and dots. A leading % is retained as part of the candidate and must
 * match the identifier as stored.
 *
 * @param string $message The syslog message text.
 *
 * @return list<string> The distinct candidate identifiers.
 */
function syslog_recommendation_candidates(string $message): array {
	if (!preg_match_all('/' . SYSLOG_RECOMMENDATIONS_IDENTIFIER . '/', substr($message, 0, 2048), $matches)) {
		return [];
	}

	$out = [];

	foreach ($matches[0] as $token) {
		if (strlen($token) > 190) {
			continue;
		}
		$out[$token] = true;

		if (count($out) >= 120) {
			break;
		}
	}

	return array_map('strval', array_keys($out));
}

/**
 * Name the catalogue vendor of a Cacti device from its SNMP sysDescr or, when
 * that names no recognised vendor, its device template name. A device that
 * names no network vendor but mentions Linux in either is a Linux device.
 *
 * The names match the vendor field of the bundled catalogues in docs/.
 *
 * @param string $sys_descr The device's snmp_sysDescr.
 * @param string $template  The device template name.
 *
 * @return string The vendor, or '' when it cannot be determined.
 */
function syslog_recommendation_vendor_from_device(string $sys_descr, string $template = ''): string {
	// Network OS before hardware brand: a Dell switch running Cumulus Linux logs
	// NVIDIA messages, so NVIDIA is tested first. Patterns avoid bare words that
	// occur in host names (hp-dl380) or other vendors' products (Alcatel-Lucent
	// Enterprise switches are not Nokia SR OS).
	$patterns = [
		'NVIDIA'             => '/\b(?:nvidia|mellanox|cumulus|onyx|mlnx-os)\b/i',
		'Arista'             => '/\barista\b/i',
		'Juniper'            => '/\b(?:juniper|junos)\b/i',
		'Huawei'             => '/\b(?:huawei|vrp)\b/i',
		'Nokia'              => '/\b(?:nokia|timos|sr linux)\b/i',
		'Fortinet'           => '/\b(?:fortinet|fortigate|fortios)\b/i',
		'Palo Alto Networks' => '/\b(?:palo alto|pan-os)\b/i',
		'MikroTik'           => '/\b(?:mikrotik|routeros)\b/i',
		'Dell'               => '/\b(?:dell|force10|ftos|powerconnect|powerswitch|idrac|poweredge|os10)\b/i',
		'HPE'                => '/\b(?:hpe|hewlett[- ]packard|comware|procurve|aruba|aos-cx|arubaos)\b|\bhp (?:j\d{4}|\d{4})/i',
		'Cisco'              => '/\b(?:cisco|nx-os|ios-xe|ios-xr)\b/i'
	];

	// A Net-SNMP agent reports "Linux <hostname> <kernel> ...": the host name says
	// nothing about the vendor, so it is not searched.
	$sys_descr = (string) preg_replace('/^((?:Linux|FreeBSD|NetBSD|OpenBSD|SunOS|Darwin)\s+)\S+/i', '$1', $sys_descr);

	foreach ([$sys_descr, $template] as $text) {
		if (trim($text) === '') {
			continue;
		}

		foreach ($patterns as $vendor => $pattern) {
			if (preg_match($pattern, $text)) {
				return $vendor;
			}
		}
	}

	// Many network operating systems run on Linux and report it, so Linux is the
	// fallback when neither the description nor the template names a vendor.
	foreach ([$sys_descr, $template] as $text) {
		if (preg_match('/\blinux\b/i', $text)) {
			return 'Linux';
		}
	}

	return '';
}

/**
 * Whether the recommendations table holds records for a vendor.
 *
 * Scoping a lookup to a vendor without records would hide every other
 * vendor's matches, so callers only scope when this is true. Cached per request.
 *
 * @param string $vendor The catalogue vendor name.
 *
 * @return bool True when at least one record carries the vendor.
 */
function syslog_recommendation_vendor_has_records(string $vendor): bool {
	static $cache = [];

	if (!array_key_exists($vendor, $cache)) {
		$cache[$vendor] = (bool) syslog_db_fetch_cell_prepared('SELECT COUNT(*) FROM (SELECT 1 FROM syslog_recommendations WHERE vendor = ? LIMIT 1) AS present', [$vendor]);
	}

	return $cache[$vendor];
}

/**
 * Whether an identifier is a bare number, such as an HPE event ID or Fortinet log ID.
 *
 * @param string $identifier The candidate or stored identifier.
 *
 * @return bool True when it consists only of digits.
 */
function syslog_recommendation_is_numeric(string $identifier): bool {
	return $identifier !== '' && ctype_digit($identifier);
}

/**
 * Resolve the catalogue vendor of syslog hosts through their Cacti devices.
 *
 * A syslog host matches a device by description (the name the collector
 * rewrites known hosts to) or by hostname. A vendor is only returned when
 * every matching device names the same recognised vendor; ambiguous or
 * unrecognised matches leave the host unscoped. Results are cached for the request.
 *
 * @param list<string> $hosts The syslog host names.
 *
 * @return array<string, string> The vendor of each host, '' when unknown.
 */
function syslog_recommendation_host_vendors(array $hosts): array {
	static $cache = [];

	// Fold case and trailing spaces the way the default case-insensitive,
	// PAD SPACE collations compare, so database matches map back to the sender.
	$fold = static function (string $name): string {
		$name = rtrim($name, ' ');

		return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
	};

	$hosts = array_values(array_unique(array_filter(array_map('strval', $hosts), static fn ($host) => $host !== '')));
	$todo  = array_values(array_filter($hosts, static fn ($host) => !array_key_exists($host, $cache)));

	foreach (array_chunk($todo, 500) as $batch) {
		$requested = [];
		$vendors   = [];
		$marks     = implode(',', array_fill(0, count($batch), '?'));

		foreach ($batch as $host) {
			$requested[$fold($host)][] = $host;
		}

		foreach (['description', 'hostname'] as $column) {
			$rows = db_fetch_assoc_prepared("SELECT h.id, h.$column AS name, h.snmp_sysDescr, ht.name AS template
				FROM host AS h
				LEFT JOIN host_template AS ht ON ht.id = h.host_template_id
				WHERE h.$column IN ($marks)
				ORDER BY h.id",
				$batch, false);

			foreach (is_array($rows) ? $rows : [] as $row) {
				$key = $fold((string) $row['name']);

				if (isset($requested[$key])) {
					// Keyed by device so a device matched by both columns counts once.
					$vendors[$key][(int) $row['id']] = syslog_recommendation_vendor_from_device(
						(string) ($row['snmp_sysDescr'] ?? ''),
						(string) ($row['template'] ?? '')
					);
				}
			}
		}

		foreach ($requested as $key => $names) {
			$distinct = array_values(array_unique($vendors[$key] ?? ['']));
			$vendor   = count($distinct) === 1 ? (string) $distinct[0] : '';

			// Assign one by one: array_merge() would renumber numeric host names.
			foreach ($names as $name) {
				$cache[$name] = $vendor;
			}
		}
	}

	$out = [];

	foreach ($hosts as $host) {
		$out[$host] = $cache[$host] ?? '';
	}

	return $out;
}

/**
 * Name the vendor a sender's lookups are scoped to.
 *
 * @param string $vendor The vendor resolved for the sending host, or ''.
 *
 * @return string The vendor when the table holds records for it, otherwise ''.
 */
function syslog_recommendation_scoped_vendor(string $vendor): string {
	return $vendor !== '' && syslog_recommendation_vendor_has_records($vendor) ? $vendor : '';
}

/**
 * Choose the records a candidate identifier may match.
 *
 * A sender with a scoped vendor matches that vendor's and vendor-neutral
 * records. Otherwise a word matches every vendor, but a bare number only
 * matches vendor-neutral records: vendor event numbers such as HPE's 4701 would
 * otherwise match any port, PID or count in an unrelated message.
 *
 * @param string $vendor    The scoped vendor of the sender, or ''.
 * @param string $candidate The candidate identifier.
 *
 * @return string The vendor, '' for vendor-neutral records only, or
 *                SYSLOG_RECOMMENDATIONS_ANY_VENDOR for every vendor.
 */
function syslog_recommendation_scope(string $vendor, string $candidate): string {
	if ($vendor !== '') {
		return $vendor;
	}

	return syslog_recommendation_is_numeric($candidate) ? '' : SYSLOG_RECOMMENDATIONS_ANY_VENDOR;
}

/**
 * Build the SQL condition restricting matches to a scope.
 *
 * @param string $scope  A value returned by syslog_recommendation_scope().
 * @param string $column The vendor column, optionally qualified.
 *
 * @return array{0: string, 1: list<string>} The condition (with a leading AND, or '') and its parameters.
 */
function syslog_recommendation_scope_sql(string $scope, string $column): array {
	if ($scope === SYSLOG_RECOMMENDATIONS_ANY_VENDOR) {
		return ['', []];
	}

	if ($scope === '') {
		return [" AND $column = ''", []];
	}

	return [" AND $column IN (?, '')", [$scope]];
}

/**
 * Load the pattern records once per request.
 *
 * Only what matching needs is loaded; the matched rows are fetched in full
 * afterwards. At most SYSLOG_RECOMMENDATIONS_MAX_PATTERNS patterns are used.
 *
 * @param bool $reset Forget the loaded patterns (used by tests).
 *
 * @return list<array{id: int, vendor: string, regex: string, program: string}>|false
 *         The patterns, oldest first, or false when they could not be loaded.
 */
function syslog_recommendation_patterns(bool $reset = false): array|false {
	static $patterns = null;

	if ($reset) {
		$patterns = null;

		return [];
	}

	if ($patterns === null) {
		$rows = syslog_db_fetch_assoc_prepared('SELECT id, vendor, regex, program
			FROM syslog_recommendations
			WHERE regex > ?
			ORDER BY id
			LIMIT ' . SYSLOG_RECOMMENDATIONS_MAX_PATTERNS,
			[''],
			false
		);

		if (!is_array($rows)) {
			$patterns = false;

			return false;
		}

		$patterns = [];

		foreach ($rows as $row) {
			if ((string) ($row['regex'] ?? '') === '') {
				continue;
			}

			$patterns[] = [
				'id'      => (int) $row['id'],
				'vendor'  => (string) $row['vendor'],
				'regex'   => syslog_recommendation_regex((string) $row['regex']),
				'program' => strtolower((string) ($row['program'] ?? ''))
			];
		}
	}

	return $patterns;
}

/**
 * Find the pattern records that match a message.
 *
 * A pattern record applies to a sender unless the sender is a Cacti device
 * recognised as another vendor, and, when it names a program, only to
 * messages from that program (ignoring case).
 *
 * @param string   $message The syslog message text.
 * @param string   $program The syslog program of the message, if known.
 * @param string   $vendor  The recognised vendor of the sender, or ''.
 * @param int      $limit   The maximum number of matches to return.
 * @param int|null $checks  When given, the pattern evaluations still allowed; each
 *                          evaluation uses one, and none are run once it reaches 0.
 *
 * @return list<int> The ids of the matching records, oldest first.
 */
function syslog_recommendation_pattern_ids(string $message, string $program, string $vendor, int $limit, ?int &$checks = null): array {
	$patterns = syslog_recommendation_patterns();

	if (!$patterns || $limit < 1 || ($checks !== null && $checks < 1)) {
		return [];
	}

	$message  = substr($message, 0, 2048);
	$program  = strtolower(trim($program));
	$previous = ini_get('pcre.backtrack_limit');
	$budget   = min(SYSLOG_RECOMMENDATIONS_BACKTRACK_LIMIT, max(1, (int) $previous));
	$out      = [];

	ini_set('pcre.backtrack_limit', (string) $budget);

	try {
		foreach ($patterns as $pattern) {
			if ($pattern['program'] !== '' && !syslog_recommendation_program_matches($pattern['program'], $program)) {
				continue;
			}

			if ($pattern['vendor'] !== '' && $vendor !== '' && strcasecmp($pattern['vendor'], $vendor) !== 0) {
				continue;
			}

			if ($checks !== null) {
				if ($checks < 1) {
					break;
				}

				$checks--;
			}

			if (@preg_match($pattern['regex'], $message) === 1) {
				$out[] = $pattern['id'];

				if (count($out) >= $limit) {
					break;
				}
			}
		}
	} finally {
		ini_set('pcre.backtrack_limit', (string) $previous);
	}

	return $out;
}

/**
 * Find the recommendations that apply to a syslog message.
 *
 * Candidates are matched under syslog_recommendation_scope(): when the sending
 * device's vendor is recognised and has records, only that vendor's records and
 * vendor-neutral records (an empty vendor) are considered. Pattern records are
 * then tried under syslog_recommendation_pattern_ids().
 *
 * @param string $message The syslog message text.
 * @param int    $limit   The maximum number of recommendations to return.
 * @param string $host    The syslog host that sent the message, if known.
 * @param string $program The syslog program of the message, if known.
 *
 * @return list<array<string, mixed>> The matching rows: identifier matches,
 *                                    longest identifier first, then pattern matches.
 */
function syslog_recommendations_lookup(string $message, int $limit = 3, string $host = '', string $program = ''): array {
	$limit      = max(1, $limit);
	$candidates = syslog_recommendation_candidates($message);
	$recognised = $host === '' ? '' : (syslog_recommendation_host_vendors([$host])[$host] ?? '');
	$columns    = 'id, vendor, identifier, component, severity, message, explanation, recommended_action, reference, regex, program';
	$rows       = [];

	if ($candidates) {
		$vendor = syslog_recommendation_scoped_vendor($recognised);
		$groups = [];

		foreach ($candidates as $candidate) {
			$groups[syslog_recommendation_scope($vendor, $candidate)][] = $candidate;
		}

		$where  = [];
		$params = [];

		foreach ($groups as $scope => $identifiers) {
			[$condition, $extra] = syslog_recommendation_scope_sql((string) $scope, 'vendor');

			$where[] = '(identifier IN (' . implode(',', array_fill(0, count($identifiers), '?')) . ')' . $condition . ')';
			$params  = array_merge($params, $identifiers, $extra);
		}

		$rows = syslog_db_fetch_assoc_prepared(
			"SELECT $columns
			FROM syslog_recommendations
			WHERE regex = '' AND (" . implode(' OR ', $where) . ')
			ORDER BY CHAR_LENGTH(identifier) DESC, vendor
			LIMIT ' . $limit,
			$params,
			false
		);
		$rows = is_array($rows) ? $rows : [];
	}

	$ids = syslog_recommendation_pattern_ids($message, $program, $recognised, $limit - count($rows));

	if ($ids) {
		$matched = syslog_db_fetch_assoc_prepared(
			"SELECT $columns
			FROM syslog_recommendations
			WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')',
			$ids,
			false
		);
		$by_id = [];

		foreach (is_array($matched) ? $matched : [] as $row) {
			$by_id[(int) $row['id']] = $row;
		}

		foreach ($ids as $id) {
			if (isset($by_id[$id])) {
				$rows[] = $by_id[$id];
			}
		}
	}

	return $rows;
}

/**
 * Check the displayed messages for recommendations using bounded, shared queries.
 *
 * Candidates are matched under the same scopes as syslog_recommendations_lookup(),
 * and messages without an identifier match are then tried against the pattern records,
 * within SYSLOG_RECOMMENDATIONS_MAX_PATTERN_CHECKS evaluations; messages left when it
 * is used up are flagged by identifier only (opening one still finds its patterns).
 *
 * @param array<int|string, string> $messages The messages keyed by their display row.
 * @param array<int|string, string> $hosts    The syslog host of each message, keyed like $messages.
 * @param array<int|string, string> $programs The syslog program of each message, keyed like $messages.
 *
 * @return array<int|string, bool> Whether each message has a matching recommendation.
 */
function syslog_recommendations_for_messages(array $messages, array $hosts = [], array $programs = []): array {
	$available  = array_fill_keys(array_keys($messages), false);

	if (!$messages) {
		return $available;
	}

	$vendors    = $hosts ? syslog_recommendation_host_vendors(array_values($hosts)) : [];
	$candidates = [];

	foreach ($messages as $key => $message) {
		$vendor = syslog_recommendation_scoped_vendor($vendors[(string) ($hosts[$key] ?? '')] ?? '');

		foreach (syslog_recommendation_candidates($message) as $candidate) {
			$candidates[syslog_recommendation_scope($vendor, $candidate)][$candidate][$key] = true;
		}
	}

	foreach ($candidates as $scope => $scope_candidates) {
		[$condition, $extra] = syslog_recommendation_scope_sql((string) $scope, 'recommendations.vendor');

		foreach (array_chunk(array_map('strval', array_keys($scope_candidates)), 500) as $batch) {
			// Return candidate spellings so the flags follow the catalogue's SQL collation.
			$matches = syslog_db_fetch_assoc_prepared(
				'SELECT candidates.identifier
				FROM (SELECT ? AS identifier' . str_repeat(' UNION ALL SELECT ?', cacti_sizeof($batch) - 1) . ') AS candidates
				WHERE EXISTS (
					SELECT 1
					FROM syslog_recommendations AS recommendations
					WHERE recommendations.identifier = candidates.identifier AND recommendations.regex = \'\'' . $condition . '
				)',
				array_merge($batch, $extra)
			);

			if ($matches === false) {
				raise_message('syslog_recommendations', __('Recommendations could not be loaded.', 'syslog'), MESSAGE_LEVEL_ERROR);

				return array_fill_keys(array_keys($messages), false);
			}

			foreach ($matches as $match) {
				foreach ($scope_candidates[$match['identifier']] ?? [] as $key => $_) {
					$available[$key] = true;
				}
			}
		}
	}

	if (!in_array(false, $available, true)) {
		return $available;
	}

	$patterns = syslog_recommendation_patterns();

	if ($patterns === false) {
		raise_message('syslog_recommendations', __('Recommendations could not be loaded.', 'syslog'), MESSAGE_LEVEL_ERROR);

		return array_fill_keys(array_keys($messages), false);
	}

	$checked = [];
	$checks  = SYSLOG_RECOMMENDATIONS_MAX_PATTERN_CHECKS;

	foreach ($messages as $key => $message) {
		if (!$patterns || $checks < 1) {
			break;
		}

		if (!$available[$key]) {
			$vendor  = $vendors[(string) ($hosts[$key] ?? '')] ?? '';
			$program = (string) ($programs[$key] ?? '');
			$seen    = $vendor . "\0" . strtolower($program) . "\0" . $message;

			if (!isset($checked[$seen])) {
				$checked[$seen] = syslog_recommendation_pattern_ids($message, $program, $vendor, 1, $checks) !== [];
			}

			$available[$key] = $checked[$seen];
		}
	}

	return $available;
}

/**
 * Resolve the program names of displayed rows that carry only a program_id.
 *
 * @param array<int|string, array<string, mixed>> $rows The displayed rows.
 *
 * @return array<int|string, string> Program names keyed by syslog_programs id.
 */
function syslog_recommendation_program_names(array $rows): array {
	$ids = [];

	foreach ($rows as $row) {
		if (!isset($row['program']) && isset($row['program_id']) && $row['program_id'] !== '') {
			$ids[(int) $row['program_id']] = true;
		}
	}

	if (!$ids) {
		return [];
	}

	$ids   = array_keys($ids);
	$names = syslog_db_fetch_assoc_prepared('SELECT program_id, program FROM syslog_programs
		WHERE program_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids, false);
	$out   = [];

	foreach (is_array($names) ? $names : [] as $name) {
		$out[(int) $name['program_id']] = (string) $name['program'];
	}

	return $out;
}

/**
 * Flag the displayed log rows that have a recommendation.
 *
 * Stored messages carry a syslog_hosts id, resolved through $hosts; alert log
 * rows carry the host name and message text (logmsg) directly. A row's program
 * is its program column or, failing that, its program_id resolved through $programs.
 *
 * @param array<int|string, array<string, mixed>> $rows     The displayed rows.
 * @param string                                  $tab      'syslog' for stored messages, otherwise the alert log.
 * @param array<int|string, string>               $hosts    Host names keyed by syslog_hosts id, for the syslog tab.
 * @param array<int|string, string>               $programs Program names keyed by syslog_programs id.
 *
 * @return array<int|string, bool> Whether each row has a matching recommendation.
 */
function syslog_recommendations_for_rows(array $rows, string $tab, array $hosts = [], array $programs = []): array {
	$stored = $tab === 'syslog';

	return syslog_recommendations_for_messages(
		array_map(static fn (array $row): string => (string) ($row[$stored ? 'message' : 'logmsg'] ?? ''), $rows),
		array_map(static fn (array $row): string => (string) ($stored ? ($hosts[$row['host_id'] ?? ''] ?? '') : ($row['host'] ?? '')), $rows),
		array_map(static fn (array $row): string => (string) ($row['program'] ?? ($programs[$row['program_id'] ?? ''] ?? '')), $rows)
	);
}

/**
 * Render the static recommendation indicator beside a message.
 *
 * @param bool $available Whether a recommendation matches the message.
 *
 * @return string The accessible lightbulb icon, or an empty cell's content.
 */
function syslog_recommendation_indicator(bool $available): string {
	if (!$available) {
		return '';
	}

	$label = __esc('Recommendation available - click the message for details', 'syslog');

	return '<span class="syslogRecommendationIndicator" role="img" aria-label="' . $label .
		'"><i class="fa fa-lightbulb" aria-hidden="true"></i></span>';
}

/**
 * Shape recommendation rows for the browser: severity names resolved and
 * every column a string, so the client inserts them as plain text.
 *
 * @param list<array<string, mixed>> $rows Rows from syslog_recommendations_lookup().
 *
 * @return list<array<string, mixed>> The rows ready for JSON encoding.
 */
function syslog_recommendations_format(array $rows): array {
	$severities = syslog_recommendation_severity_names();
	$matches    = [];

	foreach ($rows as $row) {
		$severity  = $row['severity'] === null ? null : (int) $row['severity'];
		$matches[] = [
			'vendor'             => (string) $row['vendor'],
			'identifier'         => (string) $row['identifier'],
			'component'          => (string) $row['component'],
			'severity'           => $severity,
			'severity_name'      => $severity === null ? '' : ($severities[$severity] ?? ''),
			'message'            => (string) $row['message'],
			'explanation'        => (string) $row['explanation'],
			'recommended_action' => (string) $row['recommended_action'],
			'reference'          => (string) $row['reference']
		];
	}

	return $matches;
}

/**
 * The localized section labels shown with recommendations, so the browser
 * needs no translation catalogue of its own.
 *
 * @return array<string, string> The labels keyed by section.
 */
function syslog_recommendations_labels(): array {
	return [
		'message'     => __('Message', 'syslog'),
		'explanation' => __('Explanation', 'syslog'),
		'action'      => __('Recommended Action', 'syslog'),
		'reference'   => __('Reference', 'syslog')
	];
}

/**
 * Build the JSON response the details flyout requests for a row without a record id.
 *
 * @param string $message The syslog message text.
 * @param string $host    The syslog host that sent the message, if known.
 * @param string $program The syslog program of the message, if known.
 *
 * @return string The JSON document. It always carries the localized labels so
 *                the browser needs no translation catalogue of its own.
 */
function syslog_recommendations_lookup_json(string $message, string $host = '', string $program = ''): string {
	$matches = syslog_recommendations_format(syslog_recommendations_lookup($message, 3, $host, $program));

	return (string) json_encode([
		'found'           => $matches !== [],
		'recommendations' => $matches,
		'labels'          => syslog_recommendations_labels()
	], JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Load the bundled recommendations the first time the plugin is installed or upgraded.
 *
 * The seed file is only ever applied once (INSERT IGNORE, so records a user
 * added or changed are never overwritten), and a user who removes the bundled
 * records is not given them back by a later upgrade.
 *
 * @param string|null $file An alternative seed file, mainly for tests.
 *
 * @return int The number of records imported, or -1 when the seed was skipped.
 */
function syslog_recommendations_seed(?string $file = null): int {
	$custom = $file !== null;

	if (!$custom && read_config_option(SYSLOG_RECOMMENDATIONS_SEED_FLAG) === '1') {
		return -1;
	}

	$file = $file ?? dirname(__DIR__) . '/' . SYSLOG_RECOMMENDATIONS_SEED_FILE;

	$payload = syslog_recommendations_read_file($file);
	$parsed  = $payload === false ? false : syslog_recommendations_parse($payload);
	unset($payload);

	if ($parsed === false || $parsed['invalid'] || !$parsed['records']) {
		cacti_log('SYSLOG WARNING: Recommendations seed file ' . $file . ' is not readable or contains invalid JSON recommendations (gzip files require PHP zlib)', false, 'SYSTEM');

		return -1;
	}

	if (function_exists('set_time_limit')) {
		@set_time_limit(0);
	}

	$result = syslog_recommendations_store($parsed['records'], false);

	if ($result['failed']) {
		cacti_log('SYSLOG WARNING: Failed to store ' . $result['failed'] . ' recommendation(s) from seed file ' . $file, false, 'SYSTEM');
	}

	if (!$result['failed'] && !$custom) {
		set_config_option(SYSLOG_RECOMMENDATIONS_SEED_FLAG, '1');
	}

	return $result['imported'];
}
