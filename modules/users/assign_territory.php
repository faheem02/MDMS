<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/module_gate.php';

require_login();
require_module('roles_permissions'); // v13 T2-06: staff pages follow the Roles & Permissions module
if (empty($_SESSION['is_owner'])) {
    require_permission('users.edit');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $target_user_id = (int)($_POST['user_id'] ?? 0);
    $area_id = !empty($_POST['area_id']) ? (int)$_POST['area_id'] : null;
    $route_id = !empty($_POST['route_id']) ? (int)$_POST['route_id'] : null;
    $cid = (int)$_SESSION['company_id'];
    $assigned_by = (int)$_SESSION['user_id'];

    if ($target_user_id <= 0) {
        $_SESSION['error'] = 'Invalid staff member selected.';
        header('Location: management.php');
        exit;
    }

    try {
        $pdo = get_pdo();

        // Validate that area and route belong to this company
        if ($area_id !== null) {
            $chk_area = $pdo->prepare('SELECT id FROM areas WHERE id = ? AND company_id = ? LIMIT 1');
            $chk_area->execute([$area_id, $cid]);
            if (!$chk_area->fetch()) {
                throw new \Exception('Selected Area does not belong to your company.');
            }
        }

        if ($route_id !== null) {
            $chk_route = $pdo->prepare('SELECT id FROM routes WHERE id = ? AND company_id = ? LIMIT 1');
            $chk_route->execute([$route_id, $cid]);
            if (!$chk_route->fetch()) {
                throw new \Exception('Selected Route does not belong to your company.');
            }
        }

        $pdo->beginTransaction();

        // 1. Close out any current active assignment
        $close_stmt = $pdo->prepare(
            'UPDATE booker_assignments 
             SET active_lock = 0, effective_to = NOW() 
             WHERE user_id = ? AND company_id = ? AND active_lock = 1'
        );
        $close_stmt->execute([$target_user_id, $cid]);

        // 2. Insert new assignment if area selected
        if ($area_id !== null) {
            $insert_stmt = $pdo->prepare(
                'INSERT INTO booker_assignments 
                 (company_id, user_id, area_id, route_id, effective_from, active_lock, assigned_by) 
                 VALUES (?, ?, ?, ?, NOW(), 1, ?)'
            );
            $insert_stmt->execute([$cid, $target_user_id, $area_id, $route_id, $assigned_by]);
        }

        $pdo->commit();
        $_SESSION['success'] = 'Territory assignment updated successfully.';
    } catch (\Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error'] = $e->getMessage();
    }

    header('Location: management.php');
    exit;
}
