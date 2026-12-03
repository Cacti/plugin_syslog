<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Syslog recommendations: import/export normalization, message lookup and the
 * bundled catalogues.
 */

beforeEach(function () {
	syslog_load_plugin_source('includes/recommendations.php');
});

afterEach(function () {
	syslog_test_reset_globals();
});

function recommendation_sample(array $override = []): array {
	return array_merge([
		'vendor'             => 'Cisco',
		'identifier'         => '%LINK-3-UPDOWN',
		'component'          => 'LINK',
		'severity'           => 3,
		'message'            => 'Interface [chars], changed state to [chars]',
		'explanation'        => 'The interface changed state.',
		'recommended_action' => 'Check the cable.',
		'reference'          => ''
	], $override);
}

it('normalizes the field names used by other catalogues', function () {
	$record = syslog_recommendation_normalize([
		'name' => 'RPD_OSPF_NBRDOWN:', 'supplier' => 'Juniper', 'level' => 'high',
		'description' => 'OSPF neighbor went down.', 'action' => 'Check the link.', 'references' => ['https://a', 'https://b']
	]);

	expect($record)->toMatchArray([
		'vendor'             => 'Juniper',
		'identifier'         => 'RPD_OSPF_NBRDOWN',
		'severity'           => 3,
		'explanation'        => 'OSPF neighbor went down.',
		'recommended_action' => 'Check the link.',
		'reference'          => "https://a\nhttps://b"
	]);
});

it('rejects records that are not usable recommendations, saying why', function (array $input, string $why) {
	$reason = null;

	expect(syslog_recommendation_normalize($input, $reason))->toBeNull()
		->and($reason)->toBe($why);
})->with([
	'no identifier'         => [['explanation' => 'text'], 'the identifier is empty'],
	'nothing to show'       => [['identifier' => 'X-1-Y'], 'it has neither an explanation nor a recommended action'],
	'identifier too long'   => [['identifier' => str_repeat('a', 191), 'explanation' => 'text'], 'the identifier is longer than 190 characters'],
	'multi-line identifier' => [['identifier' => "a\nb", 'explanation' => 'text'], 'the identifier contains spaces or line breaks'],
	'identifier with space' => [['identifier' => 'LINK UPDOWN', 'explanation' => 'text'], 'the identifier contains spaces or line breaks']
]);

it('accepts every identifier shape found in the bundled data, flagging the ones that cannot match', function (string $identifier, bool $matchable) {
	$record = syslog_recommendation_normalize(['identifier' => $identifier, 'explanation' => 'x']);

	expect($record)->not->toBeNull()
		->and($record['identifier'])->toBe($identifier)
		->and(syslog_recommendation_matchable($identifier))->toBe($matchable)
		// The SQL form behind the list's Can Match filter must agree with the PHP check.
		->and(preg_match('~' . SYSLOG_RECOMMENDATIONS_IDENTIFIER_SQL . '~', $identifier) === 1)->toBe($matchable);
})->with([
	'cisco mnemonic'     => ['%LINK-3-UPDOWN', true],
	'path-like code'     => ['%AUTH/84', true],
	'alternatives'       => ['%ASA|PIX-3-331001', false],
	'slot placeholder'   => ['%FCDD-SLOT#-3-LOG_FCDD_ERR', false],
	'documented value'   => ['%DHCPD-2-(-1)', false],
	'quoted placeholder' => ['%DSXPNM-3-"NULL"', false],
	'inner colon'        => ['%AUTH/84:LAN-to-LAN', false]
]);

it('accepts numeric event IDs and short codes, and finds them in a message', function () {
	expect(syslog_recommendation_normalize(['identifier' => '4625', 'explanation' => 'x']))->toMatchArray(['identifier' => '4625'])
		->and(syslog_recommendation_normalize(['identifier' => 'B', 'explanation' => 'x']))->toMatchArray(['identifier' => 'B'])
		->and(syslog_recommendation_candidates('EventID 4625: An account failed to log on'))->toContain('4625')->not->toContain('%4625')
		->and(syslog_recommendation_candidates('code B reported'))->toContain('B');
});

it('maps severity numbers, syslog keywords and Sigma levels', function () {
	expect(syslog_recommendation_severity(0))->toBe(0)
		->and(syslog_recommendation_severity('7'))->toBe(7)
		->and(syslog_recommendation_severity('Warning'))->toBe(4)
		->and(syslog_recommendation_severity('critical'))->toBe(2)
		->and(syslog_recommendation_severity('informational'))->toBe(6)
		->and(syslog_recommendation_severity(8))->toBeNull()
		->and(syslog_recommendation_severity('loud'))->toBeNull()
		->and(syslog_recommendation_severity(''))->toBeNull();
});

it('parses the export envelope and a bare list, recording why each rejected record was refused', function () {
	$record = recommendation_sample();
	$wrapped = syslog_recommendations_parse(json_encode([
		'format' => 'syslog-recommendations', 'version' => 1,
		'recommendations' => [$record, ['explanation' => 'no id'], 'not an object', ['identifier' => 'NO_TEXT']]
	]));
	$bare = syslog_recommendations_parse(json_encode([$record]));

	expect($wrapped['records'])->toHaveCount(1)
		->and($wrapped['invalid'])->toBe(3)
		->and($wrapped['rejected'])->toBe([
			['index' => 2, 'identifier' => '', 'reason' => 'the identifier is empty'],
			['index' => 3, 'identifier' => '', 'reason' => 'it is not a JSON object'],
			['index' => 4, 'identifier' => 'NO_TEXT', 'reason' => 'it has neither an explanation nor a recommended action']
		])
		->and($bare['records'][0]['identifier'])->toBe('%LINK-3-UPDOWN')
		->and($bare['rejected'])->toBe([]);
});

it('logs every rejected record with its position, identifier and reason', function () {
	$logged = [];
	test_override('cacti_log', function ($message) use (&$logged) {
		$logged[] = $message;
	});

	syslog_recommendations_log_rejected([
		['index' => 2, 'identifier' => 'A B', 'reason' => 'the identifier contains spaces or line breaks'],
		['index' => 7, 'identifier' => '', 'reason' => 'the identifier is empty']
	]);

	expect($logged)->toBe([
		"WARNING: Recommendation import rejected record 2 (identifier 'A B'): the identifier contains spaces or line breaks",
		"WARNING: Recommendation import rejected record 7 (identifier ''): the identifier is empty"
	]);
});

it('refuses documents that are not recommendations', function (string $payload) {
	expect(syslog_recommendations_parse($payload))->toBeFalse();
})->with([
	'empty'          => [''],
	'not json'       => ['<xml/>'],
	'broken json'    => ['{"recommendations": ['],
	'other format'   => ['{"format": "other", "recommendations": []}'],
	'future version' => ['{"version": 2, "recommendations": []}'],
	'plain object'   => ['{"vendor": "Cisco"}']
]);

it('exports a document that imports back unchanged', function () {
	$rows = [array_merge(recommendation_sample(), ['id' => 5]), array_merge(recommendation_sample(['identifier' => 'B', 'severity' => null]), ['id' => 9])];

	test_override('syslog_db_fetch_assoc_prepared', static fn ($sql, $params) => $params[count($params) - 1] === 0 ? $rows : []);

	ob_start();
	syslog_recommendations_export();
	$json = ob_get_clean();

	$decoded = json_decode($json, true);
	$parsed  = syslog_recommendations_parse($json);

	expect($decoded['format'])->toBe('syslog-recommendations')
		->and($parsed['invalid'])->toBe(0)
		->and(array_column($parsed['records'], 'identifier'))->toBe(['%LINK-3-UPDOWN', 'B'])
		->and($parsed['records'][1]['severity'])->toBeNull();
});

