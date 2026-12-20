USE edualert;

ALTER TABLE users MODIFY role ENUM('student','lecturer','advisor','admin','academic_registrar','registrar','finance') NOT NULL;
ALTER TABLE students ADD COLUMN fee_category VARCHAR(30) NOT NULL DEFAULT 'standard';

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

DROP TRIGGER IF EXISTS ledger_no_update;
DROP TRIGGER IF EXISTS ledger_no_delete;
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

INSERT INTO fee_categories (code,name,group_type,sort_order) VALUES
('tuition','Tuition','tuition',1),
('functional','Functional Fees','functional',2),
('registration','Registration','functional',3),
('examination','Examination','functional',4),
('library','Library','functional',5),
('ict','ICT','functional',6),
('accommodation','Accommodation','other',7),
('graduation','Graduation','other',8),
('retake','Retake','other',9),
('other','Other','other',10)
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT INTO payment_methods (code,name,requires_evidence,instructions) VALUES
('bank_deposit','Bank Deposit',1,'Deposit details will be provided by the Finance Office.'),
('bank_transfer','Bank Transfer',1,'Use the approved university bank account.'),
('mobile_money','Mobile Money',1,'Use the approved university mobile money reference.'),
('cash','Cash Office',1,'Record the official cash office receipt reference.'),
('other','Other',1,'Enter the payment reference and evidence.')
ON DUPLICATE KEY UPDATE name=VALUES(name);

INSERT IGNORE INTO system_settings (setting_key,setting_value) VALUES
('invoice_due_days','30'),
('finance_separate_verify','1'),
('reminder_min_days','7'),
('payment_callback_secret',''),
('university_name','Bishop Stuart University'),
('receipt_footer','Thank you for your payment.');

SET @finance_hash='$2y$10$9xix5UNvHAPJxC5iePBxJuDhCK5MzvmAgtBz129C9O5HGUTqNKM6y';
INSERT IGNORE INTO users (role,username,email,password_hash,first_name,middle_name,last_name,status) VALUES
('finance','finance_admin','finance.admin@bsu.ac.ug',@finance_hash,'Finance','','Administrator','active'),
('finance','finance_officer','finance.officer@bsu.ac.ug',@finance_hash,'Finance','','Officer','active'),
('finance','cashier','cashier@bsu.ac.ug',@finance_hash,'Finance','','Cashier','active'),
('finance','finance_approver','finance.approver@bsu.ac.ug',@finance_hash,'Finance','','Approver','active'),
('finance','finance_auditor','finance.auditor@bsu.ac.ug',@finance_hash,'Finance','','Auditor','active');

INSERT IGNORE INTO user_permissions (user_id,permission,granted_by)
SELECT u.id,p.permission,(SELECT id FROM users WHERE username='admin' LIMIT 1)
FROM users u JOIN (
    SELECT 'finance_admin' username,'view_financial_dashboard' permission UNION ALL
    SELECT 'finance_admin','manage_fee_structures' UNION ALL
    SELECT 'finance_admin','manage_other_charges' UNION ALL
    SELECT 'finance_admin','manage_student_accounts' UNION ALL
    SELECT 'finance_admin','generate_financial_reports' UNION ALL
    SELECT 'finance_officer','view_financial_dashboard' UNION ALL
    SELECT 'finance_officer','generate_invoices' UNION ALL
    SELECT 'finance_officer','manage_student_accounts' UNION ALL
    SELECT 'finance_officer','manage_financial_adjustments' UNION ALL
    SELECT 'finance_officer','generate_financial_reports' UNION ALL
    SELECT 'cashier','view_financial_dashboard' UNION ALL
    SELECT 'cashier','record_payments' UNION ALL
    SELECT 'cashier','issue_receipts' UNION ALL
    SELECT 'finance_approver','view_financial_dashboard' UNION ALL
    SELECT 'finance_approver','approve_fee_structures' UNION ALL
    SELECT 'finance_approver','approve_adjustments' UNION ALL
    SELECT 'finance_approver','approve_refunds' UNION ALL
    SELECT 'finance_approver','verify_payments' UNION ALL
    SELECT 'finance_approver','process_refunds' UNION ALL
    SELECT 'finance_auditor','view_financial_dashboard' UNION ALL
    SELECT 'finance_auditor','view_financial_audit_logs' UNION ALL
    SELECT 'finance_auditor','manage_reconciliation' UNION ALL
    SELECT 'finance_auditor','generate_financial_reports'
) p ON p.username=u.username;


