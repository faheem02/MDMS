<?php
/**
 * modules/sales/sales_order_new.php — New Sales Order UI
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
require_permission('invoices.edit');
$cid = (int)$_SESSION['company_id'];

require_once __DIR__ . '/../../includes/access_map.php';
require_access(!empty($SO_EDIT) ? 'sales.sales_orders.edit' : 'sales.sales_orders.create'); // v10 LAW 2; v13.6 edit mode via sales_order_edit.php
$SO_EDIT = $SO_EDIT ?? null;
$show_scanner = !empty(feature_flag($cid, 'barcode_scanner'));   // v13.6 N-1

$pdo = get_pdo();

$activeSchemes = [];
if (!empty(feature_flag($cid, 'bogo_schemes'))) {
    $schemeStmt = $pdo->prepare("
        SELECT id, name, rule_type, product_id, category_id, 
               threshold_qty, reward_bonus_qty, reward_product_id
        FROM discount_schemes 
        WHERE company_id = ? AND is_active = 1 
          AND (start_date IS NULL OR start_date <= CURDATE()) 
          AND (end_date IS NULL OR end_date >= CURDATE())
    ");
    $schemeStmt->execute([$cid]);
    $activeSchemes = $schemeStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Customers — include area warehouse_id for dynamic routing
$custs = $pdo->prepare(
    'SELECT c.id, c.name, c.phone, c.balance, a.warehouse_id
     FROM customers c
     LEFT JOIN areas a ON c.area_id = a.id
     WHERE c.company_id = ? AND c.is_active = 1
     ORDER BY c.name'
);
$custs->execute([$cid]); $customers = $custs->fetchAll();

// v13.6 P3-8: credit exposure badge data (AR from GL 1200 + open confirmed SOs, one grouped query each)
$credit_map = [];
if (!empty(feature_flag($cid, 'credit_limit_enforcement'))) {
    $exclude = (int)($SO_EDIT['so']['id'] ?? 0);
    $lim = $pdo->prepare('SELECT id, credit_limit FROM customers WHERE company_id = ? AND is_active = 1 AND credit_limit IS NOT NULL');
    $lim->execute([$cid]);
    foreach ($lim->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) { $credit_map[(int)$k] = ['limit' => (float)$v, 'ar' => 0.0, 'so' => 0.0]; }
    if ($credit_map) {
        $ar = $pdo->prepare("SELECT l.entity_id, SUM(l.debit - l.credit) FROM journal_entry_lines l
                               JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id AND a.account_code = '1200'
                              WHERE l.company_id = ? AND l.entity_type = 'customer' GROUP BY l.entity_id");
        $ar->execute([$cid]);
        foreach ($ar->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) { if (isset($credit_map[(int)$k])) $credit_map[(int)$k]['ar'] = round((float)$v, 2); }
        $osq = $pdo->prepare("SELECT so.customer_id, SUM(GREATEST(soi.qty - soi.invoiced_qty, 0) / soi.qty
                                    * (soi.line_total - (CASE WHEN ? = 'net' THEN soi.line_total / (1 + (COALESCE(soi.gst_percent,0) + COALESCE(soi.further_tax_percent,0)) / 100)
                                                            ELSE soi.line_total END) * COALESCE(soi.wht_percent, 0) / 100))
                                FROM sales_orders so JOIN sales_order_items soi ON soi.sales_order_id = so.id
                               WHERE so.company_id = ? AND so.id <> ? AND so.status IN ('confirmed','partially_invoiced') AND soi.qty > 0
                               GROUP BY so.customer_id");
        $osq->execute([company_wht_base($pdo, $cid), $cid, $exclude]);
        foreach ($osq->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) { if (isset($credit_map[(int)$k])) $credit_map[(int)$k]['so'] = round((float)$v, 2); }
    }
}

$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));

// Warehouses
$whs = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id=? AND is_active=1 ORDER BY is_default DESC, name');
$whs->execute([$cid]); $warehouses = $whs->fetchAll();
$default_wh = !empty($warehouses) ? $warehouses[0]['id'] : 0;

// Branches
$brs = $pdo->prepare('SELECT id, name FROM branches WHERE company_id=? AND is_active=1 ORDER BY name');
$brs->execute([$cid]); $branches = $brs->fetchAll();
$default_br = !empty($branches) ? $branches[0]['id'] : 0;

$page_title = 'New Sales Order';
// v8: transactional tax/discount UI gates (server enforces the same flags on save)
$show_pack  = !empty(feature_flag($cid, 'packaging_uom'));
$show_bonus = !empty(feature_flag($cid, 'manual_bonus_qty'));
$show_tax   = tax_ui_enabled((int)$_SESSION['company_id']);
$show_disc  = discount_ui_enabled((int)$_SESSION['company_id']);
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<style>
/* Density Scale (~20% smaller) */
#sales_orderScope { font-size: 0.85rem; }
#sales_orderScope .table td, #sales_orderScope .table th { padding: 0.3rem 0.4rem; vertical-align: middle; }
#sales_orderScope .form-control-sm, #sales_orderScope .form-select-sm { font-size: 0.85rem; padding: 0.2rem 0.4rem; height: auto; }
#sales_orderScope .card-body { font-size: 0.85rem; }
#sales_orderScope .product-search { width: 100%; min-width: 0; }
#soProductPortal {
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
#soProductPortal .sp-item {
    padding: 0.45rem 0.75rem;
    cursor: pointer;
    border-bottom: 1px solid var(--border-color, rgba(0, 0, 0, 0.06));
}
#soProductPortal .sp-item:last-child { border-bottom: 0; }
#soProductPortal .sp-item:hover,
#soProductPortal .sp-item.active {
    background: rgba(160, 115, 2, 0.14);
}
</style>

