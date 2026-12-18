# EduAlert: Build Specification (`build_spec.md`)

> **Audience:** an AI coding assistant working inside VS Code (Copilot, Claude Code, Cursor, etc.) plus the developer driving it.
> **Goal:** build the complete EduAlert system, phase by phase, with simple, readable, low-volume code.
> **Stack:** PHP 8 + MySQL + vanilla JavaScript + Bootstrap 5. No frameworks, no Python, no build tools.

---

## 0. How the AI must use this file

1. Read the whole file once, then build **one phase at a time** (Section 14). Finish and test a phase before starting the next.
2. After each phase, list the files you created and give the developer a short manual test checklist.
3. Follow the **Coding Rules** (Section 2) strictly. When in doubt, choose the simpler option.
4. Do not invent features that are not in this file. Do not add libraries beyond those listed.
5. If something is unclear, make the simplest reasonable assumption, write it as a `// ASSUMPTION:` comment, and continue.
6. Never hardcode grade scales, thresholds, weights or risk bands. They live in the database (Section 5.4 and 5.9) and are edited by the admin.

---

## 1. Project overview

**EduAlert** is a standalone web platform for a university (reference institution: **Bishop Stuart University, BSU**) that:

1. Shows **where the student is now** (marks, attendance, CGPA).
2. Calculates a **continuous academic risk score (0 to 100%)** with a risk level.
3. **Explains why** (contributing factors, in plain words).
4. **Projects where the student is heading** (next-period risk).
5. Lets advisors run **interventions** and checks whether they worked.

It also includes the everyday student-portal features visible in the reference screenshots (dashboard, courses, assignments, results, timetable, registration track, inbox) so it feels like a real university portal.

### What EduAlert is not

- Not a replacement for the official university results system.
- The risk score is **decision support only**. Advisors can review and override it. No chatbot decides risk.

### Roles

| Role | Purpose |
|---|---|
| `student` | See own performance, risk, explanations, alerts, intervention plans, courses, results |
| `lecturer` | Manage own course offerings: assessments, marks, attendance, materials, assignments |
| `advisor` | Monitor assigned students, review risk, create and track interventions |
| `admin` | Manage users, academic structure, grading, risk settings, imports, reports, audit |

---

## 2. Tech stack and coding rules

### 2.1 Stack

| Layer | Choice |
|---|---|
| Server | PHP 8.1+, procedural style with small helper files (no framework, no Composer needed) |
| Database access | **PDO** with prepared statements only |
| Database | MySQL 8 / MariaDB (XAMPP), InnoDB, `utf8mb4` |
| Frontend | HTML, Bootstrap 5.3 (CDN), Bootstrap Icons (CDN), vanilla JS (`fetch`), Chart.js (CDN) |
| Fonts | Google Fonts: **Montserrat** (headings) and **Inter** (body) |
| Dev environment | VS Code + XAMPP, project in `htdocs/edualert` |

### 2.2 Coding rules (strict)

1. **Simple over clever.** No design patterns for their own sake. No abstract classes, no dependency injection, no ORM.
2. **One page = one PHP file** that does: auth check, handle POST, load data, include header, render HTML, include footer.
3. **Reusable code lives in `/includes`** as plain functions (`db.php`, `auth.php`, `helpers.php`, `risk.php`, `grading.php`).
4. **Short functions** (about 30 lines max), one job each, clear names (`calculate_cgpa()`, `get_student_risk()`).
5. **Always use prepared statements.** Never concatenate user input into SQL.
6. **Escape all output** with the `e()` helper (`htmlspecialchars`).
7. **CSRF token** on every POST form (`csrf_field()` and `csrf_check()` helpers).
8. **JavaScript:** one small file per feature in `/assets/js`, using `fetch` with JSON. No jQuery.
9. **Comments:** one short comment above each function explaining purpose. No noise comments.
10. **No duplicated markup.** Layout comes from `includes/header.php`, `sidebar.php`, `footer.php`.
11. **Formatting:** 4-space indentation, `snake_case` for PHP functions and DB columns, `kebab-case` for CSS classes and file names.
12. **Errors:** show friendly messages to users, log details with `error_log()`. Never show raw SQL errors.

---

## 3. Folder structure

```
edualert/
├── index.php                 # redirects to login or role dashboard
├── login.php
├── logout.php
├── config.php                # DB credentials, app name, base URL
├── includes/
│   ├── db.php                # PDO connection + db_all(), db_one(), db_run()
│   ├── auth.php              # session, require_login(), require_role(), current_user()
│   ├── helpers.php           # e(), csrf_*, flash(), redirect(), paginate(), audit_log()
│   ├── grading.php           # grade lookup, GPA and CGPA calculation
│   ├── risk.php              # risk engine (Section 6)
│   ├── header.php            # <head>, top bar
│   ├── sidebar.php           # maroon sidebar, menu per role
│   └── footer.php            # scripts
├── student/
│   ├── dashboard.php
│   ├── risk.php              # full risk report with explanation and trend
│   ├── courses.php           # my courses
│   ├── course.php            # one course: materials, assignments, marks
│   ├── assignments.php
│   ├── results.php           # results and CGPA
│   ├── timetable.php
│   ├── registration.php      # registration track (year/semester cards)
│   ├── profile.php           # bio data
│   ├── interventions.php     # my support plans
│   ├── inbox.php
│   └── help.php
├── lecturer/
│   ├── dashboard.php
│   ├── offerings.php         # my courses this semester
│   ├── assessments.php       # create assessments
│   ├── marks.php             # enter marks (grid)
│   ├── attendance.php        # take attendance
│   ├── materials.php
│   └── assignments.php
├── advisor/
│   ├── dashboard.php         # at-risk list and stats
│   ├── student.php           # one student's full risk history
│   ├── interventions.php     # list and create
│   └── intervention.php      # one plan: actions and follow-ups
├── admin/
│   ├── dashboard.php
│   ├── users.php
│   ├── structure.php         # faculties, departments, programmes, courses, semesters
│   ├── offerings.php         # assign lecturers, enrol students
│   ├── grading.php           # scales and bands
│   ├── risk_settings.php     # weights and thresholds
│   ├── import.php            # CSV import
│   ├── reports.php
│   └── audit.php
├── api/                      # small JSON endpoints used by fetch()
│   ├── risk_run.php          # recalculate risk for a student or all
│   ├── notifications.php
│   └── chart_data.php
├── assets/
│   ├── css/app.css
│   ├── js/app.js             # sidebar toggle, confirm dialogs, notifications bell
│   ├── js/charts.js
│   └── img/                  # logo.png, default-avatar.png
├── database/
│   ├── schema.sql
│   └── seed.sql
└── uploads/                  # materials, submissions (block PHP execution here)
```

