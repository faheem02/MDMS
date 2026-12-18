<?php
/**
 * modules/sales/invoice_new.php — New Invoice UI
 *
 * Accounting:
 *   Base-unit normalisation: all qty/price sent to backend are in atomic base units.
 *   Gross = base_qty × base_unit_price
 *   Net   = Gross × (1 - (std_disc + extra_disc) / 100)
 *   GST   = Net × gst%        ┐ ADDITIVE
 *   FT    = Net × further_tax%┘
 *   WHT   = line_total × wht% — DEDUCTIVE (balance_due only)
 *   line_total   = Net + GST + FT
 *   balance_due  = Σ line_total − Σ wht_line − amount_paid
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('sales'); require_permission('invoices.create');
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.invoice_new'); // UI-02: same rule as the sidebar link
require_once __DIR__ . '/../../includes/ledger_reports.php';
require_once __DIR__ . '/../../includes/invoice_void_helper.php';

$cid = (int)$_SESSION['company_id'];

if (empty(feature_flag($cid, 'direct_invoicing'))) {
    flash("Direct invoicing is disabled. Please use the Quotation to Sales Order workflow.", "danger");
    header("Location: quotations_list.php");
    exit;
}

$pdo = get_pdo();

// Customers — include area warehouse_id for dynamic routing
$custs = $pdo->prepare(
    'SELECT c.id, c.name, c.phone, c.balance, a.warehouse_id
     FROM customers c
     LEFT JOIN areas a ON c.area_id = a.id
     WHERE c.company_id = ? AND c.is_active = 1
     ORDER BY c.name'
);
$custs->execute([$cid]); $customers = $custs->fetchAll();

$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
$show_pay_mode = !empty(feature_flag($cid, 'invoice_payment_mode'));   // v12 preset
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
$bank_opts = bank_enabled((int)$cid) ? bank_list($pdo, (int)$cid) : [];   // v13 Step 5
$show_scanner  = !empty(feature_flag($cid, 'barcode_scanner'));        // v12 preset
$show_pack     = !empty(feature_flag($cid, 'packaging_uom'));
$show_tax      = tax_ui_enabled((int)$cid);
$show_disc     = discount_ui_enabled((int)$cid);
$show_bonus    = !empty(feature_flag($cid, 'manual_bonus_qty'));

// Warehouses
$whs = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id=? AND is_active=1 ORDER BY is_default DESC, name');
$whs->execute([$cid]); $warehouses = $whs->fetchAll();
$default_wh = !empty($warehouses) ? $warehouses[0]['id'] : 0;

// ── Optional Atomic Void & Re-issue Preload ───────────────────────────────
$reissue_from  = (int)($_GET['reissue_from'] ?? 0);
$reissue_inv   = null;
$reissue_lines = [];
if ($reissue_from > 0) {
    $bkRe = booker_scope_sql('i', $cid);
    $rStmt = $pdo->prepare(
        'SELECT i.* FROM invoices i WHERE i.id = ? AND i.company_id = ?' . $bkRe['sql'] . ' LIMIT 1'
    );
    $rStmt->execute(array_merge([$reissue_from, $cid], $bkRe['params']));
    $reissue_inv = $rStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$reissue_inv) {
        flash('Invoice not found or access denied.', 'danger');
        header('Location: index.php');
        exit;
    }
    $elig = invoice_reissue_eligibility($pdo, $cid, $reissue_inv);
    if (!$elig['ok']) {
        flash((string)$elig['reason'], 'danger');
        header('Location: invoice_view.php?id=' . $reissue_from);
        exit;
    }

    $riStmt = $pdo->prepare("
        SELECT ii.*, p.name AS product_name, p.sku, p.category_id, p.sale_price, p.price_basis, p.base_uom_id,
               bu.name AS base_uom_name, bu.abbreviation AS base_uom_abbr,
               COALESCE(uc.factor, 1) AS packaging_factor, uc.to_uom_id AS packaging_uom_id, pu.name AS packaging_uom_name,
               COALESCE(sl.qty_on_hand, 0) AS wh_stock
          FROM invoice_items ii
          JOIN products p ON p.id = ii.product_id AND p.company_id = ?
          LEFT JOIN units_of_measure bu ON bu.id = p.base_uom_id
          LEFT JOIN (SELECT c1.product_id, c1.factor, c1.to_uom_id
                       FROM product_uom_conversions c1
                       JOIN (SELECT product_id, MAX(id) AS id FROM product_uom_conversions WHERE company_id = ? GROUP BY product_id) pick ON pick.id = c1.id) uc ON uc.product_id = p.id
          LEFT JOIN units_of_measure pu ON pu.id = uc.to_uom_id
          LEFT JOIN stock_levels sl ON sl.company_id = ? AND sl.warehouse_id = ? AND sl.product_id = p.id
         WHERE ii.invoice_id = ?
         ORDER BY ii.id ASC
    ");
    $riWh = (int)$reissue_inv['warehouse_id'];
    $riStmt->execute([$cid, $cid, $cid, $riWh, $reissue_from]);
    $rawItems = $riStmt->fetchAll(PDO::FETCH_ASSOC);

    $restoredByProd = [];
    foreach ($rawItems as $ri) {
        $pidKey = (int)$ri['product_id'];
        $restoredByProd[$pidKey] = ($restoredByProd[$pidKey] ?? 0.0) + (float)$ri['qty'] + (float)$ri['bonus_qty'];
    }
    foreach ($rawItems as $ri) {
        $pidKey = (int)$ri['product_id'];
        $factor = max(1.0, (float)$ri['packaging_factor']);
        $basePrice = (float)$ri['unit_price'];
        $reissue_lines[] = [
            'id'                        => $pidKey,
            'name'                      => (string)$ri['product_name'],
            'sku'                       => (string)($ri['sku'] ?? ''),
            'category_id'               => $ri['category_id'],
            'base_uom_id'               => $ri['base_uom_id'],
            'base_uom_name'             => (string)($ri['base_uom_name'] ?? 'Base'),
            'base_uom_abbr'             => (string)($ri['base_uom_abbr'] ?? ''),
            'packaging_uom_id'          => $ri['packaging_uom_id'],
            'packaging_uom_name'        => $ri['packaging_uom_name'],
            'packaging_factor'          => $factor,
            'base_sale_price'           => $basePrice,
            'pack_sale_price'           => round($basePrice * $factor, 4),
            'current_stock'             => (float)$ri['wh_stock'] + (float)($restoredByProd[$pidKey] ?? 0.0),
            'qty'                       => ((float)$ri['qty'] == (float)(int)$ri['qty']) ? (int)$ri['qty'] : (float)$ri['qty'],
            'bonus_qty'                 => ((float)$ri['bonus_qty'] == (float)(int)$ri['bonus_qty']) ? (int)$ri['bonus_qty'] : (float)$ri['bonus_qty'],
            'bonus_uom_id'              => $ri['bonus_uom_id'],
            'standard_discount_percent' => (float)$ri['standard_discount_percent'],
            'extra_discount_percent'    => (float)$ri['extra_discount_percent'],
            'gst_percent'               => (float)$ri['gst_percent'],
            'further_tax_percent'       => (float)$ri['further_tax_percent'],
            'wht_percent'               => (float)$ri['wht_percent'],
        ];
    }
}

$page_title = $reissue_inv ? ('Edit Invoice ' . $reissue_inv['invoice_number']) : 'New Invoice';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<style>
/* ── Invoice New: UI Density Scale (~20% smaller) ──────────────────────── */
#invoiceScope {
    font-size: 0.85rem;
}
#invoiceScope .table td,
#invoiceScope .table th {
    padding: 0.3rem 0.4rem;
    vertical-align: middle;
}
#invoiceScope .form-control-sm,
#invoiceScope .form-select-sm {
    font-size: 0.85rem;
    padding: 0.2rem 0.4rem;
    height: auto;
}
#invoiceScope .card-body {
    font-size: 0.85rem;
}
#invoiceScope .product-search {
    width: 100%;        /* fills the Product <td> without pushing columns */
    min-width: 0;       /* prevents flex blowout */
}
/* ── Portal dropdown (attached to document.body to avoid table clipping) ── */
#invoiceProductPortal {
    position: fixed;
    z-index: 9999;
    margin: 0;
    padding: 0.25rem 0;
    list-style: none;
    background: var(--bg-card, #ffffff);
    color: var(--text-primary, #1f2937);
    border: 1px solid var(--border-color, #dee2e6);
    border-radius: 0.5rem;
    box-shadow: 0 0.75rem 1.5rem rgba(0, 0, 0, 0.18);
    overflow-y: auto;
    display: none;
}
#invoiceProductPortal .ip-item {
    padding: 0.45rem 0.75rem;
    cursor: pointer;
    border-bottom: 1px solid var(--border-color, rgba(0, 0, 0, 0.06));
}
#invoiceProductPortal .ip-item:last-child {
    border-bottom: 0;
}
#invoiceProductPortal .ip-item:hover,
#invoiceProductPortal .ip-item.active {
    background: rgba(160, 115, 2, 0.14);
}
</style>

