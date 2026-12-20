# EduAlert

EduAlert is a PHP 8 + MySQL academic risk and student portal system.

## Setup

1. Start Apache and MariaDB in XAMPP.
2. Import `database/schema.sql`, then `database/seed.sql`.
3. Open `http://localhost/edualert/login.php`.
4. Use the demo password `Password@123` for every seeded account.

Demo student login: `24/BSU/BCS/1983`

## Database

The application expects a MariaDB database named `edualert`. Database credentials are configured in `config.php`.

## Notes

- Use the demo account for student portal testing.
- Risk thresholds and grade bands are database-configurable.
- Approved results are the only results used for GPA and CGPA calculations.
- Data imports accept `.xlsx` Excel workbooks and `.csv` files. For Excel workbooks, the first worksheet must contain the required header row.
- Lecturers manage course overviews, topics, and learning materials from **Course Materials**. Materials stay in draft until published or scheduled; students only see available resources for confirmed courses.
- Lecturers configure assessment components whose weights must total 100%. They must upload a task file and set a due date/time for assignments, quizzes, and tests. Existing installations should apply `database/20261218_assessment_components.sql`, `database/20261218_assessment_files.sql`, then `database/20261218_online_quizzes.sql`.
- Interactive quizzes are created separately from uploaded quiz files. Lecturers add questions, set opening/closing times, duration, attempt limits and result release; students take timed quizzes from **Quizzes** or their course assessment tab. Quiz times are stored in UTC and shown in the configured application timezone (`APP_TIMEZONE`, `Africa/Kampala` by default). Lecturers can review every attempt and select which fully marked attempt counts for each student's graded course mark; that mark remains a draft in the existing approval workflow. Practice quizzes never enter official marks, and attempt selection is not random.
- Students can submit their own course-unit enrolment from **Course Enrolment** during an open period. They rank elective choices; compulsory units are included automatically, and eligible electives are allocated in priority order, skipping full courses and choices that exceed the maximum credit limit. The request is confirmed only when compulsory, prerequisite, and minimum-credit requirements are satisfied. The Academic Registrar configures the current-semester period and credit-unit range; times are entered in East Africa Time and stored in UTC. Administrators must assign each student's curriculum and configure programme/year-eligible course offerings. Existing installations should apply `database/20261219_enrolment_priority.sql`.
- New **Registrar** accounts use explicit permissions and start with no academic access. Administrators assign and update them in **Users**. System Administrators are limited to account and permission management. Existing installations should apply `database/20261219_registrar_access.sql`. The existing **Academic Registrar** role remains available while its current workflows are migrated in phases.
- Registrar calendar, registration-window, and student-exception workflows use East Africa Time (`Africa/Kampala`). New installations seed calendar approval as disabled; set `system_settings.calendar_requires_approval` to `1` to require approval. Existing installations should apply `database/20261219_academic_calendar.sql`. Calendar publication sets the current semester and creates its default registration window.
- Administrators monitor materials and reports from **Learning Materials**. Uploaded course files are stored outside the public web root under `LEARNING_MATERIAL_STORAGE_PATH`; make sure the Apache account can create and read that directory.
