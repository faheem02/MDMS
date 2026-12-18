<?php
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('fleet');
require_permission('fleet.view');

header('Content-Type: application/json');

$cid = (int)$_SESSION['company_id'];
$area_id = isset($_GET['area_id']) ? (int)$_GET['area_id'] : 0;
$route_id = isset($_GET['route_id']) ? (int)$_GET['route_id'] : 0;

if ($area_id <= 0 || $route_id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid area or route.']);
    exit;
}

$pdo = get_pdo();

try {
    $stmt = $pdo->prepare("
        SELECT 
            i.id, 
            i.invoice_number, 
            i.invoice_date, 
            i.total_amount, 
            i.balance_due, 
            COALESCE(c.name, 'Walk-in') AS customer_name, 
            c.address AS customer_address
        FROM invoices i
        LEFT JOIN customers c ON i.customer_id = c.id AND c.company_id = i.company_id
        WHERE i.company_id = ? 
          AND i.area_id = ? 
          AND i.route_id = ? 
          AND i.delivery_status = 'pending_delivery'
          AND i.status NOT IN ('void', 'cancelled')
          AND i.balance_due > 0.0001
          AND NOT EXISTS (   -- v13.7 B1: not on a live gate pass
              SELECT 1 FROM gate_pass_items gpi JOIN gate_passes gp ON gp.id = gpi.gate_pass_id AND gp.company_id = gpi.company_id
               WHERE gpi.company_id = i.company_id AND gpi.invoice_id = i.id AND gp.status IN ('issued','dispatched','delivered')
          )
          AND NOT EXISTS (
              SELECT 1 FROM manifest_items mi 
              JOIN manifests m ON mi.manifest_id = m.id 
              WHERE mi.invoice_id = i.id AND m.status NOT IN ('completed', 'partially_delivered')
          )
        ORDER BY i.invoice_date ASC, i.id ASC
    ");
    $stmt->execute([$cid, $area_id, $route_id]);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'data' => $invoices]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
}
