USE edualert;

CREATE TABLE IF NOT EXISTS academic_calendars (
    id INT AUTO_INCREMENT PRIMARY KEY,
    semester_id INT NOT NULL UNIQUE,
    year_start DATE NOT NULL,
    year_end DATE NOT NULL,
    registration_open DATETIME NOT NULL,
    registration_close DATETIME NOT NULL,
    lecture_start DATE NOT NULL,
    lecture_end DATE NOT NULL,
    exam_start DATE NOT NULL,
    exam_end DATE NOT NULL,
    marks_deadline DATE NOT NULL,
    results_release DATE NULL,
    retake_reg_deadline DATE NULL,
    supp_exam_start DATE NULL,
    status ENUM('draft','pending_approval','published','archived') NOT NULL DEFAULT 'draft',
    created_by INT NOT NULL,
    published_by INT NULL,
    published_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (published_by) REFERENCES users(id),
    INDEX (status, year_start, year_end)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS registration_windows (
    id INT AUTO_INCREMENT PRIMARY KEY,
    calendar_id INT NOT NULL,
    programme_id INT NULL,
    study_year TINYINT NULL,
    opening_datetime DATETIME NOT NULL,
    closing_datetime DATETIME NOT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (calendar_id) REFERENCES academic_calendars(id),
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    INDEX (calendar_id, programme_id, study_year),
    INDEX (opening_datetime, closing_datetime)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS registration_exceptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    calendar_id INT NOT NULL,
    extended_until DATETIME NOT NULL,
    reason VARCHAR(255) NOT NULL,
    approved_by INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (student_id, calendar_id),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (calendar_id) REFERENCES academic_calendars(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    INDEX (calendar_id, extended_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS system_settings (
    setting_key VARCHAR(60) PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO system_settings (setting_key, setting_value)
VALUES ('calendar_requires_approval', '0');
