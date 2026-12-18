<?php
declare(strict_types=1);
/**
 * modules/inventory/transfer_list.php — Stock Transfer Queue
 * Lists all stock transfers (draft + completed) with action links.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('inventory.transfers.view'); // v13: transfers behind warehouse_multi
require_module('inventory');
// v13 Step 6: permission (inventory.adjust | inventory.transfer) checked by require_access above

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();

$can_adjust = can_access('inventory.multi_wh');

// Fetch all transfers with warehouse names, created-by user, and item counts
$stmt = $pdo->prepare("
    SELECT
        t.id,
        t.transfer_date,
        t.status,
        t.notes,
        t.created_at,
        fw.name AS from_warehouse,
        tw.name AS to_warehouse,
        u.name  AS created_by_name,
        (SELECT COUNT(*) FROM stock_transfer_items sti WHERE sti.transfer_id = t.id) AS item_count
    FROM stock_transfers t
    LEFT JOIN warehouses fw ON t.from_warehouse_id = fw.id
    LEFT JOIN warehouses tw ON t.to_warehouse_id   = tw.id
    LEFT JOIN users       u ON t.created_by         = u.id
    WHERE t.company_id = ?
    ORDER BY t.id DESC
");
$stmt->execute([$cid]);
$transfers = $stmt->fetchAll(\PDO::FETCH_ASSOC);

$draft_count = count(array_filter($transfers, fn($t) => $t['status'] === 'draft'));

$page_title = 'Stock Transfers';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">
            <i class="bi bi-arrow-left-right me-2"></i>Stock Transfers
        </h1>
        <p class="text-muted small mb-0">
            Atomically move stock between warehouses with a full immutable ledger trail.
        </p>
    </div>
    <div class="d-flex align-items-center gap-2">
        <?php if ($draft_count > 0): ?>
            <span class="badge bg-warning text-dark fs-6 px-3 py-2">
                <?= $draft_count ?> Draft<?= $draft_count !== 1 ? 's' : '' ?> Open
            </span>
        <?php endif; ?>
        <?php if ($can_adjust): ?>
        <a href="transfer_form.php" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>New Stock Transfer
        </a>
        <?php endif; ?>
    </div>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-list-check me-1"></i>All Transfers
        </h6>
    </div>
    <div class="card-body p-0">
        <?php if (empty($transfers)): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-arrow-left-right display-4 d-block mb-3 text-secondary"></i>
                <h5 class="fw-semibold">No stock transfers yet.</h5>
                <p class="small">Create a transfer to atomically move inventory between warehouses.</p>
                <?php if ($can_adjust): ?>
                <a href="transfer_form.php" class="btn btn-outline-primary btn-sm mt-1">
                    <i class="bi bi-plus-lg me-1"></i>Create Transfer
                </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover table-bordered align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Transfer #</th>
                            <th>Date</th>
                            <th>From Warehouse</th>
                            <th>To Warehouse</th>
                            <th class="text-center">Items</th>
                            <th>Created By</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($transfers as $t): ?>
                            <tr>
                                <td class="fw-bold text-primary">
                                    TR-<?= str_pad((string)$t['id'], 6, '0', STR_PAD_LEFT) ?>
                                </td>
                                <td><?= htmlspecialchars($t['transfer_date']) ?></td>
                                <td>
                                    <i class="bi bi-building me-1 text-muted"></i>
                                    <?= htmlspecialchars($t['from_warehouse']) ?>
                                </td>
                                <td>
                                    <i class="bi bi-building-check me-1 text-success"></i>
                                    <?= htmlspecialchars($t['to_warehouse']) ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-secondary">
                                        <?= (int)$t['item_count'] ?> item<?= (int)$t['item_count'] !== 1 ? 's' : '' ?>
                                    </span>
                                </td>
                                <td class="text-muted small"><?= htmlspecialchars($t['created_by_name']) ?></td>
                                <td class="text-center">
                                    <?php if ($t['status'] === 'draft'): ?>
                                        <span class="badge bg-warning text-dark">Draft</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Completed</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <a href="transfer_form.php?id=<?= e($t['id']) ?>"
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye me-1"></i>
                                        <?= $t['status'] === 'draft' ? 'View / Process' : 'View' ?>
                                    </a>
                                    <a href="transfer_print.php?id=<?= e($t['id']) ?>" class="btn btn-sm btn-outline-secondary" title="Print transfer note" aria-label="Print transfer note">   <!-- v13.7 B1 -->
                                        <i class="bi bi-printer"></i>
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
