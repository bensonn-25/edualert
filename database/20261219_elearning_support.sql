CREATE TABLE IF NOT EXISTS course_announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    lecturer_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    attachment_path VARCHAR(255) NULL,
    attachment_name VARCHAR(255) NULL,
    publication_status ENUM('draft','published','archived') NOT NULL DEFAULT 'draft',
    published_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (lecturer_id) REFERENCES users(id),
    INDEX (offering_id, publication_status, published_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS learning_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    topic_id INT NULL,
    lecturer_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    session_type ENUM('lecture','online','practical','tutorial') NOT NULL DEFAULT 'lecture',
    session_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    venue VARCHAR(255) NULL,
    meeting_link VARCHAR(2048) NULL,
    status ENUM('scheduled','cancelled','completed') NOT NULL DEFAULT 'scheduled',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (topic_id) REFERENCES course_topics(id),
    FOREIGN KEY (lecturer_id) REFERENCES users(id),
    INDEX (offering_id, session_date, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE assignments
    ADD COLUMN IF NOT EXISTS submission_type ENUM('file','text','both') NOT NULL DEFAULT 'file',
    ADD COLUMN IF NOT EXISTS allow_resubmission TINYINT(1) NOT NULL DEFAULT 1,
    ADD COLUMN IF NOT EXISTS allowed_extensions VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS max_upload_size BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS late_policy VARCHAR(500) NULL,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP;

ALTER TABLE submissions
    ADD COLUMN IF NOT EXISTS submission_text TEXT NULL,
    ADD COLUMN IF NOT EXISTS file_name VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS submission_reference VARCHAR(32) NULL,
    ADD COLUMN IF NOT EXISTS submission_status ENUM('submitted','late','pending_marking','marked','returned') NOT NULL DEFAULT 'submitted',
    ADD COLUMN IF NOT EXISTS is_late TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP;

CREATE TABLE IF NOT EXISTS submission_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    submission_id INT NOT NULL,
    file_path VARCHAR(255) NULL,
    file_name VARCHAR(255) NULL,
    submission_text TEXT NULL,
    submitted_at TIMESTAMP NOT NULL,
    FOREIGN KEY (submission_id) REFERENCES submissions(id),
    INDEX (submission_id, submitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
