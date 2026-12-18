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
$driver_id = isset($_GET['driver_id']) ? (int)$_GET['driver_id'] : 0;

if ($driver_id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid driver ID.']);
    exit;
}

$pdo = get_pdo();

try {
    $stmt = $pdo->prepare("
        SELECT vehicle_id, area_id, route_id 
        FROM delivery_driver_assignments 
        WHERE company_id = ? 
          AND driver_id = ? 
          AND effective_from <= NOW() 
          AND (effective_to IS NULL OR effective_to >= NOW()) 
        ORDER BY effective_from DESC, id DESC 
        LIMIT 1
    ");
    $stmt->execute([$cid, $driver_id]);
    $assignment = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($assignment) {
        echo json_encode(['success' => true, 'data' => $assignment]);
    } else {
        echo json_encode(['success' => false, 'error' => 'No active assignment found for this driver.']);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
}
