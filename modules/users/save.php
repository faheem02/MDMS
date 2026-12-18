<?php
declare(strict_types=1);
/**
 * modules/users/save.php -- Golden Rule User Save Handler
 * Creates or updates a staff user and their role assignment
 * inside a single unified transaction. Owner-only.
 *
 * Golden Rule: user INSERT/UPDATE + role DELETE + role INSERT
 * all execute inside one beginTransaction/commit block.
 *
 * IDOR Protection: Both user_id and role_id are verified
 * against the session company_id before any mutation.
 *
 * System Role Protection: is_system = 1 roles cannot be
 * assigned here, and the owner record is never editable.
 */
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
    flash('Access denied. Only company owners can manage staff.', 'danger');
    header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo    = get_pdo();
$cid    = (int)$_SESSION['company_id'];
$action = $_POST['action'] ?? '';

$name     = trim($_POST['name']     ?? '');
$email    = trim($_POST['email']    ?? '');
$password = $_POST['password']      ?? '';
$role_id  = !empty($_POST['role_id']) ? (int)$_POST['role_id'] : null;
$is_active= !empty($_POST['is_active']) ? 1 : 0;

// Basic validation
if ($name === '' || $email === '') {
    flash('Name and email are required.', 'danger');
    header('Location: index.php');
    exit;
}
if ($action === 'create' && $password === '') {
    flash('Password is required when creating a user.', 'danger');
    header('Location: index.php');
    exit;
}
if ($role_id === null) {
    flash('A role must be assigned.', 'danger');
    header('Location: index.php' . ($action === 'update' ? '?edit=' . (int)($_POST['user_id'] ?? 0) : ''));
    exit;
}

$pdo->beginTransaction();
try {
    if ($action === 'update') {
        $user_id = (int)($_POST['user_id'] ?? 0);

        // 1. IDOR: verify user belongs to this company and is not an owner
        $chk = $pdo->prepare(
            'SELECT id FROM users WHERE id = ? AND company_id = ? AND is_owner = 0 LIMIT 1'
        );
        $chk->execute([$user_id, $cid]);
        if (!$chk->fetch()) {
            throw new \Exception('User not found, access denied, or protected account.');
        }

        // 2. System Role Protection: ensure current role is not a system role
        $sys_chk = $pdo->prepare(
            'SELECT r.is_system, r.name FROM user_roles ur
             JOIN roles r ON r.id = ur.role_id
             WHERE ur.user_id = ? LIMIT 1'
        );
        $sys_chk->execute([$user_id]);
        $current_role = $sys_chk->fetch();
        if ($current_role && (bool)$current_role['is_system'] && $current_role['name'] !== 'Order Booker') {
            throw new \Exception('Cannot edit a user assigned to a system role.');
        }

        // 3. Update user record
        if ($password !== '') {
            $pdo->prepare(
                'UPDATE users SET name = ?, email = ?, password_plain = ?, is_active = ? WHERE id = ? AND company_id = ?'
            )->execute([$name, $email, $password, $is_active, $user_id, $cid]);
        } else {
            $pdo->prepare(
                'UPDATE users SET name = ?, email = ?, is_active = ? WHERE id = ? AND company_id = ?'
            )->execute([$name, $email, $is_active, $user_id, $cid]);
        }

        // P2-12: Deactivating a staff user cleanly closes any active booker territory assignment
        if ($is_active === 0) {
            $pdo->prepare(
                'UPDATE booker_assignments SET active_lock = NULL, effective_to = COALESCE(effective_to, NOW())
                  WHERE company_id = ? AND user_id = ? AND active_lock = 1'
            )->execute([$cid, $user_id]);
        }

    } elseif ($action === 'create') {
        // 4. Create new staff user (never an owner)
        // Check email uniqueness within company
        $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? AND company_id = ? LIMIT 1');
        $dup->execute([$email, $cid]);
        if ($dup->fetch()) {
            throw new \Exception("A user with email '{$email}' already exists.");
        }

        $pdo->prepare(
            'INSERT INTO users (company_id, name, email, password_plain, is_owner, is_active)
             VALUES (?, ?, ?, ?, 0, 1)'
        )->execute([$cid, $name, $email, $password]);
        $user_id = (int)$pdo->lastInsertId();

    } else {
        throw new \Exception('Invalid action.');
    }

    // 5. ROLE ASSIGNMENT — verify role belongs to $cid and is NOT a system role
    $role_chk = $pdo->prepare(
        'SELECT id FROM roles WHERE id = ? AND company_id = ? AND (is_system = 0 OR name = \'Order Booker\') LIMIT 1'
    );
    $role_chk->execute([$role_id, $cid]);
    if (!$role_chk->fetch()) {
        throw new \Exception('Invalid role: role not found, access denied, or system role cannot be assigned here.');
    }

    // 6. Full replace: delete existing, insert new
    $pdo->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$user_id]);
    $pdo->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$user_id, $role_id]);

    audit_event($pdo, $cid, (int)$_SESSION['user_id'], $action === 'create' ? 'user_create' : 'user_update',
        'user', $user_id, null, ['name' => $name, 'email' => $email, 'is_active' => $is_active, 'role_id' => $role_id]);

    $pdo->commit();
    flash($action === 'create' ? 'Staff user created successfully.' : 'Staff user updated successfully.', 'success');

} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Error: ' . $e->getMessage(), 'danger');
}

header('Location: index.php');
exit;