ALTER TABLE enrolment_submission_items
    ADD COLUMN IF NOT EXISTS selection_priority SMALLINT UNSIGNED NULL;