---

## 4. UI and design system (taken from the provided screenshots)

The UI must closely match the BSU portal screenshots: **maroon sidebar, white content area, light grey-blue page background, yellow accent cards, soft rounded cards.**

### 4.1 CSS variables (`assets/css/app.css`)

```css
:root {
    --maroon:        #5a0036;   /* sidebar, primary buttons */
    --maroon-dark:   #450029;   /* hover, pressed */
    --maroon-active: rgba(255,255,255,.14); /* active sidebar item background */
    --yellow:        #f4cd2a;   /* accent cards (registration track) */
    --page-bg:       #f1f4f8;   /* main page background */
    --card-bg:       #ffffff;
    --border:        #e5e7eb;
    --text:          #1f2937;
    --muted:         #6b7280;

    --success:       #16a34a;   /* "Active" badge, low risk */
    --info:          #2563eb;   /* links, active tab underline */
    --purple:        #7c3aed;   /* small "NO" style badges */
    --danger:        #dc2626;   /* due-date pills, high risk */
    --warning:       #d97706;   /* moderate risk */

    --radius:        12px;
    --shadow:        0 1px 3px rgba(0,0,0,.08);
}
body { font-family: 'Inter', sans-serif; background: var(--page-bg); color: var(--text); }
h1, h2, h3, .brand { font-family: 'Montserrat', sans-serif; font-weight: 700; }
.btn-maroon { background: var(--maroon); color: #fff; border: 0; }
.btn-maroon:hover { background: var(--maroon-dark); color: #fff; }
.card { border: 1px solid var(--border); border-radius: var(--radius); box-shadow: var(--shadow); }
```

### 4.2 Layout

```
┌────────────┬──────────────────────────────────────────────┐
│  SIDEBAR   │  TOP BAR: page title | search | bell | user  │
│  (maroon)  ├──────────────────────────────────────────────┤
│  260px     │  PAGE CONTENT (cards on --page-bg)           │
│            │                                              │
│  avatar    │                                              │
│  name      │                                              │
│  reg no    │                                              │
│  menu...   │                                              │
│  Logout    │                                              │
└────────────┴──────────────────────────────────────────────┘
```

- **Sidebar** (fixed, 260px, background `--maroon`, white text):
  - Top: circular avatar (80px, white border), **student name in bold caps**, registration number below (e.g. `24/BSU/BCS/1983`). For staff show name and role.
  - Menu items: Bootstrap Icon + label, 48px height, padding 12px 20px. Active item has `--maroon-active` background and a 3px left border in purple/white.
  - Bottom: **Logout** in yellow text with icon.
  - On screens below 992px the sidebar collapses into an off-canvas drawer toggled by a hamburger button.
- **Top bar** (white, 64px): page title on the left; on the right a notification bell with a red count badge, and a user chip (initials circle, name, registration number).
- **Cards:** white, 1px `--border`, radius 12px, subtle shadow, 24px padding.

### 4.3 Menu per role

| Student | Lecturer | Advisor | Admin |
|---|---|---|---|
| Dashboard | Dashboard | Dashboard | Dashboard |
| My Risk | My Courses | My Students | Users |
| My Courses | Assessments | Interventions | Academic Structure |
| Assignments | Marks | Inbox | Course Offerings |
| Results | Attendance | | Grading Scales |
| Time Tables | Materials | | Risk Settings |
| Registration | Assignments | | Data Import |
| Interventions | Inbox | | Reports |
| Calendar | | | Audit Log |
| Inbox | | | |
| Settings | | | |
| Help & Support | | | |

### 4.4 Reusable UI components

| Component | Look (from screenshots) |
|---|---|
| **Stat card** | White card, left: 48px rounded square icon with soft tint (purple, green, yellow, blue), right: big number and small grey label. Four per row on desktop. |
| **Course card** | Icon square, course code (bold), course name (grey caps), thin maroon progress bar, "Progress" label with percentage on the right. Two per row. |
| **Deadline item** | Light grey rounded row: yellow icon square, title (bold), course code with book icon, red pill "Due: Oct 20, 5:30 AM". |
| **Empty state** | Centered grey icon, bold message ("No classes scheduled for today"), grey hint below. Used everywhere a list is empty. |
| **Registration card** | Yellow (`--yellow`) left block with "Year 3" and "Semester One" in the middle; right block with label/value pairs (Registered by, Card printed, Provisional expiry, Comment). Small purple "NO" badge. Date label above each card (`17-OCT-2026`). |
| **Tabs** | Icon above label, active tab has blue text and 3px blue bottom border (Bio Data, Registration Track, Enrollment Track, Invoices...). |
| **Status badge** | Green pill with dot: `ACTIVE`. Light green "Fully registered". |
| **Filter card** | Grey header "Select Filters" with funnel icon; selects in a 3-column row; buttons: maroon **Generate**, outlined purple **Reset**. |
| **Info grid** | Section header with grey background and icon ("PERSONAL DETAILS"); cells with tiny grey caps label above bold value. |

