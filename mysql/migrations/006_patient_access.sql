CREATE TABLE IF NOT EXISTS patient_access (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    revoked_at DATETIME NULL,
    current_link TINYINT GENERATED ALWAYS AS (IF(revoked_at IS NULL,1,NULL)) STORED,
    UNIQUE (user_id, patient_id, current_link),
    user_id BIGINT UNSIGNED NOT NULL,
    patient_id BIGINT UNSIGNED NOT NULL,
    relation ENUM('self','doctor','family') NOT NULL,
    self_user BIGINT UNSIGNED GENERATED ALWAYS AS (IF(relation='self' AND revoked_at IS NULL,user_id,NULL)) STORED UNIQUE,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (patient_id) REFERENCES patients(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
