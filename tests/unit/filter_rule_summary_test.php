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

beforeEach(function () {
	syslog_test_reset_globals();
});

afterEach(function () {
	syslog_test_reset_globals();
});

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

function filter_rule_summary_capture_cell(?array &$cell): void {
	test_override('form_selectable_cell', function (...$args) use (&$cell) {
		$cell = $args;

		return false;
	});
	test_override('read_config_option', fn ($name) => $name === 'max_title_length' ? 40 : '');
}

it('prints a trimmed, escaped filter cell whose hover renders values as text', function () {
	syslog_load_plugin_source('includes/functions.php');
	filter_rule_summary_priorities();
	$cell     = null;
	$document = filter_rule_summary_document();
	filter_rule_summary_capture_cell($cell);

	syslog_rule_search_cell(['type' => 'filter', 'message' => $document, 'id' => 5]);
	[$contents, $id, , , $title] = $cell;

	expect($id)->toBe(5);
	expect($contents)->toBe(html_escape(title_trim(syslog_filter_rule_display($document)['summary'], 40)));
	expect($contents)->not->toMatch('/&[a-z]*\.\.\./');

	// Core strips raw quotes from the title; the browser decodes the attribute once, then the tooltip renders it as HTML.
	expect($title)->not->toContain('"')->not->toContain("'")->not->toContain('<');
	$tooltip_html = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	expect(strip_tags($tooltip_html, '<br>'))->toBe($tooltip_html);
	$rendered = explode("\n", html_entity_decode(str_replace('<br>', "\n", $tooltip_html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	expect($rendered)->toContain(str_repeat("\u{00a0}", 4) . 'Message contains "link "down" <b>"')
		->toContain(str_repeat("\u{00a0}", 4) . 'OR NOT Priority = debug (7)')
		->toContain('OR NOT (');
});

it('leaves non-filter rules unformatted, with the full text on hover only when trimmed', function () {
	syslog_load_plugin_source('includes/functions.php');
	$cell     = null;
	$document = filter_rule_summary_document();
	filter_rule_summary_capture_cell($cell);

	syslog_rule_search_cell(['type' => 'sql', 'message' => $document, 'id' => 6]);

	expect($cell[0])->toBe(html_escape(title_trim($document, 40)));
	$tooltip_html = html_entity_decode($cell[4], ENT_QUOTES | ENT_HTML5, 'UTF-8');
	expect(strip_tags($tooltip_html))->toBe($tooltip_html);
	expect(html_entity_decode($tooltip_html, ENT_QUOTES | ENT_HTML5, 'UTF-8'))->toBe($document);

	syslog_rule_search_cell(['type' => 'messagec', 'message' => 'link down', 'id' => 7]);

	expect($cell[0])->toBe('link down');
	expect($cell[4])->toBe('');
});

it('falls back to the raw text for malformed condition shapes without warnings', function () {
	syslog_load_plugin_source('includes/functions.php');
	$leaf = ['join' => 'AND', 'negative' => false, 'field' => 'host', 'operator' => '=', 'value' => 'a'];

	foreach ([['operator' => ['=']], ['field' => ['host']], ['value' => ['a']], ['value' => null]] as $bad) {
		$json = json_encode(['version' => 1, 'conditions' => [array_merge($leaf, $bad)]]);
		expect(syslog_filter_rule_display($json))->toBe(['summary' => $json, 'hover' => '']);
	}

	$json = json_encode(['version' => 1, 'conditions' => [$leaf, array_merge($leaf, ['join' => ['OR'], 'value' => 'b'])]]);
	expect(syslog_filter_rule_display($json)['summary'])->toBe('Host = "a" AND Host = "b"');
});

it('uses an html_escape stub that matches Cacti core', function () {
	expect(html_escape('&amp; <b> \' `'))->toBe('&amp; &lt;b&gt; &apos; &#96;');
});

it('labels facility conditions with the facility name', function () {
	syslog_load_plugin_source('includes/functions.php');
	test_override('syslog_db_fetch_assoc', fn ($sql) => str_contains($sql, 'syslog_facilities') ? [['id' => '3', 'name' => 'daemon']] : []);
	$json = json_encode(['version' => 1, 'conditions' => [
		['join' => 'AND', 'negative' => false, 'field' => 'facility_id', 'operator' => '!=', 'value' => '3']]]);

	expect(syslog_filter_rule_display($json)['summary'])->toBe('Facility != daemon (3)');
});