it('exports an empty set as a valid document', function () {
	ob_start();
	syslog_recommendations_export();

	expect(json_decode(ob_get_clean(), true)['recommendations'])->toBe([]);
});

it('keeps existing records unless asked to overwrite them', function () {
	$sql = [];
	test_override('syslog_db_execute_prepared', function ($statement) use (&$sql) {
		$sql[] = $statement;

		return true;
	});
	test_override('syslog_db_affected_rows', static fn () => 0);

	$result = syslog_recommendations_store([recommendation_sample()], false);

	expect($result['skipped'])->toBe(1)
		->and($sql[0])->toContain('INSERT IGNORE INTO')
		->and($sql[0])->not->toContain('ON DUPLICATE KEY');
});

it('counts imported and updated records when overwriting', function () {
	$affected = [1, 2];
	test_override('syslog_db_execute_prepared', static fn () => true);
	test_override('syslog_db_affected_rows', function () use (&$affected) {
		return array_shift($affected);
	});

	$result = syslog_recommendations_store([recommendation_sample(), recommendation_sample(['identifier' => 'B'])], true);

	expect($result)->toBe(['imported' => 1, 'updated' => 1, 'skipped' => 0, 'failed' => 0]);
});

it('preserves a literal percent prefix in message identifiers', function () {
	$candidates = syslog_recommendation_candidates('%LINEPROTO-5-UPDOWN: Line protocol on Interface Gi0/1, changed state to up');

	expect($candidates)->toContain('%LINEPROTO-5-UPDOWN')->not->toContain('LINEPROTO-5-UPDOWN')
		->and(syslog_recommendation_candidates('RPD_OSPF_NBRDOWN: neighbor down'))->toContain('RPD_OSPF_NBRDOWN')->not->toContain('%RPD_OSPF_NBRDOWN');
});

it('looks messages up by their identifiers and returns the localized JSON', function () {
	$bound = [];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) use (&$bound) {
		// The first query is the identifier lookup; the pattern load follows.
		$bound = $bound ?: $params;

		return [recommendation_sample()];
	});

	$response = json_decode(syslog_recommendations_lookup_json('%LINK-3-UPDOWN: Interface Gi0/1, changed state to down'), true);

	expect($bound)->toContain('%LINK-3-UPDOWN')->not->toContain('LINK-3-UPDOWN')
		->and($response['found'])->toBeTrue()
		->and($response['recommendations'][0]['severity_name'])->toBe('Error')
		->and($response['recommendations'][0]['recommended_action'])->toBe('Check the cable.')
		->and($response['labels'])->toHaveKeys(['message', 'explanation', 'action', 'reference']);
});

it('only loads the pattern records for messages with no identifier candidates', function () {
	$queries = [];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql) use (&$queries) {
		$queries[] = $sql;

		return [];
	});

	$response = json_decode(syslog_recommendations_lookup_json(' - : , '), true);

	expect($response['found'])->toBeFalse()
		->and($response['recommendations'])->toBe([])
		->and($queries)->toHaveCount(1)
		->and($queries[0])->toContain('WHERE regex > ?');
});

it('counts and logs statements that fail to store', function () {
	$logged = [];
	test_override('syslog_db_execute_prepared', static fn () => false);
	test_override('cacti_log', function ($message) use (&$logged) {
		$logged[] = $message;
	});

	expect(syslog_recommendations_store([recommendation_sample()], false))->toBe(['imported' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 1])
		->and($logged[0])->toContain("could not store '%LINK-3-UPDOWN' (vendor 'Cisco')");
});

it('treats non-scalar and non-list input as unusable', function () {
	expect(syslog_recommendation_severity(true))->toBeNull()
		->and(syslog_recommendation_text(null))->toBe('')
		->and(syslog_recommendations_parse('{"recommendations": "text"}'))->toBeFalse();
});

it('reads imports from pasted text before uploaded files', function () {
	$GLOBALS['request']['import_text'] = '  [{"a":1}] ';
	expect(syslog_recommendations_read_payload())->toBe('  [{"a":1}] ');

	$GLOBALS['request']['import_text'] = '';
	$_FILES = ['import_file' => ['error' => UPLOAD_ERR_NO_FILE, 'tmp_name' => '']];
	expect(syslog_recommendations_read_payload())->toBeFalse();

	// A path that was not uploaded through HTTP is never trusted.
	$_FILES = ['import_file' => ['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__]];
	expect(syslog_recommendations_read_payload())->toBeFalse();
});

it('reads import files but refuses missing or empty ones', function () {
	$file = tempnam(sys_get_temp_dir(), 'rec');

	expect(syslog_recommendations_read_file($file))->toBeFalse();
	file_put_contents($file, '[]');
	expect(syslog_recommendations_read_file($file))->toBe('[]')
		->and(syslog_recommendations_read_file($file . '.missing'))->toBeFalse();
	unlink($file);
});

it('ignores message tokens longer than any identifier', function () {
	$candidates = syslog_recommendation_candidates(str_repeat('a', 200) . ' ok_token');

	expect($candidates)->toContain('ok_token')->and($candidates)->not->toContain(str_repeat('a', 200));
});

it('limits how many candidate identifiers one message can produce', function () {
	$message = implode(' ', array_map(static fn ($n) => 'Word' . $n, range(1, 121)));

	$candidates = syslog_recommendation_candidates($message);
	expect($candidates)->toHaveCount(120)
		->and($candidates[119])->toBe('Word120')
		->and($candidates)->not->toContain('Word121');
});

it('ships compressed catalogues that import without losing records or fields', function (string $file, string $vendor, int $count) {
	$payload = syslog_recommendations_read_file(dirname(__DIR__, 2) . '/docs/' . $file);
	$decoded = json_decode($payload, true);
	$digest  = hash('sha256', json_encode($decoded['recommendations']));
	unset($decoded);
	$parsed  = syslog_recommendations_parse($payload);

	expect($parsed['invalid'])->toBe(0)
		->and($parsed['records'])->toHaveCount($count)
		->and(hash('sha256', json_encode($parsed['records'])))->toBe($digest)
		->and(array_unique(array_column($parsed['records'], 'vendor')))->toBe([$vendor]);
})->with([
	'Cisco'              => ['cisco.json.gz', 'Cisco', 27318],
	'Juniper'            => ['juniper.json.gz', 'Juniper', 14],
	'Arista'             => ['arista.json.gz', 'Arista', 1047],
	'Dell'               => ['dell.json.gz', 'Dell', 7142],
	'HPE'                => ['hpe.json.gz', 'HPE', 4883],
	'Huawei'             => ['huawei.json.gz', 'Huawei', 3686],
	'NVIDIA'             => ['nvidia.json.gz', 'NVIDIA', 251],
	'Nokia'              => ['nokia.json.gz', 'Nokia', 2016],
	'Fortinet'           => ['fortinet.json.gz', 'Fortinet', 1462],
	'Palo Alto Networks' => ['paloalto.json.gz', 'Palo Alto Networks', 364],
	'MikroTik'           => ['mikrotik.json.gz', 'MikroTik', 11],
	'Linux'              => ['linux.json.gz', 'Linux', 102],
	'Linux (Wazuh)'      => ['linux-wazuh.json.gz', 'Linux', 411],
	'Linux (curated)'    => ['linux-curated.json.gz', 'Linux', 70]
]);

it('streams compressed exports across database pages without changing the filters or records', function () {
	$first = array_map(static fn ($id) => array_merge(recommendation_sample(['identifier' => 'CODE_' . $id]), ['id' => $id]), range(1, 500));
	$last  = array_merge(recommendation_sample(['identifier' => 'LAST']), ['id' => 501]);
	$calls = [];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) use ($first, $last, &$calls) {
		$calls[] = [$sql, $params];

		return end($params) === 0 ? $first : [$last];
	});

	ob_start();
	syslog_recommendations_export('WHERE vendor = ?', ['Cisco'], true);
	$gzip = ob_get_clean();
	$file = tempnam(sys_get_temp_dir(), 'rec');
	file_put_contents($file, $gzip);

	try {
		$parsed = syslog_recommendations_parse(syslog_recommendations_read_file($file));
		expect(substr($gzip, 0, 2))->toBe("\x1f\x8b")
			->and($parsed['invalid'])->toBe(0)
			->and($parsed['records'])->toHaveCount(501)
			->and($parsed['records'][500])->toBe(recommendation_sample(['identifier' => 'LAST']))
			->and($calls[0][0])->toContain('WHERE vendor = ? AND id > ?')
			->and($calls[0][1])->toBe(['Cisco', 0])
			->and($calls[1][1])->toBe(['Cisco', 500]);
	} finally {
		unlink($file);
	}
});

