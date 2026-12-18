<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_check()) {
        flash('danger', 'Invalid CSRF token.');
    } else {
        $action = $_POST['action'] ?? '';
        if ($action === 'activate') {
            db()->prepare('UPDATE grading_scales SET is_active=0')->execute();
            db_run('UPDATE grading_scales SET is_active=1 WHERE id=?', [(int) $_POST['scale_id']]);
            audit_log(current_user()['id'], 'grading_settings_changed', 'Activated grading scale');
        } elseif ($action === 'save_bands') {
            $scale_id = (int) $_POST['scale_id'];
            $bands = [];
            foreach (($_POST['bands'] ?? []) as $band) {
                $bands[] = [
                    'id' => (int) ($band['id'] ?? 0),
                    'min' => (float) $band['min_mark'],
                    'max' => (float) $band['max_mark'],
                    'letter' => trim($band['grade_letter']),
                    'point' => (float) $band['grade_point'],
                ];
            }
            usort($bands, fn($a,$b) => $a['min'] <=> $b['min']);
            $valid = count($bands) > 0 && abs($bands[0]['min'] - 0) < 0.001;
            $cursor = 0.0;
            foreach ($bands as $band) {
                if ($band['letter'] === '' || abs($band['min'] - $cursor) > 0.001 || $band['max'] < $band['min'] || $band['min'] < 0 || $band['max'] > 100) {
                    $valid = false;
                }
                $cursor = $band['max'] + 0.01;
            }
            if (!$valid || abs(end($bands)['max'] - 100) > 0.001) {
                flash('danger', 'Bands must cover 0 to 100 with no gaps or overlaps.');
            } else {
                db_run('DELETE FROM grade_bands WHERE scale_id=?', [$scale_id]);
                foreach ($bands as $band) {
                    db_run('INSERT INTO grade_bands (scale_id,min_mark,max_mark,grade_letter,grade_point) VALUES (?,?,?,?,?)',
                        [$scale_id,$band['min'],$band['max'],$band['letter'],$band['point']]);
                }
                audit_log(current_user()['id'], 'grading_settings_changed', 'Updated grading bands');
                flash('success', 'Grading bands saved.');
            }
        }
        redirect('/admin/grading.php');
    }
}

$scales = db_all('SELECT * FROM grading_scales ORDER BY name');
$active = db_one('SELECT * FROM grading_scales WHERE is_active=1 LIMIT 1');
$bands = $active ? db_all('SELECT * FROM grade_bands WHERE scale_id=? ORDER BY min_mark', [$active['id']]) : [];
$page_title = 'Grading Scales';
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<main class="main-shell">
<header class="topbar"><div class="d-flex align-items-center gap-2"><button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button><strong><?= e($page_title) ?></strong></div><div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div></header>
<div class="page-content">
<?php if (!empty($_SESSION['flash'])): $flash=$_SESSION['flash']; unset($_SESSION['flash']); ?><div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?>
<div class="card p-4 mb-4"><h2 class="h5">Grading Scales</h2><div class="table-responsive"><table class="table"><thead><tr><th>Name</th><th>Maximum Points</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach($scales as $scale): ?><tr><td><?= e($scale['name']) ?></td><td><?= e($scale['max_points']) ?></td><td><?= $scale['is_active']?'Active':'Inactive' ?></td><td><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="activate"><input type="hidden" name="scale_id" value="<?= (int)$scale['id'] ?>"><button class="btn btn-sm btn-outline-primary">Set Active</button></form></td></tr><?php endforeach; ?>
</tbody></table></div></div>
<?php if ($active): ?>
<div class="card p-4"><h2 class="h5">Active Scale: <?= e($active['name']) ?></h2><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="save_bands"><input type="hidden" name="scale_id" value="<?= (int)$active['id'] ?>">
<div class="table-responsive"><table class="table"><thead><tr><th>Minimum</th><th>Maximum</th><th>Letter</th><th>Grade Point</th></tr></thead><tbody>
<?php foreach($bands as $index=>$band): ?><tr><td><input class="form-control" type="number" step="0.01" name="bands[<?= $index ?>][min_mark]" value="<?= e($band['min_mark']) ?>"></td><td><input class="form-control" type="number" step="0.01" name="bands[<?= $index ?>][max_mark]" value="<?= e($band['max_mark']) ?>"></td><td><input class="form-control" name="bands[<?= $index ?>][grade_letter]" value="<?= e($band['grade_letter']) ?>"></td><td><input class="form-control" type="number" step="0.01" name="bands[<?= $index ?>][grade_point]" value="<?= e($band['grade_point']) ?>"></td></tr><?php endforeach; ?>
</tbody></table></div><button class="btn btn-maroon">Save Bands</button></form></div>
<?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
