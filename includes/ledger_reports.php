<?php
/**
 * includes/ledger_reports.php — Phase 5 RPT-02 / RPT-03 shared GL-driven reporting.
 *
 * Every figure comes from journal_entry_lines on the control account
 * (1200 AR for customers, 2000 AP for suppliers) — the single source of truth —
 * so statements, aging and the GL control balance always agree.
 */
declare(strict_types=1);

/** Control account and natural sign per party type. */
function party_control(string $party): array
{
    return $party === 'supplier'
        ? ['code' => '2000', 'sign' => -1, 'table' => 'suppliers']   // AP: credit-normal
        : ['code' => '1200', 'sign' => 1,  'table' => 'customers'];  // AR: debit-normal
}

/** Validate a Y-m-d date, falling back to $default. */
function report_date(?string $v, string $default): string
{
    $v = (string)$v;
    return (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? $v : $default;
}

/**
 * GL lines on the party's control account up to $to (inclusive).
 * 'amount' is signed in the party's natural direction (+ increases what is owed).
 */
function party_gl_lines(PDO $pdo, int $cid, string $party, ?int $party_id, string $to): array
{
    $ctl = party_control($party);
    $sql = "SELECT h.id AS je_id, h.entry_date, h.reference_type, h.reference_id,
                   COALESCE(NULLIF(l.memo, ''), h.memo) AS memo, l.entity_id, l.debit, l.credit
              FROM journal_entry_lines l
              JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id
              JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id AND a.account_code = ?
             WHERE l.company_id = ? AND l.entity_type = ? AND h.entry_date <= ?";
    $args = [$ctl['code'], $cid, $party, $to];
    if ($party_id !== null) {
        $sql .= ' AND l.entity_id = ?';
        $args[] = $party_id;
    }
    $sql .= ' ORDER BY l.entity_id, h.entry_date, h.id, l.id';
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['amount'] = round($ctl['sign'] * ((float)$r['debit'] - (float)$r['credit']), 2);
    }
    unset($r);
    return $rows;
}

/**
 * FIFO open-document matching: increases are open documents, decreases settle the
 * oldest first. Returns open items (date, ref, open amount) plus any unapplied credit.
 */
function fifo_open_items(array $lines): array
{
    $open = [];
    $unapplied = 0.0;
    foreach ($lines as $l) {
        $amt = (float)$l['amount'];
        if ($amt > 0) {
            // A new charge first absorbs any credit already on account
            $use = min($amt, $unapplied);
            $unapplied -= $use;
            $amt -= $use;
            if ($amt > 0.004) {
                $open[] = ['date' => $l['entry_date'], 'reference_type' => $l['reference_type'],
                           'reference_id' => $l['reference_id'], 'open' => $amt];
            }
        } elseif ($amt < 0) {
            $pay = -$amt;
            foreach ($open as $i => &$o) {
                if ($pay <= 0) break;
                $use = min($pay, $o['open']);
                $o['open'] -= $use;
                $pay -= $use;
            }
            unset($o);
            $open = array_values(array_filter($open, fn($o) => $o['open'] > 0.004));
            $unapplied += $pay;
        }
    }
    return ['open' => $open, 'unapplied' => round($unapplied, 2)];
}

/** Bucket open items by age (days from document date to $as_of). */
function aging_buckets(array $fifo, string $as_of): array
{
    $b = ['current' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'd90p' => 0.0];
    $asTs = strtotime($as_of);
    foreach ($fifo['open'] as $o) {
        $days = (int)floor(($asTs - strtotime($o['date'])) / 86400);
        $k = $days <= 30 ? 'current' : ($days <= 60 ? 'd31_60' : ($days <= 90 ? 'd61_90' : 'd90p'));
        $b[$k] += $o['open'];
    }
    // Unapplied credit (advance / overpayment) reduces the current bucket so totals tie to the GL
    $b['current'] -= $fifo['unapplied'];
    $b = array_map(fn($v) => round($v, 2), $b);
    $b['total'] = round(array_sum($b), 2);
    return $b;
}