it('exports an empty compressed document that imports successfully', function () {
	ob_start();
	syslog_recommendations_export('', [], true);
	$parsed = syslog_recommendations_parse(gzdecode(ob_get_clean()));

	expect($parsed['invalid'])->toBe(0)->and($parsed['records'])->toBe([]);
});

it('reports unavailable or failing zlib operations without returning a successful document', function ($mode, $disabled, $expected) {
	$process = new \Symfony\Component\Process\Process([
		PHP_BINARY, '-d', 'disable_functions=' . $disabled,
		dirname(__DIR__) . '/Fixtures/recommendations_zlib.php', $mode
	]);
	$process->mustRun();

	expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR))->toBe($expected);
})->with([
	'export initialization' => ['export-init', 'deflate_init', 'Unable to initialize recommendation export compression'],
	'export compression' => ['export-write', 'deflate_add', 'Unable to compress recommendation export'],
	'import initialization' => ['import-init', 'inflate_init', false],
	'zlib unavailable' => ['import-unavailable', 'inflate_init', false]
]);

it('offers both plain and compressed JSON in the import file picker', function () {
	syslog_load_plugin_source('includes/functions.php');
	$form = syslog_test_extract_function('syslog_recommendations.php', 'recommendation_import_form');
	$fields = [];
	test_override('draw_edit_form', function ($definition) use (&$fields) {
		$fields = $definition['fields'];
	});

	ob_start();
	$form();
	ob_end_clean();

	expect($fields['import_file']['accept'])->toBe('.json,.json.gz')
		->and($fields['import_file']['description'])->toContain('.json.gz')
		->and($fields['import_text']['method'])->toBe('textarea');
});

it('rejects damaged gzip imports instead of accepting a partial document', function (string $damage) {
	$payload = gzencode(json_encode([recommendation_sample()]));

	if ($damage === 'checksum') {
		$payload[strlen($payload) - 8] = chr(ord($payload[strlen($payload) - 8]) ^ 1);
	} elseif ($damage === 'truncated') {
		$payload = substr($payload, 0, -1);
	} else {
		$payload .= 'trailing data';
	}

	$file = tempnam(sys_get_temp_dir(), 'rec');
	file_put_contents($file, $payload);
	set_error_handler(static fn () => true, E_WARNING);

	try {
		expect(syslog_recommendations_read_file($file))->toBeFalse();
	} finally {
		restore_error_handler();
		unlink($file);
	}
})->with(['checksum', 'truncated', 'trailing']);

it('enforces the expanded import limit and accepts content exactly at that limit', function () {
	// Leave room for two copies of the expanded file above what the suite already holds.
	$memory_limit = ini_set('memory_limit', (string) (memory_get_usage(true) + 256 * 1024 * 1024));
	$file = tempnam(sys_get_temp_dir(), 'rec');
	$write = static function (int $bytes) use ($file): void {
		$handle = gzopen($file, 'wb');

		while ($bytes > 0) {
			$length = min($bytes, 8192);
			gzwrite($handle, str_repeat(' ', $length));
			$bytes -= $length;
		}

		gzclose($handle);
	};
	$write(SYSLOG_RECOMMENDATIONS_MAX_BYTES);

	try {
		$expanded = syslog_recommendations_read_file($file);
		expect(strlen($expanded))->toBe(SYSLOG_RECOMMENDATIONS_MAX_BYTES);
		unset($expanded);
		$write(SYSLOG_RECOMMENDATIONS_MAX_BYTES + 1);
		expect(syslog_recommendations_read_file($file))->toBeFalse();
	} finally {
		unlink($file);
		unset($expanded);
		ini_set('memory_limit', $memory_limit);
	}
});

it('rejects oversized stored files before reading their contents', function () {
	$file = tempnam(sys_get_temp_dir(), 'rec');
	$handle = fopen($file, 'wb');
	ftruncate($handle, SYSLOG_RECOMMENDATIONS_MAX_BYTES + 1);
	fclose($handle);

	try {
		expect(syslog_recommendations_read_file($file))->toBeFalse();
	} finally {
		unlink($file);
	}
});

it('renders message rows without hover titles or recommendation lookups', function () {
	syslog_load_plugin_source('includes/functions.php');

	$queries = [];
	test_override('syslog_db_fetch_cell_prepared', function ($sql) use (&$queries) {
		$queries[] = $sql;

		return '1';
	});

	ob_start();
	syslog_row_color('3', '<script>alert("message")</script>');
	$html = ob_get_clean();

	expect($html)->not->toContain('title=')
		->not->toContain('data-recommendations')
		->and($queries)->toBe([]);
});

