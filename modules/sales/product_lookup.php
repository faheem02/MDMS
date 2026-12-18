<?php
/**
 * modules/sales/product_lookup.php — AJAX product search for invoice line items
 * GET ?q=search_term
 *
 * Returns JSON array. Each row includes:
 *   base_uom_id, base_uom_name, base_uom_abbr
 *   packaging_uom_id, packaging_uom_name, packaging_factor (COALESCE 1)
 *   base_sale_price  — price per atomic base unit (always safe for ledger)
 *   pack_sale_price  — price per packaging unit (for invoice display)
 *
 * price_basis logic:
 *   'packaging': stored price is per pack → base = stored/factor, pack = stored
 *   'base':      stored price is per base → base = stored,         pack = stored*factor
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

$pdo = get_pdo();
$cid = (int)($_SESSION['company_id'] ?? 0);
if ($cid <= 0 || !(module_active('sales') || module_active('procurement') || module_active('customers_suppliers') || module_active('inventory') || module_active('products'))) {
    http_response_code(403);
    echo json_encode(['error' => 'Access denied.']);
    exit;
}

$q   = trim($_GET['q'] ?? '');
require_once __DIR__ . '/../../includes/permission_gate.php';
// purchases.view, or a purchase-entry permission (a QP/PO/return clerk must see the cost they key in)
$show_cost = (($_GET['mode'] ?? '') === 'purchase')
    && (user_can('purchases.view') || user_can('purchases.quick_purchase.create') || user_can('purchases.po.create') || user_can('purchases.returns.create'));

// Resolve warehouse_id: enforce tenant active default warehouse when warehouse_multi is OFF,
// or when warehouse_id is empty / 0 / unauthorized.
$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
$rawWh = $_GET['warehouse_id'] ?? '';
$wh    = ($has_multi_wh && $rawWh !== '' && is_numeric((string)$rawWh)) ? max(0, (int)$rawWh) : 0;
if ($wh > 0) {
    $whOwn = $pdo->prepare('SELECT id FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1 LIMIT 1');
    $whOwn->execute([$wh, $cid]);
    if (!$whOwn->fetchColumn()) {
        $wh = 0;
    }
}
if ($wh === 0) {
    $defWh = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1');
    $defWh->execute([$cid]);
    $wh = (int)($defWh->fetchColumn() ?: 0);
    if ($wh === 0) {
        $anyWh = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1');
        $anyWh->execute([$cid]);
        $wh = (int)($anyWh->fetchColumn() ?: 0);
    }
}

$binds = [':cid' => $cid, ':cid1' => $cid, ':cid2' => $cid, ':cid3' => $cid, ':wh1' => $wh, ':wh2' => $wh];

$selectCols = "
        SELECT p.id, p.name, p.sku, p.barcode, p.category_id,
               p.sale_price, p.cost_price, p.price_basis,
               p.base_uom_id,
               bu.name         AS base_uom_name,
               bu.abbreviation AS base_uom_abbr,
               tp.gst_percent, tp.further_tax_percent, tp.wht_percent,
               dp.standard_discount_percent, dp.extra_discount_percent,
               ptp.gst_percent AS purchase_gst_percent,
               ptp.further_tax_percent AS purchase_further_tax_percent,
               ptp.wht_percent AS purchase_wht_percent,
               pdp.standard_discount_percent AS purchase_standard_discount_percent,
               pdp.extra_discount_percent AS purchase_extra_discount_percent,
               COALESCE(uc.factor, 1)  AS packaging_factor,
               uc.to_uom_id            AS packaging_uom_id,
               pu.name                 AS packaging_uom_name,
               COALESCE(sl.qty, 0)     AS current_stock
        FROM products p
        LEFT JOIN units_of_measure  bu  ON bu.id  = p.base_uom_id
        LEFT JOIN tax_profiles      tp  ON tp.id  = p.sale_tax_profile_id
        LEFT JOIN discount_profiles dp  ON dp.id  = p.sale_discount_profile_id
        LEFT JOIN tax_profiles      ptp ON ptp.id = p.purchase_tax_profile_id
        LEFT JOIN discount_profiles pdp ON pdp.id = p.purchase_discount_profile_id
        -- UI-04: one packaging row per product (largest factor) and stock aggregated BEFORE
        -- joining, so SUM() is never multiplied by the number of UoM conversions.
        LEFT JOIN (SELECT c1.product_id, c1.factor, c1.to_uom_id
                     FROM product_uom_conversions c1
                     JOIN (SELECT product_id, MAX(id) AS id FROM product_uom_conversions
                            WHERE company_id = :cid1 AND factor = (SELECT MAX(c3.factor) FROM product_uom_conversions c3
                                                                    WHERE c3.product_id = product_uom_conversions.product_id AND c3.company_id = :cid2)
                            GROUP BY product_id) pick ON pick.id = c1.id) uc ON uc.product_id = p.id
        LEFT JOIN units_of_measure  pu ON pu.id = uc.to_uom_id
        LEFT JOIN (SELECT product_id, SUM(qty_on_hand) AS qty
                     FROM stock_levels
                    WHERE company_id = :cid3 AND (:wh1 > 0 AND warehouse_id = :wh2)
                    GROUP BY product_id) sl ON sl.product_id = p.id
";

$barcode = trim((string)($_GET['barcode'] ?? ''));
// v13.6 A2: edit-screen hydration — exact product ids (tenant-scoped, active only, max 200)
$idList = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? '')))))), 0, 200);
if ($idList) {
    $idBinds = [];
    foreach ($idList as $k => $v) { $idBinds[':id' . $k] = $v; }
    $stmt = $pdo->prepare($selectCols . '
        WHERE p.company_id = :cid AND p.is_active = 1 AND p.id IN (' . implode(',', array_keys($idBinds)) . ')
        ORDER BY p.id ASC
    ');
    $stmt->execute($binds + $idBinds);
} elseif ($barcode !== '') {
    // v12: keyboard-wedge scanner — exact barcode (or SKU) match, tenant-scoped, one row max
    $stmt = $pdo->prepare($selectCols . "
        WHERE p.company_id = :cid AND p.is_active = 1 AND (p.barcode = :bc1 OR p.sku = :bc2)
        ORDER BY (p.barcode = :bc3) DESC, p.id ASC
        LIMIT 1
    ");
    $stmt->execute($binds + [':bc1' => $barcode, ':bc2' => $barcode, ':bc3' => $barcode]);
} elseif (strlen($q) < 1) {
    // Empty query — return up to 50 active products for instant dropdown
    $stmt = $pdo->prepare($selectCols . "
        WHERE p.company_id = :cid AND p.is_active = 1
        ORDER BY p.name ASC
        LIMIT 50
    ");
    $stmt->execute($binds);
} else {
    $stmt = $pdo->prepare($selectCols . "
        WHERE p.company_id = :cid AND p.is_active = 1
          AND (p.name LIKE :q1 OR p.sku LIKE :q2 OR p.barcode LIKE :q3)
        ORDER BY CASE WHEN (p.name LIKE :qp1 OR p.sku LIKE :qp2) THEN 0 ELSE 1 END, p.name ASC
        LIMIT 50
    ");
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
    $contains = '%' . $escaped . '%';
    $prefix   = $escaped . '%';
    $stmt->execute($binds + [
        ':q1'  => $contains,
        ':q2'  => $contains,
        ':q3'  => $contains,
        ':qp1' => $prefix,
        ':qp2' => $prefix,
    ]);
}
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($rows as &$r) {
    // Cast numerics (sales + purchase profiles)
    $r['gst_percent']                         = (float)($r['gst_percent'] ?? 0);
    $r['further_tax_percent']                 = (float)($r['further_tax_percent'] ?? 0);
    $r['wht_percent']                         = (float)($r['wht_percent'] ?? 0);
    $r['standard_discount_percent']           = (float)($r['standard_discount_percent'] ?? 0);
    $r['extra_discount_percent']              = (float)($r['extra_discount_percent'] ?? 0);
    $r['purchase_gst_percent']                = (float)($r['purchase_gst_percent'] ?? 0);
    $r['purchase_further_tax_percent']        = (float)($r['purchase_further_tax_percent'] ?? 0);
    $r['purchase_wht_percent']                = (float)($r['purchase_wht_percent'] ?? 0);
    $r['purchase_standard_discount_percent']  = (float)($r['purchase_standard_discount_percent'] ?? 0);
    $r['purchase_extra_discount_percent']     = (float)($r['purchase_extra_discount_percent'] ?? 0);

    $factor       = max(1.0, (float)($r['packaging_factor'] ?? 1));
    $stored_sale  = (float)$r['sale_price'];
    $stored_cost  = (float)$r['cost_price'];

    // Derive both base and pack prices/costs from the stored value + price_basis
    if ($r['price_basis'] === 'packaging') {
        $base_sale = $stored_sale / $factor;
        $pack_sale = $stored_sale;
        $base_cost = $stored_cost / $factor;
        $pack_cost = $stored_cost;
    } else {
        $base_sale = $stored_sale;
        $pack_sale = $stored_sale * $factor;
        $base_cost = $stored_cost;
        $pack_cost = $stored_cost * $factor;
    }

    $r['base_sale_price']    = round($base_sale, 4);
    $r['pack_sale_price']    = round($pack_sale, 4);
    $r['base_cost_price']    = round($base_cost, 4);
    $r['pack_cost_price']    = round($pack_cost, 4);
    $r['base_purchase_cost'] = $r['base_cost_price'];
    $r['pack_purchase_cost'] = $r['pack_cost_price'];
    $r['packaging_factor']   = $factor;
    $r['current_stock']      = (float)($r['current_stock'] ?? 0);
    // Backward-compat aliases
    $r['sale_price']         = $r['base_sale_price'];
    $r['cost_price']         = $r['base_cost_price'];
    // v10 0.5: cost privacy — cost & purchase tax/discount fields only for purchase mode + purchases.view
    if (!$show_cost) {
        foreach (['cost_price', 'base_cost_price', 'pack_cost_price', 'base_purchase_cost', 'pack_purchase_cost',
                  'purchase_gst_percent', 'purchase_further_tax_percent', 'purchase_wht_percent',
                  'purchase_standard_discount_percent', 'purchase_extra_discount_percent'] as $k) {
            unset($r[$k]);
        }
    }
}
unset($r);

echo json_encode($rows);
