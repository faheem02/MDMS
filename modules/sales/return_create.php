<?php
declare(strict_types=1);
/**
 * modules/sales/return_create.php — Manual Sales Return Creator
 * Cascading filter: Area → Customer → Invoice → Line-Item Qty entry → POST → draft return.
 */

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_once __DIR__ . '/../../includes/returns_engine.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.returns'); // UI-02: same rule as the sidebar link
require_module('sales');
require_permission('invoices.view');
// Fix SEC-10: creating a return is a write — dedicated permission
require_permission_on_post('sales.returns.create');

$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$pdo = get_pdo();

if (!feature_flag($cid, 'sales_returns')) {
    flash('Sales Returns module is not active for your account.', 'danger');
    header('Location: index.php');
    exit;
}

$error_msg = null;

// ─────────────────────────────────────────────────────────────────────────────
// POST HANDLER — Create Draft Return
// ─────────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $invoice_id = (int)($_POST['invoice_id'] ?? 0);
        $reason     = trim((string)($_POST['reason'] ?? ''));
        if ($invoice_id <= 0) {
            throw new \Exception('Invalid invoice selected.');
        }
        // WF-03: decimal quantities keyed by invoice_items.id; validation (return + already <= sold),
        // proportional bonus and void/delivery eligibility all live in the shared engine.
        $req = []; $bonus_req = [];
        foreach ((array)($_POST['items'] ?? []) as $item_id => $row) {
            $q = is_array($row) ? ($row['qty'] ?? 0) : $row;
            if (!is_numeric($q)) {
                continue;
            }
            $req[(int)$item_id] = (float)$q;
            if (is_array($row) && isset($row['bonus']) && is_numeric($row['bonus'])) {
                $bonus_req[(int)$item_id] = (float)$row['bonus'];   // v14 FIN-M10: whole free units being returned
            }
        }

        $pdo->beginTransaction();
        assert_period_open($pdo, $cid, date('Y-m-d'));   // v14 T1-M5: no drafts on a closed date
        $sr_id = create_sales_return($pdo, $cid, $uid, $invoice_id, $req, $reason, null, false, $bonus_req);
        $pdo->commit();

        flash('Draft Sales Return SR-' . str_pad((string)$sr_id, 6, '0', STR_PAD_LEFT) . ' created successfully.', 'success');
        header('Location: return_view.php?id=' . $sr_id);
        exit;

    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error_msg = $e->getMessage();
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// CASCADE FILTER DATA FETCHING
// ─────────────────────────────────────────────────────────────────────────────
$sel_area     = (int)($_GET['area_id']     ?? 0);
$sel_customer = (int)($_GET['customer_id'] ?? 0);
$sel_invoice  = (int)($_GET['invoice_id']  ?? 0);

// Step 1: Areas
$areas = $pdo->prepare('SELECT id, name FROM areas WHERE company_id = ? AND is_active = 1 ORDER BY name ASC');
$areas->execute([$cid]);
$areas = $areas->fetchAll(\PDO::FETCH_ASSOC);