it('batch-checks page messages with the same matching rules as the flyout', function (bool $lowercase_matches) {
	$db = new PDO('sqlite::memory:');
	$schema = $lowercase_matches
		? 'CREATE TABLE syslog_recommendations (identifier TEXT COLLATE NOCASE, vendor TEXT, component TEXT,
			severity INTEGER, message TEXT, explanation TEXT, recommended_action TEXT, reference TEXT,
		id INTEGER PRIMARY KEY, regex TEXT NOT NULL DEFAULT \'\', program TEXT NOT NULL DEFAULT \'\')'
		: 'CREATE TABLE syslog_recommendations (identifier TEXT COLLATE BINARY, vendor TEXT, component TEXT,
			severity INTEGER, message TEXT, explanation TEXT, recommended_action TEXT, reference TEXT,
		id INTEGER PRIMARY KEY, regex TEXT NOT NULL DEFAULT \'\', program TEXT NOT NULL DEFAULT \'\')';
	$db->exec($schema);
	$db->exec("INSERT INTO syslog_recommendations (identifier, vendor) VALUES ('%LINK-3-UPDOWN', ''), ('%LINK-3-UPDOWN', ''), ('4625', ''), ('B', '')");
	$queries = [];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) use ($db, &$queries) {
		$queries[] = $params;
		// Emulate MySQL's case-insensitive connection collation on bound candidates.
		$sql = str_replace('SELECT ? AS identifier', 'SELECT ? COLLATE NOCASE AS identifier', $sql);
		$statement = $db->prepare(str_replace('CHAR_LENGTH(', 'LENGTH(', $sql));
		$statement->execute($params);

		return $statement->fetchAll(PDO::FETCH_ASSOC);
	});

	$messages = [
		'stored'  => '%link-3-updown: Interface Gi0/1 down',
		'removed' => '%LINK-3-UPDOWN: Interface Gi0/2 down',
		'alert'   => 'EventID 4625: Login failed',
		'short'   => 'B',
		'plain'   => 'LINK-3-UPDOWN',
		'suffix'  => '%LINK-3-UPDOWN-EXT',
		'empty'   => ''
	];
	$expected = ['stored' => $lowercase_matches, 'removed' => true, 'alert' => true, 'short' => true, 'plain' => false, 'suffix' => false, 'empty' => false];

	// Words share one query; the bare number is checked against vendor-neutral records only.
	// The last query loads the pattern records for the messages left unmatched.
	expect(syslog_recommendations_for_messages($messages))->toBe($expected)
		->and($queries)->toHaveCount(3)
		->and($queries[0])->not->toContain('4625')
		->and($queries[1])->toBe(['4625'])
		->and($queries[2])->toBe([''])
		->and(array_keys($queries[0], '%link-3-updown', true))->toHaveCount(1);

	foreach ($messages as $key => $message) {
		expect(syslog_recommendations_lookup($message) !== [])->toBe($expected[$key]);
	}
})->with([
	'case-insensitive catalogue' => [true],
	'case-sensitive catalogue'   => [false]
]);

it('names the catalogue vendor from a device sysDescr or its template', function (string $descr, string $template, string $vendor) {
	expect(syslog_recommendation_vendor_from_device($descr, $template))->toBe($vendor);
})->with([
	'Arista'           => ['Arista Networks EOS version 4.30.1F running on an Arista Networks DCS-7050SX3-48YC8', '', 'Arista'],
	'HPE Comware'      => ['HPE Comware Platform Software, Software Version 7.1.070', '', 'HPE'],
	'Aruba AOS-CX'     => ['Aruba JL659A 6300M 48SR5 CL6 PoE 4SFP56 Swch FL.10.13.1000', '', 'HPE'],
	'Huawei VRP'       => ['S5735-L48T4S-A1 Huawei Versatile Routing Platform Software VRP (R) software', '', 'Huawei'],
	'Cumulus on Dell'  => ['Cumulus Linux version 5.9.1 running on Dell EMC S5248F-ON', '', 'NVIDIA'],
	'Dell OS10'        => ['Dell EMC Networking OS10 Enterprise. System Description: OS10 Enterprise.', '', 'Dell'],
	'Cisco'            => ['Cisco IOS Software [Cupertino], Catalyst L3 Switch Software', '', 'Cisco'],
	'Juniper'          => ['Juniper Networks, Inc. ex4300-48p Ethernet Switch, kernel JUNOS 21.4R3', '', 'Juniper'],
	'Nokia SR OS'      => ['TiMOS-C-23.10.R1 cpm/hops64 Nokia 7750 SR Copyright (c) 2000-2023 Nokia.', '', 'Nokia'],
	'FortiGate'        => ['FortiGate-60F v7.4.3,build2573,240201 (GA.F)', '', 'Fortinet'],
	'Palo Alto'        => ['Palo Alto Networks PA-3200 series firewall', '', 'Palo Alto Networks'],
	'MikroTik'         => ['RouterOS RB4011iGS+', '', 'MikroTik'],
	'template only'    => ['', 'Arista Switch', 'Arista'],
	'template fallback' => ['Hardware: Intel64 Family 6 - Software: Windows Version 6.3', 'Palo Alto Firewall', 'Palo Alto Networks'],
	'ProCurve model'   => ['HP J9772A 2530-48G-PoEP Switch, revision YA.16.10.0009', '', 'HPE'],
	'Net-SNMP host'    => ['Linux cisco-syslog01 5.15.0-91-generic #101-Ubuntu SMP x86_64', '', 'Linux'],
	'HP server name'   => ['Linux hp-dl380-01 6.1.0 #1 SMP x86_64', '', 'Linux'],
	'Linux template'   => ['', 'Linux Local Machine', 'Linux'],
	'vendor template over Linux' => ['Linux leaf01 4.19.0 #1 SMP x86_64', 'Arista Switch', 'Arista'],
	'Nokia SR Linux'   => ['SRLinux-v23.10.1 7220 IXR-D2L Copyright (c) 2023 Nokia', '', 'Nokia'],
	'Alcatel-Lucent'   => ['Alcatel-Lucent Enterprise OS6860E-48 8.7.354.R01 GA', '', ''],
	'unknown'          => ['Hardware: Intel64 Family 6 - Software: Windows Version 6.3', 'Generic SNMP Device', '']
]);

it('scopes recommendations to the vendor of the sending Cacti device', function () {
	$db = new PDO('sqlite::memory:');
	$db->exec('CREATE TABLE syslog_recommendations (identifier TEXT, vendor TEXT, component TEXT,
		severity INTEGER, message TEXT, explanation TEXT, recommended_action TEXT, reference TEXT,
		id INTEGER PRIMARY KEY, regex TEXT NOT NULL DEFAULT \'\', program TEXT NOT NULL DEFAULT \'\')');
	$db->exec("INSERT INTO syslog_recommendations (identifier, vendor, explanation) VALUES
		('4701', 'HPE', 'An HPE event.'), ('%LINK-3-UPDOWN', 'Cisco', 'A link changed state.'), ('GENERIC_CODE', '', 'Any vendor.')");
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) use ($db) {
		$statement = $db->prepare(str_replace('CHAR_LENGTH(', 'LENGTH(', $sql));
		$statement->execute($params);

		return $statement->fetchAll(PDO::FETCH_ASSOC);
	});
	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params) use ($db) {
		$statement = $db->prepare($sql);
		$statement->execute($params);

		return $statement->fetchColumn();
	});
	$devices = [
		'description' => ['vendor-scope-hpe' => [1, 'HPE Comware Platform Software'], 'vendor-scope-arista' => [3, 'Arista Networks EOS']],
		'hostname'    => ['vendor-scope-cisco.example.com' => [2, 'Cisco IOS Software']]
	];
	test_override('db_fetch_assoc_prepared', function ($sql, $params) use ($devices) {
		$column = str_contains($sql, 'WHERE h.description') ? 'description' : 'hostname';
		$rows   = [];

		foreach ($params as $name) {
			if (isset($devices[$column][$name])) {
				$rows[] = ['id' => $devices[$column][$name][0], 'name' => $name, 'snmp_sysDescr' => $devices[$column][$name][1], 'template' => ''];
			}
		}

		return $rows;
	});

	$messages = [
		'hpe'      => 'Event|4701|LOG_INFO|AMM|1/1|Port 1/1/1 is up',
		'cisco'    => 'Port 4701 changed state',
		'generic'  => 'GENERIC_CODE raised',
		'unknown'  => 'Port 4701 changed state',
		'unk_word' => '%LINK-3-UPDOWN: Interface Gi0/1, changed state to down',
		'cisco_id' => '%LINK-3-UPDOWN: Interface Gi0/1, changed state to down',
		'arista'   => '%LINK-3-UPDOWN: Interface Ethernet1, changed state to down'
	];
	$hosts = [
		'hpe'      => 'vendor-scope-hpe',
		'cisco'    => 'vendor-scope-cisco.example.com',
		'generic'  => 'vendor-scope-cisco.example.com',
		'unknown'  => 'vendor-scope-not-in-cacti',
		'unk_word' => 'vendor-scope-not-in-cacti',
		'cisco_id' => 'vendor-scope-hpe',
		'arista'   => 'vendor-scope-arista'
	];
	// A recognised vendor without records (Arista here) is not scoped, so it keeps
	// matching other vendors' words; unknown senders never match vendor numbers.
	$expected = ['hpe' => true, 'cisco' => false, 'generic' => true, 'unknown' => false, 'unk_word' => true, 'cisco_id' => false, 'arista' => true];

	expect(syslog_recommendations_for_messages($messages, $hosts))->toBe($expected);

	foreach ($messages as $key => $message) {
		expect(syslog_recommendations_lookup($message, 3, $hosts[$key]) !== [])->toBe($expected[$key]);
	}

	expect(array_column(syslog_recommendations_lookup('Port 4701 changed state', 3, 'vendor-scope-hpe'), 'vendor'))->toBe(['HPE']);
});

