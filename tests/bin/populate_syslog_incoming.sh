#!/bin/bash
# Disposable MariaDB integration fixture. Run again with --verify after polling.

# A failed insert must fail the CI step instead of leaving the run without data.
set -euo pipefail

# Rows per message type
ITERATIONS=10000

# Every NOT NULL column without a default must be listed (message and
# suppression_schedule), or the insert fails under strict SQL mode. Empty
# strings are used for the text columns the processor reads, because a NULL
# there raises a PHP deprecation notice in the Cacti log.
SQL_ALERT_RULE_INSERT="REPLACE INTO syslog_alert (id,hash,name,severity,method,level,num,type,enabled,repeat_alert,open_ticket,message,body,user,date,email,notify,command,recovery_command,notes,suppression_schedule)
                        VALUES (1,'8f440030d3425e37cb66e5df54902bb0','interface down alert',1,0,1,1,'messageb','on',0,'','interface down','','admin',1767376990,'',0,'','','','');"

SQL_REMOVAL_RULE_INSERT="REPLACE INTO syslog_remove (id,hash,name,type,enabled,method,message,user,date,notes)
                          VALUES (1,'0faf589f7b6b7da1bcec40b92340487d','exploded','messageb','on','del',
                          'the box exploded','admin',1767376604,NULL);"

# The job supplies a disposable MariaDB database. Use the sequence engine
# to generate distinct messages without spawning a client for each row.
sql() {
    mysql --defaults-file="$HOME/.my.cnf" -N -B cacti -e "$1"
}

expected=$((ITERATIONS * 3))

if [[ ${1:-} == --verify ]]; then
    # Compare every identity, since a duplicate can hide a lost row in COUNT(*).
    actual=$(sql "SELECT h.host, s.message FROM syslog s JOIN syslog_hosts h ON h.host_id = s.host_id
        WHERE s.message LIKE '% fixture-%' ORDER BY BINARY h.host, BINARY s.message")
    wanted=$(sql "SELECT 'alice', CONCAT('cpu high fixture-', LPAD(seq, 5, '0')) FROM seq_1_to_$ITERATIONS
        UNION ALL SELECT 'bob', CONCAT('interface down fixture-', LPAD(seq, 5, '0')) FROM seq_1_to_$ITERATIONS ORDER BY 1, 2")
    if [[ -z $wanted || $actual != "$wanted" ]]; then
        echo 'Retained messages do not match the expected host and message pairs' >&2
        exit 1
    fi
    for table in syslog_incoming syslog_removed; do
        remaining=$(sql "SELECT COUNT(*) FROM $table WHERE message LIKE '% fixture-%'")
        if [[ $remaining != 0 ]]; then
            echo "$table still contains $remaining fixture messages" >&2
            exit 1
        fi
    done
    echo "Verified $((2 * ITERATIONS)) retained messages and $ITERATIONS deletions"
    exit 0
fi

sql "$SQL_ALERT_RULE_INSERT"
sql "$SQL_REMOVAL_RULE_INSERT"

echo "Inserting $expected records"
sql "INSERT INTO syslog_incoming (facility_id, priority_id, program, logtime, host, message, status)
    SELECT 1, 1, 'app1', NOW(), 'bob', CONCAT('interface down fixture-', LPAD(seq, 5, '0')), 0 FROM seq_1_to_$ITERATIONS
    UNION ALL SELECT 2, 3, 'app2', NOW(), 'alice', CONCAT('cpu high fixture-', LPAD(seq, 5, '0')), 1 FROM seq_1_to_$ITERATIONS
    UNION ALL SELECT 1, 2, 'app1', NOW(), 'router_1', CONCAT('the box exploded fixture-', LPAD(seq, 5, '0')), 0 FROM seq_1_to_$ITERATIONS"

queued=$(sql "SELECT COUNT(*) FROM syslog_incoming WHERE message LIKE '% fixture-%'")
if [[ $queued != "$expected" ]]; then
    echo "Expected $expected queued messages, found $queued" >&2
    exit 1
fi
echo "Verified $queued queued messages"
