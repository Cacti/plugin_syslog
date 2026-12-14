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

/** Whether the server is MariaDB, which has the Aria engine and the seq_1_to_N sequence tables. */
function test_database_is_mariadb(PDO $pdo): bool {
	return stripos((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 'mariadb') !== false;
}

/**
 * On MySQL, create in the current database the seq_1_to_N tables that
 * MariaDB's sequence engine provides, so the scripts' SQL runs on both.
 */
function test_database_sequences(PDO $pdo, int ...$sizes): void {
	if (test_database_is_mariadb($pdo)) {
		return;
	}

	$pdo->exec('SET SESSION cte_max_recursion_depth = ' . max($sizes));

	foreach ($sizes as $size) {
		$pdo->exec("CREATE TABLE seq_1_to_$size (seq BIGINT UNSIGNED NOT NULL PRIMARY KEY)");
		$pdo->exec("INSERT INTO seq_1_to_$size WITH RECURSIVE s (seq) AS (SELECT 1 UNION ALL SELECT seq + 1 FROM s WHERE seq < $size) SELECT seq FROM s");
	}
}
