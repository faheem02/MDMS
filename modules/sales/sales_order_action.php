<?php
/**
 * modules/sales/sales_order_action.php — v13.6 Stage A (A2): Sales Order lifecycle.
 *   confirm  draft -> confirmed. Lock order: sales_orders row, then customers row (check_credit_limit
 *            FOR UPDATE) — same order as so_to_invoice, so concurrent confirms / invoices serialise per
 *            customer. Exposure = AR (GL 1200) + open confirmed / partially-invoiced SOs + this SO (net of WHT).
 *   cancel   draft|confirmed -> cancelled, only while nothing has been invoiced (SUM(invoiced_qty) <= 0.0001).
 * POST only (global CSRF) + form nonce + one transaction + audit_event.
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';

require_login();
require_module('sales');
require_once dirname(__DIR__, 2) . '/includes/access_map.php';

$action = (string)($_POST['action'] ?? '');
require_access($action === 'cancel' ? 'sales.sales_orders.cancel' : 'sales.sales_orders.action');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: sales_orders_list.php');
    exit;
}

$cid  = (int)$_SESSION['company_id'];
$uid  = (int)$_SESSION['user_id'];
$soid = (int)($_POST['id'] ?? 0);
$pdo  = get_pdo();

try {
    if (!in_array($action, ['confirm', 'cancel'], true)) {
        throw new RuntimeException('Unknown sales order action.');
    }
    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);
    $st = $pdo->prepare('SELECT * FROM sales_orders WHERE id = ? AND company_id = ? FOR UPDATE');
    $st->execute([$soid, $cid]);
    $so = $st->fetch(PDO::FETCH_ASSOC);
    if (!$so) {
        throw new RuntimeException('Sales Order not found.');
    }
    $warn = null;
    if ($action === 'confirm') {
        if ($so['status'] !== 'draft') {
            throw new RuntimeException('Only draft Sales Orders can be confirmed (current status: ' . $so['status'] . ').');
        }
        // Lock order SO -> customer, and the locked credit check runs BEFORE any non-locking read: InnoDB fixes the
        // read snapshot at the first plain SELECT, so reading first would let parallel confirms see stale exposure.
        if (!empty($so['customer_id'])) {
            $warn = enforce_credit_limit($pdo, $cid, (int)$so['customer_id'],
                round((float)$so['total_amount'] - (float)$so['wht_amount'], 2), $soid);
        }
        $n = $pdo->prepare('SELECT COUNT(*) FROM sales_order_items WHERE sales_order_id = ? AND qty > 0');
        $n->execute([$soid]);
        if ((int)$n->fetchColumn() === 0) {
            throw new RuntimeException('This Sales Order has no billable lines.');
        }
        $wh = $pdo->prepare('SELECT 1 FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1');
        $wh->execute([(int)$so['warehouse_id'], $cid]);
        if (!$wh->fetchColumn()) {
            throw new RuntimeException('The Sales Order warehouse is inactive. Edit the draft and choose an active warehouse.');
        }
        if (!empty($so['customer_id'])) {
            $c = $pdo->prepare('SELECT is_active FROM customers WHERE id = ? AND company_id = ?');
            $c->execute([(int)$so['customer_id'], $cid]);
            if ((int)$c->fetchColumn() !== 1) {
                throw new RuntimeException('The customer on this Sales Order is inactive.');
            }
        }
        $new = 'confirmed';
    } else {
        if (!in_array($so['status'], ['draft', 'confirmed'], true)) {
            throw new RuntimeException('This Sales Order cannot be cancelled in status ' . $so['status'] . '.');
        }
        $iq = $pdo->prepare('SELECT COALESCE(SUM(invoiced_qty + invoiced_bonus_qty), 0) FROM sales_order_items WHERE sales_order_id = ?');
        $iq->execute([$soid]);
        if ((float)$iq->fetchColumn() > 0.0001) {
            throw new RuntimeException('Part of this Sales Order has already been invoiced; it cannot be cancelled.');
        }
        $new = 'cancelled';
    }
    $pdo->prepare('UPDATE sales_orders SET status = ?, updated_at = NOW() WHERE id = ? AND company_id = ?')->execute([$new, $soid, $cid]);
    audit_event($pdo, $cid, $uid, $action === 'confirm' ? 'sales_order_confirm' : 'sales_order_cancel', 'sales_order', $soid,
        ['status' => $so['status']], ['status' => $new] + ($warn ? ['credit_override' => true] : []));
    $pdo->commit();
    $_SESSION['flash_success'] = 'Sales Order ' . $so['so_number'] . ($new === 'confirmed' ? ' confirmed.' : ' cancelled.') . ($warn ? ' ' . $warn : '');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['flash_error'] = $e->getMessage();
}
header('Location: sales_order_view.php?id=' . $soid);
exit;
