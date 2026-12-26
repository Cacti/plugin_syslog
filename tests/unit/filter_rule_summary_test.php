<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Forum t=64917: Filter Builder rules showed raw JSON in the Alerts list and a
 * flat "A; B; C" list (no AND/OR or grouping) in the Removal and Reports lists.
 */

function filter_rule_summary_document(): string {
	return json_encode(['version' => 1, 'conditions' => [
		['join' => 'AND', 'negative' => false, 'field' => 'host', 'operator' => '=', 'value' => 'core-sw1'],
		['join' => 'AND', 'negative' => false, 'rows' => [
			['join' => 'AND', 'negative' => false, 'field' => 'message', 'operator' => 'contains', 'value' => 'link "down" <b>'],
			['join' => 'OR', 'negative' => true, 'field' => 'priority_id', 'operator' => '=', 'value' => '7'],
		]],
		['join' => 'OR', 'negative' => true, 'rows' => [
			['join' => 'AND', 'negative' => false, 'field' => 'program', 'operator' => 'begins', 'value' => 'ssh'],
		]],
	]]);
}

function filter_rule_summary_priorities(): void {
	test_override('syslog_db_fetch_assoc', function ($sql) {
		return str_contains($sql, 'syslog_priorities') ? [['id' => '7', 'name' => 'debug']] : [];
	});
}

it('renders a one-line summary with connectors, groups and names', function () {
	syslog_load_plugin_source('includes/functions.php');
	filter_rule_summary_priorities();
	$document = filter_rule_summary_document();

	expect(syslog_filter_rule_display($document)['summary'])->toBe(
		'Host = "core-sw1" AND (Message contains "link "down" <b>" OR NOT Priority = debug (7)) OR NOT (Program begins with "ssh")');
	expect(syslog_filter_rule_summary($document))->toBe(syslog_filter_rule_display($document)['summary']);
});

it('renders an indented, escaped hover', function () {
	syslog_load_plugin_source('includes/functions.php');
	filter_rule_summary_priorities();
	$n = '&nbsp;&nbsp;&nbsp;&nbsp;';

	expect(syslog_filter_rule_display(filter_rule_summary_document())['hover'])->toBe(
		'Host = &quot;core-sw1&quot;<br>AND (<br>' .
		$n . 'Message contains &quot;link &quot;down&quot; &lt;b&gt;&quot;<br>' .
		$n . 'OR NOT Priority = debug (7)<br>)<br>OR NOT (<br>' .
		$n . 'Program begins with &quot;ssh&quot;<br>)');
});

it('falls back to the number for an unknown facility or priority', function () {
	syslog_load_plugin_source('includes/functions.php');
	test_override('syslog_db_fetch_assoc', fn () => []);
	$json = json_encode(['version' => 1, 'conditions' => [
		['join' => 'AND', 'negative' => false, 'field' => 'priority_id', 'operator' => '=', 'value' => '99']]]);

	expect(syslog_filter_rule_display($json)['summary'])->toBe('Priority = 99');
});

it('passes non-filter text through with no hover', function () {
	syslog_load_plugin_source('includes/functions.php');

	foreach (['plain match', '', '{"version":1,"conditions":[]}', '{not json', '[1,2]'] as $text) {
		expect(syslog_filter_rule_display($text))->toBe(['summary' => $text, 'hover' => '']);
	}
});
