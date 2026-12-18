ALTER TABLE users
    MODIFY COLUMN role ENUM('student','lecturer','advisor','admin','academic_registrar') NOT NULL,
    ADD COLUMN IF NOT EXISTS can_authorize_registrar_marks TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS can_manage_academic_records TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS can_manage_course_registration TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS can_manage_academic_progression TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS can_manage_academic_policies TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS can_generate_academic_reports TINYINT(1) NOT NULL DEFAULT 0;
