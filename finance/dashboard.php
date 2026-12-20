<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/finance.php';
require_role('finance');
require_finance_permission('view_financial_dashboard');

if (isset($_POST['semester_id']) && ctype_digit((string) $_POST['semester_id'])) {
    if (!csrf_check()) {
        flash('danger', 'Invalid CSRF token.');
    } else {
        $_SESSION['finance_semester_id'] = (int) $_POST['semester_id'];
        redirect('/finance/dashboard.php');
    }
}

$semesters = db_all('SELECT id,academic_year,name,is_current FROM semesters ORDER BY start_date DESC,id DESC');
$semester_id = (int) ($_SESSION['finance_semester_id'] ?? 0);
if (!$semester_id) {
    $current = db_one('SELECT id FROM semesters WHERE is_current=1 LIMIT 1');
    $semester_id = (int) ($current['id'] ?? ($semesters[0]['id'] ?? 0));
    $_SESSION['finance_semester_id'] = $semester_id;
}

$invoice_total = db_one(
    'SELECT COALESCE(SUM(ii.amount),0) amount
     FROM invoices i JOIN invoice_items ii ON ii.invoice_id=i.id
     WHERE i.semester_id=? AND i.status="issued"',
    [$semester_id]
)['amount'];
$payment_total = db_one(
    'SELECT COALESCE(SUM(p.amount),0) amount FROM payments p
     WHERE p.status="verified" AND p.payment_date>=COALESCE((SELECT start_date FROM semesters WHERE id=?), "1900-01-01")
       AND p.payment_date<=COALESCE((SELECT end_date FROM semesters WHERE id=?), "9999-12-31")',
    [$semester_id, $semester_id]
)['amount'];
$student_count = (int) db_one(
    'SELECT COUNT(DISTINCT student_id) count FROM invoices WHERE semester_id=?',
    [$semester_id]
)['count'];
$recent = db_all(
    'SELECT p.*,u.first_name,u.last_name,s.registration_number,m.name method_name
     FROM payments p
     JOIN users u ON u.id=(SELECT user_id FROM students st WHERE st.id=p.student_id)
     JOIN students s ON s.id=p.student_id
     JOIN payment_methods m ON m.id=p.method_id
     ORDER BY p.created_at DESC LIMIT 10'
);
$page_title = 'Finance Dashboard';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
?>
<?php include __DIR__ . '/../includes/header.php'; ?>
<?php include __DIR__ . '/../includes/sidebar.php'; ?>
<main class="main-shell">
    <header class="topbar">
        <div class="d-flex align-items-center gap-2">
            <button class="btn d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button>
            <strong><?= e($page_title) ?></strong>
        </div>
        <div class="d-flex align-items-center gap-2">
            <form method="post" class="d-flex align-items-center">
                <?= csrf_field() ?>
                <label class="visually-hidden" for="financeSemester">Academic period</label>
                <select class="form-select form-select-sm" id="financeSemester" name="semester_id" onchange="this.form.submit()">
                    <?php foreach ($semesters as $semester): ?>
                        <option value="<?= (int) $semester['id'] ?>" <?= $semester_id === (int) $semester['id'] ? 'selected' : '' ?>>
                            <?= e($semester['academic_year'].' · '.$semester['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
            <button class="btn position-relative" type="button"><i class="bi bi-bell"></i></button>
            <div class="user-chip"><div class="initials"><?= e($initials) ?></div><strong><?= e($full_name) ?></strong></div>
        </div>
    </header>
    <div class="page-content">
        <?php if ($flash): ?><div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div><?php endif; ?>
        <div class="row g-3 mb-4">
            <div class="col-md-4"><div class="card stat-card"><div class="stat-icon purple"><i class="bi bi-cash-stack"></i></div><div><div class="h4 mb-0"><?= e(ugx((string) $invoice_total)) ?></div><small class="text-muted">Total Billed</small></div></div></div>
            <div class="col-md-4"><div class="card stat-card"><div class="stat-icon green"><i class="bi bi-wallet2"></i></div><div><div class="h4 mb-0"><?= e(ugx((string) $payment_total)) ?></div><small class="text-muted">Verified Collections</small></div></div></div>
            <div class="col-md-4"><div class="card stat-card"><div class="stat-icon yellow"><i class="bi bi-people"></i></div><div><div class="h4 mb-0"><?= $student_count ?></div><small class="text-muted">Student Accounts</small></div></div></div>
        </div>
        <div class="card p-4">
            <h2 class="h5 mb-3">Recent Transactions</h2>
            <?php if (!$recent): ?>
                <div class="empty-state"><i class="bi bi-receipt"></i><p>No transactions in the finance ledger.</p></div>
            <?php else: ?>
                <div class="table-responsive"><table class="table align-middle">
                    <thead><tr><th>Reference</th><th>Student</th><th>Method</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($recent as $row): ?>
                        <tr>
                            <td><?= e($row['payment_no']) ?></td>
                            <td><?= e($row['registration_number'].' · '.$row['first_name'].' '.$row['last_name']) ?></td>
                            <td><?= e($row['method_name']) ?></td>
                            <td class="text-end"><?= e(ugx((string) $row['amount'])) ?></td>
                            <td><?= e(ucfirst($row['status'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </div>
</main>
<?php include __DIR__ . '/../includes/footer.php'; ?>
