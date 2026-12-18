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
- Interactive quizzes are created separately from uploaded quiz files. Lecturers add questions, set opening/closing times, duration, attempt limits and result release; students take timed quizzes from **Quizzes** or their course assessment tab. Quiz times are stored in UTC and shown in East Africa Time. Lecturers can review every attempt and select which fully marked attempt counts for each student's graded course mark; that mark remains a draft in the existing approval workflow. Practice quizzes never enter official marks, and attempt selection is not random.
- Students can submit their own course-unit enrolment from **Course Enrolment** during an open period. The Academic Registrar configures each current-semester period and its credit-unit range; administrators must assign the student's curriculum and configure eligible course offerings. Enrolments are confirmed only after curriculum, prerequisite, capacity, and credit-limit checks pass.
- Administrators monitor materials and reports from **Learning Materials**. Uploaded course files are stored outside the public web root under `LEARNING_MATERIAL_STORAGE_PATH`; make sure the Apache account can create and read that directory.
