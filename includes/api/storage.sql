CREATE TABLE IF NOT EXISTS syslog_api_providers (
	provider VARCHAR(64) PRIMARY KEY,
	user_id BIGINT NOT NULL,
	high_water INT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS syslog_api_receipts (
	receipt CHAR(64) PRIMARY KEY,
	provider VARCHAR(64) NOT NULL,
	digest CHAR(64) NOT NULL,
	seq BIGINT UNSIGNED NOT NULL,
	received BIGINT NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS syslog_api_episodes (
	event_id CHAR(64) PRIMARY KEY,
	device_id BIGINT NOT NULL,
	poller_id INT NOT NULL,
	alert_id INT NOT NULL,
	breach_key CHAR(32) NOT NULL,
	action VARCHAR(12) NOT NULL,
	event_time BIGINT NOT NULL,
	INDEX syslog_api_history (device_id, event_time)
) ENGINE=InnoDB;
