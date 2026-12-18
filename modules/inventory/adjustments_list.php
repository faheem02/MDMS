<?php
declare(strict_types=1);
/**
 * modules/inventory/adjustments_list.php — Stock Adjustments Queue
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
require_access('inventory.adjust.view');
require_module('inventory');
require_permission('inventory.adjust');

$cid = (int)$_SESSION['company_id'];

$can_adjust = can_access('inventory.adjust'); // v10 LAW 2: list is read-only history when off

$pdo = get_pdo();

$stmt = $pdo->prepare("
    SELECT sa.id, sa.adjustment_date, sa.reason_code, sa.status, sa.created_at,
           w.name AS warehouse_name,
           u.name AS created_by_name,
           (SELECT COUNT(*) FROM stock_adjustment_items sai WHERE sai.adjustment_id = sa.id) AS item_count
    FROM stock_adjustments sa
    LEFT JOIN warehouses w ON sa.warehouse_id = w.id
    LEFT JOIN users      u ON sa.created_by   = u.id
    WHERE sa.company_id = ?
    ORDER BY sa.id DESC
");
$stmt->execute([$cid]);
$adjustments = $stmt->fetchAll(\PDO::FETCH_ASSOC);

$draft_count = count(array_filter($adjustments, fn($a) => $a['status'] === 'draft'));

$reason_labels = [
    'damage'         => ['label' => 'Damage',          'badge' => 'bg-danger'],
    'expiry'         => ['label' => 'Expiry',          'badge' => 'bg-warning text-dark'],
    'shrinkage'      => ['label' => 'Shrinkage',       'badge' => 'bg-secondary'],
    'count_variance' => ['label' => 'Count Variance',  'badge' => 'bg-info text-dark'],
    'other'          => ['label' => 'Other',           'badge' => 'bg-dark'],
];

$page_title = 'Stock Adjustments';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">
            <i class="bi bi-sliders me-2"></i>Stock Adjustments
        </h1>
        <p class="text-muted small mb-0">
            Reason-coded adjustments for damage, expiry, shrinkage, and physical count variances.
        </p>
    </div>
    <div class="d-flex align-items-center gap-2">
        <?php if ($draft_count > 0): ?>
            <span class="badge bg-warning text-dark fs-6 px-3 py-2">
                <?= $draft_count ?> Draft<?= $draft_count !== 1 ? 's' : '' ?> Pending
            </span>
        <?php endif; ?>
        <?php if ($can_adjust): ?>
        <a href="adjustment_form.php" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>New Adjustment
        </a>
        <?php endif; ?>
    </div>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-list-check me-1"></i>All Stock Adjustments
        </h6>
    </div>
    <div class="card-body p-0">
        <?php if (empty($adjustments)): ?>
            <div class="text-center py-5 text-muted">
                <i class="bi bi-sliders display-4 d-block mb-3 text-secondary"></i>
                <h5 class="fw-semibold">No adjustments recorded yet.</h5>
                <p class="small">Create formal, reason-coded adjustments for damage, expiry, or shrinkage.</p>
                <?php if ($can_adjust): ?>
                <a href="adjustment_form.php" class="btn btn-outline-primary btn-sm mt-1">
                    <i class="bi bi-plus-lg me-1"></i>Create Adjustment
                </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover table-bordered align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Adjustment #</th>
                            <th>Date</th>
                            <th>Warehouse</th>
                            <th>Reason</th>
                            <th class="text-center">Items</th>
                            <th>Created By</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($adjustments as $adj): ?>
                            <?php $rc = $reason_labels[$adj['reason_code']] ?? ['label' => $adj['reason_code'], 'badge' => 'bg-secondary']; ?>
                            <tr>
                                <td class="fw-bold text-primary">
                                    ADJ-<?= str_pad((string)$adj['id'], 6, '0', STR_PAD_LEFT) ?>
                                </td>
                                <td><?= htmlspecialchars($adj['adjustment_date']) ?></td>
                                <td><?= htmlspecialchars($adj['warehouse_name']) ?></td>
                                <td>
                                    <span class="badge <?= e($rc['badge']) ?>">
                                        <?= htmlspecialchars($rc['label']) ?>
                                    </span>
                                </td>
                                <td class="text-center">
                                    <span class="badge bg-secondary">
                                        <?= (int)$adj['item_count'] ?> item<?= (int)$adj['item_count'] !== 1 ? 's' : '' ?>
                                    </span>
                                </td>
                                <td class="text-muted small"><?= htmlspecialchars($adj['created_by_name']) ?></td>
                                <td class="text-center">
                                    <?php if ($adj['status'] === 'draft'): ?>
                                        <span class="badge bg-warning text-dark">Draft</span>
                                    <?php else: ?>
                                        <span class="badge bg-success">Posted</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <a href="adjustment_form.php?id=<?= e($adj['id']) ?>"
                                       class="btn btn-sm btn-outline-primary">
                                        <i class="bi bi-eye me-1"></i>
                                        <?= $adj['status'] === 'draft' ? 'View / Post' : 'View' ?>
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
