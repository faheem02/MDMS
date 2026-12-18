/**
 * assets/js/doc_lines.js — v13.6 Stage A shared line helpers for quotation / SO / PO / quick-purchase forms.
 *
 *  mdmsBarcodeScanner(opts)  N-1: keyboard-wedge scanner (Enter-terminated). Exact barcode/SKU lookup via
 *                            product_lookup.php?barcode=; same product on a base-UoM row => qty + 1, else a new row.
 *  mdmsHydrateLines(opts)    A2: rebuild saved lines on edit screens through the form's own addLine(), then
 *                            restore UoM, qty, loose, bonus (+ bonus UoM) and, for purchases, the saved unit cost.
 * Each form keeps its own addLine / recalcTotals; nothing here computes money — the saver recomputes server-side.
 */
(function () {
    'use strict';

    function fire(el, type) { if (el) el.dispatchEvent(new Event(type, { bubbles: true })); }
    function val(row, sel) { const el = row.querySelector(sel); return el ? el.value : ''; }

    window.mdmsBarcodeScanner = function (opts) {
        const scan = document.getElementById(opts.inputId || 'barcodeScanInput');
        if (!scan) return;
        const msg = document.getElementById(opts.msgId || 'barcodeScanMsg');
        const body = opts.lineBody;
        const say = (t, ok) => { if (msg) { msg.textContent = t; msg.className = 'small text-nowrap ' + (ok ? 'text-success' : 'text-danger'); } };
        scan.addEventListener('keydown', async (e) => {
            if (e.key !== 'Enter') return;
            e.preventDefault();                       // never submit the document on the scanner's Enter
            const code = scan.value.trim();
            scan.value = '';
            if (!code) return;
            try {
                const wh = typeof opts.warehouseId === 'function' ? opts.warehouseId() : (opts.warehouseId || '');
                const res = await fetch(opts.lookupUrl + (opts.lookupUrl.includes('?') ? '&' : '?') + 'barcode=' + encodeURIComponent(code)
                    + '&warehouse_id=' + encodeURIComponent(wh), { credentials: 'same-origin' });
                const data = await res.json();
                const prod = Array.isArray(data) ? data[0] : null;
                if (!prod) { say('Not found: ' + code, false); return; }
                const rows = Array.from(body.querySelectorAll('tr'));
                let row = rows.find(r => val(r, '.product-id-field') === String(prod.id) && (val(r, '.line-uom-type') || 'base') === 'base');
                if (row) {
                    const q = row.querySelector('.qty-input');
                    q.value = String((parseInt(q.value, 10) || 0) + 1);
                    fire(q, 'input');
                } else {
                    rows.filter(r => !val(r, '.product-id-field')).forEach(r => r.remove());   // drop blank rows
                    opts.addLine(prod);
                    row = body.lastElementChild;
                    opts.addLine();                                                           // keep one blank row
                }
                if (opts.recalc) opts.recalc();
                row.classList.add('table-success');
                setTimeout(() => row.classList.remove('table-success'), 600);
                say('Added: ' + prod.name, true);
            } catch (err) {
                say('Scan failed — check connection', false);
            } finally {
                scan.focus();
            }
        });
    };

    window.mdmsHydrateLines = async function (opts) {
        const body = opts.lineBody;
        const lines = opts.lines || [];
        const ids = [...new Set(lines.map(l => l.product_id))];
        if (!ids.length) { opts.addLine(); return; }
        const wh = typeof opts.warehouseId === 'function' ? opts.warehouseId() : (opts.warehouseId || '');
        let prods = [];
        try {
            const res = await fetch(opts.lookupUrl + (opts.lookupUrl.includes('?') ? '&' : '?') + 'ids=' + ids.join(',')
                + '&warehouse_id=' + encodeURIComponent(wh), { credentials: 'same-origin' });
            prods = await res.json();
        } catch (e) { prods = []; }
        const map = {};
        (Array.isArray(prods) ? prods : []).forEach(p => { map[String(p.id)] = p; });
        const missing = [];
        lines.forEach(l => {
            const p = map[String(l.product_id)];
            if (!p) { missing.push(l.product_id); return; }
            opts.addLine(p);
            const row = body.lastElementChild;
            const uomSel = row.querySelector('.line-uom');
            if (uomSel && l.line_uom === 'packaging' && uomSel.querySelector('option[value="packaging"]')) {
                uomSel.value = 'packaging';
                fire(uomSel, 'change');
            }
            const set = (sel, v) => { const el = row.querySelector(sel); if (el && v !== undefined && v !== null) { el.value = v; } };
            set('.qty-input', l.qty);
            const loose = row.querySelector('.loose-input');
            if (loose && !loose.disabled) loose.value = l.loose_qty || 0;
            set('.bonus-qty-input', l.bonus_qty || 0);
            const bSel = row.querySelector('.bonus-uom-select, .bonus-uom');
            if (bSel) {
                const want = String(l.bonus_uom !== undefined ? l.bonus_uom : (l.bonus_uom_id || ''));
                if (bSel.querySelector('option[value="' + want + '"]')) bSel.value = want;
            }
            if (opts.purchase && l.unit_cost !== undefined) set('.price-input', (Number.isFinite(Number(l.unit_cost)) ? Number(l.unit_cost) : 0).toFixed(4).replace(/0{0,2}$/, ''));
            fire(row.querySelector('.qty-input'), 'input');
        });
        opts.addLine();
        if (opts.recalc) opts.recalc();
        if (missing.length && opts.warnEl) {
            opts.warnEl.textContent = 'Some saved lines refer to products that are no longer active and were removed (product id '
                + missing.join(', ') + '). Saving will drop them.';
            opts.warnEl.classList.remove('d-none');
        }
    };
})();