/** Aging for every party with a non-zero balance (RPT-02). */
function party_aging(PDO $pdo, int $cid, string $party, string $as_of): array
{
    $ctl   = party_control($party);
    $lines = party_gl_lines($pdo, $cid, $party, null, $as_of);
    $by = [];
    foreach ($lines as $l) {
        $by[(int)$l['entity_id']][] = $l;
    }
    $names = [];
    if ($by) {
        $ph = implode(',', array_fill(0, count($by), '?'));
        $st = $pdo->prepare("SELECT id, name FROM {$ctl['table']} WHERE company_id = ? AND id IN ($ph)");
        $st->execute(array_merge([$cid], array_keys($by)));
        $names = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $out = [];
    foreach ($by as $id => $ls) {
        $b = aging_buckets(fifo_open_items($ls), $as_of);
        if (abs($b['total']) < 0.005) continue;
        $out[] = ['id' => $id, 'name' => $names[$id] ?? ('Removed #' . $id)] + $b;
    }
    usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $out;
}

/** Control-account GL balance in the party's natural sign (tie-out figure). */
function control_gl_balance(PDO $pdo, int $cid, string $party, string $as_of): float
{
    $ctl = party_control($party);
    $st = $pdo->prepare(
        "SELECT COALESCE(SUM(l.debit - l.credit), 0)
           FROM journal_entry_lines l
           JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id
           JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id AND a.account_code = ?
          WHERE l.company_id = ? AND h.entry_date <= ?"
    );
    $st->execute([$ctl['code'], $cid, $as_of]);
    return round($ctl['sign'] * (float)$st->fetchColumn(), 2);
}

/** Link to the source document behind a GL entry (null when there is no page). */
function source_document_link(string $ref_type, $ref_id): ?string
{
    $id = (int)$ref_id;
    if ($id <= 0) return null;
    $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
    $can  = static fn(string $rule): bool => !function_exists('can_access') || can_access($rule);

    return match ($ref_type) {
        'invoice', 'invoice_void', 'customer_receipt' => $base . '/modules/sales/invoice_view.php?id=' . $id,
        'sales_return', 'sales_return_reversal' => $can('sales.returns') ? ($base . '/modules/sales/return_view.php?id=' . $id) : null,
        'purchase_order'  => $can('purchases.po') ? ($base . '/modules/purchases/po_view.php?id=' . $id) : null,
        'sales_order'     => $can('sales.sales_orders') ? ($base . '/modules/sales/sales_order_view.php?id=' . $id) : null,
        'quotation'       => $can('sales.quotations') ? ($base . '/modules/sales/quotation_view.php?id=' . $id) : null,
        'purchase', 'purchase_settlement', 'quick_purchase_void' => $base . '/modules/purchases/purchase_view.php?id=' . $id,
        'purchase_return', 'purchase_return_refund' => $can('purchases.returns') ? ($base . '/modules/purchases/return_view.php?id=' . $id) : null,
        'manual_journal'  => ($can('accounting.expenses') || $can('accounting.vouchers_full')) ? ($base . '/modules/accounting/vouchers.php?je=' . $id) : null,
        'cash_over_short' => ($can('accounting.expenses') || $can('accounting.vouchers_full')) ? ($base . '/modules/accounting/vouchers.php?id=' . $id) : null,
        'voucher'         => ($can('accounting.expenses') || $can('accounting.vouchers_full'))
            ? ($base . '/modules/accounting/vouchers.php?id=' . $id)
            : ($can('sales.customer_payment') ? ($base . '/modules/sales/standalone_payment.php?voucher_id=' . $id) : null),
        'supplier_payment' => $can('suppliers.payment') ? ($base . '/modules/purchases/supplier_payment.php?payment_id=' . $id) : null,
        'credit_debit_note', 'credit_note', 'debit_note' => $can('accounting.notes') ? ($base . '/modules/accounting/credit_debit_notes.php?id=' . $id) : null,
        'bank_opening_balance' => $can('accounting.banks') ? ($base . '/modules/accounting/bank_ledger.php?bank_id=' . $id) : null,
        'manifest_reconciliation' => $can('fleet.menu') ? ($base . '/modules/fleet/manifest_view.php?id=' . $id) : null,
        default           => null,
    };
}

function reference_label(string $ref_type, $ref_id): string
{
    $labels = ['invoice' => 'Invoice', 'invoice_void' => 'Invoice void', 'customer_receipt' => 'Receipt',
               'sales_return' => 'Sales return', 'purchase_order' => 'PO receipt', 'purchase' => 'Quick purchase',
               'purchase_settlement' => 'Quick purchase payment', 'quick_purchase_void' => 'Quick purchase void',
               'purchase_return' => 'Purchase return', 'purchase_return_refund' => 'Purchase return refund', 'voucher' => 'Voucher', 'supplier_payment' => 'Payment',
               'credit_debit_note' => 'Credit/Debit note', 'credit_note' => 'Credit note', 'debit_note' => 'Debit note',
               'vehicle_expense' => 'Vehicle expense', 'opening_balance' => 'Opening balance', 'jv' => 'Journal',
               'manifest_reconciliation' => 'Manifest', 'manual_journal' => 'Manual journal',
               'cash_over_short' => 'Cash over/short', 'stock_revaluation' => 'Stock revaluation'];
    return ($labels[$ref_type] ?? ucwords(str_replace('_', ' ', $ref_type))) . ((int)$ref_id > 0 ? ' #' . (int)$ref_id : '');
}

/**
 * v11 INV-05: GL net profit for a date range — same account set and sign convention as the
 * Profit & Loss report (4xxx/5xxx/6xxx or Revenue/Expense types), so the dashboard ties to the paisa.
 * @return array{revenue:float,cogs:float,opex:float,net:float}
 */
function gl_profit(PDO $pdo, int $cid, string $from, string $to): array
{
    $st = $pdo->prepare("
        SELECT
          -- classification mirrors profit_and_loss.php exactly (6100 first, then 4xxx/Revenue, 5xxx/COGS, rest)
          COALESCE(SUM(CASE WHEN a.account_code <> '6100' AND (a.account_code LIKE '4%' OR a.type = 'Revenue') THEN l.credit - l.debit END), 0) AS revenue_raw,
          COALESCE(SUM(CASE WHEN a.account_code = '6100' THEN l.debit - l.credit END), 0) AS returns_6100,
          COALESCE(SUM(CASE WHEN a.account_code <> '6100' AND NOT (a.account_code LIKE '4%' OR a.type = 'Revenue')
                             AND (a.account_code LIKE '5%' OR a.account_code = '6200' OR a.type IN ('COGS','Cost of Sales')) THEN l.debit - l.credit END), 0) AS cogs,   -- v14 FIN-L2
          COALESCE(SUM(CASE WHEN a.account_code <> '6100' AND NOT (a.account_code LIKE '4%' OR a.type = 'Revenue')
                             AND NOT (a.account_code LIKE '5%' OR a.account_code = '6200' OR a.type IN ('COGS','Cost of Sales')) THEN l.debit - l.credit END), 0) AS opex
          FROM chart_of_accounts a
          JOIN journal_entry_lines l ON l.account_id = a.id AND l.company_id = a.company_id
          JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id
         WHERE a.company_id = ?
           AND (a.type IN ('Revenue', 'Expense', 'COGS', 'Cost of Sales') OR a.account_code LIKE '4%' OR a.account_code LIKE '5%' OR a.account_code LIKE '6%')
           AND h.entry_date BETWEEN ? AND ?");
    $st->execute([$cid, $from, $to]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $revenue = round((float)($r['revenue_raw'] ?? 0) - (float)($r['returns_6100'] ?? 0), 2); // net sales (6100 is contra-revenue in P&L)
    $cogs    = round((float)($r['cogs'] ?? 0), 2);
    $opex    = round((float)($r['opex'] ?? 0), 2);
    return ['revenue' => $revenue, 'cogs' => $cogs, 'opex' => $opex, 'net' => round($revenue - $cogs - $opex, 2)];
}

/** v11 INV-05: GL balance (debit - credit) of one account code for a company. */
function gl_account_balance(PDO $pdo, int $cid, string $code): float
{
    $st = $pdo->prepare('SELECT COALESCE(SUM(l.debit - l.credit), 0) FROM journal_entry_lines l
                           JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id
                          WHERE l.company_id = ? AND a.account_code = ?');
    $st->execute([$cid, $code]);
    return round((float)$st->fetchColumn(), 2);
}

/**
 * v13 Step 4: one Dr / Cr convention for every screen.
 * dr_cr($netDebit) → "1,234.00 Dr" / "56.00 Cr" (absolute amount + side); zero → "0.00".
 */
function dr_cr(float $net_debit, int $dec = 2): string
{
    $v = round($net_debit, $dec);
    if (abs($v) < 0.5 * 10 ** -$dec) {
        return number_format(0, $dec);
    }
    return number_format(abs($v), $dec) . ($v > 0 ? ' Dr' : ' Cr');
}

/**
 * Party balance in its own terms. Customer: + = Dr Receivable, − = Cr Advance.
 * Supplier: + = Cr Payable, − = Dr Advance. Returns e.g. "Rs. 1,200.00 Dr (Receivable)".
 */
function party_balance_label(float $balance, string $party, bool $withWord = true): string
{
    $b = round($balance, 2);
    if (abs($b) < 0.005) {
        return 'Rs. 0.00';
    }
    if ($party === 'supplier') {
        [$side, $word] = $b > 0 ? ['Cr', 'Payable'] : ['Dr', 'Advance'];
    } else {
        [$side, $word] = $b > 0 ? ['Dr', 'Receivable'] : ['Cr', 'Advance'];
    }
    return 'Rs. ' . number_format(abs($b), 2) . ' ' . $side . ($withWord ? ' (' . $word . ')' : '');
}
