<?php
/**
 * admin/company_consolidate_stock.php — v10 0.4: "Consolidate Stock to Default Warehouse".
 * Moves every non-default warehouse balance into the company's default warehouse via
 * paired transfer_out / transfer_in movements at the same unit cost (no GL impact),
 * so warehouse_multi can be switched off safely.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/flash_helpers.php';
require_once __DIR__ . '/../includes/super_admin_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/accounting_engine.php';

require_super_admin();
$company_id = (int)($_POST['company_id'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $company_id <= 0) {
    header('Location: company_modules.php'); exit;
}
$pdo = get_pdo();
try {
    $pdo->beginTransaction();
    $d = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1');
    $d->execute([$company_id]);
    $def = (int)$d->fetchColumn();
    if ($def <= 0) {
        throw new RuntimeException('Company has no active default warehouse.');
    }
    $st = $pdo->prepare('SELECT sl.product_id, sl.warehouse_id, sl.qty_on_hand FROM stock_levels sl
                           JOIN warehouses w ON w.id = sl.warehouse_id AND w.company_id = sl.company_id
                          WHERE sl.company_id = ? AND w.is_default = 0 AND sl.qty_on_hand <> 0 FOR UPDATE');
    $st->execute([$company_id]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $moved = [];
    foreach ($rows as $r) {
        $q = (float)$r['qty_on_hand'];
        $pid = (int)$r['product_id'];
        $cost = product_base_unit_cost($pdo, $company_id, $pid);
        $note = ['unit_cost' => $cost, 'notes' => 'Consolidation to default warehouse (v10)'];
        if ($q > 0) {
            post_stock_movement($pdo, $pid, (int)$r['warehouse_id'], 'transfer_out', 0.0, $q, 'stock_consolidation', null, $note);
            post_stock_movement($pdo, $pid, $def, 'transfer_in', $q, 0.0, 'stock_consolidation', null, $note);
        } else { // negative balance: mirror back so both partitions net to the same total
            post_stock_movement($pdo, $pid, (int)$r['warehouse_id'], 'transfer_in', -$q, 0.0, 'stock_consolidation', null, $note);
            post_stock_movement($pdo, $pid, $def, 'transfer_out', 0.0, -$q, 'stock_consolidation', null, $note);
        }
        $moved[] = ['product_id' => $pid, 'from' => (int)$r['warehouse_id'], 'qty' => $q];
    }
    $pdo->prepare('INSERT INTO audit_logs (company_id, super_admin_id, action, entity_type, entity_id, old_data, new_data, ip_address, user_agent)
                   VALUES (?, ?, "stock_consolidation", "company", ?, ?, ?, ?, ?)')
        ->execute([$company_id, (int)$_SESSION['super_admin_id'], $company_id, json_encode($moved), json_encode(['to_warehouse' => $def]),
                   $_SERVER['REMOTE_ADDR'] ?? '', $_SERVER['HTTP_USER_AGENT'] ?? '']);
    $pdo->commit();
    flash('Consolidated ' . count($moved) . ' stock balance(s) into the default warehouse.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Consolidation failed: ' . $e->getMessage(), 'danger');
}
header('Location: company_modules.php?id=' . $company_id); exit;
