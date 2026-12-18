<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('procurement');
require_once __DIR__ . '/../../includes/access_map.php';
require_access('purchases.po.action'); // v13 Step 2: purchase_orders flag (OFF → 403)

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: po_list.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$po_id = (int)($_POST['po_id'] ?? 0);
$action = $_POST['action'] ?? '';

if ($action === 'approve') {
    require_permission('purchases.po.approve');

    $pdo->beginTransaction();
    try {
        form_nonce_claim($pdo, $cid);
        $chk = $pdo->prepare('SELECT status FROM purchase_orders WHERE id = ? AND company_id = ? FOR UPDATE');
        $chk->execute([$po_id, $cid]);
        $stRow = $chk->fetchColumn();
        if ($stRow !== 'draft') {
            throw new \Exception('Unable to approve PO: Order not found, unauthorized, or not in draft status.');
        }
        $pdo->prepare('UPDATE purchase_orders SET status = "approved" WHERE id = ? AND company_id = ?')->execute([$po_id, $cid]);
        audit_event($pdo, $cid, $uid, 'po_approve', 'purchase_order', $po_id, ['status' => 'draft'], ['status' => 'approved']);
        $pdo->commit();
        flash('Purchase Order approved successfully.', 'success');
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e->getMessage(), 'danger');
    }
    header('Location: po_view.php?id=' . $po_id);
    exit;
}

if ($action === 'cancel') {
    require_permission('purchases.po.approve');

    $pdo->beginTransaction();
    try {
        form_nonce_claim($pdo, $cid);
        $chk = $pdo->prepare('SELECT status FROM purchase_orders WHERE id = ? AND company_id = ? FOR UPDATE');
        $chk->execute([$po_id, $cid]);
        $stRow = $chk->fetchColumn();
        if (!in_array($stRow, ['draft', 'approved'], true)) {
            throw new \Exception('Only draft or approved Purchase Orders can be cancelled.');
        }
        $recChk = $pdo->prepare('SELECT COALESCE(SUM(received_qty), 0) FROM purchase_order_items WHERE po_id = ?');
        $recChk->execute([$po_id]);
        if ((float)$recChk->fetchColumn() > 0.0001) {
            throw new \Exception('Cannot cancel a PO with received quantities; use Close PO instead.');
        }
        $pdo->prepare('UPDATE purchase_orders SET status = "cancelled" WHERE id = ? AND company_id = ?')->execute([$po_id, $cid]);
        audit_event($pdo, $cid, $uid, 'po_cancel', 'purchase_order', $po_id, ['status' => $stRow], ['status' => 'cancelled']);
        $pdo->commit();
        flash('Purchase Order cancelled.', 'success');
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e->getMessage(), 'danger');
    }
    header('Location: po_view.php?id=' . $po_id);
    exit;
}

if ($action === 'close') {
    require_permission('purchases.po.approve');

    $pdo->beginTransaction();
    try {
        form_nonce_claim($pdo, $cid);
        $chk = $pdo->prepare('SELECT status FROM purchase_orders WHERE id = ? AND company_id = ? FOR UPDATE');
        $chk->execute([$po_id, $cid]);
        $stRow = $chk->fetchColumn();
        if ($stRow !== 'partially_received') {
            throw new \Exception('Only partially received Purchase Orders can be closed.');
        }
        $pdo->prepare('UPDATE purchase_orders SET status = "closed" WHERE id = ? AND company_id = ?')->execute([$po_id, $cid]);
        audit_event($pdo, $cid, $uid, 'po_close', 'purchase_order', $po_id, ['status' => 'partially_received'], ['status' => 'closed']);
        $pdo->commit();
        flash('Purchase Order closed cleanly (remaining open quantities cancelled).', 'success');
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e->getMessage(), 'danger');
    }
    header('Location: po_view.php?id=' . $po_id);
    exit;
}

