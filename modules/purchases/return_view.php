<?php
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('purchases.returns'); // UI-02: same rule as the sidebar link
// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_module('procurement');

$pdo = get_pdo(); // Instantiates the database connection
$cid = $_SESSION['company_id'];
$return_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// Golden Rule Modularity Check
// v8: a historical document always shows the tax/discount it was recorded with
$show_tax = feature_flag($cid, 'tax_columns_ui') || feature_flag($cid, 'tax_engine')
         || (float)$pdo->query('SELECT COALESCE(SUM(tax_amount),0) FROM purchase_return_items WHERE purchase_return_id = ' . (int)($_GET['id'] ?? 0))->fetchColumn() > 0;
$show_disc = feature_flag($cid, 'discount_columns_ui');

// Fetch Header
$stmt = $pdo->prepare("
    SELECT pr.*, COALESCE(s.name, '(removed)') AS supplier_name, COALESCE(w.name, '(removed)') AS warehouse_name, po.po_number,
           qp.id AS qp_ref_id
    FROM purchase_returns pr
    LEFT JOIN suppliers s ON pr.supplier_id = s.id
    LEFT JOIN warehouses w ON pr.warehouse_id = w.id
    LEFT JOIN purchase_orders po ON pr.purchase_order_id = po.id
    LEFT JOIN quick_purchases qp ON qp.id = pr.quick_purchase_id AND qp.company_id = pr.company_id
    WHERE pr.id = ? AND pr.company_id = ?
");
$stmt->execute([$return_id, $cid]);
$return = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$return) {
    flash('Return document not found.', 'danger');
    header('Location: returns.php');
    exit;
}

// Fetch Items
$stmt = $pdo->prepare("
    SELECT pri.*, p.name as product_name, p.sku
    FROM purchase_return_items pri
    JOIN products p ON pri.product_id = p.id
    WHERE pri.purchase_return_id = ?
");
$stmt->execute([$return_id]);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

// v16 A4 / 2B: toggle-aware header + settlement (immediate refund JE, if any)
$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
$rf = $pdo->prepare("SELECT l.debit AS amount, a.account_code, a.name AS account_name
                       FROM journal_entries je
                       JOIN journal_entry_lines l ON l.journal_entry_id = je.id AND l.debit > 0
                       JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = je.company_id
                      WHERE je.company_id = ? AND je.reference_type = 'purchase_return_refund' AND je.reference_id = ?
                      ORDER BY je.id LIMIT 1");
$rf->execute([$cid, $return_id]);
$refund = $rf->fetch(PDO::FETCH_ASSOC) ?: null;

$page_title = 'Purchase Return: ' . ($return['return_number'] ?? ('#' . $return_id));
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4 no-print">
        <div>
            <a href="returns.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> Back to Returns</a>
        </div>
        <div>
            <button type="button" onclick="window.print()" class="btn btn-outline-secondary btn-sm no-print"><i class="bi bi-printer me-1"></i>Print</button>
        </div>
    </div>

    <div class="card shadow-sm" id="print-section">
        <div class="card-body p-5">
            <?= render_print_letterhead($pdo, (int)$cid, 'Debit Note / Purchase Return', (string)$return['return_number']) ?>
            <!-- Header -->
            <div class="row mb-4 border-bottom pb-4">
                <div class="col-sm-6">
                    <h3 class="mb-1">Debit Note / Purchase Return</h3>
                    <p class="text-muted mb-0"><strong>Return #:</strong> <?= htmlspecialchars($return['return_number']) ?></p>
                    <p class="text-muted"><strong>Date:</strong> <?= htmlspecialchars($return['return_date']) ?></p>
                </div>
                <div class="col-sm-6 text-sm-end">
                    <h5 class="mb-1">Supplier: <?= htmlspecialchars($return['supplier_name']) ?></h5>
                    <?php if ($has_multi_wh): ?>
                    <p class="text-muted mb-0"><strong>Warehouse:</strong> <?= htmlspecialchars($return['warehouse_name']) ?></p>
                    <?php endif; ?>
                    <?php if ($return['po_number']): ?>
                        <p class="text-muted mb-0"><strong>Original PO:</strong> <?= htmlspecialchars($return['po_number']) ?></p>
                    <?php elseif (!empty($return['qp_ref_id'])): ?>
                        <p class="text-muted mb-0"><strong>Source Purchase:</strong>
                            <a href="purchase_view.php?id=<?= (int)$return['qp_ref_id'] ?>">QP #<?= (int)$return['qp_ref_id'] ?></a></p>
                    <?php else: ?>
                        <p class="text-muted mb-0"><strong>Source Purchase:</strong> Return Without Bill</p>
                    <?php endif; ?>
                    <p class="text-muted"><strong>Settlement:</strong>
                        <?php if ($refund): ?>
                            Refund received — Rs <?= number_format((float)$refund['amount'], 2) ?> into <?= htmlspecialchars($refund['account_name'] . ' (' . $refund['account_code'] . ')') ?>
                        <?php else: ?>
                            Adjusted to supplier balance (Khata)
                        <?php endif; ?>
                    </p>
                </div>
            </div>

            <!-- Items Table -->
            <div class="table-responsive mb-4">
                <table class="table table-bordered table-sm align-middle">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th class="text-end">Return Qty</th>
                            <th class="text-end">Unit Cost</th>
                            <?php if ($show_tax): ?><th class="text-end">Tax</th><?php endif; ?>
                            <?php if ($show_disc): ?><th class="text-end">Discount</th><?php endif; ?>
                            <th class="text-end">Line Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                        <tr>
                            <td><?= htmlspecialchars($item['product_name']) ?> <small class="text-muted">(<?= htmlspecialchars($item['sku']) ?>)</small></td>
                            <td class="text-end"><?= number_format($item['quantity'], 2) ?></td>
                            <td class="text-end"><?= number_format($item['unit_price'], 2) ?></td>
                            <?php if ($show_tax): ?><td class="text-end"><?= number_format($item['tax_amount'], 2) ?></td><?php endif; ?>
                            <?php if ($show_disc): ?><td class="text-end"><?= number_format($item['discount_amount'], 2) ?></td><?php endif; ?>
                            <td class="text-end fw-semibold"><?= number_format($item['subtotal'], 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="<?= 3 + ($show_tax ? 1 : 0) + ($show_disc ? 1 : 0) ?>" class="text-end fw-bold">Grand Total:</td>
                            <td class="text-end fw-bold">Rs <?= number_format($return['total_amount'], 2) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <?php if (!empty($return['reason'])): ?>
            <div class="mt-4 border-top pt-3">
                <h6>Reason / Notes:</h6>
                <p class="text-muted mb-0"><?= nl2br(htmlspecialchars($return['reason'])) ?></p>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<style>
@media print {
    body * { visibility: hidden; }
    #print-section, #print-section * { visibility: visible; }
    #print-section { position: absolute; left: 0; top: 0; width: 100%; margin: 0; padding: 0; }
    .no-print { display: none !important; }
    .card { border: none !important; box-shadow: none !important; }
}
</style>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
