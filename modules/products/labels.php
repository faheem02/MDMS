<?php
declare(strict_types=1);
/**
 * modules/products/labels.php — v12: Product label / barcode sticker printer.
 * Gate: products.labels (module products + flag product_labels + perm products.view).
 * Offline Code 128 rendering (assets/js/barcode128.js), presets: 50×25 mm roll, 38×25 mm roll, A4 3×8 sheet.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/flash_helpers.php';
require_once __DIR__ . '/../../includes/barcode_helpers.php';
require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('products.labels');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$can_edit = user_can('products.edit');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate_missing') {
    if (!$can_edit) {
        http_response_code(403);
        exit('You do not have permission to edit products.');
    }
    try {
        $pdo->beginTransaction();
        $st = $pdo->prepare("SELECT id FROM products WHERE company_id = ? AND is_active = 1 AND (barcode IS NULL OR barcode = '') FOR UPDATE");
        $st->execute([$cid]);
        $up = $pdo->prepare('UPDATE products SET barcode = ? WHERE id = ? AND company_id = ?');
        $done = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            $code = generate_barcode($pdo, $cid);
            $up->execute([$code, (int)$pid, $cid]);
            $done[(int)$pid] = $code;
        }
        audit_event($pdo, $cid, $uid, 'barcodes_generated', 'product', null, null, ['count' => count($done), 'barcodes' => $done]);
        $pdo->commit();
        flash(count($done) ? count($done) . ' barcode(s) generated.' : 'Every active product already has a barcode.', 'success');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('Could not generate barcodes: ' . $e->getMessage(), 'danger');
    }
    header('Location: labels.php');
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
// v13.6 N-4: label price names its unit — packaging basis: "/ Box (12 pcs)"; base basis: "/ Piece"
$sql = 'SELECT p.id, p.sku, p.name, p.barcode, p.sale_price, p.price_basis, bu.name AS base_uom_name,
               (SELECT pu.name FROM product_uom_conversions c JOIN units_of_measure pu ON pu.id = c.to_uom_id
                 WHERE c.product_id = p.id AND c.company_id = p.company_id ORDER BY c.factor DESC, c.id DESC LIMIT 1) AS pack_uom_name,
               (SELECT MAX(c.factor) FROM product_uom_conversions c WHERE c.product_id = p.id AND c.company_id = p.company_id) AS pack_factor
          FROM products p LEFT JOIN units_of_measure bu ON bu.id = p.base_uom_id
         WHERE p.company_id = ? AND p.is_active = 1';
$args = [$cid];
if ($q !== '') {
    $sql .= ' AND (p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)';
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    array_push($args, $like, $like, $like);
}
$st = $pdo->prepare($sql . ' ORDER BY p.name LIMIT 500');
$st->execute($args);
$products = $st->fetchAll(PDO::FETCH_ASSOC);
$missing = count(array_filter($products, fn($p) => empty($p['barcode'])));
foreach ($products as &$lp) {
    $pf = (float)($lp['pack_factor'] ?? 0);
    $base = trim((string)($lp['base_uom_name'] ?? '')) ?: 'Unit';
    if (($lp['price_basis'] ?? 'base') === 'packaging' && $pf > 1 && !empty($lp['pack_uom_name'])) {
        $lp['unit_label'] = $lp['pack_uom_name'] . ' (' . rtrim(rtrim(number_format($pf, 4, '.', ''), '0'), '.') . ' ' . strtolower($base === 'Piece' ? 'pcs' : $base) . ')';
    } else {
        $lp['unit_label'] = $base;
    }
}
unset($lp);
$shop = (string)$pdo->query('SELECT name FROM companies WHERE id = ' . $cid)->fetchColumn();

$page_title = 'Labels';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<style>
#labelSheet{display:none}
.lbl{box-sizing:border-box;overflow:hidden;text-align:center;background:#fff;color:#000;font-family:Arial,Helvetica,sans-serif;display:flex;flex-direction:column;justify-content:center;align-items:center;padding:1mm}
.lbl .shop{font-size:7pt;font-weight:700;line-height:1.1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:100%}
.lbl .pn{font-size:7.5pt;line-height:1.1;max-height:2.2em;overflow:hidden}
.lbl .pr{font-size:8.5pt;font-weight:700}
.lbl svg{max-width:100%;height:auto;display:block}
.size-50x25 .lbl{width:50mm;height:25mm}
.size-38x25 .lbl{width:38mm;height:25mm}
.size-a4 .lbl{width:70mm;height:37mm;border:0}
#labelPreview.size-a4{display:grid;grid-template-columns:repeat(3,70mm);grid-auto-rows:37mm;overflow:auto}
.preview .lbl{border:1px dashed #b9c2cc;margin:2px}
#labelPreview{display:flex;flex-wrap:wrap;gap:4px;background:#f3f5f8;padding:8px;border-radius:6px;min-height:60px}
@media print{
  body *{visibility:hidden!important}
  #labelSheet,#labelSheet *{visibility:visible!important}
  #labelSheet{display:block!important;position:absolute;left:0;top:0}
  #labelSheet.size-a4{display:grid!important;grid-template-columns:repeat(3,70mm);grid-auto-rows:37mm}
  #labelSheet.size-50x25 .lbl,#labelSheet.size-38x25 .lbl{page-break-after:always;break-after:page;border:0}
}
</style>
<div class="container-fluid py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="h3 mb-0"><i class="bi bi-upc-scan me-2"></i>Labels &amp; Barcodes</h1>
        <div class="d-flex gap-2">
            <?php if ($can_edit && $missing > 0): ?>
            <form method="POST" class="m-0">
                <input type="hidden" name="action" value="generate_missing">
                <button class="btn btn-outline-primary btn-sm" id="genMissingBtn"><i class="bi bi-magic me-1"></i>Generate Missing Barcodes (<?= $missing ?>)</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card shadow-sm">
                <div class="card-header py-2">
                    <form method="GET" class="d-flex gap-2 m-0">
                        <label for="labelSearch" class="visually-hidden">Search products</label>
                        <input type="search" id="labelSearch" name="q" value="<?= e($q) ?>" class="form-control form-control-sm" placeholder="Search name, SKU or barcode">
                        <button class="btn btn-sm btn-outline-secondary">Search</button>
                    </form>
                </div>
                <div class="table-responsive" style="max-height:60vh">
                <table class="table table-sm table-hover align-middle mb-0" id="labelProducts">
                    <thead class="table-light"><tr><th style="width:36px"><input type="checkbox" class="form-check-input" id="selAll" aria-label="Select all"></th><th>SKU</th><th>Product</th><th class="text-end">Price (PKR)</th><th>Barcode</th><th style="width:90px">Stickers</th></tr></thead>
                    <tbody>
                    <?php foreach ($products as $p): ?>
                        <tr data-id="<?= (int)$p['id'] ?>" data-name="<?= e($p['name']) ?>" data-price="<?= e(number_format((float)$p['sale_price'], 2, '.', ',')) ?>" data-unit="<?= e($p['unit_label']) ?>" data-barcode="<?= e((string)$p['barcode']) ?>">
                            <td><input type="checkbox" class="form-check-input sel" aria-label="Select <?= e($p['name']) ?>" <?= empty($p['barcode']) ? 'disabled' : '' ?>></td>
                            <td class="font-monospace small"><?= e($p['sku']) ?></td>
                            <td><?= e($p['name']) ?></td>
                            <td class="text-end"><?= number_format((float)$p['sale_price'], 2) ?> <span class="text-muted small">/ <?= e($p['unit_label']) ?></span></td>
                            <td class="font-monospace small"><?= $p['barcode'] ? e($p['barcode']) : '<span class="text-muted">— none —</span>' ?></td>
                            <td><input type="number" class="form-control form-control-sm qty" min="1" max="500" value="1" aria-label="Sticker quantity" <?= empty($p['barcode']) ? 'disabled' : '' ?>></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$products): ?><tr><td colspan="6" class="text-center text-muted py-3">No products found.</td></tr><?php endif; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card shadow-sm">
                <div class="card-header py-2"><strong>Sticker options</strong></div>
                <div class="card-body">
                    <label class="form-label" for="labelSize">Label printer size</label>
                    <select id="labelSize" class="form-select form-select-sm mb-2">
                        <option value="50x25">50 mm × 25 mm thermal roll</option>
                        <option value="38x25">38 mm × 25 mm thermal roll</option>
                        <option value="a4">A4 sticker sheet (3 × 8 grid)</option>
                    </select>
                    <div class="form-check"><input class="form-check-input opt" type="checkbox" id="optShop" checked><label class="form-check-label" for="optShop">Show shop name</label></div>
                    <div class="form-check"><input class="form-check-input opt" type="checkbox" id="optName" checked><label class="form-check-label" for="optName">Show product name</label></div>
                    <div class="form-check mb-2"><input class="form-check-input opt" type="checkbox" id="optPrice" checked><label class="form-check-label" for="optPrice">Show price (PKR)</label></div>
                    <div class="small text-muted mb-1">Preview <span id="labelCount">(0 labels)</span></div>
                    <div id="labelPreview" class="preview"></div>
                    <button type="button" class="btn btn-primary w-100 mt-3" id="printLabelsBtn" disabled><i class="bi bi-printer me-1"></i>Print Labels</button>
                </div>
            </div>
        </div>
    </div>
</div>
<div id="labelSheet" aria-hidden="true"></div>
<style id="labelPageStyle"></style>
<script src="<?= BASE_URL ?>/assets/js/barcode128.js"></script>
<script>
(function () {
    const SHOP = <?= json_encode($shop, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const tbody = document.querySelector('#labelProducts tbody');
    const size = document.getElementById('labelSize');
    const preview = document.getElementById('labelPreview');
    const sheet = document.getElementById('labelSheet');
    const pageStyle = document.getElementById('labelPageStyle');
    const btn = document.getElementById('printLabelsBtn');
    const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
    const geo = { '50x25': { h: 32, m: 1.25, page: '@page{size:50mm 25mm;margin:0}' },
                  '38x25': { h: 28, m: 1.0,  page: '@page{size:38mm 25mm;margin:0}' },
                  'a4':    { h: 44, m: 1.5,  page: '@page{size:A4;margin:12mm 0 0 0}' } };
    function label(r) {
        const g = geo[size.value];
        return '<div class="lbl">' +
            (document.getElementById('optShop').checked ? '<div class="shop">' + esc(SHOP) + '</div>' : '') +
            (document.getElementById('optName').checked ? '<div class="pn">' + esc(r.dataset.name) + '</div>' : '') +
            Barcode128.svg(r.dataset.barcode, { height: g.h, module: g.m, fontSize: 9 }) +
            (document.getElementById('optPrice').checked ? '<div class="pr">PKR ' + esc(r.dataset.price) + ' / ' + esc(r.dataset.unit || '') + '</div>' : '') + '</div>';
    }
    function build() {
        let html = '', n = 0;
        tbody.querySelectorAll('tr[data-id]').forEach(r => {
            const sel = r.querySelector('.sel');
            if (!sel || !sel.checked || !r.dataset.barcode) return;
            const qty = Math.max(1, Math.min(500, parseInt(r.querySelector('.qty').value, 10) || 1));
            const one = label(r);
            for (let i = 0; i < qty; i++) { html += one; n++; }
        });
        sheet.className = 'size-' + size.value;
        preview.className = 'preview size-' + size.value;
        sheet.innerHTML = html;
        preview.innerHTML = html;
        pageStyle.textContent = geo[size.value].page;
        document.getElementById('labelCount').textContent = '(' + n + ' label' + (n === 1 ? '' : 's') + ')';
        btn.disabled = n === 0;
    }
    tbody.addEventListener('change', build);
    tbody.addEventListener('input', e => { if (e.target.classList.contains('qty')) build(); });
    document.querySelectorAll('.opt').forEach(o => o.addEventListener('change', build));
    size.addEventListener('change', build);
    document.getElementById('selAll').addEventListener('change', e => {
        tbody.querySelectorAll('.sel:not(:disabled)').forEach(c => { c.checked = e.target.checked; });
        build();
    });
    btn.addEventListener('click', () => { build(); window.print(); });
    build();
})();
</script>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
