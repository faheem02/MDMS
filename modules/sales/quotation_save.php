<?php
/**
 * modules/sales/quotation_save.php — Quotation Save Logic
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';

require_login();
// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_module('sales');
$cid = (int)$_SESSION['company_id'];

require_once __DIR__ . '/../../includes/access_map.php';
$edit_id = (int)($_POST['quotation_id'] ?? 0);   // v13.6 A2: >0 = update a draft/sent quotation
require_access($edit_id > 0 ? 'sales.quotations.edit' : 'sales.quotations.create'); // v10 LAW 2
$back = $edit_id > 0 ? 'quotation_edit.php?id=' . $edit_id : 'quotation_new.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: quotations_list.php');
    exit;
}

$customer_id    = !empty($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
$warehouse_id   = (int)($_POST['warehouse_id'] ?? 0);
$quotation_date = $_POST['quotation_date'] ?? date('Y-m-d');
$expiry_date    = !empty($_POST['expiry_date']) ? $_POST['expiry_date'] : null;
$notes          = $_POST['notes'] ?? '';
$lines          = $_POST['lines'] ?? [];

if (empty($lines)) {
    flash('Cannot create a quotation with zero items.', 'danger');
    header('Location: ' . $back);
    exit;
}
if (!is_valid_calendar_date((string)$quotation_date)) {
    flash('Invalid quotation date.', 'danger');
    header('Location: ' . $back);
    exit;
}
if ($expiry_date !== null && !is_valid_calendar_date((string)$expiry_date)) {
    flash('Invalid expiry date.', 'danger');
    header('Location: ' . $back);
    exit;
}

$pdo = get_pdo();
$wht_base = company_wht_base($pdo, $cid);   // v13.6 P3-7: company WHT base (gross | net)
$wht_on   = wht_enabled($cid);               // v13.6: no WHT unless wht_deduction is ON (tax_columns_ui alone never adds it)

$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
if (!$has_multi_wh || $warehouse_id <= 0) {
    $stmtDefWH = $pdo->prepare(
        'SELECT id FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1'
    );
    $stmtDefWH->execute([$cid]);
    $defWh = $stmtDefWH->fetchColumn();
    $warehouse_id = $defWh ? (int)$defWh : 0;
}

try {
    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);

    $old_q = null;
    if ($edit_id > 0) {
        $lk = $pdo->prepare('SELECT * FROM quotations WHERE id = ? AND company_id = ? FOR UPDATE');
        $lk->execute([$edit_id, $cid]);
        $old_q = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$old_q) throw new Exception('Quotation not found.');
        if (!empty($old_q['expiry_date']) && (string)$old_q['expiry_date'] < date('Y-m-d') && in_array($old_q['status'], ['draft', 'sent', 'accepted'], true)) {
            // v13.6 P3-12: persist the expiry, commit it, then refuse the edit
            $pdo->prepare("UPDATE quotations SET status = 'expired' WHERE id = ? AND company_id = ?")->execute([$edit_id, $cid]);
            audit_event($pdo, $cid, (int)$_SESSION['user_id'], 'quotation_expired', 'quotation', $edit_id, ['status' => $old_q['status']], ['status' => 'expired']);
            $pdo->commit();
            flash('This quotation expired on ' . $old_q['expiry_date'] . ' and has been marked Expired; it can no longer be edited.', 'danger');
            header('Location: quotation_view.php?id=' . $edit_id);
            exit;
        }
        if (!in_array($old_q['status'], ['draft', 'sent'], true)) {
            throw new Exception('Only draft or sent quotations can be edited (current status: ' . $old_q['status'] . ').');
        }
    }

    // 1. Validate customer & warehouse isolation
    if ($customer_id) {
        $stmt = $pdo->prepare('SELECT id FROM customers WHERE id = ? AND company_id = ? AND is_active = 1');
        $stmt->execute([$customer_id, $cid]);
        if (!$stmt->fetch()) throw new Exception("Invalid or unauthorized customer.");
    }

    $stmt = $pdo->prepare('SELECT id FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1');
    $stmt->execute([$warehouse_id, $cid]);
    if (!$stmt->fetch()) throw new Exception("Invalid or unauthorized warehouse.");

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
        $schemeStmt->execute([$cid, $quotation_date, $quotation_date]);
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

    if ($old_q) {
        // v13.6 A2: update header + replace items in this same transaction; number & territory snapshot are kept
        $pdo->prepare('UPDATE quotations SET customer_id = ?, quotation_date = ?, expiry_date = ?, total_amount = ?, notes = ? WHERE id = ? AND company_id = ?')
            ->execute([$customer_id, $quotation_date, $expiry_date, $total_net, $notes, $edit_id, $cid]);
        $pdo->prepare('DELETE FROM quotation_items WHERE quotation_id = ?')->execute([$edit_id]);
        $quotation_id = $edit_id;
        $quotation_number = (string)$old_q['quotation_number'];
        audit_event($pdo, $cid, (int)$_SESSION['user_id'], 'quotation_edited', 'quotation', $edit_id,
            ['total_amount' => (float)$old_q['total_amount'], 'customer_id' => $old_q['customer_id']],
            ['total_amount' => round($total_net, 4), 'customer_id' => $customer_id, 'lines' => count($final_lines)]);
    } else {
    // Atomic Sequence Generator
    $today_str = date('Ymd');
    $prefix = "QT-{$today_str}-";
    $seq_stmt = $pdo->prepare("
        SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(quotation_number, '-', -1) AS UNSIGNED)), 0) + 1 AS next_seq
        FROM quotations 
        WHERE company_id = ? AND quotation_number LIKE ? 
        FOR UPDATE
    ");
    $seq_stmt->execute([$cid, $prefix . '%']);
    $next_seq = (int)$seq_stmt->fetchColumn();
    $quotation_number = $prefix . str_pad((string)$next_seq, 4, '0', STR_PAD_LEFT);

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
    // -------------------------------

    // Insert Header
    $hStmt = $pdo->prepare("
        INSERT INTO quotations (
            company_id, quotation_number, customer_id, quotation_date, expiry_date, 
            status, total_amount, notes, created_by,
            area_id, route_id, booker_id
        ) VALUES (?, ?, ?, ?, ?, 'draft', ?, ?, ?, ?, ?, ?)
    ");
    $hStmt->execute([
        $cid, $quotation_number, $customer_id, $quotation_date, $expiry_date,
        $total_net, $notes, $snap_booker,
        $snap_area, $snap_route, $snap_booker
    ]);
    $quotation_id = (int)$pdo->lastInsertId();
    }

    // Insert Items
    $iStmt = $pdo->prepare("
        INSERT INTO quotation_items (
            quotation_id, product_id, description, uom_id, qty, bonus_qty, bonus_uom_id,
            unit_price, standard_discount_percent, extra_discount_percent,
            gst_percent, further_tax_percent, wht_percent, line_total
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    foreach ($final_lines as $fl) {
        $iStmt->execute([
            $quotation_id, $fl['product_id'], $fl['description'], $fl['uom_id'],
            $fl['qty'], $fl['bonus_qty'], $fl['bonus_uom_id'], $fl['unit_price'], $fl['std_disc'],
            $fl['ext_disc'], $fl['gst'], $fl['ft'], $fl['wht'], $fl['line_total']
        ]);
    }

    $pdo->commit();
    flash("Quotation {$quotation_number} saved successfully.", 'success');
    header("Location: quotation_view.php?id={$quotation_id}");
    exit;

} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Save Failed: ' . $e->getMessage(), 'danger');
    header('Location: ' . $back);
    exit;
}
