<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('lecturer');

$offering_id = (int) ($_GET['offering_id'] ?? 0);
redirect('/lecturer/assessment_structure.php' . ($offering_id > 0 ? '?offering_id=' . $offering_id : ''));
