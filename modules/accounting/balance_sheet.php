<?php
/**
 * modules/accounting/balance_sheet.php
 * Balance Sheet Report — Assets vs (Liabilities + Equity)
 * Gated: requires accounting_basic module + balance_sheet feature flag.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.balance_sheet'); // UI-02: same rule as the sidebar link
require_module('accounting_basic');
require_permission('reports.balance_sheet');

$cid = (int)$_SESSION['company_id'];

// Defense-in-Depth: hard 403 gate — feature flag OR basic accounting module access required
if (empty(feature_flag($cid, 'balance_sheet')) && !module_active('accounting_basic')) {
    http_response_code(403);
    die('403 Forbidden: Balance Sheet report is not enabled for your account.');
}

$pdo = get_pdo();
$allow_drilldown = feature_flag($cid, 'ledger_drilldown');
$as_of = (string)($_GET['as_of'] ?? date('Y-m-d'));
$as_of = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $as_of) && strtotime($as_of)) ? $as_of : date('Y-m-d');

// Fetch all accounts with cumulative GL activity up to $as_of
// Fix RPT-01: the date filter lives INSIDE a derived table, so lines dated after
// $as_of are excluded before the LEFT JOIN (previously they leaked into the sums).
$stmt = $pdo->prepare("
    SELECT a.account_code, a.name, a.type,
           COALESCE(g.total_debit,  0) AS total_debit,
           COALESCE(g.total_credit, 0) AS total_credit
    FROM chart_of_accounts a
    LEFT JOIN (
        SELECT l.account_id, SUM(l.debit) AS total_debit, SUM(l.credit) AS total_credit
          FROM journal_entry_lines l
          JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id
         WHERE l.company_id = ? AND h.entry_date <= ?
         GROUP BY l.account_id
    ) g ON g.account_id = a.id
    -- REF-06: inactive accounts that carry history must still appear or the report won't tie out
    WHERE a.company_id = ? AND (a.is_active = 1 OR g.account_id IS NOT NULL)
    ORDER BY a.account_code ASC
");
$stmt->execute([$cid, $as_of, $cid]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Categorize accounts into balance sheet sections
$assets      = [];
$liabilities = [];
$equity      = [];

$total_assets      = 0;
$total_liabilities = 0;
$total_equity      = 0;
$net_income        = 0;

foreach ($rows as $row) {
    $type   = $row['type'];
    $debit  = (float)$row['total_debit'];
    $credit = (float)$row['total_credit'];

    // Assets: normal debit balance (DR - CR)
    if ($type === 'Asset') {
        $bal = $debit - $credit;
        if ($row['account_code'] === '1015') {
            $row['name'] = 'Cash in Transit (Unreconciled)';
        }
        $row['balance'] = $bal;
        $assets[] = $row;
        $total_assets += $bal;
    }
    // Liabilities: normal credit balance (CR - DR)
    elseif ($type === 'Liability') {
        $bal = $credit - $debit;
        $row['balance'] = $bal;
        $liabilities[] = $row;
        $total_liabilities += $bal;
    }
    // Equity: normal credit balance (CR - DR)
    elseif ($type === 'Equity') {
        $bal = $credit - $debit;
        $row['balance'] = $bal;
        $equity[] = $row;
        $total_equity += $bal;
    }
    // Revenue: normal credit balance (CR - DR)
    elseif ($type === 'Revenue') {
        $net_income += ($credit - $debit);
    }
    // Expense / COGS: normal debit balance (DR - CR)
    elseif ($type === 'Expense' || strcasecmp($type, 'COGS') === 0 || strcasecmp($type, 'Cost of Sales') === 0) {
        $net_income -= ($debit - $credit);
    }
}

// v14 FIN-M6 (IAS 1): never show a negative Receivable / Payable. Split each control account by party:
//   1200 → Accounts Receivable (customers who owe us, asset) + Customer Advances (we owe them, liability)
//   2000 → Accounts Payable (we owe suppliers, liability) + Supplier Advances (they owe us, asset)
// Both totals grow by the same advances, so Assets = Liabilities + Equity still ties to 0.00.
$split = $pdo->prepare("SELECT a.account_code, l.entity_id, SUM(l.debit - l.credit) AS bal
                          FROM journal_entry_lines l
                          JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id
                          JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code IN ('1200', '2000')
                         WHERE l.company_id = ? AND h.entry_date <= ?
                         GROUP BY a.account_code, l.entity_id");
$split->execute([$cid, $as_of]);
$ar_pos = 0.0; $ar_neg = 0.0; $ap_pos = 0.0; $ap_neg = 0.0;
foreach ($split->fetchAll(PDO::FETCH_ASSOC) as $sp) {
    $b = round((float)$sp['bal'], 4);
    if ($sp['account_code'] === '1200') {
        if ($b > 0) { $ar_pos += $b; } else { $ar_neg += -$b; }
    } else {                                   // 2000 is credit-normal
        if ($b < 0) { $ap_pos += -$b; } else { $ap_neg += $b; }
    }
}
foreach ($assets as $k => $r) {
    if ($r['account_code'] === '1200') {
        $assets[$k]['name'] = 'Accounts Receivable (customers who owe you)';
        $assets[$k]['balance'] = $ar_pos;
        $total_assets += $ar_pos - (float)$r['balance'];
    }
}
foreach ($liabilities as $k => $r) {
    if ($r['account_code'] === '2000') {
        $liabilities[$k]['name'] = 'Accounts Payable (you owe suppliers)';
        $liabilities[$k]['balance'] = $ap_pos;
        $total_liabilities += $ap_pos - (float)$r['balance'];
    }
}
if ($ap_neg > 0.004) {
    $assets[] = ['account_code' => '2000', 'name' => 'Supplier Advances (suppliers owe you)', 'balance' => $ap_neg];
    $total_assets += $ap_neg;
}
if ($ar_neg > 0.004) {
    $liabilities[] = ['account_code' => '1200', 'name' => 'Customer Advances (you owe customers)', 'balance' => $ar_neg];
    $total_liabilities += $ar_neg;
}

// Roll up Net Income into Equity (includes 6900 Cash Short/Over)
if ($net_income != 0) {
    $equity[] = [
        'account_code' => '—',
        'name'         => 'Retained Earnings (Net Income Roll-up)',
        'balance'      => $net_income
    ];
    $total_equity += $net_income;
}

$total_liab_equity = $total_liabilities + $total_equity;
$is_balanced = abs($total_assets - $total_liab_equity) < 0.01;

$page_title = 'Balance Sheet';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, $cid, 'Balance Sheet', 'As of ' . date('d-M-Y', strtotime($as_of))); // v13.6 P3-5 print letterhead
echo books_start_banner((int)$cid, (string)$as_of);   // v14 Phase G
?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 text-gray-800 mb-0">Balance Sheet</h1>
    </div>

    <!-- As-Of Date Filter -->
    <div class="card shadow mb-4">
        <div class="card-body">
            <form method="GET" action="balance_sheet.php" class="no-print row gx-3 gy-2 align-items-center">
                <div class="col-sm-4 col-md-3">
                    <label class="form-label mb-0 small">As of Date</label>
                    <input type="date" name="as_of" class="form-control" value="<?= htmlspecialchars($as_of) ?>" required>
                </div>
                <div class="col-auto align-self-end">
                    <button type="submit" class="btn btn-primary">Generate Report</button>
                </div>
            </form>
        </div>
    </div>

    <div class="row">
        <!-- Assets Column -->
        <div class="col-md-6 mb-4">
            <div class="card shadow h-100">
                <div class="card-body">
                    <h5 class="text-primary mb-3">Assets</h5>
                    <table class="table table-sm table-borderless mb-0">
                        <tbody>
                            <?php foreach ($assets as $r): ?>
                            <tr>
                                <td style="padding-left:16px;">
                                    [<?= htmlspecialchars($r['account_code']) ?>] 
                                    <?php if ($allow_drilldown && !empty($r['account_code']) && $r['account_code'] !== '—'): ?>
                                        <a href="general_ledger.php?account_code=<?= urlencode($r['account_code']) ?>&start_date=1970-01-01&end_date=<?= urlencode($as_of) ?>" class="text-primary fw-semibold text-decoration-none">
                                            <?= htmlspecialchars($r['name']) ?>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($r['name'] ?? '') ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="width:30%;"><?= number_format($r['balance'], 2) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="border-top fw-bold">
                                <td class="text-end">Total Assets</td>
                                <td class="text-end"><?= number_format($total_assets, 2) ?></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Liabilities + Equity Column -->
        <div class="col-md-6 mb-4">
            <div class="card shadow h-100">
                <div class="card-body">
                    <h5 class="text-danger mb-3">Liabilities</h5>
                    <table class="table table-sm table-borderless mb-3">
                        <tbody>
                            <?php foreach ($liabilities as $r): ?>
                            <tr>
                                <td style="padding-left:16px;">
                                    [<?= htmlspecialchars($r['account_code']) ?>] 
                                    <?php if ($allow_drilldown && !empty($r['account_code']) && $r['account_code'] !== '—'): ?>
                                        <a href="general_ledger.php?account_code=<?= urlencode($r['account_code']) ?>&start_date=1970-01-01&end_date=<?= urlencode($as_of) ?>" class="text-primary fw-semibold text-decoration-none">
                                            <?= htmlspecialchars($r['name']) ?>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($r['name'] ?? '') ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="width:30%;"><?= number_format($r['balance'], 2) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="border-top fw-bold">
                                <td class="text-end">Total Liabilities</td>
                                <td class="text-end"><?= number_format($total_liabilities, 2) ?></td>
                            </tr>
                        </tbody>
                    </table>

                    <h5 class="text-success mb-3">Equity</h5>
                    <table class="table table-sm table-borderless mb-0">
                        <tbody>
                            <?php foreach ($equity as $r): ?>
                            <tr>
                                <td style="padding-left:16px;">
                                    [<?= htmlspecialchars($r['account_code']) ?>] 
                                    <?php if ($allow_drilldown && !empty($r['account_code']) && $r['account_code'] !== '—'): ?>
                                        <a href="general_ledger.php?account_code=<?= urlencode($r['account_code']) ?>&start_date=1970-01-01&end_date=<?= urlencode($as_of) ?>" class="text-primary fw-semibold text-decoration-none">
                                            <?= htmlspecialchars($r['name']) ?>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($r['name'] ?? '') ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="width:30%;"><?= number_format($r['balance'], 2) ?></td>
                            </tr>
                            <?php endforeach; ?>
                            <tr class="border-top fw-bold">
                                <td class="text-end">Total Equity</td>
                                <td class="text-end"><?= number_format($total_equity, 2) ?></td>
                            </tr>
                        </tbody>
                    </table>

                    <div class="alert <?= $is_balanced ? 'alert-success' : 'alert-danger' ?> d-flex justify-content-between fw-bold mt-3 mb-0">
                        <span>Total Liabilities + Equity</span>
                        <span><?= number_format($total_liab_equity, 2) ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="alert <?= $is_balanced ? 'alert-success' : 'alert-danger' ?> fw-bold">
        <?php if ($is_balanced): ?>
            <i class="bi bi-check-circle-fill me-2"></i> Balance Sheet is balanced. Assets = Liabilities + Equity.
        <?php else: ?>
            <i class="bi bi-exclamation-triangle-fill me-2"></i> Balance Sheet is OUT OF BALANCE. Difference: <?= number_format(abs($total_assets - $total_liab_equity), 2) ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
