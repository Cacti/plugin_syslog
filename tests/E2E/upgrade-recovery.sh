#!/usr/bin/env bash
# Run from a full Syslog clone with v4.2 and v5.0 tags. Tests committed HEAD.
# CACTI_REPO=/path/to/cacti CACTI_REF=origin/1.2.x SYSLOG_TEST_PHP_IMAGE=my-cli:8.3 \
#   bash tests/E2E/upgrade-recovery.sh
# Preload mariadb:11.8 and a Linux Cacti CLI image with mysql, tar and timeout.
# Set SYSLOG_TEST_BATCHES=1..1000 to repeat the 1,000-message retry workload.
set -euo pipefail

: "${CACTI_REPO:?Specify a Cacti checkout}"
: "${SYSLOG_TEST_PHP_IMAGE:?Specify a local Cacti CLI image}"
batches=${SYSLOG_TEST_BATCHES:-1}
[[ $batches =~ ^([1-9][0-9]{0,2}|1000)$ ]] || { echo "Expected 1..1000 batches" >&2; exit 2; }
root=$(git -C "$(dirname "$0")" rev-parse --show-toplevel)
core=$(git -C "$CACTI_REPO" rev-parse --verify "${CACTI_REF:-HEAD}^{commit}")
candidate=$(git -C "$root" rev-parse HEAD)
version=$(git -C "$root" show "$candidate:INFO" | awk '/^version = / {print $3}')
echo "Cacti $core, Syslog $candidate ($version)"

cleanup() {
	for id in "$web" "$db"; do
		if [[ -n $id ]]; then docker container rm -fv "$id" >/dev/null; fi
	done
	if [[ -n $network ]]; then docker network rm "$network" >/dev/null; fi
}

site() {
	docker exec -w /tmp/site "$web" "$@"
}

sql() {
	site sh -ec 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -h db -ucactiuser -NB cacti -e "$1"' sh "$1"
}

expect() {
	local actual
	actual=$(sql "$1")
	if [[ $actual != "$2" ]]; then
		echo "Expected $2, got $actual for $1" >&2
		exit 1
	fi
}

wait_for_db() {
	for ((i=0; i<60; i++)); do
		if docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 &&
			sql 'SELECT 1' >/dev/null 2>&1; then return; fi
		sleep 1
	done
	echo "Database unavailable after 60 attempts" >&2
	exit 1
}

install_release() {
	local tag=$1 MYSQL_PASSWORD
	network=$(docker network create --internal "syslog-recovery-$(openssl rand -hex 6)")
	umask 077
	MYSQL_PASSWORD=$(openssl rand -hex 24)
	db=$(printf 'MYSQL_PASSWORD=%s\n' "$MYSQL_PASSWORD" | docker run -d --pull never --network "$network" --network-alias db --memory 1g \
		-e MYSQL_DATABASE=cacti -e MYSQL_USER=cactiuser --env-file /dev/stdin -e MARIADB_RANDOM_ROOT_PASSWORD=yes mariadb:11.8)
	web=$(printf 'MYSQL_PASSWORD=%s\n' "$MYSQL_PASSWORD" | docker run -d --pull never --network "$network" --user 1000:1000 --memory 512m \
		--env-file /dev/stdin --entrypoint sleep "$SYSLOG_TEST_PHP_IMAGE" infinity)
	unset MYSQL_PASSWORD
	docker exec "$web" mkdir /tmp/site
	git -C "$CACTI_REPO" archive "$core" | docker exec -i "$web" tar xf - -C /tmp/site
	wait_for_db
	site sh -ec '
		sed -e "/^\$database_hostname /s/localhost/db/" -e "/^\$database_password /s/cactiuser/$MYSQL_PASSWORD/" include/config.php.dist > include/config.php
		MYSQL_PWD="$MYSQL_PASSWORD" mysql -h db -ucactiuser cacti < cacti.sql
		touch log/cacti.log
		php cli/install_cacti.php --accept-eula --install --force > /tmp/install.log
		mkdir plugins/syslog'
	git -C "$root" archive "$tag" | docker exec -i "$web" tar xf - -C /tmp/site/plugins/syslog
	site sh -ec 'sed "s@^//\\(\$syslog_install_options.*\\)@\\1@" plugins/syslog/config.php.dist > plugins/syslog/config.php'
	site php cli/plugin_manage.php --plugin=syslog --install --enable --allperms
	expect "$installed" "${tag#v}"
	sql "$insert VALUES(1,3,'history',NOW(),'upgrade-test','stored')"
	site php plugins/syslog/syslog_process.php
	expect "SELECT COUNT(*) FROM syslog WHERE message='stored'" 1
	sql "$insert VALUES(1,3,'history',NOW(),'upgrade-test','pending')"
}