### 4.5 Risk banner (key component, from screenshot)

A wide rounded banner at the top of `student/risk.php`, `student/dashboard.php` and `advisor/student.php`:

```
┌──────────────────────────────────────────────────────────────────────┐
│ CALCULATED ACADEMIC RISK SCORE                      ( MODERATE RISK ) │
│ 42.04 %                                                              │
│ Classification thresholds: 0–29 Low · 30–49 Moderate · 50–74 High ·  │
│ 75–100 Critical                                                      │
└──────────────────────────────────────────────────────────────────────┘
```

- Large score (about 56px, white, Montserrat bold) with a small `%`.
- Pill on the right: translucent white background, white border, white bold text.
- Gradient background by level (left to right):

| Level | Gradient | Score range |
|---|---|---|
| Low | `#14532d` to `#16a34a` | 0 to 29 |
| Moderate | `#7c3a12` to `#d97706` | 30 to 49 |
| High | `#7f1d1d` to `#dc2626` | 50 to 74 |
| Critical | `#3b0a2f` to `#9f1239` | 75 to 100 |

- The threshold text is **generated from the database** (`risk_levels` table), not hardcoded.

---

## 5. Database

Create `database/schema.sql`. Keep it normalized but compact. All tables use `id` as the primary key, InnoDB, utf8mb4.

### 5.1 Users and profiles

```sql
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    role ENUM('student','lecturer','advisor','admin') NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,      -- students: registration number or student number
    email VARCHAR(120) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(60) NOT NULL,
    middle_name VARCHAR(60) NULL,
    last_name VARCHAR(60) NOT NULL,
    phone VARCHAR(30) NULL,
    photo VARCHAR(255) NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE faculties   (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(20), name VARCHAR(150));
CREATE TABLE departments (id INT AUTO_INCREMENT PRIMARY KEY, faculty_id INT, name VARCHAR(150),
    FOREIGN KEY (faculty_id) REFERENCES faculties(id));
CREATE TABLE programmes  (id INT AUTO_INCREMENT PRIMARY KEY, department_id INT, code VARCHAR(20),
    name VARCHAR(150), duration_years TINYINT, semesters_per_year TINYINT DEFAULT 2,
    FOREIGN KEY (department_id) REFERENCES departments(id));

CREATE TABLE students (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    student_number VARCHAR(30) NOT NULL UNIQUE,        -- e.g. BSU399383
    registration_number VARCHAR(40) NOT NULL UNIQUE,   -- e.g. 24/BSU/BCS/1983
    programme_id INT NOT NULL,
    campus VARCHAR(60) DEFAULT 'Main Campus',
    study_time ENUM('Day','Evening','Weekend','Distance') DEFAULT 'Day',
    entry_academic_year VARCHAR(9),                    -- 2024/2025
    intake VARCHAR(20),                                -- August
    current_year TINYINT DEFAULT 1,
    current_semester TINYINT DEFAULT 1,
    gender ENUM('Male','Female') NULL,
    date_of_birth DATE NULL,
    nationality VARCHAR(60) NULL,
    guardian_name VARCHAR(120) NULL,
    guardian_contact VARCHAR(30) NULL,
    advisor_id INT NULL,                               -- users.id of advisor
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (programme_id) REFERENCES programmes(id),
    FOREIGN KEY (advisor_id) REFERENCES users(id)
);

CREATE TABLE staff (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    department_id INT NULL,
    staff_number VARCHAR(30) UNIQUE,
    FOREIGN KEY (user_id) REFERENCES users(id),
    FOREIGN KEY (department_id) REFERENCES departments(id)
);
```

### 5.2 Academic structure

```sql
CREATE TABLE courses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,      -- BCS3108
    name VARCHAR(150) NOT NULL,
    credit_units DECIMAL(3,1) NOT NULL,
    department_id INT NULL
);

CREATE TABLE semesters (
    id INT AUTO_INCREMENT PRIMARY KEY,
    academic_year VARCHAR(9) NOT NULL,     -- 2026/2027
    name VARCHAR(30) NOT NULL,             -- Semester One
    start_date DATE, end_date DATE,
    is_current TINYINT(1) DEFAULT 0
);

CREATE TABLE course_offerings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    course_id INT NOT NULL, semester_id INT NOT NULL, lecturer_id INT NOT NULL,
    FOREIGN KEY (course_id) REFERENCES courses(id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    FOREIGN KEY (lecturer_id) REFERENCES users(id),
    UNIQUE (course_id, semester_id, lecturer_id)
);

CREATE TABLE enrolments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL, offering_id INT NOT NULL,
    is_retake TINYINT(1) DEFAULT 0,
    status ENUM('enrolled','withdrawn') DEFAULT 'enrolled',
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id),
    UNIQUE (student_id, offering_id)
);

CREATE TABLE registrations (          -- "Registration Track" cards
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL, study_year TINYINT, semester_name VARCHAR(30),
    registered_by VARCHAR(100) NULL, card_printed TINYINT(1) DEFAULT 0,
    provisional_expiry DATE NULL, comment VARCHAR(255) NULL,
    registered_on DATE NOT NULL,
    FOREIGN KEY (student_id) REFERENCES students(id)
);
```

### 5.3 Assessments, marks, attendance, results

