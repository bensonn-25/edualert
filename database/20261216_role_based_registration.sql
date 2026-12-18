ALTER TABLE staff
    ADD COLUMN IF NOT EXISTS academic_title VARCHAR(80) NULL,
    ADD COLUMN IF NOT EXISTS employment_type VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS employment_status ENUM('active','inactive') NULL,
    ADD COLUMN IF NOT EXISTS specialization VARCHAR(150) NULL,
    ADD COLUMN IF NOT EXISTS admin_position VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS admin_type VARCHAR(60) NULL;

CREATE TABLE IF NOT EXISTS advisor_programmes (
    advisor_id INT NOT NULL,
    programme_id INT NOT NULL,
    assigned_by INT NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (advisor_id, programme_id),
    FOREIGN KEY (advisor_id) REFERENCES users(id),
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    FOREIGN KEY (assigned_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
