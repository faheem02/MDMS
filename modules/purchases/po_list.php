<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('procurement');
require_once __DIR__ . '/../../includes/access_map.php';
require_access('purchases.po'); // v13 Step 2: purchase_orders flag (OFF → 403)
require_permission('purchases.po.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

// ── Whitelisted tab map (Zero-Trust: never pass raw GET to SQL) ───────────
$allowed_tabs = [
    'all'      => null,
    'draft'    => 'draft',
    'approved' => 'approved',
    'partially_received' => 'partially_received',
    'received' => 'received',
];
$raw_tab  = $_GET['tab'] ?? 'all';
$tab      = array_key_exists($raw_tab, $allowed_tabs) ? $raw_tab : 'all';
$filter   = $allowed_tabs[$tab];   // null = no status filter

// ── Build query with optional status filter ───────────────────────────────
$where_status = $filter !== null ? 'AND po.status = ?' : '';
$params       = $filter !== null ? [$cid, $filter] : [$cid];

$stmt = $pdo->prepare("
    SELECT
        po.id,
        po.po_number,
        po.po_date,
        po.status,
        po.total_amount,
        s.name  AS supplier_name,
        u.name  AS creator_name,
        GROUP_CONCAT(DISTINCT p.name ORDER BY p.name SEPARATOR ', ') AS product_names
    FROM purchase_orders po
    LEFT JOIN suppliers  s   ON s.id  = po.supplier_id AND s.company_id = po.company_id
    LEFT JOIN users      u   ON u.id  = po.created_by
    LEFT JOIN purchase_order_items poi ON poi.po_id = po.id
    LEFT JOIN products   p   ON p.id  = poi.product_id
    WHERE po.company_id = ? $where_status
    GROUP BY po.id
    ORDER BY po.po_date DESC, po.id DESC
");
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ── Tab counts for badges ─────────────────────────────────────────────────
$counts_stmt = $pdo->prepare("
    SELECT status, COUNT(*) AS cnt
    FROM purchase_orders
    WHERE company_id = ?
    GROUP BY status
");
$counts_stmt->execute([$cid]);
$raw_counts = $counts_stmt->fetchAll(PDO::FETCH_ASSOC);
$counts = ['draft' => 0, 'approved' => 0, 'partially_received' => 0, 'received' => 0];
$total_count = 0;
foreach ($raw_counts as $row) {
    $counts[$row['status']] = (int)$row['cnt'];
    $total_count += (int)$row['cnt'];
}

$page_title = 'Purchase Orders';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
?>
<div class="container-fluid py-4">
    <?php require_once __DIR__ . '/../../layout/flash.php'; ?>

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="mb-0">Purchase Orders</h2>
        <?php if (user_can('purchases.po.create')): ?>
            <a href="po_new.php" class="btn btn-primary">
                <i class="bi bi-plus-lg me-1"></i> Create Purchase Order
            </a>
        <?php endif; ?>
    </div>

    <!-- Status Tabs -->
    <ul class="nav nav-tabs mb-3" id="poTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <a class="nav-link <?= $tab === 'all' ? 'active' : '' ?>"
               href="?tab=all" role="tab">
                All <span class="badge bg-secondary ms-1"><?= $total_count ?></span>
            </a>
        </li>
        <li class="nav-item" role="presentation">
            <a class="nav-link <?= $tab === 'draft' ? 'active' : '' ?>"
               href="?tab=draft" role="tab">
                Pending <span class="badge bg-secondary ms-1"><?= e($counts['draft']) ?></span>
            </a>
        </li>
        <li class="nav-item" role="presentation">
            <a class="nav-link <?= $tab === 'approved' ? 'active' : '' ?>"
               href="?tab=approved" role="tab">
                Approved <span class="badge bg-warning text-dark ms-1"><?= e($counts['approved']) ?></span>
            </a>
        </li>
        <li class="nav-item" role="presentation">
            <a class="nav-link <?= $tab === 'partially_received' ? 'active' : '' ?>"
               href="?tab=partially_received" role="tab">
                Partially Received <span class="badge bg-info ms-1"><?= e($counts['partially_received']) ?></span>
            </a>
        </li>
        <li class="nav-item" role="presentation">
            <a class="nav-link <?= $tab === 'received' ? 'active' : '' ?>"
               href="?tab=received" role="tab">
                Received <span class="badge bg-success ms-1"><?= e($counts['received']) ?></span>
            </a>
        </li>
    </ul>

    <div class="card shadow-sm">
        <div class="card-body p-0">
            <?php if (empty($orders)): ?>
                <div class="p-4 text-center text-muted">
                    <i class="bi bi-inbox fs-2 d-block mb-2"></i>
                    <p class="mb-0">No purchase orders found for this filter.</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover table-striped mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>PO #</th>
                                <th>Date</th>
                                <th>Supplier</th>
                                <th style="max-width:220px">Products</th>
                                <th class="text-end">Total (PKR)</th>
                                <th>Status</th>
                                <th>Created By</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($orders as $po): ?>
                                <tr>
                                    <td class="fw-semibold"><?= htmlspecialchars($po['po_number'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($po['po_date'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($po['supplier_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <?php $pnames = htmlspecialchars($po['product_names'] ?? '-', ENT_QUOTES, 'UTF-8'); ?>
                                        <span class="d-inline-block text-truncate" style="max-width:200px" title="<?= $pnames ?>">
                                            <?= $pnames ?>
                                        </span>
                                    </td>
                                    <td class="text-end"><?= number_format((float)($po['total_amount'] ?? 0), 2) ?></td>
                                    <td>
                                        <?php if ($po['status'] === 'draft'): ?>
                                            <span class="badge bg-secondary">Draft</span>
                                        <?php elseif ($po['status'] === 'approved'): ?>
                                            <span class="badge bg-warning text-dark">Approved</span>
                                        <?php elseif ($po['status'] === 'partially_received'): ?>
                                            <span class="badge bg-info">Partially Received</span>
                                        <?php elseif ($po['status'] === 'received'): ?>
                                            <span class="badge bg-success">Received</span>
                                        <?php else: ?>
                                            <span class="badge bg-dark"><?= htmlspecialchars($po['status'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($po['creator_name'] ?? 'System', ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="text-end">
                                        <a href="po_view.php?id=<?= (int)$po['id'] ?>" class="btn btn-sm btn-outline-secondary" title="View PO">
                                            <i class="bi bi-eye"></i>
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
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
