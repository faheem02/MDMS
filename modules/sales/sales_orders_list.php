<?php
/**
 * modules/sales/sales_orders_list.php — List Sales Orders
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.sales_orders');
require_module('sales');
// v13 Step 6: view rule (invoices.view | invoices.edit) lives in access_map — same as the sidebar
$cid = (int)$_SESSION['company_id'];


$pdo = get_pdo();

// Active / History Tab
$tab = in_array($_GET['tab'] ?? '', ['active', 'history']) ? $_GET['tab'] : 'active';

// Status Filter (within tab)
$status_filter = $_GET['status'] ?? '';
$where = 'so.company_id = ?';
$params = [$cid];

// Apply tab constraint
if ($tab === 'active') {
    $where .= " AND so.status IN ('draft', 'confirmed', 'partially_invoiced')";
} else {
    $where .= " AND so.status IN ('fulfilled', 'invoiced', 'cancelled')";   // v13.6: reserved 'invoiced' alias is closed
}

// Additional per-tab status sub-filter
if ($status_filter) {
    $where .= ' AND so.status = ?';
    $params[] = $status_filter;
}

// Fetch Sales Orders
$bk = booker_scope_sql('so', $cid); // v10 0.5
$where .= $bk['sql'];
$params = array_merge($params, $bk['params']);
$stmt = $pdo->prepare("
    SELECT so.id, so.so_number, so.order_date, so.delivery_due_date, so.status, so.total_amount,
           q.quotation_number,
           c.name AS customer_name
    FROM sales_orders so
    LEFT JOIN quotations q ON q.id = so.quotation_id
    LEFT JOIN customers c ON c.id = so.customer_id AND c.company_id = so.company_id
    WHERE $where
    ORDER BY so.id DESC
");
$stmt->execute($params);
$sales_orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Sales Orders';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="container-fluid px-4 py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0 text-dark fw-bold"><i class="bi bi-cart-check me-2"></i>Sales Orders</h1>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <div class="btn-group me-2" role="group">
                <a href="sales_orders_list.php?tab=active" class="btn btn-<?= ($tab === 'active') ? 'primary' : 'outline-primary' ?> fw-bold">
                    <i class="bi bi-lightning me-1"></i>Active
                </a>
                <a href="sales_orders_list.php?tab=history" class="btn btn-<?= ($tab === 'history') ? 'primary' : 'outline-primary' ?> fw-bold">
                    <i class="bi bi-clock-history me-1"></i>History
                </a>
            </div>
            <?php if (can_access('sales.quotations')): /* v13: no dead link when Quotations are OFF */ ?>
            <a href="quotations_list.php" class="btn btn-outline-secondary fw-bold">
                <i class="bi bi-file-earmark-text me-1"></i> View Quotations
            </a>
            <?php endif; ?>
            <?php if (can_access('sales.sales_orders.create')): ?>
            <a href="sales_order_new.php" class="btn btn-primary fw-bold">
                <i class="bi bi-plus-lg me-1"></i> New Sales Order
            </a>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header border-secondary d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><?= $tab === 'history' ? 'Sales Order History' : 'Active Sales Orders' ?></h5>
            <form method="GET" class="d-flex gap-2">
                <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
                <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Statuses</option>
                    <?php if ($tab === 'active'): ?>
                    <option value="draft" <?= $status_filter === 'draft' ? 'selected' : '' ?>>Draft</option>
                    <option value="confirmed" <?= $status_filter === 'confirmed' ? 'selected' : '' ?>>Confirmed</option>
                    <option value="partially_invoiced" <?= $status_filter === 'partially_invoiced' ? 'selected' : '' ?>>Partially Invoiced</option>
                    <?php else: ?>
                    <option value="fulfilled" <?= $status_filter === 'fulfilled' ? 'selected' : '' ?>>Fulfilled</option>
                    <option value="cancelled" <?= $status_filter === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                    <?php endif; ?>
                </select>
            </form>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>SO #</th>
                            <th>Order Date</th>
                            <th>Delivery Due</th>
                            <th>Quotation Ref</th>
                            <th>Customer</th>
                            <th class="text-end">Total Amount</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($sales_orders)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-4 text-muted">No sales orders found.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($sales_orders as $so): ?>
                                <tr>
                                    <td class="fw-bold"><?= htmlspecialchars($so['so_number']) ?></td>
                                    <td><?= htmlspecialchars(date('d-m-Y', strtotime($so['order_date']))) ?></td>
                                    <td><?= $so['delivery_due_date'] ? htmlspecialchars(date('d-m-Y', strtotime($so['delivery_due_date']))) : '<span class="text-muted">N/A</span>' ?></td>
                                    <td>
                                        <?php if ($so['quotation_number']): ?>
                                            <span class="badge bg-secondary"><?= htmlspecialchars($so['quotation_number']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($so['customer_name'] ?? 'Walk-in') ?></td>
                                    <td class="text-end fw-bold">PKR <?= number_format((float)$so['total_amount'], 2) ?></td>
                                    <td>
                                        <?php 
                                            $badge_class = 'bg-secondary';
                                            if ($so['status'] === 'confirmed') $badge_class = 'bg-info text-dark';
                                            if ($so['status'] === 'partially_invoiced') $badge_class = 'bg-warning text-dark';
                                            if ($so['status'] === 'fulfilled') $badge_class = 'bg-success';
                                            if ($so['status'] === 'cancelled') $badge_class = 'bg-danger';
                                        ?>
                                        <span class="badge <?= $badge_class ?>"><?= ucfirst(str_replace('_', ' ', $so['status'])) ?></span>
                                    </td>
                                    <td class="text-end">
                                        <a href="sales_order_view.php?id=<?= e($so['id']) ?>" class="btn btn-sm btn-outline-secondary">
                                            <i class="bi bi-eye"></i> View
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
