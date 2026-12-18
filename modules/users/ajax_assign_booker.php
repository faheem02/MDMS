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
require_module('roles_permissions'); // v13 T2-06: staff pages follow the Roles & Permissions module
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['is_owner']) && !user_can('users.edit')) {
    header('HTTP/1.1 403 Forbidden');
    echo json_encode(['error' => 'Permission denied']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('HTTP/1.1 405 Method Not Allowed');
    echo json_encode(['error' => 'POST required']);
    exit;
}

$cid = (int)$_SESSION['company_id'];
$admin_id = (int)$_SESSION['user_id'];

$user_id = !empty($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
$area_id = !empty($_POST['area_id']) ? (int)$_POST['area_id'] : null;
$route_id = !empty($_POST['route_id']) ? (int)$_POST['route_id'] : null;

if (!$user_id) {
    header('HTTP/1.1 400 Bad Request');
    echo json_encode(['error' => 'user_id is required']);
    exit;
}

$pdo = get_pdo();

try {
    $pdo->beginTransaction();

    // Fix SEC-06: user, area and route must all belong to this tenant
    $uChk = $pdo->prepare('SELECT 1 FROM users WHERE id = ? AND company_id = ? AND is_active = 1');
    $uChk->execute([$user_id, $cid]);
    if (!$uChk->fetchColumn()) {
        throw new Exception('User not found or access denied.');
    }
    if ($area_id !== null) {
        $aChk = $pdo->prepare('SELECT 1 FROM areas WHERE id = ? AND company_id = ?');
        $aChk->execute([$area_id, $cid]);
        if (!$aChk->fetchColumn()) {
            throw new Exception('Invalid area.');
        }
    }
    if ($route_id !== null) {
        $rChk = $pdo->prepare('SELECT 1 FROM routes WHERE id = ? AND company_id = ?' . ($area_id !== null ? ' AND area_id = ?' : ''));
        $rChk->execute($area_id !== null ? [$route_id, $cid, $area_id] : [$route_id, $cid]);
        if (!$rChk->fetchColumn()) {
            throw new Exception('Invalid route for the selected area.');
        }
    }

    // Fetch current active row for user_id (scoped to this tenant)
    $stmt = $pdo->prepare("SELECT id, area_id, route_id FROM booker_assignments WHERE user_id = ? AND company_id = ? AND active_lock = 1 LIMIT 1 FOR UPDATE");
    $stmt->execute([$user_id, $cid]);
    $oldRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($oldRow) {
        $stmt = $pdo->prepare("UPDATE booker_assignments SET effective_to = NOW(), active_lock = NULL WHERE id = ? AND company_id = ?");
        $stmt->execute([$oldRow['id'], $cid]);
    }

    $stmt = $pdo->prepare("INSERT INTO booker_assignments (company_id, user_id, area_id, route_id, effective_from, active_lock, assigned_by) VALUES (?, ?, ?, ?, NOW(), 1, ?)");
    $stmt->execute([$cid, $user_id, $area_id, $route_id, $admin_id]);

    $stmt = $pdo->prepare("INSERT INTO audit_logs (company_id, user_id, action, entity_type, entity_id, old_data, new_data) VALUES (?, ?, 'booker.reassign', 'users', ?, ?, ?)");
    $stmt->execute([
        $cid, 
        $admin_id, 
        $user_id, 
        !empty($oldRow) ? json_encode($oldRow) : null,
        json_encode(['area_id' => $area_id, 'route_id' => $route_id])
    ]);

    $pdo->commit();
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    header('HTTP/1.1 400 Bad Request');
    echo json_encode(['error' => $e->getMessage()]);
}
