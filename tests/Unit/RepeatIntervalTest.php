<?php

it('builds integer re-alert choices without lossy float key warnings', function ($interval) {
	if (!function_exists('get_repeat_array')) {
		$source = plugin_test_read_source('syslog_alerts.php');
		$start = strpos($source, 'function get_repeat_array()');
		$end = strpos($source, "\n/**", $start);
		eval(substr($source, $start, $end - $start));
	}

	test_override('read_config_option', fn ($name) => $name === 'poller_interval' ? $interval : '');
	$options = get_repeat_array();
	$multiplier = 300 / ($interval > 0 ? $interval : 300);

	expect($options[0])->toBe('Not Set')
		->and($options[(int) ($multiplier * 2)])->toBe('10 Minutes')
		->and($options[(int) ($multiplier * 9)])->toBe('45 Minutes')
		->and($options)->not->toHaveKey((int) ($multiplier * 8))
		->and(array_filter(array_keys($options), fn ($key) => !is_int($key)))->toBeEmpty();
})->with([0, 60, 120, 300]);

it('moves rules saved with the old 40 minute "45 Minutes" value during upgrade', function () {
	$check_upgrade = substr(plugin_test_read_source('setup.php'), strpos(plugin_test_read_source('setup.php'), 'function syslog_check_upgrade'));

	expect($check_upgrade)->toContain('UPDATE syslog_alert SET repeat_alert = ? WHERE repeat_alert = ?')
		->toContain('[(int) ($steps_per_5_min * 9), (int) ($steps_per_5_min * 8)]');
});
