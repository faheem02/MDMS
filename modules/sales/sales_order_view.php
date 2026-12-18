<?php
/**
 * modules/sales/sales_order_view.php — View Sales Order Details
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
require_module('sales');
$cid = (int)$_SESSION['company_id'];

require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.sales_orders'); // v10: read-only history stays

$id = (int)($_GET['id'] ?? 0);
$pdo = get_pdo();

// Fetch Header
$bk = booker_scope_sql('so', $cid); // v10 0.5: territory lock
$stmt = $pdo->prepare("
    SELECT so.*, 
           q.quotation_number,
           c.name AS customer_name, c.email AS customer_email, c.phone AS customer_phone, c.address AS customer_address,
           a.name AS area_name, rt.name AS route_name, u.name AS booker_name,
           c.phone, ca.name AS customer_area, crt.name AS customer_route,
           w.name AS warehouse_name
    FROM sales_orders so
    LEFT JOIN quotations q ON q.id = so.quotation_id
    LEFT JOIN customers c ON c.id = so.customer_id AND c.company_id = so.company_id
    LEFT JOIN areas ca ON ca.id = c.area_id
    LEFT JOIN routes crt ON crt.id = c.route_id
    LEFT JOIN areas a ON a.id = so.area_id
    LEFT JOIN routes rt ON rt.id = so.route_id
    LEFT JOIN users u ON u.id = so.booker_id
    LEFT JOIN warehouses w ON w.id = so.warehouse_id
    WHERE so.id = ? AND so.company_id = ?{$bk['sql']}
");
$stmt->execute(array_merge([$id, $cid], $bk['params']));
$so = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$so) {
    flash('Sales Order not found.', 'danger');
    header('Location: sales_orders_list.php');
    exit;
}

// Fetch Items
$stmtItems = $pdo->prepare("
    SELECT 
        i.*,
        p.name AS product_name,
        p.sku AS sku,
        uom.name AS uom_name,
        buom.name AS bonus_uom_name
    FROM sales_order_items i
    LEFT JOIN products p ON i.product_id = p.id AND p.company_id = ?
    LEFT JOIN units_of_measure uom ON i.uom_id = uom.id AND uom.company_id = ?
    LEFT JOIN units_of_measure buom ON i.bonus_uom_id = buom.id AND buom.company_id = ?
    WHERE i.sales_order_id = ?
    ORDER BY i.id ASC
");
$stmtItems->execute([$cid, $cid, $cid, $id]);
$items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'View Sales Order ' . $so['so_number'];
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, $cid, 'Sales Order', $so['so_number'] . ' · ' . date('d-M-Y', strtotime((string)$so['order_date'])) . ' · ' . ucwords(str_replace('_', ' ', (string)$so['status']))); // v13.6 P3-5 print letterhead

$badge_class = 'bg-secondary';
if ($so['status'] === 'confirmed') $badge_class = 'bg-info text-dark';
if ($so['status'] === 'partially_invoiced') $badge_class = 'bg-warning text-dark';
if ($so['status'] === 'fulfilled') $badge_class = 'bg-success';
if ($so['status'] === 'cancelled') $badge_class = 'bg-danger';

$inv_link = null;
if ($so['status'] === 'fulfilled') {
    $invStmt = $pdo->prepare('SELECT id, invoice_number FROM invoices WHERE sales_order_id = ? AND company_id = ? LIMIT 1');
    $invStmt->execute([$id, $cid]);
    $inv_link = $invStmt->fetch(PDO::FETCH_ASSOC);
}
?>

<style>
    @media print {
        /* Hide sidebar, top navbar, action buttons, and footer */
        .sidebar, .main-header, .btn-group, .btn, footer, .no-print, nav, aside {
            display: none !important;
        }
        /* Ensure document takes full white page without shadows */
        body, html {
            background-color: #fff !important;
            color: #000 !important;
            width: 100% !important;
            margin: 0 !important;
            padding: 0 !important;
        }
        .card {
            border: none !important;
            box-shadow: none !important;
            background-color: #fff !important;
            color: #000 !important;
        }
        /* Fix table text visibility on paper (override dark table styles for print) */
        table, th, td, .table-dark, tr {
            background-color: #fff !important;
            color: #000 !important;
            border-color: #dee2e6 !important;
        }
        .text-light, .text-white {
            color: #000 !important;
        }
    }
