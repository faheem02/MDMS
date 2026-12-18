<?php
declare(strict_types=1);
/**
 * modules/roles/delete.php -- Safe role deletion
 * Guards: non-system roles only, zero assigned users, Owner-only.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login();
require_module('roles_permissions');
if (empty($_SESSION['is_owner'])) {
    flash('Access denied. Only company owners can manage roles.', 'danger');
    header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
    exit;
}

$pdo     = get_pdo();
$cid     = (int)$_SESSION['company_id'];
$role_id = (int)($_POST['id'] ?? 0);

// Fix SEC-11: POST + CSRF only
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || $role_id === 0) {
    header('Location: index.php');
    exit;
}

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('SELECT id, name, is_system FROM roles WHERE id = ? AND company_id = ? FOR UPDATE');
    $stmt->execute([$role_id, $cid]);
    $role = $stmt->fetch();

    if (!$role) {
        throw new \Exception('Role not found or access denied.');
    }
    if (strcasecmp(trim((string)$role['name']), 'Owner') === 0) {
        throw new \Exception('The Owner role cannot be deleted.');
    }
    if ((bool)$role['is_system']) {
        throw new \Exception('System roles cannot be deleted.');
    }

    // Block deletion if users are still assigned
    $uc = $pdo->prepare('SELECT COUNT(*) FROM user_roles WHERE role_id = ?');
    $uc->execute([$role_id]);
    if ((int)$uc->fetchColumn() > 0) {
        throw new \Exception('Cannot delete a role that has assigned users.');
    }

    $pk = $pdo->prepare('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?');
    $pk->execute([$role_id]);
    audit_event($pdo, $cid, (int)$_SESSION['user_id'], 'role_delete', 'role', $role_id, ['name' => $role['name'], 'permissions' => $pk->fetchAll(PDO::FETCH_COLUMN)], null);
    $pdo->prepare('DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE rp.role_id = ? AND r.company_id = ?')->execute([$role_id, $cid]);
    $pdo->prepare('DELETE FROM roles WHERE id = ? AND company_id = ?')->execute([$role_id, $cid]);

    $pdo->commit();
    flash('Role deleted.', 'success');
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Error: ' . $e->getMessage(), 'danger');
}

header('Location: index.php');
exit;