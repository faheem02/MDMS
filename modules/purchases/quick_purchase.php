<?php
declare(strict_types=1);
/**
 * modules/purchases/quick_purchase.php — Quick Purchase UI
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('customers_suppliers'); require_permission('purchases.quick_purchase.create');

$cid = (int)($_SESSION['company_id'] ?? 0);

// Tier 2 restriction: if this company has Procurement (formal PO workflow),
// Quick Purchase must be explicitly permitted via the feature flag.
if (module_active('procurement') && !feature_flag($cid, 'quick_purchase')) {
    // v10 LAW 2: create is 403 when the flag is off; history stays in Purchase History (read-only)
    http_response_code(403);
    exit('Quick Purchase is disabled for your organization. Existing quick purchases remain viewable in Purchase History.');
}

$pdo = get_pdo();

// Pre-load lookup data
$sup_stmt = $pdo->prepare('SELECT id, name, phone, balance FROM suppliers WHERE company_id = ? AND is_active = 1 ORDER BY name');
$sup_stmt->execute([$cid]); $suppliers = $sup_stmt->fetchAll();

// Warehouses
$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
$show_pack    = !empty(feature_flag($cid, 'packaging_uom'));
require_once __DIR__ . '/../../includes/bank_engine.php';
$bank_opts    = bank_enabled($cid) ? bank_list($pdo, $cid) : [];
$whs = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id=? AND is_active=1 ORDER BY is_default DESC, name');
$whs->execute([$cid]); $warehouses = $whs->fetchAll();
$default_wh = !empty($warehouses) ? $warehouses[0]['id'] : 0;
$show_tax      = tax_ui_enabled((int)$cid);
$show_disc     = discount_ui_enabled((int)$cid);
$show_bonus    = !empty(feature_flag($cid, 'manual_bonus_qty'));

$page_title = 'Quick Purchase';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<style>
/* ── UI Density Scale (~20% smaller) ──────────────────────── */
#purchaseScope {
    font-size: 0.85rem;
}
#purchaseScope .table td,
#purchaseScope .table th {
    padding: 0.3rem 0.4rem;
    vertical-align: middle;
}
#purchaseScope .form-control-sm,
#purchaseScope .form-select-sm {
    font-size: 0.85rem;
    padding: 0.2rem 0.4rem;
    height: auto;
}
#purchaseScope .card-body {
    font-size: 0.85rem;
}
#purchaseScope .product-search {
    width: 100%;        /* fills the Product <td> without pushing columns */
    min-width: 0;       /* prevents flex blowout */
}
/* ── Portal dropdown (attached to document.body to avoid table clipping) ── */
#qpProductPortal {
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
#qpProductPortal .qp-item {
    padding: 0.45rem 0.75rem;
    cursor: pointer;
    border-bottom: 1px solid var(--border-color, rgba(0, 0, 0, 0.06));
}
#qpProductPortal .qp-item:last-child {
    border-bottom: 0;
}
#qpProductPortal .qp-item:hover,
#qpProductPortal .qp-item.active {
    background: rgba(160, 115, 2, 0.14);
}
</style>

<div class="container-fluid px-3" id="purchaseScope">

<div class="page-header">
    <h1 class="page-title">
        <i class="bi bi-cart-plus"></i> Quick Purchase
    </h1>
</div>

<form method="POST" action="quick_purchase_save.php" id="purchaseForm">
    <?= form_nonce_field() /* v14 T1-M6 */ ?>

