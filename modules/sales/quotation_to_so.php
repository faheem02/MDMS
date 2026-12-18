<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('sales');
require_permission('invoices.edit');
$cid = (int)$_SESSION['company_id'];
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.quotation_to_so'); // v13: needs quotations AND sales_orders

$uid = (int)$_SESSION['user_id'];
// Fix SEC-11: state-changing action — POST + CSRF only
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: quotations_list.php');
    exit;
}
$qid = (int)($_POST['id'] ?? 0);

$pdo = get_pdo();
$wht_base = company_wht_base($pdo, $cid);
$wht_on   = wht_enabled($cid);
$pdo->beginTransaction();
try {
    form_nonce_claim($pdo, $cid);
    // 1. Fetch & lock quotation with Golden Rule tenant check
    $stmt = $pdo->prepare("SELECT * FROM quotations WHERE id = ? AND company_id = ? LIMIT 1 FOR UPDATE");
    $stmt->execute([$qid, $cid]);
    $quot = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$quot) throw new Exception("Quotation not found or unauthorized.");
    
    if (!in_array($quot['status'], ['draft', 'sent', 'accepted'], true)) {
        throw new Exception("Quotation cannot be converted in its current status.");
    }
    if (!empty($quot['expiry_date']) && (string)$quot['expiry_date'] < date('Y-m-d')) {
        // v13.6 P3-12: persist the expiry (row is already locked), commit it, then refuse
        $pdo->prepare("UPDATE quotations SET status = 'expired' WHERE id = ? AND company_id = ?")->execute([$qid, $cid]);
        audit_event($pdo, $cid, $uid, 'quotation_expired', 'quotation', $qid, ['status' => $quot['status']], ['status' => 'expired']);
        $pdo->commit();
        $_SESSION['flash_error'] = "Cannot convert expired quotation (expired on {$quot['expiry_date']}). It has been marked Expired.";
        header("Location: quotation_view.php?id=" . $qid);
        exit;
    }
    if (!empty($quot['customer_id'])) {
        $cChk = $pdo->prepare('SELECT 1 FROM customers WHERE id = ? AND company_id = ? AND is_active = 1 LIMIT 1');
        $cChk->execute([(int)$quot['customer_id'], $cid]);
        if (!$cChk->fetchColumn()) {
            throw new Exception("Quotation customer is inactive or unavailable.");
        }
    }

    // 2. Generate unique SO number and insert Sales Order with Audit Trail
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

    // Get default branch and warehouse
    $br = $pdo->prepare('SELECT id FROM branches WHERE company_id=? AND is_default=1 LIMIT 1');
    $br->execute([$cid]); 
    $branch_id = $br->fetchColumn() ?: null;
    
    $wh = $pdo->prepare('SELECT id FROM warehouses WHERE company_id=? AND is_active=1 ORDER BY is_default DESC LIMIT 1');
    $wh->execute([$cid]); 
    $warehouse_id = $wh->fetchColumn() ?: null;
    if (!$warehouse_id) throw new Exception("No active warehouse found.");

    // Insert Header
    $hStmt = $pdo->prepare("
        INSERT INTO sales_orders (
            company_id, branch_id, warehouse_id, customer_id, quotation_id, so_number, 
            order_date, delivery_due_date, status, subtotal, tax_amount, discount_amount, total_amount, wht_amount, notes, created_by, created_at,
            area_id, route_id, booker_id
        ) VALUES (?, ?, ?, ?, ?, ?, CURDATE(), NULL, 'draft', ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)
    ");
    
    // We need to calculate totals from quotation_items since quotation table might not have breakdown
    $iStmt = $pdo->prepare("SELECT * FROM quotation_items WHERE quotation_id = ?");
    $iStmt->execute([$qid]);
    $items = $iStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $total_gross = 0; $total_disc = 0; $total_tax = 0; $total_net = 0; $total_wht = 0;
    $has_cust = !empty($quot['customer_id']);
    foreach ($items as $item) {
        $qty = (float)$item['qty'];
        $price = (float)$item['unit_price'];
        $gross = $qty * $price;
        $disc_pct = (float)$item['standard_discount_percent'] + (float)$item['extra_discount_percent'];
        $disc_amt = $gross * ($disc_pct / 100);
        $net_gross = $gross - $disc_amt;
        $tax_pct = (float)$item['gst_percent'] + (float)$item['further_tax_percent'];
        $tax_amt = $net_gross * ($tax_pct / 100);
        $line_total = $net_gross + $tax_amt;
        $item_wht_pct = ($has_cust && $wht_on) ? (float)$item['wht_percent'] : 0.0;
        $wht_amt = calculate_wht_amount($net_gross, $net_gross * (float)$item['gst_percent'] / 100, $net_gross * (float)$item['further_tax_percent'] / 100, $item_wht_pct, $wht_base);

        $total_gross += $gross;
        $total_disc += $disc_amt;
        $total_tax += $tax_amt;
        $total_net += $line_total;
        $total_wht += $wht_amt;
    }
    
    // v13.6 A2: the SO is created as 'draft' (not credit exposure); the locked credit check runs on Confirm.
    $credit_warn = '';

    $hStmt->execute([
        $cid, $branch_id, $warehouse_id, $quot['customer_id'], $qid, $so_number,
        round($total_gross - $total_disc, 2), round($total_tax, 2), round($total_disc, 2), round($total_net, 2), round($total_wht, 2), $quot['notes'], $uid,
        $quot['area_id'], $quot['route_id'], $quot['booker_id']
    ]);
    $new_so_id = (int)$pdo->lastInsertId();

    // 3. Copy quotation items to sales_order_items
    $insertItemStmt = $pdo->prepare("
        INSERT INTO sales_order_items (
            sales_order_id, product_id, description, uom_id, qty, bonus_qty, bonus_uom_id,
            unit_price, standard_discount_percent, extra_discount_percent,
            gst_percent, further_tax_percent, wht_percent, line_total,
            invoiced_qty, invoiced_bonus_qty
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.0000, 0.0000)
    ");
    
    foreach ($items as $item) {
        $insertItemStmt->execute([
            $new_so_id,
            $item['product_id'],
            $item['description'],
            $item['uom_id'],
            $item['qty'],
            $item['bonus_qty'],
            ((float)$item['bonus_qty'] > 0 && !empty($item['bonus_uom_id'])) ? (int)$item['bonus_uom_id'] : null,
            $item['unit_price'],
            $item['standard_discount_percent'],
            $item['extra_discount_percent'],
            $item['gst_percent'],
            $item['further_tax_percent'],
            ($has_cust && $wht_on) ? (float)$item['wht_percent'] : 0.00,
            $item['line_total']
        ]);
    }

    // 4. Update quotation status to 'converted'
    $pdo->prepare("UPDATE quotations SET status = 'converted' WHERE id = ? AND company_id = ?")->execute([$qid, $cid]);
    audit_event($pdo, $cid, $uid, 'quotation_to_so', 'sales_order', $new_so_id, ['quotation_id' => $qid], ['so_number' => $so_number]);

    $pdo->commit();
    $_SESSION['flash_success'] = "Quotation converted to a draft Sales Order. Review it and click Confirm." . (!empty($credit_warn) ? ' ' . $credit_warn : '');
    header("Location: sales_order_view.php?id=" . $new_so_id);
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $_SESSION['flash_error'] = $e->getMessage();
    header("Location: quotation_view.php?id=" . $qid);
    exit;
}
