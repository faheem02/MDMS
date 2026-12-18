<?php
/**
 * modules/sales/quotations_list.php — List Quotations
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
require_access('sales.quotations');
require_module('sales');
$cid = (int)$_SESSION['company_id'];

// Gate via feature flag (Tier 2 functionality)

$pdo = get_pdo();

// Status Filter
$status_filter = $_GET['status'] ?? '';
$where = 'q.company_id = ?';
$params = [$cid];

$is_booker = (!empty($_SESSION['role_name']) && strcasecmp($_SESSION['role_name'], 'Order Booker') === 0) 
          || (!user_can('invoices.edit') && empty($_SESSION['is_owner']));

if ($is_booker) {
    $where .= ' AND q.created_by = ?';
    $params[] = (int)$_SESSION['user_id'];
}

if ($status_filter) {
    $where .= ' AND q.status = ?';
    $params[] = $status_filter;
}

// Fetch Quotations
$bk = booker_scope_sql('q', $cid); // v10 0.5
$where .= $bk['sql'];
$params = array_merge($params, $bk['params']);
$stmt = $pdo->prepare("
    SELECT q.id, q.quotation_number, q.quotation_date, q.expiry_date, q.status, q.total_amount,
           c.name AS customer_name
    FROM quotations q
    LEFT JOIN customers c ON c.id = q.customer_id AND c.company_id = q.company_id
    WHERE $where
    ORDER BY q.quotation_date DESC, q.id DESC
");
$stmt->execute($params);
$quotations = $stmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Quotations';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="container-fluid px-4 py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0 text-dark fw-bold"><i class="bi bi-file-earmark-text me-2"></i>Quotations</h1>
        <?php if (can_access('sales.quotations.create')): ?>
        <a href="quotation_new.php" class="btn btn-primary fw-bold">
            <i class="bi bi-plus-lg me-1"></i> New Quotation
        </a>
        <?php endif; ?>
    </div>

    <div class="card">
        <div class="card-header border-secondary d-flex justify-content-between align-items-center">
            <h5 class="mb-0">All Quotations</h5>
            <form method="GET" class="d-flex gap-2">
                <select name="status" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All Statuses</option>
                    <option value="draft" <?= $status_filter === 'draft' ? 'selected' : '' ?>>Draft</option>
                    <option value="sent" <?= $status_filter === 'sent' ? 'selected' : '' ?>>Sent</option>
                    <option value="accepted" <?= $status_filter === 'accepted' ? 'selected' : '' ?>>Accepted</option>
                    <option value="rejected" <?= $status_filter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    <option value="expired" <?= $status_filter === 'expired' ? 'selected' : '' ?>>Expired</option>
                    <option value="converted" <?= $status_filter === 'converted' ? 'selected' : '' ?>>Converted</option>
                </select>
            </form>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Quotation #</th>
                            <th>Date</th>
                            <th>Expiry Date</th>
                            <th>Customer</th>
                            <th class="text-end">Total Amount</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($quotations)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4 text-muted">No quotations found.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($quotations as $q): ?>
                                <tr>
                                    <td class="fw-bold"><?= htmlspecialchars($q['quotation_number']) ?></td>
                                    <td><?= htmlspecialchars(date('d-m-Y', strtotime($q['quotation_date']))) ?></td>
                                    <td><?= $q['expiry_date'] ? htmlspecialchars(date('d-m-Y', strtotime($q['expiry_date']))) : '<span class="text-muted">N/A</span>' ?></td>
                                    <td><?= htmlspecialchars($q['customer_name'] ?? 'Walk-in') ?></td>
                                    <td class="text-end fw-bold">PKR <?= number_format((float)$q['total_amount'], 2) ?></td>
                                    <td>
                                        <?php 
                                            $badge_class = 'bg-secondary';
                                            if ($q['status'] === 'draft') $badge_class = 'bg-secondary';
                                            if ($q['status'] === 'sent') $badge_class = 'bg-info text-dark';
                                            if ($q['status'] === 'accepted') $badge_class = 'bg-success';
                                            if ($q['status'] === 'rejected') $badge_class = 'bg-danger';
                                            if ($q['status'] === 'expired') $badge_class = 'bg-warning text-dark';
                                            if ($q['status'] === 'converted') $badge_class = 'bg-primary';
                                            // v13.6 P3-12: display-only expiry badge on GET (persisted on POST)
                                            if (in_array($q['status'], ['draft', 'sent', 'accepted'], true) && !empty($q['expiry_date']) && (string)$q['expiry_date'] < date('Y-m-d')) {
                                                $badge_class = 'bg-warning text-dark'; $q['status'] = 'expired';
                                            }
                                        ?>
                                        <span class="badge <?= $badge_class ?>"><?= e(ucfirst((string)$q['status'])) ?></span>
                                    </td>
                                    <td class="text-end">
                                        <a href="quotation_view.php?id=<?= e($q['id']) ?>" class="btn btn-sm btn-outline-secondary">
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