<!-- Header -->
<div class="form-section mb-3">
    <div class="form-section-title"><i class="bi bi-info-circle text-primary"></i> Purchase Header</div>
    <div class="mdms-auto-grid">
        <div>
            <label class="form-label" for="supplier_id">Supplier <small class="text-muted">(optional — leave blank for walk-in)</small></label>
            <select name="supplier_id" id="supplier_id" class="form-select"
                    autocomplete="off"
                    data-mdms-combobox="supplier"
                    data-pinned-first="1"
                    data-placeholder="Search supplier by name, ID, or phone…">
                <option value="" selected>— Walk-in / Counter Purchase —</option>
                <?php foreach ($suppliers as $s): ?>
                <option value="<?= e($s['id']) ?>" data-balance="<?= e($s['balance']) ?>" data-code="<?= e($s['id']) ?>" data-phone="<?= e($s['phone'] ?? '') ?>">
                    <?= htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label">Purchase Date <span class="text-danger">*</span></label>
            <input type="date" name="purchase_date" class="form-control" required value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>">
        </div>
        <div>
            <label class="form-label" for="qpPaymentMode">Payment Mode <span class="text-danger">*</span></label>
            <select name="payment_mode" id="qpPaymentMode" class="form-select" required>
                <option value="cash" selected>Cash</option>
                <option value="bank">Bank / Wallet</option>
                <option value="credit" disabled hidden>Credit (on account)</option>
            </select>
            <div class="form-text" id="qpPaymentModeHint">Walk-in purchases are settled immediately in Cash or Bank.</div>
        </div>
        <?php if ($bank_opts): ?>
        <div class="d-none" id="qpBankAccountGroup">
            <label class="form-label" for="qpBankAccountId">Bank / Wallet</label>
            <?= bank_select($bank_opts, 'bank_account_id', null, 'qpBankAccountId') ?>
        </div>
        <?php endif; ?>
        <?php if ($has_multi_wh): ?>
        <div>
            <label class="form-label">Warehouse <span class="text-danger">*</span></label>
            <select name="warehouse_id" id="warehouse_id" class="form-select" required>
                <?php foreach ($warehouses as $wh): ?>
                <option value="<?= e($wh['id']) ?>" <?= $wh['id'] == $default_wh ? 'selected' : '' ?>>
                    <?= htmlspecialchars($wh['name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Line Items -->
<div class="invoice-lines mb-3" id="lineItemsContainer">
    <?php if (!empty(feature_flag((int)$_SESSION['company_id'], 'barcode_scanner'))): /* v13.6 N-1 */ ?>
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
                <th style="width:120px">Bonus</th>
                <?php endif; ?>
                <th style="width:95px">Unit Cost</th>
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
            <textarea name="notes" class="form-control" rows="3" placeholder="Optional notes…"></textarea>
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
                    <tr class="border-top"><td class="fw-700">Purchase Total</td><td class="text-end fw-700 fs-6" id="totalAmount">PKR 0.00</td></tr>
                    <?php if ($show_tax): ?>
                    <tr><td class="text-muted-sm">WHT Deduction (Unconfirmed)</td><td class="text-end text-danger" id="totalWHT">- PKR 0.00</td></tr>
                    <?php endif; ?>
                    <tr class="border-top table-active"><td class="fw-700 text-primary" id="totalPayableLabel">Paid Immediately (Cash / Bank)</td><td class="text-end fw-700 text-primary fs-5" id="totalPayable">PKR 0.00</td></tr>
                </table>
                <button type="submit" class="btn btn-primary w-100 fw-600 py-2" id="saveBtn">
                    <i class="bi bi-check-circle me-1"></i>Record Purchase
                </button>
            </div>
        </div>
    </div>
</div>

<div id="hiddenLineFields"></div>
</form>

<script src="<?= BASE_URL ?>/assets/js/doc_lines.js?v=136"></script>
<script>
const showTax   = <?= $show_tax   ? 'true' : 'false' ?>;
const showDisc  = <?= $show_disc  ? 'true' : 'false' ?>;
const showBonus = <?= $show_bonus ? 'true' : 'false' ?>;
const showPack  = <?= $show_pack  ? 'true' : 'false' ?>;
const qpCsrfToken = (document.querySelector('meta[name="csrf-token"]') || {}).content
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

function fmt(n) {
    return 'PKR ' + parseFloat(n || 0).toLocaleString('en-PK', {minimumFractionDigits: 2, maximumFractionDigits: 2});
}

function normalise(selectedUom, qty, looseQty, factor, inputCost) {
    const f = Math.max(1, factor);
    let baseQty, baseCost;
    if (selectedUom === 'packaging') {
        baseQty  = qty * f + looseQty;
        baseCost = inputCost / f;
    } else {
        baseQty  = qty + looseQty;
        baseCost = inputCost;
    }
    return { baseQty, baseCost };
}

function calcLineTotal(row) {
    const uomSel     = row.querySelector('.line-uom');
    const qty        = parseFloat(row.querySelector('.qty-input').value) || 0;
    const looseEl    = row.querySelector('.loose-input');
    const looseQty   = looseEl ? (parseFloat(looseEl.value) || 0) : 0;
    const inputCost  = parseFloat(row.querySelector('.price-input').value) || 0;
    const stdDiscEl  = row.querySelector('.std-disc-input');  const stdDisc  = stdDiscEl  ? (parseFloat(stdDiscEl.value)  || 0) : 0;
    const extraDiscEl= row.querySelector('.extra-disc-input'); const extraDisc= extraDiscEl ? (parseFloat(extraDiscEl.value) || 0) : 0;
    const gstEl      = row.querySelector('.gst-input');       const gst      = gstEl      ? (parseFloat(gstEl.value)      || 0) : 0;
    const ftEl       = row.querySelector('.ft-input');        const ft       = ftEl       ? (parseFloat(ftEl.value)       || 0) : 0;

    const selectedUom= uomSel ? uomSel.value : 'base';
    const factor     = parseFloat((uomSel && uomSel.selectedOptions[0]) ? uomSel.selectedOptions[0].dataset.factor || 1 : 1);

    const { baseQty, baseCost } = normalise(selectedUom, qty, looseQty, factor, inputCost);

    const r2 = n => Math.round((n + Number.EPSILON) * 100) / 100;
    const gross      = r2(baseQty * baseCost);
    const stdDiscAmt = r2(gross * (stdDisc / 100));
    const extDiscAmt = r2(gross * (extraDisc / 100));
    const net        = r2(gross - (stdDiscAmt + extDiscAmt));
    const gstAmt     = r2(net * (gst / 100));
    const ftAmt      = r2(net * (ft / 100));
    const lineTotal  = r2(net + gstAmt + ftAmt);

    const whtEl  = row.querySelector('.wht-input');
    const wht    = whtEl ? (parseFloat(whtEl.value) || 0) : 0;
    const whtAmt = r2(window.mdmsWht(net, gstAmt, ftAmt, wht));   // v13.6 N-2: same base as quick_purchase_save.php

    row.querySelector('.line-total-cell').textContent = fmt(lineTotal);
    return { gross, net, lineTotal, discAmt: r2(stdDiscAmt + extDiscAmt), taxAmt: r2(gstAmt + ftAmt), whtAmt, baseQty, baseCost };
}

function recalcTotals() {
    let subtotal = 0, discAmt = 0, taxAmt = 0, lineTotal = 0, whtAmt = 0;

    document.querySelectorAll('#lineBody tr[data-li]').forEach(row => {
        const c = calcLineTotal(row);
        subtotal += c.net;
        discAmt  += c.discAmt;
        taxAmt   += c.taxAmt;
        lineTotal+= c.lineTotal;
        whtAmt   += c.whtAmt;
    });

    const r2           = n => Math.round(n * 100) / 100;
    const roundedSub   = r2(subtotal);
    const roundedDisc  = r2(discAmt);
    const roundedTax   = r2(taxAmt);
    const roundedTotal = r2(roundedSub + roundedTax);
    const roundedWht   = r2(whtAmt);
    const payable      = r2(roundedTotal - roundedWht);

    document.getElementById('totalSubtotal').textContent   = fmt(roundedSub);
    const td = document.getElementById('totalDiscount'); if(td) td.textContent = '- ' + fmt(roundedDisc);
    const tt = document.getElementById('totalTax'); if(tt) tt.textContent = '+ ' + fmt(roundedTax);
    document.getElementById('totalAmount').textContent     = fmt(roundedTotal);
    const tw = document.getElementById('totalWHT'); if(tw) tw.textContent = '- ' + fmt(roundedWht);
    document.getElementById('totalPayable').textContent    = fmt(payable);
}

function populateUomSelect(uomSel, prod) {
    uomSel.innerHTML = '';
    const factor   = parseFloat(prod.packaging_factor) || 1;
    const baseCost = parseFloat(prod.base_purchase_cost ?? prod.base_cost_price ?? prod.cost_price ?? 0);

    const baseOpt = document.createElement('option');
    baseOpt.value         = 'base';
    baseOpt.dataset.price = baseCost;
    baseOpt.dataset.factor= 1;
    baseOpt.textContent   = prod.base_uom_name || 'Base';
    uomSel.appendChild(baseOpt);

    if (prod.packaging_uom_id && factor > 1) {
        const packCost = parseFloat(prod.pack_purchase_cost ?? prod.pack_cost_price ?? 0) > 0
            ? parseFloat(prod.pack_purchase_cost ?? prod.pack_cost_price ?? 0)
            : (baseCost * factor);
        const pkgOpt = document.createElement('option');
        pkgOpt.value         = 'packaging';
        pkgOpt.dataset.price = packCost;
        pkgOpt.dataset.factor= factor;
        pkgOpt.textContent   = prod.packaging_uom_name || 'Pack';
        uomSel.appendChild(pkgOpt);
    }
}

function populateBonusUom(row, prod) {
    const bonusSel = row.querySelector('.bonus-uom');
    if (!bonusSel) return;
    bonusSel.innerHTML = '';
    const baseOpt = document.createElement('option');
    baseOpt.value = 'base';
    baseOpt.textContent = (prod && prod.base_uom_name) ? prod.base_uom_name : 'Base';
    bonusSel.appendChild(baseOpt);
    if (showPack && prod && prod.packaging_uom_id && parseFloat(prod.packaging_factor || 1) > 1) {
        const pkgOpt = document.createElement('option');
        pkgOpt.value = 'packaging';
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

    const optPrice = parseFloat(selOpt ? selOpt.dataset.price : 0);
    const currentPrice = parseFloat(priceInp.value) || 0;
    const factor = parseFloat(selOpt ? selOpt.dataset.factor : 1) || 1;

    if (optPrice > 0) { 
        priceInp.value = optPrice.toFixed(2); 
    } else if (currentPrice > 0) {
        if (uomSel.value === 'packaging') {
            priceInp.value = (currentPrice * factor).toFixed(2);
        } else {
            priceInp.value = (currentPrice / factor).toFixed(2);
        }
    }

    recalcTotals();
}

function addLine(productData) {
    const i = lineIndex++;
    const p = productData || {};
    const tr = document.createElement('tr');
    tr.dataset.li = i;

    const uomHtml = showPack ? `<td><select class="form-select form-select-sm line-uom" title="Unit of Measure"><option value="base" data-price="0" data-factor="1">Base</option></select></td>` : '';
    const looseCellHtml = showPack ? `<td><input type="number" class="form-control form-control-sm px-1 loose-input" name="lines[${i}][loose_qty]" value="0" min="0" step="1" style="min-width:62px" disabled oninput="this.value=this.value.replace(/[^0-9]/g,'')||'0'"></td>` : '';
    const looseHiddenHtml = showPack ? '' : `<input type="hidden" class="loose-input" name="lines[${i}][loose_qty]" value="0">`;
    const hasPkgBonus = showPack && p.packaging_uom_id && parseFloat(p.packaging_factor || 1) > 1;
    const bonusHtml = showBonus ? `<td><div class="input-group input-group-sm" style="min-width:120px"><input type="number" class="form-control px-1 bonus-qty-input" name="lines[${i}][bonus_qty]" value="0" min="0" step="1"><select class="form-select px-1 bonus-uom" name="lines[${i}][bonus_uom]"><option value="base">${escHtml(p.base_uom_name||'Base')}</option>${hasPkgBonus ? `<option value="packaging">${escHtml(p.packaging_uom_name||'Pack')}</option>` : ''}</select></div></td>` : '';
    const discHtml = showDisc ? `<td><input type="number" class="form-control form-control-sm px-1 std-disc-input" name="lines[${i}][standard_discount_percent]" value="${escHtml(p.purchase_standard_discount_percent||0)}" min="0" max="100" step="0.01" style="min-width:58px"></td><td><input type="number" class="form-control form-control-sm px-1 extra-disc-input" name="lines[${i}][extra_discount_percent]" value="${escHtml(p.purchase_extra_discount_percent||0)}" min="0" max="100" step="0.01" style="min-width:58px"></td>` : '';
    const taxHtml = showTax ? `<td><input type="number" class="form-control form-control-sm px-1 gst-input" name="lines[${i}][gst_percent]" value="${escHtml(p.purchase_gst_percent||0)}" min="0" max="100" step="0.01" style="min-width:54px"></td><td><input type="number" class="form-control form-control-sm px-1 ft-input" name="lines[${i}][further_tax_percent]" value="${escHtml(p.purchase_further_tax_percent||0)}" min="0" max="100" step="0.01" style="min-width:54px"></td><td><input type="number" class="form-control form-control-sm px-1 wht-input" name="lines[${i}][wht_percent]" value="${escHtml(p.purchase_wht_percent||0)}" min="0" max="100" step="0.01" style="min-width:54px"></td>` : '';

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
        <td><input type="number" class="form-control form-control-sm px-1 qty-input" name="lines[${i}][qty]" value="1" min="1" step="1" style="min-width:62px" oninput="this.value=this.value.replace(/[^0-9]/g,'')||'0'"></td>
        ${looseCellHtml}
        ${bonusHtml}
        <td><input type="number" class="form-control form-control-sm px-1 price-input" name="lines[${i}][unit_cost]" value="${escHtml(p.base_purchase_cost||p.base_cost_price||'0.00')}" min="0" step="0.01" style="min-width:80px"></td>
        ${discHtml}
        ${taxHtml}
        <td class="line-total-cell text-end fw-600">PKR 0.00</td>
        <td><button type="button" class="btn btn-icon btn-outline-danger btn-sm remove-line-btn" title="Remove line"><i class="bi bi-x-lg"></i></button></td>
    `;
    lineBody.appendChild(tr);

    const uomSel = tr.querySelector('.line-uom');
    if (p.id) {
        if (uomSel) populateUomSelect(uomSel, p);
        populateBonusUom(tr, p);
        applyUomChange(tr);
    }

    if (uomSel) {
        uomSel.addEventListener('change', () => {
            tr.querySelector('.line-uom-type').value = uomSel.value;
            applyUomChange(tr);
        });
    }

    tr.querySelectorAll('input[type=number]').forEach(inp => {
        inp.addEventListener('input', recalcTotals);
    });

    tr.querySelector('.remove-line-btn').addEventListener('click', () => {
        if (window._qpPortalCloseForRow) window._qpPortalCloseForRow(tr);
        tr.remove();
        recalcTotals();
    });

    recalcTotals();
}

// ═══════════════════════════════════════════════════════════════════════════
//  Document-Body Fixed Portal Product Autocomplete (Event Delegated)
// ═══════════════════════════════════════════════════════════════════════════
(function () {
    const portal = document.createElement('ul');
    portal.id = 'qpProductPortal';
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

    window._qpPortalCloseForRow = function (row) {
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
        const nodes = portal.querySelectorAll('.qp-item');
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
        const priceInp = row.querySelector('.price-input');

        input.value = prod.name || '';
        if (pidField) pidField.value = prod.id || '';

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
        populateBonusUom(row, prod);

        const baseCost = parseFloat(prod.base_purchase_cost ?? prod.base_cost_price ?? prod.cost_price ?? 0);
        if (priceInp) priceInp.value = baseCost.toFixed(2);

        const stdEl = row.querySelector('.std-disc-input');
        const extEl = row.querySelector('.extra-disc-input');
        const gstEl = row.querySelector('.gst-input');
        const ftEl  = row.querySelector('.ft-input');
        const whtEl = row.querySelector('.wht-input');
        if (stdEl) stdEl.value = showDisc ? (prod.purchase_standard_discount_percent ?? prod.standard_discount_percent ?? 0) : 0;
        if (extEl) extEl.value = showDisc ? (prod.purchase_extra_discount_percent ?? prod.extra_discount_percent ?? 0) : 0;
        if (gstEl) gstEl.value = showTax  ? (prod.purchase_gst_percent ?? 0) : 0;
        if (ftEl)  ftEl.value  = showTax  ? (prod.purchase_further_tax_percent ?? 0) : 0;
        if (whtEl) whtEl.value = showTax  ? (prod.purchase_wht_percent ?? 0) : 0;

        applyUomChange(row);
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
            li.className = 'qp-item';
            li.setAttribute('role', 'option');

            const topRow = document.createElement('div');
            topRow.className = 'd-flex justify-content-between align-items-center gap-2';

            const nameSpan = document.createElement('span');
            nameSpan.className = 'fw-600 small text-truncate';
            nameSpan.textContent = prod.name || '';

            const stockVal = parseFloat(prod.current_stock ?? 0);
            const stockBadge = document.createElement('span');
            stockBadge.className = stockVal > 0 ? 'badge bg-success-subtle text-success border border-success-subtle' : 'badge bg-secondary-subtle text-secondary border border-secondary-subtle';
            stockBadge.style.fontSize = '.7rem';
            stockBadge.textContent = 'Stock: ' + stockVal.toLocaleString('en-PK', { maximumFractionDigits: 2 })
                + (prod.base_uom_abbr ? ' ' + prod.base_uom_abbr : '');

            topRow.replaceChildren(nameSpan, stockBadge);

            const metaDiv = document.createElement('div');
            metaDiv.className = 'text-muted';
            metaDiv.style.fontSize = '.74rem';
            const baseCost = parseFloat(prod.base_purchase_cost ?? prod.base_cost_price ?? prod.cost_price ?? 0);
            const packCost = parseFloat(prod.pack_purchase_cost ?? prod.pack_cost_price ?? 0);
            const packInfo = (prod.packaging_uom_name && parseFloat(prod.packaging_factor || 1) > 1)
                ? ` · Pack: PKR ${packCost.toFixed(2)}/${prod.packaging_uom_name}`
                : '';
            metaDiv.textContent = `${prod.sku || 'No SKU'} · Cost: PKR ${baseCost.toFixed(2)}/${prod.base_uom_name || 'unit'}${packInfo}`;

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

        const url = `../sales/product_lookup.php?mode=purchase&q=${encodeURIComponent(q)}&warehouse_id=${encodeURIComponent(whId)}`;
        const fetchOpts = {
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': qpCsrfToken,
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
document.getElementById('purchaseForm').addEventListener('submit', function(e) {
    const fields = document.getElementById('hiddenLineFields');
    fields.innerHTML = '';
    
    let validLines = 0;
    document.querySelectorAll('#lineBody tr[data-li]').forEach(row => {
        const pid = row.querySelector('.product-id-field').value;
        if (pid) {
            validLines++;
            row.querySelectorAll('input, select').forEach(inp => {
                if (inp.name && !inp.classList.contains('product-search')) {
                    const clone = document.createElement('input');
                    clone.type  = 'hidden';
                    clone.name  = inp.name;
                    clone.value = inp.value;
                    fields.appendChild(clone);
                }
            });
        }
    });

    if (validLines === 0) {
        e.preventDefault();
        alert("Please add at least one valid product line.");
    }
});

mdmsBarcodeScanner({ lineBody, lookupUrl: '../sales/product_lookup.php?mode=purchase', addLine, recalc: recalcTotals,   // v13.6 N-1
    warehouseId: () => { const el = document.getElementById('warehouse_id') || document.querySelector('[name="warehouse_id"]'); return el ? el.value : ''; } });
addLine();

// ── Payment Mode (Cash / Bank / Credit) Sync ────────────────────────────────
(function () {
    const sup     = document.getElementById('supplier_id');
    const mode    = document.getElementById('qpPaymentMode');
    const bankGrp = document.getElementById('qpBankAccountGroup');
    const bankSel = document.getElementById('qpBankAccountId');
    const hint    = document.getElementById('qpPaymentModeHint');
    const lbl     = document.getElementById('totalPayableLabel');
    if (!sup || !mode) return;
    const creditOpt = mode.querySelector('option[value="credit"]');
    let lastWalkin = null;

    function syncPaymentMode(partyChanged) {
        const walkin = !sup.value;
        if (creditOpt) {
            creditOpt.disabled = walkin;
            creditOpt.hidden   = walkin;
        }
        if (walkin && mode.value === 'credit') {
            mode.value = 'cash';
        }
        if (partyChanged && lastWalkin !== walkin) {
            mode.value = walkin ? 'cash' : 'credit';
        }
        lastWalkin = walkin;

        const isBank = mode.value === 'bank';
        if (bankGrp) bankGrp.classList.toggle('d-none', !isBank);
        if (bankSel) bankSel.disabled = !isBank;

        if (lbl) {
            lbl.textContent = mode.value === 'credit' ? 'Total Payable' : 'Paid Immediately (Cash / Bank)';
        }
        if (hint) {
            hint.textContent = walkin
                ? 'Walk-in purchases are settled immediately in Cash or Bank.'
                : (mode.value === 'credit'
                    ? 'Posted to supplier account (Accounts Payable).'
                    : 'Settled immediately in full; supplier ledger records both bill and payment.');
        }
    }

    sup.addEventListener('change', () => syncPaymentMode(true));
    mode.addEventListener('change', () => syncPaymentMode(false));
    document.addEventListener('DOMContentLoaded', () => syncPaymentMode(false));
    syncPaymentMode(false);
})();
</script>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
