<?php
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('accounting.general_ledger'); // UI-02: same rule as the sidebar link
// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_module('accounting_basic');
require_permission('accounts.view');
require_once __DIR__ . '/../../includes/ledger_reports.php';

$pdo = get_pdo();
$cid = $_SESSION['company_id'];

// Golden Rule Feature Gate
if (!feature_flag($cid, 'ledger_drilldown')) {
    flash('Ledger Drilldown feature is not enabled for your tier.', 'warning');
    header('Location: trial_balance.php');
    exit;
}

$account_code = trim((string)($_GET['account_code'] ?? ''));
if ($account_code === '') {
    $account_code = '1000';
}
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-t');

// Fetch Account Details
$accStmt = $pdo->prepare("SELECT * FROM chart_of_accounts WHERE account_code = ? AND company_id = ?");
$accStmt->execute([$account_code, $cid]);
$account = $accStmt->fetch(PDO::FETCH_ASSOC);

if (!$account) {
    flash('Account not found.', 'danger');
    header('Location: trial_balance.php');
    exit;
}

// Calculate Opening Balance (Prior to start_date)
$opStmt = $pdo->prepare("
    SELECT COALESCE(SUM(l.debit - l.credit), 0) AS opening_net
    FROM journal_entry_lines l
    JOIN journal_entries h ON l.journal_entry_id = h.id
    WHERE l.account_id = ? AND h.company_id = ? AND h.entry_date < ?
");
$opStmt->execute([$account['id'], $cid, $start_date]);
$opening_net = (float)$opStmt->fetchColumn();

// Fetch Period Lines
$lineStmt = $pdo->prepare("
    SELECT h.entry_date, h.reference_type, h.reference_id, COALESCE(NULLIF(l.memo, ''), h.memo) AS memo, l.debit, l.credit,
           l.entity_type, l.entity_id, c.name AS customer_name, s.name AS supplier_name
    FROM journal_entry_lines l
    JOIN journal_entries h ON l.journal_entry_id = h.id
    LEFT JOIN customers c ON l.entity_type = 'customer' AND l.entity_id = c.id
    LEFT JOIN suppliers s ON l.entity_type = 'supplier' AND l.entity_id = s.id
    WHERE l.account_id = ? AND h.company_id = ? AND h.entry_date BETWEEN ? AND ?
    ORDER BY h.entry_date ASC, h.id ASC
");
$lineStmt->execute([$account['id'], $cid, $start_date, $end_date]);
$lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'General Ledger: ' . $account['account_code'] . ' - ' . $account['name'];
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, (int)$cid, 'General Ledger', $account['account_code'] . ' ' . $account['name'] . ' · ' . date('d-M-Y', strtotime((string)$start_date)) . ' to ' . date('d-M-Y', strtotime((string)$end_date))); // v13.6 P3-5 print letterhead
echo books_start_banner((int)$cid, (string)$start_date);   // v14 Phase G
?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-0">General Ledger: <?= htmlspecialchars($account['account_code'] . ' - ' . $account['name']) ?></h4>
            <p class="text-muted mb-0">Period: <?= htmlspecialchars($start_date) ?> to <?= htmlspecialchars($end_date) ?></p>
        </div>
        <a href="javascript:history.back()" class="btn btn-outline-secondary btn-sm no-print d-print-none"><i class="bi bi-arrow-left"></i> Back</a>
    </div>

    <div class="card shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Date</th>
                            <th>Reference</th>
                            <th>Memo</th>
                            <th class="text-end">Debit</th>
                            <th class="text-end">Credit</th>
                            <th class="text-end">Balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        // Determine normal balance signage
                        $is_credit_normal = in_array($account['type'], ['Liability', 'Equity', 'Revenue']);
                        $opening_display = $is_credit_normal ? -$opening_net : $opening_net;
                        $running_balance = $opening_display;
                        $tot_debit = 0;
                        $tot_credit = 0;
                        ?>
                        <tr class="table-secondary">
                            <td colspan="5" class="text-end fw-bold">Opening Balance:</td>
                            <td class="text-end fw-bold text-nowrap"><?= dr_cr($is_credit_normal ? -$opening_display : $opening_display) ?></td>
                        </tr>
                        <?php 
                        foreach ($lines as $l): 
                            $movement = $is_credit_normal ? ((float)$l['credit'] - (float)$l['debit']) : ((float)$l['debit'] - (float)$l['credit']);
                            $running_balance += $movement;
                            $tot_debit += (float)$l['debit'];
                            $tot_credit += (float)$l['credit'];
                            
                            $entity_badge = '';
                            if ($l['entity_type'] === 'customer' && !empty($l['customer_name'])) {
                                $custUrl = BASE_URL . '/modules/accounting/customer_ledger.php?customer_id=' . (int)$l['entity_id'];
                                $entity_badge = '<br><a href="' . htmlspecialchars($custUrl) . '" class="badge bg-success text-decoration-none"><i class="bi bi-person"></i> ' . htmlspecialchars($l['customer_name']) . '</a>';
                            } elseif ($l['entity_type'] === 'supplier' && !empty($l['supplier_name'])) {
                                $suppUrl = BASE_URL . '/modules/accounting/supplier_ledger.php?supplier_id=' . (int)$l['entity_id'];
                                $entity_badge = '<br><a href="' . htmlspecialchars($suppUrl) . '" class="badge bg-danger text-decoration-none"><i class="bi bi-building"></i> ' . htmlspecialchars($l['supplier_name']) . '</a>';
                            }
                            $srcHref = source_document_link((string)$l['reference_type'], $l['reference_id']);
                            $srcLbl  = reference_label((string)$l['reference_type'], $l['reference_id']);
                        ?>
                        <tr>
                            <td><?= htmlspecialchars($l['entry_date']) ?></td>
                            <td>
                                <?php if ($srcHref): ?>
                                    <a href="<?= htmlspecialchars($srcHref) ?>" class="badge bg-info text-dark text-decoration-none"><?= htmlspecialchars($srcLbl) ?></a>
                                <?php else: ?>
                                    <span class="badge bg-info text-dark"><?= htmlspecialchars($srcLbl) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($l['memo']) ?><?= $entity_badge ?></td>
                            <td class="text-end text-success"><?= number_format($l['debit'], 2) ?></td>
                            <td class="text-end text-danger"><?= number_format($l['credit'], 2) ?></td>
                            <td class="text-end fw-semibold text-nowrap"><?= dr_cr($is_credit_normal ? -$running_balance : $running_balance) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light fw-bold">
                        <tr>
                            <td colspan="3" class="text-end">Period Movement:</td>
                            <td class="text-end text-success"><?= number_format($tot_debit, 2) ?></td>
                            <td class="text-end text-danger"><?= number_format($tot_credit, 2) ?></td>
                            <td class="text-end text-nowrap">Closing: <?= dr_cr($is_credit_normal ? -$running_balance : $running_balance) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
