<?php
/*
 * Creates, selects and drops the disposable databases of the regression
 * scripts. A name cannot be bound, so only the fixed statements below run and
 * only on a name with the random suffix these scripts generate. The database
 * of an installation, such as cacti or syslog, can never match.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

function test_database(PDO $pdo, string $statement, string $name): void {
	if (!in_array($statement, ['CREATE DATABASE', 'USE', 'DROP DATABASE IF EXISTS'], true)) {
		throw new InvalidArgumentException('Not a database statement: ' . $statement);
	}

	if (preg_match('/^syslog_[a-z_]+_[0-9a-f]{8}(_[a-z]+)?$/D', $name) !== 1) {
		throw new InvalidArgumentException('Not a disposable test database: ' . $name);
	}

	$pdo->exec($statement . ' `' . $name . '`');
}