```sql
CREATE TABLE assessments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL,
    title VARCHAR(120) NOT NULL,
    type ENUM('test','assignment','coursework','exam') NOT NULL,
    max_marks DECIMAL(5,2) NOT NULL,
    weight DECIMAL(5,2) NOT NULL,          -- percentage of final mark
    due_at DATETIME NULL,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id)
);

CREATE TABLE assessment_marks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_id INT NOT NULL, enrolment_id INT NOT NULL,
    marks_obtained DECIMAL(5,2) NULL,      -- NULL = not marked yet
    status ENUM('marked','missed','excused') DEFAULT 'marked',
    entered_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (assessment_id) REFERENCES assessments(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    UNIQUE (assessment_id, enrolment_id)
);

CREATE TABLE attendance_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    offering_id INT NOT NULL, session_date DATE NOT NULL,
    FOREIGN KEY (offering_id) REFERENCES course_offerings(id)
);
CREATE TABLE attendance_records (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_id INT NOT NULL, enrolment_id INT NOT NULL,
    status ENUM('present','late','absent','excused') NOT NULL,
    FOREIGN KEY (session_id) REFERENCES attendance_sessions(id),
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id),
    UNIQUE (session_id, enrolment_id)
);

CREATE TABLE results (                  -- official course results only
    id INT AUTO_INCREMENT PRIMARY KEY,
    enrolment_id INT NOT NULL UNIQUE,
    final_mark DECIMAL(5,2) NOT NULL,
    grade VARCHAR(3) NOT NULL,
    grade_point DECIMAL(3,2) NOT NULL,
    status ENUM('provisional','approved') DEFAULT 'provisional',
    FOREIGN KEY (enrolment_id) REFERENCES enrolments(id)
);

CREATE TABLE semester_summaries (       -- cached GPA/CGPA per student per semester
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL, semester_id INT NOT NULL,
    semester_gpa DECIMAL(4,2), cgpa DECIMAL(4,2),
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (semester_id) REFERENCES semesters(id),
    UNIQUE (student_id, semester_id)
);
```

Only `approved` results count toward CGPA. Marks that are not `approved` are never treated as final.

### 5.4 Configurable grading

```sql
CREATE TABLE grading_scales (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL, max_points DECIMAL(3,1) NOT NULL,   -- 5.0 or 4.0
    is_active TINYINT(1) DEFAULT 0
);
CREATE TABLE grade_bands (
    id INT AUTO_INCREMENT PRIMARY KEY, scale_id INT NOT NULL,
    min_mark DECIMAL(5,2) NOT NULL, max_mark DECIMAL(5,2) NOT NULL,
    grade_letter VARCHAR(3) NOT NULL, grade_point DECIMAL(3,2) NOT NULL,
    FOREIGN KEY (scale_id) REFERENCES grading_scales(id)
);
```

Seed example (illustrative, editable by admin): 80-100 A 5.0, 70-79 B 4.0, 60-69 C 3.0, 50-59 D 2.0, 0-49 F 0.0.

### 5.5 Risk tables

```sql
CREATE TABLE risk_levels (               -- drives the banner thresholds
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(20) NOT NULL,           -- Low, Moderate, High, Critical
    min_score DECIMAL(5,2) NOT NULL, max_score DECIMAL(5,2) NOT NULL,
    colour VARCHAR(20) NOT NULL, sort_order TINYINT
);

CREATE TABLE risk_assessments (          -- one row per calculation, never overwritten
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL,
    semester_id INT NOT NULL,
    risk_score DECIMAL(5,2) NOT NULL,        -- current risk 0..100
    risk_level VARCHAR(20) NOT NULL,
    projected_score DECIMAL(5,2) NULL,       -- next-period risk
    projected_level VARCHAR(20) NULL,
    confidence DECIMAL(5,2) NOT NULL,        -- data completeness 0..100
    trigger_event VARCHAR(60) NULL,          -- e.g. 'marks_entered', 'manual', 'import'
    calculated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (student_id) REFERENCES students(id),
    INDEX (student_id, calculated_at)
);

CREATE TABLE risk_factors (              -- explanation rows for each assessment
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_id INT NOT NULL,              -- risk_assessments.id
    factor_key VARCHAR(40) NOT NULL,         -- attendance, coursework_trend ...
    raw_value VARCHAR(60) NULL,              -- "62% attendance"
    sub_score DECIMAL(5,2) NULL,             -- 0..100
    weight DECIMAL(5,2) NOT NULL,
    contribution DECIMAL(5,2) NOT NULL,      -- points added to total
    message VARCHAR(255) NOT NULL,           -- plain-language explanation
    FOREIGN KEY (assessment_id) REFERENCES risk_assessments(id)
);

CREATE TABLE risk_reviews (              -- advisor challenge / override
    id INT AUTO_INCREMENT PRIMARY KEY,
    assessment_id INT NOT NULL, advisor_id INT NOT NULL,
    decision ENUM('agree','disagree') NOT NULL,
    comment VARCHAR(500), reviewed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (assessment_id) REFERENCES risk_assessments(id)
);

CREATE TABLE risk_settings (             -- weights and thresholds, editable in admin
    setting_key VARCHAR(40) PRIMARY KEY, setting_value DECIMAL(8,2) NOT NULL, label VARCHAR(120)
);
```

### 5.6 Alerts and interventions

