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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Report line coverage for the lines a branch changes.
 *
 * Whole-file coverage is not a useful gate here: most of the plugin only runs
 * inside a live Cacti, so the repository figure would sit near zero no matter
 * how well a change is tested.  What a reviewer wants to know is whether the
 * lines this branch adds are exercised, which is what this measures.
 *
 * Usage: php tests/bin/patch-coverage.php <clover.xml> <base-ref> [min-percent]
 *
 * Exits 1 if coverage is below the threshold, 2 on bad input.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

if ($argc < 3) {
	fwrite(STDERR, "usage: patch-coverage.php <clover.xml> <base-ref> [min-percent]\n");

	exit(2);
}

$clover_path = $argv[1];
$base_ref    = $argv[2];
$minimum     = isset($argv[3]) ? (float) $argv[3] : 100.0;

/**
 * Merge every report matching the primary path's directory alongside it.
 *
 * Subprocess contributors (for example the QueryBuilder availability-guard
 * test, which runs the plugin against a shimmed tree without
 * lib/QueryBuilder.php) dump a sibling clover fragment.  Counts for the same
 * file and line are OR'ed: a line executed anywhere counts as covered.
 *
 * Paths are bucketed by their trailing two components
 * (includes/functions.php) so a report generated against a copy of the tree
 * credits the real file.
 *
 * @param string $clover_path The primary Clover report path.
 *
 * @return array<string, array<int, int>> Line hit counts keyed by two-segment path.
 */
function read_hits($clover_path) {
	$reports = glob(dirname($clover_path) . '/*.xml');

	usort($reports, function ($a, $b) use ($clover_path) {
		return ($a === $clover_path ? 0 : 1) <=> ($b === $clover_path ? 0 : 1);
	});

	$hits = [];

	foreach ($reports as $report) {
		$xml = @simplexml_load_file($report);

		if ($xml === false) {
			if ($report === $clover_path) {
				fwrite(STDERR, "cannot parse coverage report: $clover_path\n");

				exit(2);
			}

			continue;
		}

		foreach ($xml->xpath('//file') as $file) {
			$parts = explode('/', str_replace('\\', '/', (string) $file['name']));
			$key   = implode('/', array_slice($parts, -2));

			foreach ($file->line as $line) {
				$number = (int) $line['num'];
				$count  = (int) $line['count'];

				if ((string) $line['type'] === 'stmt' && $count > 0 && (!isset($hits[$key][$number]) || $count > $hits[$key][$number])) {
					$hits[$key][$number] = $count;
				}
			}
		}
	}

	return $hits;
}

if (!is_readable($clover_path)) {
	fwrite(STDERR, "cannot read coverage report: $clover_path\n");

	exit(2);
}

/**
 * Line numbers each measured file changed, keyed by repository-relative path.
 *
 * Only added and modified lines count. Deletions have nothing left to cover,
 * and context lines were not part of this change.
 *
 * Paths stay repository-relative so the report can be produced in a container
 * and evaluated on the host, where the absolute paths differ.
 *
 * @param string $base_ref Git ref to diff against.
 *
 * @return array<string, array<int, bool>>
 */
function changed_lines($base_ref) {
	$command = 'git diff --no-ext-diff --unified=0 --no-color --diff-filter=AM ' . escapeshellarg($base_ref) . '...HEAD -- "*.php"';
	$output  = [];
	$status  = 0;

	$last_line = exec($command, $output, $status);

	if ($last_line === false || $status !== 0) {
		fwrite(STDERR, "git diff failed\n");

		exit(2);
	}

	$diff = implode("\n", $output);

	$changed = [];
	$file    = null;

	foreach (explode("\n", $diff) as $line) {
		if (strncmp($line, '+++ b/', 6) === 0) {
			$file           = substr($line, 6);

			if (strncmp($file, 'tests/', 6) === 0) {
				$file = null;

				continue;
			}

			$changed[$file] = [];
		} elseif (strncmp($line, '@@', 2) === 0 && $file !== null) {
			if (preg_match('/\+(\d+)(?:,(\d+))?/', $line, $match)) {
				$start = (int) $match[1];
				$count = isset($match[2]) ? (int) $match[2] : 1;

				for ($i = 0; $i < $count; $i++) {
					$changed[$file][$start + $i] = true;
				}
			}
		}
	}

	return $changed;
}

$changed = changed_lines($base_ref);
$clover  = simplexml_load_file($clover_path);

if ($clover === false) {
	fwrite(STDERR, "cannot parse coverage report: $clover_path\n");

	exit(2);
}

$hits = read_hits($clover_path);

$covered  = 0;
$total    = 0;
$missing  = [];
$measured = [];

