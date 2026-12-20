CREATE TABLE IF NOT EXISTS environment_readings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    device_id BIGINT UNSIGNED NOT NULL,
    event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_hash BINARY(32) NOT NULL,
    measured_at DATETIME(6) NOT NULL,
    received_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    ambient_temp_c DECIMAL(6,2),
    humidity_pct DECIMAL(5,2),
    CHECK (ambient_temp_c IS NOT NULL OR humidity_pct IS NOT NULL),
    INDEX (device_id, measured_at, id),
    UNIQUE (device_id,event_id),
    FOREIGN KEY (device_id) REFERENCES devices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
