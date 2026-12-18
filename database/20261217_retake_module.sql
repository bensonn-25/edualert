ALTER TABLE users
    ADD COLUMN IF NOT EXISTS can_authorize_retakes TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS retake_policies (
    policy_id INT AUTO_INCREMENT PRIMARY KEY,
    policy_name VARCHAR(150) NOT NULL,
    programme_id INT NULL,
    retake_type ENUM('supplementary','course_repetition','deferred') NOT NULL,
    eligibility_conditions TEXT NULL,
    registration_conditions TEXT NULL,
    effective_from DATE NULL,
    effective_to DATE NULL,
    status ENUM('draft','active','retired') NOT NULL DEFAULT 'draft',
    configured_by INT NULL,
    approved_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    FOREIGN KEY (configured_by) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS course_attempts (
    attempt_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    course_id INT NOT NULL,
    offering_id INT NULL,
    enrolment_id INT NULL,
    result_id INT NULL,
    attempt_number TINYINT NOT NULL DEFAULT 1,
    attempt_type ENUM('original','supplementary','course_repetition','deferred') NOT NULL DEFAULT 'original',
    academic_year VARCHAR(9) NULL,
    semester_id INT NULL,
    final_mark DECIMAL(5,2) NULL,
    grade VARCHAR(3) NULL,
    grade_point DECIMAL(3,2) NULL,
    result_status ENUM('pending','passed','failed','incomplete','deferred') NOT NULL DEFAULT 'pending',
    approval_status ENUM('draft','submitted','approved','returned','published') NOT NULL DEFAULT 'draft',
    is_recognized_for_cgpa TINYINT(1) NOT NULL DEFAULT 0,
    approved_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (course_id) REFERENCES courses(id),
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    FOREIGN KEY (result_id) REFERENCES results(id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    UNIQUE (student_id, course_id, result_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS retake_records (
    retake_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    course_id INT NOT NULL,
    original_attempt_id INT NULL,
    retake_type ENUM('supplementary','course_repetition','deferred') NULL,
    academic_year VARCHAR(9) NULL,
    semester_id INT NULL,
    offering_id INT NULL,
    eligibility_status ENUM('pending_review','eligible','not_eligible') NOT NULL DEFAULT 'pending_review',
    authorization_status ENUM('pending_review','approved','rejected','cancelled') NOT NULL DEFAULT 'pending_review',
    authorization_reason TEXT NULL,
    authorized_by INT NULL,
    authorized_at TIMESTAMP NULL,
    registration_deadline DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (course_id) REFERENCES courses(id),
    FOREIGN KEY (original_attempt_id) REFERENCES course_attempts(attempt_id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (authorized_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS retake_eligibility (
    eligibility_id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    course_id INT NOT NULL,
    original_attempt_id INT NULL,
    applicable_policy_id INT NULL,
    eligibility_status ENUM('pending_review','eligible','not_eligible') NOT NULL DEFAULT 'pending_review',
    review_notes TEXT NULL,
    reviewed_by INT NULL,
    reviewed_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (course_id) REFERENCES courses(id),
    FOREIGN KEY (original_attempt_id) REFERENCES course_attempts(attempt_id),
    FOREIGN KEY (applicable_policy_id) REFERENCES retake_policies(policy_id),
    FOREIGN KEY (reviewed_by) REFERENCES users(id),
    UNIQUE (student_id, course_id, original_attempt_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS retake_registrations (
    registration_id INT AUTO_INCREMENT PRIMARY KEY,
    retake_id INT NOT NULL,
    student_id INT NOT NULL,
    offering_id INT NULL,
    enrolment_id INT NULL,
    registration_status ENUM('not_registered','registration_pending','registered','withdrawn','completed') NOT NULL DEFAULT 'registration_pending',
    registration_date TIMESTAMP NULL,
    confirmed_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (retake_id) REFERENCES retake_records(retake_id),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    UNIQUE (retake_id),
    UNIQUE (student_id, offering_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS retake_assessments (
    retake_assessment_id INT AUTO_INCREMENT PRIMARY KEY,
    retake_id INT NOT NULL,
    assessment_id INT NULL,
    assessment_type ENUM('supplementary','deferred','repeated_course') NOT NULL,
    examination_date DATETIME NULL,
    venue VARCHAR(255) NULL,
    maximum_marks DECIMAL(5,2) NULL,
    assessment_status ENUM('scheduled','in_progress','submitted','under_marking','marked','approved','published') NOT NULL DEFAULT 'scheduled',
    reason TEXT NULL,
    supporting_document VARCHAR(255) NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (retake_id) REFERENCES retake_records(retake_id),
    FOREIGN KEY (assessment_id) REFERENCES assessments(id),
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS retake_results (
    retake_result_id INT AUTO_INCREMENT PRIMARY KEY,
    retake_id INT NOT NULL,
    attempt_id INT NULL,
    assessment_id INT NULL,
    marks_obtained DECIMAL(5,2) NULL,
    final_mark DECIMAL(5,2) NULL,
    grade VARCHAR(3) NULL,
    grade_point DECIMAL(3,2) NULL,
    submission_status ENUM('pending','submitted','returned','approved','published') NOT NULL DEFAULT 'pending',
    approval_status ENUM('pending','submitted','returned','approved','published') NOT NULL DEFAULT 'pending',
    approved_by INT NULL,
    approved_at TIMESTAMP NULL,
    publication_status ENUM('pending','published') NOT NULL DEFAULT 'pending',
    published_at TIMESTAMP NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (retake_id) REFERENCES retake_records(retake_id),
    FOREIGN KEY (attempt_id) REFERENCES course_attempts(attempt_id),
    FOREIGN KEY (assessment_id) REFERENCES assessments(id),
    FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS retake_approvals (
    approval_id INT AUTO_INCREMENT PRIMARY KEY,
    retake_id INT NOT NULL,
    approval_type ENUM('eligibility','authorization','registration','marks','publication','correction') NOT NULL,
    decision ENUM('pending','approved','rejected','returned','cancelled','published') NOT NULL,
    officer_id INT NOT NULL,
    comments TEXT NULL,
    decision_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (retake_id) REFERENCES retake_records(retake_id),
    FOREIGN KEY (officer_id) REFERENCES users(id),
    INDEX (retake_id, approval_type, decision_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS retake_followups (
    followup_id INT AUTO_INCREMENT PRIMARY KEY,
    retake_id INT NOT NULL,
    advisor_id INT NOT NULL,
    followup_date DATE NOT NULL,
    notes TEXT NOT NULL,
    outcome ENUM('improving','same','worse') NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (retake_id) REFERENCES retake_records(retake_id),
    FOREIGN KEY (advisor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