it('matches a forwarded systemd MESSAGE_ID from a Linux host against the Linux catalogue', function () {
	$records = syslog_recommendations_parse(syslog_recommendations_read_file(dirname(__DIR__, 2) . '/docs/linux.json.gz'))['records'];
	$db      = new PDO('sqlite::memory:');
	$db->exec('CREATE TABLE syslog_recommendations (identifier TEXT, vendor TEXT, component TEXT,
		severity INTEGER, message TEXT, explanation TEXT, recommended_action TEXT, reference TEXT,
		id INTEGER PRIMARY KEY, regex TEXT NOT NULL DEFAULT \'\', program TEXT NOT NULL DEFAULT \'\')');
	$insert = $db->prepare('INSERT INTO syslog_recommendations (identifier, vendor, component, severity, message, explanation, recommended_action, reference)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?)');

	foreach ($records as $record) {
		$insert->execute([$record['identifier'], $record['vendor'], $record['component'], $record['severity'],
			$record['message'], $record['explanation'], $record['recommended_action'], $record['reference']]);
	}
	$insert->execute(['%LINK-3-UPDOWN', 'Cisco', '', null, '', 'A link changed state.', '', '']);

	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) use ($db) {
		$statement = $db->prepare(str_replace('CHAR_LENGTH(', 'LENGTH(', $sql));
		$statement->execute($params);

		return $statement->fetchAll(PDO::FETCH_ASSOC);
	});
	test_override('syslog_db_fetch_cell_prepared', function ($sql, $params) use ($db) {
		$statement = $db->prepare($sql);
		$statement->execute($params);

		return $statement->fetchColumn();
	});
	test_override('db_fetch_assoc_prepared', function ($sql, $params) {
		return str_contains($sql, 'WHERE h.description') && in_array('linux-catalogue-web01', $params, true)
			? [['id' => 1, 'name' => 'linux-catalogue-web01', 'snmp_sysDescr' => 'Linux web01 6.1.0 #1 SMP x86_64', 'template' => '']]
			: [];
	});

	// The forwarder template appends the journal field as MESSAGE_ID=<id>.
	$failed = 'Failed to start nginx.service - A high performance web server. MESSAGE_ID=be02cf6855d2428ba40df7e9d022f03d';
	$match  = syslog_recommendations_lookup($failed, 3, 'linux-catalogue-web01');

	expect(array_column($match, 'identifier'))->toBe(['be02cf6855d2428ba40df7e9d022f03d'])
		->and($match[0]['vendor'])->toBe('Linux')
		->and($match[0]['message'])->toBe('A start job for unit @UNIT@ has failed')
		->and(syslog_recommendations_lookup($failed, 3, 'linux-catalogue-unknown'))->toHaveCount(1)
		->and(syslog_recommendations_lookup('%LINK-3-UPDOWN: Interface eth0 down', 3, 'linux-catalogue-web01'))->toBe([]);
});

it('resolves host vendors across case, numeric names and ambiguous device matches', function () {
	// Rows as a case-insensitive Cacti database returns them for the requested names.
	test_override('db_fetch_assoc_prepared', function ($sql, $params) {
		$rows = str_contains($sql, 'WHERE h.description')
			? [
				['id' => 11, 'name' => 'Case-Edge-SW01', 'snmp_sysDescr' => 'Arista Networks EOS', 'template' => ''],
				['id' => 12, 'name' => '4242', 'snmp_sysDescr' => 'Huawei Versatile Routing Platform', 'template' => ''],
				['id' => 13, 'name' => 'shared-name', 'snmp_sysDescr' => 'Cisco IOS Software', 'template' => ''],
				['id' => 15, 'name' => 'same-vendor', 'snmp_sysDescr' => 'Juniper Networks JUNOS', 'template' => ''],
				['id' => 17, 'name' => 'partly-known', 'snmp_sysDescr' => 'Nokia 7750 SR', 'template' => '']
			]
			: [
				['id' => 14, 'name' => 'SHARED-NAME', 'snmp_sysDescr' => 'HPE Comware Platform Software', 'template' => ''],
				['id' => 15, 'name' => 'same-vendor', 'snmp_sysDescr' => 'Juniper Networks JUNOS', 'template' => ''],
				['id' => 16, 'name' => 'same-vendor', 'snmp_sysDescr' => 'Juniper Networks JUNOS', 'template' => ''],
				['id' => 18, 'name' => 'partly-known', 'snmp_sysDescr' => 'Generic SNMP agent', 'template' => '']
			];

		return array_values(array_filter($rows, static fn ($row) => in_array(strtolower($row['name']), array_map('strtolower', $params), true)));
	});

	expect(syslog_recommendation_host_vendors(['case-edge-sw01', '4242', 'shared-name', 'same-vendor', 'partly-known', '7']))
		->toBe(['case-edge-sw01' => 'Arista', '4242' => 'Huawei', 'shared-name' => '', 'same-vendor' => 'Juniper', 'partly-known' => '', '7' => ''])
		->and(syslog_recommendation_host_vendors(['4242', '7']))->toBe(['4242' => 'Huawei', '7' => '']);
});

it('passes each displayed row host to the recommendation check on both log tabs', function () {
	$seen = [];
	test_override('db_fetch_assoc_prepared', function ($sql, $params) use (&$seen) {
		$seen = array_merge($seen, $params);

		return [];
	});
	test_override('syslog_db_fetch_assoc_prepared', static fn ($sql, $params) => array_map(static fn ($id) => ['identifier' => $id], $params));

	$stored = [
		'a' => ['host_id' => 5, 'message' => 'STORED_CODE one'],
		'b' => ['host_id' => 9, 'message' => 'plain text']
	];
	$alerts = [
		'c' => ['host' => 'row-host-alert', 'logmsg' => 'ALERT_CODE two', 'message' => 'not this column']
	];

	expect(syslog_recommendations_for_rows($stored, 'syslog', [5 => 'row-host-stored']))->toBe(['a' => true, 'b' => true])
		->and(syslog_recommendations_for_rows($alerts, 'alerts'))->toBe(['c' => true])
		->and($seen)->toContain('row-host-stored')->toContain('row-host-alert')->not->toContain('not this column');
});