// Step 2: Customers (if area selected)
$customers = [];
if ($sel_area > 0) {
    $custStmt = $pdo->prepare('
        SELECT id, name FROM customers
        WHERE company_id = ? AND area_id = ? AND is_active = 1
        ORDER BY name ASC
    ');
    $custStmt->execute([$cid, $sel_area]);
    $customers = $custStmt->fetchAll(\PDO::FETCH_ASSOC);
}

// Step 3: Invoices (if customer selected)
$invoices = [];
if ($sel_customer > 0) {
    $invStmt = $pdo->prepare("
        SELECT id, invoice_number, invoice_date, total_amount, delivery_status
        FROM invoices
        WHERE company_id = ? AND customer_id = ?
          AND (delivery_status IN ('delivered','partially_delivered')
               OR (delivery_status = 'pending_delivery' AND ? = 0))
          AND status NOT IN ('void','draft')
          AND EXISTS (SELECT 1 FROM invoice_items ii WHERE ii.invoice_id = invoices.id AND ii.qty - ii.returned_qty > 0.0001)
        ORDER BY invoice_date DESC, id DESC
    ");
    $invStmt->execute([$cid, $sel_customer, module_active('fleet') ? 1 : 0]);
    $invoices = $invStmt->fetchAll(\PDO::FETCH_ASSOC);
}

// Step 4: Invoice line items (if invoice selected)
$inv_items  = [];
$inv_header = null;
if ($sel_invoice > 0 && $sel_customer > 0) {
    $hdrStmt = $pdo->prepare('
        SELECT i.*, COALESCE(c.name, \'Walk-in\') AS customer_name
        FROM invoices i
        LEFT JOIN customers c ON i.customer_id = c.id AND c.company_id = i.company_id
        WHERE i.id = ? AND i.company_id = ? AND i.customer_id = ?
        LIMIT 1
    ');
    $hdrStmt->execute([$sel_invoice, $cid, $sel_customer]);
    $inv_header = $hdrStmt->fetch(\PDO::FETCH_ASSOC);

    if ($inv_header) {
        $itmStmt = $pdo->prepare('
            SELECT ii.id, ii.product_id, ii.qty, ii.returned_qty, ii.bonus_qty, ii.returned_bonus_qty, ii.unit_price, ii.line_total,
                   COALESCE(p.name, ii.description, \'Removed product\') AS product_name, COALESCE(p.sku, \'—\') AS sku
            FROM invoice_items ii
            LEFT JOIN products p ON ii.product_id = p.id   -- REF-02 fallback
            WHERE ii.invoice_id = ?
            ORDER BY ii.id ASC
        ');
        $itmStmt->execute([$sel_invoice]);
        $inv_items = $itmStmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}

$page_title = 'New Sales Return';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <a href="returns_list.php" class="btn btn-sm btn-outline-secondary mb-2">
            <i class="bi bi-arrow-left me-1"></i>Back to Returns
        </a>
        <h1 class="page-title mt-1">
            <i class="bi bi-arrow-counterclockwise me-2"></i>New Sales Return
        </h1>
        <p class="text-muted small mb-0">
            Select Area → Customer → Invoice to load line items, then enter return quantities.
        </p>
    </div>
</div>

<?php if ($error_msg): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-4" role="alert">
        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
        <div><strong>Error:</strong> <?= htmlspecialchars($error_msg) ?></div>
    </div>
<?php endif; ?>

<!-- ── Cascading Filter Form ──────────────────────────────────────────────── -->
<div class="card shadow-sm mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-funnel me-1"></i>Step 1 — Select Invoice
        </h6>
    </div>
    <div class="card-body">
        <form method="GET" id="filterForm">
            <div class="row g-3 align-items-end">

                <!-- Area -->
                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Area</label>
                    <select name="area_id" class="form-select" onchange="this.form.submit()">
                        <option value="">-- Select Area --</option>
                        <?php foreach ($areas as $a): ?>
                            <option value="<?= e($a['id']) ?>"
                                <?= $sel_area === (int)$a['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($a['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Customer -->
                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Customer</label>
                    <select name="customer_id" class="form-select"
                            <?= empty($customers) ? 'disabled' : '' ?>
                            onchange="this.form.submit()">
                        <option value="">-- Select Customer --</option>
                        <?php foreach ($customers as $c): ?>
                            <option value="<?= e($c['id']) ?>"
                                <?= $sel_customer === (int)$c['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- Invoice -->
                <div class="col-md-4">
                    <label class="form-label fw-semibold small">Invoice</label>
                    <select name="invoice_id" class="form-select"
                            <?= empty($invoices) ? 'disabled' : '' ?>
                            onchange="this.form.submit()">
                        <option value="">-- Select Invoice --</option>
                        <?php foreach ($invoices as $inv): ?>
                            <option value="<?= e($inv['id']) ?>"
                                <?= $sel_invoice === (int)$inv['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($inv['invoice_number']) ?>
                                (PKR <?= number_format((float)$inv['total_amount'], 2) ?>)
                                — <?= htmlspecialchars($inv['delivery_status']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

            </div>
        </form>
    </div>
</div>

<!-- ── Line Items Entry (Step 2) ─────────────────────────────────────────── -->
<?php if ($inv_header && !empty($inv_items)): ?>
<form method="POST" id="returnForm">
    <input type="hidden" name="invoice_id"  value="<?= e($sel_invoice) ?>">
    <input type="hidden" name="area_id"     value="<?= e($sel_area) ?>">
    <input type="hidden" name="customer_id" value="<?= e($sel_customer) ?>">

    <div class="card shadow mb-4">
        <div class="card-header py-3 d-flex align-items-center justify-content-between">
            <h6 class="m-0 fw-bold text-primary">
                <i class="bi bi-list-ul me-1"></i>Step 2 — Invoice Lines for
                <strong><?= htmlspecialchars($inv_header['invoice_number']) ?></strong>
                <span class="text-muted fw-normal">| <?= htmlspecialchars($inv_header['customer_name']) ?></span>
            </h6>
            <span class="badge bg-secondary">
                Total: PKR <?= number_format((float)$inv_header['total_amount'], 2) ?>
            </span>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-bordered table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th>SKU</th>
                            <th class="text-end">Sold Qty</th>
                            <th class="text-end">Unit Price</th>
                            <th class="text-end">Line Total</th>
                            <th class="text-center" style="min-width: 130px;">Return Qty</th>
                            <th class="text-end">Return Value</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($inv_items as $item): ?>
                            <?php
                            $qty = (float)$item['qty'];
                            $up = (float)$item['unit_price'];
                            $effective_price = $qty > 0 ? (float)$item['line_total'] / $qty : 0;
                            $returnable = max(0, round($qty - (float)$item['returned_qty'], 4));
                            ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($item['product_name']) ?></td>
                                <td class="text-muted small"><?= htmlspecialchars($item['sku']) ?></td>
                                <td class="text-end"><?= number_format($qty, 2) ?>
                                    <?php if ((float)$item['returned_qty'] > 0): ?><div class="small text-muted">returned <?= number_format((float)$item['returned_qty'], 2) ?></div><?php endif; ?>
                                    <?php if ((float)$item['bonus_qty'] > 0): $bleft = max(0, floor((float)$item['bonus_qty'] - (float)$item['returned_bonus_qty'] + 0.0001)); ?><div class="small text-success">+<?= number_format((float)$item['bonus_qty'], 2) ?> free<?php if (feature_flag($cid, 'manual_bonus_qty') && $bleft > 0): ?> · return <input type="number" name="items[<?= e($item['id']) ?>][bonus]" class="form-control form-control-sm d-inline-block" style="width:4.5rem" min="0" max="<?= $bleft ?>" step="1" placeholder="auto" aria-label="Free units returned"> free<?php else: ?> (whole free units come back only when the full line is returned)<?php endif; ?></div><?php endif; ?></td>
                                <td class="text-end">PKR <?= number_format($up, 4) ?></td>
                                <td class="text-end">PKR <?= number_format((float)$item['line_total'], 2) ?></td>
                                <td class="text-center">
                                    <input type="number"
                                           name="items[<?= e($item['id']) ?>][qty]"
                                           id="rqty_<?= e($item['id']) ?>"
                                           class="form-control form-control-sm text-center return-qty-input"
                                           min="0"
                                           max="<?= $returnable ?>"
                                           step="any"<?= $returnable <= 0 ? ' disabled' : '' ?>
                                           value="0"
                                           data-effective-price="<?= $effective_price ?>"
                                           data-target="rval_<?= e($item['id']) ?>">
                                </td>
                                <td class="text-end fw-semibold" id="rval_<?= e($item['id']) ?>">
                                    PKR 0.00
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <td colspan="6" class="text-end fw-bold">Return Total:</td>
                            <td class="text-end fw-bold text-danger" id="grand_total">PKR 0.00</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <div class="mb-3">
                <label for="reason" class="form-label fw-semibold">Reason for Return <span class="text-muted fw-normal small">(optional)</span></label>
                <textarea id="reason" name="reason" class="form-control" rows="2"
                          maxlength="255"
                          placeholder="e.g. Goods damaged in transit, customer refused delivery, incorrect item supplied…"><?= htmlspecialchars($_POST['reason'] ?? '') ?></textarea>
            </div>
            <button type="submit" class="btn btn-warning btn-lg w-100 fw-semibold" id="submitReturnBtn">
                <i class="bi bi-arrow-counterclockwise me-1"></i>
                Create Draft Sales Return
            </button>
            <p class="text-center text-muted small mt-2 mb-0">
                A draft return will be created. You can review and post it to the GL from the Returns queue.
            </p>
        </div>
    </div>
</form>

<script>
(function () {
    function fmt(n) {
        return 'PKR ' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    function calculateTotals() {
        let grandTotal = 0;
        document.querySelectorAll('.return-qty-input').forEach(function(input) {
            const qty = parseFloat(input.value) || 0;
            const effectivePrice = parseFloat(input.getAttribute('data-effective-price')) || 0;
            const lineTotal = qty * effectivePrice;
            
            const target = document.getElementById(input.getAttribute('data-target'));
            if (target) {
                target.innerText = fmt(lineTotal);
            }
            
            grandTotal += lineTotal;
        });
        
        const grandTotalEl = document.getElementById('grand_total');
        if (grandTotalEl) {
            grandTotalEl.innerText = fmt(grandTotal);
        }
    }

    document.querySelectorAll('.return-qty-input').forEach(function(input) {
        // Block signs and scientific notation at keystroke level (decimals allowed — WF-03)
        input.addEventListener('keydown', function(e) {
            if ([',', 'e', 'E', '+', '-'].includes(e.key)) {
                e.preventDefault();
            }
        });

        // Strip non-digits and enforce maximum allowed quantity
        input.addEventListener('input', function() {
            this.value = this.value.replace(/[^\d.]/g, '');
            const max = parseFloat(this.getAttribute('max')) || 0;
            if (this.value !== '') {
                let val = parseFloat(this.value);
                if (val > max) {
                    this.value = max;
                }
            }
            calculateTotals();
        });
    });
    calculateTotals();

    document.getElementById('returnForm').addEventListener('submit', function () {
        const btn = document.getElementById('submitReturnBtn');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Saving…';
    });
})();
</script>
<?php elseif ($sel_invoice > 0): ?>
    <div class="alert alert-warning">
        <i class="bi bi-exclamation-triangle me-1"></i>
        No line items found for the selected invoice.
    </div>
<?php elseif ($sel_customer > 0 && empty($invoices)): ?>
    <div class="alert alert-info">
        <i class="bi bi-info-circle me-1"></i>
        No eligible invoices found for this customer. Only delivered, non-void invoices with returnable quantity are listed.
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
