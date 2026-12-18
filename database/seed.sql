USE edualert;

SET @hash = '$2y$10$9xix5UNvHAPJxC5iePBxJuDhCK5MzvmAgtBz129C9O5HGUTqNKM6y';

INSERT INTO users (id, role, username, email, password_hash, first_name, middle_name, last_name, status) VALUES
(1,'admin','admin','admin@bsu.ac.ug',@hash,'System','', 'Administrator','active'),
(2,'advisor','advisor1','advisor1@bsu.ac.ug',@hash,'Grace','','Nakato','active'),
(3,'advisor','advisor2','advisor2@bsu.ac.ug',@hash,'Peter','','Okello','active'),
(4,'lecturer','lecturer1','lecturer1@bsu.ac.ug',@hash,'Martha','','Aine','active'),
(5,'lecturer','lecturer2','lecturer2@bsu.ac.ug',@hash,'Joseph','','Turyahikayo','active'),
(6,'lecturer','lecturer3','lecturer3@bsu.ac.ug',@hash,'Sarah','','Katusiime','active');

INSERT INTO users (role, username, email, password_hash, first_name, middle_name, last_name, status) VALUES
('student','24/BSU/BCS/1983','benson@bsu.ac.ug',@hash,'Nuwagaba','Benson','Mugisha','active'),
('student','24/BSU/BCS/1984','student2@bsu.ac.ug',@hash,'Patricia','','Namatovu','active'),
('student','24/BSU/BCS/1985','student3@bsu.ac.ug',@hash,'Isaac','','Tumusiime','active'),
('student','24/BSU/BCS/1986','student4@bsu.ac.ug',@hash,'Rebecca','','Kansiime','active'),
('student','24/BSU/BCS/1987','student5@bsu.ac.ug',@hash,'Daniel','','Mwesigwa','active'),
('student','24/BSU/BCS/1988','student6@bsu.ac.ug',@hash,'Linda','','Akello','active'),
('student','24/BSU/BCS/1989','student7@bsu.ac.ug',@hash,'Brian','','Ssemanda','active'),
('student','24/BSU/BCS/1990','student8@bsu.ac.ug',@hash,'Cathy','','Kabasinguzi','active'),
('student','24/BSU/BCS/1991','student9@bsu.ac.ug',@hash,'Eric','','Byamukama','active'),
('student','24/BSU/BCS/1992','student10@bsu.ac.ug',@hash,'Ruth','','Atukunda','active'),
('student','24/BSU/BCS/1993','student11@bsu.ac.ug',@hash,'Kevin','','Bamuhiga','active'),
('student','24/BSU/BCS/1994','student12@bsu.ac.ug',@hash,'Joan','','Nyiramahoro','active');

INSERT INTO faculties (id, code, name) VALUES
(1,'FAEST','Faculty of Agriculture, Environmental Sciences and Technology');
INSERT INTO departments (id, faculty_id, name) VALUES
(1,1,'Computer Science');
INSERT INTO programmes (id, department_id, code, name, duration_years, semesters_per_year) VALUES
(1,1,'BCS','Bachelor of Computer Science',4,2);

INSERT INTO staff (user_id, department_id, staff_number) VALUES
(4,1,'BSU-L001'),(5,1,'BSU-L002'),(6,1,'BSU-L003');

INSERT INTO students (user_id, student_number, registration_number, programme_id, campus, study_time, entry_academic_year, intake, current_year, current_semester, gender, nationality, advisor_id)
SELECT u.id,
       CASE WHEN u.username = '24/BSU/BCS/1983' THEN 'BSU399383' ELSE CONCAT('BSU399', 384 + (u.id - 8)) END,
       u.username,1,'Main Campus','Day','2024/2025','August',3,1,
       CASE WHEN u.id % 2 = 0 THEN 'Male' ELSE 'Female' END,'Ugandan',
       CASE WHEN u.id % 2 = 0 THEN 2 ELSE 3 END
FROM users u WHERE u.role='student';

UPDATE students s JOIN users u ON u.id=s.user_id
SET s.guardian_name='Mugisha Robert', s.guardian_contact='+256700000000'
WHERE u.username='24/BSU/BCS/1983';

INSERT INTO semesters (id, academic_year, name, start_date, end_date, is_current) VALUES
(1,'2025/2026','Semester One','2025-08-01','2025-12-19',0),
(2,'2025/2026','Semester Two','2026-01-19','2026-05-22',0),
(3,'2026/2027','Semester One','2026-08-03','2026-12-18',1);

