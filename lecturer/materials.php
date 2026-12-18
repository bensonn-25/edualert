<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('lecturer');

$lecturer_id = (int) current_user()['id'];
$post_string = static function (string $key): string {
    return isset($_POST[$key]) && is_string($_POST[$key]) ? trim($_POST[$key]) : '';
};
$parse_availability = static function (string $value): ?string {
    if ($value === '') {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
    if (!$date || $date->format('Y-m-d\TH:i') !== $value) {
        throw new DomainException('Enter a valid material availability date and time.');
    }
    return $date->format('Y-m-d H:i:s');
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $stored_upload = null;
    if (!csrf_check()) {
        flash('danger', 'Your session expired. Please try again.');
    } else {
        try {
            $action = $post_string('action');
            if ($action === 'create_topic') {
                $offering_id = (int) $post_string('offering_id');
                $title = $post_string('title');
                $description = $post_string('description');
                $position = filter_var($post_string('position'), FILTER_VALIDATE_INT);
                $status = $post_string('status');
                $available_at = $parse_availability($post_string('available_at'));
                $offering = db_one(
                    'SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',
                    [$offering_id, $lecturer_id]
                );
                if (!$offering || $title === '' || strlen($title) > 150
                    || strlen($description) > 5000 || $position === false || $position < 1
                    || !in_array($status, ['draft', 'published', 'archived'], true)) {
                    throw new DomainException('Enter a valid course topic and select one of your assigned courses.');
                }
                $pdo = db();
                $pdo->beginTransaction();
                db_run(
                    'INSERT INTO course_topics (offering_id,title,description,position,status,available_at,created_by)
                     VALUES (?,?,?,?,?,?,?)',
                    [$offering_id, $title, $description ?: null, $position, $status, $available_at, $lecturer_id]
                );
                audit_log($lecturer_id, 'course_topic_created', 'Created topic ' . $title);
                $pdo->commit();
                flash('success', 'Course topic created.');
            } elseif ($action === 'update_topic') {
                $topic_id = (int) $post_string('topic_id');
                $title = $post_string('title');
                $description = $post_string('description');
                $position = filter_var($post_string('position'), FILTER_VALIDATE_INT);
                $status = $post_string('status');
                $available_at = $parse_availability($post_string('available_at'));
                $topic = db_one(
                    'SELECT t.id FROM course_topics t
                     JOIN course_offerings co ON co.id=t.offering_id
                     WHERE t.id=? AND co.lecturer_id=?',
                    [$topic_id, $lecturer_id]
                );
                if (!$topic || $title === '' || strlen($title) > 150
                    || strlen($description) > 5000 || $position === false || $position < 1
                    || !in_array($status, ['draft', 'published', 'archived'], true)) {
                    throw new DomainException('Enter valid topic details.');
                }
                $pdo = db();
                $pdo->beginTransaction();
                db_run(
                    'UPDATE course_topics SET title=?,description=?,position=?,status=?,available_at=? WHERE id=?',
                    [$title, $description ?: null, $position, $status, $available_at, $topic_id]
                );
                audit_log($lecturer_id, 'course_topic_updated', 'Updated topic ' . $topic_id);
                $pdo->commit();
                flash('success', 'Course topic updated.');
            } elseif ($action === 'update_course_content') {
                $offering_id = (int) $post_string('offering_id');
                $content = [
                    'course_overview' => $post_string('course_overview'),
                    'learning_objectives' => $post_string('learning_objectives'),
                    'course_outline' => $post_string('course_outline'),
                ];
                $offering = db_one(
                    'SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',
                    [$offering_id, $lecturer_id]
                );
                if (!$offering || strlen($content['course_overview']) > 10000
                    || strlen($content['learning_objectives']) > 10000
                    || strlen($content['course_outline']) > 10000) {
                    throw new DomainException('Course content must be under 10,000 characters per section.');
                }
                $pdo = db();
                $pdo->beginTransaction();
                db_run(
                    'UPDATE course_offerings
                     SET course_overview=?,learning_objectives=?,course_outline=?
                     WHERE id=?',
                    [
                        $content['course_overview'] ?: null,
                        $content['learning_objectives'] ?: null,
                        $content['course_outline'] ?: null,
                        $offering_id,
                    ]
                );
                audit_log($lecturer_id, 'course_content_updated', 'Updated course content for offering ' . $offering_id);
                $pdo->commit();
                flash('success', 'Course overview and learning content saved.');
            } elseif ($action === 'create_material') {
                $offering_id = (int) $post_string('offering_id');
                $topic_id_text = $post_string('topic_id');
                $topic_id = $topic_id_text === '' ? null : (int) $topic_id_text;
                $title = $post_string('title');
                $description = $post_string('description');
                $category = $post_string('category');
                $resource_type = $post_string('resource_type');
                $resource_url = $post_string('resource_url');
                $status = $post_string('publication_status');
                $available_at = $parse_availability($post_string('available_at'));
                $offering = db_one(
                    'SELECT id FROM course_offerings WHERE id=? AND lecturer_id=?',
                    [$offering_id, $lecturer_id]
                );
                $valid_topic = $topic_id === null || db_one(
                    'SELECT id FROM course_topics WHERE id=? AND offering_id=?',
                    [$topic_id, $offering_id]
                );
                $categories = ['document', 'presentation', 'spreadsheet', 'image', 'audio', 'video', 'other'];
                if (!$offering || !$valid_topic || $title === '' || strlen($title) > 150
                    || strlen($description) > 5000 || !in_array($resource_type, ['file', 'link'], true)
                    || !in_array($status, ['draft', 'published', 'scheduled', 'archived'], true)
                    || ($status === 'scheduled' && $available_at === null)) {
                    throw new DomainException('Enter valid material details and choose one of your assigned courses.');
                }

                $file_path = null;
                $file_type = null;
                $file_size = null;
                if ($resource_type === 'link') {
                    if (!filter_var($resource_url, FILTER_VALIDATE_URL)
                        || !in_array(strtolower((string) parse_url($resource_url, PHP_URL_SCHEME)), ['http', 'https'], true)
                        || strlen($resource_url) > 2048) {
                        throw new DomainException('Enter a valid HTTP or HTTPS learning resource link.');
                    }
                    $category = 'link';
                } else {
                    if (!in_array($category, $categories, true)) {
                        throw new DomainException('Choose a valid material category.');
                    }
                    $file = $_FILES['material_file'] ?? null;
                    if (!is_array($file)) {
                        throw new DomainException('Choose a learning material file.');
                    }
                    $extension = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
                    $file_categories = [
                        'document' => ['pdf', 'doc', 'docx', 'txt', 'zip'],
                        'presentation' => ['ppt', 'pptx'],
                        'spreadsheet' => ['xls', 'xlsx', 'csv'],
                        'image' => ['jpg', 'jpeg', 'png', 'gif'],
                        'audio' => ['mp3', 'wav', 'ogg', 'm4a'],
                        'video' => ['mp4', 'webm', 'mov'],
                    ];
                    if ($category !== 'other' && !in_array($extension, $file_categories[$category] ?? [], true)) {
                        throw new DomainException('Choose the category that matches the selected file type.');
                    }
                    $stored_upload = store_learning_material_upload($file);
                    $file_path = $stored_upload['path'];
                    $file_type = $stored_upload['type'];
                    $file_size = $stored_upload['size'];
                    $resource_url = '';
                }

                $pdo = db();
                $pdo->beginTransaction();
                db_run(
                    'INSERT INTO materials
                     (offering_id,topic_id,title,description,category,resource_url,file_path,file_type,file_size,
                      publication_status,available_at,uploaded_by)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                    [
                        $offering_id, $topic_id, $title, $description ?: null, $category,
                        $resource_url ?: null, $file_path, $file_type, $file_size, $status,
                        $available_at, $lecturer_id,
                    ]
                );
                audit_log($lecturer_id, 'material_uploaded', 'Added learning material ' . $title);
                $pdo->commit();
                $stored_upload = null;
                flash('success', 'Learning material saved.');
            } elseif ($action === 'update_material_status') {
                $material_id = (int) $post_string('material_id');
                $status = $post_string('publication_status');
                $available_at = $parse_availability($post_string('available_at'));
                $material = db_one(
                    'SELECT m.id FROM materials m
                     JOIN course_offerings co ON co.id=m.offering_id
                     WHERE m.id=? AND co.lecturer_id=?',
                    [$material_id, $lecturer_id]
                );
                if (!$material || !in_array($status, ['draft', 'published', 'scheduled', 'archived'], true)
                    || ($status === 'scheduled' && $available_at === null)) {
                    throw new DomainException('Choose a valid publication status and availability time.');
                }
                $pdo = db();
                $pdo->beginTransaction();
                db_run(
                    'UPDATE materials SET publication_status=?,available_at=? WHERE id=?',
                    [$status, $available_at, $material_id]
                );
                audit_log($lecturer_id, 'material_status_changed', 'Changed material ' . $material_id . ' to ' . $status);
                $pdo->commit();
                flash('success', 'Material publication status updated.');
            } elseif ($action === 'replace_material') {
                $material_id = (int) $post_string('material_id');
                $material = db_one(
                    'SELECT m.id,m.file_path,m.file_type,m.file_size,m.current_version,m.resource_url
                     FROM materials m
                     JOIN course_offerings co ON co.id=m.offering_id
                     WHERE m.id=? AND co.lecturer_id=?',
                    [$material_id, $lecturer_id]
                );
                $file = $_FILES['replacement_file'] ?? null;
                if (!$material || !$material['file_path'] || $material['resource_url'] || !is_array($file)) {
                    throw new DomainException('Select a file-based course material and a replacement file.');
                }
                $stored_upload = store_learning_material_upload($file);
                $pdo = db();
                $pdo->beginTransaction();
                $version = (int) $material['current_version'];
                db_run(
                    'INSERT INTO material_versions (material_id,version_number,file_path,file_type,file_size,changed_by)
                     VALUES (?,?,?,?,?,?)',
                    [$material_id, $version, $material['file_path'], $material['file_type'], $material['file_size'], $lecturer_id]
                );
                db_run(
                    'UPDATE materials
                     SET file_path=?,file_type=?,file_size=?,current_version=current_version+1
                     WHERE id=?',
                    [$stored_upload['path'], $stored_upload['type'], $stored_upload['size'], $material_id]
                );
                audit_log($lecturer_id, 'material_replaced', 'Replaced learning material ' . $material_id);
                $pdo->commit();
                $stored_upload = null;
                flash('success', 'Material replaced. The previous file is retained in its version history.');
            } else {
                throw new DomainException('Choose a valid learning material action.');
            }
        } catch (PDOException $error) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (is_array($stored_upload) && !delete_learning_material_upload($stored_upload['path'])) {
                error_log('Unable to remove a learning material upload after its database operation failed.');
            }
            error_log($error->getMessage());
            flash('danger', 'The learning material change could not be saved.');
        } catch (DomainException | RuntimeException $error) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (is_array($stored_upload) && !delete_learning_material_upload($stored_upload['path'])) {
                error_log('Unable to remove a learning material upload after its database operation failed.');
            }
            flash('danger', $error->getMessage());
        } catch (Throwable $error) {
            if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (is_array($stored_upload) && !delete_learning_material_upload($stored_upload['path'])) {
                error_log('Unable to remove a learning material upload after its database operation failed.');
            }
            error_log($error->getMessage());
            flash('danger', 'The learning material change could not be saved.');
        }
    }
    redirect('/lecturer/materials.php');
}

