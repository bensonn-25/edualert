<?php

/** Convert a decimal amount to minor units. */
function money_minor_units(string|float $amount): int
{
    $value = trim((string) $amount);
    if (!preg_match('/^-?\d+(?:\.\d{1,2})?$/', $value)) {
        throw new InvalidArgumentException('Invalid money amount.');
    }
    $negative = str_starts_with($value, '-');
    $value = ltrim($value, '-');
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    $cents = ((int) $whole * 100) + ((int) str_pad($fraction, 2, '0'));
    return $negative ? -$cents : $cents;
}

/** Insert one immutable ledger entry. */
function post_entry(array $entry): int
{
    if (empty($entry['student_id']) || empty($entry['entry_type']) || empty($entry['ref_type']) || empty($entry['ref_id'])) {
        throw new InvalidArgumentException('Incomplete ledger entry.');
    }
    $debit = money_minor_units((string) ($entry['debit'] ?? '0'));
    $credit = money_minor_units((string) ($entry['credit'] ?? '0'));
    if (($debit > 0 && $credit > 0) || ($debit === 0 && $credit === 0)) {
        throw new InvalidArgumentException('A ledger entry needs either a debit or credit.');
    }

    db_run(
        'INSERT INTO ledger_entries
         (student_id,entry_date,entry_type,debit,credit,ref_type,ref_id,description,reverses_entry_id,created_by)
         VALUES (?,?,?,?,?,?,?,?,?,?)',
        [
            (int) $entry['student_id'],
            $entry['entry_date'] ?? date('Y-m-d'),
            $entry['entry_type'],
            $debit > 0 ? number_format($debit / 100, 2, '.', '') : '0.00',
            $credit > 0 ? number_format($credit / 100, 2, '.', '') : '0.00',
            $entry['ref_type'],
            (int) $entry['ref_id'],
            substr((string) ($entry['description'] ?? ''), 0, 200),
            isset($entry['reverses_entry_id']) ? (int) $entry['reverses_entry_id'] : null,
            isset($entry['created_by']) ? (int) $entry['created_by'] : null,
        ]
    );
    return (int) db()->lastInsertId();
}

/** Return the student ledger balance as a decimal string. */
function balance(int $student_id): string
{
    $row = db_one(
        'SELECT COALESCE(SUM(debit-credit),0) AS balance FROM ledger_entries WHERE student_id=?',
        [$student_id]
    );
    $minor = (int) round((float) ($row['balance'] ?? '0') * 100);
    return number_format($minor / 100, 2, '.', '');
}

/** Return account totals derived from the ledger. */
function account_totals(int $student_id, ?int $semester_id = null): array
{
    $where = 'student_id=?';
    $params = [$student_id];
    $row = db_one(
        'SELECT
            COALESCE(SUM(CASE WHEN entry_type=? THEN debit ELSE 0 END),0) AS charges,
            COALESCE(SUM(CASE WHEN entry_type=? THEN credit ELSE 0 END),0) AS payments,
            COALESCE(SUM(CASE WHEN entry_type=? AND credit>0 THEN credit ELSE 0 END),0) AS adjustments,
            COALESCE(SUM(CASE WHEN entry_type=? AND debit>0 THEN debit ELSE 0 END),0) AS refunds
         FROM ledger_entries WHERE '.$where,
        array_merge(['invoice','payment','adjustment','refund'],$params)
    );
    $charges = money_minor_units((string) $row['charges']);
    $payments = money_minor_units((string) $row['payments']);
    $adjustments = money_minor_units((string) $row['adjustments']);
    $refunds = money_minor_units((string) $row['refunds']);
    return [
        'charges' => number_format($charges / 100, 2, '.', ''),
        'payments' => number_format($payments / 100, 2, '.', ''),
        'adjustments' => number_format($adjustments / 100, 2, '.', ''),
        'refunds' => number_format($refunds / 100, 2, '.', ''),
        'balance' => balance($student_id),
    ];
}

/** Return the ledger statement with a running balance. */
function statement(int $student_id, ?string $from = null, ?string $to = null): array
{
    $where = 'student_id=?';
    $params = [$student_id];
    if ($from) {
        $where .= ' AND entry_date>=?';
        $params[] = $from;
    }
    if ($to) {
        $where .= ' AND entry_date<=?';
        $params[] = $to;
    }
    $rows = db_all(
        'SELECT * FROM ledger_entries WHERE '.$where.' ORDER BY entry_date,id',
        $params
    );
    $running = 0;
    foreach ($rows as &$row) {
        $running += money_minor_units((string) $row['debit']) - money_minor_units((string) $row['credit']);
        $row['running_balance'] = number_format($running / 100, 2, '.', '');
    }
    return $rows;
}

/** Create the opposite ledger entry for an existing row. */
function reverse_entry(int $entry_id, string $reason, int $user_id): int
{
    $entry = db_one('SELECT * FROM ledger_entries WHERE id=?', [$entry_id]);
    if (!$entry) {
        throw new RuntimeException('Ledger entry not found.');
    }
    return post_entry([
        'student_id' => (int) $entry['student_id'],
        'entry_date' => date('Y-m-d'),
        'entry_type' => 'reversal',
        'debit' => (string) $entry['credit'],
        'credit' => (string) $entry['debit'],
        'ref_type' => $entry['ref_type'],
        'ref_id' => (int) $entry['ref_id'],
        'description' => $reason,
        'reverses_entry_id' => $entry_id,
        'created_by' => $user_id,
    ]);
}