INSERT INTO courses (code, name, credit_units, department_id) VALUES
('BCS3108','Internet of Things (IOT)',4.0,1),
('BCS3103','Distributed Computing',4.0,1),
('BCS3104','Web Application Development',3.0,1),
('BCS3106','Mobile Application Development',3.0,1),
('GCS1202','Contemporary Religions in the World',3.0,1),
('BCS2101','Database Systems',4.0,1),
('BCS2202','Operating Systems',4.0,1),
('BCS2301','Software Engineering',4.0,1),
('BCS2304','Computer Networks',4.0,1),
('BCS2402','Artificial Intelligence',3.0,1),
('BCS3105','Cloud Computing',3.0,1),
('BCS3201','Research Project',5.0,1);

INSERT INTO course_offerings (course_id, semester_id, lecturer_id)
SELECT c.id,3,4 + ((c.id - 1) % 3) FROM courses c;

INSERT INTO enrolments (student_id, offering_id)
SELECT s.id, co.id
FROM students s
JOIN course_offerings co
WHERE s.user_id=(SELECT id FROM users WHERE username='24/BSU/BCS/1983');

INSERT INTO grading_scales (id, name, max_points, is_active) VALUES (1,'BSU 5.0 Scale',5.0,1);
INSERT INTO grade_bands (scale_id, min_mark, max_mark, grade_letter, grade_point) VALUES
(1,80,100,'A',5.0),(1,70,79.99,'B',4.0),(1,60,69.99,'C',3.0),(1,50,59.99,'D',2.0),(1,0,49.99,'F',0.0);

INSERT INTO risk_levels (name,min_score,max_score,colour,sort_order) VALUES
('Low',0,29.99,'#5a0036',1),
('Moderate',30,49.99,'#450029',2),
('High',50,74.99,'#7a2458',3),
('Critical',75,100,'#7a2458',4);

INSERT INTO risk_settings (setting_key,setting_value,label) VALUES
('w_attendance',25,'Attendance weight'),('w_coursework',25,'Coursework weight'),
('w_trend',15,'Trend weight'),('w_cgpa',20,'CGPA weight'),
('w_missed',10,'Missed assessments weight'),('w_failed',5,'Failed or retaken courses weight'),
('min_attendance_pct',75,'Minimum attendance percentage'),('pass_mark',50,'Pass mark'),
('cgpa_warning',2.50,'CGPA warning level'),('cgpa_probation',2.00,'CGPA probation level'),
('max_single_contribution',35,'Maximum single indicator contribution'),('alert_min_score',50,'Minimum alert score');

INSERT INTO assignments (offering_id,title,description,due_at,max_marks)
SELECT co.id,'Religious Studies Essay','Submission 1','2026-12-20 05:30:00',20
FROM course_offerings co JOIN courses c ON c.id=co.course_id WHERE c.code='GCS1202';
INSERT INTO assignments (offering_id,title,description,due_at,max_marks)
SELECT co.id,'Group Presentation','Submission 2','2026-12-22 05:30:00',30
FROM course_offerings co JOIN courses c ON c.id=co.course_id WHERE c.code='GCS1202';

INSERT INTO assessments (offering_id,title,type,max_marks,weight,due_at)
SELECT co.id,'Coursework Test','test',100,40,'2026-10-10 09:00:00'
FROM course_offerings co JOIN courses c ON c.id=co.course_id WHERE c.code='BCS3108';

SET @demo_student = (SELECT id FROM students WHERE student_number='BSU399383');
SET @demo_offering = (SELECT co.id FROM course_offerings co JOIN courses c ON c.id=co.course_id WHERE c.code='BCS3108');
SET @demo_assessment = (SELECT id FROM assessments WHERE offering_id=@demo_offering AND title='Coursework Test');

INSERT INTO assessment_marks (assessment_id,enrolment_id,marks_obtained,status)
SELECT @demo_assessment,e.id,62,'marked'
FROM enrolments e WHERE e.student_id=@demo_student AND e.offering_id=@demo_offering;

INSERT INTO attendance_sessions (offering_id,session_date)
SELECT @demo_offering,DATE_ADD('2026-09-01',INTERVAL n DAY)
FROM (
    SELECT 0 n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
    UNION ALL SELECT 10 UNION ALL SELECT 11 UNION ALL SELECT 12 UNION ALL SELECT 13 UNION ALL SELECT 14 UNION ALL SELECT 15 UNION ALL SELECT 16 UNION ALL SELECT 17 UNION ALL SELECT 18 UNION ALL SELECT 19
) days;

SET @demo_enrolment = (SELECT id FROM enrolments WHERE student_id=@demo_student AND offering_id=@demo_offering);
INSERT INTO attendance_records (session_id,enrolment_id,status)
SELECT ats.id,@demo_enrolment,
       CASE
         WHEN MOD(ats.id,20) < 12 THEN 'present'
         WHEN MOD(ats.id,20) < 17 THEN 'late'
         ELSE 'absent'
       END
FROM attendance_sessions ats
WHERE ats.offering_id=@demo_offering;
