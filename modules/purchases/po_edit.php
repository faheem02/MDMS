<?php
/**
 * modules/purchases/po_edit.php — v13.6 Stage A (A2 / P2-10): edit a DRAFT purchase order with nothing received.
 * GET only renders; po_save.php re-checks draft + zero receipts under FOR UPDATE and replaces the
 * items in one transaction. Saved UoM, qty, loose, bonus (+ bonus UoM) and unit cost are restored exactly.
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';

require_login();
require_once dirname(__DIR__, 2) . '/includes/access_map.php';
require_access('purchases.po.edit');

$cid  = (int)$_SESSION['company_id'];
$poid = (int)($_GET['id'] ?? 0);
$pdo  = get_pdo();
$st   = $pdo->prepare('SELECT * FROM purchase_orders WHERE id = ? AND company_id = ?');
$st->execute([$poid, $cid]);
$po = $st->fetch(PDO::FETCH_ASSOC);
if (!$po) {
    http_response_code(404);
    flash('Purchase Order not found.', 'danger');
    header('Location: po_list.php');
    exit;
}
$it = $pdo->prepare('SELECT * FROM purchase_order_items WHERE po_id = ? ORDER BY id ASC');
$it->execute([$poid]);
$rows = $it->fetchAll(PDO::FETCH_ASSOC);
if ($po['status'] !== 'draft' || array_sum(array_map(fn($r) => (float)$r['received_qty'], $rows)) > 0.0001) {
    flash('Only draft Purchase Orders with nothing received can be edited.', 'danger');
    header('Location: po_view.php?id=' . $poid);
    exit;
}
$lines = [];
foreach ($rows as $r) {
    $lines[] = [
        'product_id' => (int)$r['product_id'],
        'line_uom'   => $r['uom_type'] === 'packaging' ? 'packaging' : 'base',
        'qty'        => (float)$r['qty'],
        'loose_qty'  => (float)$r['loose_qty'],
        'bonus_qty'  => (float)$r['bonus_qty'],
        'bonus_uom'  => $r['bonus_uom_type'] === 'packaging' ? 'packaging' : 'base',
        'unit_cost'  => (float)$r['cost_price'],
    ];
}
$PO_EDIT = ['po' => $po, 'lines' => $lines];

require __DIR__ . '/po_new.php';
