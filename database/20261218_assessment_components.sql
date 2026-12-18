ALTER TABLE assessments
    MODIFY component_type ENUM('coursework','exam','other') NOT NULL DEFAULT 'coursework';

ALTER TABLE assessment_components
    MODIFY component_type ENUM('coursework','exam','other') NOT NULL,
    ADD COLUMN IF NOT EXISTS approval_status ENUM('open','submitted','approved','returned') NOT NULL DEFAULT 'open';

ALTER TABLE assessment_component_allocations
    MODIFY component_type ENUM('coursework','exam','other') NOT NULL;