<div class="container-fluid px-3" id="sales_orderScope">

<div class="page-header">
    <h1 class="page-title">
        <a href="sales_orders_list.php" class="text-decoration-none text-muted me-2"><i class="bi bi-arrow-left"></i></a>
        <i class="bi bi-file-earmark-plus"></i> <?= $SO_EDIT ? 'Edit Draft ' . e($SO_EDIT['so']['so_number']) : 'New Sales Order' ?>
    </h1>
</div>

<form method="POST" action="sales_order_save.php" id="sales_orderForm">
    <?= form_nonce_field() ?>
    <?php if ($SO_EDIT): ?><input type="hidden" name="sales_order_id" value="<?= (int)$SO_EDIT['so']['id'] ?>"><?php endif; ?>

<!-- Header -->
<div class="form-section mb-3">
    <div class="form-section-title"><i class="bi bi-info-circle text-primary"></i> Sales Order Header</div>
    <?php if (!$has_multi_wh): ?>
    <input type="hidden" name="warehouse_id" id="warehouse_id" value="<?= e($default_wh) ?>">
    <?php endif; ?>
    <div class="mdms-auto-grid">
        <div>
            <label class="form-label">Customer <small class="text-muted">(leave blank for walk-in)</small></label>
            <select name="customer_id" id="customerSelect" class="form-select"
                    autocomplete="off"
                    data-mdms-combobox="customer"
                    data-pinned-first="1"
                    data-placeholder="Search customer by name, ID, or phone…">
                <option value="" <?= empty($SO_EDIT['so']['customer_id']) ? 'selected' : '' ?>>— Walk-in Customer —</option>
                <?php foreach ($customers as $c): ?>
                <option value="<?= e($c['id']) ?>" <?= ($SO_EDIT && (int)$SO_EDIT['so']['customer_id'] === (int)$c['id']) ? 'selected' : '' ?> data-balance="<?= e($c['balance']) ?>" data-warehouse="<?= $c['warehouse_id'] ?? '' ?>" data-code="<?= e($c['id']) ?>" data-phone="<?= e($c['phone'] ?? '') ?>"><?= htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
            <div id="creditBadge" class="small mt-1" aria-live="polite"></div>
        </div>
        <div>
            <label class="form-label">Sales Order Date <span class="text-danger">*</span></label>
            <input type="date" name="sales_order_date" class="form-control" required value="<?= e($SO_EDIT['so']['order_date'] ?? date('Y-m-d')) ?>">
        </div>
        <div>
            <label class="form-label">Delivery Due</label>
            <input type="date" name="delivery_due_date" class="form-control" value="<?= e($SO_EDIT ? (string)($SO_EDIT['so']['delivery_due_date'] ?? '') : date('Y-m-d', strtotime('+3 days'))) ?>">
        </div>
        <?php if ($has_multi_wh): ?>
        <div>
            <label class="form-label">Warehouse <span class="text-danger">*</span></label>
            <select name="warehouse_id" id="warehouse_id" class="form-select" data-default-warehouse="<?= e($default_wh) ?>" required>
                <?php foreach ($warehouses as $wh): ?>
                <option value="<?= e($wh['id']) ?>" <?= $wh['id'] == ($SO_EDIT['so']['warehouse_id'] ?? $default_wh) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($wh['name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div>
            <label class="form-label">Branch <span class="text-danger">*</span></label>
            <select name="branch_id" class="form-select" required>
                <?php foreach ($branches as $br): ?>
                <option value="<?= e($br['id']) ?>" <?= $br['id'] == ($SO_EDIT['so']['branch_id'] ?? $default_br) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($br['name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
</div>

<!-- Line Items -->
<div class="invoice-lines mb-3" id="lineItemsContainer">
    <div id="hydrateWarn" class="alert alert-warning small m-2 d-none" role="alert"></div>
    <?php if ($show_scanner): ?>
    <div class="p-2 border-bottom d-flex align-items-center gap-2 scan-bar">
        <i class="bi bi-upc-scan fs-5 text-primary" aria-hidden="true"></i>
        <label for="barcodeScanInput" class="visually-hidden">Scan barcode</label>
        <input type="text" id="barcodeScanInput" class="form-control" autocomplete="off" placeholder="Scan barcode or type code &amp; press Enter...">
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
                <?php if ($show_disc): ?><th style="width:62px">Std%</th><?php endif; ?>
                <?php if ($show_disc): ?><th style="width:62px">Extra%</th><?php endif; ?>
                <?php if ($show_tax): ?><th style="width:58px">GST%</th><?php endif; ?>
                <?php if ($show_tax): ?><th style="width:58px">FT%</th><?php endif; ?>
                <?php if ($show_tax): ?><th style="width:58px">WHT%</th><?php endif; ?>
                <th style="width:100px" class="text-end">Line Total</th>
                <th style="width:36px"></th>
            </tr>
        </thead>
        <tbody id="lineBody">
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
            <textarea name="notes" class="form-control" rows="3" placeholder="Optional notes for customer..."><?= e((string)($SO_EDIT['so']['notes'] ?? '')) ?></textarea>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card">
            <div class="card-body">
                <table class="table table-sm mb-3">
                    <tr><td class="text-muted-sm">Subtotal (after discounts)</td><td class="text-end fw-600" id="totalSubtotal">PKR 0.00</td></tr>
                    <?php if ($show_disc): ?><tr><td class="text-muted-sm">Total Discount</td><td class="text-end text-danger" id="totalDiscount">- PKR 0.00</td></tr><?php endif; ?>
                    <?php if ($show_tax): ?><tr><td class="text-muted-sm">GST + Further Tax</td><td class="text-end" id="totalTax">+ PKR 0.00</td></tr><?php endif; ?>
                    <tr class="border-top"><td class="fw-700">Total Amount</td><td class="text-end fw-700 fs-6" id="totalAmount">PKR 0.00</td></tr>
                    <?php if ($show_tax): ?><tr><td class="text-muted-sm">WHT Deduction (Reference)</td><td class="text-end text-danger" id="totalWHT">- PKR 0.00</td></tr><?php endif; ?>
                </table>
                <button type="submit" class="btn btn-primary w-100 fw-600 py-2" id="saveBtn">
                    <i class="bi bi-check-circle me-1"></i> <?= $SO_EDIT ? 'Update Draft' : 'Save as Draft' ?>
                </button>
            </div>
        </div>
    </div>
</div>

</form>

<script src="<?= BASE_URL ?>/assets/js/doc_lines.js?v=136"></script>
<script>
const showTax   = <?= $show_tax   ? 'true' : 'false' ?>;
const showDisc  = <?= $show_disc  ? 'true' : 'false' ?>;
const showPack  = <?= $show_pack  ? 'true' : 'false' ?>;
const showBonus = <?= $show_bonus ? 'true' : 'false' ?>;
const activeSchemes = <?= json_encode($activeSchemes, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
let lineIndex = 0;
const lineBody = document.getElementById('lineBody');

// ── Area→Warehouse Auto-Routing ─────────────────────────────────────────────
(function () {
    const custSel  = document.getElementById('customer_id')
                  || document.getElementById('customerSelect')
                  || document.querySelector('select[name="customer_id"]');
    const whSelect = document.getElementById('warehouse_id');
    if (!custSel || !whSelect || whSelect.tagName !== 'SELECT') return;

    const defaultWh = whSelect.getAttribute('data-default-warehouse') || '';

    custSel.addEventListener('change', function () {
        const opt  = this.options[this.selectedIndex];
        const whId = opt ? (opt.getAttribute('data-warehouse') || '').trim() : '';
        whSelect.value = (whId !== '' && whId !== '0') ? whId : defaultWh;
    });
})();

function fmt(n) {
    return 'PKR ' + parseFloat(n || 0).toLocaleString('en-PK', {minimumFractionDigits: 2, maximumFractionDigits: 2});
}

function normalise(selectedUom, qty, looseQty, factor, inputPrice) {
    const f = Math.max(1, factor);
    let baseQty, basePrice;
    if (selectedUom === 'packaging') {
        baseQty   = qty * f + looseQty;
        basePrice = inputPrice / f;
    } else {
        baseQty   = qty + looseQty;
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
    const stdDisc   = mdmsNum(row, '.std-disc-input');
    const extraDisc = mdmsNum(row, '.extra-disc-input');
    const gst       = mdmsNum(row, '.gst-input');
    const ft        = mdmsNum(row, '.ft-input');

    const selectedUom = uomSel ? uomSel.value : 'base';
    const factor      = parseFloat((uomSel && uomSel.selectedOptions[0]) ? uomSel.selectedOptions[0].dataset.factor || 1 : 1);

    const { baseQty, basePrice } = normalise(selectedUom, qty, looseQty, factor, inputPrice);

    let schemeHtml = '';
    const pid = row.querySelector('.product-id-field') ? row.querySelector('.product-id-field').value : null;
    const catId = row.dataset.categoryId || null;
    if (activeSchemes && activeSchemes.length > 0 && pid) {
        for (let s of activeSchemes) {
            if ((s.product_id && s.product_id == pid) || (s.category_id && s.category_id == catId) || (!s.product_id && !s.category_id)) {
                let thres = parseFloat(s.threshold_qty);
                if (baseQty >= thres) {
                    let mult = Math.floor(baseQty / thres);
                    let reward = mult * parseFloat(s.reward_bonus_qty);
                    schemeHtml = '<i class="bi bi-gift me-1"></i>Auto Scheme: +' + reward + ' (Free)';
                    break;
                }
            }
        }
    }
    const indicator = row.querySelector('.scheme-indicator');
    if (indicator) {
        indicator.innerHTML = schemeHtml;
    }

    const gross     = baseQty * basePrice;
    const discFactor= 1 - (stdDisc + extraDisc) / 100;
    const net       = gross * discFactor;
    const lineTotal = net * (1 + gst / 100 + ft / 100);

    row.querySelector('.line-total-cell').textContent = fmt(lineTotal);
    // v13.6 P3-8: stock badge (warehouse stock from product_lookup, base units)
    const sb = row.querySelector('.stock-badge');
    if (sb) {
        const st = row.dataset.stock;
        if (pid && st !== undefined && st !== '') {
            const s = parseFloat(st) || 0;
            sb.textContent = 'Stock: ' + s.toLocaleString('en-PK', {maximumFractionDigits: 2}) + (baseQty > s + 1e-9 ? ' — short ' + (baseQty - s).toLocaleString('en-PK', {maximumFractionDigits: 2}) : '');
            sb.className = 'stock-badge small ' + (baseQty > s + 1e-9 ? 'text-danger fw-600' : 'text-muted');
        } else { sb.textContent = ''; }
    }
    return { gross, net, lineTotal, discAmt: gross - net, taxAmt: lineTotal - net, baseQty, basePrice };
}

function recalcTotals() {
    let subtotal = 0, discAmt = 0, taxAmt = 0, lineTotal = 0, whtAmt = 0;
    let hasLines = false;
    const custEl = document.getElementById('customerSelect') || document.querySelector('select[name="customer_id"]');
    const hasCust = !!(custEl && custEl.value);

    document.querySelectorAll('#lineBody tr[data-li]').forEach(row => {
        hasLines = true;
        const c  = calcLineTotal(row);
        subtotal += c.net;
        discAmt  += c.discAmt;
        taxAmt   += c.taxAmt;
        lineTotal+= c.lineTotal;

        const wht = hasCust ? mdmsNum(row, '.wht-input') : 0;
        whtAmt   += window.mdmsWht(c.net, c.lineTotal - c.net, 0, wht);   // v13.6 P3-7 shared engine
    });

    document.getElementById('saveBtn').disabled = !hasLines;

    const r2           = n => Math.round(n * 100) / 100;
    const roundedSub   = r2(subtotal);
    const roundedDisc  = r2(discAmt);
    const roundedTax   = r2(taxAmt);
    const roundedTotal = r2(roundedSub + roundedTax);
    const roundedWht   = r2(whtAmt);

    document.getElementById('totalSubtotal').textContent   = fmt(roundedSub);
    (document.getElementById('totalDiscount') || {}).textContent   = '- ' + fmt(roundedDisc);
    (document.getElementById('totalTax') || {}).textContent        = '+ ' + fmt(roundedTax);
    document.getElementById('totalAmount').textContent     = fmt(roundedTotal);
    (document.getElementById('totalWHT') || {}).textContent        = '- ' + fmt(roundedWht);
    soCreditBadge(r2(roundedTotal - roundedWht));
}

// v13.6 P3-8: live credit-exposure badge (drafts are not exposure; the binding check runs on Confirm)
const creditMap = <?= json_encode((object)$credit_map, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
function soCreditBadge(orderNet) {
    const el = document.getElementById('creditBadge');
    const cs = document.querySelector('select[name="customer_id"]');
    if (!el || !cs) return;
    const c = creditMap[String(cs.value || '')];
    if (!c) { el.textContent = ''; return; }
    const exp = c.ar + c.so, after = exp + (orderNet || 0), avail = c.limit - after;
    el.innerHTML = '<span class="badge ' + (avail < -0.005 ? 'bg-danger' : (avail < c.limit * 0.1 ? 'bg-warning text-dark' : 'bg-success')) + '">Credit</span> '
        + 'Limit ' + fmt(c.limit) + ' · Exposure ' + fmt(exp) + ' · After this order ' + fmt(after)
        + (avail < -0.005 ? ' <strong class="text-danger">— over limit by ' + fmt(-avail) + '</strong>' : '');
}
document.addEventListener('change', e => { if (e.target && e.target.name === 'customer_id') recalcTotals(); });

function populateUomSelect(uomSel, prod) {
    uomSel.innerHTML = '';
    const baseOpt = document.createElement('option');
    baseOpt.value         = 'base';
    baseOpt.dataset.price = prod.base_sale_price;
    baseOpt.dataset.factor= 1;
    baseOpt.dataset.uomId = prod.base_uom_id;
    baseOpt.textContent   = prod.base_uom_name || 'Base';
    uomSel.appendChild(baseOpt);

    if (prod.packaging_uom_id && prod.packaging_factor > 1) {
        const pkgOpt = document.createElement('option');
        pkgOpt.value         = 'packaging';
        pkgOpt.dataset.price = prod.pack_sale_price;
        pkgOpt.dataset.factor= prod.packaging_factor;
        pkgOpt.dataset.uomId = prod.packaging_uom_id;
        pkgOpt.textContent   = prod.packaging_uom_name || 'Pack';
        uomSel.appendChild(pkgOpt);
    }
}

function populateBonusUomSelect(row, prod) {
    const bonusSel = row.querySelector('.bonus-uom-select');
    if (!bonusSel) return;
    bonusSel.innerHTML = '';

    const baseOpt = document.createElement('option');
    baseOpt.value       = prod.base_uom_id || '';
    baseOpt.textContent = prod.base_uom_name || 'Base';
    bonusSel.appendChild(baseOpt);

    if (showPack && prod.packaging_uom_id && parseFloat(prod.packaging_factor || 1) > 1) {
        const pkgOpt = document.createElement('option');
        pkgOpt.value       = prod.packaging_uom_id;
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

    if (priceInp && selOpt && selOpt.dataset.price) {
        priceInp.value = parseFloat(selOpt.dataset.price).toFixed(2);
    }
    if (selOpt && selOpt.dataset.uomId) {
        row.querySelector('.line-uom-id-field').value = selOpt.dataset.uomId;
    }
    recalcTotals();
}

function addLine(productData) {
    const i = lineIndex++;
    const p = productData || {};
    const tr = document.createElement('tr');
    tr.dataset.li = i;
    tr.dataset.categoryId = p.category_id || '';
    if (p.id && p.current_stock !== undefined) tr.dataset.stock = p.current_stock;   // v13.6 P3-8

    const uomHtml = showPack ? `<td><select class="form-select form-select-sm line-uom" title="Unit of Measure"><option value="base" data-price="0" data-factor="1">Base</option></select></td>` : '';
    const looseCellHtml = showPack ? `<td><input type="number" class="form-control form-control-sm px-1 loose-input" name="lines[${i}][loose_qty]" value="0" min="0" step="1" style="min-width:62px" disabled oninput="this.value=this.value.replace(/[^0-9]/g,'')||'0'"></td>` : '';
    const looseHiddenHtml = showPack ? '' : `<input type="hidden" class="loose-input" name="lines[${i}][loose_qty]" value="0">`;
    const hasPkgBonus = showPack && p.packaging_uom_id && parseFloat(p.packaging_factor || 1) > 1;
    const bonusHtml = showBonus ? `<td style="min-width: 160px;"><div class="input-group input-group-sm"><input type="number" name="lines[${i}][bonus_qty]" class="form-control px-1 text-center bonus-qty-input" value="0" min="0" step="any"><select name="lines[${i}][bonus_uom_id]" class="form-select px-0 text-center bonus-uom-select" style="max-width: 75px;"><option value="${p.base_uom_id||''}">${p.base_uom_name || 'Base'}</option>${hasPkgBonus ? `<option value="${p.packaging_uom_id}">${p.packaging_uom_name || 'Pack'}</option>` : ''}</select></div><div class="scheme-indicator text-success small fw-semibold mt-1" style="min-height: 18px;"></div></td>` : '';

    tr.innerHTML = `
        <td>
            <input type="text" class="form-control form-control-sm product-search" placeholder="Search product…"
                   value="${p.name||''}" autocomplete="off">
            <div class="stock-badge small text-muted"></div>
            <input type="hidden" class="product-id-field" name="lines[${i}][product_id]" value="${p.id||''}">
            <input type="hidden" class="base-uom-id-field" name="lines[${i}][base_uom_id]" value="${p.base_uom_id||''}">
            <input type="hidden" class="line-uom-type" name="lines[${i}][line_uom]" value="base">
            <input type="hidden" class="line-uom-id-field" name="lines[${i}][uom_id]" value="${p.base_uom_id||''}">
            ${looseHiddenHtml}
        </td>
        ${uomHtml}
        <td><input type="number" class="form-control form-control-sm px-1 qty-input" name="lines[${i}][qty]" value="1" min="1" step="1" style="min-width:62px" oninput="this.value=this.value.replace(/[^0-9]/g,'')||'0'"></td>
        ${looseCellHtml}
        ${bonusHtml}
        
        <!-- We keep pricing inputs for UX calculation, but backend strictly re-fetches! -->
        <td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 price-input" value="${p.base_sale_price||'0.00'}" readonly tabindex="-1" style="min-width:80px;"></td>
        ${showDisc ? `<td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 std-disc-input" value="${p.standard_discount_percent||0}" readonly tabindex="-1" style="min-width:58px;"></td>` : ''}
        ${showDisc ? `<td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 extra-disc-input" value="${p.extra_discount_percent||0}" readonly tabindex="-1" style="min-width:58px;"></td>` : ''}
        ${showTax ? `<td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 gst-input" value="${p.gst_percent||0}" readonly tabindex="-1" style="min-width:54px;"></td>` : ''}
        ${showTax ? `<td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 ft-input" value="${p.further_tax_percent||0}" readonly tabindex="-1" style="min-width:54px;"></td>` : ''}
        ${showTax ? `<td><input type="number" class="form-control form-control-sm bg-light text-dark px-1 wht-input" value="${p.wht_percent||0}" readonly tabindex="-1" style="min-width:54px;"></td>` : ''}
        
        <td class="line-total-cell text-end fw-600">PKR 0.00</td>
        <td><button type="button" class="btn btn-icon btn-outline-danger btn-sm remove-line-btn"><i class="bi bi-x-lg"></i></button></td>
    `;
    lineBody.appendChild(tr);

    const uomSel = tr.querySelector('.line-uom');
    if (p.id) {
        if (uomSel) populateUomSelect(uomSel, p);
        populateBonusUomSelect(tr, p);
        applyUomChange(tr);
    }

    if (uomSel) {
        uomSel.addEventListener('change', () => {
            tr.querySelector('.line-uom-type').value = uomSel.value;
            applyUomChange(tr);
        });
    }

    tr.querySelectorAll('input[type=number]:not([readonly])').forEach(inp => {
        inp.addEventListener('input', recalcTotals);
    });

    tr.querySelector('.remove-line-btn').addEventListener('click', () => {
        if (window._soPortalCloseForRow) window._soPortalCloseForRow(tr);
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
    const soCsrfToken = (document.querySelector('meta[name="csrf-token"]') || {}).content
        || <?= json_encode($_SESSION['csrf_token'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const portal = document.createElement('ul');
    portal.id = 'soProductPortal';
    portal.setAttribute('role', 'listbox');
    document.body.appendChild(portal);

    let activeInput = null;
    let activeRow   = null;
    let activeItems = [];
    let activeIdx   = -1;
    let debounceId  = null;
    let fetchCtrl   = null;

    function getWarehouseId() {
        const el = document.getElementById('warehouse_id') || document.querySelector('[name="warehouse_id"]');
        return el ? String(el.value || '').trim() : '';
    }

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

    window._soPortalCloseForRow = function (row) {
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
        const width = Math.min(vw - 16, Math.max(rect.width, 320));
        const left = Math.max(8, Math.min(rect.left, vw - width - 8));
        const spaceBelow = vh - rect.bottom - 10;
        const spaceAbove = rect.top - 10;

        portal.style.width = width + 'px';
        portal.style.left  = left + 'px';

        if (spaceBelow >= 150 || spaceBelow >= spaceAbove) {
            portal.style.top       = (rect.bottom + 3) + 'px';
            portal.style.bottom    = 'auto';
            portal.style.maxHeight = Math.max(120, Math.min(220, spaceBelow)) + 'px';
        } else {
            portal.style.top       = 'auto';
            portal.style.bottom    = (vh - rect.top + 3) + 'px';
            portal.style.maxHeight = Math.max(120, Math.min(220, spaceAbove)) + 'px';
        }
    }

    function setActiveIndex(nextIdx) {
        const nodes = portal.querySelectorAll('.sp-item');
        nodes.forEach(n => n.classList.remove('active'));
        activeIdx = nextIdx;
        if (activeIdx >= 0 && nodes[activeIdx]) {
            nodes[activeIdx].classList.add('active');
            nodes[activeIdx].scrollIntoView({ block: 'nearest' });
        }
    }

    function selectProduct(row, input, prod) {
        if (!row || !input || !prod) return;
        const pidField = row.querySelector('.product-id-field');
        const uomSel   = row.querySelector('.line-uom');

        input.value = prod.name || '';
        if (pidField) pidField.value = prod.id || '';
        row.dataset.categoryId = prod.category_id ?? '';
        row.dataset.stock = (prod.current_stock !== undefined) ? prod.current_stock : '';   // v13.6 P3-8

        row.querySelector('.base-uom-id-field').value = prod.base_uom_id || '';
        row.querySelector('.line-uom-type').value     = 'base';
        row.querySelector('.line-uom-id-field').value = prod.base_uom_id || '';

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

        mdmsSet(row, '.std-disc-input', prod.standard_discount_percent || 0);
        mdmsSet(row, '.extra-disc-input', prod.extra_discount_percent || 0);
        mdmsSet(row, '.gst-input', prod.gst_percent || 0);
        mdmsSet(row, '.ft-input', prod.further_tax_percent || 0);
        mdmsSet(row, '.wht-input', prod.wht_percent || 0);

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
            li.className = 'sp-item';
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
            metaDiv.textContent = `${prod.sku || 'No SKU'} · Base: PKR ${basePrice.toFixed(2)}/${prod.base_uom_name || 'unit'}${packInfo}`;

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
        const q        = input.value.trim();
        const whId     = getWarehouseId();
        const cidParam = (document.getElementById('customerSelect') || {}).value || '';

        if (fetchCtrl) fetchCtrl.abort();
        fetchCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;

        let url = `product_lookup.php?q=${encodeURIComponent(q)}&warehouse_id=${encodeURIComponent(whId)}`;
        if (cidParam) url += `&customer_id=${encodeURIComponent(cidParam)}`;
        const fetchOpts = {
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': soCsrfToken,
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
            delete row.dataset.categoryId;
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
// v13.6: shared scanner (N-1) + exact edit hydration (A2)
const _docWh = () => { const el = document.getElementById('warehouse_id') || document.querySelector('[name="warehouse_id"]'); return el ? el.value : ''; };
mdmsBarcodeScanner({ lineBody, lookupUrl: 'product_lookup.php', warehouseId: _docWh, addLine, recalc: recalcTotals });
<?php if ($SO_EDIT): ?>
mdmsHydrateLines({ lineBody, lookupUrl: 'product_lookup.php', warehouseId: _docWh, addLine, recalc: recalcTotals,
                   lines: <?= json_encode($SO_EDIT['lines'], JSON_HEX_TAG | JSON_HEX_AMP) ?>, warnEl: document.getElementById('hydrateWarn') });
<?php else: ?>
addLine();
<?php endif; ?>
</script>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
