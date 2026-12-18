<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('fleet');
require_permission('fleet.view');

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();

$stmt = $pdo->prepare("
    SELECT e.*, COALESCE(v.registration_no, '(removed)') AS registration_no, v.type AS vehicle_type, COALESCE(u.name, 'System') AS logged_by
    FROM vehicle_expenses e
    LEFT JOIN vehicles v ON v.id = e.vehicle_id
    LEFT JOIN users u ON u.id = e.created_by
    WHERE e.company_id = ?
    ORDER BY e.expense_date DESC, e.created_at DESC
");
$stmt->execute([$cid]);
$expenses = $stmt->fetchAll();

$total = 0.0;
foreach ($expenses as $exp) {
    $total += (float)$exp['amount'];
}

$page_title = 'Fleet Expenses Ledger';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<main class="content">
    <div class="container-fluid p-0">
        <h1 class="h3 mb-3">Fleet Expenses Ledger</h1>
        
        <div class="row mb-4">
            <div class="col-md-4">
                <div class="card shadow-sm state-neutral">
                    <div class="card-body">
                        <div class="row">
                            <div class="col mt-0">
                                <h5 class="card-title mb-0">Total Fleet Expenses</h5>
                            </div>
                            <div class="col-auto">
                                <div class="stat text-primary bg-white">
                                    <i class="bi bi-cash-stack"></i>
                                </div>
                            </div>
                        </div>
                        <h1 class="mt-1 mb-3 text-gold">PKR <?= number_format($total, 2) ?></h1>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-striped mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th>
                                <th>Vehicle</th>
                                <th>Type</th>
                                <th class="text-end">Amount (PKR)</th>
                                <th>Notes</th>
                                <th>Logged By</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($expenses)): ?>
                                <tr><td colspan="6" class="text-center py-4 text-muted">No expenses found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($expenses as $e): ?>
                                    <tr>
                                        <td class="fw-bold"><?= htmlspecialchars($e['expense_date']) ?></td>
                                        <td>
                                            <?= htmlspecialchars($e['registration_no']) ?>
                                            <small class="text-muted d-block"><?= htmlspecialchars($e['vehicle_type']) ?></small>
                                        </td>
                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($e['expense_type']) ?></span></td>
                                        <td class="text-end fw-bold text-danger"><?= number_format((float)$e['amount'], 2) ?></td>
                                        <td class="text-muted small" style="max-width: 250px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= htmlspecialchars($e['notes']) ?>">
                                            <?= htmlspecialchars($e['notes']) ?>
                                        </td>
                                        <td class="text-muted small"><?= htmlspecialchars($e['logged_by']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
