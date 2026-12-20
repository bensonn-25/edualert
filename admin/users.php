<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/registrar_permissions.php';
require_once __DIR__ . '/../includes/finance.php';
require_role('admin');

$can_manage_profile_pictures = (int) (current_user()['can_manage_profile_pictures'] ?? 0) === 1;
$post_string = static function (string $key): string {
    return isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
};
$remember_user_form = static function (array $errors): void {
    $values = $_POST;
    unset($values['password'], $values['csrf_token']);
    $_SESSION['user_registration_values'] = $values;
    $_SESSION['user_registration_errors'] = $errors;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Invalid CSRF token.');
    } elseif (($_POST['action'] ?? '') === 'update_registrar_permissions') {
        $target_id = (int) ($_POST['user_id'] ?? 0);
        $target = db_one('SELECT id,role FROM users WHERE id=?', [$target_id]);
        $permissions = normalize_registrar_permissions($_POST['registrar_permissions'] ?? []);

        if (!$target || $target['role'] !== 'registrar') {
            flash('danger', 'Registrar permissions can only be assigned to a registrar account.');
            redirect('/admin/users.php');
        } elseif ($permissions === null) {
            flash('danger', 'Select only valid registrar permissions.');
        } else {
            $old_permissions = array_column(
                db_all('SELECT permission FROM user_permissions WHERE user_id=? ORDER BY permission', [$target_id]),
                'permission'
            );
            sort($old_permissions);
            sort($permissions);
            try {
                db()->beginTransaction();
                foreach (array_diff($old_permissions, $permissions) as $permission) {
                    db_run(
                        'DELETE FROM user_permissions WHERE user_id=? AND permission=?',
                        [$target_id, $permission]
                    );
                }
                foreach (array_diff($permissions, $old_permissions) as $permission) {
                    db_run(
                        'INSERT INTO user_permissions (user_id,permission,granted_by) VALUES (?,?,?)',
                        [$target_id, $permission, (int) current_user()['id']]
                    );
                }
                audit_log(
                    (int) current_user()['id'],
                    'registrar_permissions_updated',
                    'Updated registrar permissions for user '.$target_id,
                    'user',
                    $target_id,
                    json_encode($old_permissions, JSON_THROW_ON_ERROR),
                    json_encode($permissions, JSON_THROW_ON_ERROR)
                );
                db()->commit();
                flash('success', 'Registrar permissions updated.');
            } catch (Throwable $error) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                error_log($error->getMessage());
                flash('danger', 'Unable to save registrar permissions. Try again.');
            }
        }
        redirect('/admin/users.php?permissions='.$target_id);
    } elseif (($_POST['action'] ?? '') === 'update_finance_permissions') {
        $target_id = (int) ($_POST['user_id'] ?? 0);
        $target = db_one('SELECT id,role FROM users WHERE id=?', [$target_id]);
        if (!$target || $target['role'] !== 'finance') {
            flash('danger', 'Finance permissions can only be assigned to a finance account.');
            redirect('/admin/users.php');
        }
        $submitted = $_POST['finance_permissions'] ?? [];
        $catalog = finance_permission_catalog();
        $permissions = is_array($submitted) ? array_values(array_unique($submitted)) : [];
        foreach ($permissions as $permission) {
            if (!is_string($permission) || !array_key_exists($permission, $catalog)) {
                flash('danger', 'Select only valid finance permissions.');
                redirect('/admin/users.php');
            }
        }
        $old_permissions = array_column(
            db_all('SELECT permission FROM user_permissions WHERE user_id=? ORDER BY permission', [$target_id]),
            'permission'
        );
        try {
            db()->beginTransaction();
            foreach (array_diff($old_permissions, $permissions) as $permission) {
                db_run('DELETE FROM user_permissions WHERE user_id=? AND permission=?', [$target_id, $permission]);
            }
            foreach (array_diff($permissions, $old_permissions) as $permission) {
                db_run(
                    'INSERT INTO user_permissions (user_id,permission,granted_by) VALUES (?,?,?)',
                    [$target_id, $permission, (int) current_user()['id']]
                );
            }
            audit_log((int) current_user()['id'],'finance_permissions_updated','Updated finance permissions for user '.$target_id,'user',$target_id,json_encode($old_permissions),json_encode($permissions));
            db()->commit();
            flash('success', 'Finance permissions updated.');
        } catch (Throwable $error) {
            if (db()->inTransaction()) db()->rollBack();
            error_log($error->getMessage());
            flash('danger', 'Unable to save finance permissions.');
        }
        redirect('/admin/users.php?finance_permissions='.$target_id);
    } elseif (($_POST['action'] ?? '') === 'update_user_profile') {
        $target_id = (int) ($_POST['user_id'] ?? 0);
        $target = db_one(
            'SELECT u.*,s.id AS student_profile_id,s.registration_number
             FROM users u LEFT JOIN students s ON s.user_id=u.id
             WHERE u.id=?',
            [$target_id]
        );
        if (!$target) {
            flash('danger', 'The selected user could not be found.');
            redirect('/admin/users.php');
        }

        $first_name = $post_string('first_name');
        $middle_name = $post_string('middle_name');
        $last_name = $post_string('last_name');
        $registration_number = $post_string('registration_number');
        $errors = [];
        if ($first_name === '' || strlen($first_name) > 60) {
            $errors[] = 'Enter a first name of 1 to 60 characters.';
        }
        if (strlen($middle_name) > 60) {
            $errors[] = 'Middle name must be 60 characters or fewer.';
        }
        if ($last_name === '' || strlen($last_name) > 60) {
            $errors[] = 'Enter a last name of 1 to 60 characters.';
        }
        if ($target['student_profile_id'] !== null) {
            if ($registration_number === '' || strlen($registration_number) > 40) {
                $errors[] = 'Enter a registration number of 1 to 40 characters.';
            } elseif (db_one(
                'SELECT id FROM students WHERE registration_number=? AND id<>?',
                [$registration_number, (int) $target['student_profile_id']]
            )) {
                $errors[] = 'That registration number is already assigned to another student.';
            }
        }

        $picture_file = $_FILES['profile_picture'] ?? null;
        $picture_error = is_array($picture_file) && is_scalar($picture_file['error'] ?? null)
            ? (int) $picture_file['error']
            : null;
        $picture_upload_requested = $picture_file !== null && $picture_error !== UPLOAD_ERR_NO_FILE;
        if ($picture_upload_requested && !$can_manage_profile_pictures) {
            $errors[] = 'You are not authorized to update profile pictures.';
        }
        if ($picture_file !== null
            && (!is_array($picture_file) || is_array($picture_file['error'] ?? null))) {
            $errors[] = 'The uploaded picture is invalid.';
        }

        $stored_picture = null;
        if (!$errors && $picture_upload_requested && is_array($picture_file)) {
            try {
                $stored_picture = store_profile_picture_upload($picture_file);
            } catch (RuntimeException $error) {
                $errors[] = $error->getMessage();
            }
        }

        if ($errors) {
            if ($stored_picture !== null && !delete_profile_picture_file($stored_picture)) {
                error_log('Unable to remove a rejected profile picture upload.');
            }
            flash('danger', implode(' ', $errors));
        } else {
            $old_picture = $target['profile_picture'];
            $profile_picture = $stored_picture ?? $old_picture;
            $changed_fields = [];
            foreach ([
                'first name' => [$target['first_name'], $first_name],
                'middle name' => [$target['middle_name'] ?? '', $middle_name],
                'last name' => [$target['last_name'], $last_name],
            ] as $field => [$old_value, $new_value]) {
                if ((string) $old_value !== $new_value) {
                    $changed_fields[] = $field;
                }
            }
            if ($target['student_profile_id'] !== null
                && (string) $target['registration_number'] !== $registration_number) {
                $changed_fields[] = 'registration number';
            }
            if ($stored_picture !== null) {
                $changed_fields[] = 'profile picture';
            }

            try {
                db()->beginTransaction();
                db_run(
                    'UPDATE users
                     SET first_name=?,middle_name=?,last_name=?,profile_picture=?
                     WHERE id=?',
                    [$first_name, $middle_name !== '' ? $middle_name : null, $last_name, $profile_picture, $target_id]
                );
                if ($target['student_profile_id'] !== null) {
                    db_run(
                        'UPDATE students SET registration_number=? WHERE id=?',
                        [$registration_number, (int) $target['student_profile_id']]
                    );
                }
                audit_log(
                    (int) current_user()['id'],
                    'user_profile_updated',
                    'Updated user '.$target_id.' profile fields: '.($changed_fields ? implode(', ', $changed_fields) : 'no changes')
                );
                db()->commit();
            } catch (Throwable $error) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                if ($stored_picture !== null && !delete_profile_picture_file($stored_picture)) {
                    error_log('Unable to remove an unlinked profile picture after profile update failed.');
                }
                error_log($error->getMessage());
                flash('danger', 'Unable to save the user profile. Check the details and try again.');
                redirect('/admin/users.php');
            }

            if ($stored_picture !== null && $old_picture !== null
                && !delete_profile_picture_file($old_picture)) {
                error_log('Unable to remove the replaced profile picture for user '.$target_id.'.');
                flash('warning', 'The profile was updated, but the old picture file could not be removed.');
            } else {
                flash('success', 'User profile updated.');
            }
        }
        redirect('/admin/users.php');
    } elseif (($_POST['action'] ?? '') === 'create') {
        $role = $post_string('role');
        $errors = [];
        $registrar_permissions = [];
        $finance_permissions = [];
        if ($role === 'registrar') {
            $normalized_permissions = normalize_registrar_permissions($_POST['registrar_permissions'] ?? []);
            if ($normalized_permissions === null) {
                $errors['registrar_permissions'] = 'Select only valid registrar permissions.';
            } else {
                $registrar_permissions = $normalized_permissions;
            }
        }
        if ($role === 'finance') {
            $submitted = $_POST['finance_permissions'] ?? [];
            if (!is_array($submitted)) {
                $errors['finance_permissions'] = 'Select only valid finance permissions.';
            } else {
                $catalog = finance_permission_catalog();
                foreach ($submitted as $permission) {
                    if (!is_string($permission) || !array_key_exists($permission, $catalog)) {
                        $errors['finance_permissions'] = 'Select only valid finance permissions.';
                        break;
                    }
                    $finance_permissions[] = $permission;
                }
                $finance_permissions = array_values(array_unique($finance_permissions));
            }
        }
        $common = [];
        foreach ([
            'first_name' => ['label' => 'First name', 'max' => 60, 'required' => true],
            'middle_name' => ['label' => 'Middle name', 'max' => 60, 'required' => false],
            'last_name' => ['label' => 'Last name', 'max' => 60, 'required' => true],
            'email' => ['label' => 'Email address', 'max' => 120, 'required' => true],
            'phone' => ['label' => 'Phone number', 'max' => 30, 'required' => true],
            'username' => ['label' => 'Username', 'max' => 50, 'required' => true],
        ] as $field => $rules) {
            $common[$field] = $post_string($field);
            if ($rules['required'] && $common[$field] === '') {
                $errors[$field] = $rules['label'] . ' is required.';
            } elseif (strlen($common[$field]) > $rules['max']) {
                $errors[$field] = $rules['label'] . ' is too long.';
            }
        }

        if (!in_array($role, ['student','lecturer','advisor','admin','academic_registrar','registrar','finance'], true)) {
            $errors['role'] = 'Select a valid user role.';
        }
        if ($common['email'] !== '' && !filter_var($common['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Enter a valid email address.';
        }
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if (strlen($password) < 8) {
            $errors['password'] = 'Password must be at least 8 characters.';
        }

        $account_status = $post_string('status');
        if (!in_array($account_status, ['active','inactive'], true)) {
            $errors['status'] = 'Select a valid account status.';
        }

        $student_data = [];
        $staff_data = [];
        $advisor_programme_ids = [];
        $student_programme = null;
        if ($role === 'student') {
            $student_data = [
                'student_number' => $post_string('student_number'),
                'registration_number' => $post_string('registration_number'),
                'programme_id' => $post_string('programme_id'),
                'entry_academic_year' => $post_string('entry_academic_year'),
                'current_year' => $post_string('current_year'),
                'current_semester' => $post_string('current_semester'),
                'study_status' => $post_string('study_status'),
                'advisor_id' => $post_string('advisor_id'),
                'gender' => $post_string('gender'),
                'date_of_birth' => $post_string('date_of_birth'),
                'nationality' => $post_string('nationality'),
                'campus' => $post_string('campus'),
                'intake' => $post_string('intake'),
                'study_time' => $post_string('study_time'),
            ];
            foreach ([
                'student_number' => ['Student number', 30],
                'registration_number' => ['Registration number', 40],
            ] as $field => [$label, $maximum]) {
                if ($student_data[$field] === '') {
                    $errors[$field] = $label . ' is required.';
                } elseif (strlen($student_data[$field]) > $maximum) {
                    $errors[$field] = $label . ' is too long.';
                }
            }

            if (!ctype_digit($student_data['programme_id']) || (int) $student_data['programme_id'] < 1) {
                $errors['programme_id'] = 'Select a programme.';
            } else {
                $student_programme = db_one(
                    'SELECT id,department_id,duration_years,semesters_per_year
                     FROM programmes WHERE id=? AND status="active"',
                    [(int) $student_data['programme_id']]
                );
                if (!$student_programme) {
                    $errors['programme_id'] = 'Select an active programme.';
                }
            }
            if (!preg_match('/^\d{4}\/\d{4}$/', $student_data['entry_academic_year'])) {
                $errors['entry_academic_year'] = 'Use the academic-year format YYYY/YYYY.';
            }
            if (!ctype_digit($student_data['current_year']) || (int) $student_data['current_year'] < 1
                || ($student_programme && (int) $student_data['current_year'] > (int) $student_programme['duration_years'])) {
                $errors['current_year'] = 'Choose a valid year of study for this programme.';
            }
            if (!ctype_digit($student_data['current_semester']) || (int) $student_data['current_semester'] < 1
                || ($student_programme && (int) $student_data['current_semester'] > (int) $student_programme['semesters_per_year'])) {
                $errors['current_semester'] = 'Choose a valid semester for this programme.';
            }
            if (!in_array($student_data['study_status'], ['active','deferred','suspended','withdrawn','graduated','completed'], true)) {
                $errors['study_status'] = 'Select a valid study status.';
            }
            if ($student_data['gender'] !== '' && !in_array($student_data['gender'], ['Male','Female'], true)) {
                $errors['gender'] = 'Select a valid gender.';
            }
            if ($student_data['date_of_birth'] !== '') {
                $date_of_birth = DateTime::createFromFormat('!Y-m-d', $student_data['date_of_birth']);
                if (!$date_of_birth || $date_of_birth->format('Y-m-d') !== $student_data['date_of_birth']
                    || $date_of_birth > new DateTime('today')) {
                    $errors['date_of_birth'] = 'Enter a valid date of birth that is not in the future.';
                }
            }
            if (strlen($student_data['nationality']) > 60) {
                $errors['nationality'] = 'Nationality must be 60 characters or fewer.';
            }
            if (strlen($student_data['campus']) > 60) {
                $errors['campus'] = 'Campus must be 60 characters or fewer.';
            }
            if (strlen($student_data['intake']) > 20) {
                $errors['intake'] = 'Intake must be 20 characters or fewer.';
            }
            if (!in_array($student_data['study_time'], ['Day','Evening','Weekend','Distance'], true)) {
                $errors['study_time'] = 'Select a valid study time.';
            }
            if ($student_data['advisor_id'] !== ''
                && (!ctype_digit($student_data['advisor_id'])
                    || !db_one('SELECT id FROM users WHERE id=? AND role="advisor" AND status="active"', [(int) $student_data['advisor_id']]))) {
                $errors['advisor_id'] = 'Select an active academic advisor.';
            }
            foreach (['student_number', 'registration_number'] as $field) {
                if ($student_data[$field] !== '' && db_one("SELECT id FROM students WHERE {$field}=?", [$student_data[$field]])) {
                    $errors[$field] = 'This value is already in use.';
                }
            }
        } elseif (in_array($role, ['lecturer','advisor','admin','academic_registrar','registrar','finance'], true)) {
            $staff_data = [
                'staff_number' => $post_string('staff_number'),
                'department_id' => $post_string('department_id'),
                'academic_title' => $post_string('academic_title'),
                'employment_type' => $post_string('employment_type'),
                'employment_status' => $post_string('employment_status'),
                'specialization' => $post_string('specialization'),
                'admin_position' => $post_string('admin_position'),
                'admin_type' => $post_string('admin_type'),
            ];
            $staff_number_required = in_array($role, ['lecturer','advisor'], true);
            if ($staff_number_required && $staff_data['staff_number'] === '') {
                $errors['staff_number'] = 'Staff number is required.';
            } elseif (strlen($staff_data['staff_number']) > 30) {
                $errors['staff_number'] = 'Staff number must be 30 characters or fewer.';
            } elseif ($staff_data['staff_number'] !== '' && db_one('SELECT id FROM staff WHERE staff_number=?', [$staff_data['staff_number']])) {
                $errors['staff_number'] = 'This staff number is already in use.';
            }

            $department_required = in_array($role, ['lecturer','advisor'], true);
            $department_id = null;
            if ($staff_data['department_id'] !== '') {
                if (!ctype_digit($staff_data['department_id'])
                    || !db_one('SELECT id FROM departments WHERE id=?', [(int) $staff_data['department_id']])) {
                    $errors['department_id'] = 'Select a valid department.';
                } else {
                    $department_id = (int) $staff_data['department_id'];
                }
            } elseif ($department_required) {
                $errors['department_id'] = 'Select a department.';
            }
            $staff_data['department_id'] = $department_id;

            if (strlen($staff_data['academic_title']) > 80) {
                $errors['academic_title'] = 'Academic title must be 80 characters or fewer.';
            }
            if (strlen($staff_data['specialization']) > 150) {
                $errors['specialization'] = 'Specialization must be 150 characters or fewer.';
            }
            if (in_array($role, ['lecturer','advisor'], true)
                && !in_array($staff_data['employment_status'], ['active','inactive'], true)) {
                $errors['employment_status'] = 'Select an employment status.';
            }
            if ($role === 'lecturer'
                && !in_array($staff_data['employment_type'], ['full_time','part_time','contract','other'], true)) {
                $errors['employment_type'] = 'Select an employment type.';
            }
            if (in_array($role,['admin','academic_registrar'],true)) {
                if ($staff_data['admin_position'] === '') {
                    $errors['admin_position'] = 'Administrative position is required.';
                } elseif (strlen($staff_data['admin_position']) > 100) {
                    $errors['admin_position'] = 'Administrative position must be 100 characters or fewer.';
                }
                if (!in_array($staff_data['admin_type'], ['system_administrator','academic_results_approver','results_publication_officer','other'], true)) {
                    $errors['admin_type'] = 'Select an administrator type.';
                }
            }

            if ($role === 'advisor') {
                $raw_programmes = $_POST['advisor_programmes'] ?? [];
                if (!is_array($raw_programmes)) {
                    $errors['advisor_programmes'] = 'Select valid programmes.';
                } else {
                    foreach ($raw_programmes as $programme_id) {
                        if (!is_scalar($programme_id) || !ctype_digit((string) $programme_id)) {
                            $errors['advisor_programmes'] = 'Select valid programmes.';
                            break;
                        }
                        $advisor_programme_ids[] = (int) $programme_id;
                    }
                    $advisor_programme_ids = array_values(array_unique($advisor_programme_ids));
                    foreach ($advisor_programme_ids as $programme_id) {
                        if (!db_one('SELECT id FROM programmes WHERE id=? AND status="active"', [$programme_id])) {
                            $errors['advisor_programmes'] = 'Select only active programmes.';
                            break;
                        }
                    }
                }
            }
        }

        if ($common['username'] !== '' && db_one('SELECT id FROM users WHERE username=?', [$common['username']])) {
            $errors['username'] = 'This username is already in use.';
        }
        if ($common['email'] !== '' && db_one('SELECT id FROM users WHERE email=?', [$common['email']])) {
            $errors['email'] = 'This email address is already in use.';
        }

        $stored_picture = null;
        $picture_file = $_FILES['profile_picture'] ?? null;
        $picture_error = is_array($picture_file) && is_scalar($picture_file['error'] ?? null)
            ? (int) $picture_file['error']
            : null;
        $picture_upload_requested = $picture_file !== null && $picture_error !== UPLOAD_ERR_NO_FILE;
        if ($picture_upload_requested && !$can_manage_profile_pictures) {
            $errors['profile_picture'] = 'You are not authorized to upload profile pictures.';
        }
        if (!$errors && $picture_file !== null
            && (!is_array($picture_file) || is_array($picture_file['error'] ?? null))) {
            $errors['profile_picture'] = 'The uploaded picture is invalid.';
        } elseif (!$errors && is_array($picture_file)
            && (int) ($picture_file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            try {
                $stored_picture = store_profile_picture_upload($picture_file);
            } catch (RuntimeException $error) {
                $errors['profile_picture'] = $error->getMessage();
            }
        }

        if ($errors) {
            $remember_user_form($errors);
            flash('danger', 'Please correct the highlighted registration fields.');
        } else {
            try {
                db()->beginTransaction();
                db_run(
                    'INSERT INTO users
                     (role,username,email,password_hash,first_name,middle_name,last_name,phone,profile_picture,status,can_approve_marks,can_publish_results)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $role, $common['username'], $common['email'], password_hash($password, PASSWORD_DEFAULT),
                        $common['first_name'], $common['middle_name'] ?: null, $common['last_name'], $common['phone'],
                        $stored_picture, $account_status, 0, 0,
                    ]
                );
                $user_id = (int) db()->lastInsertId();
                if ($role === 'student') {
                    $curriculum = db_one(
                        'SELECT id FROM curricula WHERE programme_id=? AND is_active=1
                         ORDER BY effective_academic_year DESC,id DESC LIMIT 1',
                        [(int) $student_data['programme_id']]
                    );
                    db_run(
                        'INSERT INTO students
                         (user_id,student_number,registration_number,programme_id,curriculum_id,study_status,entry_academic_year,current_year,current_semester,advisor_id,gender,date_of_birth,nationality,campus,intake,study_time)
                         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        [
                            $user_id, $student_data['student_number'], $student_data['registration_number'],
                            (int) $student_data['programme_id'], $curriculum['id'] ?? null, $student_data['study_status'],
                            $student_data['entry_academic_year'], (int) $student_data['current_year'],
                            (int) $student_data['current_semester'],
                            $student_data['advisor_id'] !== '' ? (int) $student_data['advisor_id'] : null,
                            $student_data['gender'] !== '' ? $student_data['gender'] : null,
                            $student_data['date_of_birth'] !== '' ? $student_data['date_of_birth'] : null,
                            $student_data['nationality'] !== '' ? $student_data['nationality'] : null,
                            $student_data['campus'] !== '' ? $student_data['campus'] : 'Main Campus',
                            $student_data['intake'] !== '' ? $student_data['intake'] : null,
                            $student_data['study_time'],
                        ]
                    );
                } else {
                    db_run(
                        'INSERT INTO staff
                         (user_id,department_id,staff_number,academic_title,employment_type,employment_status,specialization,admin_position,admin_type)
                         VALUES (?,?,?,?,?,?,?,?,?)',
                        [
                            $user_id, $staff_data['department_id'], $staff_data['staff_number'] ?: null,
                            $staff_data['academic_title'] ?: null,
                            $role === 'lecturer' ? $staff_data['employment_type'] : null,
                            in_array($role, ['lecturer','advisor'], true) ? $staff_data['employment_status'] : null,
                            $staff_data['specialization'] ?: null,
                            in_array($role,['admin','academic_registrar'],true) ? $staff_data['admin_position'] : null,
                            in_array($role,['admin','academic_registrar'],true) ? $staff_data['admin_type'] : null,
                        ]
                    );
                    if ($role === 'registrar') {
                        foreach ($registrar_permissions as $permission) {
                            db_run(
                                'INSERT INTO user_permissions (user_id,permission,granted_by) VALUES (?,?,?)',
                                [$user_id, $permission, (int) current_user()['id']]
                            );
                        }
                    }
                    if ($role === 'finance') {
                        foreach ($finance_permissions as $permission) {
                            db_run(
                                'INSERT INTO user_permissions (user_id,permission,granted_by) VALUES (?,?,?)',
                                [$user_id, $permission, (int) current_user()['id']]
                            );
                        }
                    }
                    if ($role === 'advisor') {
                        foreach ($advisor_programme_ids as $programme_id) {
                            db_run(
                                'INSERT INTO advisor_programmes (advisor_id,programme_id,assigned_by) VALUES (?,?,?)',
                                [$user_id, $programme_id, (int) current_user()['id']]
                            );
                        }
                    }
                }
                db()->commit();
            } catch (Throwable $error) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                if ($stored_picture !== null && !delete_profile_picture_file($stored_picture)) {
                    error_log('Unable to remove an unlinked profile picture after user creation failed.');
                }
                error_log($error->getMessage());
                if ($error instanceof PDOException && ($error->errorInfo[1] ?? null) === 1062) {
                    $message = $error->getMessage();
                    $field = str_contains($message, 'username') ? 'username'
                        : (str_contains($message, 'email') ? 'email'
                        : (str_contains($message, 'student_number') ? 'student_number'
                        : (str_contains($message, 'registration_number') ? 'registration_number'
                        : (str_contains($message, 'staff_number') ? 'staff_number' : 'role'))));
                    $remember_user_form([$field => 'This value is already in use.']);
                    flash('danger', 'Please correct the highlighted registration fields.');
                } else {
                    $remember_user_form([]);
                    flash('danger', 'Unable to create user. Check the registration details and try again.');
                }
                redirect('/admin/users.php');
            }

            audit_log((int) current_user()['id'], 'user_created', 'Created user ' . $common['username']);
            if ($role === 'registrar') {
                audit_log(
                    (int) current_user()['id'],
                    'registrar_permissions_set',
                    'Assigned initial registrar permissions for user '.$user_id,
                    'user',
                    $user_id,
                    '[]',
                    json_encode($registrar_permissions, JSON_THROW_ON_ERROR)
                );
            }
            if ($stored_picture !== null) {
                audit_log((int) current_user()['id'], 'profile_picture_uploaded', 'Uploaded profile picture for user ' . $user_id);
            }
            unset($_SESSION['user_registration_values'], $_SESSION['user_registration_errors']);
            flash('success', 'User created.');
        }
    } elseif (($_POST['action'] ?? '') === 'toggle') {
        $status = $_POST['status'] === 'active' ? 'inactive' : 'active';
        db_run('UPDATE users SET status=? WHERE id=?', [$status, (int) $_POST['user_id']]);
        audit_log(current_user()['id'], 'role_or_status_change', 'Changed user ' . $_POST['user_id'] . ' to ' . $status);
        flash('success', 'User status updated.');
    } elseif (($_POST['action'] ?? '') === 'approval_permission') {
        $target_id=(int)($_POST['user_id']??0);
        $target=db_one('SELECT id,role,can_approve_marks FROM users WHERE id=?',[$target_id]);
        if(!$target||$target['role']!=='academic_registrar'){
            flash('danger','Approval permission can only be assigned to an authorized academic officer.');
        }else{
            $can_approve=(int)!((int)$target['can_approve_marks']);
            db_run('UPDATE users SET can_approve_marks=? WHERE id=?',[$can_approve,$target_id]);
            audit_log(current_user()['id'],'mark_approval_permission_changed',
                'Changed mark approval permission for admin '.$target_id.' to '.($can_approve?'enabled':'disabled'));
            flash('success','Mark approval permission updated.');
        }
    } elseif (($_POST['action'] ?? '') === 'publication_permission') {
        $target_id=(int)($_POST['user_id']??0);
        $target=db_one('SELECT id,role,can_publish_results FROM users WHERE id=?',[$target_id]);
        if(!$target||$target['role']!=='academic_registrar'){
            flash('danger','Publication permission can only be assigned to an authorized academic officer.');
        }else{
            $can_publish=(int)!((int)$target['can_publish_results']);
            db_run('UPDATE users SET can_publish_results=? WHERE id=?',[$can_publish,$target_id]);
            audit_log(current_user()['id'],'result_publication_permission_changed',
                'Changed result publication permission for admin '.$target_id.' to '.($can_publish?'enabled':'disabled'));
            flash('success','Result publication permission updated.');
        }
    } elseif (($_POST['action'] ?? '') === 'retake_authorization_permission') {
        $target_id=(int)($_POST['user_id']??0);
        $target=db_one('SELECT id,role,can_authorize_retakes FROM users WHERE id=?',[$target_id]);
        if(!$target||$target['role']!=='academic_registrar'){
            flash('danger','Retake authorization permission can only be assigned to an authorized academic officer.');
        }else{
            $can_authorize=(int)!((int)$target['can_authorize_retakes']);
            db_run('UPDATE users SET can_authorize_retakes=? WHERE id=?',[$can_authorize,$target_id]);
            audit_log(current_user()['id'],'retake_authorization_permission_changed',
                'Changed retake authorization permission for admin '.$target_id.' to '.($can_authorize?'enabled':'disabled'));
            flash('success','Retake authorization permission updated.');
        }
    } elseif (($_POST['action'] ?? '') === 'profile_picture_permission') {
        $target_id=(int)($_POST['user_id']??0);
        $target=db_one('SELECT id,role,can_manage_profile_pictures FROM users WHERE id=?',[$target_id]);
        if(!$target||!in_array($target['role'],['admin','academic_registrar'],true)){
            flash('danger','Profile picture permission can only be assigned to an administrator or Academic Registrar.');
        }else{
            $can_manage=(int)!((int)$target['can_manage_profile_pictures']);
            db_run('UPDATE users SET can_manage_profile_pictures=? WHERE id=?',[$can_manage,$target_id]);
            audit_log(current_user()['id'],'profile_picture_permission_changed',
                'Changed profile picture permission for admin '.$target_id.' to '.($can_manage?'enabled':'disabled'));
            flash('success','Profile picture permission updated.');
        }
    } elseif (($_POST['action'] ?? '') === 'reset') {
        if (strlen($_POST['password'] ?? '') < 8) {
            flash('danger', 'Password must be at least 8 characters.');
        } else {
            db_run('UPDATE users SET password_hash=? WHERE id=?', [password_hash($_POST['password'], PASSWORD_DEFAULT), (int) $_POST['user_id']]);
            audit_log(current_user()['id'], 'password_reset', 'Reset password for user ' . $_POST['user_id']);
            flash('success', 'Password reset.');
        }
    }
    redirect('/admin/users.php');
}

