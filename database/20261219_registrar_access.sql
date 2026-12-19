ALTER TABLE users
    MODIFY COLUMN role ENUM('student','lecturer','advisor','admin','academic_registrar','registrar') NOT NULL;

CREATE TABLE IF NOT EXISTS user_permissions (
    user_id INT NOT NULL,
    permission VARCHAR(50) NOT NULL,
    granted_by INT NULL,
    granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, permission),
    INDEX (permission, user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE audit_logs
    ADD COLUMN IF NOT EXISTS record_type VARCHAR(40) NULL,
    ADD COLUMN IF NOT EXISTS record_id BIGINT NULL,
    ADD COLUMN IF NOT EXISTS old_value TEXT NULL,
    ADD COLUMN IF NOT EXISTS new_value TEXT NULL;