$offerings = db_all(
    'SELECT co.id,c.code,c.name,se.academic_year,se.name AS semester_name,
            co.course_overview,co.learning_objectives,co.course_outline
     FROM course_offerings co
     JOIN courses c ON c.id=co.course_id
     JOIN semesters se ON se.id=co.semester_id
     WHERE co.lecturer_id=?
     ORDER BY se.start_date DESC,c.code',
    [$lecturer_id]
);
$topics = db_all(
    'SELECT t.*,c.code,c.name,co.id AS course_offering_id
     FROM course_topics t
     JOIN course_offerings co ON co.id=t.offering_id
     JOIN courses c ON c.id=co.course_id
     WHERE co.lecturer_id=?
     ORDER BY c.code,t.position,t.id',
    [$lecturer_id]
);
$materials = db_all(
    'SELECT m.*,c.code,c.name,t.title AS topic_title
     FROM materials m
     JOIN course_offerings co ON co.id=m.offering_id
     JOIN courses c ON c.id=co.course_id
     LEFT JOIN course_topics t ON t.id=m.topic_id
     WHERE co.lecturer_id=?
     ORDER BY m.uploaded_at DESC,m.id DESC',
    [$lecturer_id]
);
$versions_by_material = [];
foreach (db_all(
    'SELECT mv.* FROM material_versions mv
     JOIN materials m ON m.id=mv.material_id
     JOIN course_offerings co ON co.id=m.offering_id
     WHERE co.lecturer_id=?
     ORDER BY mv.material_id,mv.version_number DESC',
    [$lecturer_id]
) as $version) {
    $versions_by_material[(int) $version['material_id']][] = $version;
}
$category_labels = [
    'document' => 'Document',
    'presentation' => 'Presentation',
    'spreadsheet' => 'Spreadsheet',
    'image' => 'Image',
    'audio' => 'Audio',
    'video' => 'Video',
    'link' => 'External link',
    'other' => 'Other',
];
$page_title = 'Materials';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?=e($page_title)?></strong></div><div class="user-chip"><div class="initials"><?=e($initials)?></div><strong><?=e($full_name)?></strong></div></header>
<div class="page-content">
<?php if(!empty($_SESSION['flash'])){$flash=$_SESSION['flash'];unset($_SESSION['flash']);?><div class="alert alert-<?=e($flash['type'])?>"><?=e($flash['message'])?></div><?php }?>

