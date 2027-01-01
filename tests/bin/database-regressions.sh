#!/bin/sh
# Runs every database regression script against the disposable server in
# SYSLOG_TEST_MYSQL_DSN (or SYSLOG_TEST_MYSQL_SOCKET). CI runs it on MariaDB
# and MySQL. Run it from the plugin directory.
set -e

for test in threshold_recovery quality_must_fix incoming_preservation transfer_dst_range \
	partition_rebuild review_fixes review_fixes_paths rule_preview_history replication_receipts task_lock worker_read_primary; do
	php "tests/regression/${test}_database_test.php"
done

php tests/regression/master_claim_database_test.php registry
php tests/regression/master_claim_database_test.php named
