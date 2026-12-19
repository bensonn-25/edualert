CREATE TABLE IF NOT EXISTS course_groups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    description TEXT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    UNIQUE KEY uq_course_groups_offering_name (offering_id, name),
    INDEX idx_course_groups_created_by (created_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS course_group_members (
    enrolment_id INT PRIMARY KEY,
    group_id INT NOT NULL,
    assigned_by INT NOT NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id) ON DELETE CASCADE,
    FOREIGN KEY (group_id) REFERENCES course_groups(id) ON DELETE CASCADE,
    FOREIGN KEY (assigned_by) REFERENCES users(id),
    INDEX idx_course_group_members_group (group_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
