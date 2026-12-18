<?php
/**
 * modules/accounting/tax_wht_report.php — v13.6 Stage A (P3-7): Tax & WHT Summary (read-only).
 *
 * Reconciled straight to journal_entry_lines (the GL), period-filtered, tenant-scoped:
 *   2100 Tax Payable   — GST / further tax: output (Cr, sales) less input (Dr, purchases)
 *   1400 WHT Advance   — WHT deducted by customers on our sales / receipts (asset)
 *   2150 WHT Payable   — WHT we deducted from suppliers on purchases (liability)
 * Each account: opening, period debits/credits by source document type, closing. The by-source
 * breakdown is re-summed and compared with the account totals so the page proves 0.0000 tie-out.
 * Access: accounting_basic + tax_discount, and tax_columns_ui OR wht_deduction (access_map flags_any).
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.tax_wht');
require_permission('accounts.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

$from = (string)($_GET['from'] ?? date('Y-m-01'));
$to   = (string)($_GET['to'] ?? date('Y-m-d'));
if (!is_valid_calendar_date($from)) { $from = date('Y-m-01'); }
if (!is_valid_calendar_date($to))   { $to = date('Y-m-d'); }
if ($from > $to) { [$from, $to] = [$to, $from]; }

$ACCTS = [
    '2100' => ['GST / Further Tax (Tax Payable)', 'credit'],
    '1400' => ['WHT Deducted by Customers (WHT Advance)', 'debit'],
    '2150' => ['WHT Deducted from Suppliers (WHT Payable)', 'credit'],
];
$labels = [
    'invoice' => 'Sales invoices', 'invoice_void' => 'Invoice voids', 'quick_purchase' => 'Quick purchases',
    'purchase_order' => 'PO goods receipts', 'po_receive' => 'PO goods receipts', 'sales_return' => 'Sales returns',
    'purchase_return' => 'Purchase returns', 'customer_payment' => 'Customer receipts', 'payment' => 'Customer receipts',
    'voucher' => 'Vouchers', 'credit_debit_note' => 'Credit / debit notes', 'journal' => 'Manual journals',
];

$acctRows = [];
$openSt = $pdo->prepare(
    'SELECT COALESCE(SUM(l.debit),0) AS dr, COALESCE(SUM(l.credit),0) AS cr
       FROM journal_entry_lines l
       JOIN journal_entries j ON j.id = l.journal_entry_id AND j.company_id = l.company_id
       JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id
      WHERE l.company_id = ? AND a.account_code = ? AND j.entry_date < ?'
);
$perSt = $pdo->prepare(
    'SELECT COALESCE(j.reference_type, "journal") AS src, COALESCE(SUM(l.debit),0) AS dr, COALESCE(SUM(l.credit),0) AS cr, COUNT(DISTINCT j.id) AS n
       FROM journal_entry_lines l
       JOIN journal_entries j ON j.id = l.journal_entry_id AND j.company_id = l.company_id
       JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id
      WHERE l.company_id = ? AND a.account_code = ? AND j.entry_date BETWEEN ? AND ?
      GROUP BY src ORDER BY src'
);
$totSt = $pdo->prepare(
    'SELECT COALESCE(SUM(l.debit),0) AS dr, COALESCE(SUM(l.credit),0) AS cr
       FROM journal_entry_lines l
       JOIN journal_entries j ON j.id = l.journal_entry_id AND j.company_id = l.company_id
       JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id
      WHERE l.company_id = ? AND a.account_code = ? AND j.entry_date BETWEEN ? AND ?'
);
$maxDiff = 0.0;
foreach ($ACCTS as $code => [$label, $nature]) {
    $openSt->execute([$cid, $code, $from]);
    $o = $openSt->fetch(PDO::FETCH_ASSOC);
    $perSt->execute([$cid, $code, $from, $to]);
    $rows = $perSt->fetchAll(PDO::FETCH_ASSOC);
    $totSt->execute([$cid, $code, $from, $to]);
    $t = $totSt->fetch(PDO::FETCH_ASSOC);
    $sumDr = array_sum(array_map(fn($r) => (float)$r['dr'], $rows));
    $sumCr = array_sum(array_map(fn($r) => (float)$r['cr'], $rows));
    $diff  = round(abs($sumDr - (float)$t['dr']) + abs($sumCr - (float)$t['cr']), 4);
    $maxDiff = max($maxDiff, $diff);
    $sign = $nature === 'debit' ? 1 : -1;
    $opening = $sign * ((float)$o['dr'] - (float)$o['cr']);
    $closing = $opening + $sign * ((float)$t['dr'] - (float)$t['cr']);
    $acctRows[$code] = compact('label', 'nature', 'rows', 'opening', 'closing', 'diff') + ['dr' => (float)$t['dr'], 'cr' => (float)$t['cr']];
}

$page_title = 'Tax & WHT Summary';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<style>
@media print {
  :root, [data-bs-theme="dark"] { --bs-body-bg:#fff; --bs-body-color:#000; --bs-border-color:#999; }
  body { background:#fff !important; color:#000 !important; }
  .no-print, .sidebar, nav, .navbar, #sidebar { display:none !important; }
  .card { border:0 !important; box-shadow:none !important; }
  table { color:#000 !important; }
}
</style>
<?= render_print_letterhead($pdo, $cid, 'Tax & WHT Summary', 'Period ' . date('d-M-Y', strtotime($from)) . ' to ' . date('d-M-Y', strtotime($to))) ?>
<div class="d-flex align-items-center justify-content-between mb-3 no-print">
  <h1 class="page-title mb-0"><i class="bi bi-percent me-2 text-gold"></i>Tax &amp; WHT Summary</h1>
  <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
</div>
<form class="card shadow-sm mb-3 no-print" method="get">
  <div class="card-body d-flex flex-wrap gap-2 align-items-end">
    <div><label class="form-label small mb-1">From</label><input type="date" class="form-control form-control-sm" name="from" value="<?= e($from) ?>"></div>
    <div><label class="form-label small mb-1">To</label><input type="date" class="form-control form-control-sm" name="to" value="<?= e($to) ?>"></div>
    <button class="btn btn-primary btn-sm">Apply</button>
    <span class="ms-auto small text-muted">WHT base for new documents: <strong><?= company_wht_base($pdo, $cid) === 'net' ? 'Net (excl. GST)' : 'Gross (incl. GST)' ?></strong></span>
  </div>
</form>
<?php foreach ($acctRows as $code => $a): ?>
<div class="card shadow-sm mb-3">
  <div class="card-header d-flex justify-content-between"><span class="fw-600"><?= e($code) ?> · <?= e($a['label']) ?></span>
    <span class="small">Opening <?= number_format($a['opening'], 2) ?> · Closing <strong><?= number_format($a['closing'], 2) ?></strong></span></div>
  <div class="table-responsive">
  <table class="table table-sm mb-0">
    <thead><tr><th>Source</th><th class="text-end">Entries</th><th class="text-end">Debit</th><th class="text-end">Credit</th></tr></thead>
    <tbody>
    <?php if (!$a['rows']): ?><tr><td colspan="4" class="text-muted small">No postings in this period.</td></tr><?php endif; ?>
    <?php foreach ($a['rows'] as $r): ?>
      <tr><td><?= e($labels[$r['src']] ?? ucwords(str_replace('_', ' ', (string)$r['src']))) ?></td><td class="text-end"><?= (int)$r['n'] ?></td>
          <td class="text-end"><?= number_format((float)$r['dr'], 2) ?></td><td class="text-end"><?= number_format((float)$r['cr'], 2) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="fw-600"><td>Period total (GL)</td><td></td><td class="text-end"><?= number_format($a['dr'], 2) ?></td><td class="text-end"><?= number_format($a['cr'], 2) ?></td></tr></tfoot>
  </table>
  </div>
</div>
<?php endforeach; ?>
<p class="small <?= $maxDiff < 0.0001 ? 'text-success' : 'text-danger' ?>" id="taxTieOut" data-diff="<?= number_format($maxDiff, 4, '.', '') ?>">
  GL tie-out: source breakdown vs account totals difference = <?= number_format($maxDiff, 4) ?>
</p>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
