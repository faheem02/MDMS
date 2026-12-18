<?php
/**
 * modules/products/form.php — Product master form (create + edit)
 * Enhancements:
 *   - Read-only tax/discount profile previews (data-* attributes + JS reveal)
 *   - price_basis radio toggle (base / packaging)
 *   - Live computed price previews (unit price, effective price after tax & discount)
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products');
if (isset($_GET['id'])) {
    require_permission('products.edit');
} else {
    require_permission('products.create');
}

$pdo     = get_pdo();
$cid     = (int)$_SESSION['company_id'];
$prod_id = (int)($_GET['id'] ?? 0);
$is_edit = $prod_id > 0;

// Load product for edit
$p = null;
$uom_conv = null;
if ($is_edit) {
    $ps = $pdo->prepare('SELECT * FROM products WHERE id=? AND company_id=? LIMIT 1');
    $ps->execute([$prod_id, $cid]);
    $p = $ps->fetch();
    if (!$p) { flash('Product not found.','danger'); header('Location: index.php'); exit; }

    // Load UoM conversion
    $cs = $pdo->prepare('SELECT * FROM product_uom_conversions WHERE product_id=? AND company_id=? LIMIT 1');
    $cs->execute([$prod_id, $cid]);
    $uom_conv = $cs->fetch() ?: null;
}

// ── Lookups ───────────────────────────────────────────────────────────────────
$cats = $pdo->prepare('SELECT id, name FROM categories WHERE company_id=? AND parent_id IS NULL AND is_active=1 ORDER BY name');
$cats->execute([$cid]); $top_cats = $cats->fetchAll();

$sub_cats = [];
if ($is_edit && !empty($p['category_id'])) {
    $par = $pdo->prepare('SELECT parent_id FROM categories WHERE id=? LIMIT 1');
    $par->execute([$p['category_id']]);
    $par_row = $par->fetch();
    if ($par_row && $par_row['parent_id']) {
        $sc = $pdo->prepare('SELECT id, name FROM categories WHERE company_id=? AND parent_id=? AND is_active=1 ORDER BY name');
        $sc->execute([$cid, $par_row['parent_id']]);
        $sub_cats = $sc->fetchAll();
    }
}
$sel_parent = null;
$sel_sub    = null;
if ($is_edit && !empty($p['category_id'])) {
    $ccat = $pdo->prepare('SELECT id, parent_id FROM categories WHERE id=? LIMIT 1');
    $ccat->execute([$p['category_id']]);
    $crow = $ccat->fetch();
    if ($crow['parent_id']) {
        $sel_parent = $crow['parent_id'];
        $sel_sub    = $crow['id'];
    } else {
        $sel_parent = $crow['id'];
    }
}

// UoM options
$uoms = $pdo->prepare('SELECT id, name, abbreviation FROM units_of_measure WHERE company_id=? AND is_active=1 ORDER BY name');
$uoms->execute([$cid]); $uom_opts = $uoms->fetchAll();

// Tax profiles — fetch ALL columns needed for preview data-attributes
$tp_pur = $pdo->prepare("SELECT id, name, gst_percent, further_tax_percent, wht_percent FROM tax_profiles WHERE company_id=? AND side='purchase' AND is_active=1 ORDER BY name");
$tp_pur->execute([$cid]); $tax_purchase = $tp_pur->fetchAll();
$tp_sal = $pdo->prepare("SELECT id, name, gst_percent, further_tax_percent, wht_percent FROM tax_profiles WHERE company_id=? AND side='sale' AND is_active=1 ORDER BY name");
$tp_sal->execute([$cid]); $tax_sale = $tp_sal->fetchAll();

// Discount profiles — fetch all columns for preview data-attributes
$dp_pur = $pdo->prepare("SELECT id, name, standard_discount_percent, extra_discount_percent FROM discount_profiles WHERE company_id=? AND side='purchase' AND is_active=1 ORDER BY name");
$dp_pur->execute([$cid]); $disc_purchase = $dp_pur->fetchAll();
$dp_sal = $pdo->prepare("SELECT id, name, standard_discount_percent, extra_discount_percent FROM discount_profiles WHERE company_id=? AND side='sale' AND is_active=1 ORDER BY name");
$dp_sal->execute([$cid]); $disc_sale = $dp_sal->fetchAll();

$price_basis = $p['price_basis'] ?? 'base';
// v14 Phase F / LAW 2: retailer forms hide what the plan does not use (stored values are kept on save)
$show_tax  = tax_ui_enabled((int)$cid);
$show_disc = discount_ui_enabled((int)$cid);
$show_pack = !empty(feature_flag((int)$cid, 'packaging_uom'));
$pkg_factor  = (float)($uom_conv['factor'] ?? 0);

// Create-only Master Product Opening Stock gate (matches inventory/index.php)
$can_opening   = !$is_edit && module_active('inventory') && user_can('inventory.adjust');
$show_wh       = $can_opening && !empty(feature_flag((int)$cid, 'warehouse_multi'));
$wh_opts       = [];
$min_open_date = null;
if ($can_opening) {
    if ($show_wh) {
        $wh_stmt = $pdo->prepare('SELECT id, name, is_default FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, name');
        $wh_stmt->execute([$cid]);
        $wh_opts = $wh_stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    if (!empty(feature_flag((int)$cid, 'day_close_lock'))) {
        $lock_dt = books_locked_until($pdo, (int)$cid);
        if ($lock_dt) {
            $min_open_date = date('Y-m-d', strtotime($lock_dt . ' +1 day'));
        }
    }
}

$page_title = $is_edit ? 'Edit Product' : 'New Product';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <h1 class="page-title">
        <a href="index.php" class="text-decoration-none text-muted me-2"><i class="bi bi-arrow-left"></i></a>
        <i class="bi bi-box-seam"></i>
        <?= $is_edit ? 'Edit Product' : 'New Product' ?>
    </h1>
    <?php if ($is_edit): ?>
    <a href="form.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-plus-lg me-1"></i>New Product</a>
    <?php endif; ?>
</div>

<form method="POST" action="save.php" id="productForm">
    <?= form_nonce_field() ?>
    <input type="hidden" name="action" value="<?= $is_edit ? 'update' : 'create' ?>">
    <?php if ($is_edit): ?><input type="hidden" name="id" value="<?= e($prod_id) ?>"><?php endif; ?>

    <div class="row g-3">
        <!-- Left column (main) -->
        <div class="col-lg-8">

            <!-- Section 1: Identity -->
            <div class="form-section">
                <div class="form-section-title"><i class="bi bi-fingerprint text-primary"></i> Identity</div>
                <div class="row g-3">
                    <?php
                        $labels_on  = feature_flag((int)$cid, 'product_labels');    // v12
                        $scanner_on = feature_flag((int)$cid, 'barcode_scanner');   // v12
                    ?>
                    <div class="col-md-6">
                        <label class="form-label" for="barcodeInput"><?= $labels_on ? 'Barcode / Label Number' : 'Barcode' ?> <small class="text-muted">(scanner-ready)</small></label>
                        <div class="input-group">
                            <input type="text" id="barcodeInput" name="barcode" class="form-control font-monospace" maxlength="64"
                                   placeholder="<?= $labels_on ? 'Scan, type, or Auto-Generate' : 'Scan or type barcode' ?>" autofocus
                                   value="<?= htmlspecialchars($p['barcode'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                   data-scanner="<?= $scanner_on ? '1' : '0' ?>">
                            <?php if ($labels_on): ?>
                            <button type="button" class="btn btn-outline-secondary" id="barcodeAutoBtn" title="Generate a unique barcode">
                                <i class="bi bi-upc"></i> Auto-Generate
                            </button>
                            <?php endif; ?>
                        </div>
                        <?php if ($labels_on): ?>
                        <div id="barcodePreview" class="mt-2 bg-white rounded border p-1 text-center d-none" style="min-height:20px" aria-live="polite"></div>
                        <div class="form-text">Left blank, a unique number is generated on save.</div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">SKU <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <input type="text" name="sku" id="skuInput" class="form-control font-monospace" required
                                   value="<?= htmlspecialchars($p['sku'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <?php if (!$is_edit): ?>
                            <button type="button" class="btn btn-outline-secondary" id="skuAutoBtn" title="Auto-generate SKU">
                                <i class="bi bi-magic"></i> Auto
                            </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Product Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required
                               value="<?= htmlspecialchars($p['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Description</label>
                        <textarea name="description" class="form-control" rows="3"><?= htmlspecialchars($p['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>
                </div>
            </div>

            <!-- Section 2: Units of Measure -->
            <div class="form-section">
                <div class="form-section-title"><i class="bi bi-rulers text-info"></i> Units of Measure</div>
                <div class="row g-3">
                    <div class="<?= $show_pack ? 'col-md-4' : 'col-12' ?>">
                        <label class="form-label">Base UoM <small class="text-muted">(smallest unit)</small></label>
                        <select name="base_uom_id" id="baseUomSel" class="form-select">
                            <option value="">— Select —</option>
                            <?php foreach ($uom_opts as $u): ?>
                            <option value="<?= e($u['id']) ?>" <?= ($p['base_uom_id'] ?? null) == $u['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($u['name'].' ('.$u['abbreviation'].')', ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if ($show_pack): ?>
                    <div class="col-md-4">
                        <label class="form-label">Packaging UoM <small class="text-muted">(outer)</small></label>
                        <select name="pkg_uom_id" id="pkgUomSel" class="form-select">
                            <option value="">— None —</option>
                            <?php foreach ($uom_opts as $u): ?>
                            <option value="<?= e($u['id']) ?>" <?= ($uom_conv['to_uom_id'] ?? null) == $u['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($u['name'].' ('.$u['abbreviation'].')', ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">Packaging Factor <small class="text-muted">(pieces per outer)</small></label>
                        <input type="number" name="pkg_factor" id="pkgFactorInput" class="form-control" step="0.001" min="0"
                               value="<?= $pkg_factor > 0 ? $pkg_factor : '' ?>" placeholder="e.g. 12">
                    </div>
                <?php endif; ?>
                </div>
            </div>

            <!-- Section 3: Pricing -->
            <div class="form-section">
                <div class="form-section-title"><i class="bi bi-currency-dollar text-success"></i> Pricing</div>

                <?php if ($show_pack): ?>
<!-- Price Basis Radio -->
                <div class="mb-3 p-3 rounded border" style="background:var(--bg-subtle);color:var(--text-primary);">
                    <label class="form-label fw-600 d-block mb-2">Prices entered below are per:</label>
                    <div class="d-flex gap-4">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="price_basis" id="basisBase"
                                   value="base" <?= $price_basis === 'base' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="basisBase">
                                <i class="bi bi-box text-primary me-1"></i> Base Unit
                                <small class="text-muted d-block">e.g. price per piece / kg</small>
                            </label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="price_basis" id="basisPkg"
                                   value="packaging" <?= $price_basis === 'packaging' ? 'checked' : '' ?>>
                            <label class="form-check-label" for="basisPkg">
                                <i class="bi bi-archive text-warning me-1"></i> Packaging Unit
                                <small class="text-muted d-block">e.g. price per carton</small>
                            </label>
                        </div>
                    </div>
                </div>

                <?php endif; ?>
<div class="row g-3">
                    <!-- Trade Price (Cost) -->
                    <div class="col-md-6">
                        <label class="form-label">Trade Price (Cost)</label>
                        <div class="input-group">
                            <span class="input-group-text">PKR</span>
                            <input type="number" name="cost_price" id="costPriceInput" class="form-control" step="0.01" min="0"
                                   value="<?= $p['cost_price'] ?? '0.00' ?>">
                        </div>
                        <!-- Computed: Unit Cost per Base Unit -->
                        <div id="costUnitPreview" class="d-none mt-2 border rounded small p-2" style="background:var(--bg-subtle);color:var(--text-primary);">
                            <div class="d-flex justify-content-between">
                                <span class="text-muted">Net Purchase Cost (per base unit):</span>
                                <strong id="costUnitVal" class="fw-bold">—</strong>
                            </div>
                            <div class="d-flex justify-content-between mt-1">
                                <span class="text-muted">After Tax &amp; Discount:</span>
                                <strong id="costEffVal" class="text-success fw-bold fs-6">—</strong>
                            </div>
                            <div id="costWhtNote" class="text-muted mt-1 d-none">
                                <i class="bi bi-info-circle me-1"></i><span id="costWhtText"></span>
                            </div>
                        </div>
                    </div>

                    <!-- Retail Price (Sale) -->
                    <div class="col-md-6">
                        <label class="form-label">Retail Price (Sale)</label>
                        <div class="input-group">
                            <span class="input-group-text">PKR</span>
                            <input type="number" name="sale_price" id="salePriceInput" class="form-control" step="0.01" min="0"
                                   value="<?= $p['sale_price'] ?? '0.00' ?>">
                        </div>
                        <!-- Computed: Unit Price per Base Unit -->
                        <div id="saleUnitPreview" class="d-none mt-2 border rounded small p-2" style="background:var(--bg-subtle);color:var(--text-primary);">
                            <div class="d-flex justify-content-between">
                                <span class="text-muted">Net Sale Price (per base unit):</span>
                                <strong id="saleUnitVal" class="fw-bold">—</strong>
                            </div>
                            <div class="d-flex justify-content-between mt-1">
                                <span class="text-muted">After Tax &amp; Discount:</span>
                                <strong id="saleEffVal" class="text-primary fw-bold fs-6">—</strong>
                            </div>
                            <div id="saleWhtNote" class="text-muted mt-1 d-none">
                                <i class="bi bi-info-circle me-1"></i><span id="saleWhtText"></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Section 4: Category -->
            <div class="form-section">
                <div class="form-section-title"><i class="bi bi-tags text-warning"></i> Category</div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Main Category</label>
                        <select name="main_category_id" id="mainCat" class="form-select">
                            <option value="">— Select Main Category —</option>
                            <?php foreach ($top_cats as $tc): ?>
                            <option value="<?= e($tc['id']) ?>" <?= $sel_parent == $tc['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($tc['name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Sub Category <small class="text-muted">(optional)</small></label>
                        <select name="category_id" id="subCat" class="form-select">
                            <?php if (!empty($sub_cats)): ?>
                            <option value="<?= e($sel_parent) ?>">— Sub Category (optional) —</option>
                            <?php foreach ($sub_cats as $sc): ?>
                            <option value="<?= e($sc['id']) ?>" <?= $sel_sub == $sc['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($sc['name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                            <?php else: ?>
                            <option value="">— Sub Category (optional) —</option>
                            <?php endif; ?>
                        </select>
                    </div>
                </div>
            </div>

            <?php if ($can_opening): ?>
            <!-- Section 5: Opening Stock (Optional — Create Only) -->
            <div class="form-section" id="openingStockSection">
                <div class="form-section-title"><i class="bi bi-box-arrow-in-down text-success"></i> Opening Stock <small class="text-muted fw-normal">(Optional — Create Only)</small></div>
                <div class="mdms-auto-grid">
                    <div>
                        <label class="form-label" for="openingQtyInput">Opening Qty</label>
                        <input type="number" name="opening_qty" id="openingQtyInput" class="form-control" step="0.0001" min="0" placeholder="0 (leave blank to skip)">
                    </div>
                    <?php if ($show_pack): ?>
                    <div>
                        <label class="form-label" for="openingUomMode">Unit</label>
                        <select name="opening_uom_mode" id="openingUomMode" class="form-select">
                            <option value="base">Base Unit</option>
                            <option value="packaging" disabled>Packaging Unit</option>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div>
                        <label class="form-label" for="openingCostInput" id="openingCostLabel">Opening Cost per Base Unit</label>
                        <div class="input-group">
                            <span class="input-group-text">PKR</span>
                            <input type="number" name="opening_unit_cost" id="openingCostInput" class="form-control" step="0.01" min="0" placeholder="Defaults to Trade Cost">
                        </div>
                        <div class="form-text">Leave blank to use Trade Cost; enter 0 for free stock.</div>
                    </div>
                    <?php if ($show_wh): ?>
                    <div>
                        <label class="form-label" for="openingWhSel">Warehouse</label>
                        <select name="opening_warehouse_id" id="openingWhSel" class="form-select">
                            <?php foreach ($wh_opts as $wh): ?>
                            <option value="<?= (int)$wh['id'] ?>" <?= !empty($wh['is_default']) ? 'selected' : '' ?>><?= htmlspecialchars((string)$wh['name'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div>
                        <label class="form-label" for="openingDateInput">Opening Date</label>
                        <input type="date" name="opening_date" id="openingDateInput" class="form-control"
                               value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"<?= $min_open_date ? ' min="' . htmlspecialchars($min_open_date, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
                    </div>
                    <div>
                        <label class="form-label" for="openingNotesInput">Notes</label>
                        <input type="text" name="opening_notes" id="openingNotesInput" class="form-control" maxlength="255" placeholder="Optional">
                    </div>
                </div>
            </div>
            <?php endif; ?>

        </div>

        <!-- Right column (settings) -->
        <div class="col-lg-4">

            <!-- Section 5: Stock Alert -->
            <div class="form-section">
                <div class="form-section-title"><i class="bi bi-bell text-danger"></i> Stock Alert</div>
                <label class="form-label">Min Qty (Reorder Level)</label>
                <input type="number" name="reorder_level" class="form-control" step="0.01" min="0"
                       value="<?= $p['reorder_level'] ?? '0.00' ?>">
                <div class="text-muted-sm mt-1">Dashboard will flag this product when stock ≤ this quantity.</div>
            </div>

            <?php /* v8: Product master ALWAYS shows & saves default tax/discount profiles —
                     the tax/discount feature flags only gate transactional sales & purchase forms. */ ?>
            <?php if ($show_tax || $show_disc): ?>