$search = trim($_GET['q'] ?? '');
$params = [];
$where = $search !== '' ? ' WHERE u.username LIKE ? OR u.email LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR s.registration_number LIKE ?' : '';
if ($search !== '') {
    $term = '%' . $search . '%';
    $params = [$term,$term,$term,$term,$term];
}
$users = db_all(
    'SELECT u.*,s.id AS student_profile_id,s.registration_number
     FROM users u LEFT JOIN students s ON s.user_id=u.id'.$where.'
     ORDER BY u.created_at DESC LIMIT 25',
    $params
);
$programmes = db_all(
    'SELECT p.id,p.name,p.department_id,d.name AS department_name,p.duration_years,p.semesters_per_year
     FROM programmes p JOIN departments d ON d.id=p.department_id
     WHERE p.status="active" ORDER BY p.name'
);
$advisors = db_all('SELECT id,first_name,last_name FROM users WHERE role="advisor" AND status="active"');
$departments = db_all('SELECT id,name FROM departments ORDER BY name');
$permission_edit_id = isset($_GET['permissions']) && is_scalar($_GET['permissions'])
    ? (int) $_GET['permissions']
    : 0;
$permission_target = null;
$permission_target_permissions = [];
if ($permission_edit_id > 0) {
    $permission_target = db_one(
        'SELECT id,username,first_name,last_name FROM users WHERE id=? AND role="registrar"',
        [$permission_edit_id]
    );
    if (!$permission_target) {
        flash('danger', 'Choose a registrar account to manage permissions.');
        redirect('/admin/users.php');
    }
    $permission_target_permissions = array_column(
        db_all('SELECT permission FROM user_permissions WHERE user_id=?', [$permission_edit_id]),
        'permission'
    );
}
$finance_permission_edit_id = isset($_GET['finance_permissions']) && is_scalar($_GET['finance_permissions'])
    ? (int) $_GET['finance_permissions']
    : 0;
