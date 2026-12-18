<?php
declare(strict_types=1);
/**
 * modules/purchases/quick_purchase_save.php — Process Quick Purchase
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/bank_engine.php';
require_login(); require_module('customers_suppliers'); require_permission('purchases.quick_purchase.create');

$cid = (int)($_SESSION['company_id'] ?? 0);

// Tier 2 restriction: if this company has Procurement (formal PO workflow),
// Quick Purchase must be explicitly permitted via the feature flag.
if (module_active('procurement') && !feature_flag($cid, 'quick_purchase')) {
    // v10 LAW 2: create is 403 when the flag is off; history stays in Purchase History (read-only)
    http_response_code(403);
    exit('Quick Purchase is disabled for your organization. Existing quick purchases remain viewable in Purchase History.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: quick_purchase.php');
    exit;
}

$pdo = get_pdo();
$wht_base = company_wht_base($pdo, $cid);   // v13.6 P3-7: company WHT base (gross | net)
$wht_on   = wht_enabled($cid);               // v13.6: no WHT unless wht_deduction is ON (tax_columns_ui alone never adds it)
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

$supplier_id  = !empty($_POST['supplier_id']) ? (int)$_POST['supplier_id'] : null;
$warehouse_id = (int)($_POST['warehouse_id'] ?? 0);
$purchase_date= $_POST['purchase_date'] ?? date('Y-m-d');
$notes        = trim($_POST['notes'] ?? '') ?: null;
$lines_raw    = $_POST['lines'] ?? [];

$raw_mode      = strtolower(trim((string)($_POST['payment_mode'] ?? '')));
$raw_paid_from = trim((string)($_POST['paid_from'] ?? ''));
if (in_array($raw_mode, ['cash', 'bank', 'credit'], true)) {
    $payment_mode = $raw_mode;
} elseif ($supplier_id === null && $raw_paid_from !== '') {
    $payment_mode = ($raw_paid_from === 'cash' || $raw_paid_from === '1000') ? 'cash' : 'bank';
} else {
    $payment_mode = $supplier_id === null ? 'cash' : 'credit';
}
if ($supplier_id === null && $payment_mode === 'credit') {
    flash('Walk-in purchases must be paid by Cash or Bank.', 'danger');
    header('Location: quick_purchase.php');
    exit;
}

$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
if (!$has_multi_wh || $warehouse_id <= 0) {
    $defStmt = $pdo->prepare(
        'SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1'
    );
    $defStmt->execute([$cid]);
    $defWh = $defStmt->fetchColumn();
    if (!$defWh) {
        $anyStmt = $pdo->prepare(
            'SELECT id FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1'
        );
        $anyStmt->execute([$cid]);
        $defWh = $anyStmt->fetchColumn();
    }
    $warehouse_id = $defWh ? (int)$defWh : 0;
}

if ($warehouse_id === 0 || empty($lines_raw)) {
    flash('Missing required fields or lines.', 'danger');
    header('Location: quick_purchase.php');
    exit;
}
// Fix SEC-04: warehouse must belong to this tenant
$whOwn = $pdo->prepare('SELECT 1 FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1');
$whOwn->execute([$warehouse_id, $cid]);
if (!$whOwn->fetchColumn()) {
    flash('Invalid or unauthorized warehouse.', 'danger');
    header('Location: quick_purchase.php');
    exit;
}

// Validate supplier + date up-front (tenant isolation, FIN-17)
if ($supplier_id !== null) {
    $sOwn = $pdo->prepare('SELECT 1 FROM suppliers WHERE id = ? AND company_id = ?');
    $sOwn->execute([$supplier_id, $cid]);
    if (!$sOwn->fetchColumn()) {
        flash('Supplier access denied or not found.', 'danger');
        header('Location: quick_purchase.php');
        exit;
    }
}
if (!is_valid_calendar_date((string)$purchase_date)) {   // v13.4.1 P3-1
    flash('Invalid purchase date.', 'danger');
    header('Location: quick_purchase.php');
    exit;
}

$processed_lines = [];
$subtotal_raw    = 0.0;
$discount_total  = 0.0;
$tax_total       = 0.0;
$purchase_total  = 0.0;
$wht_total       = 0.0;

$ui_tax_enabled  = tax_ui_enabled((int)$cid);
$ui_disc_enabled = discount_ui_enabled((int)$cid);

// Zero-Trust: prepared statements for server-side profile lookups
$uom_stmt  = $pdo->prepare('SELECT MAX(factor) AS factor FROM product_uom_conversions WHERE product_id = ? AND company_id = ?');
$prod_stmt = $pdo->prepare('SELECT purchase_tax_profile_id, purchase_discount_profile_id, cost_price, price_basis FROM products WHERE id = ? AND company_id = ? AND is_active = 1');
$tax_stmt  = $pdo->prepare('SELECT gst_percent, further_tax_percent, wht_percent FROM tax_profiles WHERE id = ? AND company_id = ?');
$disc_stmt = $pdo->prepare('SELECT standard_discount_percent, extra_discount_percent FROM discount_profiles WHERE id = ? AND company_id = ?');

$has_pack   = !empty(feature_flag($cid, 'packaging_uom'));
$has_mbonus = !empty(feature_flag($cid, 'manual_bonus_qty'));

foreach ($lines_raw as $ln) {
    $pid = (int)($ln['product_id'] ?? 0);
    if ($pid === 0) continue;

    $qty       = (float)($ln['qty'] ?? 1);
    $loose     = $has_pack ? (float)($ln['loose_qty'] ?? 0) : 0.0;
    $bonus_qty = $has_mbonus ? (float)($ln['bonus_qty'] ?? 0) : 0.0;
    $bonus_uom = ($has_pack && ($ln['bonus_uom'] ?? 'base') === 'packaging') ? 'packaging' : 'base';
    $unit_cost = (float)($ln['unit_cost'] ?? 0);
    $line_uom  = ($has_pack && ($ln['line_uom'] ?? 'base') === 'packaging') ? 'packaging' : 'base';

    // Fix FIN-17: quantities must be positive, costs non-negative
    $loose     = max(0.0, $loose);
    $bonus_qty = max(0.0, $bonus_qty);
    if ($qty <= 0 || $unit_cost < 0 || !is_finite($qty) || !is_finite($unit_cost)) {
        flash('Each purchase line needs a quantity greater than 0 and a non-negative cost.', 'danger');
        header('Location: quick_purchase.php');
        exit;
    }

    // Zero-Trust: fetch product profile and packaging factor server-side
    $prod_stmt->execute([$pid, $cid]);
    $prod = $prod_stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prod) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash("Product ID $pid not found or unauthorized.", 'danger');
        header('Location: quick_purchase.php');
        exit;
    }

    $uom_stmt->execute([$pid, $cid]);
    $uom_conv = $uom_stmt->fetch(PDO::FETCH_ASSOC);
    $factor   = $uom_conv ? (float)$uom_conv['factor'] : 1.0000;

    $f = max(1.0, $factor);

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

    // Server-side tax profile lookup
    $gst_pct = 0.0; $ft_pct = 0.0; $wht_pct = 0.0;
    $tax_profile_id = $prod['purchase_tax_profile_id'] ? (int)$prod['purchase_tax_profile_id'] : null;
    if ($ui_tax_enabled && $tax_profile_id) {
        $tax_stmt->execute([$tax_profile_id, $cid]);
        $tax = $tax_stmt->fetch(PDO::FETCH_ASSOC);
        if ($tax) {
            $gst_pct = min(100.0, max(0.0, (float)$tax['gst_percent']));
            $ft_pct  = min(100.0, max(0.0, (float)$tax['further_tax_percent']));
            // No supplier => cash walk-in purchase => nobody to withhold from
            $wht_pct = ($supplier_id === null || !$wht_on) ? 0.0 : min(100.0, max(0.0, (float)$tax['wht_percent']));
        }
    }

    // Server-side discount profile lookup
    $std_disc = 0.0; $ext_disc = 0.0;
    $discount_profile_id = $prod['purchase_discount_profile_id'] ? (int)$prod['purchase_discount_profile_id'] : null;
    if ($ui_disc_enabled && $discount_profile_id) {
        $disc_stmt->execute([$discount_profile_id, $cid]);
        $disc = $disc_stmt->fetch(PDO::FETCH_ASSOC);
        if ($disc) {
            $std_disc = min(100.0, max(0.0, (float)$disc['standard_discount_percent']));
            $ext_disc = min(100.0 - $std_disc, max(0.0, (float)$disc['extra_discount_percent']));
        }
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

    $std_disc_amt = round($gross * ($std_disc / 100), 2);
    $ext_disc_amt = round($gross * ($ext_disc / 100), 2);
    $net = round($gross - ($std_disc_amt + $ext_disc_amt), 2);

    $gst_amt      = round($net * ($gst_pct / 100), 2);
    $ft_amt       = round($net * ($ft_pct / 100), 2);
    $line_total   = round($net + $gst_amt + $ft_amt, 2);
    $line_wht_amt = round(calculate_wht_amount($net, $gst_amt, $ft_amt, $wht_pct, $wht_base), 2);  // v13.6 P3-7 / N-2: company base

    $subtotal_raw    += $net;
    $discount_total  += ($std_disc_amt + $ext_disc_amt);
    $tax_total       += ($gst_amt + $ft_amt);
    $purchase_total  += $line_total;
    $wht_total       += $line_wht_amt;

    $processed_lines[] = [
        'product_id' => $pid,
        'description'=> null,
        'base_qty'   => $base_qty,
        'bonus_qty'  => $bonus_qty,
        'bonus_uom'  => $bonus_uom,
        'base_unit_cost' => $base_cost,
        'std_disc'   => $std_disc,
        'ext_disc'   => $ext_disc,
        'std_disc_amt' => $std_disc_amt,
        'ext_disc_amt' => $ext_disc_amt,
        'gst_pct'    => $gst_pct,
        'ft_pct'     => $ft_pct,
        'gst_amt'    => $gst_amt,
        'ft_amt'     => $ft_amt,
        'wht_pct'    => $wht_pct,
        'wht_amt'    => $line_wht_amt,
        'line_total' => $line_total,
    ];
}

if (empty($processed_lines)) {
    flash('No valid line items found.', 'danger');
    header('Location: quick_purchase.php');
    exit;
}

// ── Component-first rounding ────────────────────────────
$subtotal           = round($subtotal_raw, 2);
$final_total        = round($purchase_total, 2);
$final_wht          = round($wht_total, 2);
$final_payable_due  = round($final_total - $final_wht, 2); // WHT is deductive

// ── Master transaction ──────────────────────────────────
$pdo->beginTransaction();
try {
    form_nonce_claim($pdo, $cid);   // v14 T1-M6: refuse a replayed / double-clicked form
    // 1. Get default branch (assumed HQ)
    $br = $pdo->prepare('SELECT id FROM branches WHERE company_id=? AND is_default=1 LIMIT 1');
    $br->execute([$cid]);
    $branch_id = (int)($br->fetchColumn() ?: 0);

    // 2. Insert Header
    $pdo->prepare(
        'INSERT INTO quick_purchases
            (company_id, branch_id, warehouse_id, supplier_id, purchase_date,
             subtotal, discount_amount, tax_amount, total_amount, wht_amount,
             notes, created_by)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $cid, $branch_id ?: null, $warehouse_id, $supplier_id, $purchase_date,
        $subtotal,
        round($discount_total, 2),
        round($tax_total, 2),
        $final_total,
        $final_wht,
        $notes, $uid
    ]);
    $purchase_id = (int)$pdo->lastInsertId();

    // 3. Line Items + Stock Addition
    foreach ($processed_lines as $ln) {
        $pdo->prepare(
            'INSERT INTO quick_purchase_items
                (quick_purchase_id, product_id, description, base_qty, bonus_qty, bonus_uom_type,
                 base_unit_cost, standard_discount_percent, extra_discount_percent, std_discount_amount, extra_discount_amount,
                 gst_percent, further_tax_percent, gst_amount, further_tax_amount,
                 wht_percent, wht_amount, line_total)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        )->execute([
            $purchase_id, $ln['product_id'], $ln['description'], $ln['base_qty'], $ln['bonus_qty'], $ln['bonus_uom'],
            $ln['base_unit_cost'], $ln['std_disc'], $ln['ext_disc'], $ln['std_disc_amt'], $ln['ext_disc_amt'],
            $ln['gst_pct'], $ln['ft_pct'], $ln['gst_amt'], $ln['ft_amt'],
            $ln['wht_pct'], $ln['wht_amt'], $ln['line_total']
        ]);

        // Stock Intake
        // Total base units = purchased qty + bonus/free qty
        $total_in = $ln['base_qty']; // Now base_qty already includes bonus_qty

        post_stock_movement(
            $pdo,
            $ln['product_id'],
            $warehouse_id,
            'purchase_in',  // fix FIN-03: valid enum
            $total_in,  // qty_in
            0,          // qty_out
            'quick_purchase',
            $purchase_id,
            // landed cost per base unit (bonus units dilute cost)
            ['created_by' => $uid, 'date' => $purchase_date, 'unit_cost' => $total_in > 0 ? round(((float)$ln['line_total'] - (float)$ln['gst_amt'] - (float)$ln['ft_amt']) / $total_in, 4) : $ln['base_unit_cost']]
        );
        $lines_to_post_for_value[] = [(float)$total_in, last_stock_movement_cost()];
    }

    // 4. Supplier subledger — fix FIN-02: NO direct suppliers.balance update.
    //    postJournalEntry() maintains it from the supplier-tagged AP lines below.

    // 5. Accounting Engine: Purchase GL — fix FIN-10: every account must exist or nothing is saved
    $is_walkin = ($supplier_id === null);
    $accounts  = require_accounts($pdo, $cid, $is_walkin ? ['1000', '1300', '2100'] : ['1300', '2000', '2100', '2150']);

    $paid_src = null;
    if ($payment_mode !== 'credit') {
        if ($payment_mode === 'cash') {
            $paid_src = liquid_resolve($pdo, $cid, 'cash');
        } else {
            $posted_bank_id = isset($_POST['bank_account_id']) ? trim((string)$_POST['bank_account_id']) : '';
            if ($posted_bank_id !== '') {
                $bank = bank_resolve($pdo, $cid, $posted_bank_id);
                $paid_src = [
                    'account_id'      => bank_gl_account($pdo, $cid, $bank),
                    'code'            => $bank ? (string)$bank['account_code'] : '1010',
                    'bank_account_id' => $bank ? (int)$bank['id'] : null,
                    'method'          => 'bank_transfer',
                    'label'           => $bank ? bank_label($bank) : 'Main Bank (1010)',
                ];
            } elseif ($raw_paid_from !== '' && $raw_paid_from !== 'cash' && $raw_paid_from !== '1000') {
                $paid_src = liquid_resolve($pdo, $cid, $raw_paid_from);
            } else {
                $paid_src = liquid_resolve($pdo, $cid, 'bank');
            }
        }
    }

    $persisted_bank_id = ($payment_mode === 'bank' && $paid_src) ? $paid_src['bank_account_id'] : null;
    $pdo->prepare('UPDATE quick_purchases SET payment_method = ?, bank_account_id = ? WHERE id = ? AND company_id = ?')
        ->execute([$payment_mode, $persisted_bank_id, $purchase_id, $cid]);

    $credit_party = $is_walkin
        ? ['account_id' => $paid_src['account_id'], 'entity_type' => 'none', 'entity_id' => null]
        : ['account_id' => $accounts['2000'], 'entity_type' => 'supplier', 'entity_id' => $supplier_id];

    $je_lines = [
        ['account_id' => $accounts['1300'], 'entity_type' => 'none', 'entity_id' => null,
         'debit' => $subtotal, 'credit' => 0.0, 'memo' => 'Inventory Purchase'],
        $credit_party + ['debit' => 0.0, 'credit' => $final_total,
         'memo' => $is_walkin ? ('Cash purchase paid from ' . $paid_src['label']) : 'Accounts Payable'],
    ];
    if (round($tax_total, 2) > 0) {
        $je_lines[] = ['account_id' => $accounts['2100'], 'entity_type' => 'none', 'entity_id' => null,
                       'debit' => round($tax_total, 2), 'credit' => 0.0, 'memo' => 'Input Tax'];
    }
    $je_lines = je_penny_plug($je_lines, 0);
    // v13 T1-07: GL 1300 must equal the 4-dp stock-ledger value of this receipt
    $qp_ledger = 0.0;
    foreach ($lines_to_post_for_value ?? [] as $lv) { $qp_ledger += round($lv[0] * round($lv[1], 4), 4); }
    $je_lines = array_merge($je_lines, inventory_rounding_lines($pdo, $cid, (float)$je_lines[0]['debit'], $qp_ledger));
    $je_lines = array_merge($je_lines, stock_adjust_lines($pdo, $cid));   // v14 FIN-H2/L1

    // Fix FIN-16: tax withheld from the supplier is a LIABILITY to the tax authority (2150),
    // and reduces what we owe the supplier (Dr AP).
    if ($final_wht > 0 && !$is_walkin) {
        $je_lines[] = ['account_id' => $accounts['2000'], 'entity_type' => 'supplier', 'entity_id' => $supplier_id,
                       'debit' => $final_wht, 'credit' => 0.0, 'memo' => 'WHT withheld from supplier'];
        $je_lines[] = ['account_id' => $accounts['2150'], 'entity_type' => 'none', 'entity_id' => null,
                       'debit' => 0.0, 'credit' => $final_wht, 'memo' => 'WHT Payable'];
    }

    $purchase_je_id = postJournalEntry($pdo, $cid, $purchase_date, 'purchase', $purchase_id, "Purchase ID $purchase_id", $je_lines, $uid);

    // Named-supplier instant Cash/Bank settlement: record upfront payment + Dr 2000 / Cr Liquid JE
    $upfront_payment_id = null;
    $settlement_je_id   = null;
    if (!$is_walkin && $payment_mode !== 'credit' && $final_payable_due > 0.004) {
        $payMethod = $payment_mode === 'cash' ? 'cash' : 'bank_transfer';
        $pdo->prepare(
            'INSERT INTO payments
                (company_id, supplier_id, amount, payment_date, method, bank_account_id, reference, notes, created_by, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $cid,
            $supplier_id,
            $final_payable_due,
            $purchase_date,
            $payMethod,
            $persisted_bank_id,
            'QP-' . $purchase_id,
            'Upfront payment for Quick Purchase #' . $purchase_id,
            $uid,
            'active',
        ]);
        $upfront_payment_id = (int)$pdo->lastInsertId();

        $settlement_je_id = postJournalEntry(
            $pdo,
            $cid,
            $purchase_date,
            'purchase_settlement',
            $purchase_id,
            "Upfront {$payment_mode} payment for Quick Purchase QP-{$purchase_id}",
            [
                [
                    'account_id'  => $accounts['2000'],
                    'entity_type' => 'supplier',
                    'entity_id'   => $supplier_id,
                    'debit'       => $final_payable_due,
                    'credit'      => 0.0,
                    'memo'        => "Upfront settlement for QP-{$purchase_id}",
                ],
                [
                    'account_id'  => $paid_src['account_id'],
                    'entity_type' => 'none',
                    'entity_id'   => null,
                    'debit'       => 0.0,
                    'credit'      => $final_payable_due,
                    'memo'        => 'Paid from ' . $paid_src['label'],
                ],
            ],
            $uid
        );
    }

    audit_event($pdo, $cid, $uid, 'quick_purchase_create', 'quick_purchase', $purchase_id, null, [
        'supplier_id'      => $supplier_id,
        'date'             => $purchase_date,
        'payment_mode'     => $payment_mode,
        'bank_account_id'  => $persisted_bank_id,
        'payment_id'       => $upfront_payment_id,
        'purchase_je_id'   => $purchase_je_id,
        'settlement_je_id' => $settlement_je_id,
    ]); // v10 0.7
    $pdo->commit();
    flash('Quick Purchase successfully recorded. ID: ' . $purchase_id, 'success');
    header('Location: purchase_view.php?id=' . $purchase_id);
    exit;

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Error saving purchase: ' . $e->getMessage(), 'danger');
    header('Location: quick_purchase.php');
    exit;
}
