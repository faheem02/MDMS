<?php
/**
 * modules/sales/invoice_save.php — POST handler for new invoice
 *
 * Golden Rule: All quantities and prices are normalised to Base Units
 * before writing to invoice_items and before calling post_stock_movement().
 *
 * Accounting (all values in base units):
 *   total_base_qty = (line_uom='packaging' ? qty*db_factor : qty) + loose_qty
 *   eff_base_price = (line_uom='packaging' ? unit_price/db_factor : unit_price)
 *   gross          = total_base_qty × eff_base_price
 *   net            = gross × (1 − (std_disc+extra_disc)/100)
 *   line_total     = net × (1 + gst% + ft%)
 *   wht_line       = line_total × wht%
 *   stock_out      = total_base_qty + bonus_qty
 *
 *   invoice.balance_due = Σ line_total − Σ wht_line   (amount_paid starts at 0)
 *   customers.balance  += balance_due  (if customer selected)
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('sales');
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.invoice_new'); // UI-02: same rule as the sidebar link
require_permission('invoices.create');
require_once __DIR__ . '/../../includes/invoice_void_helper.php';

$cid = (int)$_SESSION['company_id'];

$ui_tax_enabled  = tax_ui_enabled((int)$cid);
$ui_disc_enabled = discount_ui_enabled((int)$cid);

if (empty(feature_flag($cid, 'direct_invoicing'))) {
    flash("Direct invoicing is disabled. Please use the Quotation to Sales Order workflow.", "danger");
    header("Location: quotations_list.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: invoice_new.php'); exit; }

$pdo  = get_pdo();
$wht_base = company_wht_base($pdo, $cid);   // v13.6 P3-7: company WHT base (gross | net)
$wht_on   = wht_enabled($cid);               // v13.6: no WHT unless wht_deduction is ON (tax_columns_ui alone never adds it)
$cid  = (int)$_SESSION['company_id'];
$uid  = (int)$_SESSION['user_id'];

$customer_id  = !empty($_POST['customer_id'])  ? (int)$_POST['customer_id']  : null;
$warehouse_id = (int)($_POST['warehouse_id']   ?? 0);
$invoice_date = $_POST['invoice_date'] ?? date('Y-m-d');
$due_date     = !empty($_POST['due_date']) ? $_POST['due_date'] : null;
$notes        = trim($_POST['notes'] ?? '') ?: null;
$lines        = $_POST['lines'] ?? [];
$reissue_from = (int)($_POST['reissue_from'] ?? 0);
$err_back     = 'invoice_new.php' . ($reissue_from > 0 ? ('?reissue_from=' . $reissue_from) : '');

if ($reissue_from > 0 && !user_can('invoices.void')) {
    flash('You do not have permission to void & re-issue invoices.', 'danger');
    header('Location: invoice_view.php?id=' . $reissue_from);
    exit;
}

// Phase 9: Enforce default warehouse fallback for Tier 1 companies or
// any case where warehouse_id was not properly submitted.
$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
if (!$has_multi_wh || $warehouse_id <= 0) {
    $stmtDefWH = $pdo->prepare(
        'SELECT id FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1'
    );
    $stmtDefWH->execute([$cid]);
    $defWh = $stmtDefWH->fetchColumn();
    $warehouse_id = $defWh ? (int)$defWh : 0; // fix SEC-15: never fall back to tenant #1's warehouse
}
// Fix SEC-04: a posted warehouse must belong to this tenant
if ($warehouse_id > 0) {
    $whOwn = $pdo->prepare('SELECT 1 FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1');
    $whOwn->execute([$warehouse_id, $cid]);
    if (!$whOwn->fetchColumn()) {
        flash('Invalid or unauthorized warehouse.', 'danger');
        header('Location: ' . $err_back);
        exit;
    }
}

// Validate customer ownership up-front (fix SEC-04 family: no foreign customer reads)
if ($customer_id !== null) {
    $cOwn = $pdo->prepare('SELECT 1 FROM customers WHERE id = ? AND company_id = ?');
    $cOwn->execute([$customer_id, $cid]);
    if (!$cOwn->fetchColumn()) {
        flash('Customer access denied or not found.', 'danger');
        header('Location: ' . $err_back);
        exit;
    }
}

// Validate
if ($warehouse_id === 0) { flash('Warehouse is required.','danger'); header('Location: ' . $err_back); exit; }
if (empty($lines))       { flash('Add at least one line item.','danger'); header('Location: ' . $err_back); exit; }

// ── Preload all product UoM conversions for submitted products ─────────────
// Bulk-load so we don't query inside the loop.
$product_ids_raw = array_filter(array_map(fn($l) => (int)($l['product_id'] ?? 0), $lines));
$uom_conv_map = [];
if (!empty($product_ids_raw)) {
    $ph   = implode(',', array_fill(0, count($product_ids_raw), '?'));
    $ucst = $pdo->prepare("SELECT product_id, to_uom_id, factor FROM product_uom_conversions WHERE company_id=? AND product_id IN ($ph)");
    $ucst->execute(array_merge([$cid], array_values($product_ids_raw)));
    foreach ($ucst->fetchAll(PDO::FETCH_ASSOC) as $uc) {
        $uom_conv_map[(int)$uc['product_id']] = $uc;
    }
}

// ── Process line data ──────────────────────────────────────────────────────
$processed_lines = [];
$subtotal_raw    = 0;
$discount_total  = 0;
$tax_total       = 0;
$invoice_total   = 0;
$wht_total       = 0;

$has_pack   = !empty(feature_flag($cid, 'packaging_uom'));
$has_mbonus = !empty(feature_flag($cid, 'manual_bonus_qty'));
$reissue_allowed_pids = [];
if ($reissue_from > 0) {
    $riP = $pdo->prepare('SELECT DISTINCT ii.product_id FROM invoice_items ii JOIN invoices inv ON inv.id = ii.invoice_id WHERE inv.id = ? AND inv.company_id = ? AND ii.product_id IS NOT NULL');
    $riP->execute([$reissue_from, $cid]);
    foreach ($riP->fetchAll(PDO::FETCH_COLUMN) as $rpid) {
        $reissue_allowed_pids[(int)$rpid] = true;
    }
}

foreach ($lines as $line) {
    $product_id = (int)($line['product_id'] ?? 0);
    if ($product_id === 0) continue;

    $qty        = (float)($line['qty']       ?? 0);
    $loose_qty  = $has_pack ? (float)($line['loose_qty'] ?? 0) : 0.0;
    $bonus_qty  = $has_mbonus ? (float)($line['bonus_qty'] ?? 0) : 0.0;
    $unit_price = (float)($line['unit_price'] ?? 0);
    $line_uom   = ($has_pack && ($line['line_uom'] ?? 'base') === 'packaging') ? 'packaging' : 'base';
    $base_uom_id= !empty($line['base_uom_id']) ? (int)$line['base_uom_id'] : null;

    // Server-side discount logic — zero-trust when UI flag disabled
    $std_disc   = 0.0;
    $extra_disc = 0.0;
    if ($ui_disc_enabled) {
        $std_disc   = (float)($line['standard_discount_percent'] ?? 0);
        $extra_disc = (float)($line['extra_discount_percent']    ?? 0);
    }

    // Server-side tax logic — zero-trust when UI flag disabled
    $gst_pct = 0.0;
    $ft_pct  = 0.0;
    $wht_pct = 0.0;
    if ($ui_tax_enabled) {
        // v14 FIN-M1: rates come from the product's SALE tax profile on the server — browser-submitted
        // percentages are ignored (a tampered 99% GST can no longer reach 2100 or the customer's Khata).
        static $tpStmt = null;
        $tpStmt = $tpStmt ?? $pdo->prepare('SELECT t.gst_percent, t.further_tax_percent, t.wht_percent
                                              FROM products p JOIN tax_profiles t ON t.id = p.sale_tax_profile_id AND t.company_id = p.company_id AND t.is_active = 1
                                             WHERE p.id = ? AND p.company_id = ?');
        $tpStmt->execute([$product_id, $cid]);
        if ($tp = $tpStmt->fetch(PDO::FETCH_ASSOC)) {
            $gst_pct = (float)$tp['gst_percent'];
            $ft_pct  = (float)$tp['further_tax_percent'];
            $wht_pct = ($customer_id === null || !$wht_on) ? 0.0 : (float)$tp['wht_percent'];
        }
    }

    if ($qty <= 0) continue;

    // Fix FIN-17: clamp / validate every client-supplied number
    $loose_qty = max(0.0, $loose_qty);
    $bonus_qty = max(0.0, $bonus_qty);
    $std_disc   = min(100.0, max(0.0, $std_disc));
    $extra_disc = min(100.0 - $std_disc, max(0.0, $extra_disc));
    $gst_pct = min(100.0, max(0.0, $gst_pct));
    $ft_pct  = min(100.0, max(0.0, $ft_pct));
    $wht_pct = min(100.0, max(0.0, $wht_pct));
    if ($unit_price < 0 || !is_finite($unit_price) || !is_finite($qty)) {
        flash('Unit price cannot be negative.', 'danger');
        header('Location: ' . $err_back); exit;
    }

    // ── Golden Rule: DB-verified factor ──────────────────────────────────────
    $db_factor = 1.0;
    if ($line_uom === 'packaging' && isset($uom_conv_map[$product_id])) {
        $db_factor = max(1.0, (float)$uom_conv_map[$product_id]['factor']);
    }

    // Normalise to base units
    $total_base_qty = ($line_uom === 'packaging' ? $qty * $db_factor : $qty) + $loose_qty;

    $bonus_uom_id = ($has_pack && !empty($line['bonus_uom_id'])) ? (int)$line['bonus_uom_id'] : (int)$base_uom_id;
    $bonus_multiplier = 1.0;
    if ($has_pack && $bonus_uom_id !== (int)$base_uom_id) {
        $bUomStmt = $pdo->prepare('SELECT factor FROM product_uom_conversions WHERE product_id = ? AND to_uom_id = ? AND company_id = ? LIMIT 1');
        $bUomStmt->execute([$product_id, $bonus_uom_id, $cid]);
        $bConv = $bUomStmt->fetch(PDO::FETCH_ASSOC);
        if ($bConv) {
            $bonus_multiplier = max(1.0, (float)$bConv['factor']);
        }
    }
    $bonus_qty = $bonus_qty * $bonus_multiplier;
    $line_bonus_uom_id = ($bonus_qty > 0 && $bonus_uom_id > 0) ? $bonus_uom_id : null;
    $eff_base_price = ($line_uom === 'packaging' ? $unit_price / $db_factor : $unit_price);

    if ($total_base_qty <= 0) continue;

    // Accounting (all on base units)
    $gross      = $total_base_qty * $eff_base_price;
    $disc_factor= 1 - ($std_disc + $extra_disc) / 100;
    $net        = $gross * $disc_factor;
    $gst_amt    = $net * $gst_pct  / 100;
    $ft_amt     = $net * $ft_pct   / 100;
    $line_total = $net + $gst_amt + $ft_amt;
    $wht_amt    = calculate_wht_amount($net, $gst_amt, $ft_amt, $wht_pct, $wht_base);   // v13.6 P3-7 shared engine

    $subtotal_raw   += $gross;
    $discount_total += ($gross - $net);
    $tax_total      += ($gst_amt + $ft_amt);
    $invoice_total  += $line_total;
    $wht_total      += $wht_amt;

    // Fetch product name & active status (re-issue permits inactive products only if already on original invoice)
    $pd = $pdo->prepare('SELECT name, is_active FROM products WHERE id=? AND company_id=? LIMIT 1');
    $pd->execute([$product_id, $cid]);
    $pRow = $pd->fetch(PDO::FETCH_ASSOC);
    if (!$pRow) {
        flash('A selected product does not belong to this company.', 'danger');
        header('Location: ' . $err_back); exit;
    }
    if ((int)$pRow['is_active'] !== 1 && !isset($reissue_allowed_pids[$product_id])) {
        flash('Selected product "' . $pRow['name'] . '" is inactive and cannot be added to a new invoice.', 'danger');
        header('Location: ' . $err_back); exit;
    }
    $prod_name = (string)$pRow['name'];

    $processed_lines[] = [
        'product_id'    => $product_id,
        'qty'           => $total_base_qty,   // stored as normalised base qty
        'bonus_qty'     => $bonus_qty,
        'bonus_uom_id'  => $line_bonus_uom_id,
        'unit_price'    => $eff_base_price,   // stored as normalised base price
        'std_disc'      => $std_disc,
        'extra_disc'    => $extra_disc,
        'gst_pct'       => $gst_pct,
        'ft_pct'        => $ft_pct,
        'wht_pct'       => $wht_pct,
        'line_total'    => $line_total,
        'uom_id'        => $base_uom_id,      // always the base UoM stored on the item
        'prod_name'     => $prod_name,
        'stock_out'     => $total_base_qty + $bonus_qty,
    ];
}

if (empty($processed_lines)) {
    flash('No valid line items found.','danger');
    header('Location: ' . $err_back); exit;
}

$subtotal     = round($subtotal_raw - $discount_total, 2);

// ── Component-first rounding for header totals ────────────────────────────
// Each component rounded independently so no sub-paisa accumulation bleeds
// into balance_due or the customer ledger.
$final_total      = round($invoice_total, 2);
$final_wht        = round($wht_total, 2);
$amount_paid      = round((float)($_POST['amount_paid'] ?? 0), 2);

// v12 SAL: payment mode (Cash / Bank / Credit). With the invoice_payment_mode preset OFF the
// legacy behaviour applies: walk-in = cash, named customer = credit (+ optional upfront cash).
$mode_ui = !empty(feature_flag($cid, 'invoice_payment_mode'));
$payment_mode = $mode_ui ? (string)($_POST['payment_mode'] ?? '') : '';
if (!in_array($payment_mode, ['cash', 'bank', 'credit'], true)) {
    $payment_mode = $customer_id === null ? 'cash' : 'credit';
}
$bank_reference = mb_substr(trim((string)($_POST['bank_reference'] ?? '')), 0, 100) ?: null;
// v13 Step 5: optional bank / wallet (102x) for a bank-mode sale; none (or flag OFF) = Bank 1010
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
try {
    $bank = $payment_mode === 'bank' ? bank_resolve($pdo, $cid, $_POST['bank_account_id'] ?? null) : null;
} catch (RuntimeException $e) {
    flash($e->getMessage(), 'danger');
    header('Location: ' . $err_back); exit;
}
$bank_account_id = $bank ? (int)$bank['id'] : null;
if ($customer_id === null && $payment_mode === 'credit') {
    // FIN-04: a walk-in has no ledger to carry a balance
    flash('Credit is not allowed for a walk-in customer. Choose Cash or Bank, or select a customer.', 'danger');
    header('Location: ' . $err_back); exit;
}

// Fix FIN-04: a walk-in (no customer) is paid in full at the counter (Cash 1000 or Bank 1010).
// There is no customer to withhold tax from, so WHT does not apply.
if ($customer_id === null) {
    $final_wht   = 0.0;
    $amount_paid = $final_total;
} elseif ($mode_ui) {
    // Named customer: cash / bank = settled in full now; credit = full balance on account
    $amount_paid = $payment_mode === 'credit' ? 0.0 : round($final_total - $final_wht, 2);
}
// Fix FIN-17: amount paid must be within 0 .. amount due
$max_payable = round($final_total - $final_wht, 2);
if ($amount_paid < 0 || $amount_paid - $max_payable > 0.005) {
    flash('Amount paid must be between 0 and the invoice amount due (' . number_format($max_payable, 2) . ').', 'danger');
    header('Location: ' . $err_back); exit;
}
if (!is_valid_calendar_date((string)$invoice_date) || ($due_date !== null && !is_valid_calendar_date((string)$due_date))) {   // v13.4.1 P3-1
    flash('Invalid invoice or due date.', 'danger');
    header('Location: ' . $err_back); exit;
}
$final_balance_due= round($final_total - $final_wht - $amount_paid, 2);
$invoice_status   = $final_balance_due <= 0.0001 ? 'paid' : ($amount_paid > 0 ? 'partial' : 'confirmed');

// ── Aggregate demand per product (PHP-side, no DB yet) ────────────────────
// Built here so we have the map ready to pass into the transaction.
$demand_by_product = []; // [ product_id => total_stock_out (base units) ]
$demand_names      = []; // [ product_id => product name ] for error messages
foreach ($processed_lines as $ln) {
    $pid = $ln['product_id'];
    $demand_by_product[$pid] = ($demand_by_product[$pid] ?? 0.0) + $ln['stock_out'];
    $demand_names[$pid]      = $ln['prod_name'];
}

// ── Get default branch ─────────────────────────────────────────────────────
$br = $pdo->prepare('SELECT id FROM branches WHERE company_id=? AND is_default=1 LIMIT 1');
$br->execute([$cid]); $branch_id = (int)($br->fetchColumn() ?: 0);

// Credit limit check runs inside the transaction after stock_levels FOR UPDATE
// so concurrent invoices for the same customer serialize cleanly.
$credit_override_warning = null; // deferred — set inside tx, flashed after commit

// ── Master transaction ─────────────────────────────────────────────────────
$pdo->beginTransaction();
try {
    form_nonce_claim($pdo, $cid);   // v14 T1-M6: refuse a replayed / double-clicked form
    $reissue_old_num = null;
    if ($reissue_from > 0) {
        $voidRes = void_invoice_in_tx($pdo, $cid, $uid, $reissue_from, [
            'audit_action' => 'invoice_void_reissue',
            'for_reissue'  => true,
        ]);
        $reissue_old_num = $voidRes['invoice_number'];
    }
    // 0. Stock validation with row-level locks (FOR UPDATE — eliminates TOCTOU race)
    //    Raw rows fetched — GROUP BY + SUM is incompatible with FOR UPDATE on InnoDB.
    //    Aggregation is performed in PHP after the lock is acquired.
    //    Runs as the FIRST step inside the transaction so locks are held until COMMIT/ROLLBACK.
    if (!empty($demand_by_product)) {
        ksort($demand_by_product);
        $ph2  = implode(',', array_fill(0, count($demand_by_product), '?'));
        $scst = $pdo->prepare(
            "SELECT product_id, qty_on_hand
             FROM stock_levels
             WHERE company_id = ? AND warehouse_id = ? AND product_id IN ($ph2)
             ORDER BY product_id ASC
             FOR UPDATE"
        );
        // Fix FIN-18: availability is checked in the warehouse the stock leaves from
        $scst->execute(array_merge([$cid, $warehouse_id], array_keys($demand_by_product)));

        // Aggregate in PHP — one locked row per warehouse per product
        $locked_stock_by_product = [];
        foreach ($scst->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $pid_key = (int)$sr['product_id'];
            $locked_stock_by_product[$pid_key] = ($locked_stock_by_product[$pid_key] ?? 0.0)
                                                + (float)$sr['qty_on_hand'];
        }

        foreach ($demand_by_product as $pid => $demanded) {
            // ?? 0 handles products that have never been stocked (no rows in stock_levels)
            $available = $locked_stock_by_product[$pid] ?? 0.0;
            if ($demanded > $available && !feature_flag($cid, 'allow_negative_stock')) { // v12 INV-03 opt-in override
                $shortfall = round($demanded - $available, 2);
                $pname     = $demand_names[$pid] ?? "Product #{$pid}";
                // Explicit rollback before redirect — releases all row locks cleanly
                $pdo->rollBack();
                flash('Insufficient stock for "' . $pname . '": only ' . (float)$available . ' units in stock — you tried to sell ' . (float)$demanded . ' (' . $shortfall . ' short).', 'danger');   // v14 friendly wording
                header('Location: ' . $err_back);
                exit;
            }
        }
    }

    // 0b. Locked credit-limit check (customers FOR UPDATE after stock_levels, matching so_to_invoice order)
    if ($customer_id !== null && $final_balance_due > 0) {
        $credit_status = check_credit_limit($pdo, $customer_id, $cid, $final_balance_due);
        if ($credit_status['status'] === 'block') {
            $limit     = number_format((float)$credit_status['limit'], 2);
            $projected = number_format((float)$credit_status['projected'], 2);
            throw new RuntimeException("Credit limit exceeded. Maximum limit: {$limit}, Projected balance: {$projected}");
        }
        if ($credit_status['status'] === 'warn') {
            $limit     = number_format((float)$credit_status['limit'], 2);
            $projected = number_format((float)$credit_status['projected'], 2);
            $credit_override_warning = "Credit limit exceeded (limit: {$limit}, projected: {$projected}), but invoice was saved via credit override permission.";
        }
    }

    // 1. Invoice number
    $invoice_number = next_document_number($pdo, $cid, 'invoice');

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

    // 2. Invoice header
    $pdo->prepare(
        'INSERT INTO invoices
            (company_id, branch_id, warehouse_id, customer_id, invoice_number,
             invoice_date, due_date, status, subtotal, discount_amount, tax_amount,
             total_amount, wht_amount, amount_paid, balance_due, notes, created_by,
             area_id, route_id, booker_id, delivery_status, payment_mode, bank_account_id)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $cid, $branch_id ?: null, $warehouse_id, $customer_id, $invoice_number,
        $invoice_date, $due_date, $invoice_status,
        $subtotal,
        round($discount_total, 2),
        round($tax_total, 2),
        $final_total,           // component-rounded
        $final_wht,             // component-rounded
        $amount_paid,
        $final_balance_due,     // component-rounded — drives all downstream balance logic
        $notes, $snap_booker,
        $snap_area, $snap_route, $snap_booker,
        // v12 1.5: counter sale is handed over at once when there is no fleet delivery workflow
        module_active('fleet') ? 'pending_delivery' : 'delivered',
        $payment_mode,
        $bank_account_id,
    ]);
    $invoice_id = (int)$pdo->lastInsertId();

    // 3. Line items + stock deductions
    $line_costs = [];
    foreach ($processed_lines as $ln) {
        $pdo->prepare(
            'INSERT INTO invoice_items
                (invoice_id, product_id, description, uom_id, qty, bonus_qty, bonus_uom_id,
                 standard_discount_percent, extra_discount_percent,
                 gst_percent, further_tax_percent, wht_percent,
                 unit_price, line_total)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $invoice_id, $ln['product_id'], $ln['prod_name'], $ln['uom_id'],
            $ln['qty'],        // normalised base qty
            $ln['bonus_qty'],
            $ln['bonus_uom_id'],
            $ln['std_disc'], $ln['extra_disc'],
            $ln['gst_pct'],  $ln['ft_pct'],  $ln['wht_pct'],
            $ln['unit_price'], // normalised base unit price
            $ln['line_total'],
        ]);

        // Stock deduction — total base units out (paid qty + bonus qty)
        post_stock_movement(
            $pdo,
            $ln['product_id'],
            $warehouse_id,
            'sale_out',   // fix FIN-03: valid enum
            0,                   // qty_in
            $ln['stock_out'],    // qty_out = base_qty + bonus (both leave warehouse)
            'invoice',
            $invoice_id,
            ['created_by' => $uid, 'date' => $invoice_date]   // v14 FIN-M3
        );
        $line_costs[] = last_stock_movement_cost(); // v12 DB-02: exact moving-average cost stamped
    }

    // 4. Customer ownership was validated before the transaction (SEC-04 family).

    // 5. Accounting Engine: Invoice GL — revenue, tax, AR/Cash, WHT and COGS in ONE entry
    $accounts = require_accounts($pdo, $cid, $payment_mode === 'bank'
        ? ['1000', '1010', '1200', '1300', '1400', '2100', '4000', '5000']
        : ['1000', '1200', '1300', '1400', '2100', '4000', '5000']);
    $liquid_code = $payment_mode === 'bank' ? '1010' : '1000';
    if ($bank) {   // v13: chosen bank / wallet replaces the 1010 leg
        $accounts[$liquid_code] = (int)$bank['account_id'];
    }

    $is_walkin   = empty($customer_id);
    $debit_party = $is_walkin
        ? ['account_id' => $accounts[$liquid_code], 'entity_type' => 'none', 'entity_id' => null]       // FIN-04: counter sale (cash or bank)
        : ['account_id' => $accounts['1200'], 'entity_type' => 'customer', 'entity_id' => $customer_id];

    $je_lines = [
        ['account_id' => $accounts['4000'], 'entity_type' => 'none', 'entity_id' => null,
         'debit' => 0.0, 'credit' => $subtotal, 'memo' => 'Sales Revenue'],
        $debit_party + ['debit' => $final_total, 'credit' => 0.0,
         'memo' => $is_walkin ? ($payment_mode === 'bank' ? 'Bank Walk-in Sale' : 'Cash Walk-in Sale') : 'Accounts Receivable'],
    ];
    if (round($tax_total, 2) > 0) {
        $je_lines[] = ['account_id' => $accounts['2100'], 'entity_type' => 'none', 'entity_id' => null,
                       'debit' => 0.0, 'credit' => round($tax_total, 2), 'memo' => 'Tax Payable'];
    }
    // Fix FIN-06: revenue (index 0) absorbs any 0.01 rounding difference
    $je_lines = je_penny_plug($je_lines, 0);

    if ($final_wht > 0) {   // only customers can have WHT (walk-in WHT forced to 0)
        $je_lines[] = ['account_id' => $accounts['1400'], 'entity_type' => 'none', 'entity_id' => null,
                       'debit' => $final_wht, 'credit' => 0.0, 'memo' => 'WHT Advance'];
        $je_lines[] = ['account_id' => $accounts['1200'], 'entity_type' => 'customer', 'entity_id' => $customer_id,
                       'debit' => 0.0, 'credit' => $final_wht, 'memo' => 'WHT offset against AR'];
    }

    // Fix FIN-05: relieve Inventory / book COGS exactly like so_to_invoice.php
    [, $cogs_lines] = post_sale_cogs(
        $pdo, $cid,
        array_map(fn($ln, $uc) => ['product_id' => $ln['product_id'], 'base_qty' => $ln['stock_out'], 'unit_cost' => $uc], $processed_lines, $line_costs),
        $accounts
    );
    $je_lines = array_merge($je_lines, $cogs_lines);
    $je_lines = array_merge($je_lines, stock_adjust_lines($pdo, $cid));   // v14 FIN-L1/H2: sweep / true-up of these moves

    postJournalEntry($pdo, $cid, $invoice_date, 'invoice', $invoice_id, "Invoice $invoice_number", $je_lines, $uid);

    // 6. Upfront receipt — always recorded in `payments` (fix FIN-20) so invoice
    //    history, statements and allocations see it.
    if ($amount_paid > 0) {
        $pdo->prepare(
            'INSERT INTO payments (company_id, invoice_id, customer_id, amount, payment_date, method, reference, notes, created_by, bank_account_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$cid, $invoice_id, $customer_id, $amount_paid, $invoice_date,
                    $payment_mode === 'bank' ? 'bank_transfer' : 'cash',
                    $bank_reference ?: $invoice_number,
                    $is_walkin ? ($payment_mode === 'bank' ? 'Walk-in bank sale' : 'Walk-in cash sale') : 'Upfront payment at invoicing', $uid, $bank_account_id]);
        $upfront_payment_id = (int)$pdo->lastInsertId();

        if (!$is_walkin) {
            // Named customer: separate receipt voucher Dr Cash|Bank / Cr AR, so the Khata shows bill AND payment
            $pdo->prepare(
                'INSERT INTO cash_bank_vouchers
                    (company_id, voucher_date, voucher_type, account_id, entity_type, entity_id, amount, reference_no, memo, created_by, bank_account_id, invoice_id)
                 VALUES (?, ?, \'receipt\', ?, \'customer\', ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$cid, $invoice_date, $accounts[$liquid_code], $customer_id, $amount_paid, $invoice_number,
                        'Direct Invoice Upfront Payment' . ($bank_reference ? ' (Ref ' . $bank_reference . ')' : ''), $uid, $bank_account_id, $invoice_id]);   // v14 FIN-M5
            $voucher_id = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE payments SET voucher_id = ? WHERE id = ? AND company_id = ?')->execute([$voucher_id, $upfront_payment_id, $cid]);   // v14

            $settle_je = postJournalEntry($pdo, $cid, $invoice_date, 'voucher', $voucher_id, "Payment for Invoice $invoice_number", [
                ['account_id' => $accounts[$liquid_code], 'entity_type' => 'none', 'entity_id' => null,
                 'debit' => $amount_paid, 'credit' => 0.0, 'memo' => $payment_mode === 'bank' ? 'Bank Receipt' : 'Cash Receipt'],
                ['account_id' => $accounts['1200'], 'entity_type' => 'customer', 'entity_id' => $customer_id,
                 'debit' => 0.0, 'credit' => $amount_paid, 'memo' => 'Payment offset against AR'],
            ], $uid);
            $pdo->prepare('UPDATE cash_bank_vouchers SET journal_entry_id = ? WHERE id = ?')->execute([$settle_je, $voucher_id]);
        } else {
            // Walk-in: the invoice JE already debits Cash/Bank; record the counter receipt in the voucher register
            $pdo->prepare(
                'INSERT INTO cash_bank_vouchers
                    (company_id, voucher_date, voucher_type, account_id, entity_type, entity_id, amount, reference_no, memo, created_by, bank_account_id, invoice_id)
                 VALUES (?, ?, \'receipt\', ?, NULL, NULL, ?, ?, ?, ?, ?, ?)'
            )->execute([$cid, $invoice_date, $accounts[$liquid_code], $amount_paid, $invoice_number,
                        'Walk-in ' . ($payment_mode === 'bank' ? 'bank' : 'cash') . ' sale ' . $invoice_number . ($bank_reference ? ' (Ref ' . $bank_reference . ')' : ''), $uid, $bank_account_id, $invoice_id]);   // v14 FIN-M5
        }
    }

    audit_event($pdo, $cid, $uid, 'invoice_create', 'invoice', $invoice_id, null, ['invoice_number' => $invoice_number, 'customer_id' => $customer_id, 'amount_paid' => $amount_paid, 'payment_mode' => $payment_mode, 'total' => $final_total, 'reissue_from' => $reissue_from ?: null]); // v10 0.7 / v12
    $pdo->commit();

    flash($reissue_old_num ? "Voided {$reissue_old_num} and issued corrected invoice {$invoice_number}." : "Invoice {$invoice_number} created successfully.");
    if ($credit_override_warning !== null) {
        flash($credit_override_warning, 'warning');
    }
    header('Location: invoice_view.php?id=' . $invoice_id);
    exit;

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Error saving invoice: ' . $e->getMessage(), 'danger');
    header('Location: ' . $err_back);
    exit;
}