$finance_permission_target = null;
$finance_permission_target_permissions = [];
if ($finance_permission_edit_id > 0) {
    $finance_permission_target = db_one(
        'SELECT id,username,first_name,last_name FROM users WHERE id=? AND role="finance"',
        [$finance_permission_edit_id]
    );
    if (!$finance_permission_target) {
        flash('danger', 'Choose a finance account to manage permissions.');
        redirect('/admin/users.php');
    }
    $finance_permission_target_permissions = array_column(
        db_all('SELECT permission FROM user_permissions WHERE user_id=?', [$finance_permission_edit_id]),
        'permission'
    );
}
$form_errors = $_SESSION['user_registration_errors'] ?? [];
$form_values = $_SESSION['user_registration_values'] ?? [];
unset($_SESSION['user_registration_errors'], $_SESSION['user_registration_values']);
$form_value = static function (string $field, string $default = '') use ($form_values): string {
    $value = $form_values[$field] ?? $default;
    return e(is_scalar($value) ? (string) $value : $default);
};
$form_selected = static function (string $field, string $value) use ($form_values): string {
    return (string) ($form_values[$field] ?? '') === $value ? 'selected' : '';
};
$form_permission_checked = static function (string $permission) use ($form_values): string {
    $selected = $form_values['registrar_permissions'] ?? [];
    return is_array($selected) && in_array($permission, $selected, true) ? 'checked' : '';
};
$form_invalid = static function (string $field) use ($form_errors): string {
    return isset($form_errors[$field]) ? 'is-invalid' : '';
};
$form_error = static function (string $field) use ($form_errors): string {
    return isset($form_errors[$field])
        ? '<div class="invalid-feedback d-block">' . e($form_errors[$field]) . '</div>'
        : '';
};
$form_programme_selected = static function (int $programme_id) use ($form_values): string {
    $selected = $form_values['advisor_programmes'] ?? [];
    $selected_ids = is_array($selected)
        ? array_map(static fn($value): string => is_scalar($value) ? (string) $value : '', $selected)
        : [];
    return in_array((string) $programme_id, $selected_ids, true)
        ? 'selected'
        : '';
};
$page_title = 'Users';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div><div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div></header>
<div class="page-content">
<?php if (!empty($_SESSION['flash'])): $flash=$_SESSION['flash']; unset($_SESSION['flash']); ?><div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?>
<?php if($permission_target):?>
<section class="card p-4 mb-4" aria-labelledby="registrar-permissions-title">
    <div class="d-flex align-items-start justify-content-between gap-3 mb-3">
        <div>
            <h2 class="h5 mb-1" id="registrar-permissions-title">Registrar permissions</h2>
            <p class="text-muted mb-0">Manage explicit access for <?=e($permission_target['first_name'].' '.$permission_target['last_name'])?> (<?=e($permission_target['username'])?>). Unchecked permissions are denied.</p>
        </div>
        <a class="btn btn-outline-secondary btn-sm" href="<?=e(BASE_URL.'/admin/users.php')?>">Close</a>
    </div>
    <form method="post">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="update_registrar_permissions">
        <input type="hidden" name="user_id" value="<?=(int)$permission_target['id']?>">
        <div class="row g-2">
            <?php foreach(registrar_permission_catalog() as $permission=>$label):?>
                <div class="col-md-6 col-xl-4">
                    <label class="form-check border rounded p-3 h-100">
                        <input class="form-check-input" type="checkbox" name="registrar_permissions[]" value="<?=e($permission)?>" <?=in_array($permission,$permission_target_permissions,true)?'checked':''?>>
                        <span class="form-check-label fw-semibold"><?=e($label)?></span>
                    </label>
                </div>
            <?php endforeach;?>
        </div>
        <div class="d-flex justify-content-end mt-3"><button class="btn btn-maroon" type="submit">Save permissions</button></div>
    </form>
