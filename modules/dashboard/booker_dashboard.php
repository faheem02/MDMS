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
$cid = (int)$_SESSION['company_id'];
$user_id = (int)$_SESSION['user_id'];
$pdo = get_pdo();

// Ensure the user actually has an assignment (in case they got routed here by mistake)
$bookerAssignment = get_active_booker_assignment($user_id, $cid);

$is_booker = (!empty($_SESSION['role_name']) && strcasecmp($_SESSION['role_name'], 'Order Booker') === 0) 
          || (!user_can('invoices.edit') && empty($_SESSION['is_owner']));

// Fetch area and route names if assignment exists
$area_name = 'Unknown';
$route_name = 'N/A';
if ($bookerAssignment) {
    if (!empty($bookerAssignment['area_id'])) {
        $aStmt = $pdo->prepare("SELECT name FROM areas WHERE id = ?");
        $aStmt->execute([$bookerAssignment['area_id']]);
        $area_name = $aStmt->fetchColumn() ?: 'Unknown';
    }
    if (!empty($bookerAssignment['route_id'])) {
        $rStmt = $pdo->prepare("SELECT name FROM routes WHERE id = ?");
        $rStmt->execute([$bookerAssignment['route_id']]);
        $route_name = $rStmt->fetchColumn() ?: 'N/A';
    }
}

// Fetch sales history
$sales = [];
if ($is_booker) {
    $sStmt = $pdo->prepare("
        SELECT q.id, q.quotation_number AS doc_number, q.quotation_date AS doc_date,
               q.total_amount, q.status,
               c.name AS customer_name,
               a.name AS area_name,
               rt.name AS route_name
        FROM quotations q
        LEFT JOIN customers c ON q.customer_id = c.id
        LEFT JOIN areas a ON a.id = q.area_id
        LEFT JOIN routes rt ON rt.id = q.route_id
        WHERE q.created_by = ? AND q.company_id = ?
        ORDER BY q.id DESC
        LIMIT 50
    ");
    $sStmt->execute([$user_id, $cid]);
} else {
    $sStmt = $pdo->prepare("
        SELECT so.id, so.order_date AS doc_date, so.so_number AS doc_number, COALESCE(c.name, 'Walk-in') AS customer_name, a.name AS area_name, so.total_amount, so.status
        FROM sales_orders so
        LEFT JOIN customers c ON so.customer_id = c.id
        LEFT JOIN areas a ON c.area_id = a.id
        WHERE so.company_id = ? AND so.created_by = ?
        ORDER BY so.order_date DESC, so.id DESC
        LIMIT 50
    ");
    $sStmt->execute([$cid, $user_id]);
}
$sales = $sStmt->fetchAll();

$page_title = 'My Dashboard';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header mb-4">
    <h1 class="page-title"><i class="bi bi-person-workspace"></i> My Dashboard</h1>
</div>

<?php if (!$bookerAssignment): ?>
<div class="alert alert-warning">
    <i class="bi bi-exclamation-triangle-fill me-2"></i> You are not currently assigned to a territory. Please contact your manager.
</div>
<?php else: ?>

<div class="row g-4 mb-4">
    <!-- Assignment Card -->
    <div class="col-md-6">
        <div class="card h-100 shadow-sm">
            <div class="card-header card-header-accent fw-bold">
                <i class="bi bi-geo-alt me-1"></i> Active Territory Assignment
            </div>
            <div class="card-body">
                <h5 class="card-title text-muted mb-3">Currently Assigned Area</h5>
                <h3 class="mb-1 text-primary"><?= htmlspecialchars($area_name) ?></h3>
                <p class="text-secondary mb-0">Route/Sub-Area: <strong><?= htmlspecialchars($route_name) ?></strong></p>
                <div class="mt-3 small text-muted">
                    <i class="bi bi-clock-history"></i> Effective from: <?= date('M d, Y', strtotime($bookerAssignment['effective_from'])) ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Quick Actions Card -->
    <div class="col-md-6">
        <div class="card h-100 shadow-sm">
            <div class="card-header bg-success text-white fw-bold">
                <i class="bi bi-lightning-charge me-1"></i> Quick Actions
            </div>
            <div class="card-body d-flex flex-column gap-3 justify-content-center">
                <?php if (user_can('customers.create')): ?>
                <a href="<?= BASE_URL ?>/modules/customers/index.php?action=add" class="btn btn-outline-primary btn-lg text-start">
                    <i class="bi bi-person-plus-fill me-2"></i> Add Customer in Field
                </a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/modules/sales/quotation_new.php" class="btn btn-outline-success btn-lg text-start">
                    <i class="bi bi-file-earmark-plus-fill me-2"></i> New Quotation
                </a>
            </div>
        </div>
    </div>
</div>

<!-- Sales History -->
<div class="card shadow-sm mb-4">
    <div class="card-header bg-white fw-bold">
        <?= $is_booker ? '<i class="bi bi-file-earmark-text me-2"></i> My Quotations History (Last 50)' : '<i class="bi bi-clock-history me-2"></i> My Sales History (Last 50)' ?>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-striped align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Date</th>
                    <th><?= $is_booker ? 'QUOTE #' : 'ORDER #' ?></th>
                    <th>Customer</th>
                    <th>Area</th>
                    <th class="text-end">Total Amount</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($sales)): ?>
                <tr><td colspan="6" class="text-center text-muted py-3">No sales history found.</td></tr>
                <?php else: ?>
                    <?php foreach ($sales as $s): ?>
                    <tr>
                        <td><?= htmlspecialchars($s['doc_date']) ?></td>
                        <td>
                            <?php if ($is_booker && can_access('sales.quotations')): /* v13: no dead drilldowns */ ?>
                                <a href="<?= BASE_URL ?>/modules/sales/quotation_view.php?id=<?= e($s['id']) ?>"><?= htmlspecialchars($s['doc_number']) ?></a>
                            <?php else: ?>
                                <?= htmlspecialchars($s['doc_number']) ?>
                            <?php endif; ?>
                        </td>
                        <td class="fw-semibold"><?= htmlspecialchars($s['customer_name']) ?></td>
                        <td><?= htmlspecialchars($s['area_name'] ?? 'N/A') ?></td>
                        <td class="text-end fw-bold"><?= number_format((float)$s['total_amount'], 2) ?></td>
                        <td>
                            <?php
                            $st = $s['status'];
                            $badge = match($st) {
                                'draft' => 'secondary',
                                'confirmed' => 'primary',
                                'partially_invoiced' => 'warning',
                                'fulfilled' => 'success',
                                'cancelled' => 'danger',
                                default => 'dark'
                            };
                            ?>
                            <span class="badge bg-<?= $badge ?>"><?= ucfirst(str_replace('_', ' ', $st)) ?></span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php endif; ?>

<?php
require_once __DIR__ . '/../../layout/footer.php';
?>
