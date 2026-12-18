<?php
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.pl'); // UI-02: same rule as the sidebar link
require_module('accounting_basic');
require_permission('reports.pl');

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();
$allow_drilldown = feature_flag($cid, 'ledger_drilldown');

// Date range inputs
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date   = $_GET['end_date'] ?? date('Y-m-d');

// Validate dates
if (!strtotime($start_date)) $start_date = date('Y-m-01');
if (!strtotime($end_date))   $end_date   = date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT a.account_code, a.name, a.type,
           COALESCE(SUM(l.credit), 0) AS total_credit,
           COALESCE(SUM(l.debit), 0) AS total_debit
    FROM chart_of_accounts a
    JOIN journal_entry_lines l 
      ON a.id = l.account_id AND l.company_id = a.company_id
    JOIN journal_entries h 
      ON l.journal_entry_id = h.id AND h.company_id = l.company_id
    WHERE a.company_id = ? 
      AND (a.type IN ('Revenue', 'Expense', 'COGS', 'Cost of Sales') OR a.account_code LIKE '4%' OR a.account_code LIKE '5%' OR a.account_code LIKE '6%')
      AND h.entry_date BETWEEN ? AND ?
    GROUP BY a.id, a.account_code, a.name, a.type
    ORDER BY a.account_code ASC
");
$stmt->execute([$cid, $start_date, $end_date]);
$lines = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Categorize and compute
$revenue_lines = [];
$cogs_lines = [];
$expense_lines = [];

$total_revenue = 0;
$total_cogs = 0;
$total_expenses = 0;
$gross_sales = 0;
$sales_returns = 0;
$other_revenue = 0;

foreach ($lines as $row) {
    $code = $row['account_code'];
    $type = $row['type'];
    $credit = (float)$row['total_credit'];
    $debit = (float)$row['total_debit'];

    if ($code === '4000') {
        $bal = $credit - $debit;
        $gross_sales += $bal;
    } elseif ($code === '6100') {
        $bal = $debit - $credit;
        $sales_returns += $bal;
    } elseif (strpos($code, '4') === 0 || strcasecmp($type, 'Revenue') === 0) {
        $bal = $credit - $debit;
        $row['balance'] = $bal;
        $revenue_lines[] = $row;
        $other_revenue += $bal;
    } elseif ($code === '6200' || strpos($code, '5') === 0 || strcasecmp($type, 'COGS') === 0 || strcasecmp($type, 'Cost of Sales') === 0) {
        // v14 FIN-L2: purchase returns / allowances (6200) reduce Cost of Goods Sold, not operating expenses
        $bal = $debit - $credit;
        $row['balance'] = $bal;
        $cogs_lines[] = $row;
        $total_cogs += $bal;
    } else {
        // Fallback for 6xxx, 7xxx, Expense
        $bal = $debit - $credit;
        $row['balance'] = $bal;
        $expense_lines[] = $row;
        $total_expenses += $bal;
    }
}

$net_sales = $gross_sales - $sales_returns;
$total_revenue = $net_sales + $other_revenue;
$gross_profit = $total_revenue - $total_cogs;
$net_profit   = $gross_profit - $total_expenses;

$page_title = "Profit and Loss";
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo books_start_banner((int)$cid, (string)$start_date);   // v14 Phase G
?>

