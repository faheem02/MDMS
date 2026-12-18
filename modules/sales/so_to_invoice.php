<?php
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/accounting_engine.php';
require_login();
require_module('sales');
require_permission('invoices.create');

$cid = (int)$_SESSION['company_id'];
require_once dirname(__DIR__, 2) . '/includes/access_map.php';
require_access('sales.sales_orders.create'); // v10 0.4: conversion gated by sales_orders flag

$uid = (int)$_SESSION['user_id'];
// Fix SEC-11: state-changing action — POST + CSRF only
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: sales_orders_list.php');
    exit;
}
$so_id = (int)($_POST['id'] ?? 0);

$pdo = get_pdo();
$wht_base = company_wht_base($pdo, $cid);   // v13.6 P3-7: company WHT base (gross | net)
$wht_on   = wht_enabled($cid);               // v13.6: no WHT unless wht_deduction is ON (tax_columns_ui alone never adds it)
$pdo->beginTransaction();

try {
    // 1. Fetch Sales Order with Golden Rule tenant check
    $stmt = $pdo->prepare("SELECT * FROM sales_orders WHERE id = ? AND company_id = ? LIMIT 1 FOR UPDATE");
    $stmt->execute([$so_id, $cid]);
    $so = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$so) {
        throw new Exception("Sales Order not found or unauthorized.");
    }
    
    if ($so['status'] === 'fulfilled' || $so['status'] === 'invoiced' || $so['status'] === 'cancelled') {
        throw new Exception("This Sales Order has already been fulfilled or cancelled.");
    }
    if (!in_array($so['status'], ['confirmed', 'partially_invoiced'], true)) {   // v13.6 A2: drafts must be confirmed first
        throw new Exception("Confirm this Sales Order before invoicing it.");
    }

    // 2. Fetch Sales Order Items (locked) — fix FIN-13: only the REMAINING quantity is invoiced
    $itemStmt = $pdo->prepare("SELECT * FROM sales_order_items WHERE sales_order_id = ? FOR UPDATE");
    $itemStmt->execute([$so_id]);
    $all_items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($all_items)) {
        throw new Exception("Sales Order has no line items.");
    }

    // v13 Step 4: optional partial invoicing — invoice_qty[<item_id>] (capped at the remaining qty).
    // Without it the whole remaining quantity is invoiced (previous behaviour).
    $partial = isset($_POST['invoice_qty']) && is_array($_POST['invoice_qty']) ? $_POST['invoice_qty'] : null;
    $items = [];
    foreach ($all_items as $it) {
        $remaining = round((float)$it['qty'] - (float)$it['invoiced_qty'], 4);
        if ($remaining <= 0.0001) {
            continue;
        }
        $take = $remaining;
        if ($partial !== null) {
            $req = (float)($partial[(string)$it['id']] ?? 0);
            if (!is_finite($req) || $req < 0) {
                throw new Exception('Invalid quantity to invoice.');
            }
            $take = round(min($remaining, $req), 4);
            if ($take <= 0.0001) {
                continue;
            }
        }
        $it['_remaining'] = $take;
        // Bonus (tracked in invoiced_bonus_qty) ships with the line's final instalment
        $it['_bonus'] = ($take >= $remaining - 0.0001)
            ? max(0.0, round((float)$it['bonus_qty'] - (float)$it['invoiced_bonus_qty'], 4))
            : 0.0;
        $items[] = $it;
    }
    if (empty($items)) {
        throw new Exception("Nothing left to invoice on this Sales Order.");
    }

    $accounts = require_accounts($pdo, $cid, ['1000', '1200', '1300', '1400', '2100', '4000', '5000']);
    $is_walkin = empty($so['customer_id']);

    // 3. Inventory gate — aggregate demand per product, lock rows in the SO warehouse
    $warehouse_id = (int)$so['warehouse_id'];
    assert_tenant_warehouse($pdo, $cid, $warehouse_id);
    $demand = [];
    foreach ($items as $it) {
        $pid = (int)$it['product_id'];
        $demand[$pid] = ($demand[$pid] ?? 0.0) + $it['_remaining'] + $it['_bonus'];
    }
    ksort($demand);
    $stockStmt = $pdo->prepare("SELECT qty_on_hand FROM stock_levels WHERE warehouse_id = ? AND product_id = ? AND company_id = ? LIMIT 1 FOR UPDATE");
    $prodChk   = $pdo->prepare("SELECT name FROM products WHERE id = ? AND company_id = ?");
    foreach ($demand as $pid => $need) {
        $prodChk->execute([$pid, $cid]);
        $pname = $prodChk->fetchColumn();
        if ($pname === false) throw new Exception("Product ID {$pid} not found.");
        $stockStmt->execute([$warehouse_id, $pid, $cid]);
        $have = (float)($stockStmt->fetchColumn() ?: 0);
        if ($have < $need && !feature_flag($cid, 'allow_negative_stock')) { // v12 INV-03 opt-in override
            throw new Exception('Insufficient stock for "' . $pname . '": only ' . $have . ' units in stock — this order needs ' . $need . '.');
        }
    }

    // 3.5 Totals on the remaining quantities
    $calc = [];
    $inv_calc_subtotal = 0.0; $inv_calc_tax = 0.0; $inv_calc_discount = 0.0; $inv_calc_wht = 0.0;
    foreach ($items as $k => $it) {
        $base_qty    = $it['_remaining'];
        $unit_price  = max(0.0, (float)$it['unit_price']);
        $line_gross  = $base_qty * $unit_price;
        $disc_pct    = min(100.0, max(0.0, (float)$it['standard_discount_percent'] + (float)$it['extra_discount_percent']));
        $line_net    = $line_gross * (1 - $disc_pct / 100);
        $line_tax    = $line_net * (max(0.0, (float)$it['gst_percent']) + max(0.0, (float)$it['further_tax_percent'])) / 100;
        $line_total  = $line_net + $line_tax;
        $line_wht    = ($is_walkin || !$wht_on) ? 0.0 : calculate_wht_amount($line_net, $line_tax, 0.0, max(0.0, (float)$it['wht_percent']), $wht_base);   // v13.6 P3-7
        $calc[$k] = ['net' => $line_net, 'total' => $line_total];
        $inv_calc_subtotal += $line_gross;
        $inv_calc_discount += $line_gross - $line_net;
        $inv_calc_tax      += $line_tax;
        $inv_calc_wht      += $line_wht;
    }
    $inv_total   = round($inv_calc_subtotal - $inv_calc_discount + $inv_calc_tax, 2);
    $wht_val     = round($inv_calc_wht, 2);
    // Fix FIN-04: walk-in SO becomes a fully-paid cash sale
    $amount_paid = $is_walkin ? $inv_total : 0.0;
    $balance_due = round($inv_total - $wht_val - $amount_paid, 2);
    $inv_status  = $is_walkin ? 'paid' : 'confirmed';

    // Fix WF-07: credit limit re-checked at invoicing (this SO's own open remainder excluded)
    $credit_warn = $is_walkin ? null : enforce_credit_limit($pdo, $cid, (int)$so['customer_id'], $balance_due, $so_id);

    // 4. Invoice number + header
    $invoice_date = date('Y-m-d');
    $inv_number = next_document_number($pdo, $cid, 'invoice');
    $pdo->prepare("
        INSERT INTO invoices (
            company_id, branch_id, warehouse_id, customer_id, sales_order_id, invoice_number,
            invoice_date, due_date, status, subtotal, tax_amount, discount_amount,
            total_amount, wht_amount, amount_paid, balance_due, notes, created_by, created_at,
            area_id, route_id, booker_id, delivery_status, payment_mode
        ) VALUES (?, ?, ?, ?, ?, ?, ?, DATE_ADD(?, INTERVAL 7 DAY), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)
    ")->execute([
        $cid, $so['branch_id'], $warehouse_id, $so['customer_id'], $so_id, $inv_number,
        $invoice_date, $invoice_date, $inv_status,
        round($inv_calc_subtotal, 2), round($inv_calc_tax, 2), round($inv_calc_discount, 2),
        $inv_total, $wht_val, $amount_paid, $balance_due,
        $so['notes'], $uid, $so['area_id'], $so['route_id'], $so['booker_id'],
        module_active('fleet') ? 'pending_delivery' : 'delivered', // v12 1.5: counter sale when Fleet is OFF
        $is_walkin ? 'cash' : 'credit',
    ]);
    $invoice_id = (int)$pdo->lastInsertId();

    // 5. Items + stock movements + SO progress (by sales_order_items.id — fix FIN-13)
    $insItem = $pdo->prepare("
        INSERT INTO invoice_items (
            invoice_id, sales_order_item_id, product_id, description, uom_id, qty, bonus_qty, bonus_uom_id,
            unit_price, standard_discount_percent, extra_discount_percent, gst_percent, further_tax_percent, wht_percent, line_total
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $prodStmt = $pdo->prepare("SELECT base_uom_id, name FROM products WHERE id = ? AND company_id = ?");
    $updIqty  = $pdo->prepare('UPDATE sales_order_items SET invoiced_qty = invoiced_qty + ?, invoiced_bonus_qty = invoiced_bonus_qty + ? WHERE id = ? AND sales_order_id = ?');
    $cogs_items = [];
    foreach ($items as $k => $it) {
        $pid = (int)$it['product_id'];
        $prodStmt->execute([$pid, $cid]);
        $prod = $prodStmt->fetch(PDO::FETCH_ASSOC);
        $insItem->execute([
            $invoice_id, (int)$it['id'], $pid, $prod['name'], $prod['base_uom_id'], $it['_remaining'],
            $it['_bonus'], ((float)$it['_bonus'] > 0 && !empty($it['bonus_uom_id'])) ? (int)$it['bonus_uom_id'] : null, $it['unit_price'],
            $it['standard_discount_percent'], $it['extra_discount_percent'],
            $it['gst_percent'], $it['further_tax_percent'], ($is_walkin || !$wht_on) ? 0 : $it['wht_percent'], round($calc[$k]['total'], 4)
        ]);
        $out = $it['_remaining'] + $it['_bonus'];
        post_stock_movement($pdo, $pid, $warehouse_id, 'sale_out', 0, $out, 'invoice', $invoice_id,
            ['created_by' => $uid, 'notes' => "Invoice #{$inv_number}", 'date' => $invoice_date]);
        $cogs_items[] = ['product_id' => $pid, 'base_qty' => $out, 'unit_cost' => last_stock_movement_cost()]; // v12: exact stamped avg
        $updIqty->execute([$it['_remaining'], $it['_bonus'], (int)$it['id'], $so_id]);
    }

    // v13: fulfilled when everything is invoiced; partially_invoiced only when 0 < invoiced < ordered
    $chk = $pdo->prepare('SELECT COALESCE(SUM(qty),0), COALESCE(SUM(LEAST(invoiced_qty, qty)),0) FROM sales_order_items WHERE sales_order_id = ?');
    $chk->execute([$so_id]);
    [$ord_tot, $inv_tot] = array_map('floatval', $chk->fetch(PDO::FETCH_NUM));
    $new_so_status = $inv_tot >= $ord_tot - 0.0001 ? 'fulfilled' : ($inv_tot > 0.0001 ? 'partially_invoiced' : 'confirmed');
    $pdo->prepare("UPDATE sales_orders SET status = ? WHERE id = ? AND company_id = ?")
        ->execute([$new_so_status, $so_id, $cid]);

    // 6. One balanced journal entry: AR/Cash, revenue, tax, WHT, COGS
    $debit_party = $is_walkin
        ? ['account_id' => $accounts['1000'], 'entity_type' => 'none', 'entity_id' => null]
        : ['account_id' => $accounts['1200'], 'entity_type' => 'customer', 'entity_id' => (int)$so['customer_id']];
    $je_lines = [
        ['account_id' => $accounts['4000'], 'entity_type' => 'none', 'entity_id' => null,
         'debit' => 0.0, 'credit' => round($inv_calc_subtotal - $inv_calc_discount, 2), 'memo' => 'Invoice Revenue'],
        $debit_party + ['debit' => $inv_total, 'credit' => 0.0, 'memo' => $is_walkin ? 'Cash Walk-in Sale' : 'Invoice Total'],
    ];
    if (round($inv_calc_tax, 2) > 0) {
        $je_lines[] = ['account_id' => $accounts['2100'], 'entity_type' => 'none', 'entity_id' => null,
                       'debit' => 0.0, 'credit' => round($inv_calc_tax, 2), 'memo' => 'Invoice Tax (GST + FT)'];
    }
    $je_lines = je_penny_plug($je_lines, 0);
    if ($wht_val > 0) {
        $je_lines[] = ['account_id' => $accounts['1400'], 'entity_type' => 'none', 'entity_id' => null,
                       'debit' => $wht_val, 'credit' => 0.0, 'memo' => 'WHT Advance (collected at source)'];
        $je_lines[] = ['account_id' => $accounts['1200'], 'entity_type' => 'customer', 'entity_id' => (int)$so['customer_id'],
                       'debit' => 0.0, 'credit' => $wht_val, 'memo' => 'WHT offset against AR'];
    }
    [, $cogs_lines] = post_sale_cogs($pdo, $cid, $cogs_items, $accounts);
    $je_lines = array_merge($je_lines, $cogs_lines);
    $je_lines = array_merge($je_lines, stock_adjust_lines($pdo, $cid));   // v14 FIN-L1/H2
    $inv_je = postJournalEntry($pdo, $cid, $invoice_date, 'invoice', $invoice_id, "Invoice #$inv_number", $je_lines, $uid);
    audit_event($pdo, $cid, $uid, 'invoice_create', 'invoice', $invoice_id, null,
        ['invoice_number' => $inv_number, 'sales_order_id' => (int)$so['id'], 'journal_id' => $inv_je, 'source' => 'so_to_invoice']);   // v14 FIN-M8

    if ($is_walkin) {
        $pdo->prepare(
            "INSERT INTO payments (company_id, invoice_id, customer_id, amount, payment_date, method, reference, notes, created_by)
             VALUES (?, ?, NULL, ?, ?, 'cash', ?, 'Walk-in cash sale', ?)"
        )->execute([$cid, $invoice_id, $amount_paid, $invoice_date, $inv_number, $uid]);
    }

    $pdo->commit();
    flash("Sales Order converted to Invoice {$inv_number}. Stock, GL and customer balance updated.");
    if ($credit_warn) { flash($credit_warn, 'warning'); }
    header("Location: invoice_view.php?id=" . $invoice_id);
    exit;

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['flash_error'] = $e->getMessage();
    header("Location: sales_order_view.php?id=" . $so_id);
    exit;
}
