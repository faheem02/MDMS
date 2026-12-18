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
$po_id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare('
    SELECT po.*, s.name as supplier_name 
    FROM purchase_orders po 
    LEFT JOIN suppliers s ON s.id = po.supplier_id AND s.company_id = po.company_id
    WHERE po.id = ? AND po.company_id = ?
');
$stmt->execute([$po_id, $cid]);
$po = $stmt->fetch();

if (!$po) {
    flash('Purchase Order not found.', 'danger');
    header('Location: po_list.php');
    exit;
}

$item_stmt = $pdo->prepare('
    SELECT poi.*, p.name as product_name
    FROM purchase_order_items poi
    JOIN products p ON p.id = poi.product_id
    WHERE poi.po_id = ?
');
$item_stmt->execute([$po_id]);
$items = $item_stmt->fetchAll();

$page_title = 'View Purchase Order';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
?>
<div class="container-fluid py-4">
    <?php require_once __DIR__ . '/../../layout/flash.php'; ?>
    <?= render_print_letterhead($pdo, $cid, 'Purchase Order', (string)($po['po_number'] ?? '') . ' · ' . date('d-M-Y', strtotime((string)$po['po_date'])) . ' · ' . ucwords(str_replace('_', ' ', (string)$po['status']))) /* v13.6 P3-5 */ ?>
    <style>@media print { .d-flex.gap-2.flex-wrap form, .d-flex.gap-2.flex-wrap .btn { display: none !important; } }</style>
    <div class="d-flex justify-content-between mb-4">
        <h2><?= htmlspecialchars($po['po_number'] ?? '', ENT_QUOTES, 'UTF-8') ?> <span class="badge bg-secondary"><?= htmlspecialchars($po['status'] ?? '', ENT_QUOTES, 'UTF-8') ?></span></h2>
        
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <?php if ($po['status'] === 'draft' && can_access('purchases.po.edit')
                      && array_sum(array_map(fn($it) => (float)($it['received_qty'] ?? 0), $items)) <= 0.0001): /* v13.6 A2 */ ?>
            <a href="po_edit.php?id=<?= (int)$po['id'] ?>" class="btn btn-outline-primary"><i class="bi bi-pencil me-1"></i>Edit</a>
            <?php endif; ?>
            <?php if ($po['status'] === 'draft' && user_can('purchases.po.approve')): ?>
            <form method="POST" action="po_action.php">
                <?= form_nonce_field() ?>
                <input type="hidden" name="po_id" value="<?= e($po_id) ?>">
                <input type="hidden" name="action" value="approve">
                <button type="submit" class="btn btn-warning">Approve PO</button>
            </form>
            <?php endif; ?>

            <?php
                $total_received = array_sum(array_map(fn($it) => (float)($it['received_qty'] ?? 0), $items));
                $can_cancel = in_array($po['status'], ['draft', 'approved'], true) && $total_received <= 0.0001 && user_can('purchases.po.approve');
                $can_close  = $po['status'] === 'partially_received' && user_can('purchases.po.approve');
                $has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
            ?>
            <?php if ($can_cancel): ?>
            <form method="POST" action="po_action.php" onsubmit="return confirm('Cancel this Purchase Order?');">
                <?= form_nonce_field() ?>
                <input type="hidden" name="po_id" value="<?= e($po_id) ?>">
                <input type="hidden" name="action" value="cancel">
                <button type="submit" class="btn btn-outline-danger">Cancel PO</button>
            </form>
            <?php endif; ?>
            <?php if ($can_close): ?>
            <form method="POST" action="po_action.php" onsubmit="return confirm('Close this partially received PO? Remaining unreceived quantities will not be received.');">
                <?= form_nonce_field() ?>
                <input type="hidden" name="po_id" value="<?= e($po_id) ?>">
                <input type="hidden" name="action" value="close">
                <button type="submit" class="btn btn-outline-secondary">Close PO</button>
            </form>
            <?php endif; ?>
            
            <?php $can_recv = in_array($po['status'], ['approved', 'partially_received'], true) && user_can('purchases.po.receive'); ?>
            <?php if ($can_recv): ?>
            <form method="POST" action="po_action.php" id="poReceiveForm" class="d-flex gap-2 align-items-center flex-wrap">
                <?= form_nonce_field() ?>
                <input type="hidden" name="po_id" value="<?= e($po_id) ?>">
                <input type="hidden" name="action" value="receive">
                <input type="date" name="receive_date" class="form-control form-control-sm" style="width:auto" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" title="Receive date" required>
                <?php if ($has_multi_wh): ?>
                <?php
                    $rcvWh = $pdo->prepare('SELECT id, name, is_default FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, name');
                    $rcvWh->execute([$cid]);
                ?>
                <select name="warehouse_id" class="form-select form-select-sm" style="width:auto" title="Receive into warehouse">
                    <?php foreach ($rcvWh->fetchAll() as $w): ?>
                    <option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php else: ?>
                <input type="hidden" name="warehouse_id" value="">
                <?php endif; ?>
                <button type="submit" class="btn btn-success">Receive Goods</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    
    <div class="card mb-4">
        <div class="card-body">
            <div class="row">
                <div class="col-md-6">
                    <p><strong>Supplier:</strong> <?= htmlspecialchars($po['supplier_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></p>
                    <p><strong>PO Date:</strong> <?= htmlspecialchars($po['po_date'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        </div>
    </div>
    
    <div class="card shadow-sm mb-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-striped mb-0 align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th>UOM (Base/Pack)</th>
                            <th>Ordered Qty</th>
                            <th>Loose Qty</th>
                            <th>Bonus</th>
                            <th>Base Qty</th>
                            <th class="text-end">Unit Cost</th>
                            <th class="text-end">Discount</th>
                            <th class="text-end">Tax</th>
                            <th class="text-end">Line Total</th>
                            <th class="text-end">Received</th>
                            <?php if ($can_recv): ?>
                            <th class="no-print d-print-none" style="width:120px">Receive Now</th>
                            <th class="no-print d-print-none" style="width:130px">Rate / Base Unit</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr>
                                <td><?= htmlspecialchars($item['product_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars(ucfirst($item['uom_type'] ?? 'base'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= number_format((float)($item['qty'] ?? 0), 2) ?></td>
                                <td><?= number_format((float)($item['loose_qty'] ?? 0), 2) ?></td>
                                <td><?= number_format((float)($item['bonus_qty'] ?? 0), 2) ?> (<?= htmlspecialchars(ucfirst($item['bonus_uom_type'] ?? 'base')) ?>)</td>
                                <td><?= number_format((float)($item['base_qty'] ?? 0), 2) ?></td>
                                <td class="text-end"><?= number_format((float)($item['cost_price'] ?? 0), 2) ?></td>
                                <td class="text-end text-danger"><?= number_format((float)($item['discount_amount'] ?? 0), 2) ?></td>
                                <td class="text-end text-muted"><?= number_format((float)($item['tax_amount'] ?? 0), 2) ?></td>
                                <td class="text-end fw-bold"><?= number_format((float)($item['total_price'] ?? 0), 2) ?></td>
                                <td class="text-end"><?= number_format((float)($item['received_qty'] ?? 0), 2) ?></td>
                                <?php if ($can_recv):
                                    $rem = max(0, (float)$item['base_qty'] - (float)$item['received_qty']);
                                    $origNet = ((float)$item['base_qty'] > 0) ? (((float)$item['total_price'] - (float)$item['tax_amount']) / (float)$item['base_qty']) : 0.0;
                                ?>
                                <td class="no-print d-print-none"><input type="number" form="poReceiveForm" name="recv[<?= (int)$item['id'] ?>]" class="form-control form-control-sm" min="0" max="<?= $rem ?>" step="any" value="<?= $rem ?>"<?= $rem <= 0 ? ' disabled' : '' ?>></td>
                                <td class="no-print d-print-none"><input type="number" form="poReceiveForm" name="recv_rate[<?= (int)$item['id'] ?>]" class="form-control form-control-sm" min="0" step="0.0001" value="<?= number_format($origNet, 4, '.', '') ?>"<?= $rem <= 0 ? ' disabled' : '' ?>></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-7"></div>
        <div class="col-md-5">
            <div class="card shadow-sm">
                <div class="card-body">
                    <h5 class="card-title">Order Summary</h5>
                    <table class="table table-sm table-borderless mb-0">
                        <tr>
                            <td>Subtotal</td>
                            <td class="text-end">PKR <?= number_format((float)($po['subtotal'] ?? 0), 2) ?></td>
                        </tr>
                        <tr>
                            <td>Total Discount</td>
                            <td class="text-end text-danger">- PKR <?= number_format((float)($po['discount_amount'] ?? 0), 2) ?></td>
                        </tr>
                        <tr>
                            <td>Total Tax</td>
                            <td class="text-end">+ PKR <?= number_format((float)($po['tax_amount'] ?? 0), 2) ?></td>
                        </tr>
                        <tr class="border-top fw-bold fs-5 text-primary">
                            <td>Net Payable</td>
                            <td class="text-end">PKR <?= number_format((float)($po['total_amount'] ?? 0), 2) ?></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>
    </div>
    
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
