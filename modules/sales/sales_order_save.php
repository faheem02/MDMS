<?php
/**
 * modules/sales/sales_order_save.php — Standalone Sales Order Save Logic
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';

require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login();
require_module('sales');
$cid = (int)$_SESSION['company_id'];

require_once __DIR__ . '/../../includes/access_map.php';
$edit_id = (int)($_POST['sales_order_id'] ?? 0);   // v13.6 A2: >0 = update a DRAFT sales order
require_access($edit_id > 0 ? 'sales.sales_orders.edit' : 'sales.sales_orders.create'); // v10 LAW 2
$back = $edit_id > 0 ? 'sales_order_edit.php?id=' . $edit_id : 'sales_order_new.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: sales_orders_list.php');
    exit;
}

$customer_id    = !empty($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
$warehouse_id   = (int)($_POST['warehouse_id'] ?? 0);   // v13.6: no PHP warning on a malformed POST (validated below)
$branch_id      = (int)($_POST['branch_id'] ?? 0);
$order_date     = $_POST['sales_order_date'] ?? date('Y-m-d');
$delivery_due_date = !empty($_POST['delivery_due_date']) ? $_POST['delivery_due_date'] : null;
$notes          = $_POST['notes'] ?? '';
$lines          = $_POST['lines'] ?? [];

if (empty($lines)) {
    flash('Cannot create a sales order with zero items.', 'danger');
    header('Location: ' . $back);
    exit;
}
if (!is_valid_calendar_date((string)$order_date)) {
    flash('Invalid sales order date.', 'danger');
    header('Location: ' . $back);
    exit;
}

$pdo = get_pdo();
$wht_base = company_wht_base($pdo, $cid);   // v13.6 P3-7: company WHT base (gross | net)
$wht_on   = wht_enabled($cid);               // v13.6: no WHT unless wht_deduction is ON (tax_columns_ui alone never adds it)

// Phase 9: Multi-tenant warehouse fallback — Tier 1 companies submit a hidden
// warehouse_id; if missing or zero, resolve to company's active default.
$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
if (!$has_multi_wh || $warehouse_id <= 0) {
    $stmtDefWH = $pdo->prepare(
        'SELECT id FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1'
    );
    $stmtDefWH->execute([$cid]);
    $defWh = $stmtDefWH->fetchColumn();
    $warehouse_id = $defWh ? (int)$defWh : 0; // fix SEC-15: never tenant #1's warehouse
}

try {
    // 1. Validate customer & warehouse isolation (read-only prep before opening TX snapshot)
    if ($customer_id) {
        $stmt = $pdo->prepare('SELECT id FROM customers WHERE id = ? AND company_id = ? AND is_active = 1');
        $stmt->execute([$customer_id, $cid]);
        if (!$stmt->fetch()) throw new Exception("Invalid or unauthorized customer.");
    }

    $stmt = $pdo->prepare('SELECT id FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1');
    $stmt->execute([$warehouse_id, $cid]);
    if (!$stmt->fetch()) throw new Exception("Invalid or unauthorized warehouse.");

    $stmt = $pdo->prepare('SELECT id FROM branches WHERE id = ? AND company_id = ? AND is_active = 1');
    $stmt->execute([$branch_id, $cid]);
    if (!$stmt->fetch()) throw new Exception("Invalid or unauthorized branch.");

    // 2. Pre-fetch BOGO schemes for evaluation (only when bogo_schemes feature is ON)
    $active_schemes = [];
    if (!empty(feature_flag($cid, 'bogo_schemes'))) {
        $schemeStmt = $pdo->prepare("
            SELECT * FROM discount_schemes 
            WHERE company_id = ? 
              AND is_active = 1 
              AND rule_type = 'bogo_qty'
              AND (start_date IS NULL OR start_date <= ?)
              AND (end_date IS NULL OR end_date >= ?)
            ORDER BY (product_id IS NOT NULL) DESC, (category_id IS NOT NULL) DESC, id DESC
        ");
        $schemeStmt->execute([$cid, $order_date, $order_date]);
        $active_schemes = $schemeStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // 3. Pre-fetch Tax Profiles
    $taxStmt = $pdo->prepare('SELECT id, gst_percent, further_tax_percent, wht_percent FROM tax_profiles WHERE company_id = ?');
    $taxStmt->execute([$cid]);
    $tax_profiles = [];
    foreach ($taxStmt->fetchAll(PDO::FETCH_ASSOC) as $tp) {
        $tax_profiles[$tp['id']] = $tp;
    }

    // 4. Pre-fetch Discount Profiles
    $discStmt = $pdo->prepare('SELECT id, standard_discount_percent, extra_discount_percent FROM discount_profiles WHERE company_id = ?');
    $discStmt->execute([$cid]);
    $disc_profiles = [];
    foreach ($discStmt->fetchAll(PDO::FETCH_ASSOC) as $dp) {
        $disc_profiles[$dp['id']] = $dp;
    }

    $final_lines = [];
    $cross_product_rewards = [];
    $total_gross = 0.0;
    $total_disc  = 0.0;
    $total_tax   = 0.0;
    $total_net   = 0.0;
    $total_wht   = 0.0;

    // Progressive Disclosure: apply profiles only when UI flags are active
    $ui_tax_enabled  = tax_ui_enabled((int)$cid);
    $ui_disc_enabled = discount_ui_enabled((int)$cid);
    $has_pack        = !empty(feature_flag((int)$cid, 'packaging_uom'));
    $has_mbonus      = !empty(feature_flag((int)$cid, 'manual_bonus_qty'));

    foreach ($lines as $ln) {
        $pid        = (int)$ln['product_id'];
        if (!$pid) continue;

        $qty         = (float)($ln['qty'] ?? 0);
        $loose       = $has_pack ? max(0.0, (float)($ln['loose_qty'] ?? 0)) : 0.0;
        $manual_bonus= $has_mbonus ? max(0.0, (float)($ln['bonus_qty'] ?? 0)) : 0.0;
        $line_uom    = ($has_pack && ($ln['line_uom'] ?? 'base') === 'packaging') ? 'packaging' : 'base';

        // Fetch Product Data
        $pStmt = $pdo->prepare('SELECT * FROM products WHERE id = ? AND company_id = ? AND is_active = 1');
        $pStmt->execute([$pid, $cid]);
        $product = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$product) throw new Exception("Invalid product ID: $pid");

        // Unified UoM Normalization Logic
        $submitted_uom_id = ($has_pack && !empty($ln['uom_id'])) ? (int)$ln['uom_id'] : 0;

        // 1. Fetch all conversions for this product once (Golden Rule enforced)
        $convStmt = $pdo->prepare("SELECT to_uom_id, factor FROM product_uom_conversions WHERE product_id = ? AND company_id = ?");
        $convStmt->execute([$pid, $cid]);
        $factors = $convStmt->fetchAll(PDO::FETCH_KEY_PAIR); // [uom_id => factor]

        // 4. Apply Multiplier for Selected UoM
        // TODO WARNING: System currently assumes a maximum of ONE packaging UoM per product. If multiple packaging UoMs are introduced, a packaging_uom_id column must be added to the products table to determine which factor applies to sale_price.
        $multiplier = 1.0;
        $uom_id = $product['base_uom_id'];

        if ($has_pack && $submitted_uom_id > 0) {
            if ($submitted_uom_id == $product['base_uom_id']) {
                $uom_id = $submitted_uom_id;
            } elseif (isset($factors[$submitted_uom_id])) {
                $multiplier = (float)$factors[$submitted_uom_id];
                $uom_id = $submitted_uom_id;
            }
        }
        $multiplier = max(1.0, $multiplier);

        $ordered_base_qty      = ($qty * $multiplier) + $loose;
        
        $bonus_uom_id = ($has_pack && !empty($ln['bonus_uom_id'])) ? (int)$ln['bonus_uom_id'] : (int)$product['base_uom_id'];
        $bonus_multiplier = 1.0;
        if ($has_pack && $bonus_uom_id !== (int)$product['base_uom_id'] && isset($factors[$bonus_uom_id])) {
            $bonus_multiplier = max(1.0, (float)$factors[$bonus_uom_id]);
        }
        $manual_bonus_base_qty = $manual_bonus * $bonus_multiplier;

        if ($ordered_base_qty <= 0) continue;

        // 2. Determine True Base Price
        $base_price = (float)$product['sale_price'];
        if (($product['price_basis'] ?? 'base') === 'packaging') {
            // TODO WARNING: System currently assumes a maximum of ONE packaging UoM per product. If multiple packaging UoMs are introduced, a packaging_uom_id column must be added to the products table to determine which factor applies to sale_price.
            $pack_factor = !empty($factors) ? max($factors) : 1; 
            if ($pack_factor > 0) $base_price = $base_price / $pack_factor;
        }

        // 3. Price List Override (Operates on the true base price)
        if ($customer_id) {
            $plStmt = $pdo->prepare("
                SELECT pli.custom_base_price 
                FROM price_list_items pli 
                JOIN price_lists pl ON pl.id = pli.price_list_id 
                JOIN customers c ON c.price_list_id = pl.id
                WHERE c.id = ? AND pl.company_id = ? AND pli.product_id = ? AND pl.is_active = 1 
                LIMIT 1
            ");
            $plStmt->execute([$customer_id, $cid, $pid]);
            $custom_price = $plStmt->fetchColumn();
            if ($custom_price !== false) {
                $base_price = (float)$custom_price;
            }
        }
        
        $unit_price = $base_price * $multiplier;

        // Scheme Engine Evaluation
        $scheme_bonus_base = 0;
        foreach ($active_schemes as $scheme) {
            $matches = false;
            if ($scheme['product_id'] && $scheme['product_id'] == $pid) {
                $matches = true;
            } elseif (!$scheme['product_id'] && $scheme['category_id'] && $scheme['category_id'] == $product['category_id']) {
                $matches = true;
            } elseif (!$scheme['product_id'] && !$scheme['category_id']) {
                $matches = true;
            }

            if ($matches) {
                $thresh = (float)$scheme['threshold_qty'];
                if ($thresh > 0) {
                    $calculated_scheme_bonus_base = floor($ordered_base_qty / $thresh) * (float)$scheme['reward_bonus_qty'];
                    if ($calculated_scheme_bonus_base > 0) {
                        if (!empty($scheme['reward_product_id']) && $scheme['reward_product_id'] != $pid) {
                            // Cross-Product BOGO Separation
                            $cross_product_rewards[] = [
                                'reward_product_id' => $scheme['reward_product_id'],
                                'bonus_qty' => $calculated_scheme_bonus_base
                            ];
                        } else {
                            $scheme_bonus_base = $calculated_scheme_bonus_base;
                        }
                    }
                }
                break;
            }
        }
        $final_bonus_qty = $manual_bonus_base_qty + $scheme_bonus_base;
        $line_bonus_uom_id = ($final_bonus_qty > 0 && $bonus_uom_id > 0) ? $bonus_uom_id : null;

        // Complete Server-Side Zero-Trust Derivation (Taxes & Discounts)
        // Variables initialized to 0 first — skipping profile blocks must not leave them undefined
        $std_disc = 0.0; $ext_disc = 0.0;
        if ($ui_disc_enabled && !empty($product['sale_discount_profile_id']) && isset($disc_profiles[$product['sale_discount_profile_id']])) {
            $dp = $disc_profiles[$product['sale_discount_profile_id']];
            $std_disc = (float)$dp['standard_discount_percent'];
            $ext_disc = (float)$dp['extra_discount_percent'];
        }

        $gst = 0.0; $ft = 0.0; $wht = 0.0;
        if ($ui_tax_enabled && !empty($product['sale_tax_profile_id']) && isset($tax_profiles[$product['sale_tax_profile_id']])) {
            $tp = $tax_profiles[$product['sale_tax_profile_id']];
            $gst = (float)$tp['gst_percent'];
            $ft  = (float)$tp['further_tax_percent'];
            $wht = ($customer_id !== null && $wht_on) ? (float)$tp['wht_percent'] : 0.0;
        }

        $base_unit_price = ($multiplier > 1) ? ($unit_price / $multiplier) : $unit_price;
        $gross = $ordered_base_qty * $base_unit_price;

        $disc_factor = 1.0 - (($std_disc + $ext_disc) / 100);
        $net = $gross * $disc_factor;
        $line_tot = $net * (1.0 + ($gst / 100) + ($ft / 100));
        
        $wht_amount = calculate_wht_amount($net, $net * $gst / 100, $net * $ft / 100, $wht, $wht_base);   // v13.6 P3-7

        $final_lines[] = [
            'product_id' => $pid,
            'description' => '',
            'uom_id' => $uom_id,
            'qty' => $ordered_base_qty,
            'bonus_qty' => $final_bonus_qty,
            'bonus_uom_id' => $line_bonus_uom_id,
            'unit_price' => $base_unit_price,
            'std_disc' => $std_disc,
            'ext_disc' => $ext_disc,
            'gst' => $gst,
            'ft' => $ft,
            'wht' => $wht,
            'line_total' => $line_tot,
        ];

        $total_gross += $gross;
        $total_disc  += ($gross - $net);
        $total_tax   += ($line_tot - $net);
        $total_net   += $line_tot;
        $total_wht   += $wht_amount;
    }

    // Process Cross-Product Rewards
    foreach ($cross_product_rewards as $reward) {
        $r_pid = $reward['reward_product_id'];
        $rpStmt = $pdo->prepare('SELECT name, base_uom_id FROM products WHERE id = ? AND company_id = ? AND is_active = 1');
        $rpStmt->execute([$r_pid, $cid]);
        $rp = $rpStmt->fetch(PDO::FETCH_ASSOC);
        if ($rp) {
            $final_lines[] = [
                'product_id' => $r_pid,
                'description' => '[Bonus] ' . $rp['name'],
                'uom_id' => $rp['base_uom_id'],
                'qty' => 0.0000,
                'bonus_qty' => $reward['bonus_qty'],
                'bonus_uom_id' => !empty($rp['base_uom_id']) ? (int)$rp['base_uom_id'] : null,
                'unit_price' => 0.0000,
                'std_disc' => 0.00,
                'ext_disc' => 0.00,
                'gst' => 0.00,
                'ft' => 0.00,
                'wht' => 0.00,
                'line_total' => 0.00,
            ];
        }
    }

    if (empty($final_lines)) {
        throw new Exception("No valid items to save.");
    }

    // Begin TX here so InnoDB REPEATABLE READ snapshot starts cleanly with row locks
    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);

    // v13.6 A2: SOs are saved as DRAFT — drafts are not credit exposure; the locked credit check runs on Confirm
    $credit_warn = null;
    if ($edit_id > 0) {
        $lk = $pdo->prepare('SELECT * FROM sales_orders WHERE id = ? AND company_id = ? FOR UPDATE');
        $lk->execute([$edit_id, $cid]);
        $old_so = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$old_so) throw new Exception('Sales Order not found.');
        if ($old_so['status'] !== 'draft') throw new Exception('Only draft Sales Orders can be edited (current status: ' . $old_so['status'] . ').');
        $pdo->prepare('UPDATE sales_orders SET branch_id = ?, warehouse_id = ?, customer_id = ?, order_date = ?, delivery_due_date = ?, subtotal = ?, tax_amount = ?,
                              discount_amount = ?, total_amount = ?, wht_amount = ?, notes = ?, updated_at = NOW() WHERE id = ? AND company_id = ?')
            ->execute([$branch_id, $warehouse_id, $customer_id, $order_date, $delivery_due_date, $total_net - $total_tax, $total_tax, $total_disc,
                       $total_net, $total_wht, $notes, $edit_id, $cid]);
        $pdo->prepare('DELETE FROM sales_order_items WHERE sales_order_id = ?')->execute([$edit_id]);
        $sales_order_id = $edit_id;
        $so_number = (string)$old_so['so_number'];
        audit_event($pdo, $cid, (int)$_SESSION['user_id'], 'sales_order_edited', 'sales_order', $edit_id,
            ['total_amount' => (float)$old_so['total_amount'], 'customer_id' => $old_so['customer_id']],
            ['total_amount' => round($total_net, 4), 'customer_id' => $customer_id, 'lines' => count($final_lines)]);
    } else {
    // Atomic Sequence Generator (locks sales_orders before customers — matches so_to_invoice)
    $today_str = date('Ymd');
    $prefix = "SO-{$today_str}-";
    $seq_stmt = $pdo->prepare("
        SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(so_number, '-', -1) AS UNSIGNED)), 0) + 1 AS next_seq
        FROM sales_orders 
        WHERE company_id = ? AND so_number LIKE ? 
        FOR UPDATE
    ");
    $seq_stmt->execute([$cid, $prefix . '%']);
    $next_seq = (int)$seq_stmt->fetchColumn();
    $so_number = $prefix . str_pad((string)$next_seq, 4, '0', STR_PAD_LEFT);


    // --- Phase 7.4 Snapshot Rule ---
    $snap_area = null;
    $snap_route = null;
    $snap_booker = (int)$_SESSION['user_id'];

    $snap_stmt = $pdo->prepare('SELECT area_id, route_id FROM booker_assignments WHERE user_id = ? AND company_id = ? AND active_lock = 1 LIMIT 1');
    $snap_stmt->execute([$snap_booker, $cid]);
    if ($snap_data = $snap_stmt->fetch()) {
        $snap_area = $snap_data['area_id'];
        $snap_route = $snap_data['route_id'];
    }
    
    // Auto-inherit territory from customer if left blank
    if ((empty($snap_area) || empty($snap_route)) && !empty($customer_id)) {
        $custTerritory = $pdo->prepare("SELECT area_id, route_id FROM customers WHERE id = ? AND company_id = ?");
        $custTerritory->execute([$customer_id, $cid]);
        $cTerr = $custTerritory->fetch(PDO::FETCH_ASSOC);
        if ($cTerr) {
            $snap_area = empty($snap_area) ? (int)$cTerr['area_id'] : $snap_area;
            $snap_route = empty($snap_route) ? (int)$cTerr['route_id'] : $snap_route;
        }
    }
    // -------------------------------

    // Insert Header
    $hStmt = $pdo->prepare("
        INSERT INTO sales_orders (
            company_id, branch_id, warehouse_id, customer_id, quotation_id, so_number, 
            order_date, delivery_due_date, status, subtotal, tax_amount, discount_amount, total_amount, wht_amount, notes, created_by, created_at,
            area_id, route_id, booker_id
        ) VALUES (?, ?, ?, ?, NULL, ?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)
    ");
    $hStmt->execute([
        $cid, $branch_id, $warehouse_id, $customer_id, $so_number,
        $order_date, $delivery_due_date,
        $total_net - $total_tax, $total_tax, $total_disc, $total_net, $total_wht, $notes, $snap_booker,
        $snap_area, $snap_route, $snap_booker
    ]);
    $sales_order_id = (int)$pdo->lastInsertId();
    }

    // Insert Items
    $iStmt = $pdo->prepare("
        INSERT INTO sales_order_items (
            sales_order_id, product_id, description, uom_id, qty, bonus_qty, bonus_uom_id,
            unit_price, standard_discount_percent, extra_discount_percent,
            gst_percent, further_tax_percent, wht_percent, line_total,
            invoiced_qty, invoiced_bonus_qty
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.0000, 0.0000)
    ");
    foreach ($final_lines as $fl) {
        $iStmt->execute([
            $sales_order_id, $fl['product_id'], $fl['description'], $fl['uom_id'],
            $fl['qty'], $fl['bonus_qty'], $fl['bonus_uom_id'], $fl['unit_price'], $fl['std_disc'],
            $fl['ext_disc'], $fl['gst'], $fl['ft'], $fl['wht'], $fl['line_total']
        ]);
    }

    $pdo->commit();
    flash("Sales Order {$so_number} saved as Draft. Click Confirm to commit it (credit limit is checked on Confirm).", 'success');
    if ($credit_warn) { flash($credit_warn, 'warning'); }
    header("Location: sales_order_view.php?id={$sales_order_id}&msg=created");
    exit;

} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Save Failed: ' . $e->getMessage(), 'danger');
    header('Location: ' . $back);
    exit;
}
