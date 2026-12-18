CREATE TABLE IF NOT EXISTS course_topics (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    position INT NOT NULL DEFAULT 1,
    status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    available_at DATETIME NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    INDEX (offering_id, status, position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE course_offerings
    ADD COLUMN IF NOT EXISTS course_overview TEXT NULL,
    ADD COLUMN IF NOT EXISTS learning_objectives TEXT NULL,
    ADD COLUMN IF NOT EXISTS course_outline TEXT NULL;

ALTER TABLE materials
    ADD COLUMN IF NOT EXISTS topic_id INT NULL,
    ADD COLUMN IF NOT EXISTS description TEXT NULL,
    ADD COLUMN IF NOT EXISTS category ENUM('document','presentation','spreadsheet','image','audio','video','link','other') NOT NULL DEFAULT 'other',
    ADD COLUMN IF NOT EXISTS resource_url VARCHAR(2048) NULL,
    ADD COLUMN IF NOT EXISTS file_type VARCHAR(100) NULL,
    ADD COLUMN IF NOT EXISTS file_size BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS publication_status ENUM('draft','published','scheduled','archived') NOT NULL DEFAULT 'published',
    ADD COLUMN IF NOT EXISTS available_at DATETIME NULL,
    ADD COLUMN IF NOT EXISTS is_restricted TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS uploaded_by INT NULL,
    ADD COLUMN IF NOT EXISTS current_version INT NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP;

ALTER TABLE materials
    MODIFY COLUMN publication_status ENUM('draft','published','scheduled','archived') NOT NULL DEFAULT 'draft';

SET @has_material_topic_fk = (
    SELECT COUNT(*)
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'materials'
      AND CONSTRAINT_NAME = 'fk_materials_topic'
);
SET @add_material_topic_fk = IF(
    @has_material_topic_fk = 0,
    'ALTER TABLE materials ADD CONSTRAINT fk_materials_topic FOREIGN KEY (topic_id) REFERENCES course_topics(id)',
    'SELECT 1'
);
PREPARE material_topic_fk_statement FROM @add_material_topic_fk;
EXECUTE material_topic_fk_statement;
DEALLOCATE PREPARE material_topic_fk_statement;

CREATE TABLE IF NOT EXISTS material_versions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    material_id INT NOT NULL,
    version_number INT NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    file_type VARCHAR(100) NULL,
    file_size BIGINT UNSIGNED NULL,
    changed_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (material_id) REFERENCES materials(id),
    FOREIGN KEY (changed_by) REFERENCES users(id),
    UNIQUE (material_id, version_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS material_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    material_id INT NOT NULL,
    user_id INT NOT NULL,
    reason VARCHAR(500) NOT NULL,
    status ENUM('pending','reviewed','dismissed') NOT NULL DEFAULT 'pending',
    reviewed_by INT NULL,
    reviewed_at TIMESTAMP NULL,
    review_note VARCHAR(500) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (material_id) REFERENCES materials(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (reviewed_by) REFERENCES users(id),
    INDEX (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