<div class="card p-4 mb-4">
<h2 class="h5">Course Topics</h2>
<form method="post" class="row g-3 mb-4"><?=csrf_field()?><input type="hidden" name="action" value="create_topic">
<div class="col-md-4"><label class="form-label" for="topicOffering">Course offering</label><select class="form-select" id="topicOffering" name="offering_id" required><?php foreach($offerings as $row):?><option value="<?=(int)$row['id']?>"><?=e($row['code'].' - '.$row['name'].' · '.$row['academic_year'].' '.$row['semester_name'])?></option><?php endforeach;?></select></div>
<div class="col-md-4"><label class="form-label" for="topicTitle">Topic title</label><input class="form-control" id="topicTitle" name="title" maxlength="150" required></div>
<div class="col-md-2"><label class="form-label" for="topicPosition">Learning order</label><input class="form-control" id="topicPosition" type="number" name="position" min="1" value="1" required></div>
<div class="col-md-2"><label class="form-label" for="topicStatus">Status</label><select class="form-select" id="topicStatus" name="status"><option value="draft">Draft</option><option value="published">Published</option><option value="archived">Archived</option></select></div>
<div class="col-md-8"><label class="form-label" for="topicDescription">Description</label><textarea class="form-control" id="topicDescription" name="description" rows="2" maxlength="5000"></textarea></div>
<div class="col-md-3"><label class="form-label" for="topicAvailableAt">Available from (optional)</label><input class="form-control" id="topicAvailableAt" type="datetime-local" name="available_at"></div>
<div class="col-md-1 d-flex align-items-end"><button class="btn btn-maroon w-100">Add</button></div>
</form>
<?php if(!$topics):?><div class="empty-state">No course topics have been created.</div><?php else:?>
<div class="table-responsive"><table class="table align-middle"><thead><tr><th>Course</th><th>Order</th><th>Topic</th><th>Status</th><th>Manage</th></tr></thead><tbody>
<?php foreach($topics as $topic):?><tr><td><?=e($topic['code'])?></td><td><?= (int)$topic['position']?></td><td><?=e($topic['title'])?></td><td><?=e(ucfirst($topic['status']))?></td><td><details><summary class="text-primary">Edit</summary><form method="post" class="card card-body mt-2 row g-2"><?=csrf_field()?><input type="hidden" name="action" value="update_topic"><input type="hidden" name="topic_id" value="<?=(int)$topic['id']?>">
<div class="col-md-5"><label class="form-label">Title</label><input class="form-control" name="title" maxlength="150" required value="<?=e($topic['title'])?>"></div>
<div class="col-md-2"><label class="form-label">Order</label><input class="form-control" type="number" name="position" min="1" required value="<?=(int)$topic['position']?>"></div>
<div class="col-md-3"><label class="form-label">Status</label><select class="form-select" name="status"><?php foreach(['draft'=>'Draft','published'=>'Published','archived'=>'Archived'] as $value=>$label):?><option value="<?=e($value)?>" <?=$topic['status']===$value?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></div>
<div class="col-md-2"><label class="form-label">Available from</label><input class="form-control" type="datetime-local" name="available_at" value="<?=e($topic['available_at']?date('Y-m-d\TH:i',strtotime($topic['available_at'])):'')?>"></div>
<div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description" rows="2" maxlength="5000"><?=e($topic['description']??'')?></textarea></div>
<div class="col-12"><button class="btn btn-sm btn-maroon">Save topic</button></div></form></details></td></tr><?php endforeach;?>
</tbody></table></div><?php endif;?>
</div>