<div class="container-fluid py-4">
    <?= render_print_letterhead($pdo, $cid, 'Profit & Loss Statement', 'Period: ' . $start_date . ' to ' . $end_date) ?>
    <div class="d-flex justify-content-between align-items-center mb-4 gap-2">
        <h1 class="h3 text-gray-800 mb-0">Profit & Loss Statement</h1>
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
    </div>

    <!-- Date Filter -->
    <div class="card shadow mb-4 no-print">
        <div class="card-body">
            <form method="GET" action="profit_and_loss.php" class="row gx-3 gy-2 align-items-center">
                <div class="col-sm-4 col-md-3">
                    <label class="form-label mb-0 small">Start Date</label>
                    <input type="date" name="start_date" class="form-control" value="<?= htmlspecialchars($start_date) ?>" required>
                </div>
                <div class="col-sm-4 col-md-3">
                    <label class="form-label mb-0 small">End Date</label>
                    <input type="date" name="end_date" class="form-control" value="<?= htmlspecialchars($end_date) ?>" required>
                </div>
                <div class="col-auto align-self-end">
                    <button type="submit" class="btn btn-primary">Generate Report</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card shadow mb-4">
        <div class="card-body">
            
            <!-- Revenue Section -->
            <h5 class="text-primary mt-2">Operating Revenue</h5>
            <div class="table-responsive mb-3">
                <table class="table table-sm table-borderless">
                    <tbody>
                        <tr>
                            <td style="padding-left: 20px;">
                                <?php if ($allow_drilldown): ?>
                                    <a href="general_ledger.php?account_code=4000&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>" class="text-primary fw-semibold text-decoration-none">[4000] Sales (Net of Discounts)</a>
                                <?php else: ?>
                                    [4000] Sales (Net of Discounts)
                                <?php endif; ?>
                            </td>
                            <td class="text-end" style="width: 20%;"><?= number_format($gross_sales, 2) ?></td>
                        </tr>
                        <tr>
                            <td style="padding-left: 20px; color: var(--danger);">
                                <?php if ($allow_drilldown): ?>
                                    <a href="general_ledger.php?account_code=6100&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>" class="text-danger fw-semibold text-decoration-none">Less: Sales Returns & Allowances (6100)</a>
                                <?php else: ?>
                                    Less: Sales Returns & Allowances (6100)
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-danger" style="width: 20%;">(<?= number_format($sales_returns, 2) ?>)</td>
                        </tr>
                        <tr class="fw-bold" style="background-color: var(--bg-subtle);">
                            <td class="text-end">Net Sales</td>
                            <td class="text-end"><?= number_format($net_sales, 2) ?></td>
                        </tr>
                        <?php foreach ($revenue_lines as $r): ?>
                            <tr>
                                <td style="padding-left: 20px;">
                                    [<?= htmlspecialchars($r['account_code']) ?>] 
                                    <?php if ($allow_drilldown && !empty($r['account_code'])): ?>
                                        <a href="general_ledger.php?account_code=<?= urlencode($r['account_code']) ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>" class="text-primary fw-semibold text-decoration-none">
                                            <?= htmlspecialchars($r['name']) ?>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($r['name'] ?? '') ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="width: 20%;"><?= number_format($r['balance'], 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="border-top fw-bold">
                            <td class="text-end">Total Revenue</td>
                            <td class="text-end"><?= number_format($total_revenue, 2) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- COGS Section -->
            <h5 class="text-primary mt-4">Cost of Goods Sold (COGS)</h5>
            <div class="table-responsive mb-3">
                <table class="table table-sm table-borderless">
                    <tbody>
                        <?php foreach ($cogs_lines as $r): ?>
                            <tr>
                                <td style="padding-left: 20px;">
                                    [<?= htmlspecialchars($r['account_code']) ?>] 
                                    <?php if ($allow_drilldown && !empty($r['account_code'])): ?>
                                        <a href="general_ledger.php?account_code=<?= urlencode($r['account_code']) ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>" class="text-primary fw-semibold text-decoration-none">
                                            <?= htmlspecialchars($r['name']) ?>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($r['name'] ?? '') ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="width: 20%;"><?= number_format($r['balance'], 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="border-top fw-bold">
                            <td class="text-end">Total COGS</td>
                            <td class="text-end"><?= number_format($total_cogs, 2) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Gross Profit Highlight -->
            <div class="alert <?= $gross_profit >= 0 ? 'alert-success' : 'alert-danger' ?> d-flex justify-content-between fw-bold fs-5 mb-4">
                <span>Gross Profit</span>
                <span><?= number_format($gross_profit, 2) ?></span>
            </div>

            <!-- Expenses Section -->
            <h5 class="text-primary mt-4">Operating Expenses</h5>
            <div class="table-responsive mb-3">
                <table class="table table-sm table-borderless">
                    <tbody>
                        <?php foreach ($expense_lines as $r): ?>
                            <tr>
                                <td style="padding-left: 20px;">
                                    [<?= htmlspecialchars($r['account_code']) ?>] 
                                    <?php if ($allow_drilldown && !empty($r['account_code'])): ?>
                                        <a href="general_ledger.php?account_code=<?= urlencode($r['account_code']) ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>" class="text-primary fw-semibold text-decoration-none">
                                            <?= htmlspecialchars($r['name']) ?>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars($r['name'] ?? '') ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end" style="width: 20%;"><?= number_format($r['balance'], 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr class="border-top fw-bold">
                            <td class="text-end">Total Operating Expenses</td>
                            <td class="text-end"><?= number_format($total_expenses, 2) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Net Profit Highlight -->
            <div class="alert <?= $net_profit >= 0 ? 'alert-success' : 'alert-danger' ?> d-flex justify-content-between fw-bold fs-4 mb-2" style="border-width: 2px;">
                <span>Net Profit / (Loss)</span>
                <span><?= number_format($net_profit, 2) ?></span>
            </div>

        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