it('does not query for an empty page and loads patterns once for messages without candidates', function () {
	test_override('syslog_db_fetch_assoc_prepared', static function () {
		throw new RuntimeException('Unexpected recommendation query');
	});

	expect(syslog_recommendations_for_messages([]))->toBe([]);

	$queries = [];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql) use (&$queries) {
		$queries[] = $sql;

		return [];
	});

	expect(syslog_recommendations_for_messages(['', ' - : , ', '...']))->toBe([false, false, false])
		->and($queries)->toHaveCount(1)
		->and($queries[0])->toContain('WHERE regex > ?');
});

it('bounds shared lookup batches instead of querying once per row', function () {
	$queries = [];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) use (&$queries) {
		$queries[] = $params;

		return array_map(static fn ($identifier) => ['identifier' => $identifier], $params);
	});
	$messages = array_map(static fn ($id) => 'EVENT_' . $id, range(1, 501));

	expect(syslog_recommendations_for_messages($messages))->toBe(array_fill(0, 501, true))
		->and($queries)->toHaveCount(2)
		->and($queries[0])->toHaveCount(500)
		->and($queries[1])->toBe(['EVENT_501']);
});

it('surfaces a failed availability query instead of presenting partial results', function () {
	$errors = [];
	$queries = 0;
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) use (&$queries) {
		$queries++;

		return $queries === 1 ? array_map(static fn ($identifier) => ['identifier' => $identifier], $params) : false;
	});
	test_override('raise_message', function ($id, $message, $level) use (&$errors) {
		$errors[] = [$message, $level];
	});

	$messages = array_map(static fn ($id) => 'EVENT_' . $id, range(1, 1001));

	expect(syslog_recommendations_for_messages($messages))->toBe(array_fill(0, 1001, false))
		->and($queries)->toBe(2)
		->and($errors)->toBe([['Recommendations could not be loaded.', MESSAGE_LEVEL_ERROR]]);
});

it('renders an accessible static lightbulb only for matching messages', function () {
	$html = syslog_recommendation_indicator(true);

	expect(syslog_recommendation_indicator(false))->toBe('')
		->and($html)->toContain('fa-lightbulb', 'role="img"', 'aria-label="Recommendation available - click the message for details"')
		->not->toContain('title=')
		->not->toContain('onclick')
		->not->toContain('data-action');
});

/**
 * An in-memory recommendations table with the plugin's columns, wired to the
 * syslog and Cacti database stubs. $devices maps a Cacti device description to
 * its sysDescr, for vendor recognition.
 */
function recommendation_pattern_db(array $records, array $devices = []): PDO {
	$db = new PDO('sqlite::memory:');
	$db->exec("CREATE TABLE syslog_recommendations (id INTEGER PRIMARY KEY, identifier TEXT, vendor TEXT, component TEXT,
		severity INTEGER, message TEXT, explanation TEXT, recommended_action TEXT, reference TEXT,
		regex TEXT NOT NULL DEFAULT '', program TEXT NOT NULL DEFAULT '')");
	$insert = $db->prepare('INSERT INTO syslog_recommendations (identifier, vendor, message, explanation, regex, program) VALUES (?, ?, ?, ?, ?, ?)');

	foreach ($records as $record) {
		$insert->execute([$record[0], $record[1], $record[4] ?? '', $record[5] ?? 'Explained.', $record[2] ?? '', $record[3] ?? '']);
	}

	foreach (['syslog_db_fetch_assoc_prepared', 'syslog_db_fetch_cell_prepared'] as $function) {
		test_override($function, function ($sql, $params) use ($db, $function) {
			$statement = $db->prepare(str_replace('CHAR_LENGTH(', 'LENGTH(', $sql));
			$statement->execute($params);

			return $function === 'syslog_db_fetch_cell_prepared' ? $statement->fetchColumn() : $statement->fetchAll(PDO::FETCH_ASSOC);
		});
	}

	test_override('db_fetch_assoc_prepared', function ($sql, $params) use ($devices) {
		$rows = [];

		if (str_contains($sql, 'WHERE h.description')) {
			foreach ($params as $name) {
				if (isset($devices[$name])) {
					$rows[] = ['id' => count($rows) + 1, 'name' => $name, 'snmp_sysDescr' => $devices[$name], 'template' => ''];
				}
			}
		}

		return $rows;
	});

	return $db;
}

it('accepts a pattern with an optional program and rejects unusable ones, saying why', function (array $fields, ?string $reason) {
	$why    = null;
	$record = syslog_recommendation_normalize(array_merge(['identifier' => 'wazuh-5710', 'explanation' => 'Explained.'], $fields), $why);

	if ($reason === null) {
		expect($record)->toMatchArray($fields)->and($why)->toBeNull();
	} else {
		expect($record)->toBeNull()->and($why)->toContain($reason);
	}
})->with([
	'pattern and program'   => [['regex' => 'Failed password for (invalid user )?\S+ from', 'program' => 'sshd'], null],
	'program wildcards'     => [['regex' => 'x', 'program' => '*postfix*'], null],
	'inner wildcard'        => [['regex' => 'x', 'program' => 'post*fix'], 'wildcard at its start or end'],
	'pattern only'          => [['regex' => '(?i)out of memory'], null],
	'surrounding spaces'    => [['regex' => ' CE '], null],
	'invalid pattern'       => [['regex' => 'Failed (password'], 'not a valid regular expression'],
	'matches empty message' => [['regex' => 'error|'], 'matches an empty message'],
	'line break'            => [['regex' => "a\nb"], 'control characters'],
	'too long'              => [['regex' => str_repeat('a', 1025)], 'longer than'],
	'program alone'         => [['program' => 'sshd'], 'only used together with a pattern'],
	'program with space'    => [['regex' => 'x', 'program' => 'my app'], 'contains spaces']
]);

it('exports pattern records with their pattern and program and imports them back unchanged', function () {
	$row    = array_merge(recommendation_sample(['identifier' => 'wazuh-5710']), ['id' => 1, 'regex' => 'Failed password', 'program' => 'sshd']);
	$plain  = array_merge(recommendation_sample(), ['id' => 2, 'regex' => '', 'program' => '']);
	$parsed = syslog_recommendations_parse((string) json_encode([syslog_recommendation_export_record($row), syslog_recommendation_export_record($plain)]));

	expect($parsed['records'][0])->toMatchArray(['regex' => 'Failed password', 'program' => 'sshd'])
		->and($parsed['records'][1])->not->toHaveKeys(['regex', 'program'])
		->and(syslog_recommendation_can_match($parsed['records'][0]))->toBeTrue();
});