</style>

<div class="container-fluid px-4 py-4">
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show shadow-sm mb-4" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><?= htmlspecialchars($_SESSION['flash_error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['flash_error']); ?>
    <?php endif; ?>

    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show shadow-sm mb-4" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_SESSION['flash_success']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
        <?php unset($_SESSION['flash_success']); ?>
    <?php endif; ?>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h3 mb-0 text-light">
                <a href="sales_orders_list.php" class="text-decoration-none text-muted me-2"><i class="bi bi-arrow-left"></i></a>
                Sales Order <?= htmlspecialchars($so['so_number']) ?>
            </h1>
            <div class="mt-1 text-muted">
                Order Date: <?= date('d-m-Y', strtotime($so['order_date'])) ?> 
                | Status: <span class="badge <?= $badge_class ?>"><?= ucfirst(str_replace('_', ' ', $so['status'])) ?></span>
                <?php
                    $ord_total = array_sum(array_map(fn($i) => (float)$i['qty'], $items));
                    $inv_total = array_sum(array_map(fn($i) => min((float)$i['invoiced_qty'], (float)$i['qty']), $items));
                    $fq = fn($v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
                ?>
                <span class="badge <?= $inv_total >= $ord_total - 0.0001 && $ord_total > 0 ? 'bg-success' : ($inv_total > 0 ? 'bg-warning text-dark' : 'bg-secondary') ?> ms-1" id="fulfillmentBadge"><?= $fq($inv_total) ?> of <?= $fq($ord_total) ?> invoiced</span>
                <?php if ($so['quotation_number']): ?>
                    | Ref: <a href="quotation_view.php?id=<?= e($so['quotation_id']) ?>" class="text-info text-decoration-none">Quotation <?= htmlspecialchars($so['quotation_number']) ?></a>
                <?php endif; ?>
                <?php if ($so['delivery_due_date']): ?>
                    | Due: <?= date('d-m-Y', strtotime($so['delivery_due_date'])) ?>
                <?php endif; ?>
            </div>
        </div>
        <div>
            <?php if ($so['status'] === 'fulfilled' && $inv_link): ?>
                <span class="badge bg-success fs-6 p-2 text-wrap text-start">
                    <i class="bi bi-check-circle me-1"></i> Invoiced: 
                    <a href="invoice_view.php?id=<?= e($inv_link['id']) ?>" class="text-white fw-bold text-decoration-underline"><?= htmlspecialchars($inv_link['invoice_number']) ?></a>
                </span>
            <?php endif; ?>
        </div>
        <div class="d-flex flex-wrap gap-2 justify-content-end">   <!-- v13.6: wraps on mobile (was btn-group) -->
            <a href="sales_orders_list.php" class="btn btn-outline-secondary fw-bold">
                <i class="bi bi-arrow-left me-1"></i> Back
            </a>
            <button onclick="window.print()" class="btn btn-outline-secondary fw-bold">
                <i class="bi bi-printer me-1"></i> Print
            </button>
            <?php if ($so['status'] === 'confirmed'): ?>
                <?php if (can_access('sales.sales_orders.create') && user_can('invoices.create')): ?>
                <form method="POST" action="so_to_invoice.php" class="d-inline m-0" onsubmit="return confirm('Convert this Sales Order to an Invoice? This will deduct warehouse stock and generate financial entries.');">
                    <input type="hidden" name="id" value="<?= e($so['id']) ?>"><?= form_nonce_field() ?>
                    <button type="submit" class="btn btn-primary fw-bold">
                    <i class="bi bi-file-earmark-text me-1"></i> Convert to Invoice
                </button>
                </form>
                <?php endif; ?>
                <?php if (can_access('sales.sales_orders.cancel')): /* v13.1 */ ?>
                <form method="POST" action="so_cancel.php" class="d-inline m-0" onsubmit="return confirm('Are you sure you want to cancel this document? This action cannot be undone.');">
                    <input type="hidden" name="id" value="<?= e($so['id']) ?>"><?= form_nonce_field() ?>
                    <button type="submit" class="btn btn-outline-danger fw-bold">
                    <i class="bi bi-x-circle me-1"></i> Cancel
                </button>
                </form>
                <?php endif; ?>
            <?php elseif ($so['status'] === 'draft'): ?>
                <?php if (can_access('sales.sales_orders.edit')): ?>
                <a href="sales_order_edit.php?id=<?= (int)$so['id'] ?>" class="btn btn-outline-primary fw-bold"><i class="bi bi-pencil me-1"></i> Edit</a>
                <?php endif; ?>
                <?php if (can_access('sales.sales_orders.action')): ?>
                <form method="POST" action="sales_order_action.php" class="d-inline m-0" onsubmit="return confirm('Confirm this Sales Order? The credit limit is checked now and the order starts counting toward the customer exposure.');">
                    <input type="hidden" name="id" value="<?= (int)$so['id'] ?>"><input type="hidden" name="action" value="confirm"><?= form_nonce_field() ?>
                    <button type="submit" class="btn btn-success fw-bold"><i class="bi bi-check2-circle me-1"></i> Confirm</button>
                </form>
                <?php endif; ?>
                <?php if (can_access('sales.sales_orders.cancel')): /* v13.1 */ ?>
                <form method="POST" action="so_cancel.php" class="d-inline m-0" onsubmit="return confirm('Are you sure you want to cancel this document? This action cannot be undone.');">
                    <input type="hidden" name="id" value="<?= e($so['id']) ?>"><?= form_nonce_field() ?>
                    <button type="submit" class="btn btn-outline-danger fw-bold">
                    <i class="bi bi-x-circle me-1"></i> Cancel
                </button>
                </form>
                <?php endif; ?>
            <?php elseif ($so['status'] === 'partially_invoiced' && can_access('sales.sales_orders.create') && user_can('invoices.create')): ?>
                <form method="POST" action="so_to_invoice.php" class="d-inline m-0" onsubmit="return confirm('Invoice the remaining quantities of this Sales Order?');">
                    <input type="hidden" name="id" value="<?= e($so['id']) ?>">
                    <button type="submit" class="btn btn-primary fw-bold"><i class="bi bi-receipt me-1"></i> Invoice Remaining</button>
                </form>
            <?php endif; ?>
            <?php if (in_array($so['status'], ['confirmed', 'partially_invoiced'], true) && can_access('sales.sales_orders.create') && user_can('invoices.create')): ?>
                <button type="button" class="btn btn-outline-primary fw-bold" data-bs-toggle="collapse" data-bs-target="#partialInvoice" aria-expanded="false" aria-controls="partialInvoice">
                    <i class="bi bi-scissors me-1"></i> Partial Invoice
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php
    $show_territory = module_active('areas_routes') && feature_flag((int)$_SESSION['company_id'], 'territory_tagging');
    $meta_col = $show_territory ? 'col-md-4' : 'col-md-6';
?>
<div class="row g-4 mb-4">
        <!-- Customer Details -->
        <div class="<?= $meta_col ?>">
            <div class="card shadow-sm border-0 h-100 bg-white">
                <div class="card-header border-secondary text-dark fw-bold">
                    <i class="bi bi-person-fill text-primary me-2"></i> Customer Details
                </div>
                <div class="card-body text-dark">
                    <?php if ($so['customer_name']): ?>
                        <h5 class="mb-1 fw-bold"><?= htmlspecialchars($so['customer_name']) ?></h5>
                        <?php if ($so['customer_email']): ?><div class="text-muted"><i class="bi bi-envelope me-1"></i> <?= htmlspecialchars($so['customer_email']) ?></div><?php endif; ?>
                        <?php if ($so['customer_address']): ?><div class="text-muted"><i class="bi bi-geo-alt me-1"></i> <?= htmlspecialchars($so['customer_address']) ?></div><?php endif; ?>
                        <div class="mt-2 text-muted small">
                            <div><i class="bi bi-telephone-fill me-1"></i> <?= htmlspecialchars($so['phone'] ?: 'N/A') ?></div>
                            <?php if ($show_territory): /* v13: territory only with areas_routes + territory_tagging */ ?>
                            <div class="mt-1"><i class="bi bi-geo-alt me-1"></i> Master Area: <span class="fw-bold text-dark"><?= htmlspecialchars($so['customer_area'] ?: 'Unassigned') ?></span></div>
                            <div><i class="bi bi-signpost-split me-1"></i> Master Route: <span class="fw-bold text-dark"><?= htmlspecialchars($so['customer_route'] ?: 'Unassigned') ?></span></div>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <span class="text-muted fst-italic">Walk-in Customer</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if ($show_territory): ?>
    <!-- Territory & Booker Snapshot -->
        <div class="col-md-4">
            <div class="card shadow-sm border-0 h-100 bg-white">
                <div class="card-header border-secondary text-dark fw-bold">
                    <i class="bi bi-geo-alt-fill text-primary me-2"></i> Territory & Booker Snapshot
                </div>
                <div class="card-body px-2 py-0">
                    <table class="table table-borderless table-sm mb-0 mt-2">
                        <tbody>
                            <tr>
                                <td class="text-muted" style="width: 40%;">Area:</td>
                                <td class="fw-bold"><?= htmlspecialchars($so['area_name'] ?? 'Unassigned') ?></td>
                            </tr>
                            <tr>
                                <td class="text-muted">Route / Sub-Area:</td>
                                <td class="fw-bold"><?= htmlspecialchars($so['route_name'] ?? 'Unassigned') ?></td>
                            </tr>
                            <tr>
                                <td class="text-muted">Booker:</td>
                                <td class="fw-bold"><?= htmlspecialchars($so['booker_name'] ?? 'Direct / Admin') ?></td>
                            </tr>
                            <?php if (!empty(feature_flag($cid, 'warehouse_multi'))): ?>
                            <tr>
                                <td class="text-muted">Warehouse:</td>
                                <td class="fw-bold"><?= htmlspecialchars($so['warehouse_name'] ?? 'Default Warehouse') ?></td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Metadata / Notes -->
        <div class="<?= $meta_col ?>">
            <div class="card shadow-sm border-0 h-100 bg-white">
                <div class="card-header border-secondary text-dark fw-bold">
                    <i class="bi bi-info-circle-fill text-primary me-2"></i> Order Metadata & Notes
                </div>
                <div class="card-body text-dark">
                    <div class="mb-2">
                        <span class="text-muted">Order Date:</span> <strong><?= date('d-m-Y', strtotime($so['order_date'])) ?></strong>
                    </div>
                    <div class="mb-2">
                        <span class="text-muted">Status:</span> <span class="badge <?= $badge_class ?>"><?= ucfirst(str_replace('_', ' ', $so['status'])) ?></span>
                    </div>
                    <?php if ($so['delivery_due_date']): ?>
                    <div class="mb-2">
                        <span class="text-muted">Due Date:</span> <strong><?= date('d-m-Y', strtotime($so['delivery_due_date'])) ?></strong>
                    </div>
                    <?php endif; ?>
                    <hr class="my-2">
                    <div class="text-muted small">Notes:</div>
                    <div class="small"><?= nl2br(htmlspecialchars($so['notes'] ?: 'No notes provided.')) ?></div>
                </div>
            </div>
        </div>
    </div>

    <?php if (in_array($so['status'], ['confirmed', 'partially_invoiced'], true) && can_access('sales.sales_orders.create') && user_can('invoices.create')): ?>
    <div class="collapse mb-4" id="partialInvoice">
        <form method="POST" action="so_to_invoice.php" class="card shadow-sm border-0 bg-white" onsubmit="return confirm('Create an invoice for the entered quantities?');">
            <input type="hidden" name="id" value="<?= e($so['id']) ?>">
            <div class="card-header border-secondary text-dark fw-bold">Partial Invoice &mdash; quantities to invoice now</div>
            <div class="card-body p-0"><div class="table-responsive"><table class="table align-middle mb-0">
                <thead><tr><th>Product</th><th class="text-center">Remaining</th><th class="text-center" style="width:160px">Invoice Now</th></tr></thead>
                <tbody>
                <?php foreach ($items as $pi): $rem = max(0, round((float)$pi['qty'] - (float)$pi['invoiced_qty'], 4)); if ($rem <= 0.0001) continue; ?>
                    <tr><td><?= e($pi['product_name'] ?? '') ?></td><td class="text-center"><?= $fq($rem) ?></td>
                    <td><input type="number" name="invoice_qty[<?= (int)$pi['id'] ?>]" class="form-control form-control-sm text-end" min="0" max="<?= $rem ?>" step="0.0001" value="<?= $rem ?>" aria-label="Quantity to invoice"></td></tr>
                <?php endforeach; ?>
                </tbody></table></div>
                <div class="p-3 small text-muted">Bonus quantity is invoiced with the final instalment of each line.</div>
            </div>
            <div class="card-footer text-end"><button type="submit" class="btn btn-primary fw-bold" id="partialInvoiceSubmit"><i class="bi bi-receipt me-1"></i> Create Invoice</button></div>
        </form>
    </div>
    <?php endif; ?>

    <div class="card shadow-sm border-0 mb-4 bg-white">
        <div class="card-header border-secondary text-dark fw-bold">Itemized Breakdown</div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0" style="min-width: 1100px;">
                    <thead>
                        <tr>
                            <th class="text-light">Product</th>
                            <th class="text-end text-light">Base Price</th>
                            <th class="text-center text-light">Ordered Qty</th>
                            <th class="text-center text-light">Bonus</th>
                            <th class="text-center text-light">Inv Progress</th>
                            <th class="text-center text-light">Disc %</th>
                            <th class="text-center text-light">Tax %</th>
                            <th class="text-end text-light">Line Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        foreach ($items as $item): 
                            $qty = (float)$item['qty'];
                            $bonus = (float)$item['bonus_qty'];
                            $price = (float)$item['unit_price'];
                            $disc_pct = (float)$item['standard_discount_percent'] + (float)$item['extra_discount_percent'];
                            $tax_pct = (float)$item['gst_percent'] + (float)$item['further_tax_percent'];
                            $line_total = (float)$item['line_total'];
                            
                            $inv_qty = (float)$item['invoiced_qty'];
                            $inv_pct = $qty > 0 ? ($inv_qty / $qty) * 100 : 0;
                            $inv_color = $inv_pct >= 100 ? 'success' : ($inv_pct > 0 ? 'warning' : 'secondary');
                        ?>
                            <tr>
                                <td class="text-light">
                                    <div class="fw-bold"><?= htmlspecialchars($item['product_name'] ?? '') ?></div>
                                    <div class="small text-muted">SKU: <?= htmlspecialchars($item['sku'] ?? '') ?> | Unit: <?= htmlspecialchars($item['uom_name'] ?? '') ?></div>
                                </td>
                                <td class="text-end"><?= number_format($price, 2) ?></td>
                                <td class="text-center text-light fw-bold"><?= number_format($qty, 2) ?></td>
                                <td class="text-center text-success fw-bold">
                                    <?= $bonus > 0 ? '+'.number_format($bonus, 2) . ' ' . htmlspecialchars($item['bonus_uom_name'] ?? '') : '-' ?>
                                </td>
                                <td class="text-center text-light">
                                    <div class="small text-muted mb-1"><?= number_format($inv_qty, 2) ?> / <?= number_format($qty, 2) ?></div>
                                    <div class="progress" style="height: 5px;">
                                        <div class="progress-bar bg-<?= $inv_color ?>" style="width: <?= min(100, $inv_pct) ?>%"></div>
                                    </div>
                                </td>
                                <td class="text-center text-light">
                                    <?= $disc_pct > 0 ? number_format($disc_pct, 1) . '%' : '-' ?>
                                </td>
                                <td class="text-center text-light">
                                    <?= $tax_pct > 0 ? number_format($tax_pct, 1) . '%' : '-' ?>
                                </td>
                                <td class="text-end fw-bold text-light">PKR <?= number_format($line_total, 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="row justify-content-end">
        <div class="col-lg-4 col-md-6">
            <div class="card shadow-sm border-0 bg-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between mb-2 text-dark">
                        <span class="text-muted">Subtotal (Gross)</span>
                        <span class="fw-bold">PKR <?= number_format((float)$so['subtotal'], 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Total Discount</span>
                        <span class="text-danger fw-bold">- PKR <?= number_format((float)$so['discount_amount'], 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-3 pb-3 border-bottom border-secondary text-dark">
                        <span class="text-muted">GST + Further Tax</span>
                        <span class="fw-bold">+ PKR <?= number_format((float)$so['tax_amount'], 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-dark">
                        <span class="h5 mb-0">Grand Total</span>
                        <span class="text-primary h5 fw-bold mb-0">PKR <?= number_format((float)$so['total_amount'], 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mt-3 pt-3 border-top border-secondary">
                        <span class="text-muted small">WHT Deduction (Reference)</span>
                        <span class="text-danger small fw-bold">- PKR <?= number_format((float)$so['wht_amount'], 2) ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