</section>
<?php endif;?>
<?php if($finance_permission_target):?>
<section class="card p-4 mb-4" aria-labelledby="finance-permissions-title">
    <div class="d-flex align-items-start justify-content-between gap-3 mb-3">
        <div>
            <h2 class="h5 mb-1" id="finance-permissions-title">Finance permissions</h2>
            <p class="text-muted mb-0">Manage explicit access for <?=e($finance_permission_target['first_name'].' '.$finance_permission_target['last_name'])?> (<?=e($finance_permission_target['username'])?>).</p>
        </div>
        <a class="btn btn-outline-secondary btn-sm" href="<?=e(BASE_URL.'/admin/users.php')?>">Close</a>
    </div>
    <form method="post">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="update_finance_permissions">
        <input type="hidden" name="user_id" value="<?=(int)$finance_permission_target['id']?>">
        <div class="row g-2">
            <?php foreach(finance_permission_catalog() as $permission=>$label):?>
                <div class="col-md-6 col-xl-4">
                    <label class="form-check border rounded p-3 h-100">
                        <input class="form-check-input" type="checkbox" name="finance_permissions[]" value="<?=e($permission)?>" <?=in_array($permission,$finance_permission_target_permissions,true)?'checked':''?>>
                        <span class="form-check-label fw-semibold"><?=e($label)?></span>
                    </label>
                </div>
            <?php endforeach;?>
        </div>
        <div class="d-flex justify-content-end mt-3"><button class="btn btn-maroon" type="submit">Save permissions</button></div>
    </form>
