<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';

require_login();
require_module('procurement');
require_once __DIR__ . '/../../includes/access_map.php';
$edit_id = (int)($_POST['po_id'] ?? 0);   // v13.6 A2: >0 = update a DRAFT PO with nothing received
require_access($edit_id > 0 ? 'purchases.po.edit' : 'purchases.po.create'); // v13 Step 2
$back = $edit_id > 0 ? 'po_edit.php?id=' . $edit_id : 'po_new.php';


if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: po_list.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$wht_base = company_wht_base($pdo, $cid);   // v13.6 P3-7: company WHT base (gross | net)
$wht_on   = wht_enabled($cid);               // v13.6: no WHT unless wht_deduction is ON (tax_columns_ui alone never adds it)
$user_id = (int)$_SESSION['user_id'];

$supplier_id = (int)($_POST['supplier_id'] ?? 0);
$po_date = $_POST['po_date'] ?? date('Y-m-d');
$lines_raw = $_POST['lines'] ?? [];

if ($supplier_id === 0 || empty($lines_raw)) {
    flash('Supplier and lines are required.', 'danger');
    header('Location: po_list.php');
    exit;
}
if (!is_valid_calendar_date((string)$po_date)) {
    flash('Invalid purchase order date.', 'danger');
    header('Location: ' . $back);
    exit;
}
try {
    assert_not_future((string)$po_date, 'Purchase order date');
} catch (\Throwable $e) {
    flash($e->getMessage(), 'danger');
    header('Location: ' . $back);
    exit;
}

$sOwn = $pdo->prepare('SELECT 1 FROM suppliers WHERE id = ? AND company_id = ?');
$sOwn->execute([$supplier_id, $cid]);
if (!$sOwn->fetchColumn()) {
    flash('Supplier access denied or not found.', 'danger');
    header('Location: po_list.php');
    exit;
}

$processed_lines = [];
$subtotal_raw    = 0.0;
$discount_total  = 0.0;
$tax_total       = 0.0;
$purchase_total  = 0.0;

$prod_stmt = $pdo->prepare('SELECT purchase_tax_profile_id, purchase_discount_profile_id, cost_price, price_basis FROM products WHERE id = ? AND company_id = ? AND is_active = 1');
$uom_stmt  = $pdo->prepare('SELECT MAX(factor) AS factor FROM product_uom_conversions WHERE product_id = ? AND company_id = ?');
$tax_stmt  = $pdo->prepare('SELECT gst_percent, further_tax_percent, wht_percent FROM tax_profiles WHERE id = ? AND company_id = ?');
$disc_stmt = $pdo->prepare('SELECT standard_discount_percent, extra_discount_percent FROM discount_profiles WHERE id = ? AND company_id = ?');


// v8: transactional tax/discount gates (product defaults are ignored when OFF)
$ui_tax_enabled  = tax_ui_enabled($cid);
$ui_disc_enabled = discount_ui_enabled($cid);
$has_pack        = !empty(feature_flag($cid, 'packaging_uom'));
$has_mbonus      = !empty(feature_flag($cid, 'manual_bonus_qty'));