<div class="container-fluid px-3" id="invoiceScope">

<div class="page-header">
    <h1 class="page-title">
        <a href="index.php" class="text-decoration-none text-muted me-2"><i class="bi bi-arrow-left"></i></a>
        <i class="bi bi-<?= $reissue_inv ? 'pencil-square' : 'plus-square' ?>"></i> <?= $reissue_inv ? ('Edit Invoice ' . e($reissue_inv['invoice_number'])) : 'New Invoice' ?>
    </h1>
</div>

<?php if ($reissue_inv): ?>
<div class="alert alert-warning d-flex align-items-center gap-2 mb-3">
    <i class="bi bi-arrow-repeat fs-5"></i>
    <div>
        <strong>Editing Invoice <?= e($reissue_inv['invoice_number']) ?> (Void &amp; Re-issue):</strong>
        Saving will atomically void <strong><?= e($reissue_inv['invoice_number']) ?></strong> (reversing its stock and ledger entries) and issue a corrected invoice in one transaction.
    </div>
</div>
<?php endif; ?>

<form method="POST" action="invoice_save.php" id="invoiceForm">
    <?= form_nonce_field() /* v14 T1-M6 */ ?>
    <?php if ($reissue_inv): ?>
    <input type="hidden" name="reissue_from" value="<?= (int)$reissue_inv['id'] ?>">
    <?php endif; ?>