</section>
<?php endif;?>
<div class="card p-4 mb-4">
<h2 class="h5">Add User</h2>
<form method="post" enctype="multipart/form-data" class="row g-3" id="userRegistrationForm"><?= csrf_field() ?><input type="hidden" name="action" value="create">
<section class="col-12 user-registration-section">
<h3 class="h6">Basic user information</h3>
<div class="row g-3">
<div class="col-md-4"><label class="form-label" for="userRole">Role <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('role')?>" id="userRole" name="role" required><option value="">Select role</option><option value="student" <?=$form_selected('role','student')?>>Student</option><option value="lecturer" <?=$form_selected('role','lecturer')?>>Lecturer</option><option value="advisor" <?=$form_selected('role','advisor')?>>Academic Advisor</option><option value="academic_registrar" <?=$form_selected('role','academic_registrar')?>>Academic Registrar (legacy)</option><option value="registrar" <?=$form_selected('role','registrar')?>>Registrar</option><option value="finance" <?=$form_selected('role','finance')?>>Finance</option><option value="admin" <?=$form_selected('role','admin')?>>System Administrator</option></select><?=$form_error('role')?></div>
<div class="col-md-4"><label class="form-label" for="userFirstName">First name <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('first_name')?>" id="userFirstName" name="first_name" maxlength="60" required value="<?=$form_value('first_name')?>"><?=$form_error('first_name')?></div>
<div class="col-md-4"><label class="form-label" for="userMiddleName">Middle name</label><input class="form-control <?=$form_invalid('middle_name')?>" id="userMiddleName" name="middle_name" maxlength="60" value="<?=$form_value('middle_name')?>"><?=$form_error('middle_name')?></div>
<div class="col-md-4"><label class="form-label" for="userLastName">Last name <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('last_name')?>" id="userLastName" name="last_name" maxlength="60" required value="<?=$form_value('last_name')?>"><?=$form_error('last_name')?></div>
<div class="col-md-4"><label class="form-label" for="userEmail">Email address <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('email')?>" id="userEmail" type="email" name="email" maxlength="120" required value="<?=$form_value('email')?>"><?=$form_error('email')?></div>
<div class="col-md-4"><label class="form-label" for="userPhone">Phone number <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('phone')?>" id="userPhone" name="phone" maxlength="30" required value="<?=$form_value('phone')?>"><?=$form_error('phone')?></div>
<div class="col-md-4"><label class="form-label" for="userUsername">Username <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('username')?>" id="userUsername" name="username" maxlength="50" required value="<?=$form_value('username')?>"><?=$form_error('username')?></div>
<div class="col-md-4"><label class="form-label" for="userPassword">Initial password <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('password')?>" id="userPassword" type="password" name="password" minlength="8" required autocomplete="new-password"><?=$form_error('password')?></div>
</div>
</section>