upgrade() {
	site mv plugins/syslog /tmp/original
	site mkdir plugins/syslog
	git -C "$root" archive "$candidate" | docker exec -i "$web" tar xf - -C /tmp/site/plugins/syslog
	site cp /tmp/original/config.php plugins/syslog/
	site php plugins/syslog/cli/syslog_schema.php --upgrade
	site php plugins/syslog/cli/syslog_schema.php --audit
	expect "$installed" "$version"
	expect "SELECT COUNT(*) FROM syslog_incoming WHERE message='pending'" 1
}

interrupt_transfer() {
	# Wait until a real INSERT reaches the destination before killing the worker.
	sql 'CREATE TRIGGER pause_transfer BEFORE INSERT ON syslog FOR EACH ROW DO SLEEP(90)'
	docker exec -d -w /tmp/site "$web" php plugins/syslog/syslog_process.php
	for ((i=0; i<30; i++)); do
		if [[ $(sql "SELECT COUNT(*) FROM information_schema.processlist WHERE state='User sleep'") == 1 ]]; then
			docker restart -t 0 "$web" >/dev/null
			docker restart -t 10 "$db" >/dev/null
			wait_for_db
			sql 'DROP TRIGGER pause_transfer'
			expect "SELECT COUNT(*) FROM syslog_incoming WHERE message='pending'" 1
			return
		fi
		sleep 1
	done
	echo "Transfer never reached the trigger" >&2
	exit 1
}

retry_batch() {
	local pass
	local start=$SECONDS
	sql "$insert SELECT 1,3,'history',NOW(),'upgrade-test',CONCAT('batch-$1-', seq) FROM seq_1_to_1000"
	site timeout -k 5 60 php -r '
		register_shutdown_function(function () { echo "peak_php_bytes=", memory_get_peak_usage(true), PHP_EOL; });
		require "plugins/syslog/syslog_process.php";'
	echo "batch=$1 seconds=$((SECONDS-start)) backlog=$(sql 'SELECT COUNT(*) FROM syslog_incoming')"
	for pass in 1 2; do
		if [[ $pass == 2 ]]; then site timeout -k 5 60 php plugins/syslog/syslog_process.php; fi
		expect 'SELECT COUNT(*) FROM syslog_incoming' 0
		expect 'SELECT COUNT(*) FROM syslog' 1002
		expect "SELECT COUNT(DISTINCT message) FROM syslog WHERE message IN ('stored','pending')" 2
		expect "SELECT COUNT(DISTINCT s.seq) FROM seq_1_to_1000 s JOIN syslog ON message=CONCAT('batch-$1-', s.seq)" 1000
	done
	sql "DELETE FROM syslog WHERE message LIKE 'batch-%'"
}

installed="SELECT version FROM plugin_config WHERE directory='syslog' AND status=1"
insert='INSERT INTO syslog_incoming (facility_id,priority_id,program,logtime,host,message)'
for release in v4.2 v5.0; do
	(
		web='' db='' network=''
		trap cleanup EXIT
		trap 'exit 1' INT TERM
		echo "Testing $release"
		install_release "$release"
		upgrade
		interrupt_transfer
		for ((batch=1; batch<=batches; batch++)); do retry_batch "$batch"; done
		echo "Verified $release -> $version and $batches batches"
	)
done
