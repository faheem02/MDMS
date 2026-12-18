<?php
/**
 * modules/sales/sales_order_edit.php — v13.6 Stage A (A2 / P2-10): edit a DRAFT sales order.
 * GET only renders. The form is sales_order_new.php in edit mode; sales_order_save.php updates the
 * header and replaces the items in ONE transaction under FOR UPDATE (draft re-checked under the lock).
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';
require_once dirname(__DIR__, 2) . '/includes/doc_edit_helper.php';

require_login();
require_module('sales');
require_once dirname(__DIR__, 2) . '/includes/access_map.php';
require_access('sales.sales_orders.edit');

$cid  = (int)$_SESSION['company_id'];
$soid = (int)($_GET['id'] ?? 0);
$pdo  = get_pdo();
$st   = $pdo->prepare('SELECT * FROM sales_orders WHERE id = ? AND company_id = ?');
$st->execute([$soid, $cid]);
$so = $st->fetch(PDO::FETCH_ASSOC);
if (!$so) {
    http_response_code(404);
    flash('Sales Order not found.', 'danger');
    header('Location: sales_orders_list.php');
    exit;
}
if ($so['status'] !== 'draft') {
    flash('Only draft Sales Orders can be edited.', 'danger');
    header('Location: sales_order_view.php?id=' . $soid);
    exit;
}
$it = $pdo->prepare('SELECT * FROM sales_order_items WHERE sales_order_id = ? ORDER BY id ASC');
$it->execute([$soid]);
$SO_EDIT = ['so' => $so, 'lines' => doc_edit_sales_lines($pdo, $cid, $it->fetchAll(PDO::FETCH_ASSOC), (string)$so['order_date'])];

require __DIR__ . '/sales_order_new.php';