<section class="col-12 user-registration-section" data-role-fields="student" hidden>
<h3 class="h6">Student academic information</h3>
<div class="row g-3">
<div class="col-md-4"><label class="form-label" for="studentNumber">Student number <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('student_number')?>" id="studentNumber" name="student_number" maxlength="30" data-required="true" value="<?=$form_value('student_number')?>"><?=$form_error('student_number')?></div>
<div class="col-md-4"><label class="form-label" for="registrationNumber">Registration number <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('registration_number')?>" id="registrationNumber" name="registration_number" maxlength="40" data-required="true" value="<?=$form_value('registration_number')?>"><?=$form_error('registration_number')?></div>
<div class="col-md-4"><label class="form-label" for="studentProgramme">Programme <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('programme_id')?>" id="studentProgramme" name="programme_id" data-required="true"><option value="">Select programme</option><?php foreach($programmes as $row):?><option value="<?=(int)$row['id']?>" data-department="<?=e($row['department_name'])?>" data-duration-years="<?=(int)$row['duration_years']?>" data-semesters-per-year="<?=(int)$row['semesters_per_year']?>" <?=$form_selected('programme_id',(string)$row['id'])?>><?=e($row['name'])?></option><?php endforeach;?></select><div class="form-text">Department: <span id="studentDepartment">Select a programme</span></div><?=$form_error('programme_id')?></div>
<div class="col-md-3"><label class="form-label" for="studentYear">Year of study <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('current_year')?>" id="studentYear" type="number" name="current_year" min="1" data-required="true" value="<?=$form_value('current_year','1')?>"><?=$form_error('current_year')?></div>
<div class="col-md-3"><label class="form-label" for="studentSemester">Current semester <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('current_semester')?>" id="studentSemester" type="number" name="current_semester" min="1" data-required="true" value="<?=$form_value('current_semester','1')?>"><?=$form_error('current_semester')?></div>
<div class="col-md-3"><label class="form-label" for="entryAcademicYear">Admission academic year <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('entry_academic_year')?>" id="entryAcademicYear" name="entry_academic_year" maxlength="9" pattern="[0-9]{4}/[0-9]{4}" placeholder="2026/2027" data-required="true" value="<?=$form_value('entry_academic_year')?>"><?=$form_error('entry_academic_year')?></div>
<div class="col-md-3"><label class="form-label" for="studentStatus">Study status <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('study_status')?>" id="studentStatus" name="study_status" data-required="true"><option value="">Select status</option><?php foreach(['active'=>'Active','deferred'=>'Deferred','suspended'=>'Suspended','withdrawn'=>'Withdrawn','graduated'=>'Graduated','completed'=>'Completed'] as $value=>$label):?><option value="<?=e($value)?>" <?=$form_selected('study_status',$value)?>><?=e($label)?></option><?php endforeach;?></select><?=$form_error('study_status')?></div>
<div class="col-md-3"><label class="form-label" for="studentGender">Gender</label><select class="form-select <?=$form_invalid('gender')?>" id="studentGender" name="gender"><option value="">Select gender</option><option value="Male" <?=$form_selected('gender','Male')?>>Male</option><option value="Female" <?=$form_selected('gender','Female')?>>Female</option></select><?=$form_error('gender')?></div>
<div class="col-md-3"><label class="form-label" for="studentDob">Date of birth</label><input class="form-control <?=$form_invalid('date_of_birth')?>" id="studentDob" type="date" name="date_of_birth" value="<?=$form_value('date_of_birth')?>"><?=$form_error('date_of_birth')?></div>
<div class="col-md-3"><label class="form-label" for="studentNationality">Nationality</label><input class="form-control <?=$form_invalid('nationality')?>" id="studentNationality" name="nationality" maxlength="60" value="<?=$form_value('nationality')?>"><?=$form_error('nationality')?></div>
<div class="col-md-3"><label class="form-label" for="studentCampus">Campus</label><input class="form-control <?=$form_invalid('campus')?>" id="studentCampus" name="campus" maxlength="60" value="<?=$form_value('campus','Main Campus')?>"><?=$form_error('campus')?></div>
<div class="col-md-3"><label class="form-label" for="studentIntake">Intake</label><input class="form-control <?=$form_invalid('intake')?>" id="studentIntake" name="intake" maxlength="20" placeholder="e.g. August" value="<?=$form_value('intake')?>"><?=$form_error('intake')?></div>
<div class="col-md-3"><label class="form-label" for="studentStudyTime">Study time <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('study_time')?>" id="studentStudyTime" name="study_time" data-required="true"><option value="Day" <?=$form_selected('study_time','Day') ?: ($form_value('study_time','Day')==='Day'?'selected':'')?>>Day</option><option value="Evening" <?=$form_selected('study_time','Evening')?>>Evening</option><option value="Weekend" <?=$form_selected('study_time','Weekend')?>>Weekend</option><option value="Distance" <?=$form_selected('study_time','Distance')?>>Distance</option></select><?=$form_error('study_time')?></div>
<div class="col-md-6"><label class="form-label" for="studentAdvisor">Academic advisor</label><select class="form-select <?=$form_invalid('advisor_id')?>" id="studentAdvisor" name="advisor_id"><option value="">Select advisor (if assigned)</option><?php foreach($advisors as $row):?><option value="<?=(int)$row['id']?>" <?=$form_selected('advisor_id',(string)$row['id'])?>><?=e($row['first_name'].' '.$row['last_name'])?></option><?php endforeach;?></select><?=$form_error('advisor_id')?></div>
</div>
</section>

<section class="col-12 user-registration-section" data-role-fields="lecturer" hidden>
<h3 class="h6">Lecturer professional information</h3>
<div class="row g-3">
<div class="col-md-4"><label class="form-label" for="lecturerStaffNumber">Staff number <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('staff_number')?>" id="lecturerStaffNumber" name="staff_number" maxlength="30" data-required="true" value="<?=$form_value('staff_number')?>"><?=$form_error('staff_number')?></div>
<div class="col-md-4"><label class="form-label" for="lecturerDepartment">Department <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('department_id')?>" id="lecturerDepartment" name="department_id" data-required="true"><option value="">Select department</option><?php foreach($departments as $row):?><option value="<?=(int)$row['id']?>" <?=$form_selected('department_id',(string)$row['id'])?>><?=e($row['name'])?></option><?php endforeach;?></select><?=$form_error('department_id')?></div>
<div class="col-md-4"><label class="form-label" for="lecturerTitle">Academic title</label><input class="form-control <?=$form_invalid('academic_title')?>" id="lecturerTitle" name="academic_title" maxlength="80" placeholder="e.g. Senior Lecturer" value="<?=$form_value('academic_title')?>"><?=$form_error('academic_title')?></div>
<div class="col-md-4"><label class="form-label" for="lecturerEmploymentType">Employment type <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('employment_type')?>" id="lecturerEmploymentType" name="employment_type" data-required="true"><option value="">Select employment type</option><option value="full_time" <?=$form_selected('employment_type','full_time')?>>Full-time</option><option value="part_time" <?=$form_selected('employment_type','part_time')?>>Part-time</option><option value="contract" <?=$form_selected('employment_type','contract')?>>Contract</option><option value="other" <?=$form_selected('employment_type','other')?>>Other</option></select><?=$form_error('employment_type')?></div>
<div class="col-md-4"><label class="form-label" for="lecturerEmploymentStatus">Employment status <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('employment_status')?>" id="lecturerEmploymentStatus" name="employment_status" data-required="true"><option value="">Select status</option><option value="active" <?=$form_selected('employment_status','active')?>>Active</option><option value="inactive" <?=$form_selected('employment_status','inactive')?>>Inactive</option></select><?=$form_error('employment_status')?></div>
<div class="col-md-4"><label class="form-label" for="lecturerSpecialization">Specialization</label><input class="form-control <?=$form_invalid('specialization')?>" id="lecturerSpecialization" name="specialization" maxlength="150" value="<?=$form_value('specialization')?>"><?=$form_error('specialization')?></div>
</div>
</section>