foreach ($lines_raw as $ln) {
    $pid = (int)($ln['product_id'] ?? 0);
    if ($pid === 0) continue;

    $prod_stmt->execute([$pid, $cid]);
    $prod = $prod_stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prod) {
        flash("Product ID $pid is inactive, not found, or unauthorized.", 'danger');
        header('Location: ' . $back);
        exit;
    }
    
    $qty       = (float)($ln['qty'] ?? 1);
    $loose     = $has_pack ? max(0.0, (float)($ln['loose_qty'] ?? 0)) : 0.0;
    $bonus_qty = $has_mbonus ? max(0.0, (float)($ln['bonus_qty'] ?? 0)) : 0.0;
    $bonus_uom = ($has_pack && ($ln['bonus_uom'] ?? 'base') === 'packaging') ? 'packaging' : 'base';
    $unit_cost = (float)($ln['unit_cost'] ?? 0);
    $line_uom  = ($has_pack && ($ln['line_uom'] ?? 'base') === 'packaging') ? 'packaging' : 'base';

    // Zero-Trust: fetch packaging factor server-side from product_uom_conversions
    $uom_stmt->execute([$pid, $cid]);
    $uom_conv = $uom_stmt->fetch(PDO::FETCH_ASSOC);
    $factor   = $uom_conv && $uom_conv['factor'] !== null ? (float)$uom_conv['factor'] : 1.0000;
    $f        = max(1.0, $factor);

    if ($unit_cost <= 0 && (float)$prod['cost_price'] > 0) {
        $cat_base_cost = product_base_unit_cost($pdo, $cid, $pid);
        if ($cat_base_cost <= 0) {
            $cat_base_cost = (float)$prod['cost_price'];
            if (($prod['price_basis'] ?? 'base') === 'packaging' && $f > 1.0) {
                $cat_base_cost = $cat_base_cost / $f;
            }
        }
        $unit_cost = ($line_uom === 'packaging') ? ($cat_base_cost * $f) : $cat_base_cost;
    }
    
    $ordered_base = ($line_uom === 'packaging' ? $qty * $f : $qty) + $loose;
    $bonus_base   = ($bonus_uom === 'packaging' ? $bonus_qty * $f : $bonus_qty);
    $base_qty     = $ordered_base + $bonus_base;
    $billable_base_qty = $ordered_base;

    $base_cost = $unit_cost;
    if ($line_uom === 'packaging') {
        $base_cost = $unit_cost / $f;
    }

    $gross = round($billable_base_qty * $base_cost, 2);
    
    $gst_pct = 0.0; $ft_pct = 0.0; $wht_pct = 0.0;
    $tax_profile_id = $prod['purchase_tax_profile_id'] ? (int)$prod['purchase_tax_profile_id'] : null;
    if (!$ui_tax_enabled) { $tax_profile_id = null; }      // v8: tax flag OFF → input tax 0.00
    if ($tax_profile_id) {
        $tax_stmt->execute([$tax_profile_id, $cid]);
        $tax = $tax_stmt->fetch(PDO::FETCH_ASSOC);
        if ($tax) {
            $gst_pct = (float)$tax['gst_percent'];
            $ft_pct  = (float)$tax['further_tax_percent'];
            $wht_pct = $wht_on ? (float)$tax['wht_percent'] : 0.0;
        }
    }
    
    $std_disc = 0.0; $ext_disc = 0.0;
    $discount_profile_id = $prod['purchase_discount_profile_id'] ? (int)$prod['purchase_discount_profile_id'] : null;
    if (!$ui_disc_enabled) { $discount_profile_id = null; } // v8: discount flag OFF → discount 0.00
    if ($discount_profile_id) {
        $disc_stmt->execute([$discount_profile_id, $cid]);
        $disc = $disc_stmt->fetch(PDO::FETCH_ASSOC);
        if ($disc) {
            $std_disc = (float)$disc['standard_discount_percent'];
            $ext_disc = (float)$disc['extra_discount_percent'];
        }
    }

    $std_disc_amt = round($gross * ($std_disc / 100), 2);
    $ext_disc_amt = round($gross * ($ext_disc / 100), 2);
    $net = round($gross - ($std_disc_amt + $ext_disc_amt), 2);

    $gst_amt = round($net * ($gst_pct / 100), 2);
    $ft_amt  = round($net * ($ft_pct / 100), 2);
    $line_total = round($net + $gst_amt + $ft_amt, 2);
    $wht_amt = round(calculate_wht_amount($net, $gst_amt, $ft_amt, $wht_pct, $wht_base), 2);   // v13.6 P3-7 / N-2

    $net_unit_price = $base_qty > 0 ? round($net / $base_qty, 4) : $base_cost;

    $subtotal_raw    += $net;
    $discount_total  += ($std_disc_amt + $ext_disc_amt);
    $tax_total       += ($gst_amt + $ft_amt);
    $purchase_total  += $line_total;

    $processed_lines[] = [
        'product_id' => $pid,
        'uom_type'   => $line_uom,
        'packaging_factor' => $f,
        'qty'        => $qty,
        'loose_qty'  => $loose,
        'bonus_qty'  => $bonus_qty,
        'bonus_uom'  => $bonus_uom,
        'base_qty'   => $base_qty,
        'unit_cost'  => $unit_cost,
        'tax_profile_id' => $tax_profile_id,
        'discount_profile_id' => $discount_profile_id,
        'std_disc_amt' => $std_disc_amt,
        'ext_disc_amt' => $ext_disc_amt,
        'gst_amt'    => $gst_amt,
        'ft_amt'     => $ft_amt,
        'wht_pct'    => $wht_pct,
        'wht_amt'    => $wht_amt,
        'line_total' => $line_total,
        'net_unit_price' => $net_unit_price,
    ];
}