```sql
CREATE TABLE alerts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL, assessment_id INT NULL,
    level VARCHAR(20) NOT NULL, message VARCHAR(255) NOT NULL,
    status ENUM('open','acknowledged','closed') DEFAULT 'open',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE interventions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT NOT NULL, advisor_id INT NOT NULL, alert_id INT NULL,
    type ENUM('counselling','tutoring','attendance_plan','study_plan','referral','other') NOT NULL,
    description TEXT NOT NULL,
    score_at_start DECIMAL(5,2) NULL,        -- risk when started (for effectiveness check)
    status ENUM('open','in_progress','completed','cancelled') DEFAULT 'open',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, closed_at DATETIME NULL
);
CREATE TABLE intervention_actions (
    id INT AUTO_INCREMENT PRIMARY KEY, intervention_id INT NOT NULL,
    description VARCHAR(255) NOT NULL, due_date DATE NULL,
    status ENUM('pending','done') DEFAULT 'pending'
);
CREATE TABLE intervention_followups (
    id INT AUTO_INCREMENT PRIMARY KEY, intervention_id INT NOT NULL,
    followup_date DATE NOT NULL, notes TEXT, outcome ENUM('improving','same','worse') NOT NULL
);
```

### 5.7 Portal features (e-learning, messages, calendar, support)

```sql
CREATE TABLE materials (id INT AUTO_INCREMENT PRIMARY KEY, offering_id INT, title VARCHAR(150),
    file_path VARCHAR(255), uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE assignments (id INT AUTO_INCREMENT PRIMARY KEY, offering_id INT, title VARCHAR(150),
    description TEXT, due_at DATETIME, max_marks DECIMAL(5,2));
CREATE TABLE submissions (id INT AUTO_INCREMENT PRIMARY KEY, assignment_id INT, student_id INT,
    file_path VARCHAR(255), submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    marks DECIMAL(5,2) NULL, UNIQUE (assignment_id, student_id));
CREATE TABLE timetable_slots (id INT AUTO_INCREMENT PRIMARY KEY, offering_id INT,
    day_of_week TINYINT, start_time TIME, end_time TIME, room VARCHAR(60));
CREATE TABLE calendar_events (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(150),
    event_date DATE, description VARCHAR(255));
CREATE TABLE messages (id INT AUTO_INCREMENT PRIMARY KEY, from_user INT, to_user INT,
    subject VARCHAR(150), body TEXT, is_read TINYINT(1) DEFAULT 0, sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE notifications (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, message VARCHAR(255),
    link VARCHAR(255), is_read TINYINT(1) DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE support_tickets (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT, subject VARCHAR(150),
    message TEXT, status ENUM('open','closed') DEFAULT 'open', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
```

### 5.8 Admin tables

```sql
CREATE TABLE audit_logs (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, action VARCHAR(60),
    details VARCHAR(500), ip VARCHAR(45), created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE import_batches (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(30), filename VARCHAR(150),
    total_rows INT, saved_rows INT, failed_rows INT, user_id INT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP);
CREATE TABLE import_errors (id INT AUTO_INCREMENT PRIMARY KEY, batch_id INT, row_number INT, reason VARCHAR(255));
```

### 5.9 Seed data (`database/seed.sql`)

Provide enough data to demo every screen:

- 1 admin, 2 advisors, 3 lecturers, **12 students** (include the demo student below).
- Faculty `FAEST - Faculty of Agriculture, Environmental Sciences and Technology`, programme `BCS - Bachelor of Computer Science`.
- Courses (codes from the screenshots): `BCS3108 Internet of Things (IOT)`, `BCS3103 Distributed Computing`, `BCS3104`, `BCS3106`, `GCS1202 Contemporary Religions in the World`, plus about 7 more so the demo student has **12 enrolled courses**.
- Semesters: `2025/2026 Semester One`, `Semester Two`, `2026/2027 Semester One (current)`.
- Grading scale (illustrative) and **risk levels**: Low 0-29, Moderate 30-49, High 50-74, Critical 75-100.
- **Demo student:** Nuwagaba Benson, student number `BSU399383`, registration `24/BSU/BCS/1983`, BCS, Main Campus, Day, entry 2024/2025, intake August, Year 3 Semester 1. Registration cards matching the screenshot (Year 1 Sem 1 and 2, Year 2 Sem 1 and 2, Year 3 Sem 1 on `17-OCT-2026`).
- Marks and attendance chosen so Benson's calculated risk is **about 42%, Moderate**.
- Two pending assignment deadlines on GCS1202 so the "Upcoming Deadlines" panel is populated.
- Demo password for all seed users: `Password@123` (hash it with `password_hash`).

`risk_settings` seed rows are listed in Section 6.2.

---

## 6. Risk engine (`includes/risk.php`)

All in PHP. **No Python service and no external ML library.** The engine is a transparent weighted score plus a simple projection. This is easier to explain to advisors, easier to maintain, and works with little historical data.

### 6.1 Principles (must be enforced in code)

1. Every calculation inserts a **new row** in `risk_assessments` (history is never overwritten).
2. **Missing data is not poor performance.** If an indicator has no data, skip it and re-scale the remaining weights to total 100. Lower the `confidence` value.
3. **One bad result cannot make a student High.** Cap any single indicator's contribution (`max_single_contribution`, default 35 points) and require at least **2 indicators** above 40 sub-score for the level to be High or Critical; otherwise cap the final score at 49.
4. Only `approved` results count in CGPA. Provisional marks are used only for coursework trend.
5. Every score comes with `risk_factors` rows and plain-language messages.
6. Advisors can record `risk_reviews` (agree or disagree). A disagreement is shown beside the score but never silently changes it.

### 6.2 Indicators and default weights (`risk_settings`)

| `setting_key` | Default | Meaning |
|---|---|---|
| `w_attendance` | 25 | Weight of attendance indicator |
| `w_coursework` | 25 | Weight of coursework average |
| `w_trend` | 15 | Weight of decline across recent assessments |
| `w_cgpa` | 20 | Weight of CGPA proximity to thresholds |
| `w_missed` | 10 | Weight of missed assessments |
| `w_failed` | 5 | Weight of failed or retaken courses |
| `min_attendance_pct` | 75 | Below this attendance starts to raise risk |
| `pass_mark` | 50 | Coursework pass mark |
| `cgpa_warning` | 2.50 | CGPA warning level (on active scale) |
| `cgpa_probation` | 2.00 | CGPA probation level |
| `max_single_contribution` | 35 | Cap per indicator in points |
| `alert_min_score` | 50 | Create alert when score reaches this |