it('matches pattern records by program and sender vendor, after identifier matches', function () {
	recommendation_pattern_db([
		['%LINK-3-UPDOWN', 'Cisco'],
		['wazuh-5710', 'Linux', 'Failed password for invalid user', 'sshd'],
		['generic-oom', '', '(?i)out of memory']
	], [
		'pattern-linux01'  => 'Linux linux01 6.1.0 #1 SMP x86_64',
		'pattern-cisco01'  => 'Cisco IOS Software, C2960 Software'
	]);

	$ssh = 'Failed password for invalid user admin from 192.0.2.1 port 22 ssh2';

	expect(array_column(syslog_recommendations_lookup($ssh, 3, 'pattern-linux01', 'sshd'), 'identifier'))->toBe(['wazuh-5710'])
		->and(syslog_recommendations_lookup($ssh, 3, 'pattern-linux01', 'cron'))->toBe([])
		->and(array_column(syslog_recommendations_lookup($ssh, 3, 'not-a-cacti-device', 'SSHD'), 'identifier'))->toBe(['wazuh-5710'])
		->and(syslog_recommendations_lookup($ssh, 3, 'pattern-cisco01', 'sshd'))->toBe([])
		->and(syslog_recommendations_lookup('wazuh-5710 appears as a word', 3, 'pattern-linux01', 'cron'))->toBe([])
		->and(array_column(syslog_recommendations_lookup('%LINK-3-UPDOWN: Out of memory', 3, 'pattern-cisco01'), 'identifier'))
		->toBe(['%LINK-3-UPDOWN', 'generic-oom']);

	$messages = ['ssh' => $ssh, 'cron' => $ssh, 'cisco' => $ssh, 'oom' => 'kernel: Out of memory: Killed process 42'];
	$hosts    = ['ssh' => 'pattern-linux01', 'cron' => 'pattern-linux01', 'cisco' => 'pattern-cisco01', 'oom' => 'pattern-cisco01'];
	$programs = ['ssh' => 'sshd', 'cron' => 'cron', 'cisco' => 'sshd', 'oom' => 'kernel'];

	expect(syslog_recommendations_for_messages($messages, $hosts, $programs))
		->toBe(['ssh' => true, 'cron' => false, 'cisco' => false, 'oom' => true]);
});

it('lists a recommendation split into several patterns once, but keeps records without a message apart', function () {
	recommendation_pattern_db([
		['rule-a', 'Linux', 'Failed password', 'sshd', 'Same advice'],
		['rule-a-2', 'Linux', 'Failed', '', 'Same advice'],
		['rule-b', 'Linux', 'password', '', 'Other advice'],
		['plain-1', '', 'Failed'],
		['plain-2', '', 'Failed']
	]);

	expect(array_column(syslog_recommendations_lookup('Failed password for root', 5, '', 'sshd'), 'identifier'))
		->toBe(['rule-a', 'rule-b', 'plain-1', 'plain-2'])
		->and(array_column(syslog_recommendations_lookup('Failed password for root', 5, '', 'cron'), 'identifier'))
		->toBe(['rule-a-2', 'rule-b', 'plain-1', 'plain-2']);
});

it('treats a pattern that exhausts its backtracking budget as no match and restores the limit', function () {
	recommendation_pattern_db([['catastrophic', '', '^(a+)+$']]);
	$limit = ini_get('pcre.backtrack_limit');

	expect(syslog_recommendations_for_messages(['row' => str_repeat('a', 40) . 'b']))->toBe(['row' => false])
		->and(syslog_recommendations_for_messages(['row' => 'aaaa']))->toBe(['row' => true])
		->and(ini_get('pcre.backtrack_limit'))->toBe($limit);
});

it('surfaces a failed pattern load instead of reporting no pattern matches', function () {
	$errors = [];
	test_override('syslog_db_fetch_assoc_prepared', function ($sql, $params) {
		return str_contains($sql, 'regex > ?') ? false : [];
	});
	test_override('raise_message', function ($id, $message, $level) use (&$errors) {
		$errors[] = [$message, $level];
	});

	expect(syslog_recommendations_for_messages(['a' => 'Failed password', 'b' => 'Out of memory']))->toBe(['a' => false, 'b' => false])
		->and($errors)->toBe([['Recommendations could not be loaded.', MESSAGE_LEVEL_ERROR]]);
});

it('stops pattern checks for a page once the evaluation budget is used', function () {
	$records = array_map(static fn ($id) => ['p' . $id, '', 'zzz' . $id . 'zzz'], range(1, SYSLOG_RECOMMENDATIONS_MAX_PATTERNS - 1));
	recommendation_pattern_db(array_merge($records, [['needle', '', 'needle']]));

	$per_message = intdiv(SYSLOG_RECOMMENDATIONS_MAX_PATTERN_CHECKS, SYSLOG_RECOMMENDATIONS_MAX_PATTERNS);
	$messages    = ['first' => 'a needle'];

	foreach (range(2, $per_message) as $id) {
		$messages['m' . $id] = 'message ' . $id;
	}

	$messages['late'] = 'another needle';
	$flags            = syslog_recommendations_for_messages($messages);
	$checks           = 1;

	expect($flags['first'])->toBeTrue()
		->and($flags['late'])->toBeFalse()
		->and(syslog_recommendation_pattern_ids('a needle', '', '', 1, $checks))->toBe([])
		->and($checks)->toBe(0)
		->and(syslog_recommendation_pattern_ids('a needle', '', '', 1))->toBe([SYSLOG_RECOMMENDATIONS_MAX_PATTERNS]);
});

it('matches program wildcards at the start or end of the program, ignoring case', function (string $wanted, string $program, bool $matches) {
	expect(syslog_recommendation_program_matches(strtolower($wanted), strtolower($program)))->toBe($matches);
})->with([
	'exact'            => ['sshd', 'SSHD', true],
	'exact only'       => ['sshd', 'sshd-session', false],
	'prefix'           => ['postfix*', 'postfix/smtpd', true],
	'prefix mismatch'  => ['postfix*', 'xpostfix', false],
	'suffix'           => ['*/smtpd', 'postfix/smtpd', true],
	'contains'         => ['*systemd*', 'systemd-logind', true],
	'contains absent'  => ['*systemd*', 'cron', false]
]);

it('resolves row programs from the row or its program id for pattern checks', function () {
	$db = recommendation_pattern_db([['wazuh-5710', '', 'Failed password', 'sshd']]);
	$db->exec('CREATE TABLE syslog_programs (program_id INTEGER, program TEXT)');
	$db->exec("INSERT INTO syslog_programs VALUES (7, 'sshd'), (8, 'cron')");

	$rows = [
		'id'    => ['message' => 'Failed password for root', 'host_id' => 1, 'program_id' => 7],
		'other' => ['message' => 'Failed password for root', 'host_id' => 1, 'program_id' => 8],
		'named' => ['logmsg' => 'Failed password for root', 'host' => 'h', 'program' => 'sshd', 'program_id' => 8]
	];

	expect(syslog_recommendation_program_names($rows))->toBe([7 => 'sshd', 8 => 'cron'])
		->and(syslog_recommendation_program_names([['program' => 'sshd', 'program_id' => 7], ['program_id' => '']]))->toBe([])
		->and(syslog_recommendations_for_rows(array_slice($rows, 0, 2), 'syslog', [], syslog_recommendation_program_names($rows)))
		->toBe(['id' => true, 'other' => false])
		->and(syslog_recommendations_for_rows(['named' => $rows['named']], 'alert'))->toBe(['named' => true]);
});