<section class="col-12 user-registration-section" data-role-fields="advisor" hidden>
<h3 class="h6">Academic advisor information</h3>
<div class="row g-3">
<div class="col-md-4"><label class="form-label" for="advisorStaffNumber">Staff number <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('staff_number')?>" id="advisorStaffNumber" name="staff_number" maxlength="30" data-required="true" value="<?=$form_value('staff_number')?>"><?=$form_error('staff_number')?></div>
<div class="col-md-4"><label class="form-label" for="advisorDepartment">Department <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('department_id')?>" id="advisorDepartment" name="department_id" data-required="true"><option value="">Select department</option><?php foreach($departments as $row):?><option value="<?=(int)$row['id']?>" <?=$form_selected('department_id',(string)$row['id'])?>><?=e($row['name'])?></option><?php endforeach;?></select><?=$form_error('department_id')?></div>
<div class="col-md-4"><label class="form-label" for="advisorTitle">Academic title</label><input class="form-control <?=$form_invalid('academic_title')?>" id="advisorTitle" name="academic_title" maxlength="80" value="<?=$form_value('academic_title')?>"><?=$form_error('academic_title')?></div>
<div class="col-md-4"><label class="form-label" for="advisorEmploymentStatus">Employment status <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('employment_status')?>" id="advisorEmploymentStatus" name="employment_status" data-required="true"><option value="">Select status</option><option value="active" <?=$form_selected('employment_status','active')?>>Active</option><option value="inactive" <?=$form_selected('employment_status','inactive')?>>Inactive</option></select><?=$form_error('employment_status')?></div>
<div class="col-md-4"><label class="form-label" for="advisorSpecialization">Specialization</label><input class="form-control <?=$form_invalid('specialization')?>" id="advisorSpecialization" name="specialization" maxlength="150" value="<?=$form_value('specialization')?>"><?=$form_error('specialization')?></div>
<div class="col-md-4"><label class="form-label" for="advisorProgrammes">Assigned programmes</label><select class="form-select <?=$form_invalid('advisor_programmes')?>" id="advisorProgrammes" name="advisor_programmes[]" multiple><?php foreach($programmes as $row):?><option value="<?=(int)$row['id']?>" <?=$form_programme_selected((int)$row['id'])?>><?=e($row['name'])?></option><?php endforeach;?></select><div class="form-text">Select one or more programmes this advisor supports.</div><?=$form_error('advisor_programmes')?></div>
</div>
</section>

<section class="col-12 user-registration-section" data-role-fields="academic_registrar" hidden>
<h3 class="h6">Academic Registrar information</h3>
<div class="row g-3">
<div class="col-md-4"><label class="form-label" for="registrarStaffNumber">Staff number</label><input class="form-control" id="registrarStaffNumber" name="staff_number" maxlength="30" value="<?=$form_value('staff_number')?>"></div>
<div class="col-md-4"><label class="form-label" for="registrarDepartment">Department</label><select class="form-select" id="registrarDepartment" name="department_id"><option value="">Select department (optional)</option><?php foreach($departments as $row):?><option value="<?=(int)$row['id']?>" <?=$form_selected('department_id',(string)$row['id'])?>><?=e($row['name'])?></option><?php endforeach;?></select></div>
<div class="col-md-4"><label class="form-label" for="registrarPosition">Official position <span class="text-danger">*</span></label><input class="form-control" id="registrarPosition" name="admin_position" maxlength="100" data-required="true" value="<?=$form_value('admin_position')?>"></div>
<div class="col-md-4"><label class="form-label" for="registrarType">Office role <span class="text-danger">*</span></label><select class="form-select" id="registrarType" name="admin_type" data-required="true"><option value="">Select office role</option><option value="academic_results_approver" <?=$form_selected('admin_type','academic_results_approver')?>>Academic Results Approver</option><option value="academic_registrar" <?=$form_selected('admin_type','academic_registrar')?>>Academic Registrar</option><option value="results_publication_officer" <?=$form_selected('admin_type','results_publication_officer')?>>Results Publication Officer</option></select></div>
</div>
</section>

<section class="col-12 user-registration-section" data-role-fields="registrar" hidden>
<h3 class="h6">Registrar access</h3>
<p class="text-muted">New registrar accounts start with no permissions. Grant only the access needed for the role.</p>
<div class="row g-2">
<?php foreach(registrar_permission_catalog() as $permission=>$label):?>
<div class="col-md-6 col-xl-4">
<label class="form-check border rounded p-3 h-100">
<input class="form-check-input" type="checkbox" name="registrar_permissions[]" value="<?=e($permission)?>" <?=$form_permission_checked($permission)?>>
<span class="form-check-label fw-semibold"><?=e($label)?></span>
</label>
</div>
<?php endforeach;?>
</div>
<?=$form_error('registrar_permissions')?>
</section>

<section class="col-12 user-registration-section" data-role-fields="finance" hidden>
<h3 class="h6">Finance permissions</h3>
<div class="row g-2">
<?php foreach(finance_permission_catalog() as $permission=>$label):?>
<div class="col-md-6 col-xl-4">
<label class="form-check border rounded p-3 h-100">
<input class="form-check-input" type="checkbox" name="finance_permissions[]" value="<?=e($permission)?>">
<span class="form-check-label fw-semibold"><?=e($label)?></span>
</label>
</div>
<?php endforeach;?>
</div>
</section>

<section class="col-12 user-registration-section" data-role-fields="admin" hidden>
<h3 class="h6">Administrative information</h3>
<div class="row g-3">
<div class="col-md-4"><label class="form-label" for="adminStaffNumber">Staff number</label><input class="form-control <?=$form_invalid('staff_number')?>" id="adminStaffNumber" name="staff_number" maxlength="30" value="<?=$form_value('staff_number')?>"><?=$form_error('staff_number')?></div>
<div class="col-md-4"><label class="form-label" for="adminDepartment">Department</label><select class="form-select <?=$form_invalid('department_id')?>" id="adminDepartment" name="department_id"><option value="">Select department (optional)</option><?php foreach($departments as $row):?><option value="<?=(int)$row['id']?>" <?=$form_selected('department_id',(string)$row['id'])?>><?=e($row['name'])?></option><?php endforeach;?></select><?=$form_error('department_id')?></div>
<div class="col-md-4"><label class="form-label" for="adminPosition">Administrative position <span class="text-danger">*</span></label><input class="form-control <?=$form_invalid('admin_position')?>" id="adminPosition" name="admin_position" maxlength="100" data-required="true" value="<?=$form_value('admin_position')?>"><?=$form_error('admin_position')?></div>
<div class="col-md-4"><label class="form-label" for="adminType">Administrator type <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('admin_type')?>" id="adminType" name="admin_type" data-required="true"><option value="">Select administrator type</option><option value="system_administrator" <?=$form_selected('admin_type','system_administrator')?>>System Administrator</option><option value="academic_results_approver" <?=$form_selected('admin_type','academic_results_approver')?>>Academic Results Approver</option><option value="results_publication_officer" <?=$form_selected('admin_type','results_publication_officer')?>>Results Publication Officer</option><option value="other" <?=$form_selected('admin_type','other')?>>Other</option></select><?=$form_error('admin_type')?></div>
<div class="col-12"><div class="form-text">Mark approval and results publication permissions are managed separately from the Users list.</div></div>
</div>
</section>