if (empty($processed_lines)) {
    flash('Please add at least one valid product line.', 'danger');
    header('Location: ' . $back);
    exit;
}

$subtotal = round($subtotal_raw, 2);
$final_discount = round($discount_total, 2);
$final_tax = round($tax_total, 2);
$final_total = round($purchase_total, 2);

$po_id = 0;
$pdo->beginTransaction();
try {
    form_nonce_claim($pdo, $cid);
    if ($edit_id > 0) {
        $lk = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ? AND company_id = ? FOR UPDATE');
        $lk->execute([$edit_id, $cid]);
        $old_po = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$old_po) throw new Exception('Purchase Order not found.');
        $rc = $pdo->prepare('SELECT COALESCE(SUM(received_qty), 0) FROM purchase_order_items WHERE po_id = ?');
        $rc->execute([$edit_id]);
        if ($old_po['status'] !== 'draft' || (float)$rc->fetchColumn() > 0.0001) {
            throw new Exception('Only draft Purchase Orders with nothing received can be edited.');
        }
        $pdo->prepare('UPDATE purchase_orders SET supplier_id = ?, po_date = ?, subtotal = ?, discount_amount = ?, tax_amount = ?, total_amount = ? WHERE id = ? AND company_id = ?')
            ->execute([$supplier_id, $po_date, $subtotal, $final_discount, $final_tax, $final_total, $edit_id, $cid]);
        $pdo->prepare('DELETE FROM purchase_order_items WHERE po_id = ?')->execute([$edit_id]);
        $po_id = $edit_id;
        $po_number = (string)$old_po['po_number'];
        audit_event($pdo, $cid, $user_id, 'po_edited', 'purchase_order', $edit_id,
            ['total_amount' => (float)$old_po['total_amount'], 'supplier_id' => (int)$old_po['supplier_id']],
            ['total_amount' => $final_total, 'supplier_id' => $supplier_id, 'lines' => count($processed_lines)]);
    } else {
    $stmt = $pdo->prepare(
        'INSERT INTO purchase_orders (company_id, supplier_id, po_date, status, subtotal, discount_amount, tax_amount, total_amount, created_by) 
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$cid, $supplier_id, $po_date, 'draft', $subtotal, $final_discount, $final_tax, $final_total, $user_id]);
    $po_id = (int)$pdo->lastInsertId();
    
    $po_number = 'PO-' . date('Ymd') . '-' . $po_id;
    $upd1 = $pdo->prepare('UPDATE purchase_orders SET po_number = ? WHERE id = ? AND company_id = ?');
    $upd1->execute([$po_number, $po_id, $cid]);
    if ($upd1->rowCount() === 0) {
        throw new Exception("Failed to finalize PO record.");
    }
    }
    
    $item_stmt = $pdo->prepare(
        'INSERT INTO purchase_order_items 
         (po_id, product_id, uom_type, packaging_factor, qty, loose_qty, bonus_qty, bonus_uom_type, base_qty, cost_price, tax_profile_id, tax_amount, discount_profile_id, discount_amount, wht_percent, wht_amount, net_unit_price, total_price) 
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    
    foreach ($processed_lines as $ln) {
        $line_disc = $ln['std_disc_amt'] + $ln['ext_disc_amt'];
        $line_tax = $ln['gst_amt'] + $ln['ft_amt'];
        $item_stmt->execute([
            $po_id, $ln['product_id'], $ln['uom_type'], $ln['packaging_factor'], $ln['qty'], $ln['loose_qty'], $ln['bonus_qty'], $ln['bonus_uom'], $ln['base_qty'], 
            $ln['unit_cost'], $ln['tax_profile_id'], $line_tax, $ln['discount_profile_id'], $line_disc, $ln['wht_pct'], $ln['wht_amt'], $ln['net_unit_price'], $ln['line_total']
        ]);
    }
    
    $pdo->commit();
    flash("Purchase Order $po_number " . ($edit_id > 0 ? 'updated.' : 'created successfully.'), 'success');
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Error: ' . $e->getMessage(), 'danger');
}

header('Location: ' . ($po_id > 0 ? 'po_view.php?id=' . $po_id : $back));
exit;
