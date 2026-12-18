<?php
declare(strict_types=1);
/**
 * modules/inventory/cycle_list.php — Cycle Counts Queue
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
require_access('inventory.adjust.view');
require_module('inventory');
require_permission('inventory.adjust');

$cid = (int)$_SESSION['company_id'];

$can_adjust = can_access('inventory.adjust');

$pdo = get_pdo();

$stmt = $pdo->prepare("
    SELECT cc.id, cc.count_date, cc.status, cc.linked_adjustment_id, cc.created_at,
           w.name AS warehouse_name,
           u.name AS created_by_name,
           (SELECT COUNT(*) FROM cycle_count_items cci WHERE cci.cycle_count_id = cc.id) AS item_count
    FROM cycle_counts cc
    LEFT JOIN warehouses w ON cc.warehouse_id = w.id
    LEFT JOIN users      u ON cc.created_by   = u.id
    WHERE cc.company_id = ?
    ORDER BY cc.id DESC
");
$stmt->execute([$cid]);
$counts = $stmt->fetchAll(\PDO::FETCH_ASSOC);

$page_title = 'Cycle Counts';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">
            <i class="bi bi-clipboard-check me-2"></i>Cycle Counts
        </h1>
        <p class="text-muted small mb-0">
            Physically count warehouse stock and automatically post variance adjustments to the ledger.
        </p>
    </div>
    <?php if ($can_adjust): ?>
    <a href="cycle_form.php" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg me-1"></i>New Cycle Count
    </a>
    <?php endif; ?>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-list-check me-1"></i>All Cycle Counts
        </h6>
    </div>
    <div class="card-body p-0">
        <?php if (empty($counts)): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-clipboard-check display-4 d-block mb-3 text-secondary"></i>
                <h5 class="fw-semibold">No cycle counts recorded yet.</h5>
                <p class="small">Create a cycle count to physically verify warehouse stock levels.</p>
                <?php if ($can_adjust): ?>
                <a href="cycle_form.php" class="btn btn-outline-primary btn-sm mt-1">
                    <i class="bi bi-plus-lg me-1"></i>Create Cycle Count
                </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover table-bordered align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Count #</th>
                            <th>Date</th>
                            <th>Warehouse</th>
                            <th class="text-center">Products</th>
                            <th>Created By</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Linked Adj.</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($counts as $cc): ?>
                            <tr>
                                <td class="fw-bold text-primary">
                                    CC-<?= str_pad((string)$cc['id'], 6, '0', STR_PAD_LEFT) ?>
                                </td>
                                <td><?= htmlspecialchars($cc['count_date']) ?></td>
                                <td><?= htmlspecialchars($cc['warehouse_name']) ?></td>
                                <td class="text-center">
                                    <span class="badge bg-secondary">
                                        <?= (int)$cc['item_count'] ?> product<?= (int)$cc['item_count'] !== 1 ? 's' : '' ?>
                                    </span>
                                </td>
                                <td class="text-muted small"><?= htmlspecialchars($cc['created_by_name']) ?></td>
                                <td class="text-center">
                                    <?php if ($cc['status'] === 'draft'): ?>
                                        <span class="badge bg-warning text-dark">Draft</span>
                                    <?php elseif ($cc['status'] === 'counted'): ?>
                                        <span class="badge bg-info text-dark">Counted</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Adjusted</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($cc['linked_adjustment_id']): ?>
                                        <a href="adjustment_form.php?id=<?= e($cc['linked_adjustment_id']) ?>"
                                           class="badge bg-success text-decoration-none">
                                            ADJ-<?= str_pad((string)$cc['linked_adjustment_id'], 6, '0', STR_PAD_LEFT) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted small">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <a href="cycle_form.php?id=<?= e($cc['id']) ?>"
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye me-1"></i>
                                        <?php if ($cc['status'] === 'draft'): ?>
                                            Enter Counts
                                        <?php elseif ($cc['status'] === 'counted'): ?>
                                            Process Variances
                                        <?php else: ?>
                                            View
                                        <?php endif; ?>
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
