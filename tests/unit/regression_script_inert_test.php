<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The scripts under tests/ ship with the plugin. Each of them must do nothing
 * when requested over the web or when started without the test environment.
 */

function inert_environment(): array {
	return array_filter(getenv(), static fn($name) => !str_starts_with($name, 'SYSLOG_TEST_') && !str_starts_with($name, 'SYSLOG_COVERAGE_'), ARRAY_FILTER_USE_KEY);
}

function inert_run_cli(string $script, array $arguments = []): array {
	$run = proc_open(array_merge([PHP_BINARY, $script], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, inert_environment());

	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return [proc_close($run), $stdout, $stderr];
}

it('does nothing without the test environment', function ($script, $status, $message) {
	[$code, $stdout, $stderr] = inert_run_cli(dirname(__DIR__) . '/' . $script);

	expect($code)->toBe($status)
		->and($stdout)->toBe('')
		->and($stderr)->toContain($message);
})->with([
	'database checks'       => ['regression/review_fixes_database_test.php', 2, 'disposable test server'],
	'database path checks'  => ['regression/review_fixes_paths_database_test.php', 2, 'disposable test server'],
	'live pipeline checks'  => ['regression/live_pipeline_test.php', 2, 'SYSLOG_TEST_LIVE=1'],
	'coverage report'       => ['bin/coverage-report.php', 2, 'usage'],
]);

it('stays silent as a prepend file without coverage settings', function () {
	[$code, $stdout, $stderr] = inert_run_cli(dirname(__DIR__) . '/bin/coverage-prepend.php');

	// Started directly it answers like a web request would: nothing, with a 404 status.
	expect($stdout)->toBe('')->and($stderr)->toBe('');
});

it('seeds messages only into a database that is named on the command line', function ($arguments) {
	$cacti = sys_get_temp_dir() . '/syslog-seed-' . bin2hex(random_bytes(6));

	mkdir($cacti . '/include', 0700, true);
	file_put_contents($cacti . '/include/config.php', "<?php\n\$database_default = 'cacti';\n\$database_hostname = '127.0.0.1';\n\$database_port = 1;\n");

	try {
		[$code, $stdout, $stderr] = inert_run_cli(dirname(__DIR__) . '/seed_syslog.php', array_merge(['--cacti=' . $cacti], $arguments));
	} finally {
		unlink($cacti . '/include/config.php');
		rmdir($cacti . '/include');
		rmdir($cacti);
	}

	expect($code)->toBe(2)
		->and($stderr)->toContain('--confirm=cacti')
		->and($stdout)->not->toContain('Connecting to');
})->with([
	'no confirmation'       => [[]],
	'empty confirmation'    => [['--confirm']],
	'truncate alone'        => [['--truncate']],
	'another database name' => [['--truncate', '--confirm=syslog']],
]);

it('answers 404 with an empty body when requested over the web', function ($directory, $file) {
	$reservation = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
	expect($reservation)->not->toBeFalse();

	$address = stream_socket_get_name($reservation, false);
	fclose($reservation);

	$port   = (int) substr($address, strrpos($address, ':') + 1);
	$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__) . '/' . $directory], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, inert_environment());
	expect($server)->not->toBeFalse();
	$status = 0;
	$body   = null;

	try {
		for ($attempt = 0; $attempt < 50 && $body === null; $attempt++) {
			if (!proc_get_status($server)['running']) {
				break;
			}

			set_error_handler(static fn() => true);
			$socket = fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
			restore_error_handler();

			if ($socket === false) {
				usleep(100000);

				continue;
			}

			fwrite($socket, "GET /$file HTTP/1.0\r\nHost: 127.0.0.1\r\n\r\n");
			$response = stream_get_contents($socket);
			fclose($socket);

			[$head, $body] = array_pad(explode("\r\n\r\n", $response === false ? '' : $response, 2), 2, '');

			if (!preg_match('/^HTTP\/\d(?:\.\d)?\s+(\d{3})(?:\s|$)/', $head, $matches)) {
				$body = null;
				usleep(100000);

				continue;
			}

			$status = (int) $matches[1];
		}
	} finally {
		proc_terminate($server);
		proc_close($server);
	}

	expect($status)->toBe(404)
		->and($body)->toBe('');
})->with(function () {
	$root  = dirname(__DIR__) . '/';
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
	$cases = [];

	foreach ($files as $file) {
		$path = substr($file->getPathname(), strlen($root));

		// Pest files need the Pest runner, and index.php only redirects.
		if ($file->getExtension() === 'php' && $path !== 'index.php' && !preg_match('~^(unit|security|integration)/~i', $path)) {
			$cases[$path] = [dirname($path), basename($path)];
		}
	}

	ksort($cases);

	return $cases;
});

it('denies web access to the whole tests directory on Apache', function () {
	expect((string) file_get_contents(dirname(__DIR__) . '/.htaccess'))->toContain('Require all denied')->toContain('Deny from all');
});

it('rejects invalid recovery batch counts before starting Docker', function ($count) {
	$environment = array_merge(inert_environment(), [
		'CACTI_REPO'            => '/unused',
		'SYSLOG_TEST_PHP_IMAGE' => 'unused',
		'SYSLOG_TEST_BATCHES'   => $count,
	]);
	$script = dirname(__DIR__) . '/e2e/upgrade-recovery.sh';
	$run = proc_open(['bash', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($run))->toBe(2)
		->and($stdout)->toBe('')
		->and($stderr)->toContain('Expected 1..1000 batches');
})->with(['0', '-1', '1001', '1.5']);