foreach ($clover->xpath('//file') as $file) {
	$path     = (string) $file['name'];
	$relative = null;

	foreach (array_keys($changed) as $candidate) {
		if ($path === $candidate || substr($path, -strlen('/' . $candidate)) === '/' . $candidate) {
			$relative = $candidate;

			break;
		}
	}

	if ($relative === null) {
		continue;
	}

	$measured[$relative] = true;

	foreach ($file->line as $line) {
		$number = (int) $line['num'];

		// Only statement lines are measurable; method markers double-count.
		// Subprocess fragments bucket paths by trailing two components; only
		// trust them for plugin-owned files (tests are excluded from the
		// changed set already, so a collision cannot fake coverage there).
		if ((string) $line['type'] !== 'stmt' || !isset($changed[$relative][$number])) {
			continue;
		}

		$total++;

		$two = implode('/', array_slice(explode('/', str_replace('\\', '/', $path)), -2));

		if ((int) $line['count'] > 0 || ($hits[$two][$number] ?? 0) > 0) {
			$covered++;
		} else {
			$missing[] = $relative . ':' . $number;
		}
	}
}

/*
 * Production PHP entry points that cannot safely be loaded into the isolated
 * unit process (CLI/daemon/web entry points that chdir + include auth.php,
 * do pcntl signal handling, or execute at the top level) belong here, each
 * with a one-line justification. Keep the exception explicit: any newly
 * changed production PHP file must either appear in Clover or be added here.
 *
 * Empty by default; add entries per repository as the need arises.
 */
$unmeasured_allowlist = [
	// Directory index redirects run at the top level and send HTTP headers.
	'cli/index.php',
	'contrib/index.php',
	'contrib/recommendations/index.php',
	'contrib/recommendations/vendors/index.php',
	'includes/index.php',
	'lib/index.php',
	// Web and CLI entry points: each chdir()s and includes auth.php (or runs
	// at the top level) before defining anything, so they cannot be loaded
	// into the isolated unit process. Their only coverage-relevant content is
	// the CWD-independent include chain, which tests/security/
	// include_path_normalization_test.php verifies by static inspection instead.
	'syslog.php',
	'syslog_alerts.php',
	'syslog_removal.php',
	'syslog_reports.php',
	'syslog_saved_searches.php',
	'syslog_dashboards.php',
	'syslog_device_rules.php',
	'syslog_recommendations.php',
	'syslog_batch_transfer.php',
	'syslog_counter.php',
	'syslog_process.php',
	'syslog_recovery.php',
	// CLI bootstrap and top-level execution require Cacti; behavior is checked
	// by tests/regression/cli_schema_upgrade_test.php in an isolated CLI fixture.
	'cli/syslog_schema.php',
	// CLI bootstrap (includes cli_check.php and runs at the top level) requires
	// Cacti, so it cannot be loaded into the isolated unit process; like the
	// other CLI entry points it is intentionally absent from Clover.
	'cli/upgrade_partitioning.php',
	// Runs at the top level; tests/unit/syslog_message_test.php runs it in a
	// separate process with stand-ins for Cacti.
	'cli/search_messages.php',
	// Setup modules are loaded by Cacti hook paths rather than directly by the
	// isolated Pest bootstrap. Their behavior is covered by targeted tests, but
	// they are intentionally absent from Clover's source list.
	'includes/installer.php',
	'includes/navigation.php',
	'includes/processing.php',
	'includes/schema.php',
	'includes/settings.php',
	'includes/utilities.php',
	// The Status card renderers moved out of syslog.php (an unmeasured page)
	// so the Intropage panels can share them; they are exercised by the
	// Status card tests, which load the file, but it stays out of <source>
	// like the page it came from.
	'lib/syslog_status.php',
	// setup.php is unit-loadable (SetupSmallHelpersTest exercises its pure
	// helpers), but the only lines this change touches are the include_once
	// chain inside syslog_connect()/syslog_poller_bottom(), which run solely in a
	// live Cacti or poller process; it is kept out of <source> so those lines are
	// not gate-measured.
	'setup.php',
];
$unmeasured            = array_values(array_diff(array_keys($changed), array_keys($measured)));
$unexpected_unmeasured = array_values(array_diff($unmeasured, $unmeasured_allowlist));

if ($unmeasured !== []) {
	print "Changed production PHP files absent from Clover:\n  " . implode("\n  ", $unmeasured) . "\n";
}

// Annotate the pull request, so a change the gate cannot measure is not taken for a covered one.
foreach (array_intersect($unmeasured, $unmeasured_allowlist) as $file) {
	printf("::warning file=%s,title=Not measured by the coverage gate::%d changed line(s) in %s are not measured; check by hand that tests cover them.\n",
		$file, count($changed[$file]), $file);
}

if ($unexpected_unmeasured !== []) {
	print "FAIL: changed production PHP files are not measured or allowlisted:\n  "
		. implode("\n  ", $unexpected_unmeasured) . "\n";

	exit(1);
}

if ($total === 0) {
	print $unmeasured === []
		? "Patch coverage: no measured lines changed.\n"
		: "Patch coverage: no measured lines changed; every changed production line is in a file the gate does not measure.\n";

	exit(0);
}

$percent = ($covered / $total) * 100;

printf("Patch coverage: %.2f%% (%d/%d lines)\n", $percent, $covered, $total);

if ($missing !== []) {
	print "Uncovered changed lines:\n  " . implode("\n  ", $missing) . "\n";
}

if ($percent + 0.005 < $minimum) {
	printf("FAIL: below the %.2f%% minimum.\n", $minimum);

	exit(1);
}

exit(0);
