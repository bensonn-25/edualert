<?php
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role('student');

$student = current_student();
$student_id = (int) $student['id'];
$courses = db_all(
    'SELECT co.id,c.code,c.name FROM enrolments e
     JOIN course_offerings co ON co.id=e.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE e.student_id=? AND e.status="enrolled"
     ORDER BY c.code',
    [$student_id]
);
$course_ids = array_map('intval', array_column($courses, 'id'));
$offering_id = (int) ($_GET['offering_id'] ?? 0);
if (!in_array($offering_id, $course_ids, true)) {
    $offering_id = 0;
}
$search = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
$search_term = '%' . $search . '%';
$materials = db_all(
    'SELECT m.id,m.title,m.description,m.category,m.resource_url,m.file_path,m.available_at,m.uploaded_at,
            c.code,c.name AS course_name,t.title AS topic_title
     FROM materials m
     JOIN course_offerings co ON co.id=m.offering_id
     JOIN courses c ON c.id=co.course_id
     LEFT JOIN course_topics t ON t.id=m.topic_id
     WHERE EXISTS (
         SELECT 1 FROM enrolments e
         WHERE e.offering_id=co.id AND e.student_id=? AND e.status="enrolled"
     )
       AND (?=0 OR co.id=?)
       AND (m.publication_status="published"
            OR (m.publication_status="scheduled" AND m.available_at IS NOT NULL AND m.available_at<=NOW()))
       AND (m.available_at IS NULL OR m.available_at<=NOW())
       AND m.is_restricted=0
       AND (m.topic_id IS NULL OR (
            t.id IS NOT NULL AND t.status="published" AND (t.available_at IS NULL OR t.available_at<=NOW())
       ))
       AND (?="" OR m.title LIKE ? OR COALESCE(m.description,"") LIKE ? OR COALESCE(t.title,"") LIKE ?)
     ORDER BY c.code,m.uploaded_at DESC',
    [$student_id,$offering_id,$offering_id,$search,$search_term,$search_term,$search_term]
);
$page_title = 'Learning Materials';
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <div class="mb-4"><h1 class="h3 mb-1">Learning Materials</h1><p class="text-muted mb-0">Resources published for your confirmed course enrolments.</p></div>
        <form method="get" class="card p-3 mb-4 row g-3">
            <div class="col-md-5"><label class="form-label" for="materialCourse">Course</label><select class="form-select" id="materialCourse" name="offering_id"><option value="0">All courses</option><?php foreach($courses as $course):?><option value="<?=(int)$course['id']?>" <?=$offering_id===(int)$course['id']?'selected':''?>><?=e($course['code'].' · '.$course['name'])?></option><?php endforeach;?></select></div>
            <div class="col-md-5"><label class="form-label" for="materialSearch">Search</label><input class="form-control" id="materialSearch" name="q" value="<?=e($search)?>" placeholder="Title, description or topic"></div>
            <div class="col-md-2 d-flex align-items-end"><button class="btn btn-maroon w-100">Filter</button></div>
        </form>
        <section class="card p-4">
            <?php if(!$materials):?><div class="empty-state">No materials match your courses and filters.</div><?php else:?>
                <div class="table-responsive"><table class="table align-middle"><thead><tr><th>Material</th><th>Course</th><th>Topic</th><th>Type</th><th>Available</th><th></th></tr></thead><tbody>
                <?php foreach($materials as $material):?><tr>
                    <td><strong><?=e($material['title'])?></strong><?php if($material['description']):?><div class="small text-muted"><?=e($material['description'])?></div><?php endif;?></td>
                    <td><?=e($material['code'].' · '.$material['course_name'])?></td><td><?=e($material['topic_title']?:'Course-wide')?></td>
                    <td><?=e(ucfirst($material['category']))?></td><td><?=e(date('d M Y, H:i',strtotime($material['available_at']?:$material['uploaded_at'])))?></td>
                    <td><?php if($material['resource_url']):?><a class="btn btn-sm btn-outline-secondary" href="<?=e($material['resource_url'])?>" target="_blank" rel="noopener noreferrer">Open</a><?php else:?><a class="btn btn-sm btn-outline-secondary" href="<?=e(BASE_URL.'/material_download.php?id='.(int)$material['id'])?>">Download</a><?php endif;?></td>
                </tr><?php endforeach;?>
                </tbody></table></div>
            <?php endif;?>
        </section>
    </div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