<div class="card p-4 mb-4">
<h2 class="h5">Course Overview and Outline</h2>
<?php if(!$offerings):?><div class="empty-state">No assigned course offerings are available.</div><?php else:?>
<?php foreach($offerings as $row):?><details class="border-bottom py-2"><summary><?=e($row['code'].' - '.$row['name'].' · '.$row['academic_year'].' '.$row['semester_name'])?></summary><form method="post" class="row g-3 mt-2"><?=csrf_field()?><input type="hidden" name="action" value="update_course_content"><input type="hidden" name="offering_id" value="<?=(int)$row['id']?>">
<div class="col-12"><label class="form-label">Course overview / description</label><textarea class="form-control" name="course_overview" rows="3" maxlength="10000"><?=e($row['course_overview']??'')?></textarea></div>
<div class="col-md-6"><label class="form-label">Learning objectives</label><textarea class="form-control" name="learning_objectives" rows="4" maxlength="10000"><?=e($row['learning_objectives']??'')?></textarea></div>
<div class="col-md-6"><label class="form-label">Course outline</label><textarea class="form-control" name="course_outline" rows="4" maxlength="10000"><?=e($row['course_outline']??'')?></textarea></div>
<div class="col-12"><button class="btn btn-sm btn-maroon">Save course content</button></div></form></details><?php endforeach;?>
<?php endif;?>
</div>

