<?php
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.aging'); // UI-02: same rule as the sidebar link
// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_module('accounting_full');
require_permission('accounts.view');

$pdo = get_pdo();
$cid = $_SESSION['company_id'];

// Golden Rule Feature Gate
if (!feature_flag($cid, 'aging_reports')) {
    flash('Aging Reports feature is not enabled for your tier.', 'warning');
    header('Location: ../dashboard/index.php');
    exit;
}

// Fix RPT-02: FIFO open-document aging driven from the GL control accounts.
// Receipts/payments settle the OLDEST open document first; each remaining open
// amount is aged from its own document date. Totals tie to GL 1200 / 2000.
require_once __DIR__ . '/../../includes/ledger_reports.php';
$as_of = report_date($_GET['as_of'] ?? null, date('Y-m-d'));
$sections = [
    'customer' => ['title' => 'Accounts Receivable (1200)', 'color' => 'success', 'link' => 'customer_ledger.php?customer_id='],
    'supplier' => ['title' => 'Accounts Payable (2000)',    'color' => 'danger',  'link' => 'supplier_ledger.php?supplier_id='],
];
foreach ($sections as $party => &$sec) {
    $sec['rows'] = party_aging($pdo, (int)$cid, $party, $as_of);
    $sec['gl']   = control_gl_balance($pdo, (int)$cid, $party, $as_of);
    $sec['tot']  = ['current' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'd90p' => 0.0, 'total' => 0.0];
    foreach ($sec['rows'] as $r) {
        foreach ($sec['tot'] as $k => $_) { $sec['tot'][$k] += $r[$k]; }
    }
}
unset($sec);

$page_title = 'AR & AP Aging';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, (int)$cid, 'AR & AP Aging', 'As of ' . date('d-M-Y', strtotime($as_of))); // v13.6 P3-5 print letterhead
?>
<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
        <h4 class="mb-0">Customer &amp; Supplier Aging (Unpaid Bills)</h4>
        <form method="GET" class="no-print d-flex gap-2 align-items-center">
            <label class="small text-muted">As of</label>
            <input type="date" name="as_of" value="<?= e($as_of) ?>" class="form-control form-control-sm">
            <button class="btn btn-sm btn-primary">Run</button>
        </form>
    </div>
    <?php foreach ($sections as $party => $sec): $tied = abs($sec['tot']['total'] - $sec['gl']) < 0.01; ?>
    <div class="card shadow-sm mb-4">
        <div class="card-header fw-bold text-<?= e($sec['color']) ?>"><?= e($sec['title']) ?></div>
        <div class="card-body p-0"><div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light"><tr>
                    <th><?= e(ucfirst($party)) ?></th>
                    <th class="text-end">Current (0-30)</th><th class="text-end">31-60 Days</th>
                    <th class="text-end">61-90 Days</th><th class="text-end">90+ Days</th><th class="text-end fw-bold">Total</th>
                </tr></thead>
                <tbody>
                <?php if (!$sec['rows']): ?>
                    <tr><td colspan="6" class="text-center py-3 text-muted">No outstanding balances.</td></tr>
                <?php endif; ?>
                <?php foreach ($sec['rows'] as $r): ?>
                    <tr>
                        <td><a href="<?= e($sec['link'] . $r['id'] . '&to=' . $as_of) ?>"><?= e($r['name']) ?></a></td>
                        <td class="text-end"><?= number_format($r['current'], 2) ?></td>
                        <td class="text-end"><?= number_format($r['d31_60'], 2) ?></td>
                        <td class="text-end text-warning"><?= number_format($r['d61_90'], 2) ?></td>
                        <td class="text-end text-danger"><?= number_format($r['d90p'], 2) ?></td>
                        <td class="text-end fw-bold"><?= number_format($r['total'], 2) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot class="table-light fw-bold"><tr>
                    <td>Total</td>
                    <td class="text-end"><?= number_format($sec['tot']['current'], 2) ?></td>
                    <td class="text-end"><?= number_format($sec['tot']['d31_60'], 2) ?></td>
                    <td class="text-end"><?= number_format($sec['tot']['d61_90'], 2) ?></td>
                    <td class="text-end"><?= number_format($sec['tot']['d90p'], 2) ?></td>
                    <td class="text-end"><?= number_format($sec['tot']['total'], 2) ?></td>
                </tr></tfoot>
            </table>
        </div></div>
        <div class="card-footer small <?= $tied ? 'text-success' : 'text-danger' ?>">
            GL control balance: <?= number_format($sec['gl'], 2) ?> — <?= $tied ? '✓ ties to aging total' : '⚠ does not tie (entries without a party on the control account)' ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