it('saves a pattern and program from the edit form and refuses an invalid pattern without writing', function () {
	syslog_load_plugin_source('includes/functions.php');

	if (!function_exists('recommendation_require_post')) {
		function recommendation_require_post(): void {}
	}

	$save     = syslog_test_extract_function('syslog_recommendations.php', 'recommendation_save');
	$writes   = [];
	$messages = [];
	test_override('syslog_db_fetch_cell_prepared', static fn () => '');
	test_override('syslog_db_execute_prepared', function ($sql, $params) use (&$writes) {
		$writes[] = [$sql, $params];

		return true;
	});
	test_override('raise_message', function ($id, $text = '') use (&$messages) {
		$messages[] = [$id, $text];
	});

	$GLOBALS['request'] = ['id' => '0', 'save_component_recommendation' => '1', 'vendor' => 'Linux', 'identifier' => 'wazuh-5710',
		'explanation' => 'Explained.', 'regex' => 'Failed password', 'program' => 'sshd'];
	$save();

	expect($writes)->toHaveCount(1)
		->and($writes[0][0])->toContain('regex, program')
		->and(array_slice($writes[0][1], -2))->toBe(['Failed password', 'sshd'])
		->and(array_column($messages, 0))->toBe([1]);

	$writes   = [];
	$messages = [];
	$GLOBALS['request']['regex'] = 'Failed (password';
	$save();

	expect($writes)->toBe([])
		->and($messages[0][0])->toBe('syslog_recommendation_invalid')
		->and($messages[0][1])->toContain('a valid pattern');
});

it('matches real Linux service messages with the bundled Wazuh-derived catalogue', function (string $program, string $message, ?string $expected) {
	$records = syslog_recommendations_parse(syslog_recommendations_read_file(dirname(__DIR__, 2) . '/docs/linux-wazuh.json.gz'))['records'];

	recommendation_pattern_db(array_map(static fn (array $r): array => [$r['identifier'], $r['vendor'], $r['regex'] ?? '', $r['program'] ?? '', $r['message'], $r['explanation']], $records));

	$found = array_column(syslog_recommendations_lookup($message, 3, '', $program), 'identifier');
	$rules = array_map(static fn (string $id): string => preg_replace('/^wazuh-(\d+).*$/', '$1', $id), $found);

	expect($rules)->toBe(array_values(array_unique($rules)));

	if ($expected === null) {
		expect($found)->toBe([]);
	} else {
		expect($found)->toContain($expected);
	}
})->with([
	'kernel OOM'             => ['kernel', 'Out of memory: Killed process 4242 (java) total-vm:8123456kB', 'wazuh-5108'],
	'sshd-session bad user'  => ['sshd-session', 'Invalid user admin from 192.0.2.1 port 52122', 'wazuh-5710'],
	'sshd root password'     => ['sshd', 'Failed password for root from 192.0.2.1 port 52122 ssh2', 'wazuh-5760'],
	'apache segfault'        => ['apache2', '[notice] child pid 4242 exit signal Segmentation fault (11)', 'wazuh-30104'],
	'postfix/smtpd DNS'      => ['postfix/smtpd', 'warning: hostname mail.example does not resolve to address 192.0.2.1', 'wazuh-3398'],
	'other program'          => ['cron', 'Invalid user admin from 192.0.2.1 port 52122', null],
	'ordinary link message'  => ['NetworkManager', '<info>  [1733243200.1234] device (eth0): carrier: link connected', null]
]);

it('ships every catalogue with a .license file that matches its licensing fields', function () {
	$files = glob(dirname(__DIR__, 2) . '/docs/*.json.gz');

	expect($files)->not->toBeEmpty();

	foreach ($files as $file) {
		$document = json_decode((string) gzdecode((string) file_get_contents($file)), true);
		$license  = @file_get_contents($file . '.license');

		expect($license)->toBeString(basename($file) . ' has no .license file')
			->and($document)->toHaveKeys(['copyright', 'license', 'license_url', 'source'])
			->and($license)->toBe('SPDX-FileCopyrightText: ' . $document['copyright'] . "\nSPDX-License-Identifier: " . $document['license'] . "\n");
	}
});

/**
 * Load catalogue records into an in-memory table with their recommended actions.
 *
 * @param list<array<string, mixed>> $records Parsed catalogue records, in import order.
 */
function recommendation_catalogue_db(array $records): void {
	$db = recommendation_pattern_db([]);
	$insert = $db->prepare('INSERT INTO syslog_recommendations (identifier, vendor, explanation, recommended_action, regex, program) VALUES (?, ?, ?, ?, ?, ?)');

	foreach ($records as $r) {
		$insert->execute([$r['identifier'], $r['vendor'], $r['explanation'], $r['recommended_action'], $r['regex'] ?? '', $r['program'] ?? '']);
	}
}

it('finds each curated Linux recommendation first for every sample message in its source', function () {
	$root    = dirname(__DIR__, 2);
	$source  = json_decode((string) file_get_contents($root . '/contrib/recommendations/linux-curated.json'), true);
	$records = syslog_recommendations_parse(syslog_recommendations_read_file($root . '/docs/linux-curated.json.gz'))['records'];
	$built   = array_map(static fn (array $r): array => array_diff_key($r, ['samples' => true, 'non_matches' => true]), $source['recommendations']);

	// The shipped file is the source without its test samples.
	expect(array_map(static fn (array $r): string => (string) json_encode($r), $records))
		->toBe(array_map(static fn (array $r): string => (string) json_encode(syslog_recommendation_normalize($r)), $built));

	recommendation_catalogue_db($records);
	$checked = 0;

	foreach ($source['recommendations'] as $record) {
		expect($record['recommended_action'])->not->toBe('')
			->and($record['samples'])->not->toBeEmpty();

		foreach ($record['samples'] as $sample) {
			$found = array_column(syslog_recommendations_lookup($sample['message'], 3, '', $sample['program']), 'identifier');

			expect($found[0] ?? null)->toBe($record['identifier'], $sample['message']);
			$checked++;
		}

		foreach ($record['non_matches'] ?? [] as $sample) {
			$found = array_column(syslog_recommendations_lookup($sample['message'], 3, '', $sample['program']), 'identifier');

			expect($found)->not->toContain($record['identifier'], $sample['message']);
			$checked++;
		}
	}

	expect($checked)->toBeGreaterThan(90);
});

it('keeps a matching record whose only difference from an earlier one is its recommended action', function () {
	$db     = recommendation_pattern_db([]);
	$insert = $db->prepare('INSERT INTO syslog_recommendations (identifier, vendor, message, explanation, recommended_action, regex, program) VALUES (?, ?, ?, ?, ?, ?, ?)');

	$insert->execute(['plain', 'Linux', 'Disk failed', 'The disk failed.', '', 'disk failed', '']);
	$insert->execute(['actioned', 'Linux', 'Disk failed', 'The disk failed.', 'Replace the disk.', 'disk failed', '']);

	expect(array_column(syslog_recommendations_lookup('sda: disk failed', 3), 'identifier'))->toBe(['actioned', 'plain']);
});

it('shows a curated recommendation with an action before a description-only one imported earlier', function () {
	$root = dirname(__DIR__, 2);
	$read = static fn (string $file): array => syslog_recommendations_parse(syslog_recommendations_read_file($root . '/docs/' . $file))['records'];

	recommendation_catalogue_db([...$read('linux-wazuh.json.gz'), ...$read('linux-curated.json.gz')]);

	$found = syslog_recommendations_lookup('Out of memory: Killed process 4242 (java) total-vm:8123456kB', 3, '', 'kernel');

	expect($found[0]['identifier'])->toBe('linux-oom-kill')
		->and(array_column($found, 'identifier'))->toContain('wazuh-5108')
		->and($found[0]['recommended_action'])->not->toBe('');
});
