<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/module_gate.php';

require_login();
require_module('roles_permissions'); // v13 T2-06: staff pages follow the Roles & Permissions module
if (empty($_SESSION['is_owner'])) {
    require_permission('users.view');
}

$user_id = (int)($_GET['id'] ?? 0);
$cid = (int)$_SESSION['company_id'];

if ($user_id <= 0) {$_SESSION['error'] = 'Invalid staff profile.';
    header('Location: management.php');
    exit;
}

$pdo = get_pdo();

// 1. Fetch User Profile, Role, and Active Territory
$stmt =$pdo->prepare('
    SELECT u.id, u.name, u.email, u.is_active, r.name AS role_name,
           a.name AS area_name, rt.name AS route_name
    FROM users u
    LEFT JOIN user_roles ur ON ur.user_id = u.id
    LEFT JOIN roles r ON ur.role_id = r.id
    LEFT JOIN booker_assignments ba ON ba.user_id = u.id AND ba.active_lock = 1
    LEFT JOIN areas a ON ba.area_id = a.id
    LEFT JOIN routes rt ON ba.route_id = rt.id
    WHERE u.id = ? AND u.company_id = ?
');
$stmt->execute([$user_id,$cid]);
$profile =$stmt->fetch();

if (!$profile) {$_SESSION['error'] = 'Staff member not found.';
    header('Location: management.php');
    exit;
}

$is_booker = (strcasecmp((string)($profile['role_name'] ?? ''), 'Order Booker') === 0);

// 2. Fetch Quotations created specifically by this user with customer names
$q_stmt =$pdo->prepare('
    SELECT q.id, q.quotation_number, q.quotation_date, q.status, q.total_amount,
           c.name AS customer_name
    FROM quotations q
    LEFT JOIN customers c ON q.customer_id = c.id
    WHERE q.created_by = ? AND q.company_id = ?
    ORDER BY q.id DESC
');
$q_stmt->execute([$user_id,$cid]);
$quotations =$q_stmt->fetchAll();

// Calculate total value
$total_quote_value = 0.0;
foreach ($quotations as$q) {
    $total_quote_value += (float)$q['total_amount'];
}

// 3. Fetch Invoices ONLY if NOT an Order Booker
$invoices = [];
if (!$is_booker) {
    $i_stmt =$pdo->prepare('
        SELECT i.id, i.invoice_number, i.invoice_date, i.status, i.total_amount,
               c.name AS customer_name
        FROM invoices i
        LEFT JOIN customers c ON i.customer_id = c.id
        WHERE i.created_by = ? AND i.company_id = ?
        ORDER BY i.id DESC
    ');
    $i_stmt->execute([$user_id,$cid]);
    $invoices =$i_stmt->fetchAll();
}

$page_title = 'Staff Profile: ' . htmlspecialchars($profile['name']);
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><?= htmlspecialchars($profile['name']) ?></h4>
            <p class="text-muted mb-0">
                <span class="badge bg-secondary me-1"><?= htmlspecialchars($profile['role_name'] ?? 'No Role') ?></span>
                <?= htmlspecialchars($profile['email']) ?>
            </p>
        </div>
        <a href="management.php" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i> Back to Roster
        </a>
    </div>

    <div class="row g-4">
        <!-- Sidebar KPI & Territory -->
        <div class="col-lg-4">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <h6 class="card-title fw-bold border-bottom pb-2 mb-3">Active Territory Assignment</h6>
                    <p class="mb-2"><strong>Area:</strong> <?= $profile['area_name'] ? htmlspecialchars($profile['area_name']) : '<span class="badge bg-light text-muted">Unassigned</span>' ?></p>
                    <p class="mb-0"><strong>Route:</strong> <?= $profile['route_name'] ? htmlspecialchars($profile['route_name']) : '<span class="badge bg-light text-muted">Unassigned</span>' ?></p>
                </div>
            </div>

            <div class="card shadow-sm mb-3 state-neutral">
                <div class="card-body text-center py-4">
                    <h6 class="text-uppercase text-muted mb-1">Lifetime Drafted Quotes</h6>
                    <h2 class="mb-0 fw-bold"><?= count($quotations) ?></h2>
                </div>
            </div>

            <div class="card shadow-sm">
                <div class="card-body text-center py-4">
                    <h6 class="text-uppercase text-muted mb-1">Total Quotation Value</h6>
                    <h2 class="mb-0 fw-bold">PKR <?= number_format($total_quote_value, 2) ?></h2>
                </div>
            </div>
        </div>

        <!-- Quotations Table -->
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white border-bottom py-3">
                    <h6 class="fw-bold mb-0">
                        <i class="bi bi-file-earmark-text text-primary me-2"></i>
                        Quotations Booked by <?= htmlspecialchars($profile['name']) ?>
                    </h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 500px; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>Date</th>
                                    <th>Quote #</th>
                                    <th>Customer</th>
                                    <th>Status</th>
                                    <th class="text-end">Value (PKR)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($quotations)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No quotations drafted by this staff member.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($quotations as$q): ?>
                                    <tr>
                                        <td><?= date('M d, Y', strtotime($q['quotation_date'])) ?></td>
                                        <td>
                                            <?php if (can_access('sales.quotations')): ?>
                                            <a href="<?= BASE_URL ?>/modules/sales/quotation_view.php?id=<?= e($q['id']) ?>" class="text-decoration-none fw-bold">
                                                <?= htmlspecialchars($q['quotation_number']) ?>
                                            </a>
                                            <?php else: ?><span class="fw-bold"><?= htmlspecialchars($q['quotation_number']) ?></span><?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($q['customer_name'] ?? 'Walk-in / None') ?></td>
                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($q['status']) ?></span></td>
                                        <td class="text-end fw-bold"><?= number_format((float)$q['total_amount'], 2) ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <?php if (!$is_booker && !empty($invoices)): ?>
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white border-bottom py-3">
                    <h6 class="fw-bold mb-0"><i class="bi bi-receipt text-success me-2"></i>Direct Sales Invoices</h6>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th>Date</th>
                                    <th>Invoice #</th>
                                    <th>Customer</th>
                                    <th>Status</th>
                                    <th class="text-end">Value (PKR)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($invoices as$inv): ?>
                                <tr>
                                    <td><?= date('M d, Y', strtotime($inv['invoice_date'])) ?></td>
                                    <td>
                                        <a href="<?= BASE_URL ?>/modules/sales/invoice_view.php?id=<?= e($inv['id']) ?>" class="text-decoration-none fw-bold">
                                            <?= htmlspecialchars($inv['invoice_number']) ?>
                                        </a>
                                    </td>
                                    <td><?= htmlspecialchars($inv['customer_name'] ?? 'Walk-in / None') ?></td>
                                    <td><span class="badge bg-success"><?= htmlspecialchars($inv['status']) ?></span></td>
                                    <td class="text-end fw-bold"><?= number_format((float)$inv['total_amount'], 2) ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