if ($action === 'receive') {
    require_permission('purchases.po.receive');

    $receive_date = trim((string)($_POST['receive_date'] ?? date('Y-m-d')));

    $pdo->beginTransaction();
    try {
        if (!is_valid_calendar_date($receive_date)) {
            throw new \Exception('Invalid receive date.');
        }
        assert_not_future($receive_date, 'Receive date');
        assert_period_open($pdo, $cid, $receive_date);
        form_nonce_claim($pdo, $cid);

        $stmt = $pdo->prepare('SELECT status, total_amount, supplier_id FROM purchase_orders WHERE id = ? AND company_id = ? FOR UPDATE');
        $stmt->execute([$po_id, $cid]);
        $po = $stmt->fetch();
        
        if (!$po || !in_array($po['status'], ['approved', 'partially_received'], true)) {
            throw new \Exception('Invalid PO or PO is not open for receiving.');
        }
        
        // Fix WF-08: receive into the warehouse the user picked (default warehouse if none or multi-WH OFF)
        $wh_id = !empty(feature_flag($cid, 'warehouse_multi')) ? (int)($_POST['warehouse_id'] ?? 0) : 0;
        if ($wh_id <= 0) {
            $wh_stmt = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1');
            $wh_stmt->execute([$cid]);
            $wh_id = (int)$wh_stmt->fetchColumn();
        }
        if ($wh_id <= 0) {
            throw new \Exception('No active warehouse found.');
        }
        assert_tenant_warehouse($pdo, $cid, $wh_id);

        // Fix WF-08 & P2-9: partial line receipts in canonical product_id ASC lock order
        // plus weighted-average received_unit_cost tracking.
        $items_stmt = $pdo->prepare('SELECT id, product_id, base_qty, received_qty, received_unit_cost, total_price, tax_amount, wht_amount FROM purchase_order_items WHERE po_id = ? ORDER BY product_id ASC, id ASC FOR UPDATE');
        $items_stmt->execute([$po_id]);
        $items = $items_stmt->fetchAll();
        if (!$items) {
            throw new \Exception('Purchase order has no lines.');
        }
        $recv_post      = $_POST['recv'] ?? null;
        $recv_rate_post = $_POST['recv_rate'] ?? null;
        $updRecv        = $pdo->prepare('UPDATE purchase_order_items SET received_qty = received_qty + ?, received_unit_cost = ? WHERE id = ? AND po_id = ?');
        $net_total = 0.0; $tax_total = 0.0; $wht_total = 0.0; $gross_total = 0.0; $any = false;
        foreach ($items as $item) {
            $ordered   = (float)$item['base_qty'];
            $remaining = round($ordered - (float)$item['received_qty'], 4);
            if ($ordered <= 0 || $remaining <= 0.00001) continue;
            $qty = is_array($recv_post) ? round((float)($recv_post[$item['id']] ?? 0), 4) : $remaining;
            if ($qty <= 0) continue;
            if ($qty > $remaining + 0.00001) {
                throw new \Exception("Received qty {$qty} exceeds the remaining {$remaining} on line #{$item['id']}.");
            }
            $orig_net_total = (float)$item['total_price'] - (float)$item['tax_amount'];
            $orig_unit_net  = $orig_net_total / $ordered;
            $rate_override  = (is_array($recv_rate_post) && isset($recv_rate_post[$item['id']]) && trim((string)$recv_rate_post[$item['id']]) !== '')
                ? (float)$recv_rate_post[$item['id']]
                : null;
            if ($rate_override !== null) {
                if ($rate_override < 0 || ($orig_unit_net > 0 && $rate_override <= 0)) {
                    throw new \Exception("Invalid receive rate on line #{$item['id']}.");
                }
                $unit       = $rate_override;
                $l_net      = round($qty * $unit, 4);
                $rate_ratio = $orig_net_total > 0 ? ($l_net / $orig_net_total) : ($qty / $ordered);
                $l_tax      = (float)$item['tax_amount'] * $rate_ratio;
                $l_wht      = (float)$item['wht_amount'] * $rate_ratio;
                $l_gross    = $l_net + $l_tax;
            } else {
                $unit    = $orig_unit_net;
                $f       = $qty / $ordered;
                $l_gross = (float)$item['total_price'] * $f;
                $l_tax   = (float)$item['tax_amount'] * $f;
                $l_wht   = (float)$item['wht_amount'] * $f;
            }
            $old_rec_qty  = (float)$item['received_qty'];
            $old_rec_cost = $item['received_unit_cost'] !== null ? (float)$item['received_unit_cost'] : $orig_unit_net;
            $new_rec_qty  = $old_rec_qty + $qty;
            $new_rec_cost = $new_rec_qty > 0
                ? round((($old_rec_qty * $old_rec_cost) + ($qty * $unit)) / $new_rec_qty, 4)
                : round($unit, 4);

            post_stock_movement(
                $pdo, (int)$item['product_id'], $wh_id, 'purchase_in',
                $qty, 0.0, 'purchase_order', $po_id,
                ['created_by' => $uid, 'unit_cost' => round($unit, 4), 'date' => $receive_date]
            );
            $po_ledger_value = ($po_ledger_value ?? 0.0) + round($qty * round(last_stock_movement_cost(), 4), 4);   // v13 T1-07
            $updRecv->execute([$qty, $new_rec_cost, (int)$item['id'], $po_id]);
            $gross_total += $l_gross;
            $tax_total   += $l_tax;
            $wht_total   += $l_wht;
            $any = true;
        }
        if (!$any) {
            throw new \Exception('Enter a quantity to receive on at least one line.');
        }
        $gross_total = round($gross_total, 2);
        $tax_total   = round($tax_total, 2);
        $wht_total   = round($wht_total, 2);
        $net_total   = round($gross_total - $tax_total, 2);

        // Fix FIN-15: one engine-posted entry — Dr Inventory (net) + Dr Input Tax / Cr AP (supplier);
        // WHT withheld: Dr AP / Cr WHT Payable 2150. Engine maintains suppliers.balance.
        $accounts = require_accounts($pdo, $cid, ['1300', '2000', '2100', '2150']);
        $lines = [
            ['account_id' => $accounts['1300'], 'entity_type' => 'none', 'entity_id' => null,
             'debit' => $net_total, 'credit' => 0.0, 'memo' => 'PO Inventory Intake'],
            ['account_id' => $accounts['2000'], 'entity_type' => 'supplier', 'entity_id' => (int)$po['supplier_id'],
             'debit' => 0.0, 'credit' => $gross_total, 'memo' => 'PO Liability'],
        ];
        if ($tax_total > 0) {
            $lines[] = ['account_id' => $accounts['2100'], 'entity_type' => 'none', 'entity_id' => null,
                        'debit' => $tax_total, 'credit' => 0.0, 'memo' => 'Input Tax'];
        }
        if ($wht_total > 0) {
            $lines[] = ['account_id' => $accounts['2000'], 'entity_type' => 'supplier', 'entity_id' => (int)$po['supplier_id'],
                        'debit' => $wht_total, 'credit' => 0.0, 'memo' => 'WHT withheld from supplier'];
            $lines[] = ['account_id' => $accounts['2150'], 'entity_type' => 'none', 'entity_id' => null,
                        'debit' => 0.0, 'credit' => $wht_total, 'memo' => 'WHT Payable'];
        }
        $lines = array_merge($lines, inventory_rounding_lines($pdo, $cid, $net_total, round($po_ledger_value ?? 0.0, 4)));   // v13 T1-07
        $lines = array_merge($lines, stock_adjust_lines($pdo, $cid));   // v14 FIN-H2/L1
        postJournalEntry($pdo, $cid, $receive_date, 'purchase_order', $po_id, 'PO Receipt #' . $po_id, $lines, $uid);
        $open = $pdo->prepare('SELECT COUNT(*) FROM purchase_order_items WHERE po_id = ? AND base_qty - received_qty > 0.0001');
        $open->execute([$po_id]);
        $new_status = (int)$open->fetchColumn() > 0 ? 'partially_received' : 'received';
        $pdo->prepare('UPDATE purchase_orders SET status = ? WHERE id = ? AND company_id = ?')->execute([$new_status, $po_id, $cid]);
        
        audit_event($pdo, $cid, $uid, 'po_receive', 'purchase_order', $po_id, null, ['status' => $new_status, 'receive_date' => $receive_date]); // v10 0.7
        $pdo->commit();
        flash('Goods received and stock updated successfully.', 'success');
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('Error: ' . $e->getMessage(), 'danger');
    }
    
    header('Location: po_view.php?id=' . $po_id);
    exit;
}

header('Location: po_list.php');
exit;