<div class="card p-4 mb-4">
<h2 class="h5">Add Learning Material</h2>
<p class="form-text">New files and links start as drafts. Publish or schedule them when they are ready for students.</p>
<form method="post" enctype="multipart/form-data" class="row g-3" id="materialForm"><?=csrf_field()?><input type="hidden" name="action" value="create_material">
<div class="col-md-4"><label class="form-label" for="materialOffering">Course offering</label><select class="form-select" id="materialOffering" name="offering_id" required><?php foreach($offerings as $row):?><option value="<?=(int)$row['id']?>"><?=e($row['code'].' - '.$row['name'].' · '.$row['academic_year'].' '.$row['semester_name'])?></option><?php endforeach;?></select></div>
<div class="col-md-4"><label class="form-label" for="materialTopic">Topic (optional)</label><select class="form-select" id="materialTopic" name="topic_id"><option value="">Course-wide resource</option><?php foreach($topics as $topic):?><option value="<?=(int)$topic['id']?>" data-offering="<?=(int)$topic['course_offering_id']?>"><?=e($topic['code'].' · '.$topic['position'].'. '.$topic['title'])?></option><?php endforeach;?></select></div>
<div class="col-md-4"><label class="form-label" for="materialTitle">Title</label><input class="form-control" id="materialTitle" name="title" maxlength="150" required></div>
<div class="col-md-4"><label class="form-label" for="materialCategory">Category</label><select class="form-select" id="materialCategory" name="category"><option value="document">Document</option><option value="presentation">Presentation</option><option value="spreadsheet">Spreadsheet</option><option value="image">Image</option><option value="audio">Audio</option><option value="video">Video</option><option value="other">Other</option></select></div>
<div class="col-md-4"><label class="form-label" for="resourceType">Resource type</label><select class="form-select" id="resourceType" name="resource_type"><option value="file">File upload</option><option value="link">External link</option></select></div>
<div class="col-md-4"><label class="form-label" for="materialStatus">Publication status</label><select class="form-select" id="materialStatus" name="publication_status"><option value="draft">Draft</option><option value="published">Published</option><option value="scheduled">Scheduled</option><option value="archived">Archived</option></select></div>
<div class="col-md-6" id="materialFileField"><label class="form-label" for="materialFile">File (up to 20 MB)</label><input class="form-control" id="materialFile" type="file" name="material_file" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.jpg,.jpeg,.png,.gif,.mp3,.wav,.ogg,.m4a,.mp4,.webm,.mov,.txt,.csv,.zip"></div>
<div class="col-md-6" id="materialLinkField" hidden><label class="form-label" for="resourceUrl">External learning link</label><input class="form-control" id="resourceUrl" type="url" name="resource_url" maxlength="2048" placeholder="https://"></div>
<div class="col-md-6"><label class="form-label" for="materialDescription">Description</label><textarea class="form-control" id="materialDescription" name="description" rows="2" maxlength="5000"></textarea></div>
<div class="col-md-4"><label class="form-label" for="materialAvailableAt">Available from</label><input class="form-control" id="materialAvailableAt" type="datetime-local" name="available_at"></div>
<div class="col-12"><button class="btn btn-maroon">Save Material</button></div>
</form>
</div>