Weights must add up to 100; the admin page validates this.

### 6.3 Sub-score formulas (each returns 0 to 100, higher = riskier)

```
attendance_sub  = clamp((min_attendance_pct - attendance_pct) / min_attendance_pct * 100 * 2, 0, 100)
                  # 75% or more => 0; 50% => 66; 37.5% or less => 100
coursework_sub  = clamp((pass_mark - coursework_avg_pct) / pass_mark * 100, 0, 100)
                  # coursework_avg_pct = weighted average of marked assessments
trend_sub       = clamp(drop_points * 4, 0, 100)
                  # drop_points = average of earlier assessments minus average of the latest 2
                  # no drop => 0
cgpa_sub        = 0   if cgpa >= cgpa_warning
                = 50  if cgpa_probation <= cgpa < cgpa_warning
                = 100 if cgpa < cgpa_probation
                  # scale linearly between thresholds for smoother output
missed_sub      = clamp(missed_count / total_due * 100 * 2, 0, 100)
failed_sub      = clamp(failed_or_retake_courses * 33, 0, 100)
```

### 6.4 Total score

```
for each available indicator i:
    effective_weight_i = weight_i / sum(weights of available indicators) * 100
    contribution_i     = min(sub_score_i * effective_weight_i / 100, max_single_contribution)
risk_score = round(sum(contribution_i), 2)          # 0..100
confidence = sum(weights of available indicators)   # out of 100
```

Level = the `risk_levels` row where `min_score <= risk_score <= max_score`.

### 6.5 Projection (future risk)

Simple and honest, no black box:

```
slope           = (latest risk_score - risk_score from ~30 days earlier or the previous assessment) 
                  / number of periods between them        (0 if less than 2 assessments)
projected_score = clamp(risk_score + slope * 1, 0, 100)    # next period
                  # if the student has an open intervention, show projection without dampening;
                  # effectiveness is measured separately (6.7)
```

If there is no history, `projected_score = NULL` and the UI says "Not enough history to project yet."

### 6.6 Functions to write (names are fixed)

```php
get_risk_settings(): array                       // key => value
get_student_indicators(int $student_id, int $semester_id): array   // raw values or null per indicator
calculate_risk(int $student_id, string $trigger = 'manual'): int   // saves rows, returns assessment id
classify_risk(float $score): array               // ['name'=>..., 'colour'=>...]
explain_factor(string $key, $raw, float $sub): string   // plain-language message
create_alert_if_needed(int $student_id, int $assessment_id): void
recalculate_all(string $trigger): int            // loops all active students
latest_risk(int $student_id): ?array
risk_history(int $student_id): array
```

### 6.7 Automatic triggers

Call `calculate_risk()` automatically after: marks saved, attendance saved, results approved, CSV import finished. Also provide an admin button "Recalculate all".

### 6.8 Intervention effectiveness

When a follow-up is added or an intervention is closed, compare `score_at_start` with the latest `risk_score` and store the change in the intervention view: `Improved by 9.4 points`, `No change`, or `Worsened`. This is a simple difference. Show a bar chart of average change by intervention type in the admin report. Label it clearly as **association, not proof**.

### 6.9 Plain-language messages (examples)

- Attendance: "Attendance is 62%, below the required 75%."
- Coursework: "Average coursework mark is 41%, below the pass mark of 50%."
- Trend: "Marks dropped by 12 points across the last two assessments."
- CGPA: "CGPA of 2.31 is below the warning level of 2.50."
- Missed: "2 of 6 assessments were missed."
- Missing data: "No attendance records yet, so this indicator was not used."

---

## 7. Grading and CGPA (`includes/grading.php`)

```php
get_active_scale(): array
mark_to_grade(float $mark): array                  // ['letter'=>'B','point'=>4.0]
calculate_gpa(int $student_id, int $semester_id): ?float
calculate_cgpa(int $student_id): ?float
refresh_summary(int $student_id, int $semester_id): void   // updates semester_summaries
```

Formula (credit-weighted, never an average of GPAs):

```
CGPA = SUM(grade_point * credit_units) / SUM(credit_units)    # approved results only
```

Retake rule (simple default, documented in code): if a course was retaken, use the **latest approved attempt** for that course.

---

## 8. Pages and features by role

### 8.1 Authentication

- `login.php`: BSU-style centered card on maroon background, logo, username (registration number, student number, or email) and password. Maroon **Login** button. Show flash errors.
- Sessions: `session_regenerate_id(true)` on login, 30-minute idle timeout, `logout.php` destroys session.
- After login redirect by role: `/student/dashboard.php`, `/lecturer/dashboard.php`, `/advisor/dashboard.php`, `/admin/dashboard.php`.
- `require_role('student')` at the top of every protected page. Students may only read their own rows (always filter by the logged-in student id from the session, never from the URL).

### 8.2 Student

**`student/dashboard.php`** (matches the e-learning dashboard screenshot)
- Welcome line: "Welcome back, *Full Name*" with today's date; **Browse Courses** maroon button on the right.
- Four stat cards: **Enrolled Courses**, **Submissions Today**, **Pending Deadlines**, **Classes Today**.
- **Risk banner** (Section 4.5) with a link "See why" to `risk.php`.
- Left column: **Today's Online Classes** (empty state: "No classes scheduled for today / Check your upcoming classes in the calendar") and **My Courses** (course cards with progress bars).
- Right column: **Upcoming Deadlines** (red due pills) and **Recent Submissions** (empty state: "No recent submissions / Your submissions will appear here").
- "View All" link on each panel header.