<!-- Section 6: Purchase Profiles -->
            <div class="form-section">
                <div class="form-section-title"><i class="bi bi-cart text-secondary"></i> Purchase Profiles</div>

                <?php if ($show_tax): ?>
<!-- Purchase Tax -->
                <div class="mb-3">
                    <label class="form-label">Purchase Tax Profile</label>
                    <select name="purchase_tax_profile_id" id="purTaxSel" class="form-select">
                        <option value="" data-gst="0" data-further="0" data-wht="0">— None —</option>
                        <?php foreach ($tax_purchase as $tp): ?>
                        <option value="<?= e($tp['id']) ?>"
                                data-gst="<?= (float)$tp['gst_percent'] ?>"
                                data-further="<?= (float)$tp['further_tax_percent'] ?>"
                                data-wht="<?= (float)$tp['wht_percent'] ?>"
                                <?= ($p['purchase_tax_profile_id'] ?? null) == $tp['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($tp['name'], ENT_QUOTES, 'UTF-8') ?>
                            (GST <?= e($tp['gst_percent']) ?>%)
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <!-- Preview panel -->
                    <div id="purTaxPreview" class="d-none border rounded p-2 mt-2 small" style="background:var(--bg-subtle);color:var(--text-primary);">
                        <div class="d-flex justify-content-between"><span class="text-muted">GST:</span><span id="purTaxGst">—</span></div>
                        <div class="d-flex justify-content-between"><span class="text-muted">Further Tax:</span><span id="purTaxFurther">—</span></div>
                        <div class="d-flex justify-content-between"><span class="text-muted">WHT (deductive):</span><span id="purTaxWht">—</span></div>
                        <div class="text-muted mt-1" style="font-size:.75rem"><i class="bi bi-lock-fill me-1"></i>Read-only — edit in Tax Profiles</div>
                    </div>
                </div>

                <?php endif; ?>
<?php if ($show_disc): ?>
                <!-- Purchase Discount -->
                <div>
                    <label class="form-label">Purchase Discount Profile</label>
                    <select name="purchase_discount_profile_id" id="purDiscSel" class="form-select">
                        <option value="" data-standard="0" data-extra="0">— None —</option>
                        <?php foreach ($disc_purchase as $dp): ?>
                        <option value="<?= e($dp['id']) ?>"
                                data-standard="<?= (float)$dp['standard_discount_percent'] ?>"
                                data-extra="<?= (float)$dp['extra_discount_percent'] ?>"
                                <?= ($p['purchase_discount_profile_id'] ?? null) == $dp['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dp['name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <!-- Preview panel -->
                    <div id="purDiscPreview" class="d-none border rounded p-2 mt-2 small" style="background:var(--bg-subtle);color:var(--text-primary);">
                        <div class="d-flex justify-content-between"><span class="text-muted">Standard Discount:</span><span id="purDiscStd">—</span></div>
                        <div class="d-flex justify-content-between"><span class="text-muted">Extra Discount:</span><span id="purDiscExtra">—</span></div>
                        <div class="text-muted mt-1" style="font-size:.75rem"><i class="bi bi-lock-fill me-1"></i>Read-only — edit in Discount Profiles</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <?php endif; ?>
<?php if ($show_tax || $show_disc): ?>
<!-- Section 7: Sale Profiles -->
            <div class="form-section">
                <div class="form-section-title"><i class="bi bi-bag-check text-primary"></i> Sale Profiles</div>

                <?php if ($show_tax): ?>
<!-- Sale Tax -->
                <div class="mb-3">
                    <label class="form-label">Sale Tax Profile</label>
                    <select name="sale_tax_profile_id" id="salTaxSel" class="form-select">
                        <option value="" data-gst="0" data-further="0" data-wht="0">— None —</option>
                        <?php foreach ($tax_sale as $tp): ?>
                        <option value="<?= e($tp['id']) ?>"
                                data-gst="<?= (float)$tp['gst_percent'] ?>"
                                data-further="<?= (float)$tp['further_tax_percent'] ?>"
                                data-wht="<?= (float)$tp['wht_percent'] ?>"
                                <?= ($p['sale_tax_profile_id'] ?? null) == $tp['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($tp['name'], ENT_QUOTES, 'UTF-8') ?>
                            (GST <?= e($tp['gst_percent']) ?>%)
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <!-- Preview panel -->
                    <div id="salTaxPreview" class="d-none border rounded p-2 mt-2 small" style="background:var(--bg-subtle);color:var(--text-primary);">
                        <div class="d-flex justify-content-between"><span class="text-muted">GST:</span><span id="salTaxGst">—</span></div>
                        <div class="d-flex justify-content-between"><span class="text-muted">Further Tax:</span><span id="salTaxFurther">—</span></div>
                        <div class="d-flex justify-content-between"><span class="text-muted">WHT (deductive):</span><span id="salTaxWht">—</span></div>
                        <div class="text-muted mt-1" style="font-size:.75rem"><i class="bi bi-lock-fill me-1"></i>Read-only — edit in Tax Profiles</div>
                    </div>
                </div>

                <?php endif; ?>
<?php if ($show_disc): ?>
                <!-- Sale Discount -->
                <div>
                    <label class="form-label">Sale Discount Profile</label>
                    <select name="sale_discount_profile_id" id="salDiscSel" class="form-select">
                        <option value="" data-standard="0" data-extra="0">— None —</option>
                        <?php foreach ($disc_sale as $dp): ?>
                        <option value="<?= e($dp['id']) ?>"
                                data-standard="<?= (float)$dp['standard_discount_percent'] ?>"
                                data-extra="<?= (float)$dp['extra_discount_percent'] ?>"
                                <?= ($p['sale_discount_profile_id'] ?? null) == $dp['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($dp['name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <!-- Preview panel -->
                    <div id="salDiscPreview" class="d-none border rounded p-2 mt-2 small" style="background:var(--bg-subtle);color:var(--text-primary);">
                        <div class="d-flex justify-content-between"><span class="text-muted">Standard Discount:</span><span id="salDiscStd">—</span></div>
                        <div class="d-flex justify-content-between"><span class="text-muted">Extra Discount:</span><span id="salDiscExtra">—</span></div>
                        <div class="text-muted mt-1" style="font-size:.75rem"><i class="bi bi-lock-fill me-1"></i>Read-only — edit in Discount Profiles</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
<?php /* end tax/discount profiles block */ ?>

            <!-- Active toggle -->
            <div class="form-section">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" name="is_active" id="chkActive" value="1"
                           <?= !$is_edit || !empty($p['is_active']) ? 'checked' : '' ?>>
                    <label class="form-check-label fw-600" for="chkActive">Product Active</label>
                </div>
            </div>

            <!-- Submit -->
            <button type="submit" class="btn btn-primary w-100 py-2 fw-600">
                <i class="bi bi-<?= $is_edit ? 'check-lg' : 'plus-lg' ?> me-1"></i>
                <?= $is_edit ? 'Save Changes' : 'Create Product' ?>
            </button>
            <a href="index.php" class="btn btn-outline-secondary w-100 mt-2">Cancel</a>
        </div>
    </div>
</form>

<?php if (!empty($labels_on)): ?><script src="<?= BASE_URL ?>/assets/js/barcode128.js"></script><?php endif; ?>
<script>
// ─────────────────────────────────────────────────────────────────────────────
// UTILITIES
// ─────────────────────────────────────────────────────────────────────────────
const fmt = n => 'PKR ' + Number(n).toLocaleString('en-PK', {minimumFractionDigits:2, maximumFractionDigits:2});
const pct = n => Number(n).toFixed(2) + '%';

// ─────────────────────────────────────────────────────────────────────────────
// PROFILE PREVIEW LOGIC
// Reads data-* from selected option, populates preview panel, shows it.
// ─────────────────────────────────────────────────────────────────────────────
function revealTaxPreview(selId, panelId, gstId, furtherId, whtId) {
    const sel   = document.getElementById(selId);
    if (!sel) return;   // v14: field hidden by plan
    const panel = document.getElementById(panelId);
    const opt   = sel.options[sel.selectedIndex];
    const gst   = parseFloat(opt.dataset.gst    || 0);
    const fur   = parseFloat(opt.dataset.further || 0);
    const wht   = parseFloat(opt.dataset.wht    || 0);

    if (!sel.value) { panel.classList.add('d-none'); return; }

    document.getElementById(gstId).textContent     = pct(gst);
    document.getElementById(furtherId).textContent  = pct(fur);
    document.getElementById(whtId).textContent      = pct(wht);
    panel.classList.remove('d-none');
}

function revealDiscPreview(selId, panelId, stdId, extraId) {
    const sel   = document.getElementById(selId);
    if (!sel) return;   // v14: field hidden by plan
    const panel = document.getElementById(panelId);
    const opt   = sel.options[sel.selectedIndex];
    const std   = parseFloat(opt.dataset.standard || 0);
    const ext   = parseFloat(opt.dataset.extra    || 0);

    if (!sel.value) { panel.classList.add('d-none'); return; }

    document.getElementById(stdId).textContent   = pct(std);
    document.getElementById(extraId).textContent = pct(ext);
    panel.classList.remove('d-none');
}

// Wire up profile selects
document.getElementById('purTaxSel')?.addEventListener('change', () => { revealTaxPreview('purTaxSel','purTaxPreview','purTaxGst','purTaxFurther','purTaxWht'); recalcAll(); });
document.getElementById('purDiscSel')?.addEventListener('change', () => { revealDiscPreview('purDiscSel','purDiscPreview','purDiscStd','purDiscExtra'); recalcAll(); });
document.getElementById('salTaxSel')?.addEventListener('change', () => { revealTaxPreview('salTaxSel','salTaxPreview','salTaxGst','salTaxFurther','salTaxWht'); recalcAll(); });
document.getElementById('salDiscSel')?.addEventListener('change', () => { revealDiscPreview('salDiscSel','salDiscPreview','salDiscStd','salDiscExtra'); recalcAll(); });

// ─────────────────────────────────────────────────────────────────────────────
// PRICE COMPUTATION ENGINE
// ─────────────────────────────────────────────────────────────────────────────
/**
 * Compute the effective price after discount (reduces) and taxes (GST + Further ADD).
 * WHT is NOT added — it is deductive (buyer withholds it), shown only as a note.
 */
function effectivePrice(baseUnitPrice, gst, further, wht, stdDisc, extraDisc) {
    // Apply standard and extra discount additively
    let net = baseUnitPrice * (1 - (stdDisc + extraDisc) / 100);
    // Add GST and further tax on discounted base
    let finalPrice = net * (1 + (gst + further) / 100);
    return finalPrice;
}

function getTaxData(selId) {
    if (!document.getElementById(selId)) return {gst: 0, further: 0, wht: 0};
    const opt = document.getElementById(selId).options[document.getElementById(selId).selectedIndex];
    return {
        gst:     parseFloat(opt.dataset.gst     || 0),
        further: parseFloat(opt.dataset.further  || 0),
        wht:     parseFloat(opt.dataset.wht     || 0),
    };
}

function getDiscData(selId) {
    if (!document.getElementById(selId)) return {std: 0, extra: 0};
    const opt = document.getElementById(selId).options[document.getElementById(selId).selectedIndex];
    return {
        std:   parseFloat(opt.dataset.standard || 0),
        extra: parseFloat(opt.dataset.extra    || 0),
    };
}

function recalcAll() {
    const costRaw   = parseFloat(document.getElementById('costPriceInput').value) || 0;
    const saleRaw   = parseFloat(document.getElementById('salePriceInput').value) || 0;
    const factorRaw = parseFloat(document.getElementById('pkgFactorInput')?.value) || 0;
    const isPkg     = !!document.getElementById('basisPkg')?.checked;

    // Guard: factor < 1 treated as 1
    const factor = Math.max(1, factorRaw);

    // Base-unit prices
    const costUnit = isPkg && factorRaw > 0 ? costRaw / factor : costRaw;
    const saleUnit = isPkg && factorRaw > 0 ? saleRaw / factor : saleRaw;

    const purTax  = getTaxData('purTaxSel');
    const purDisc = getDiscData('purDiscSel');
    const salTax  = getTaxData('salTaxSel');
    const salDisc = getDiscData('salDiscSel');

    // ── Cost preview ────────────────────────────────────────────
    const costPreviewVisible = costRaw > 0 || isPkg;
    const costPanel = document.getElementById('costUnitPreview');

    if (costRaw > 0) {
        const costEff = effectivePrice(costUnit, purTax.gst, purTax.further, purTax.wht, purDisc.std, purDisc.extra);
        document.getElementById('costUnitVal').textContent = fmt(costUnit);
        document.getElementById('costEffVal').textContent  = fmt(costEff);
        costPanel.classList.remove('d-none');

        // WHT note
        const costWhtNote = document.getElementById('costWhtNote');
        if (purTax.wht > 0) {
            const whtAmt = costEff * purTax.wht / 100;
            document.getElementById('costWhtText').textContent = 'WHT withheld: ' + fmt(whtAmt) + ' per base unit';
            costWhtNote.classList.remove('d-none');
        } else {
            costWhtNote.classList.add('d-none');
        }
    } else {
        costPanel.classList.add('d-none');
    }

    // ── Sale preview ────────────────────────────────────────────
    const salePanel = document.getElementById('saleUnitPreview');

    if (saleRaw > 0) {
        const saleEff = effectivePrice(saleUnit, salTax.gst, salTax.further, salTax.wht, salDisc.std, salDisc.extra);
        document.getElementById('saleUnitVal').textContent = fmt(saleUnit);
        document.getElementById('saleEffVal').textContent  = fmt(saleEff);
        salePanel.classList.remove('d-none');

        // WHT note
        const saleWhtNote = document.getElementById('saleWhtNote');
        if (salTax.wht > 0) {
            const whtAmt = saleEff * salTax.wht / 100;
            document.getElementById('saleWhtText').textContent = 'WHT withheld: ' + fmt(whtAmt) + ' per base unit';
            saleWhtNote.classList.remove('d-none');
        } else {
            saleWhtNote.classList.add('d-none');
        }
    } else {
        salePanel.classList.add('d-none');
    }
}

// Wire up price-related inputs
['costPriceInput','salePriceInput','pkgFactorInput'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('input', recalcAll);
});
document.querySelectorAll('input[name="price_basis"]').forEach(r => r.addEventListener('change', recalcAll));

// ─────────────────────────────────────────────────────────────────────────────
// AUTO SKU
// ─────────────────────────────────────────────────────────────────────────────
// ── v12: barcode — live Code 128 preview, Auto-Generate, scanner Enter guard ──
(function () {
    const inp = document.getElementById('barcodeInput');
    if (!inp) return;
    const prev = document.getElementById('barcodePreview');
    const draw = () => {
        if (!prev) return;
        const val = inp.value.trim();
        if (!val) {
            prev.innerHTML = '';
            prev.classList.add('d-none');
            return;
        }
        prev.classList.remove('d-none');
        if (window.Barcode128) Barcode128.render(prev, val, { height: 46, module: 1.5 });
    };
    inp.addEventListener('input', draw);
    if (inp.dataset.scanner === '1') {
        // a keyboard-wedge scanner ends with Enter: keep the code, never submit the product form
        inp.addEventListener('keydown', e => {
            if (e.key === 'Enter') { e.preventDefault(); draw(); const nx = document.getElementById('skuInput'); if (nx) nx.focus(); }
        });
    }
    const btn = document.getElementById('barcodeAutoBtn');
    if (btn) btn.addEventListener('click', async () => {
        btn.disabled = true;
        try {
            const r = await fetch('barcode_gen.php', { credentials: 'same-origin' });
            const j = await r.json();
            if (j.barcode) { inp.value = j.barcode; draw(); }
        } finally { btn.disabled = false; }
    });
    draw();
})();

const skuBtn = document.getElementById('skuAutoBtn');
if (skuBtn) {
    skuBtn.addEventListener('click', function() {
        skuBtn.disabled = true;
        skuBtn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        fetch('<?= BASE_URL ?>/modules/products/sku_gen.php')
            .then(r => r.json())
            .then(data => { if (data.sku) document.getElementById('skuInput').value = data.sku; })
            .finally(() => {
                skuBtn.disabled = false;
                skuBtn.innerHTML = '<i class="bi bi-magic"></i> Auto';
            });
    });
}

// ─────────────────────────────────────────────────────────────────────────────
// SUB-CATEGORY LOADER
// ─────────────────────────────────────────────────────────────────────────────
const mainCat = document.getElementById('mainCat');
const subCat  = document.getElementById('subCat');

mainCat.addEventListener('change', function() {
    const pid = this.value;
    subCat.innerHTML = '<option value="">Loading…</option>';
    if (!pid) {
        subCat.innerHTML = '<option value="">— Sub Category (optional) —</option>';
        return;
    }
    subCat.innerHTML = '<option value="' + pid + '" selected>— Sub Category (optional) —</option>';
    fetch('<?= BASE_URL ?>/modules/categories/sub.php?parent_id=' + pid)
        .then(r => r.text())
        .then(html => {
            subCat.innerHTML = '<option value="' + pid + '">— Sub Category (optional) —</option>' +
                html.replace('<option value="">— Sub Category (optional) —</option>', '');
        });
});

// ─────────────────────────────────────────────────────────────────────────────
// ON PAGE LOAD — trigger all previews for existing values (edit mode)
// ─────────────────────────────────────────────────────────────────────────────
(function init() {
    revealTaxPreview( 'purTaxSel',  'purTaxPreview',  'purTaxGst',  'purTaxFurther',  'purTaxWht');
    revealDiscPreview('purDiscSel', 'purDiscPreview', 'purDiscStd', 'purDiscExtra');
    revealTaxPreview( 'salTaxSel',  'salTaxPreview',  'salTaxGst',  'salTaxFurther',  'salTaxWht');
    revealDiscPreview('salDiscSel', 'salDiscPreview', 'salDiscStd', 'salDiscExtra');
    recalcAll();
})();

// ─────────────────────────────────────────────────────────────────────────────
// CREATE-ONLY OPENING STOCK UNIT & COST LABEL SYNC
// ─────────────────────────────────────────────────────────────────────────────
(function () {
    const baseSel   = document.getElementById('baseUomSel');
    const pkgSel    = document.getElementById('pkgUomSel');
    const pkgFactor = document.getElementById('pkgFactorInput');
    const uomMode   = document.getElementById('openingUomMode');
    const costLbl   = document.getElementById('openingCostLabel');
    if (!uomMode && !costLbl) return;

    function syncOpeningLabels() {
        const baseOpt = baseSel && baseSel.selectedOptions[0];
        const baseLabel = (baseOpt && baseOpt.value) ? baseOpt.textContent.trim() : 'Base Unit';
        let pkgLabel = 'Packaging Unit';
        let packReady = false;
        if (pkgSel && pkgFactor) {
            const pOpt = pkgSel.selectedOptions[0];
            const fac  = parseFloat(pkgFactor.value || '0');
            if (pOpt && pOpt.value && fac > 0) {
                pkgLabel = pOpt.textContent.trim();
                packReady = true;
            }
        }
        if (uomMode) {
            const oBase = uomMode.querySelector('option[value="base"]');
            const oPack = uomMode.querySelector('option[value="packaging"]');
            if (oBase) oBase.textContent = baseLabel;
            if (oPack) {
                oPack.textContent = pkgLabel;
                oPack.disabled = !packReady;
                if (!packReady && uomMode.value === 'packaging') {
                    uomMode.value = 'base';
                }
            }
        }
        if (costLbl) {
            const activeUnit = (uomMode && uomMode.value === 'packaging' && packReady) ? pkgLabel : baseLabel;
            costLbl.textContent = 'Opening Cost per ' + activeUnit;
        }
    }

    baseSel?.addEventListener('change', syncOpeningLabels);
    pkgSel?.addEventListener('change', syncOpeningLabels);
    pkgFactor?.addEventListener('input', syncOpeningLabels);
    uomMode?.addEventListener('change', syncOpeningLabels);
    syncOpeningLabels();
})();
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
