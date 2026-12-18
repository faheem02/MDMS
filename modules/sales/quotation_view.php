<?php
/**
 * modules/sales/quotation_view.php — View Quotation Details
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
require_access('sales.quotations'); // v10: read-only history stays

$id = (int)($_GET['id'] ?? 0);
$pdo = get_pdo();

// Fetch Header
$bk = booker_scope_sql('q', $cid); // v10 0.5: territory lock
$stmt = $pdo->prepare("
    SELECT q.*, c.name AS customer_name, c.email AS customer_email, c.phone AS customer_phone, c.address AS customer_address,
           a.name AS area_name, rt.name AS route_name, u.name AS booker_name,
           c.phone, ca.name AS customer_area, crt.name AS customer_route
    FROM quotations q
    LEFT JOIN customers c ON c.id = q.customer_id AND c.company_id = q.company_id
    LEFT JOIN areas ca ON ca.id = c.area_id
    LEFT JOIN routes crt ON crt.id = c.route_id
    LEFT JOIN areas a ON a.id = q.area_id
    LEFT JOIN routes rt ON rt.id = q.route_id
    LEFT JOIN users u ON u.id = q.booker_id
    WHERE q.id = ? AND q.company_id = ?{$bk['sql']}
");
$stmt->execute(array_merge([$id, $cid], $bk['params']));
$quotation = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$quotation) {
    flash('Quotation not found.', 'danger');
    header('Location: quotations_list.php');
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
    FROM quotation_items i
    LEFT JOIN products p ON i.product_id = p.id AND p.company_id = ?
    LEFT JOIN units_of_measure uom ON i.uom_id = uom.id AND uom.company_id = ?
    LEFT JOIN units_of_measure buom ON i.bonus_uom_id = buom.id AND buom.company_id = ?
    WHERE i.quotation_id = ?
    ORDER BY i.id ASC
");
$stmtItems->execute([$cid, $cid, $cid, $id]);
$items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'View Quotation ' . $quotation['quotation_number'];
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, $cid, 'Quotation', $quotation['quotation_number'] . ' · ' . date('d-M-Y', strtotime((string)$quotation['quotation_date'])) . (!empty($quotation['expiry_date']) ? ' · valid until ' . date('d-M-Y', strtotime((string)$quotation['expiry_date'])) : '')); // v13.6 P3-5 print letterhead

$badge_class = 'bg-secondary';
if ($quotation['status'] === 'sent') $badge_class = 'bg-info text-dark';
if ($quotation['status'] === 'accepted') $badge_class = 'bg-success';
if ($quotation['status'] === 'rejected') $badge_class = 'bg-danger';
if ($quotation['status'] === 'expired') $badge_class = 'bg-warning text-dark';
if ($quotation['status'] === 'converted') $badge_class = 'bg-primary';

// v13.6 P3-12: GET is display-only — a past-dated open quotation shows an Expired badge; the status is
// persisted only by a POST (Mark Expired, or any conversion / lifecycle action).
$db_status  = (string)$quotation['status'];
$is_expired = !empty($quotation['expiry_date']) && (string)$quotation['expiry_date'] < date('Y-m-d');
if ($is_expired && in_array($db_status, ['draft', 'sent', 'accepted'], true)) {
    $badge_class = 'bg-warning text-dark';
    $quotation['status'] = 'expired';
}

$so_link = null;
if ($quotation['status'] === 'converted') {
    $soStmt = $pdo->prepare('SELECT id, so_number FROM sales_orders WHERE quotation_id = ? AND company_id = ? LIMIT 1');
    $soStmt->execute([$id, $cid]);
    $so_link = $soStmt->fetch(PDO::FETCH_ASSOC);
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
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <div>
            <h1 class="h3 mb-0 text-light">
                <a href="quotations_list.php" class="text-decoration-none text-muted me-2"><i class="bi bi-arrow-left"></i></a>
                Quotation <?= htmlspecialchars($quotation['quotation_number']) ?>
            </h1>
            <div class="mt-1 text-muted">
                Created on <?= date('d-m-Y', strtotime($quotation['quotation_date'])) ?> 
                | Status: <span class="badge <?= $badge_class ?>"><?= e(ucfirst((string)$quotation['status'])) ?></span>
                <?php if ($quotation['expiry_date']): ?>
                    | Expires: <?= date('d-m-Y', strtotime($quotation['expiry_date'])) ?>
                    <?php if ($is_expired) echo ' <span class="text-danger fw-bold">(Expired)</span>'; ?>
                <?php endif; ?>
            </div>
        </div>
        <div>
            <?php if ($quotation['status'] === 'converted' && $so_link): ?>
                <span class="badge bg-primary fs-6 p-2 text-wrap text-start">
                    <i class="bi bi-check-circle me-1"></i> Converted to Sales Order: 
                    <a href="sales_order_view.php?id=<?= e($so_link['id']) ?>" class="text-white fw-bold text-decoration-underline"><?= htmlspecialchars($so_link['so_number']) ?></a>
                </span>
            <?php endif; ?>
        </div>
        <div class="d-flex flex-wrap gap-2 justify-content-end">   <!-- v13.6: wraps on mobile (was btn-group) -->
            <a href="quotations_list.php" class="btn btn-outline-secondary fw-bold">
                <i class="bi bi-arrow-left me-1"></i> Back
            </a>
            <button onclick="window.print()" class="btn btn-outline-secondary fw-bold">
                <i class="bi bi-printer me-1"></i> Print
            </button>
            <?php if (in_array($db_status, ['draft', 'sent']) && !$is_expired && can_access('sales.quotations.edit')): ?>
                <a href="quotation_edit.php?id=<?= (int)$id ?>" class="btn btn-outline-primary fw-bold"><i class="bi bi-pencil me-1"></i> Edit</a>
            <?php endif; ?>
            <?php if (can_access('sales.quotations.action')):
                $qa = [];
                if ($is_expired && in_array($db_status, ['draft', 'sent', 'accepted'], true)) { $qa['mark_expired'] = ['Mark Expired', 'btn-warning', 'bi-hourglass-bottom']; }
                elseif ($db_status === 'draft') { $qa['mark_sent'] = ['Mark Sent', 'btn-outline-info', 'bi-send']; }
                if (!$is_expired && in_array($db_status, ['draft', 'sent'], true)) { $qa['mark_accepted'] = ['Mark Accepted', 'btn-outline-success', 'bi-hand-thumbs-up']; }
                if (in_array($db_status, ['draft', 'sent', 'accepted'], true)) { $qa['mark_rejected'] = ['Mark Rejected', 'btn-outline-danger', 'bi-hand-thumbs-down']; }
                foreach ($qa as $act => [$lbl, $cls, $ico]): ?>
                <form method="POST" action="quotation_action.php" class="d-inline m-0">
                    <input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="<?= $act ?>"><?= form_nonce_field() ?>
                    <button type="submit" class="btn <?= $cls ?> fw-bold"><i class="bi <?= $ico ?> me-1"></i> <?= $lbl ?></button>
                </form>
            <?php endforeach; endif; ?>
            <?php if (in_array($quotation['status'], ['draft', 'sent', 'accepted'])): ?>
                <?php if (can_access('sales.quotation_to_so')): ?>
                <form method="POST" action="quotation_to_so.php" class="d-inline m-0" onsubmit="return confirm('Convert this Quotation to a draft Sales Order? This action cannot be undone.');">
                    <input type="hidden" name="id" value="<?= e($id) ?>"><?= form_nonce_field() ?>
                    <button type="submit" class="btn btn-success fw-bold">
                    <i class="bi bi-cart-check me-1"></i> Convert to Sales Order
                </button>
                </form>
                <?php endif; ?>
                <?php if (can_access('sales.quotations.cancel')): /* v13.1 */ ?>
                <form method="POST" action="quotation_cancel.php" class="d-inline m-0" onsubmit="return confirm('Are you sure you want to cancel this document? This action cannot be undone.');">
                    <input type="hidden" name="id" value="<?= e($id) ?>">
                    <button type="submit" class="btn btn-outline-danger fw-bold">
                    <i class="bi bi-x-circle me-1"></i> Cancel
                </button>
                </form>
                <?php endif; ?>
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
                    <?php if ($quotation['customer_name']): ?>
                        <h5 class="mb-1 fw-bold"><?= htmlspecialchars($quotation['customer_name']) ?></h5>
                        <?php if ($quotation['customer_email']): ?><div class="text-muted"><i class="bi bi-envelope me-1"></i> <?= htmlspecialchars($quotation['customer_email']) ?></div><?php endif; ?>
                        <?php if ($quotation['customer_address']): ?><div class="text-muted"><i class="bi bi-geo-alt me-1"></i> <?= htmlspecialchars($quotation['customer_address']) ?></div><?php endif; ?>
                        <div class="mt-2 text-muted small">
                            <div><i class="bi bi-telephone-fill me-1"></i> <?= htmlspecialchars($quotation['phone'] ?: 'N/A') ?></div>
                            <?php if ($show_territory): /* v13: territory only with areas_routes + territory_tagging */ ?>
                            <div class="mt-1"><i class="bi bi-geo-alt me-1"></i> Master Area: <span class="fw-bold text-dark"><?= htmlspecialchars($quotation['customer_area'] ?: 'Unassigned') ?></span></div>
                            <div><i class="bi bi-signpost-split me-1"></i> Master Route: <span class="fw-bold text-dark"><?= htmlspecialchars($quotation['customer_route'] ?: 'Unassigned') ?></span></div>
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
                                <td class="fw-bold"><?= htmlspecialchars($quotation['area_name'] ?? 'Unassigned') ?></td>
                            </tr>
                            <tr>
                                <td class="text-muted">Route / Sub-Area:</td>
                                <td class="fw-bold"><?= htmlspecialchars($quotation['route_name'] ?? 'Unassigned') ?></td>
                            </tr>
                            <tr>
                                <td class="text-muted">Booker:</td>
                                <td class="fw-bold"><?= htmlspecialchars($quotation['booker_name'] ?? 'Direct / Admin') ?></td>
                            </tr>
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
                        <span class="text-muted">Date:</span> <strong><?= date('d-m-Y', strtotime($quotation['quotation_date'])) ?></strong>
                    </div>
                    <div class="mb-2">
                        <span class="text-muted">Status:</span> <span class="badge <?= $badge_class ?>"><?= e(ucfirst((string)$quotation['status'])) ?></span>
                    </div>
                    <?php if ($quotation['expiry_date']): ?>
                    <div class="mb-2">
                        <span class="text-muted">Expires:</span> <strong><?= date('d-m-Y', strtotime($quotation['expiry_date'])) ?></strong>
                        <?php if ($is_expired) echo ' <span class="text-danger fw-bold">(Expired)</span>'; ?>
                    </div>
                    <?php endif; ?>
                    <hr class="my-2">
                    <div class="text-muted small">Notes:</div>
                    <div class="small"><?= nl2br(htmlspecialchars($quotation['notes'] ?: 'No notes provided.')) ?></div>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm border-0 mb-4 bg-white">
        <div class="card-header border-secondary text-dark fw-bold">Itemized Breakdown</div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0" style="min-width: 1000px;">
                    <thead>
                        <tr>
                            <th class="text-light">Product</th>
                            <th class="text-end text-light">Base Price</th>
                            <th class="text-center text-light">Base Qty</th>
                            <th class="text-center text-light">Bonus</th>
                            <th class="text-end text-light">Gross</th>
                            <th class="text-center text-light">Disc %</th>
                            <th class="text-center text-light">Tax %</th>
                            <th class="text-end text-light">Net Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $total_gross = 0; $total_disc = 0; $total_tax = 0; $total_net = 0; $total_wht = 0;
                        foreach ($items as $item): 
                            $qty = (float)$item['qty'];
                            $bonus = (float)$item['bonus_qty'];
                            $price = (float)$item['unit_price'];
                            $gross = $qty * $price;
                            $disc_pct = (float)$item['standard_discount_percent'] + (float)$item['extra_discount_percent'];
                            $disc_amt = $gross * ($disc_pct / 100);
                            $net_gross = $gross - $disc_amt;
                            $tax_pct = (float)$item['gst_percent'] + (float)$item['further_tax_percent'];
                            $tax_amt = $net_gross * ($tax_pct / 100);
                            $line_total = $net_gross + $tax_amt;
                            $wht_amt = $line_total * ((float)$item['wht_percent'] / 100);

                            $total_gross += $gross;
                            $total_disc += $disc_amt;
                            $total_tax += $tax_amt;
                            $total_net += $line_total;
                            $total_wht += $wht_amt;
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
                                <td class="text-end"><?= number_format($gross, 2) ?></td>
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
                        <span class="fw-bold">PKR <?= number_format($total_gross, 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span class="text-muted">Total Discount</span>
                        <span class="text-danger fw-bold">- PKR <?= number_format($total_disc, 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-3 pb-3 border-bottom border-secondary text-dark">
                        <span class="text-muted">GST + Further Tax</span>
                        <span class="fw-bold">+ PKR <?= number_format($total_tax, 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mb-2 text-dark">
                        <span class="h5 mb-0">Grand Total</span>
                        <span class="text-primary h5 fw-bold mb-0">PKR <?= number_format($total_net, 2) ?></span>
                    </div>
                    <div class="d-flex justify-content-between mt-3 pt-3 border-top border-secondary">
                        <span class="text-muted small">WHT Deduction (Reference)</span>
                        <span class="text-danger small fw-bold">- PKR <?= number_format($total_wht, 2) ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