**`student/risk.php`** (the core EduAlert page)
- Risk banner.
- Card "Why this score": table of factors from `risk_factors` (factor, your value, contribution bar, plain message), sorted by contribution.
- Card "Where you are heading": projected score and level, or the "not enough history" message.
- Card "Risk history": Chart.js line chart of `risk_score` over time with horizontal threshold bands.
- Card "Marks by course": bar chart of coursework average per course.
- Card "Attendance by course": horizontal bars with the 75% line.
- Card "What you can do": up to 3 generic tips generated from the top 3 factors (static text map in `risk.php`, no AI calls).
- Shows advisor review status if present ("Your advisor reviewed this on ...").

**Other student pages**
- `courses.php` and `course.php`: course cards (Section 4.4); course page has tabs Materials, Assignments, My Marks, Attendance.
- `assignments.php`: list with due pills; upload submission (PDF/DOC/ZIP, max 5 MB).
- `results.php`: filter card (Academic Year, Semester) with **Generate** and **Reset**; table of course, marks, grade, points, status; GPA and CGPA at the bottom. Only approved results visible.
- `timetable.php`: filter card exactly like the screenshot (Academic Year, Semester, Session Type; **Generate**, **Reset**). Empty state: "timetable has not been published yet."
- `registration.php`: tabs **Bio Data**, **Registration Track**, **Enrollment Track** (list of enrolled courses), **Invoices/Ledger/Transactions/Fees Structure** shown as "Not available in EduAlert" placeholders. Registration Track uses the yellow registration cards.
- `profile.php`: Bio Data with left column (photo, name, student number, green ACTIVE badge, **System Status** box) and right column info grids: Personal Details, Academic Record (student number, registration number, programme, level of study, campus, faculty, study type, year of study, current semester, CGPA), Contact and Guardian Info.
- System Status box rows: Docs Verified, Central Reg, Entry Academic Year, Intake, Current Study Year, Current Semester, Study Time, Upgrading, Portal Access, Registration.
- `interventions.php`: my support plans, actions with due dates, follow-up notes (read-only).
- `inbox.php`: received messages list and a view page; student can reply to advisor or lecturer.
- `help.php`: support ticket form and my tickets list.
- Calendar and Settings: calendar list from `calendar_events`; settings lets the student change password and phone.

### 8.3 Lecturer

- `dashboard.php`: stat cards (My Courses, Students, Assessments Pending Marks, Students At Risk in my courses). Table of at-risk students in my courses with level pill. Lecturers see level and top factor only, not advisor notes.
- `assessments.php`: create assessments for an offering (title, type, max marks, weight, due date). Validate that weights for one offering do not exceed 100.
- `marks.php`: pick offering and assessment, then a grid of students with a number input per row (and a "Missed" checkbox). One **Save marks** button. Validate `0 <= mark <= max_marks`. Saving calls `calculate_risk()` for each student changed.
- `attendance.php`: pick offering and date, list of students with radio (Present, Late, Absent, Excused), default Present, **Save**.
- `materials.php` and `assignments.php`: upload materials, create assignments, mark submissions.

### 8.4 Advisor

- `dashboard.php`: stat cards (Assigned Students, Critical, High, Open Interventions). Filter by risk level. Table: student, programme, risk score pill, projected level, last calculated, **View**. Color the pill by level.
- `student.php?id=`: same header as profile, risk banner, factor table, history chart, marks and attendance summary, **Review this score** form (agree/disagree and comment), **Create intervention** button. Only for students assigned to this advisor.
- `interventions.php`: list with status filters, **New intervention** form (student, type, description, first action, due date). Auto-fills `score_at_start`.
- `intervention.php?id=`: actions checklist (mark done), add follow-up (date, notes, outcome), effectiveness line ("Risk change since start: -9.4 points"), close button.

### 8.5 Admin

- `dashboard.php`: stat cards (Students, Staff, Open Alerts, Imports Today) and charts: risk level distribution (doughnut), average risk by programme (bar), risk trend over time (line).
- `users.php`: list, search, add, edit, deactivate, reset password. Create the matching `students` or `staff` row at the same time. Assign advisor to a student.
- `structure.php`: tabs for Faculties, Departments, Programmes, Courses, Semesters (set current). Simple add/edit forms, inline table.
- `offerings.php`: create a course offering, assign lecturer, enrol students (select list or CSV).
- `grading.php`: pick the active scale, edit bands in a table with add/remove row. Validate no overlaps or gaps between 0 and 100.
- `risk_settings.php`: edit weights and thresholds from `risk_settings` and bands from `risk_levels`. Validate that weights total 100 and bands cover 0 to 100 with no gaps. Button **Recalculate all**.
- `import.php`: CSV import (Section 9).
- `reports.php`: filterable reports (by programme, course, semester): at-risk list, risk by course, intervention effectiveness, attendance summary. Buttons **Export CSV** and **Print**.
- `audit.php`: filterable table of `audit_logs`.

---

## 9. CSV import (admin)

Supported import types (template download link for each, header row required):

| Type | Columns |
|---|---|
| Students | `registration_number, student_number, first_name, last_name, email, programme_code, year, semester` |
| Marks | `registration_number, course_code, semester, assessment_title, marks_obtained` |
| Attendance | `registration_number, course_code, date, status` |

Flow in `admin/import.php`: choose type and file, then **Validate** (shows preview of first 20 rows plus an error count), then **Import valid rows**.