<section class="col-12 user-registration-section">
<h3 class="h6">Account and profile settings</h3>
<div class="row g-3">
<div class="col-md-4"><label class="form-label" for="userStatus">Account status <span class="text-danger">*</span></label><select class="form-select <?=$form_invalid('status')?>" id="userStatus" name="status" required><option value="active" <?=$form_selected('status','active') ?: ($form_value('status','active')==='active'?'selected':'')?>>Active</option><option value="inactive" <?=$form_selected('status','inactive')?>>Inactive</option></select><?=$form_error('status')?></div>
<div class="col-md-8"><label class="form-label" for="profilePicture">Profile picture <span class="text-muted">(optional; JPG or PNG, up to 5 MB)</span></label><div class="d-flex align-items-center gap-3"><img id="profilePicturePreview" class="user-profile-picture-preview" src="<?=e(profile_picture_src(null))?>" alt="Profile picture preview"><div class="flex-grow-1"><?php if($can_manage_profile_pictures):?><input class="form-control <?=$form_invalid('profile_picture')?>" id="profilePicture" type="file" name="profile_picture" accept=".jpg,.jpeg,.png,image/jpeg,image/png" onchange="previewProfilePicture(this)"><div class="form-text">Images must be at least 64 x 64 and no larger than 4096 x 4096 pixels.</div><?=$form_error('profile_picture')?><?php else:?><div class="form-text">Only administrators authorized to manage profile pictures can upload one.</div><?php endif;?></div></div></div>
</div>
</section>
<div class="col-12"><button class="btn btn-maroon">Create User</button></div>
</form></div>
<form class="card p-3 mb-3 d-flex gap-2"><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search users"><button class="btn btn-maroon">Search</button></form>
<div class="card p-3"><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Name</th><th>Username</th><th>Registration No.</th><th>Role</th><th>Registrar permissions</th><th>Status</th><th>Mark approvals</th><th>Result publication</th><th>Retake authorization</th><th>Profile picture management</th><th>Actions</th></tr></thead><tbody>
<?php foreach($users as $row): ?><tr><td><?= e($row['first_name'].' '.$row['last_name']) ?></td><td><?= e($row['username']) ?></td><td><?= e($row['registration_number']??'—') ?></td><td><?= e($row['role']) ?></td><td><?php if($row['role']==='registrar'):?><a class="btn btn-sm btn-outline-primary" href="<?=e(BASE_URL.'/admin/users.php?permissions='.(int)$row['id'])?>">Manage permissions</a><?php elseif($row['role']==='finance'):?><a class="btn btn-sm btn-outline-primary" href="<?=e(BASE_URL.'/admin/users.php?finance_permissions='.(int)$row['id'])?>">Manage permissions</a><?php else:?><span class="text-muted">—</span><?php endif;?></td><td><span class="badge <?= $row['status']==='active'?'bg-success':'bg-secondary' ?>"><?= e(strtoupper($row['status'])) ?></span></td><td>
<?php if($row['role']==='academic_registrar'): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="approval_permission"><input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>"><button class="btn btn-sm <?= (int)$row['can_approve_marks']===1?'btn-outline-danger':'btn-outline-success' ?>"><?= (int)$row['can_approve_marks']===1?'Revoke':'Grant' ?></button></form><?php else: ?><span class="text-muted">—</span><?php endif; ?></td><td>
<?php if($row['role']==='academic_registrar'): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="publication_permission"><input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>"><button class="btn btn-sm <?= (int)$row['can_publish_results']===1?'btn-outline-danger':'btn-outline-success' ?>"><?= (int)$row['can_publish_results']===1?'Revoke':'Grant' ?></button></form><?php else: ?><span class="text-muted">—</span><?php endif; ?></td><td>
<?php if($row['role']==='academic_registrar'): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="retake_authorization_permission"><input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>"><button class="btn btn-sm <?= (int)($row['can_authorize_retakes']??0)===1?'btn-outline-danger':'btn-outline-success' ?>"><?= (int)($row['can_authorize_retakes']??0)===1?'Revoke':'Grant' ?></button></form><?php else: ?><span class="text-muted">—</span><?php endif; ?></td><td>
<?php if(in_array($row['role'],['admin','academic_registrar'],true)): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="profile_picture_permission"><input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>"><button class="btn btn-sm <?= (int)$row['can_manage_profile_pictures']===1?'btn-outline-danger':'btn-outline-success' ?>"><?= (int)$row['can_manage_profile_pictures']===1?'Revoke':'Grant' ?></button></form><?php else: ?><span class="text-muted">—</span><?php endif; ?></td><td>
<form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>"><input type="hidden" name="status" value="<?= e($row['status']) ?>"><button class="btn btn-sm btn-outline-secondary">Toggle</button></form>
<button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="collapse" data-bs-target="#reset<?= (int)$row['id'] ?>">Reset</button>
<div class="collapse mt-2" id="reset<?= (int)$row['id'] ?>"><form method="post" class="d-flex gap-2"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>"><input class="form-control form-control-sm" type="password" name="password" minlength="8" required><button class="btn btn-sm btn-danger">Save</button></form></div>
<button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#edit<?= (int)$row['id'] ?>">Edit profile</button>
</td></tr>
<tr><td colspan="11"><div class="collapse" id="edit<?= (int)$row['id'] ?>"><form method="post" enctype="multipart/form-data" class="card card-body bg-light row g-3 mx-0"><?= csrf_field() ?><input type="hidden" name="action" value="update_user_profile"><input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>">
<div class="col-md-4"><label class="form-label" for="editFirstName<?= (int)$row['id'] ?>">First name</label><input class="form-control" id="editFirstName<?= (int)$row['id'] ?>" name="first_name" maxlength="60" required value="<?= e($row['first_name']) ?>"></div>
<div class="col-md-4"><label class="form-label" for="editMiddleName<?= (int)$row['id'] ?>">Middle name</label><input class="form-control" id="editMiddleName<?= (int)$row['id'] ?>" name="middle_name" maxlength="60" value="<?= e($row['middle_name']??'') ?>"></div>
<div class="col-md-4"><label class="form-label" for="editLastName<?= (int)$row['id'] ?>">Last name</label><input class="form-control" id="editLastName<?= (int)$row['id'] ?>" name="last_name" maxlength="60" required value="<?= e($row['last_name']) ?>"></div>
<?php if($row['student_profile_id']!==null): ?><div class="col-md-6"><label class="form-label" for="editRegistration<?= (int)$row['id'] ?>">Registration number</label><input class="form-control" id="editRegistration<?= (int)$row['id'] ?>" name="registration_number" maxlength="40" required value="<?= e($row['registration_number']) ?>"><div class="form-text">This changes the academic registration number, not the login username.</div></div><?php endif; ?>
<div class="col-md-6"><label class="form-label" for="editPicture<?= (int)$row['id'] ?>">Profile picture</label><div class="d-flex align-items-center gap-3"><img class="user-profile-picture-preview" src="<?= e(profile_picture_src($row)) ?>" alt="Current profile picture"><div class="flex-grow-1"><?php if($can_manage_profile_pictures): ?><input class="form-control" id="editPicture<?= (int)$row['id'] ?>" type="file" name="profile_picture" accept=".jpg,.jpeg,.png,image/jpeg,image/png"><div class="form-text">Optional replacement; JPG or PNG, up to 5 MB.</div><?php else: ?><div class="form-text">You are not authorized to update profile pictures.</div><?php endif; ?></div></div></div>
<div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit">Save changes</button><button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#edit<?= (int)$row['id'] ?>">Cancel</button></div>
</form></div></td></tr><?php endforeach; ?>
</tbody></table></div></div>
</div>
<script>
const userRegistrationForm = document.getElementById('userRegistrationForm');
const userRoleSelect = document.getElementById('userRole');
const roleSections = userRegistrationForm.querySelectorAll('[data-role-fields]');
const programmeSelect = document.getElementById('studentProgramme');
const studentDepartment = document.getElementById('studentDepartment');
const studentYear = document.getElementById('studentYear');
const studentSemester = document.getElementById('studentSemester');

function updateRegistrationRoleFields() {
    const role = userRoleSelect.value;
    roleSections.forEach((section) => {
        const visible = section.dataset.roleFields.split(',').includes(role);
        section.hidden = !visible;
        section.querySelectorAll('input, select, textarea').forEach((field) => {
            field.disabled = !visible;
            if (field.dataset.required === 'true') field.required = visible;
        });
    });
}

function updateStudentProgrammeDetails() {
    const selectedOption = programmeSelect.options[programmeSelect.selectedIndex];
    const department = selectedOption && selectedOption.value ? selectedOption.dataset.department : '';
    const durationYears = selectedOption && selectedOption.value ? selectedOption.dataset.durationYears : '';
    const semestersPerYear = selectedOption && selectedOption.value ? selectedOption.dataset.semestersPerYear : '';
    studentDepartment.textContent = department || 'Select a programme';
    if (durationYears) studentYear.max = durationYears;
    else studentYear.removeAttribute('max');
    if (semestersPerYear) studentSemester.max = semestersPerYear;
    else studentSemester.removeAttribute('max');
}

userRoleSelect.addEventListener('change', updateRegistrationRoleFields);
programmeSelect.addEventListener('change', updateStudentProgrammeDetails);
updateRegistrationRoleFields();
updateStudentProgrammeDetails();

function previewProfilePicture(input) {
    const preview = document.getElementById('profilePicturePreview');
    const file = input.files && input.files[0];
    if (!preview || !file) return;
    if (preview.dataset.previewUrl) URL.revokeObjectURL(preview.dataset.previewUrl);
    const previewUrl = URL.createObjectURL(file);
    preview.dataset.previewUrl = previewUrl;
    preview.src = previewUrl;
}
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
