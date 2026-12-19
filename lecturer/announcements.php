<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('lecturer');

$lecturer_id = (int) current_user()['id'];
$offering_id = (int) ($_GET['offering_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Your session expired. Please try again.');
    } else {
        $action = trim((string) ($_POST['action'] ?? ''));
        $posted_offering_id = (int) ($_POST['offering_id'] ?? 0);
        $owned = db_one(
            'SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',
            [$posted_offering_id, $lecturer_id]
        );

        if (!$owned) {
            flash('danger', 'You can only manage announcements for your assigned courses.');
        } elseif ($action === 'save') {
            $announcement_id = (int) ($_POST['announcement_id'] ?? 0);
            $title = trim((string) ($_POST['title'] ?? ''));
            $message = trim((string) ($_POST['message'] ?? ''));
            $status = trim((string) ($_POST['publication_status'] ?? 'draft'));
            if ($title === '' || strlen($title) > 150 || $message === '' || strlen($message) > 10000
                || !in_array($status, ['draft', 'published', 'archived'], true)) {
                flash('danger', 'Enter a valid title and message.');
            } else {
                $pdo = db();
                try {
                    $pdo->beginTransaction();
                    if ($announcement_id > 0) {
                        $existing = db_one(
                            'SELECT id FROM course_announcements WHERE id=? AND offering_id=? AND lecturer_id=?',
                            [$announcement_id, $posted_offering_id, $lecturer_id]
                        );
                        if (!$existing) {
                            throw new DomainException('Announcement not found.');
                        }
                        db_run(
                            'UPDATE course_announcements
                             SET title=?,message=?,publication_status=?,
                                 published_at=CASE WHEN ?="published" THEN COALESCE(published_at,NOW()) ELSE NULL END
                             WHERE id=?',
                            [$title, $message, $status, $status, $announcement_id]
                        );
                        $id = $announcement_id;
                    } else {
                        db_run(
                            'INSERT INTO course_announcements
                             (offering_id,lecturer_id,title,message,publication_status,published_at)
                             VALUES (?,?,?,?,?,CASE WHEN ?="published" THEN NOW() ELSE NULL END)',
                            [$posted_offering_id, $lecturer_id, $title, $message, $status, $status]
                        );
                        $id = (int) $pdo->lastInsertId();
                    }

                    if ($status === 'published') {
                        $students = db_all(
                            'SELECT DISTINCT u.id
                             FROM enrolments e
                             JOIN students s ON s.id=e.student_id
                             JOIN users u ON u.id=s.user_id
                             WHERE e.offering_id=? AND e.status="enrolled"',
                            [$posted_offering_id]
                        );
                        foreach ($students as $student) {
                            db_run(
                                'INSERT INTO notifications (user_id,message,link,is_read,created_at)
                                 VALUES (?, ?, ?, 0, NOW())',
                                [(int) $student['id'], 'New course announcement: ' . $title,
                                 '/student/course.php?id=' . $posted_offering_id . '&tab=announcements']
                            );
                        }
                    }
                    audit_log($lecturer_id, 'course_announcement_saved', 'Saved announcement ' . $id);
                    $pdo->commit();
                    flash('success', $announcement_id > 0 ? 'Announcement updated.' : 'Announcement created.');
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log($error->getMessage());
                    flash('danger', 'The announcement could not be saved.');
                }
            }
        } else {
            flash('danger', 'Choose a valid announcement action.');
        }
        $offering_id = $posted_offering_id;
    }
    redirect('/lecturer/announcements.php?offering_id=' . $offering_id);
}

$offerings = db_all(
    'SELECT co.id,c.code,c.name
     FROM course_offerings co JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=? ORDER BY c.code',
    [$lecturer_id]
);
$offering_ids = array_map('intval', array_column($offerings, 'id'));
if (!in_array($offering_id, $offering_ids, true)) {
    $offering_id = (int) ($offerings[0]['id'] ?? 0);
}
$announcements = $offering_id
    ? db_all(
        'SELECT * FROM course_announcements
         WHERE offering_id=? AND lecturer_id=? ORDER BY published_at DESC,created_at DESC',
        [$offering_id, $lecturer_id]
    )
    : [];

$page_title = 'Course Announcements';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
    <header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
    <div class="page-content">
        <?php $flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); if ($flash): ?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php endif; ?>
        <?php if (!$offerings): ?><div class="card p-4"><div class="empty-state">No course offerings have been assigned to you.</div></div>
        <?php else: ?>
            <form method="get" class="card p-3 mb-4"><label class="form-label" for="announcementOffering">Course offering</label><select class="form-select" id="announcementOffering" name="offering_id" onchange="this.form.submit()"><?php foreach ($offerings as $offering): ?><option value="<?=(int)$offering['id']?>" <?=$offering_id==(int)$offering['id']?'selected':''?>><?=e($offering['code'].' · '.$offering['name'])?></option><?php endforeach; ?></select></form>
            <section class="card p-4 mb-4">
                <h1 class="h5">Create announcement</h1>
                <form method="post"><?=csrf_field()?><input type="hidden" name="action" value="save"><input type="hidden" name="offering_id" value="<?=(int)$offering_id?>">
                    <div class="mb-3"><label class="form-label" for="announcementTitle">Title</label><input class="form-control" id="announcementTitle" name="title" maxlength="150" required></div>
                    <div class="mb-3"><label class="form-label" for="announcementMessage">Message</label><textarea class="form-control" id="announcementMessage" name="message" rows="5" maxlength="10000" required></textarea></div>
                    <div class="mb-3"><label class="form-label" for="announcementStatus">Status</label><select class="form-select" id="announcementStatus" name="publication_status"><option value="draft">Draft</option><option value="published">Published</option><option value="archived">Archived</option></select></div>
                    <button class="btn btn-maroon">Save Announcement</button>
                </form>
            </section>
            <section class="card p-4">
                <h2 class="h5">Announcements</h2>
                <?php if (!$announcements): ?><div class="empty-state">No announcements for this course yet.</div>
                <?php else: foreach ($announcements as $announcement): ?>
                    <article class="border-bottom py-3"><div class="d-flex justify-content-between align-items-start gap-3"><div><strong><?=e($announcement['title'])?></strong><div class="small text-muted"><?=e(ucfirst($announcement['publication_status']))?><?=!empty($announcement['published_at'])?' · Published '.e(date('d M Y, H:i',strtotime($announcement['published_at']))):''?></div></div></div><div class="mt-2"><?=nl2br(e($announcement['message']))?></div>
                        <?php if ($announcement['publication_status'] !== 'published'): ?>
                            <form method="post" class="mt-2"><?=csrf_field()?><input type="hidden" name="action" value="save"><input type="hidden" name="announcement_id" value="<?=(int)$announcement['id']?>"><input type="hidden" name="offering_id" value="<?=(int)$offering_id?>"><input type="hidden" name="title" value="<?=e($announcement['title'])?>"><input type="hidden" name="message" value="<?=e($announcement['message'])?>"><input type="hidden" name="publication_status" value="published"><button class="btn btn-sm btn-maroon">Publish</button></form>
                        <?php endif; ?>
                    </article>
                <?php endforeach; endif; ?>
            </section>
        <?php endif; ?>
    </div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