<!-- Invoice Header -->
<div class="form-section mb-3">
    <div class="form-section-title"><i class="bi bi-info-circle text-primary"></i> Invoice Header</div>
    <?php $selected_wh = $reissue_inv ? (int)$reissue_inv['warehouse_id'] : (int)$default_wh; ?>
    <?php if (!$has_multi_wh): ?>
    <input type="hidden" name="warehouse_id" id="warehouse_id" value="<?= e($selected_wh) ?>">
    <?php endif; ?>
    <div class="mdms-auto-grid">
        <div>
            <label class="form-label" for="customerSelect">Customer <small class="text-muted">(leave blank for walk-in)</small></label>
            <select name="customer_id" id="customerSelect" class="form-select"
                    autocomplete="off"
                    data-mdms-combobox="customer"
                    data-pinned-first="1"
                    data-placeholder="Search customer by name, ID, or phone…">
                <option value="" <?= (!$reissue_inv || empty($reissue_inv['customer_id'])) ? 'selected' : '' ?>>— Walk-in Customer —</option>
                <?php foreach ($customers as $c): ?>
                <option value="<?= e($c['id']) ?>" data-balance="<?= e($c['balance']) ?>" data-balance-label="<?= e(party_balance_label((float)$c['balance'], 'customer', false)) ?>" data-warehouse="<?= $c['warehouse_id'] ?? '' ?>" data-code="<?= e($c['id']) ?>" data-phone="<?= e($c['phone'] ?? '') ?>" <?= ($reissue_inv && (int)($reissue_inv['customer_id'] ?? 0) === (int)$c['id']) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label" for="invoiceDate">Invoice Date <span class="text-danger">*</span></label>
            <input type="date" name="invoice_date" id="invoiceDate" class="form-control" required max="<?= date('Y-m-d') ?>" value="<?= e($reissue_inv ? $reissue_inv['invoice_date'] : date('Y-m-d')) ?>">
        </div>
        <?php if ($has_multi_wh): ?>
        <div>
            <label class="form-label" for="warehouse_id">Warehouse <span class="text-danger">*</span></label>
            <select name="warehouse_id" id="warehouse_id" class="form-select" data-default-warehouse="<?= e($default_wh) ?>" required>
                <?php foreach ($warehouses as $wh): ?>
                <option value="<?= e($wh['id']) ?>" <?= (int)$wh['id'] === $selected_wh ? 'selected' : '' ?>>
                    <?= htmlspecialchars($wh['name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div>
            <label class="form-label" for="dueDate">Due Date</label>
            <input type="date" name="due_date" id="dueDate" class="form-control" value="<?= e($reissue_inv ? ($reissue_inv['due_date'] ?? '') : date('Y-m-d', strtotime('+30 days'))) ?>">
        </div>
    </div>
    <?php if ($show_pay_mode): ?>
    <!-- v12: direct payment mode (Cash 1000 / Bank 1010 / Credit 1200) -->
    <div class="mdms-auto-grid mt-3" id="paymentModeRow">
        <div>
            <label class="form-label" for="paymentMode">Payment Mode <span class="text-danger">*</span></label>
            <select name="payment_mode" id="paymentMode" class="form-select" required>
                <option value="cash" selected>Cash</option>
                <option value="bank">Bank</option>
                <option value="credit" disabled>Credit (on account)</option>
            </select>
            <div class="form-text" id="paymentModeHint">Walk-in sales are settled in Cash or Bank.</div>
        </div>
        <?php if ($bank_opts): ?>
        <div class="d-none" id="bankAccountGroup">
            <label class="form-label" for="bankAccountId">Bank / Wallet</label>
            <?= bank_select($bank_opts, 'bank_account_id', $reissue_inv && !empty($reissue_inv['bank_account_id']) ? (int)$reissue_inv['bank_account_id'] : null) ?>
        </div>
        <?php endif; ?>
        <div class="d-none" id="bankRefGroup">
            <label class="form-label" for="bankReference">Bank Reference / Trx #</label>
            <input type="text" name="bank_reference" id="bankReference" class="form-control" maxlength="100" placeholder="Optional">
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Line Items -->
<div class="invoice-lines mb-3" id="lineItemsContainer">
    <?php if ($show_scanner): ?>
    <!-- v12: keyboard-wedge barcode scan bar -->
    <div class="p-2 border-bottom d-flex align-items-center gap-2 scan-bar">
        <i class="bi bi-upc-scan fs-5 text-primary" aria-hidden="true"></i>
        <label for="barcodeScanInput" class="visually-hidden">Scan barcode</label>
        <input type="text" id="barcodeScanInput" class="form-control" autocomplete="off" inputmode="text"
               placeholder="Scan barcode or type code &amp; press Enter...">
        <span id="barcodeScanMsg" class="small text-nowrap" role="status" aria-live="polite"></span>
    </div>
    <?php endif; ?>
    <div style="overflow:visible;">
    <table class="table mb-0" id="lineTable">
        <thead>
            <tr>
                <th style="min-width:220px">Product</th>
                <?php if ($show_pack): ?>
                <th style="width:80px">UoM</th>
                <?php endif; ?>
                <th style="width:68px">Qty</th>
                <?php if ($show_pack): ?>
                <th style="width:68px">Loose</th>
                <?php endif; ?>
                <?php if ($show_bonus): ?>
                <th class="text-center" style="min-width: 160px;">BONUS & UOM</th>
                <?php endif; ?>
                <th style="width:95px">Unit Price</th>
                <?php if ($show_disc): ?>
                <th style="width:62px">Std%</th>
                <th style="width:62px">Extra%</th>
                <?php endif; ?>
                <?php if ($show_tax): ?>
                <th style="width:58px">GST%</th>
                <th style="width:58px">FT%</th>
                <th style="width:58px">WHT%</th>
                <?php endif; ?>
                <th style="width:100px" class="text-end">Line Total</th>
                <th style="width:36px"></th>
            </tr>
        </thead>
        <tbody id="lineBody">
            <!-- JS adds rows here -->
        </tbody>
    </table>
    </div>
    <div class="p-2 border-top">
        <button type="button" class="btn btn-outline-primary btn-sm" id="addLineBtn">
            <i class="bi bi-plus-circle me-1"></i>Add Line
        </button>
    </div>
</div>

<!-- Totals + Notes -->
<div class="row g-3 align-items-start">
    <div class="col-lg-6">
        <div class="form-section">
            <div class="form-section-title"><i class="bi bi-chat-text text-muted"></i> Notes</div>
            <textarea name="notes" class="form-control" rows="3" placeholder="Optional invoice notes…"><?= htmlspecialchars((string)($reissue_inv['notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card">
            <div class="card-body">
                <table class="table table-sm mb-3">
                    <tr><td class="text-muted-sm">Subtotal (after discounts)</td><td class="text-end fw-600" id="totalSubtotal">PKR 0.00</td></tr>
                    <?php if ($show_disc): ?>
                    <tr><td class="text-muted-sm">Total Discount</td><td class="text-end text-danger" id="totalDiscount">- PKR 0.00</td></tr>
                    <?php endif; ?>
                    <?php if ($show_tax): ?>
                    <tr><td class="text-muted-sm">GST + Further Tax</td><td class="text-end" id="totalTax">+ PKR 0.00</td></tr>
                    <?php endif; ?>
                    <tr class="border-top"><td class="fw-700">Invoice Total</td><td class="text-end fw-700 fs-6" id="totalAmount">PKR 0.00</td></tr>
                    <?php if ($show_tax): ?>
                    <tr><td class="text-muted-sm">WHT Deduction</td><td class="text-end text-danger" id="totalWHT">- PKR 0.00</td></tr>
                    <?php endif; ?>
                    <tr class="border-top table-active"><td class="fw-700 text-primary">Balance Due</td><td class="text-end fw-700 text-primary fs-5" id="totalBalanceDue">PKR 0.00</td></tr>
                </table>
                <button type="submit" class="btn btn-primary w-100 fw-600 py-2" id="saveBtn">
                    <i class="bi bi-check-circle me-1"></i><?= $reissue_inv ? 'Void Old &amp; Save Corrected Invoice' : 'Create Invoice' ?>
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Hidden line data container (JS populates for POST) -->
<div id="hiddenLineFields"></div>

</form>

<script>
// ═══════════════════════════════════════════════════════
//  Invoice Line Manager
// ═══════════════════════════════════════════════════════
const showTax   = <?= $show_tax   ? 'true' : 'false' ?>;
const showDisc  = <?= $show_disc  ? 'true' : 'false' ?>;
const showBonus = <?= $show_bonus ? 'true' : 'false' ?>;
const showPack  = <?= $show_pack  ? 'true' : 'false' ?>;
const invoiceCsrfToken = (document.querySelector('meta[name="csrf-token"]') || {}).content
    || <?= json_encode($_SESSION['csrf_token'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const escHtml = window.mdmsEsc || function (str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
};
let lineIndex = 0;
const lineBody = document.getElementById('lineBody');

function getWarehouseId() {
    const whEl = document.getElementById('warehouse_id') || document.querySelector('[name="warehouse_id"]');
    return whEl ? String(whEl.value || '').trim() : '';
}

// ── Area→Warehouse Auto-Routing ─────────────────────────────────────────────
// When a customer is selected, check if their area has a mapped warehouse.
// If yes, auto-select it; if no (walk-in or unmapped area), revert to default.
(function () {
    const custSel  = document.getElementById('customer_id')
                  || document.getElementById('customerSelect')
                  || document.querySelector('select[name="customer_id"]');
    const whSelect = document.getElementById('warehouse_id');
    if (!custSel || !whSelect || whSelect.tagName !== 'SELECT') return;

    const defaultWh = whSelect.getAttribute('data-default-warehouse') || '';

    custSel.addEventListener('change', function () {
        const opt   = this.options[this.selectedIndex];
        const whId  = opt ? (opt.getAttribute('data-warehouse') || '').trim() : '';
        whSelect.value = (whId !== '' && whId !== '0') ? whId : defaultWh;
    });
})();

function fmt(n) {
    return 'PKR ' + parseFloat(n || 0).toLocaleString('en-PK', {minimumFractionDigits: 2, maximumFractionDigits: 2});
}

/**
 * Returns the normalised { baseQty, basePrice } for a row.
 *
 * selectedUom: 'base' | 'packaging'
 * qty:         carton count (or piece count for base)
 * looseQty:    loose base-unit pieces added on top of full packs
 * factor:      pieces per carton (always ≥ 1)
 * inputPrice:  whatever is typed in the Unit Price field
 */
function normalise(selectedUom, qty, looseQty, factor, inputPrice) {
    const f = Math.max(1, factor);
    let baseQty, basePrice;
    if (selectedUom === 'packaging') {
        baseQty   = qty * f + looseQty;
        basePrice = inputPrice / f;
    } else {
        baseQty   = qty + looseQty;   // loose has no effect when base selected, but kept for consistency
        basePrice = inputPrice;
    }
    return { baseQty, basePrice };
}

function calcLineTotal(row) {
    const uomSel    = row.querySelector('.line-uom');
    const qty       = parseFloat(row.querySelector('.qty-input').value) || 0;
    const looseEl   = row.querySelector('.loose-input');
    const looseQty  = looseEl ? (parseFloat(looseEl.value) || 0) : 0;
    const inputPrice= parseFloat(row.querySelector('.price-input').value) || 0;
    const stdDiscEl = row.querySelector('.std-disc-input');  const stdDisc   = stdDiscEl  ? (parseFloat(stdDiscEl.value)  || 0) : 0;
    const extraDiscEl= row.querySelector('.extra-disc-input'); const extraDisc = extraDiscEl ? (parseFloat(extraDiscEl.value) || 0) : 0;
    const gstEl     = row.querySelector('.gst-input');       const gst       = gstEl      ? (parseFloat(gstEl.value)      || 0) : 0;
    const ftEl      = row.querySelector('.ft-input');        const ft        = ftEl       ? (parseFloat(ftEl.value)       || 0) : 0;

    const selectedUom = uomSel ? uomSel.value : 'base';
    const factor      = parseFloat((uomSel && uomSel.selectedOptions[0]) ? uomSel.selectedOptions[0].dataset.factor || 1 : 1);

    const { baseQty, basePrice } = normalise(selectedUom, qty, looseQty, factor, inputPrice);

    const gross     = baseQty * basePrice;
    const discFactor= 1 - (stdDisc + extraDisc) / 100;
    const net       = gross * discFactor;
    const lineTotal = net * (1 + gst / 100 + ft / 100);

    row.querySelector('.line-total-cell').textContent = fmt(lineTotal);
    return { gross, net, lineTotal, discAmt: gross - net, taxAmt: lineTotal - net, baseQty, basePrice };
}

function recalcTotals() {
    let subtotal = 0, discAmt = 0, taxAmt = 0, lineTotal = 0, whtAmt = 0;

    // Aggregate demand per product_id for stock validation
    const demandMap = {}; // { product_id: { needed: N, stock: S, name: '' } }

    document.querySelectorAll('#lineBody tr[data-li]').forEach(row => {
        const c  = calcLineTotal(row);
        subtotal += c.net;
        discAmt  += c.discAmt;
        taxAmt   += c.taxAmt;
        lineTotal+= c.lineTotal;

    const whtEl = row.querySelector('.wht-input');
    whtAmt   += window.mdmsWht(c.net, c.lineTotal - c.net, 0, whtEl ? (parseFloat(whtEl.value) || 0) : 0);   // v13.6 P3-7 shared engine

        // Stock aggregation
        const pid   = row.querySelector('.product-id-field').value;
        const stock = parseFloat(row.dataset.stock ?? Infinity);
        const bonusEl = row.querySelector('.bonus-qty-input');
        const bonus = bonusEl ? (parseInt(bonusEl.value) || 0) : 0;
        if (pid) {
            if (!demandMap[pid]) demandMap[pid] = { needed: 0, stock, name: row.querySelector('.product-search').value };
            demandMap[pid].needed += c.baseQty + bonus;
        }
    });

    // Stock check — highlight offending rows, gate save button
    let stockOk = true;
    document.querySelectorAll('#lineBody tr[data-li]').forEach(row => {
        const pid = row.querySelector('.product-id-field').value;
        if (pid && demandMap[pid]) {
            const { needed, stock } = demandMap[pid];
            if (needed > stock) {
                row.classList.add('table-danger');
                stockOk = false;
            } else {
                row.classList.remove('table-danger');
            }
        } else {
            row.classList.remove('table-danger');
        }
    });
    document.getElementById('saveBtn').disabled = !stockOk;

    // ── Component-first rounding — eliminates floating-point accumulation errors ──
    // Each component is independently rounded before feeding the next calculation,
    // mirroring the exact sequence used in invoice_save.php and payment_save.php.
    const r2           = n => Math.round(n * 100) / 100;
    const roundedSub   = r2(subtotal);          // net-of-discount subtotal
    const roundedDisc  = r2(discAmt);
    const roundedTax   = r2(taxAmt);
    const roundedTotal = r2(roundedSub + roundedTax); // = invoice total
    const roundedWht   = r2(whtAmt);
    const balanceDue   = r2(roundedTotal - roundedWht);

    document.getElementById('totalSubtotal').textContent   = fmt(roundedSub);
    const td = document.getElementById('totalDiscount'); if(td) td.textContent = '- ' + fmt(roundedDisc);
    const tt = document.getElementById('totalTax'); if(tt) tt.textContent = '+ ' + fmt(roundedTax);
    document.getElementById('totalAmount').textContent     = fmt(roundedTotal);
    const tw = document.getElementById('totalWHT'); if(tw) tw.textContent = '- ' + fmt(roundedWht);
    document.getElementById('totalBalanceDue').textContent = fmt(balanceDue);

    // Sync balanceDue to the payment modal default (set via data attribute read by modal open)
    document.getElementById('saveBtn').dataset.balanceDue = balanceDue;
}

/**
 * Populate the UoM <select> for a row using product data from the lookup.
 * Base unit option always present. Packaging option added only when defined.
 */
function populateUomSelect(uomSel, prod) {
    uomSel.innerHTML = '';

    // Base unit option — price field will show base_sale_price
    const baseOpt = document.createElement('option');
    baseOpt.value         = 'base';
    baseOpt.dataset.price = prod.base_sale_price;
    baseOpt.dataset.factor= 1;
    baseOpt.textContent   = prod.base_uom_name || 'Base';
    uomSel.appendChild(baseOpt);

    // Packaging unit option (only if product has a conversion row)
    if (prod.packaging_uom_id && prod.packaging_factor > 1) {
        const pkgOpt = document.createElement('option');
        pkgOpt.value         = 'packaging';
        pkgOpt.dataset.price = prod.pack_sale_price;
        pkgOpt.dataset.factor= prod.packaging_factor;
        pkgOpt.textContent   = prod.packaging_uom_name || 'Pack';
        uomSel.appendChild(pkgOpt);
    }
}

function populateBonusUomSelect(row, prod) {
    const bonusSel = row.querySelector('.bonus-uom-select');
    if (!bonusSel) return;
    bonusSel.innerHTML = '';

    const baseOpt = document.createElement('option');
    baseOpt.value = prod.base_uom_id || '';
    baseOpt.textContent = prod.base_uom_name || 'Base';
    bonusSel.appendChild(baseOpt);

    if (showPack && prod.packaging_uom_id && parseFloat(prod.packaging_factor || 1) > 1) {
        const pkgOpt = document.createElement('option');
        pkgOpt.value = prod.packaging_uom_id;
        pkgOpt.textContent = prod.packaging_uom_name || 'Pack';
        bonusSel.appendChild(pkgOpt);
    }
}

function applyUomChange(row) {
    const uomSel   = row.querySelector('.line-uom');
    const looseInp = row.querySelector('.loose-input');
    const priceInp = row.querySelector('.price-input');
    if (!uomSel) {
        if (looseInp) looseInp.value = 0;
        recalcTotals();
        return;
    }
    const selOpt   = uomSel.selectedOptions[0];

    if (looseInp) {
        if (uomSel.value === 'base') {
            looseInp.value    = 0;
            looseInp.disabled = true;
        } else {
            looseInp.disabled = false;
        }
    }

    // Update price to match selected UoM
    if (priceInp && selOpt && selOpt.dataset.price) {
        priceInp.value = parseFloat(selOpt.dataset.price).toFixed(2);
    }

    recalcTotals();
}

function addLine(productData) {
    const i = lineIndex++;
    const p = productData || {};
    const tr = document.createElement('tr');
    tr.dataset.li = i;
    tr.dataset.categoryId = p.category_id || '';

    const baseUomLabel = escHtml(p.base_uom_name || 'Base');
    const pkgUomLabel  = escHtml(p.packaging_uom_name || 'Pack');
    const uomHtml   = showPack ? `<td><select class="form-select form-select-sm line-uom" title="Unit of Measure"><option value="base" data-price="0" data-factor="1">Base</option></select></td>` : '';
    const looseCellHtml = showPack ? `<td><input type="number" class="form-control form-control-sm px-1 loose-input" name="lines[${i}][loose_qty]" value="0" min="0" step="1" style="min-width:62px" disabled oninput="this.value=this.value.replace(/[^0-9]/g,'') ||'0'" title="Extra loose base units on top of full packs"></td>` : '';
    const looseHiddenHtml = showPack ? '' : `<input type="hidden" class="loose-input" name="lines[${i}][loose_qty]" value="0">`;
    const hasPkgBonus = showPack && p.packaging_uom_id && parseFloat(p.packaging_factor || 1) > 1;
    const bonusHtml = showBonus ? `<td style="min-width: 160px;"><div class="input-group input-group-sm"><input type="number" name="lines[${i}][bonus_qty]" class="form-control px-1 text-center bonus-qty-input" value="0" min="0" step="any"><select name="lines[${i}][bonus_uom_id]" class="form-select px-0 text-center bonus-uom-select" style="max-width: 75px;"><option value="${escHtml(p.base_uom_id||'')}">${baseUomLabel}</option>${hasPkgBonus ? `<option value="${escHtml(p.packaging_uom_id)}">${pkgUomLabel}</option>` : ''}</select></div></td>` : '';
    const discHtml = showDisc ? `<td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 std-disc-input" name="lines[${i}][standard_discount_percent]" value="${escHtml(p.standard_discount_percent||0)}" readonly tabindex="-1" min="0" max="100" step="0.01" style="min-width:58px"></td><td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 extra-disc-input" name="lines[${i}][extra_discount_percent]" value="${escHtml(p.extra_discount_percent||0)}" readonly tabindex="-1" min="0" max="100" step="0.01" style="min-width:58px"></td>` : '';
    const taxHtml = showTax ? `<td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 gst-input" name="lines[${i}][gst_percent]" value="${escHtml(p.gst_percent||0)}" readonly tabindex="-1" min="0" max="100" step="0.01" style="min-width:54px"></td><td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 ft-input" name="lines[${i}][further_tax_percent]" value="${escHtml(p.further_tax_percent||0)}" readonly tabindex="-1" min="0" max="100" step="0.01" style="min-width:54px"></td><td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 wht-input" name="lines[${i}][wht_percent]" value="${escHtml(p.wht_percent||0)}" readonly tabindex="-1" min="0" max="100" step="0.01" style="min-width:54px"></td>` : '';

    tr.innerHTML = `
        <td>
            <input type="text" class="form-control form-control-sm product-search" placeholder="Search product…"
                   value="${escHtml(p.name||'')}" autocomplete="off">
            <input type="hidden" class="product-id-field" name="lines[${i}][product_id]" value="${escHtml(p.id||'')}">
            <input type="hidden" class="base-uom-id-field" name="lines[${i}][base_uom_id]" value="${escHtml(p.base_uom_id||'')}">
            <input type="hidden" class="factor-field" name="lines[${i}][packaging_factor]" value="${escHtml(p.packaging_factor||1)}">
            <input type="hidden" class="line-uom-type" name="lines[${i}][line_uom]" value="base">
            ${looseHiddenHtml}
        </td>
        ${uomHtml}
        <td><input type="number" class="form-control form-control-sm px-1 qty-input" name="lines[${i}][qty]" value="1" min="1" step="1" style="min-width:62px" oninput="this.value=this.value.replace(/[^0-9]/g,'') ||'0'"></td>
        ${looseCellHtml}
        ${bonusHtml}
        <td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 price-input" name="lines[${i}][unit_price]" value="${escHtml(p.base_sale_price||'0.00')}" readonly tabindex="-1" min="0" step="0.01" style="min-width:80px"></td>
        ${discHtml}
        ${taxHtml}
        <td class="line-total-cell text-end fw-600">PKR 0.00</td>
        <td><button type="button" class="btn btn-icon btn-outline-danger btn-sm remove-line-btn" title="Remove line"><i class="bi bi-x-lg"></i></button></td>
    `;
    lineBody.appendChild(tr);

    // If created with product data, populate the UoM dropdowns right away
    const uomSel = tr.querySelector('.line-uom');
    if (p.id) {
        if (uomSel) populateUomSelect(uomSel, p);
        populateBonusUomSelect(tr, p);
        applyUomChange(tr); // sets price & locks loose if needed
    }

    // UoM change
    if (uomSel) {
        uomSel.addEventListener('change', () => {
            tr.querySelector('.line-uom-type').value = uomSel.value;
            applyUomChange(tr);
        });
    }

    // Number inputs → recalc
    tr.querySelectorAll('input[type=number]').forEach(inp => {
        inp.addEventListener('input', recalcTotals);
    });

    tr.querySelector('.remove-line-btn').addEventListener('click', () => {
        if (window._invoicePortalCloseForRow) window._invoicePortalCloseForRow(tr);
        tr.remove();
        recalcTotals();
    });

    calcLineTotal(tr);
    recalcTotals();
}

// ═══════════════════════════════════════════════════════════════════════════
//  Document-Body Fixed Portal Product Autocomplete (Event Delegated)
// ═══════════════════════════════════════════════════════════════════════════
(function () {
    const portal = document.createElement('ul');
    portal.id = 'invoiceProductPortal';
    portal.setAttribute('role', 'listbox');
    document.body.appendChild(portal);

    let activeInput = null;
    let activeRow   = null;
    let activeItems = [];
    let activeIdx   = -1;
    let debounceId  = null;
    let fetchCtrl   = null;

    function closePortal() {
        clearTimeout(debounceId);
        if (fetchCtrl) {
            fetchCtrl.abort();
            fetchCtrl = null;
        }
        portal.style.display = 'none';
        portal.replaceChildren();
        activeInput = null;
        activeRow   = null;
        activeItems = [];
        activeIdx   = -1;
    }

    window._invoicePortalCloseForRow = function (row) {
        if (activeRow === row) closePortal();
    };

    function repositionPortal() {
        if (!activeInput || portal.style.display === 'none') return;
        const rect = activeInput.getBoundingClientRect();
        if (rect.width === 0 && rect.height === 0) {
            closePortal();
            return;
        }
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const width = Math.min(vw - 16, Math.max(rect.width, 340));
        const left = Math.max(8, Math.min(rect.left, vw - width - 8));
        const spaceBelow = vh - rect.bottom - 10;
        const spaceAbove = rect.top - 10;

        portal.style.width = width + 'px';
        portal.style.left  = left + 'px';

        if (spaceBelow >= 160 || spaceBelow >= spaceAbove) {
            portal.style.top       = (rect.bottom + 3) + 'px';
            portal.style.bottom    = 'auto';
            portal.style.maxHeight = Math.max(120, Math.min(280, spaceBelow)) + 'px';
        } else {
            portal.style.top       = 'auto';
            portal.style.bottom    = (vh - rect.top + 3) + 'px';
            portal.style.maxHeight = Math.max(120, Math.min(280, spaceAbove)) + 'px';
        }
    }

    function setActiveIndex(nextIdx) {
        const nodes = portal.querySelectorAll('.ip-item');
        nodes.forEach(n => n.classList.remove('active'));
        activeIdx = nextIdx;
        if (activeIdx >= 0 && nodes[activeIdx]) {
            nodes[activeIdx].classList.add('active');
            nodes[activeIdx].scrollIntoView({ block: 'nearest' });
        }
    }

    window._invoiceSelectProduct = function (row, prod) { selectProduct(row, row.querySelector('.product-search'), prod); };
    function selectProduct(row, input, prod) {
        if (!row || !input || !prod) return;
        const pidField = row.querySelector('.product-id-field');
        const uomSel   = row.querySelector('.line-uom');

        input.value = prod.name || '';
        if (pidField) pidField.value = prod.id || '';
        row.dataset.categoryId = prod.category_id || '';
        row.dataset.stock      = (prod.current_stock !== undefined && prod.current_stock !== null) ? prod.current_stock : Infinity;

        const baseUomFld = row.querySelector('.base-uom-id-field');
        const factorFld  = row.querySelector('.factor-field');
        const uomTypeFld = row.querySelector('.line-uom-type');
        if (baseUomFld) baseUomFld.value = prod.base_uom_id || '';
        if (factorFld)  factorFld.value  = prod.packaging_factor || 1;
        if (uomTypeFld) uomTypeFld.value = 'base';

        if (uomSel) {
            populateUomSelect(uomSel, prod);
            uomSel.value = 'base';
        }
        populateBonusUomSelect(row, prod);
        applyUomChange(row);
        if (!uomSel) {
            const priceInp = row.querySelector('.price-input');
            if (priceInp) priceInp.value = parseFloat(prod.base_sale_price || 0).toFixed(2);
        }

        const stdInp = row.querySelector('.std-disc-input');   if (stdInp) stdInp.value = prod.standard_discount_percent || 0;
        const extInp = row.querySelector('.extra-disc-input'); if (extInp) extInp.value = prod.extra_discount_percent || 0;
        const gstInp = row.querySelector('.gst-input');        if (gstInp) gstInp.value = prod.gst_percent || 0;
        const ftInp  = row.querySelector('.ft-input');         if (ftInp)  ftInp.value  = prod.further_tax_percent || 0;
        const whtInp = row.querySelector('.wht-input');        if (whtInp) whtInp.value = prod.wht_percent || 0;

        closePortal();
        recalcTotals();
        if (window.mdmsMaybeAutoAddLine) window.mdmsMaybeAutoAddLine(lineBody, row, () => addLine(), 5);
    }

    function renderPortal(input, row, data) {
        if (!document.body.contains(input)) {
            closePortal();
            return;
        }
        activeInput = input;
        activeRow   = row;
        activeItems = Array.isArray(data) ? data : [];
        activeIdx   = -1;

        if (!activeItems.length) {
            const emptyLi = document.createElement('li');
            emptyLi.className = 'px-3 py-2 text-muted small';
            emptyLi.textContent = 'No matching products found.';
            portal.replaceChildren(emptyLi);
            portal.style.display = 'block';
            repositionPortal();
            return;
        }

        const frag = document.createDocumentFragment();
        activeItems.forEach((prod, idx) => {
            const li = document.createElement('li');
            li.className = 'ip-item';
            li.setAttribute('role', 'option');

            const topRow = document.createElement('div');
            topRow.className = 'd-flex justify-content-between align-items-center gap-2';

            const nameSpan = document.createElement('span');
            nameSpan.className = 'fw-600 small text-truncate';
            nameSpan.textContent = prod.name || '';

            const stockVal = parseFloat(prod.current_stock ?? 0);
            const stockBadge = document.createElement('span');
            stockBadge.className = stockVal > 0 ? 'badge bg-success-subtle text-success border border-success-subtle' : 'badge bg-danger-subtle text-danger border border-danger-subtle';
            stockBadge.style.fontSize = '.7rem';
            stockBadge.textContent = 'Stock: ' + stockVal.toLocaleString('en-PK', { maximumFractionDigits: 2 })
                + (prod.base_uom_abbr ? ' ' + prod.base_uom_abbr : '');

            topRow.replaceChildren(nameSpan, stockBadge);

            const metaDiv = document.createElement('div');
            metaDiv.className = 'text-muted';
            metaDiv.style.fontSize = '.74rem';
            const basePrice = parseFloat(prod.base_sale_price || 0);
            const packInfo = (prod.packaging_uom_name && parseFloat(prod.packaging_factor || 1) > 1)
                ? ` · Pack: PKR ${parseFloat(prod.pack_sale_price || 0).toFixed(2)}/${prod.packaging_uom_name}`
                : '';
            metaDiv.textContent = `${prod.sku || 'No SKU'} · Price: PKR ${basePrice.toFixed(2)}/${prod.base_uom_name || 'unit'}${packInfo}`;

            li.replaceChildren(topRow, metaDiv);
            li.addEventListener('mouseenter', () => setActiveIndex(idx));
            li.addEventListener('mousedown', (e) => {
                e.preventDefault();
                selectProduct(row, input, prod);
            });
            frag.appendChild(li);
        });

        portal.replaceChildren(frag);
        portal.style.display = 'block';
        repositionPortal();
    }

    function queryProducts(input) {
        const row = input.closest('tr[data-li]');
        if (!row) return;
        const q    = input.value.trim();
        const whId = getWarehouseId();

        if (fetchCtrl) fetchCtrl.abort();
        fetchCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;

        const url = `product_lookup.php?q=${encodeURIComponent(q)}&warehouse_id=${encodeURIComponent(whId)}`;
        const fetchOpts = {
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': invoiceCsrfToken,
                'X-Requested-With': 'XMLHttpRequest'
            }
        };
        if (fetchCtrl) fetchOpts.signal = fetchCtrl.signal;

        fetch(url, fetchOpts)
            .then(res => {
                if (!res.ok) throw new Error(`HTTP ${res.status}: ${res.statusText}`);
                return res.json();
            })
            .then(data => {
                if (document.activeElement === input) {
                    renderPortal(input, row, data);
                }
            })
            .catch(err => {
                if (err && err.name === 'AbortError') return;
                console.error('Product lookup failed:', err);
            });
    }

    lineBody.addEventListener('focusin', (e) => {
        if (!e.target.classList || !e.target.classList.contains('product-search')) return;
        queryProducts(e.target);
    });

    lineBody.addEventListener('click', (e) => {
        if (!e.target.classList || !e.target.classList.contains('product-search')) return;
        if (portal.style.display === 'none' || activeInput !== e.target) {
            queryProducts(e.target);
        }
    });

    lineBody.addEventListener('input', (e) => {
        if (!e.target.classList || !e.target.classList.contains('product-search')) return;
        const input = e.target;
        const row   = input.closest('tr[data-li]');
        if (row) {
            const pidField = row.querySelector('.product-id-field');
            if (pidField) pidField.value = '';
            delete row.dataset.stock;
        }
        clearTimeout(debounceId);
        debounceId = setTimeout(() => queryProducts(input), 150);
    });

    lineBody.addEventListener('keydown', (e) => {
        if (!e.target.classList || !e.target.classList.contains('product-search')) return;
        const input = e.target;
        const row   = input.closest('tr[data-li]');

        if (e.key === 'Escape') {
            closePortal();
            return;
        }
        if (e.key === 'ArrowDown' && portal.style.display !== 'none' && activeItems.length) {
            e.preventDefault();
            setActiveIndex((activeIdx + 1) % activeItems.length);
            return;
        }
        if (e.key === 'ArrowUp' && portal.style.display !== 'none' && activeItems.length) {
            e.preventDefault();
            setActiveIndex((activeIdx - 1 + activeItems.length) % activeItems.length);
            return;
        }
        if (e.key === 'Enter') {
            e.preventDefault();
            if (portal.style.display !== 'none' && activeItems.length) {
                const chosen = activeItems[activeIdx >= 0 ? activeIdx : 0];
                selectProduct(row, input, chosen);
            } else {
                queryProducts(input);
            }
        }
    });

    document.addEventListener('mousedown', (e) => {
        if (portal.style.display === 'none') return;
        if (portal.contains(e.target) || e.target === activeInput) return;
        closePortal();
    });

    document.addEventListener('scroll', repositionPortal, true);
    window.addEventListener('resize', repositionPortal);
})();

document.getElementById('addLineBtn').addEventListener('click', () => addLine());
const reissueLines = <?= json_encode($reissue_lines, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
if (Array.isArray(reissueLines) && reissueLines.length > 0) {
    reissueLines.forEach(item => {
        addLine(item);
        const row = lineBody.lastElementChild;
        if (!row) return;
        row.dataset.stock = (item.current_stock !== undefined && item.current_stock !== null) ? item.current_stock : Infinity;
        const qInp = row.querySelector('.qty-input');
        if (qInp) qInp.value = item.qty ?? 1;
        const pInp = row.querySelector('.price-input');
        if (pInp && item.base_sale_price !== undefined) pInp.value = parseFloat(item.base_sale_price).toFixed(2);
        const bQty = row.querySelector('.bonus-qty-input');
        if (bQty) bQty.value = item.bonus_qty ?? 0;
        const bUom = row.querySelector('.bonus-uom-select');
        if (bUom && item.bonus_uom_id) bUom.value = String(item.bonus_uom_id);
        calcLineTotal(row);
    });
    recalcTotals();
} else {
    // Start with one empty line
    addLine();
}

// ── v12: Payment mode (Cash / Bank / Credit) ────────────────────────────────
(function () {
    const mode = document.getElementById('paymentMode');
    if (!mode) return;
    const cust = document.getElementById('customerSelect');
    const credit = mode.querySelector('option[value="credit"]');
    const bankGrp = document.getElementById('bankRefGroup');
    const hint = document.getElementById('paymentModeHint');
    let lastWalkin = null;
    function sync() {
        const walkin = !cust || !cust.value;
        credit.disabled = walkin;
        credit.hidden = walkin;
        if (walkin && mode.value === 'credit') mode.value = 'cash';
        if (lastWalkin !== walkin) {                  // sensible default when the party type changes
            mode.value = walkin ? 'cash' : 'credit';
            lastWalkin = walkin;
        }
        bankGrp.classList.toggle('d-none', mode.value !== 'bank');
        const bankAcc = document.getElementById('bankAccountGroup');
        if (bankAcc) bankAcc.classList.toggle('d-none', mode.value !== 'bank');
        hint.textContent = walkin ? 'Walk-in sales are settled in Cash or Bank.'
            : (mode.value === 'credit' ? 'Posted to the customer account (Accounts Receivable).' : 'Settled in full now; the Khata shows the bill and the payment.');
    }
    if (cust) cust.addEventListener('change', sync);
    mode.addEventListener('change', () => { lastWalkin = !cust || !cust.value; sync(); });
    sync();
    <?php if ($reissue_inv && !empty($reissue_inv['payment_mode'])): ?>
    const targetMode = <?= json_encode((string)$reissue_inv['payment_mode'], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    if (Array.from(mode.options).some(o => o.value === targetMode && !o.disabled)) {
        mode.value = targetMode;
        sync();
    }
    <?php endif; ?>
})();

// ── v12: Barcode scanner (keyboard wedge: digits + Enter) ───────────────────
(function () {
    const scan = document.getElementById('barcodeScanInput');
    if (!scan) return;
    const msg = document.getElementById('barcodeScanMsg');
    const flash = (row) => { if (!row) return; row.classList.add('table-success'); setTimeout(() => row.classList.remove('table-success'), 600); };
    const say = (t, ok) => { msg.textContent = t; msg.className = 'small text-nowrap ' + (ok ? 'text-success' : 'text-danger'); };
    scan.addEventListener('keydown', async (e) => {
        if (e.key !== 'Enter') return;
        e.preventDefault();                          // never submit the invoice on the scanner's Enter
        const code = scan.value.trim();
        scan.value = '';
        if (!code) return;
        try {
            const res = await fetch(`product_lookup.php?barcode=${encodeURIComponent(code)}&warehouse_id=${encodeURIComponent(getWarehouseId())}`, { credentials: 'same-origin' });
            const data = await res.json();
            const prod = Array.isArray(data) ? data[0] : null;
            if (!prod) { say('Not found: ' + code, false); return; }
            let row = Array.from(lineBody.querySelectorAll('tr')).find(r =>
                (r.querySelector('.product-id-field') || {}).value === String(prod.id) && (r.querySelector('.line-uom-type') || {}).value === 'base');
            if (row) {
                const q = row.querySelector('.qty-input');
                q.value = String((parseInt(q.value, 10) || 0) + 1);
                q.dispatchEvent(new Event('input', { bubbles: true }));
            } else {
                row = Array.from(lineBody.querySelectorAll('tr')).find(r => !(r.querySelector('.product-id-field') || {}).value);
                if (!row) { addLine(); row = lineBody.lastElementChild; }
                window._invoiceSelectProduct(row, prod);
                const q = row.querySelector('.qty-input'); q.value = '1';
                q.dispatchEvent(new Event('input', { bubbles: true }));
            }
            calcLineTotal(row);
            recalcTotals();
            flash(row);
            say('Added: ' + prod.name, true);
        } catch (err) {
            say('Scan failed — check connection', false);
        } finally {
            scan.focus();
        }
    });
})();
</script>
</div><!-- /#invoiceScope / .container-fluid -->

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
