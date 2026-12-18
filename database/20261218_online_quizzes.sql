CREATE TABLE online_quizzes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    assessment_id INT NULL,
    topic_id INT NULL,
    title VARCHAR(120) NOT NULL,
    instructions TEXT NULL,
    category ENUM('practice','graded') NOT NULL DEFAULT 'practice',
    max_marks DECIMAL(5,2) NOT NULL,
    opens_at DATETIME NOT NULL,
    closes_at DATETIME NOT NULL,
    duration_minutes SMALLINT UNSIGNED NOT NULL,
    closing_policy ENUM('hard_stop','full_duration') NOT NULL DEFAULT 'hard_stop',
    attempt_limit TINYINT UNSIGNED NOT NULL DEFAULT 1,
    result_release_mode ENUM('automatic','scheduled','manual') NOT NULL DEFAULT 'manual',
    result_release_at DATETIME NULL,
    show_correct_answers TINYINT(1) NOT NULL DEFAULT 0,
    shuffle_questions TINYINT(1) NOT NULL DEFAULT 0,
    shuffle_options TINYINT(1) NOT NULL DEFAULT 0,
    file_path VARCHAR(255) NOT NULL,
    file_name VARCHAR(255) NOT NULL,
    file_type VARCHAR(100) NOT NULL,
    file_size BIGINT UNSIGNED NOT NULL,
    status ENUM('draft','published','closed') NOT NULL DEFAULT 'draft',
    results_released_at DATETIME NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (assessment_id) REFERENCES assessments(id),
    FOREIGN KEY (topic_id) REFERENCES course_topics(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    INDEX (offering_id,status,opens_at,closes_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_questions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    quiz_id INT NOT NULL,
    question_type ENUM('multiple_choice','true_false','short_answer','essay') NOT NULL,
    prompt TEXT NOT NULL,
    question_marks DECIMAL(5,2) NOT NULL,
    position INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (quiz_id) REFERENCES online_quizzes(id) ON DELETE CASCADE,
    UNIQUE (quiz_id,position),
    INDEX (quiz_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_question_options (
    id INT AUTO_INCREMENT PRIMARY KEY,
    question_id INT NOT NULL,
    option_text VARCHAR(1000) NOT NULL,
    is_correct TINYINT(1) NOT NULL DEFAULT 0,
    position TINYINT UNSIGNED NOT NULL,
    FOREIGN KEY (question_id) REFERENCES quiz_questions(id) ON DELETE CASCADE,
    UNIQUE (question_id,position)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    quiz_id INT NOT NULL,
    enrolment_id INT NOT NULL,
    attempt_number TINYINT UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL,
    deadline_at DATETIME NOT NULL,
    submitted_at DATETIME NULL,
    status ENUM('in_progress','pending_marking','marked') NOT NULL DEFAULT 'in_progress',
    objective_marks DECIMAL(5,2) NULL,
    final_marks DECIMAL(5,2) NULL,
    FOREIGN KEY (quiz_id) REFERENCES online_quizzes(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    UNIQUE (quiz_id,enrolment_id,attempt_number),
    INDEX (quiz_id,status),
    INDEX (enrolment_id,quiz_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_mark_selections (
    quiz_id INT NOT NULL,
    enrolment_id INT NOT NULL,
    attempt_id INT NOT NULL,
    selected_by INT NOT NULL,
    selected_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (quiz_id,enrolment_id),
    FOREIGN KEY (quiz_id) REFERENCES online_quizzes(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    FOREIGN KEY (attempt_id) REFERENCES quiz_attempts(id),
    FOREIGN KEY (selected_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_attempt_questions (
    attempt_id INT NOT NULL,
    question_id INT NOT NULL,
    position INT NOT NULL,
    PRIMARY KEY (attempt_id,question_id),
    UNIQUE (attempt_id,position),
    FOREIGN KEY (attempt_id) REFERENCES quiz_attempts(id) ON DELETE CASCADE,
    FOREIGN KEY (question_id) REFERENCES quiz_questions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_attempt_question_options (
    attempt_id INT NOT NULL,
    question_id INT NOT NULL,
    option_id INT NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (attempt_id,question_id,option_id),
    UNIQUE (attempt_id,question_id,position),
    FOREIGN KEY (attempt_id,question_id) REFERENCES quiz_attempt_questions(attempt_id,question_id) ON DELETE CASCADE,
    FOREIGN KEY (option_id) REFERENCES quiz_question_options(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_answers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    attempt_id INT NOT NULL,
    question_id INT NOT NULL,
    selected_option_id INT NULL,
    answer_text MEDIUMTEXT NULL,
    marks_awarded DECIMAL(5,2) NULL,
    feedback TEXT NULL,
    answered_at DATETIME NULL,
    FOREIGN KEY (attempt_id,question_id) REFERENCES quiz_attempt_questions(attempt_id,question_id) ON DELETE CASCADE,
    FOREIGN KEY (selected_option_id) REFERENCES quiz_question_options(id) ON DELETE SET NULL,
    UNIQUE (attempt_id,question_id),
    INDEX (attempt_id,marks_awarded)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE quiz_activity_logs (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    quiz_id INT NOT NULL,
    attempt_id INT NULL,
    user_id INT NOT NULL,
    action VARCHAR(40) NOT NULL,
    details VARCHAR(500) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (quiz_id) REFERENCES online_quizzes(id),
    FOREIGN KEY (attempt_id) REFERENCES quiz_attempts(id),
    FOREIGN KEY (user_id) REFERENCES users(id),
    INDEX (quiz_id,created_at),
    INDEX (attempt_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
