<?php
/**
 * modules/products/save.php — POST handler for product CRUD
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/opening_stock_helper.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products'); require_permission('products.create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }

$pdo    = get_pdo();
$cid    = (int)$_SESSION['company_id'];
$action = $_POST['action'] ?? '';

// ── Delete ────────────────────────────────────────────────────────────────────
if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    // Fix REF-02 + P2 lock: stock on hand blocks removal inside transaction with FOR UPDATE
    $refs = [['stock_ledger','product_id'],['invoice_items','product_id'],['quotation_items','product_id'],
             ['sales_order_items','product_id'],['purchase_order_items','product_id'],['quick_purchase_items','product_id'],
             ['purchase_return_items','product_id'],['sales_return_items','product_id'],['stock_adjustment_items','product_id'],
             ['stock_transfer_items','product_id'],['cycle_count_items','product_id'],['price_list_items','product_id'],
             ['discount_schemes','product_id']];
    $pdo->beginTransaction();
    try {
        $onHand = $pdo->prepare('SELECT COUNT(*) FROM stock_levels WHERE product_id = ? AND company_id = ? AND ABS(qty_on_hand) > 0.0001 FOR UPDATE');
        $onHand->execute([$id, $cid]);
        if ((int)$onHand->fetchColumn() > 0) {
            $pdo->rollBack();
            flash('This product still has stock on hand. Adjust stock to zero before removing it.', 'danger');
            header('Location: index.php'); exit;
        }
        $res = delete_or_archive($pdo, 'products', $id, $cid, $refs);
        if ($res === 'deleted') {
            $pdo->prepare('DELETE FROM product_uom_conversions WHERE product_id = ? AND company_id = ?')->execute([$id, $cid]);
            $pdo->prepare('DELETE FROM stock_levels WHERE product_id = ? AND company_id = ?')->execute([$id, $cid]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Could not remove product: ' . $e->getMessage(), 'danger');
        header('Location: index.php'); exit;
    }
    flash($res === 'archived' ? 'Product has transaction history, so it was archived (set inactive) instead of deleted.'
        : ($res === 'deleted' ? 'Product deleted.' : 'Product not found.'), 'warning');
    header('Location: index.php'); exit;
}

// ── Create / Update ───────────────────────────────────────────────────────────
if ($action !== 'create' && $action !== 'update') { header('Location: index.php'); exit; }

$name        = trim($_POST['name'] ?? '');
$sku         = strtoupper(trim($_POST['sku'] ?? ''));
$barcode     = trim($_POST['barcode'] ?? '') ?: null;
$description = trim($_POST['description'] ?? '') ?: null;
$cost        = (float)($_POST['cost_price'] ?? 0);
$sale        = (float)($_POST['sale_price'] ?? 0);
$reorder     = (float)($_POST['reorder_level'] ?? 0);
$price_basis = in_array($_POST['price_basis'] ?? '', ['base','packaging']) ? $_POST['price_basis'] : 'base';
$is_active   = !empty($_POST['is_active']) ? 1 : 0;

// Category: if sub selected, use that; otherwise use main
$cat_id      = !empty($_POST['category_id'])      ? (int)$_POST['category_id']      : null;
$main_cat_id = !empty($_POST['main_category_id']) ? (int)$_POST['main_category_id'] : null;
// If category_id equals main_category_id (no sub selected), keep as-is
if ($cat_id === $main_cat_id) { $cat_id = $main_cat_id; }

$base_uom_id = !empty($_POST['base_uom_id']) ? (int)$_POST['base_uom_id'] : null;
$pkg_uom_id  = !empty($_POST['pkg_uom_id'])  ? (int)$_POST['pkg_uom_id']  : null;
$pkg_factor  = !empty($_POST['pkg_factor'])  ? (float)$_POST['pkg_factor'] : null;

// Nullable FK fields
$pur_tax  = !empty($_POST['purchase_tax_profile_id'])      ? (int)$_POST['purchase_tax_profile_id']      : null;
$sal_tax  = !empty($_POST['sale_tax_profile_id'])          ? (int)$_POST['sale_tax_profile_id']          : null;
$pur_disc = !empty($_POST['purchase_discount_profile_id']) ? (int)$_POST['purchase_discount_profile_id'] : null;
$sal_disc = !empty($_POST['sale_discount_profile_id'])     ? (int)$_POST['sale_discount_profile_id']     : null;
// v8: product-level default profiles are always saved (independent of the tax/discount
// UI flags) — but only profiles owned by this tenant are accepted.
$__own = static function (PDO $pdo, string $table, ?int $id, int $cid): ?int {
    if ($id === null) return null;
    $st = $pdo->prepare("SELECT id FROM {$table} WHERE id = ? AND company_id = ?");
    $st->execute([$id, $cid]);
    return $st->fetchColumn() ? $id : null;
};
$__pdo = get_pdo();
$pur_tax  = $__own($__pdo, 'tax_profiles', $pur_tax, (int)$cid);
$sal_tax  = $__own($__pdo, 'tax_profiles', $sal_tax, (int)$cid);
$pur_disc = $__own($__pdo, 'discount_profiles', $pur_disc, (int)$cid);
$sal_disc = $__own($__pdo, 'discount_profiles', $sal_disc, (int)$cid);

if ($name === '' || $sku === '') {
    flash('Product name and SKU are required.', 'danger');
    $back = $action === 'update' ? 'form.php?id=' . (int)($_POST['id'] ?? 0) : 'form.php';
    header('Location: ' . $back); exit;
}

// ── v14 Phase F: LAW 2 hidden fields + friendly validation ──
$__back = $action === 'update' ? 'form.php?id=' . (int)($_POST['id'] ?? 0) : 'form.php';
$__fail = static function (string $m) use ($__back): void { flash($m, 'danger'); header('Location: ' . $__back); exit; };
if ($cost < 0 || $sale < 0) $__fail('Prices cannot be negative.');
$show_tax  = tax_ui_enabled((int)$cid);
$show_disc = discount_ui_enabled((int)$cid);
$show_pack = !empty(feature_flag((int)$cid, 'packaging_uom'));
$__cur = null;
if ($action === 'update') {
    $__st = $__pdo->prepare('SELECT * FROM products WHERE id = ? AND company_id = ?');
    $__st->execute([(int)($_POST['id'] ?? 0), (int)$cid]);
    $__cur = $__st->fetch(PDO::FETCH_ASSOC) ?: null;
}
if (!$show_tax)  { $pur_tax  = $__cur ? ($__cur['purchase_tax_profile_id'] ?? null) : null;      $sal_tax  = $__cur ? ($__cur['sale_tax_profile_id'] ?? null) : null; }
if (!$show_disc) { $pur_disc = $__cur ? ($__cur['purchase_discount_profile_id'] ?? null) : null; $sal_disc = $__cur ? ($__cur['sale_discount_profile_id'] ?? null) : null; }
if (!$show_pack) {
    $price_basis = $__cur ? (string)($__cur['price_basis'] ?? 'base') : 'base';
    $pkg_uom_id  = null;
    $pkg_factor  = null;
} elseif (!$pkg_uom_id || !$pkg_factor || $pkg_factor <= 1) {
    $price_basis = 'base';
}
$__dup = $__pdo->prepare('SELECT 1 FROM products WHERE company_id = ? AND sku = ? AND id <> ? LIMIT 1');
$__dup->execute([(int)$cid, $sku, (int)($__cur['id'] ?? 0)]);
if ($__dup->fetchColumn()) $__fail('SKU ' . $sku . ' is already used by another product.');
$__bc = trim((string)$barcode);
if ($__bc !== '' && !($__cur && $__bc === (string)($__cur['barcode'] ?? '')) && !preg_match('/^[A-Za-z0-9-]{4,32}$/', $__bc)) {
    $__fail('Barcode must be 4–32 letters, digits or dashes.');
}

// Create-only Master Product Opening Stock validation (update strictly ignores opening_* fields)
$open_qty_raw  = $action === 'create' ? trim((string)($_POST['opening_qty'] ?? '')) : '';
$open_qty      = 0.0;
$open_cost_raw = '';
if ($action === 'create' && $open_qty_raw !== '') {
    if (!is_numeric($open_qty_raw)) {
        $__fail('Opening quantity must be a valid number.');
    }
    $open_qty = (float)$open_qty_raw;
    if (!is_finite($open_qty) || $open_qty < 0) {
        $__fail('Opening quantity cannot be negative.');
    }
    if ($open_qty > 0) {
        if (!module_active('inventory') || !user_can('inventory.adjust')) {
            http_response_code(403);
            exit('You do not have permission to record opening stock.');
        }
        $open_cost_raw = trim((string)($_POST['opening_unit_cost'] ?? ''));
        if ($open_cost_raw !== '' && (!is_numeric($open_cost_raw) || !is_finite((float)$open_cost_raw) || (float)$open_cost_raw < 0)) {
            $__fail('Opening unit cost cannot be negative.');
        }
    }
}

// v12: barcode — validated, unique per company, auto-generated on save when labels are ON and left blank
require_once __DIR__ . '/../../includes/barcode_helpers.php';
$self_id = $action === 'update' ? (int)($_POST['id'] ?? 0) : 0;
try {
    $barcode = normalise_barcode($barcode);
    if ($barcode !== null && barcode_in_use($pdo, $cid, $barcode, $self_id)) {
        throw new RuntimeException('Barcode ' . $barcode . ' is already used by another product.');
    }
    if ($barcode === null && feature_flag($cid, 'product_labels')) {
        $barcode = generate_barcode($pdo, $cid);
    }
} catch (Throwable $e) {
    flash($e->getMessage(), 'danger');
    header('Location: ' . ($self_id ? 'form.php?id=' . $self_id : 'form.php')); exit;
}

try {
    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);

    if ($action === 'create') {
        $pdo->prepare(
            'INSERT INTO products
                (company_id, category_id, base_uom_id, purchase_tax_profile_id, sale_tax_profile_id,
                 purchase_discount_profile_id, sale_discount_profile_id,
                 sku, barcode, name, description, cost_price, sale_price, reorder_level, price_basis, is_active)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $cid, $cat_id, $base_uom_id, $pur_tax, $sal_tax, $pur_disc, $sal_disc,
            $sku, $barcode, $name, $description, $cost, $sale, $reorder, $price_basis, $is_active,
        ]);
        $prod_id = (int)$pdo->lastInsertId();

        // UoM conversion (only meaningful when packaging_uom is enabled and factor > 1)
        $has_saved_pack = false;
        if ($show_pack && $pkg_uom_id && $pkg_factor && $pkg_factor > 1) {
            $pdo->prepare(
                'INSERT INTO product_uom_conversions (company_id, product_id, from_uom_id, to_uom_id, factor)
                 VALUES (?,?,?,?,?)'
            )->execute([$cid, $prod_id, $base_uom_id, $pkg_uom_id, $pkg_factor]);
            $has_saved_pack = true;
        }

        $open_msg = '';
        if ($open_qty > 0) {
            $entry_uom_id = 0;
            if ($show_pack && ($_POST['opening_uom_mode'] ?? 'base') === 'packaging' && $has_saved_pack && $pkg_uom_id) {
                $entry_uom_id = (int)$pkg_uom_id;
            }
            $open_res = post_opening_stock($pdo, $cid, (int)$_SESSION['user_id'], $prod_id, $open_qty, [
                'warehouse_id' => (int)($_POST['opening_warehouse_id'] ?? 0),
                'entry_uom_id' => $entry_uom_id,
                'unit_cost'    => $open_cost_raw === '' ? null : (float)$open_cost_raw,
                'opening_date' => trim((string)($_POST['opening_date'] ?? '')) ?: date('Y-m-d'),
                'notes'        => trim((string)($_POST['opening_notes'] ?? '')) ?: 'Opening stock on product creation',
                'source'       => 'product_create',
            ]);
            $open_msg = ' Opening stock recorded (' . rtrim(rtrim(number_format($open_res['base_qty'], 4, '.', ''), '0'), '.') . ' base unit(s) @ PKR ' . number_format($open_res['unit_cost'], 4) . ').';
        }

        $pdo->commit();
        flash('Product created successfully.' . $open_msg);
        header('Location: form.php?id=' . $prod_id); exit;

    } else {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare(
            'UPDATE products SET
                category_id=?, base_uom_id=?, purchase_tax_profile_id=?, sale_tax_profile_id=?,
                purchase_discount_profile_id=?, sale_discount_profile_id=?,
                sku=?, barcode=?, name=?, description=?, cost_price=?, sale_price=?, reorder_level=?, price_basis=?, is_active=?
             WHERE id=? AND company_id=?'
        )->execute([
            $cat_id, $base_uom_id, $pur_tax, $sal_tax, $pur_disc, $sal_disc,
            $sku, $barcode, $name, $description, $cost, $sale, $reorder, $price_basis, $is_active,
            $id, $cid,
        ]);

        // Upsert or clear UoM conversion when packaging_uom is enabled (preserve intact when OFF)
        if ($show_pack) {
            if ($pkg_uom_id && $pkg_factor && $pkg_factor > 1) {
                $exists = $pdo->prepare('SELECT id FROM product_uom_conversions WHERE product_id=? AND company_id=? LIMIT 1');
                $exists->execute([$id, $cid]);
                if ($exists->fetchColumn()) {
                    $pdo->prepare(
                        'UPDATE product_uom_conversions SET from_uom_id=?, to_uom_id=?, factor=? WHERE product_id=? AND company_id=?'
                    )->execute([$base_uom_id, $pkg_uom_id, $pkg_factor, $id, $cid]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO product_uom_conversions (company_id, product_id, from_uom_id, to_uom_id, factor)
                         VALUES (?,?,?,?,?)'
                    )->execute([$cid, $id, $base_uom_id, $pkg_uom_id, $pkg_factor]);
                }
            } else {
                $pdo->prepare('DELETE FROM product_uom_conversions WHERE product_id=? AND company_id=?')->execute([$id, $cid]);
            }
        }
        $pdo->commit();
        flash('Product updated.');
        header('Location: form.php?id=' . $id); exit;
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $msg = ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) == 1062 && stripos($e->getMessage(), 'sku') !== false)
        ? 'SKU ' . $sku . ' is already used by another product.' : 'Error saving product: ' . $e->getMessage();
    flash($msg, 'danger');
    $back = $action === 'update' ? 'form.php?id=' . (int)($_POST['id'] ?? 0) : 'form.php';
    header('Location: ' . $back); exit;
}
