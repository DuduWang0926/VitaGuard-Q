ALTER TABLE devices ADD deleted_at DATETIME NULL,
    ADD device_uid CHAR(36) CHARACTER SET ascii UNIQUE,
    ADD key_hash CHAR(64) CHARACTER SET ascii UNIQUE,
    DROP INDEX name,
    ADD active_name VARCHAR(80) GENERATED ALWAYS AS (IF(deleted_at IS NULL,name,NULL)) STORED UNIQUE;
