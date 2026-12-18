<?php
/**
 * modules/sales/so_cancel.php — Cancel a Sales Order
 *
 * GET ?id=<sales_order_id>
 * SECURITY: Enforces company_id tenant isolation. Only cancellable statuses allowed.
 * Do NOT allow cancelling 'fulfilled' or 'partially_invoiced' orders — stock has already moved.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';

require_login();
require_module('sales');

// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
$cid = (int)$_SESSION['company_id'];
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.sales_orders.cancel'); // v13.1: sales_orders flag + invoices.edit (never the view rule); 403 otherwise

$uid = (int)$_SESSION['user_id'];
// Fix SEC-11: state-changing action — POST + CSRF only
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: sales_orders_list.php');
    exit;
}
$id  = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    flash('Invalid sales order ID.', 'danger');
    header('Location: sales_orders_list.php');
    exit;
}

$pdo = get_pdo();

// Fetch with strict tenant isolation (Golden Rule)
$stmt = $pdo->prepare("SELECT id, status FROM sales_orders WHERE id = ? AND company_id = ? LIMIT 1");
$stmt->execute([$id, $cid]);
$so = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$so) {
    flash('Sales Order not found or access denied.', 'danger');
    header('Location: sales_orders_list.php');
    exit;
}

// Only allow cancelling pre-fulfillment statuses
// 'partially_invoiced' and 'fulfilled' cannot be cancelled — stock has already moved
$cancellable = ['draft', 'confirmed'];
if (!in_array($so['status'], $cancellable, true)) {
    flash("Sales Order cannot be cancelled in its current status ('{$so['status']}').", 'danger');
    header("Location: sales_order_view.php?id={$id}");
    exit;
}

// Update to 'cancelled' — valid ENUM value per sales_orders schema
try {
    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);   // v13.6: same replay guard as sales_order_action.php
    $lk = $pdo->prepare("SELECT status FROM sales_orders WHERE id = ? AND company_id = ? FOR UPDATE");
    $lk->execute([$id, $cid]);
    $old = (string)$lk->fetchColumn();
    if (!in_array($old, $cancellable, true)) {
        throw new Exception("status changed to '{$old}'");
    }
    $iq = $pdo->prepare('SELECT COALESCE(SUM(invoiced_qty + invoiced_bonus_qty), 0) FROM sales_order_items WHERE sales_order_id = ?');   // v13.6
    $iq->execute([$id]);
    if ((float)$iq->fetchColumn() > 0.0001) {
        throw new Exception('part of it has already been invoiced');
    }
    $pdo->prepare("UPDATE sales_orders SET status = 'cancelled', updated_at = NOW() WHERE id = ? AND company_id = ?")
        ->execute([$id, $cid]);
    audit_event($pdo, $cid, $uid, 'sales_order_cancel', 'sales_order', $id, ['status' => $old], ['status' => 'cancelled']);   // v13.1
    $pdo->commit();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Error cancelling sales order: ' . $e->getMessage(), 'danger');
    header("Location: sales_order_view.php?id={$id}");
    exit;
}

$_SESSION['flash_success'] = 'Sales Order has been cancelled.';
header("Location: sales_order_view.php?id={$id}");
exit;
