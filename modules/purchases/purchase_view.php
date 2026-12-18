<?php
/**
 * modules/purchases/purchase_view.php — Purchase Detail View
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_module('customers_suppliers');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    header('Location: index.php');
    exit;
}

// 1. Fetch Header (Tenant Isolated)
$stmt = $pdo->prepare("
    SELECT qp.*,
           s.name AS supplier_name, s.phone AS supplier_phone,
           w.name AS warehouse_name,
           ba.bank_name AS bank_name,
           u.name AS created_by_name
    FROM quick_purchases qp
    LEFT JOIN suppliers s ON s.id = qp.supplier_id AND s.company_id = qp.company_id
    LEFT JOIN warehouses w ON w.id = qp.warehouse_id AND w.company_id = qp.company_id
    LEFT JOIN bank_accounts ba ON ba.id = qp.bank_account_id AND ba.company_id = qp.company_id
    LEFT JOIN users u ON u.id = qp.created_by
    WHERE qp.id = ? AND qp.company_id = ?
");
$stmt->execute([$id, $cid]);
$qp = $stmt->fetch();

if (!$qp) {
    flash('Purchase record not found or access denied.', 'danger');
    header('Location: index.php');
    exit;
}

$effective_mode = !empty($qp['payment_method']) ? (string)$qp['payment_method'] : (!empty($qp['supplier_id']) ? 'credit' : 'cash');
$mode_label = match ($effective_mode) {
    'cash' => 'Cash',
    'bank' => !empty($qp['bank_name']) ? ('Bank — ' . $qp['bank_name']) : 'Bank',
    default => 'Credit (On Account)',
};
$mode_badge = match ($effective_mode) {
    'cash' => 'bg-success-subtle text-success border border-success-subtle',
    'bank' => 'bg-primary-subtle text-primary border border-primary-subtle',
    default => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
};

// v8: a historical document always shows the tax/discount it was recorded with
$show_tax   = tax_ui_enabled((int)$cid) || (float)($qp['tax_amount'] ?? 0) > 0;
$show_disc  = discount_ui_enabled((int)$cid) || (float)($qp['discount_amount'] ?? 0) > 0;
$show_bonus = feature_flag($cid, 'manual_bonus_qty');

// 2. Fetch Line Items
$lines_stmt = $pdo->prepare("
    SELECT qpi.*,
           p.name AS product_name, p.sku,
           bu.abbreviation AS base_uom
    FROM quick_purchase_items qpi
    JOIN products p ON p.id = qpi.product_id
    LEFT JOIN units_of_measure bu ON bu.id = p.base_uom_id
    WHERE qpi.quick_purchase_id = ?
    ORDER BY qpi.id ASC
");
$lines_stmt->execute([$id]);
$lines = $lines_stmt->fetchAll();

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
?>

<style>
.compact-table td, .compact-table th {
    font-size: 0.85rem;
    padding: 0.35rem 0.5rem;
    vertical-align: middle;
}
.summary-box {
    background: var(--bg-subtle);
    border: 1px solid var(--border-color);
    border-radius: 6px;
    padding: 1.5rem;
}
.summary-row {
    display: flex;
    justify-content: space-between;
    margin-bottom: 0.5rem;
    font-size: 0.9rem;
}
.summary-row.total {
    font-size: 1.1rem;
    font-weight: bold;
    border-top: 1px solid var(--border-color);
    padding-top: 0.5rem;
    margin-top: 0.5rem;
}

/* Print Styles */
@media print {
    body { background-color: #fff !important; }
    .sidebar, .navbar, .action-buttons, .flash-messages { display: none !important; }
    .main-content { margin-left: 0 !important; padding: 0 !important; }
    .card { border: none !important; box-shadow: none !important; }
    .card-header { background-color: transparent !important; border-bottom: 1px solid #000 !important; padding: 0 0 10px 0 !important; }
    .summary-box { background: transparent !important; border: none !important; padding: 0 !important; }
}
</style>

<?= render_print_letterhead($pdo, (int)$cid, 'Purchase Detail', 'QP-' . (int)$qp['id'] . ' · ' . date('d-M-Y', strtotime((string)$qp['purchase_date'])) . ((($qp['status'] ?? 'posted') === 'void') ? ' · VOID' : '')) /* v13.4.1 P3-2 */ ?>
<div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-4 action-buttons">
    <h2>Purchase Detail <span class="text-muted fs-5">#QP-<?= e($qp['id']) ?></span><?php if (($qp['status'] ?? 'posted') === 'void'): ?> <span class="badge bg-danger fs-6 align-middle">VOID</span><?php endif; ?></h2>
    <div class="d-flex flex-wrap gap-2">
        <a href="index.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back to History</a>
        <button onclick="window.print()" class="btn btn-outline-primary"><i class="bi bi-printer"></i> Print</button>
        <?php if (($qp['status'] ?? 'posted') !== 'void' && function_exists('can_access') && can_access('purchases.quick_purchase.create')): /* v14 T1-H2 */ ?>
        <form method="POST" action="quick_purchase_void.php" class="d-inline" onsubmit="return confirm('Void QP-<?= (int)$qp['id'] ?>?\n\nThe stock goes back out at its original cost and the journal is reversed. This cannot be undone.');">
            <input type="hidden" name="id" value="<?= (int)$qp['id'] ?>">
            <button type="submit" class="btn btn-outline-danger" id="qpVoidBtn"><i class="bi bi-x-octagon"></i> Void</button>
        </form>
        <?php endif; ?>
        <a href="quick_purchase.php" class="btn btn-primary"><i class="bi bi-plus-lg"></i> New Quick Purchase</a>
    </div>
</div>

<div class="row mb-4">
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header fw-bold bg-light">Supplier Information</div>
            <div class="card-body">
                <?php if ($qp['supplier_name']): ?>
                    <h5 class="mb-1"><?= htmlspecialchars($qp['supplier_name']) ?></h5>
                    <?php if ($qp['supplier_phone']): ?>
                        <div class="text-muted"><i class="bi bi-telephone"></i> <?= htmlspecialchars($qp['supplier_phone']) ?></div>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="badge bg-secondary fs-6">Walk-in / Counter Purchase</span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-header fw-bold bg-light">Purchase Details</div>
            <div class="card-body">
                <div class="row mb-2">
                    <div class="col-sm-4 text-muted">Date:</div>
                    <div class="col-sm-8 fw-bold"><?= htmlspecialchars($qp['purchase_date']) ?></div>
                </div>
                <div class="row mb-2">
                    <div class="col-sm-4 text-muted">Payment Mode:</div>
                    <div class="col-sm-8"><span class="badge <?= $mode_badge ?>"><?= e($mode_label) ?></span></div>
                </div>
                <div class="row mb-2">
                    <div class="col-sm-4 text-muted">Warehouse:</div>
                    <div class="col-sm-8"><?= htmlspecialchars($qp['warehouse_name'] ?? 'N/A') ?></div>
                </div>
                <div class="row mb-2">
                    <div class="col-sm-4 text-muted">Created By:</div>
                    <div class="col-sm-8"><?= htmlspecialchars($qp['created_by_name'] ?? 'System') ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header fw-bold bg-light">Line Items</div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-striped table-hover mb-0 compact-table">
                <thead class="table-light">
                    <tr>
                        <th>Product</th>
                        <th class="text-end">Base Qty</th>
                        <?php if ($show_bonus): ?><th class="text-end">Bonus</th><?php endif; ?>
                        <th class="text-end">Unit Cost</th>
                        <?php if ($show_disc): ?><th class="text-end">Discounts</th><?php endif; ?>
                        <?php if ($show_tax): ?>
                        <th class="text-end">Taxes</th>
                        <th class="text-end">WHT</th>
                        <?php endif; ?>
                        <th class="text-end">Line Total</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lines as $ln): ?>
                        <tr>
                            <td>
                                <div><strong><?= htmlspecialchars($ln['product_name']) ?></strong></div>
                                <?php if ($ln['sku']): ?><small class="text-muted">SKU: <?= htmlspecialchars($ln['sku']) ?></small><?php endif; ?>
                            </td>
                            <td class="text-end"><?= (float)$ln['base_qty'] ?> <?= htmlspecialchars($ln['base_uom'] ?? '') ?></td>
                            <?php if ($show_bonus): ?><td class="text-end"><?= (float)$ln['bonus_qty'] ?></td><?php endif; ?>
                            <td class="text-end"><?= number_format((float)$ln['base_unit_cost'], 2) ?></td>
                            <?php if ($show_disc): ?>
                            <td class="text-end">
                                <?php $tot_disc = (float)$ln['std_discount_amount'] + (float)$ln['extra_discount_amount']; ?>
                                <?= $tot_disc > 0 ? number_format($tot_disc, 2) : '-' ?>
                            </td>
                            <?php endif; ?>
                            <?php if ($show_tax): ?>
                            <td class="text-end">
                                <?php $tot_tax = (float)$ln['gst_amount'] + (float)$ln['further_tax_amount']; ?>
                                <?= $tot_tax > 0 ? number_format($tot_tax, 2) : '-' ?>
                            </td>
                            <td class="text-end text-danger">
                                <?= (float)$ln['wht_amount'] > 0 ? '-' . number_format((float)$ln['wht_amount'], 2) : '-' ?>
                            </td>
                            <?php endif; ?>
                            <td class="text-end fw-bold"><?= number_format((float)$ln['line_total'], 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-md-7">
        <?php if (!empty($qp['notes'])): ?>
            <div class="card">
                <div class="card-header fw-bold bg-light">Notes</div>
                <div class="card-body">
                    <?= nl2br(htmlspecialchars($qp['notes'])) ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <div class="col-md-5">
        <div class="summary-box">
            <div class="summary-row">
                <span>Subtotal:</span>
                <span><?= number_format((float)$qp['subtotal'], 2) ?></span>
            </div>
            <?php if ($show_disc): ?>
            <div class="summary-row text-success">
                <span>Total Discounts:</span>
                <span>-<?= number_format((float)$qp['discount_amount'], 2) ?></span>
            </div>
            <?php endif; ?>
            <?php if ($show_tax): ?>
            <div class="summary-row">
                <span>Taxes (GST + FT):</span>
                <span><?= number_format((float)$qp['tax_amount'], 2) ?></span>
            </div>
            <?php endif; ?>
            <div class="summary-row total border-bottom-0 pb-0">
                <span>Purchase Total:</span>
                <span><?= number_format((float)$qp['total_amount'], 2) ?></span>
            </div>
            <?php if ($show_tax): ?>
            <div class="summary-row text-danger mt-2">
                <span>Deducted WHT:</span>
                <span>-<?= number_format((float)$qp['wht_amount'], 2) ?></span>
            </div>
            <?php endif; ?>
            <div class="summary-row total mt-2 pt-2">
                <span>Net Payable:</span>
                <span><?= number_format((float)$qp['total_amount'] - (float)$qp['wht_amount'], 2) ?></span>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
