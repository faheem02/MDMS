<?php
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once __DIR__ . '/../../includes/ledger_reports.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.trial_balance'); // UI-02: same rule as the sidebar link
require_module('accounting_basic');
require_permission('accounts.view');

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();
$allow_drilldown = feature_flag($cid, 'ledger_drilldown');

$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-t');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$start_date)) $start_date = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$end_date))   $end_date   = date('Y-m-t');

$stmt = $pdo->prepare("
    SELECT a.account_code, a.name, a.type,
        COALESCE(SUM(CASE WHEN h.entry_date < ? THEN l.debit - l.credit ELSE 0 END), 0) AS opening_balance,
        COALESCE(SUM(CASE WHEN h.entry_date BETWEEN ? AND ? THEN l.debit ELSE 0 END), 0) AS period_debit,
        COALESCE(SUM(CASE WHEN h.entry_date BETWEEN ? AND ? THEN l.credit ELSE 0 END), 0) AS period_credit
    FROM chart_of_accounts a
    LEFT JOIN journal_entry_lines l ON a.id = l.account_id AND l.company_id = a.company_id
    LEFT JOIN journal_entries h ON l.journal_entry_id = h.id AND h.company_id = l.company_id
    -- REF-06: inactive accounts that carry history must still appear or the report won't tie out
    WHERE a.company_id = ? AND (a.is_active = 1 OR EXISTS (SELECT 1 FROM journal_entry_lines x WHERE x.account_id = a.id AND x.company_id = a.company_id))
    GROUP BY a.id, a.account_code, a.name, a.type
    ORDER BY a.account_code ASC
");
// Bind: < start, >= start, <= end, >= start, <= end, company_id
$stmt->execute([$start_date, $start_date, $end_date, $start_date, $end_date, $cid]);

// v10 DB-01: inventory tie-out — GL 1300 closing vs perpetual stock value (as of end date)
$tie = $pdo->prepare("SELECT
    (SELECT COALESCE(SUM(l.debit - l.credit),0) FROM journal_entry_lines l
       JOIN journal_entries h ON h.id = l.journal_entry_id
       JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code = '1300'
      WHERE l.company_id = ? AND h.entry_date <= ?) AS gl,
    (SELECT COALESCE(SUM((qty_in - qty_out) * COALESCE(unit_cost,0)),0) FROM stock_ledger
      WHERE company_id = ? AND COALESCE(movement_date, DATE(created_at)) <= ?) AS stock");   // v14 FIN-M3: business date
$tie->execute([$cid, $end_date, $cid, $end_date]);
$inv_tie = $tie->fetch(PDO::FETCH_ASSOC) ?: ['gl' => 0, 'stock' => 0];
$inv_tie_diff = round((float)$inv_tie['gl'] - (float)$inv_tie['stock'], 2);
$accounts = $stmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = "Trial Balance";
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo books_start_banner((int)$cid, (string)$start_date);   // v14 Phase G
?>

<div class="container-fluid py-4">
    <?= render_print_letterhead($pdo, $cid, 'Trial Balance', 'Period: ' . $start_date . ' to ' . $end_date) ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
        <h1 class="h3 text-gray-800 mb-0">Trial Balance</h1>
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
    </div>

    <div class="card shadow mb-4">
        <div class="card-header py-3">
            <h6 class="m-0 font-weight-bold text-primary">Trial Balance Statement</h6>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-bordered table-sm align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Account Code</th>
                            <th>Account Name</th>
                            <th>Type</th>
                            <th class="text-end">Opening Balance</th>
                            <th class="text-end">Period Debit</th>
                            <th class="text-end">Period Credit</th>
                            <th class="text-end">Closing Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                        $total_opening = 0.00;
                        $total_period_debit = 0.00;
                        $total_period_credit = 0.00;
                        $total_closing = 0.00;

                        foreach ($accounts as $row):
                            $opening = (float)$row['opening_balance'];
                            $p_debit = (float)$row['period_debit'];
                            $p_credit = (float)$row['period_credit'];
                            
                            // Skip accounts with zero activity and zero balance to prevent UI clutter
                            if (round($opening, 2) == 0 && round($p_debit, 2) == 0 && round($p_credit, 2) == 0) {
                                continue; 
                            }

                            // Closing Balance = Opening + Period Debit - Period Credit (Net Debit format)
                            $closing = $opening + $p_debit - $p_credit;
                            
                            $total_opening += $opening;
                            $total_period_debit += $p_debit;
                            $total_period_credit += $p_credit;
                            $total_closing += $closing;
                    ?>
                        <tr>
                            <td>
                                <?php if ($allow_drilldown): ?>
                                    <a href="general_ledger.php?account_code=<?= urlencode($row['account_code']) ?>&start_date=<?= urlencode($start_date) ?>&end_date=<?= urlencode($end_date) ?>" class="text-primary fw-semibold text-decoration-none">
                                        <?= htmlspecialchars($row['account_code']) ?>
                                    </a>
                                <?php else: ?>
                                    <?= htmlspecialchars($row['account_code']) ?>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($row['name']) ?></td>
                            <td><span class="badge bg-secondary"><?= htmlspecialchars($row['type']) ?></span></td>
                            <td class="text-end text-nowrap"><?= dr_cr($opening) ?></td>
                            <td class="text-end text-success"><?= number_format($p_debit, 2) ?></td>
                            <td class="text-end text-danger"><?= number_format($p_credit, 2) ?></td>
                            <td class="text-end fw-bold text-nowrap"><?= dr_cr($closing) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light fw-bold">
                        <tr>
                            <td colspan="3" class="text-end">Grand Totals:</td>
                            <td class="text-end text-nowrap"><?= dr_cr($total_opening) ?></td>
                            <td class="text-end text-success"><?= number_format($total_period_debit, 2) ?></td>
                            <td class="text-end text-danger"><?= number_format($total_period_credit, 2) ?></td>
                            <td class="text-end text-nowrap" id="tbTotalClosing"><?= dr_cr($total_closing) ?></td>
                        </tr>
                        <tr class="<?= abs($inv_tie_diff) <= 0.01 ? 'table-success' : 'table-danger' ?>">
                            <td colspan="6" class="text-end small">Inventory tie-out (GL 1300 <?= number_format((float)$inv_tie['gl'], 2) ?> vs stock value <?= number_format((float)$inv_tie['stock'], 2) ?>):</td>
                            <td class="text-end small"><?= abs($inv_tie_diff) <= 0.01 ? '✓ Tied' : '✗ Diff ' . number_format($inv_tie_diff, 2) ?></td>
                        </tr>
                    </tfoot>
                </table>
<?php
// Map the new 6-column accumulator variables to the legacy UI badge logic
$grand_total_debit = $total_period_debit ?? 0;
$grand_total_credit = $total_period_credit ?? 0;
?>
            </div>

            <div class="mt-4">
                <?php if (abs($grand_total_debit - $grand_total_credit) > 0.001): ?>
                    <div class="alert alert-danger mb-0" role="alert">
                        <strong>CRITICAL SYSTEM ERROR:</strong> Ledger is out of balance. Contact administrator.
                    </div>
                <?php else: ?>
                    <span class="badge bg-success fs-6">Ledger is mathematically balanced.</span>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
