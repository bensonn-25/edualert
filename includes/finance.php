<?php
require_once __DIR__ . '/ledger.php';

/** Return the finance permission catalog. */
function finance_permission_catalog(): array
{
    return [
        'view_financial_dashboard' => 'View financial dashboard',
        'manage_fee_structures' => 'Manage fee structures',
        'approve_fee_structures' => 'Approve fee structures',
        'generate_invoices' => 'Generate invoices',
        'record_payments' => 'Record payments',
        'verify_payments' => 'Verify payments',
        'issue_receipts' => 'Issue receipts',
        'manage_student_accounts' => 'Manage student accounts',
        'manage_financial_adjustments' => 'Manage financial adjustments',
        'approve_adjustments' => 'Approve adjustments',
        'manage_other_charges' => 'Manage other charges',
        'approve_refunds' => 'Approve refunds',
        'process_refunds' => 'Process refunds',
        'manage_reconciliation' => 'Manage reconciliation',
        'generate_financial_reports' => 'Generate financial reports',
        'view_financial_audit_logs' => 'View finance audit logs',
    ];
}

/** Check whether the current finance user has a permission. */
function finance_has_permission(string $permission): bool
{
    $user = current_user();
    if (!$user || $user['role'] !== 'finance') {
        return false;
    }
    return db_one(
        'SELECT user_id FROM user_permissions WHERE user_id=? AND permission=?',
        [(int) $user['id'], $permission]
    ) !== null;
}

/** Require one finance permission. */
function require_finance_permission(string $permission): void
{
    require_role('finance');
    if (!finance_has_permission($permission)) {
        http_response_code(403);
        exit('You are not authorized to access this finance feature.');
    }
}

/** Format an UGX amount. */
function ugx(string|float $amount): string
{
    $minor = money_minor_units((string) $amount);
    $formatted = number_format(abs($minor) / 100, 2, '.', ',');
    return ($minor < 0 ? '-' : '') . 'UGX ' . $formatted;
}

/** Format a compact UGX amount. */
function ugx_short(string|float $amount): string
{
    $minor = money_minor_units((string) $amount);
    $whole = abs($minor) / 100;
    if ($whole >= 1000000000) {
        $label = number_format($whole / 1000000000, 1, '.', '') . 'B';
    } elseif ($whole >= 1000000) {
        $label = number_format($whole / 1000000, 1, '.', '') . 'M';
    } else {
        $label = number_format($absolute / 100, 0, '.', ',');
    }
    return ($minor < 0 ? '-' : '') . 'UGX ' . $label;
}

/** Notify a user of a finance event. */
function finance_notify(int $user_id, string $message, string $link): void
{
    db_run(
        'INSERT INTO notifications (user_id,message,link) VALUES (?,?,?)',
        [$user_id, substr($message, 0, 255), substr($link, 0, 255)]
    );
}
