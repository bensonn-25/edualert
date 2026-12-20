CREATE DATABASE IF NOT EXISTS edualert CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE edualert;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    role ENUM('student','lecturer','advisor','admin','academic_registrar','registrar','finance') NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,
    email VARCHAR(120) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(60) NOT NULL,
    middle_name VARCHAR(60) NULL,
    last_name VARCHAR(60) NOT NULL,
    phone VARCHAR(30) NULL,
    photo VARCHAR(255) NULL,
    profile_picture VARCHAR(255) NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    can_approve_marks TINYINT(1) NOT NULL DEFAULT 0,
    can_publish_results TINYINT(1) NOT NULL DEFAULT 0,
    can_authorize_retakes TINYINT(1) NOT NULL DEFAULT 0,
    can_manage_profile_pictures TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE user_permissions (
    user_id INT NOT NULL,
    permission VARCHAR(50) NOT NULL,
    granted_by INT NULL,
    granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, permission),
    INDEX (permission, user_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE faculties (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20),
    name VARCHAR(150)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE departments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    faculty_id INT,
    name VARCHAR(150),
    FOREIGN KEY (faculty_id) REFERENCES faculties(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE programmes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    department_id INT,
    code VARCHAR(20),
    name VARCHAR(150),
    duration_years TINYINT,
    semesters_per_year TINYINT DEFAULT 2,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE curricula (
    id INT AUTO_INCREMENT PRIMARY KEY,
    programme_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    version VARCHAR(30) NOT NULL,
    effective_academic_year VARCHAR(9) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    UNIQUE (programme_id, version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE students (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    student_number VARCHAR(30) NOT NULL UNIQUE,
    registration_number VARCHAR(40) NOT NULL UNIQUE,
    fee_category VARCHAR(30) NOT NULL DEFAULT 'standard',
    programme_id INT NOT NULL,
    curriculum_id INT NULL,
    study_status ENUM('active','deferred','suspended','withdrawn','graduated','completed') NOT NULL DEFAULT 'active',
    campus VARCHAR(60) DEFAULT 'Main Campus',
    study_time ENUM('Day','Evening','Weekend','Distance') DEFAULT 'Day',
    entry_academic_year VARCHAR(9),
    intake VARCHAR(20),
    current_year TINYINT DEFAULT 1,
    current_semester TINYINT DEFAULT 1,
    gender ENUM('Male','Female') NULL,
    date_of_birth DATE NULL,
    nationality VARCHAR(60) NULL,
    guardian_name VARCHAR(120) NULL,
    guardian_contact VARCHAR(30) NULL,
    advisor_id INT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    FOREIGN KEY (curriculum_id) REFERENCES curricula(id),
    FOREIGN KEY (advisor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE staff (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    department_id INT NULL,
    staff_number VARCHAR(30) UNIQUE,
    academic_title VARCHAR(80) NULL,
    employment_type VARCHAR(30) NULL,
    employment_status ENUM('active','inactive') NULL,
    specialization VARCHAR(150) NULL,
    admin_position VARCHAR(100) NULL,
    admin_type VARCHAR(60) NULL,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE advisor_programmes (
    advisor_id INT NOT NULL,
    programme_id INT NOT NULL,
    assigned_by INT NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (advisor_id, programme_id),
    FOREIGN KEY (advisor_id) REFERENCES users(id),
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    FOREIGN KEY (assigned_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE courses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(150) NOT NULL,
    credit_units DECIMAL(3,1) NOT NULL,
    department_id INT NULL,
    FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE curriculum_courses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    curriculum_id INT NOT NULL,
    course_id INT NOT NULL,
    study_year TINYINT NOT NULL,
    semester_number TINYINT NOT NULL,
    category ENUM('compulsory','elective') NOT NULL DEFAULT 'compulsory',
    FOREIGN KEY (curriculum_id) REFERENCES curricula(id),
    FOREIGN KEY (course_id) REFERENCES courses(id),
    UNIQUE (curriculum_id, course_id),
    INDEX (curriculum_id, study_year, semester_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE course_prerequisites (
    id INT AUTO_INCREMENT PRIMARY KEY,
    course_id INT NOT NULL,
    prerequisite_course_id INT NOT NULL,
    FOREIGN KEY (course_id) REFERENCES courses(id),
    FOREIGN KEY (prerequisite_course_id) REFERENCES courses(id),
    UNIQUE (course_id, prerequisite_course_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE semesters (
    id INT AUTO_INCREMENT PRIMARY KEY,
    academic_year VARCHAR(9) NOT NULL,
    name VARCHAR(30) NOT NULL,
    start_date DATE,
    end_date DATE,
    is_current TINYINT(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE academic_calendars (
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

CREATE TABLE registration_windows (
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

CREATE TABLE registration_exceptions (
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

CREATE TABLE system_settings (
    setting_key VARCHAR(60) PRIMARY KEY,
    setting_value VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE enrolment_periods (
    id INT AUTO_INCREMENT PRIMARY KEY,
    semester_id INT NOT NULL,
    programme_id INT NOT NULL,
    opens_at DATETIME NOT NULL,
    closes_at DATETIME NOT NULL,
    minimum_credit_units DECIMAL(5,1) NOT NULL DEFAULT 0,
    maximum_credit_units DECIMAL(5,1) NOT NULL,
    status ENUM('draft','open','closed') NOT NULL DEFAULT 'draft',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    UNIQUE (semester_id, programme_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE course_offerings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    course_id INT NOT NULL,
    semester_id INT NOT NULL,
    lecturer_id INT NOT NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    max_capacity INT NULL,
    course_overview TEXT NULL,
    learning_objectives TEXT NULL,
    course_outline TEXT NULL,
    FOREIGN KEY (course_id) REFERENCES courses(id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    FOREIGN KEY (lecturer_id) REFERENCES users(id),
    UNIQUE (course_id, semester_id, lecturer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE offering_programmes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    programme_id INT NOT NULL,
    study_year TINYINT NULL,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    UNIQUE (offering_id, programme_id, study_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE enrolment_submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    semester_id INT NOT NULL,
    submission_reference VARCHAR(40) NOT NULL UNIQUE,
    idempotency_key CHAR(64) NOT NULL UNIQUE,
    validation_status ENUM('passed','failed') NOT NULL,
    submission_status ENUM('confirmed','rejected') NOT NULL,
    validation_message TEXT NOT NULL,
    total_credit_units DECIMAL(6,1) NOT NULL DEFAULT 0,
    submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    INDEX (student_id, semester_id, submitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE enrolment_submission_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    submission_id INT NOT NULL,
    offering_id INT NOT NULL,
    selection_priority SMALLINT UNSIGNED NULL,
    validation_status ENUM('passed','failed') NOT NULL,
    validation_message VARCHAR(500) NOT NULL,
    FOREIGN KEY (submission_id) REFERENCES enrolment_submissions(id),
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    UNIQUE (submission_id, offering_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE enrolments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    offering_id INT NOT NULL,
    submission_id INT NULL,
    is_retake TINYINT(1) DEFAULT 0,
    status ENUM('enrolled','withdrawn') DEFAULT 'enrolled',
    enrolment_date TIMESTAMP NULL,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (submission_id) REFERENCES enrolment_submissions(id),
    UNIQUE (student_id, offering_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE enrolment_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    enrolment_id INT NOT NULL,
    student_id INT NOT NULL,
    offering_id INT NOT NULL,
    action ENUM('confirmed','withdrawn','corrected') NOT NULL,
    reason VARCHAR(500) NULL,
    performed_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (performed_by) REFERENCES users(id),
    INDEX (student_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE registrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    study_year TINYINT,
    semester_name VARCHAR(30),
    registered_by VARCHAR(100) NULL,
    card_printed TINYINT(1) DEFAULT 0,
    provisional_expiry DATE NULL,
    comment VARCHAR(255) NULL,
    registered_on DATE NOT NULL,
    FOREIGN KEY (student_id) REFERENCES students(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    title VARCHAR(120) NOT NULL,
    type ENUM('quiz','test','assignment','coursework','exam','practical') NOT NULL,
    component_type ENUM('coursework','exam','other') NOT NULL DEFAULT 'coursework',
    max_marks DECIMAL(5,2) NOT NULL,
    weight DECIMAL(5,2) NOT NULL,
    due_at DATETIME NULL,
    file_path VARCHAR(255) NULL,
    file_name VARCHAR(255) NULL,
    file_type VARCHAR(100) NULL,
    file_size BIGINT UNSIGNED NULL,
    publication_status ENUM('draft','published','closed','archived') NOT NULL DEFAULT 'published',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_structures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    version_number INT NOT NULL,
    status ENUM('draft','active','superseded') NOT NULL DEFAULT 'draft',
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    activated_at TIMESTAMP NULL,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    UNIQUE (offering_id, version_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_components (
    id INT AUTO_INCREMENT PRIMARY KEY,
    structure_id INT NOT NULL,
    component_name VARCHAR(100) NOT NULL,
    component_type ENUM('coursework','exam','other') NOT NULL,
    component_weight DECIMAL(5,2) NOT NULL,
    approval_status ENUM('open','submitted','approved','returned') NOT NULL DEFAULT 'open',
    calculation_method ENUM('weighted_average') NOT NULL DEFAULT 'weighted_average',
    FOREIGN KEY (structure_id) REFERENCES assessment_structures(id),
    UNIQUE (structure_id, component_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_component_allocations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    structure_id INT NOT NULL,
    assessment_id INT NOT NULL,
    component_type ENUM('coursework','exam','other') NOT NULL,
    allocation_weight DECIMAL(5,2) NOT NULL,
    FOREIGN KEY (structure_id) REFERENCES assessment_structures(id),
    FOREIGN KEY (assessment_id) REFERENCES assessments(id),
    UNIQUE (structure_id, assessment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_marks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_id INT NOT NULL,
    enrolment_id INT NOT NULL,
    structure_id INT NULL,
    marks_obtained DECIMAL(5,2) NULL,
    status ENUM('pending','submitted','marked','missed','excused','exempted','confirmed_zero','cancelled') NOT NULL DEFAULT 'pending',
    approval_status ENUM('draft','submitted','returned','approved','published') NOT NULL DEFAULT 'draft',
    feedback TEXT NULL,
    entered_by INT NULL,
    approved_by INT NULL,
    approved_at TIMESTAMP NULL,
    entered_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (assessment_id) REFERENCES assessments(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    FOREIGN KEY (structure_id) REFERENCES assessment_structures(id),
    FOREIGN KEY (entered_by) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    UNIQUE (assessment_id, enrolment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_mark_sheets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_id INT NOT NULL,
    structure_id INT NULL,
    version_number INT NOT NULL,
    status ENUM('submitted','returned','approved','published') NOT NULL DEFAULT 'submitted',
    submitted_by INT NOT NULL,
    submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT NULL,
    reviewed_at TIMESTAMP NULL,
    review_comment VARCHAR(1000) NULL,
    published_at TIMESTAMP NULL,
    FOREIGN KEY (assessment_id) REFERENCES assessments(id),
    FOREIGN KEY (structure_id) REFERENCES assessment_structures(id),
    FOREIGN KEY (submitted_by) REFERENCES users(id),
    FOREIGN KEY (reviewed_by) REFERENCES users(id),
    UNIQUE (assessment_id, version_number),
    INDEX (status, submitted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_mark_sheet_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    mark_sheet_id INT NOT NULL,
    enrolment_id INT NOT NULL,
    marks_obtained DECIMAL(5,2) NULL,
    assessment_status ENUM('pending','submitted','marked','missed','excused','exempted','confirmed_zero','cancelled') NOT NULL,
    feedback TEXT NULL,
    FOREIGN KEY (mark_sheet_id) REFERENCES assessment_mark_sheets(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    UNIQUE (mark_sheet_id, enrolment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_approval_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    mark_sheet_id INT NOT NULL,
    reviewer_id INT NOT NULL,
    decision ENUM('approved','returned','published') NOT NULL,
    decision_reason VARCHAR(1000) NULL,
    decision_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (mark_sheet_id) REFERENCES assessment_mark_sheets(id),
    FOREIGN KEY (reviewer_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_mark_changes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_mark_id INT NOT NULL,
    previous_mark DECIMAL(5,2) NULL,
    new_mark DECIMAL(5,2) NULL,
    previous_status VARCHAR(30) NOT NULL,
    new_status VARCHAR(30) NOT NULL,
    change_reason VARCHAR(1000) NOT NULL,
    changed_by INT NOT NULL,
    changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (assessment_mark_id) REFERENCES assessment_marks(id),
    FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE assessment_mark_correction_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_mark_id INT NOT NULL,
    requested_by INT NOT NULL,
    previous_mark DECIMAL(5,2) NULL,
    proposed_mark DECIMAL(5,2) NULL,
    previous_status VARCHAR(30) NOT NULL,
    proposed_status ENUM('marked','missed','excused','exempted','confirmed_zero','cancelled') NOT NULL,
    request_reason VARCHAR(1000) NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    reviewed_by INT NULL,
    reviewed_at TIMESTAMP NULL,
    review_reason VARCHAR(1000) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (assessment_mark_id) REFERENCES assessment_marks(id),
    FOREIGN KEY (requested_by) REFERENCES users(id),
    FOREIGN KEY (reviewed_by) REFERENCES users(id),
    INDEX (status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE attendance_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    session_date DATE NOT NULL,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE attendance_records (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_id INT NOT NULL,
    enrolment_id INT NOT NULL,
    status ENUM('present','late','absent','excused') NOT NULL,
    FOREIGN KEY (session_id) REFERENCES attendance_sessions(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    UNIQUE (session_id, enrolment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE results (
    id INT AUTO_INCREMENT PRIMARY KEY,
    enrolment_id INT NOT NULL UNIQUE,
    coursework_mark DECIMAL(5,2) NULL,
    exam_mark DECIMAL(5,2) NULL,
    final_mark DECIMAL(5,2) NULL,
    grade VARCHAR(3) NULL,
    grade_point DECIMAL(3,2) NULL,
    status ENUM('provisional','submitted','returned','approved') NOT NULL DEFAULT 'provisional',
    submitted_by INT NULL,
    submitted_at TIMESTAMP NULL,
    approved_by INT NULL,
    approved_at TIMESTAMP NULL,
    review_comment VARCHAR(1000) NULL,
    published_at TIMESTAMP NULL,
    published_by INT NULL,
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    FOREIGN KEY (submitted_by) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    FOREIGN KEY (published_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE result_change_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    result_id INT NOT NULL,
    previous_coursework_mark DECIMAL(5,2) NULL,
    new_coursework_mark DECIMAL(5,2) NULL,
    previous_exam_mark DECIMAL(5,2) NULL,
    new_exam_mark DECIMAL(5,2) NULL,
    previous_final_mark DECIMAL(5,2) NULL,
    new_final_mark DECIMAL(5,2) NULL,
    change_reason VARCHAR(1000) NOT NULL,
    changed_by INT NOT NULL,
    changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (result_id) REFERENCES results(id),
    FOREIGN KEY (changed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE semester_summaries (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    semester_id INT NOT NULL,
    semester_gpa DECIMAL(4,2),
    cgpa DECIMAL(4,2),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    UNIQUE (student_id, semester_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE grading_scales (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    max_points DECIMAL(3,1) NOT NULL,
    is_active TINYINT(1) DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE grade_bands (
    id INT AUTO_INCREMENT PRIMARY KEY,
    scale_id INT NOT NULL,
    min_mark DECIMAL(5,2) NOT NULL,
    max_mark DECIMAL(5,2) NOT NULL,
    grade_letter VARCHAR(3) NOT NULL,
    grade_point DECIMAL(3,2) NOT NULL,
    FOREIGN KEY (scale_id) REFERENCES grading_scales(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE risk_levels (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(20) NOT NULL,
    min_score DECIMAL(5,2) NOT NULL,
    max_score DECIMAL(5,2) NOT NULL,
    colour VARCHAR(20) NOT NULL,
    sort_order TINYINT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE risk_assessments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    semester_id INT NOT NULL,
    risk_score DECIMAL(5,2) NOT NULL,
    risk_level VARCHAR(20) NOT NULL,
    projected_score DECIMAL(5,2) NULL,
    projected_level VARCHAR(20) NULL,
    confidence DECIMAL(5,2) NOT NULL,
    trigger_event VARCHAR(60) NULL,
    calculated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    INDEX (student_id, calculated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE risk_factors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_id INT NOT NULL,
    factor_key VARCHAR(40) NOT NULL,
    raw_value VARCHAR(60) NULL,
    sub_score DECIMAL(5,2) NULL,
    weight DECIMAL(5,2) NOT NULL,
    contribution DECIMAL(5,2) NOT NULL,
    message VARCHAR(255) NOT NULL,
    FOREIGN KEY (assessment_id) REFERENCES risk_assessments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE risk_reviews (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_id INT NOT NULL,
    advisor_id INT NOT NULL,
    decision ENUM('agree','disagree') NOT NULL,
    comment VARCHAR(500),
    reviewed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (assessment_id) REFERENCES risk_assessments(id),
    FOREIGN KEY (advisor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE risk_settings (
    setting_key VARCHAR(40) PRIMARY KEY,
    setting_value DECIMAL(8,2) NOT NULL,
    label VARCHAR(120)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE alerts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    assessment_id INT NULL,
    level VARCHAR(20) NOT NULL,
    message VARCHAR(255) NOT NULL,
    status ENUM('open','acknowledged','closed') DEFAULT 'open',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (assessment_id) REFERENCES risk_assessments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE interventions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    advisor_id INT NOT NULL,
    alert_id INT NULL,
    type ENUM('counselling','tutoring','attendance_plan','study_plan','referral','other') NOT NULL,
    description TEXT NOT NULL,
    score_at_start DECIMAL(5,2) NULL,
    status ENUM('open','in_progress','completed','cancelled') DEFAULT 'open',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    closed_at DATETIME NULL,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (advisor_id) REFERENCES users(id),
    FOREIGN KEY (alert_id) REFERENCES alerts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE intervention_actions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    intervention_id INT NOT NULL,
    description VARCHAR(255) NOT NULL,
    due_date DATE NULL,
    status ENUM('pending','done') DEFAULT 'pending',
    FOREIGN KEY (intervention_id) REFERENCES interventions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE intervention_followups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    intervention_id INT NOT NULL,
    followup_date DATE NOT NULL,
    notes TEXT,
    outcome ENUM('improving','same','worse') NOT NULL,
    FOREIGN KEY (intervention_id) REFERENCES interventions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE course_topics (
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

CREATE TABLE materials (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    topic_id INT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT NULL,
    category ENUM('document','presentation','spreadsheet','image','audio','video','link','other') NOT NULL DEFAULT 'other',
    resource_url VARCHAR(2048) NULL,
    file_path VARCHAR(255) NULL,
    file_type VARCHAR(100) NULL,
    file_size BIGINT UNSIGNED NULL,
    publication_status ENUM('draft','published','scheduled','archived') NOT NULL DEFAULT 'draft',
    available_at DATETIME NULL,
    is_restricted TINYINT(1) NOT NULL DEFAULT 0,
    uploaded_by INT NULL,
    current_version INT NOT NULL DEFAULT 1,
    uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (topic_id) REFERENCES course_topics(id),
    FOREIGN KEY (uploaded_by) REFERENCES users(id),
    INDEX (offering_id, publication_status, available_at),
    INDEX (topic_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE material_versions (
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

CREATE TABLE material_reports (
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

CREATE TABLE assignments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT,
    assessment_id INT NULL UNIQUE,
    title VARCHAR(150),
    description TEXT,
    due_at DATETIME,
    max_marks DECIMAL(5,2),
    file_path VARCHAR(255) NULL,
    file_name VARCHAR(255) NULL,
    file_type VARCHAR(100) NULL,
    file_size BIGINT UNSIGNED NULL,
    publication_status ENUM('draft','published','closed','archived') NOT NULL DEFAULT 'published',
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    FOREIGN KEY (assessment_id) REFERENCES assessments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assignment_id INT,
    student_id INT,
    file_path VARCHAR(255),
    submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    marks DECIMAL(5,2) NULL,
    FOREIGN KEY (assignment_id) REFERENCES assignments(id),
    FOREIGN KEY (student_id) REFERENCES students(id),
    UNIQUE (assignment_id, student_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE timetable_slots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT,
    day_of_week TINYINT,
    start_time TIME,
    end_time TIME,
    room VARCHAR(60),
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE calendar_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150),
    event_date DATE,
    description VARCHAR(255)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE messages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    from_user INT,
    to_user INT,
    subject VARCHAR(150),
    body TEXT,
    is_read TINYINT(1) DEFAULT 0,
    sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (from_user) REFERENCES users(id),
    FOREIGN KEY (to_user) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    message VARCHAR(255),
    link VARCHAR(255),
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE support_tickets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    subject VARCHAR(150),
    message TEXT,
    status ENUM('open','closed') DEFAULT 'open',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE audit_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    action VARCHAR(60),
    details VARCHAR(500),
    record_type VARCHAR(40) NULL,
    record_id BIGINT NULL,
    old_value TEXT NULL,
    new_value TEXT NULL,
    ip VARCHAR(45),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE retake_policies (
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
    FOREIGN KEY (approved_by) REFERENCES users(id),
    INDEX (programme_id, retake_type, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE course_attempts (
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
    UNIQUE (student_id, course_id, result_id),
    INDEX (student_id, course_id, is_recognized_for_cgpa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE retake_records (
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
    FOREIGN KEY (authorized_by) REFERENCES users(id),
    INDEX (student_id, authorization_status),
    INDEX (course_id, authorization_status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE retake_eligibility (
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

CREATE TABLE retake_registrations (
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

CREATE TABLE retake_assessments (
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
) ENGINE=INNODB DEFAULT CHARSET=utf8mb4;

CREATE TABLE retake_results (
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

CREATE TABLE retake_approvals (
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

CREATE TABLE retake_followups (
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

CREATE TABLE import_batches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(30),
    filename VARCHAR(150),
    total_rows INT,
    saved_rows INT,
    failed_rows INT,
    user_id INT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE import_errors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT,
    row_number INT,
    reason VARCHAR(255),
    FOREIGN KEY (batch_id) REFERENCES import_batches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE fee_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    group_type ENUM('tuition','functional','other') NOT NULL DEFAULT 'other',
    sort_order TINYINT NOT NULL DEFAULT 10,
    is_active TINYINT(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payment_methods (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(60) NOT NULL,
    requires_evidence TINYINT(1) DEFAULT 0,
    instructions TEXT NULL,
    is_active TINYINT(1) DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE fee_structures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    semester_id INT NOT NULL,
    programme_id INT NOT NULL,
    study_year TINYINT NULL,
    student_category VARCHAR(30) NOT NULL DEFAULT 'standard',
    version INT NOT NULL DEFAULT 1,
    status ENUM('draft','pending_approval','approved','retired','rejected') NOT NULL DEFAULT 'draft',
    effective_from DATE NULL,
    notes VARCHAR(255) NULL,
    created_by INT NOT NULL,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (semester_id,programme_id,study_year,student_category,version),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    FOREIGN KEY (programme_id) REFERENCES programmes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE fee_structure_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    structure_id INT NOT NULL,
    category_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    FOREIGN KEY (structure_id) REFERENCES fee_structures(id),
    FOREIGN KEY (category_id) REFERENCES fee_categories(id),
    UNIQUE (structure_id,category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE invoices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_no VARCHAR(30) NOT NULL UNIQUE,
    student_id INT NOT NULL,
    semester_id INT NOT NULL,
    invoice_type ENUM('fee','retake','other') NOT NULL DEFAULT 'fee',
    source_ref VARCHAR(40) NOT NULL DEFAULT '',
    fee_structure_id INT NULL,
    invoice_date DATE NOT NULL,
    due_date DATE NOT NULL,
    status ENUM('issued','cancelled') NOT NULL DEFAULT 'issued',
    is_disputed TINYINT(1) DEFAULT 0,
    dispute_note VARCHAR(255) NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (student_id,semester_id,invoice_type,source_ref),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE invoice_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT NOT NULL,
    category_id INT NOT NULL,
    description VARCHAR(150) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    FOREIGN KEY (invoice_id) REFERENCES invoices(id),
    FOREIGN KEY (category_id) REFERENCES fee_categories(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE ledger_entries (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    entry_date DATE NOT NULL,
    entry_type ENUM('invoice','payment','adjustment','refund','reversal') NOT NULL,
    debit DECIMAL(14,2) NOT NULL DEFAULT 0,
    credit DECIMAL(14,2) NOT NULL DEFAULT 0,
    ref_type VARCHAR(20) NOT NULL,
    ref_id BIGINT NOT NULL,
    description VARCHAR(200) NOT NULL,
    reverses_entry_id BIGINT NULL,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (ref_type,ref_id,entry_type),
    INDEX (student_id,entry_date),
    CHECK ((debit=0 AND credit>0) OR (credit=0 AND debit>0)),
    FOREIGN KEY (student_id) REFERENCES students(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TRIGGER ledger_no_update BEFORE UPDATE ON ledger_entries
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ledger entries are immutable';

CREATE TRIGGER ledger_no_delete BEFORE DELETE ON ledger_entries
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ledger entries are immutable';

CREATE TABLE payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    payment_no VARCHAR(30) NOT NULL UNIQUE,
    student_id INT NOT NULL,
    invoice_id INT NULL,
    method_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL CHECK (amount>0),
    external_ref VARCHAR(80) NOT NULL,
    payment_date DATE NOT NULL,
    evidence_path VARCHAR(255) NULL,
    source ENUM('officer','student','provider') NOT NULL DEFAULT 'officer',
    status ENUM('pending','verified','rejected','reversed') NOT NULL DEFAULT 'pending',
    recorded_by INT NULL,
    verified_by INT NULL,
    verified_at DATETIME NULL,
    reject_reason VARCHAR(255) NULL,
    is_disputed TINYINT(1) DEFAULT 0,
    dispute_note VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (method_id,external_ref),
    INDEX (student_id,status),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (invoice_id) REFERENCES invoices(id),
    FOREIGN KEY (method_id) REFERENCES payment_methods(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payment_allocations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    payment_id INT NOT NULL,
    invoice_item_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    UNIQUE (payment_id,invoice_item_id),
    FOREIGN KEY (payment_id) REFERENCES payments(id),
    FOREIGN KEY (invoice_item_id) REFERENCES invoice_items(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE receipts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    receipt_no VARCHAR(30) NOT NULL UNIQUE,
    payment_id INT NOT NULL UNIQUE,
    balance_after DECIMAL(14,2) NOT NULL,
    issued_by INT NULL,
    issued_at DATETIME NOT NULL,
    status ENUM('valid','cancelled') NOT NULL DEFAULT 'valid',
    FOREIGN KEY (payment_id) REFERENCES payments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payment_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    source VARCHAR(30) NOT NULL,
    external_ref VARCHAR(80) NULL,
    outcome ENUM('created','duplicate','invalid_signature','no_match','error') NOT NULL,
    detail VARCHAR(255) NULL,
    payload TEXT NULL,
    resolved TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE adjustments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    invoice_id INT NULL,
    adjustment_type ENUM('scholarship','sponsorship','discount','waiver','correction_credit','correction_debit') NOT NULL,
    amount DECIMAL(14,2) NOT NULL CHECK (amount>0),
    reason VARCHAR(255) NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    requested_by INT NOT NULL,
    approved_by INT NULL,
    decided_at DATETIME NULL,
    decision_note VARCHAR(255) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE other_charges (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    category_id INT NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    applies_to VARCHAR(100) NULL,
    semester_id INT NULL,
    effective_from DATE NOT NULL,
    status ENUM('draft','pending_approval','approved','retired') NOT NULL DEFAULT 'draft',
    created_by INT NOT NULL,
    approved_by INT NULL,
    approved_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE refund_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    request_no VARCHAR(30) NOT NULL UNIQUE,
    request_type ENUM('refund','reversal') NOT NULL,
    student_id INT NOT NULL,
    payment_id INT NULL,
    amount DECIMAL(14,2) NOT NULL CHECK (amount>0),
    reason_type ENUM('duplicate','misposted','overpayment','withdrawal','failed_external','other') NOT NULL,
    reason VARCHAR(255) NOT NULL,
    status ENUM('pending','approved','rejected','processed') NOT NULL DEFAULT 'pending',
    requested_by INT NOT NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(255) NULL,
    processed_by INT NULL,
    processed_at DATETIME NULL,
    payout_method VARCHAR(40) NULL,
    payout_ref VARCHAR(80) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE reconciliation_batches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    source VARCHAR(40) NOT NULL,
    method_id INT NULL,
    period_from DATE NOT NULL,
    period_to DATE NOT NULL,
    file_name VARCHAR(150) NULL,
    status ENUM('open','finalised') NOT NULL DEFAULT 'open',
    created_by INT NOT NULL,
    finalised_by INT NULL,
    finalised_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE reconciliation_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch_id INT NOT NULL,
    txn_date DATE NULL,
    external_ref VARCHAR(80) NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    ext_status VARCHAR(30) NULL,
    match_status ENUM('matched','not_in_edualert','amount_mismatch','duplicate','failed') NOT NULL,
    payment_id INT NULL,
    note VARCHAR(255) NULL,
    FOREIGN KEY (batch_id) REFERENCES reconciliation_batches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