Validation rules:
- Required columns present; reject the file if not.
- No duplicate registration or student numbers; skip duplicates and log them.
- Marks must be numeric and between 0 and the assessment's `max_marks`.
- Course, semester and programme codes must exist.
- Student must be enrolled in the course offering.

Each run creates an `import_batches` row; each rejected row goes in `import_errors` with the row number and a plain reason. Use a DB transaction per batch. After a successful import call `recalculate_all('import')`. Support `.xlsx` workbooks and `.csv` files; Excel workbook parsing uses PHP's ZIP and XML extensions and reads the first worksheet without an additional library.

---

## 10. Alerts and notifications

- `create_alert_if_needed()`: if `risk_score >= alert_min_score` or level rose compared with the previous assessment, insert an `alerts` row and a `notifications` row for the student and their advisor. Do not create a duplicate open alert for the same level.
- Bell icon in the top bar loads `api/notifications.php` (JSON) every 60 seconds and shows the unread count in a red badge. Clicking an item marks it read.
- Alert message example: "Your risk level changed from Moderate to High. Open My Risk to see why."
- No email or SMS in v1.

---

## 11. Security checklist

- `password_hash()` / `password_verify()`; minimum 8 characters.
- PDO prepared statements everywhere.
- Output escaping with `e()`; CSRF tokens on all POST forms and JSON POSTs (send token in a header).
- Role and ownership checks on every page and API endpoint (a student can never pass a different `student_id`).
- Uploads: allow-list extensions, rename files with random names, store in `/uploads`, add `uploads/.htaccess` containing `php_flag engine off`.
- Session cookie flags: `httponly`, `samesite=Lax`.
- `audit_log()` on: login, failed login, marks saved or changed, grading or risk settings changed, imports, role or status changes, risk reviews.
- Keep database credentials only in `config.php`.

---

## 12. Fairness and monitoring (lightweight, but required)

On `admin/reports.php` add one "Risk distribution by group" table: share of students in each level by programme, gender and year of study. Add a note: "Large differences between groups should be checked by an academic officer." Keep it informational.

---

## 13. Non-functional requirements

- Works in current Chrome, Edge, Firefox. Responsive from 360px wide.
- Page loads under 2 seconds on a local server with 1,000 students.
- Add DB indexes on all foreign keys and on `(student_id, calculated_at)`.
- Pagination (25 rows) on every list longer than 25.
- Dates shown like `20 October 2026` and `Oct 20, 5:30 AM`.
- Accessible: labels on inputs, visible focus, sufficient contrast (white text on maroon is fine).

---

## 14. Build phases (do in this order)

| Phase | Build | Done when |
|---|---|---|
| **1. Foundation** | `config.php`, `includes/*`, `schema.sql`, `seed.sql`, `app.css`, header, sidebar, footer, `login.php`, `logout.php`, role redirects | You can log in as each role and see an empty dashboard with the maroon layout |
| **2. Admin structure** | `admin/users.php`, `structure.php`, `offerings.php`, `grading.php` | Admin can create a student, a course, an offering and enrol the student |
| **3. Academic records** | Lecturer `assessments.php`, `marks.php`, `attendance.php`; `grading.php` functions; results approval | Marks and attendance can be saved; CGPA matches a hand calculation |
| **4. Risk engine** | `includes/risk.php`, `risk_settings.php`, auto-triggers, alerts and notifications | Demo student scores about 42% Moderate with 4 to 6 explained factors |
| **5. Student portal** | Dashboard, risk page with charts, courses, assignments, results, timetable, registration, profile, inbox, help | Student pages visually match the screenshots |
| **6. Advisor and interventions** | Advisor dashboard, student view, review form, interventions, actions, follow-ups, effectiveness | Advisor can create a plan and see risk change since start |
| **7. Import and reports** | `import.php`, `reports.php`, admin dashboard charts, `audit.php` | Bad CSV rows are rejected with reasons; reports export to CSV |
| **8. Polish and test** | Security pass, validation, empty states, mobile layout, README | All items in Section 15 pass |

After each phase, ask the developer to confirm before continuing.

---

## 15. Acceptance tests

1. Logging in as a student never shows another student's data (try changing IDs in the URL).
2. CGPA equals `SUM(grade_point * credit_units) / SUM(credit_units)` for approved results only.
3. Changing the grading bands in the admin page changes new grade calculations without code edits.
4. Changing risk weights or thresholds changes new scores and the banner threshold text.
5. A student with no attendance data is not penalized; the explanation says the indicator was skipped and confidence drops.
6. A student with one low mark and otherwise good records is not scored High.
7. Every recalculation adds a row to `risk_assessments`; old rows remain and appear in the history chart.
8. Entering marks triggers a new risk calculation and, if a level rises, an alert and a notification appear.
9. An advisor can record a disagreement; it is shown next to the score and logged in the audit log.
10. An intervention shows the risk change since its start.
11. Importing a CSV with a duplicate student, a mark above the maximum and an unknown course code rejects those rows and imports the rest.
12. All forms reject missing CSRF tokens; all queries use prepared statements.
13. UI check against screenshots: maroon sidebar with avatar and registration number, risk banner with threshold line, stat cards, course cards with progress bars, red due pills, yellow registration cards, filter card with maroon Generate button.

---

## 16. Open decisions (default shown; change in settings, not code)

| Decision | Default used in this spec |
|---|---|
| Primary risk basis | Combination of indicators (not CGPA alone) |
| Grade scale | Illustrative 5.0 scale, admin-editable |
| Repeated courses | Latest approved attempt counts |
| Notifications | In-app only |
| Machine learning | Not in v1. If historical outcome data becomes available later, replace the projection in Section 6.5 with a trained model behind the same `calculate_risk()` function, without changing the UI |
