<?php
declare(strict_types=1);
/**
 * modules/fleet/reconciliation_list.php — Cash Reconciliation Queue
 * Lists all completed manifests that have not yet been reconciled.
 */


require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('fleet.menu'); // UI-02: same rule as the sidebar link
require_module('fleet');
require_permission('fleet.view');

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();

$stmt = $pdo->prepare("
    SELECT
        m.id,
        m.manifest_date,
        m.collected_cash_total,
        m.expected_cash_total,
        COALESCE(d.name, '(removed)') AS driver_name,
        COALESCE(v.registration_no, '(removed)') AS vehicle_reg
    FROM manifests m
    LEFT JOIN drivers  d ON m.driver_id  = d.id
    LEFT JOIN vehicles v ON m.vehicle_id = v.id
    WHERE m.company_id    = ?
      AND m.status        IN ('completed', 'partially_delivered')
      AND m.is_reconciled = 0
    ORDER BY m.id DESC
");
$stmt->execute([$cid]);
$pending = $stmt->fetchAll(PDO::FETCH_ASSOC);
$count   = count($pending);

$page_title = 'Cash Reconciliation';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">
            <i class="bi bi-cash-coin me-2"></i>Cash Reconciliation
        </h1>
        <p class="text-muted small mb-0">
            Verify physical cash hand-in against manifest totals and clear the Cash-in-Transit ledger.
        </p>
    </div>
    <?php if ($count > 0): ?>
        <span class="badge bg-warning text-dark fs-6 px-3 py-2">
            <?= $count ?> Pending
        </span>
    <?php else: ?>
        <span class="badge bg-success fs-6 px-3 py-2">All Reconciled</span>
    <?php endif; ?>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-list-check me-1"></i>
            Completed Manifests Awaiting Cash Hand-in
        </h6>
    </div>
    <div class="card-body p-0">
        <?php if ($count === 0): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-check2-all display-4 d-block mb-3 text-success"></i>
                <h5 class="fw-semibold">All manifests have been reconciled.</h5>
                <p class="small">There are no completed manifests pending cash hand-in verification.</p>
                <a href="manifest_list.php?view=history" class="btn btn-outline-secondary btn-sm mt-1">
                    <i class="bi bi-clock-history me-1"></i>View Manifest History
                </a>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover table-bordered align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Manifest #</th>
                            <th>Date</th>
                            <th>Driver</th>
                            <th>Vehicle</th>
                            <th class="text-end">Expected Cash (PKR)</th>
                            <th class="text-end">Collected (PKR)</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending as $m): ?>
                            <?php
                            $expected  = (float)$m['expected_cash_total'];
                            $collected = (float)$m['collected_cash_total'];
                            $variance  = $collected - $expected;
                            ?>
                            <tr>
                                <td class="fw-bold">
                                    #<?= str_pad((string)$m['id'], 6, '0', STR_PAD_LEFT) ?>
                                </td>
                                <td><?= htmlspecialchars($m['manifest_date']) ?></td>
                                <td><?= htmlspecialchars($m['driver_name']) ?></td>
                                <td>
                                    <span class="badge bg-secondary">
                                        <?= htmlspecialchars($m['vehicle_reg']) ?>
                                    </span>
                                </td>
                                <td class="text-end fw-semibold">
                                    PKR <?= number_format($expected, 2) ?>
                                </td>
                                <td class="text-end <?= abs($variance) < 0.001 ? 'text-success fw-semibold' : ($variance < 0 ? 'text-danger fw-semibold' : 'text-info fw-semibold') ?>">
                                    PKR <?= number_format($collected, 2) ?>
                                    <?php if (abs($variance) >= 0.001): ?>
                                        <br>
                                        <span class="badge <?= $variance < 0 ? 'bg-danger' : 'bg-info text-dark' ?> small">
                                            <?= $variance > 0 ? '+' : '' ?><?= number_format($variance, 2) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <a href="reconciliation_process.php?id=<?= e($m['id']) ?>"
                                       class="btn btn-sm btn-warning fw-semibold">
                                        <i class="bi bi-cash-coin me-1"></i>Reconcile Cash
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
