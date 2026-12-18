<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role('student');

$offering_id = (int) ($_GET['offering_id'] ?? $_GET['id'] ?? 0);
if ($offering_id < 1) {
    redirect('/student/elearning/courses.php');
}
redirect('/student/course.php?id=' . $offering_id);