<div class="card p-4">
<h2 class="h5">Course Materials</h2>
<?php if(!$materials):?><div class="empty-state">No learning materials have been added.</div><?php else:?>
<div class="table-responsive"><table class="table align-middle"><thead><tr><th>Course / Topic</th><th>Material</th><th>Type</th><th>Status</th><th>Updated</th><th>Manage</th></tr></thead><tbody>
<?php foreach($materials as $row):$material_id=(int)$row['id'];?><tr>
<td><?=e($row['code'])?><div class="small text-muted"><?=e($row['topic_title']?:'Course-wide')?></div></td>
<td><strong><?=e($row['title'])?></strong><?php if($row['description']):?><div class="small text-muted"><?=e($row['description'])?></div><?php endif;?></td>
<td><?=e($category_labels[$row['category']]??'Other')?><?php if($row['file_size']):?><div class="small text-muted"><?=e(number_format((int)$row['file_size']/1024,1))?> KB</div><?php endif;?></td>
<td><?=e(ucfirst($row['publication_status']))?><?php if($row['is_restricted']):?><span class="badge bg-danger ms-1">Restricted</span><?php endif;?></td>
<td><?=e(date('d M Y, H:i',strtotime($row['updated_at']?:$row['uploaded_at'])))?></td>
<td><details><summary class="text-primary">Manage</summary><div class="card card-body mt-2">
<?php if($row['resource_url']):?><a href="<?=e($row['resource_url'])?>" target="_blank" rel="noopener noreferrer">Open external resource</a><?php elseif($row['file_path']):?><a href="<?=e(BASE_URL.'/material_download.php?id='.$material_id)?>">Download current file</a><?php endif;?>
<form method="post" class="row g-2 mt-2"><?=csrf_field()?><input type="hidden" name="action" value="update_material_status"><input type="hidden" name="material_id" value="<?=$material_id?>">
<div class="col-md-5"><label class="form-label">Publication status</label><select class="form-select" name="publication_status"><?php foreach(['draft'=>'Draft','published'=>'Published','scheduled'=>'Scheduled','archived'=>'Archived'] as $value=>$label):?><option value="<?=e($value)?>" <?=$row['publication_status']===$value?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></div>
<div class="col-md-5"><label class="form-label">Available from</label><input class="form-control" type="datetime-local" name="available_at" value="<?=e($row['available_at']?date('Y-m-d\TH:i',strtotime($row['available_at'])):'')?>"></div>
<div class="col-md-2 d-flex align-items-end"><button class="btn btn-sm btn-outline-primary">Save</button></div>
</form>
<?php if($row['file_path']&&!$row['resource_url']):?><form method="post" enctype="multipart/form-data" class="mt-3"><?=csrf_field()?><input type="hidden" name="action" value="replace_material"><input type="hidden" name="material_id" value="<?=$material_id?>"><label class="form-label">Replace file (version <?=((int)$row['current_version']+1)?>)</label><div class="d-flex gap-2"><input class="form-control form-control-sm" type="file" name="replacement_file" required><button class="btn btn-sm btn-outline-secondary">Replace</button></div></form><?php endif;?>
<?php if(!empty($versions_by_material[$material_id])):?><details class="mt-3"><summary>Previous versions</summary><?php foreach($versions_by_material[$material_id] as $version):?><div class="small mt-2">Version <?= (int)$version['version_number']?> · <?=e(date('d M Y, H:i',strtotime($version['created_at'])))?> · <a href="<?=e(BASE_URL.'/material_download.php?id='.$material_id.'&version_id='.(int)$version['id'])?>">Download</a></div><?php endforeach;?></details><?php endif;?>
</div></details></td>
</tr><?php endforeach;?>
</tbody></table></div><?php endif;?>
</div>
</div>
<script>
const resourceType = document.getElementById('resourceType');
const materialFileField = document.getElementById('materialFileField');
const materialFile = document.getElementById('materialFile');
const materialLinkField = document.getElementById('materialLinkField');
const resourceUrl = document.getElementById('resourceUrl');
const categorySelect = document.getElementById('materialCategory');
const offeringSelect = document.getElementById('materialOffering');
const topicSelect = document.getElementById('materialTopic');

function updateResourceFields() {
    const isLink = resourceType.value === 'link';
    materialFileField.hidden = isLink;
    materialLinkField.hidden = !isLink;
    materialFile.disabled = isLink;
    materialFile.required = !isLink;
    resourceUrl.disabled = !isLink;
    resourceUrl.required = isLink;
    categorySelect.disabled = isLink;
}

function updateTopicOptions() {
    const offeringId = offeringSelect.value;
    Array.from(topicSelect.options).forEach((option) => {
        if (!option.value) return;
        const matches = option.dataset.offering === offeringId;
        option.hidden = !matches;
        option.disabled = !matches;
        if (!matches && option.selected) topicSelect.value = '';
    });
}

resourceType.addEventListener('change', updateResourceFields);
offeringSelect.addEventListener('change', updateTopicOptions);
updateResourceFields();
updateTopicOptions();
</script>
<?php include __DIR__ . '/../includes/footer.php'; ?>
