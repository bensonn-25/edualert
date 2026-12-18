ALTER TABLE users
    ADD COLUMN IF NOT EXISTS can_approve_marks TINYINT(1) NOT NULL DEFAULT 0;

ALTER TABLE assessments
    MODIFY type ENUM('quiz','test','assignment','coursework','exam','practical') NOT NULL,
    ADD COLUMN IF NOT EXISTS component_type ENUM('coursework','exam') NOT NULL DEFAULT 'coursework',
    ADD COLUMN IF NOT EXISTS publication_status ENUM('draft','published','closed','archived') NOT NULL DEFAULT 'published',
    ADD COLUMN IF NOT EXISTS created_by INT NULL,
    ADD COLUMN IF NOT EXISTS created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP;

UPDATE assessments SET component_type=IF(type='exam','exam','coursework');
UPDATE assessments a
JOIN (
    SELECT offering_id,component_type,SUM(weight) AS total_weight
    FROM assessments
    GROUP BY offering_id,component_type
) totals ON totals.offering_id=a.offering_id AND totals.component_type=a.component_type
SET a.weight=ROUND(a.weight*100/totals.total_weight,2)
WHERE totals.total_weight>0;

ALTER TABLE assessment_marks
    MODIFY status ENUM('pending','submitted','marked','missed','excused','exempted','confirmed_zero','cancelled') NOT NULL DEFAULT 'pending',
    ADD COLUMN IF NOT EXISTS approval_status ENUM('draft','submitted','returned','approved','published') NOT NULL DEFAULT 'draft',
    ADD COLUMN IF NOT EXISTS structure_id INT NULL,
    ADD COLUMN IF NOT EXISTS feedback TEXT NULL,
    ADD COLUMN IF NOT EXISTS entered_by INT NULL,
    ADD COLUMN IF NOT EXISTS approved_by INT NULL,
    ADD COLUMN IF NOT EXISTS approved_at TIMESTAMP NULL;

UPDATE assessment_marks
SET approval_status='published'
WHERE status IN ('marked','missed','excused');

ALTER TABLE results
    MODIFY status ENUM('provisional','submitted','returned','approved') NOT NULL DEFAULT 'provisional',
    ADD COLUMN IF NOT EXISTS submitted_by INT NULL,
    ADD COLUMN IF NOT EXISTS submitted_at TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS approved_by INT NULL,
    ADD COLUMN IF NOT EXISTS approved_at TIMESTAMP NULL,
    ADD COLUMN IF NOT EXISTS review_comment VARCHAR(1000) NULL;

ALTER TABLE assignments
    ADD COLUMN IF NOT EXISTS assessment_id INT NULL UNIQUE,
    ADD COLUMN IF NOT EXISTS publication_status ENUM('draft','published','closed','archived') NOT NULL DEFAULT 'published';

CREATE TABLE IF NOT EXISTS result_change_history (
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

CREATE TABLE IF NOT EXISTS assessment_structures (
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

CREATE TABLE IF NOT EXISTS assessment_components (
    id INT AUTO_INCREMENT PRIMARY KEY,
    structure_id INT NOT NULL,
    component_name VARCHAR(100) NOT NULL,
    component_type ENUM('coursework','exam') NOT NULL,
    component_weight DECIMAL(5,2) NOT NULL,
    calculation_method ENUM('weighted_average') NOT NULL DEFAULT 'weighted_average',
    FOREIGN KEY (structure_id) REFERENCES assessment_structures(id),
    UNIQUE (structure_id, component_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS assessment_component_allocations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    structure_id INT NOT NULL,
    assessment_id INT NOT NULL,
    component_type ENUM('coursework','exam') NOT NULL,
    allocation_weight DECIMAL(5,2) NOT NULL,
    FOREIGN KEY (structure_id) REFERENCES assessment_structures(id),
    FOREIGN KEY (assessment_id) REFERENCES assessments(id),
    UNIQUE (structure_id, assessment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO assessment_structures (offering_id,version_number,status,created_by,activated_at)
SELECT co.id,1,'active',co.lecturer_id,CURRENT_TIMESTAMP
FROM course_offerings co
WHERE co.lecturer_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM assessment_structures existing
      WHERE existing.offering_id=co.id
  );

INSERT INTO assessment_components (structure_id,component_name,component_type,component_weight)
SELECT st.id,'Coursework','coursework',40
FROM assessment_structures st
WHERE st.status='active'
  AND NOT EXISTS (
      SELECT 1 FROM assessment_components ac
      WHERE ac.structure_id=st.id AND ac.component_type='coursework'
  );

INSERT INTO assessment_components (structure_id,component_name,component_type,component_weight)
SELECT st.id,'Final Examination','exam',60
FROM assessment_structures st
WHERE st.status='active'
  AND NOT EXISTS (
      SELECT 1 FROM assessment_components ac
      WHERE ac.structure_id=st.id AND ac.component_type='exam'
  );

INSERT INTO assessment_component_allocations (structure_id,assessment_id,component_type,allocation_weight)
SELECT st.id,a.id,a.component_type,a.weight
FROM assessments a
JOIN assessment_structures st ON st.offering_id=a.offering_id AND st.status='active'
WHERE NOT EXISTS (
    SELECT 1 FROM assessment_component_allocations allocation
    WHERE allocation.structure_id=st.id AND allocation.assessment_id=a.id
);

UPDATE assessment_marks am
JOIN assessments a ON a.id=am.assessment_id
JOIN assessment_structures st ON st.offering_id=a.offering_id AND st.status='active'
SET am.structure_id=st.id
WHERE am.structure_id IS NULL;

CREATE TABLE IF NOT EXISTS assessment_mark_sheets (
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

ALTER TABLE assessment_mark_sheets
    ADD COLUMN IF NOT EXISTS structure_id INT NULL;

CREATE TABLE IF NOT EXISTS assessment_mark_sheet_items (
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

CREATE TABLE IF NOT EXISTS assessment_approval_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    mark_sheet_id INT NOT NULL,
    reviewer_id INT NOT NULL,
    decision ENUM('approved','returned','published') NOT NULL,
    decision_reason VARCHAR(1000) NULL,
    decision_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (mark_sheet_id) REFERENCES assessment_mark_sheets(id),
    FOREIGN KEY (reviewer_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS assessment_mark_changes (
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

CREATE TABLE IF NOT EXISTS assessment_mark_correction_requests (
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
