<?php
declare(strict_types=1);
/**
 * modules/roles/save.php -- Golden Rule Role Save Handler
 * All role mutations execute inside a single atomic transaction.
 * Strictly scoped to $cid. Owner-only access.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/access_map.php';
require_login();
require_module('roles_permissions');
if (empty($_SESSION['is_owner'])) {
    flash('Access denied. Only company owners can manage roles.', 'danger');
    header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo       = get_pdo();
$cid       = (int)$_SESSION['company_id'];
$role_id   = !empty($_POST['role_id']) ? (int)$_POST['role_id'] : null;
$role_name = trim($_POST['role_name'] ?? '');

if ($role_name === '') {
    flash('Role name is required.', 'danger');
    header('Location: index.php');
    exit;
}

// Sanitise selected permission IDs to integers only
$selected_permissions = array_map('intval',
    array_filter($_POST['permissions'] ?? [], fn($v) => ctype_digit((string)$v))
);

// v13 Step 6: the matrix shows only permissions available to this company (active modules/flags).
// Hidden permissions a role already holds are preserved; submitted ids are limited to visible ones.
$all = $pdo->query('SELECT id, `key`, module_key FROM permissions')->fetchAll(PDO::FETCH_ASSOC);
$visible = [];
$key_of  = [];
foreach ($all as $p) {
    $key_of[(int)$p['id']] = $p['key'];
    if (permission_available((string)$p['key'], $p['module_key'])) {
        $visible[(int)$p['id']] = true;
    }
}
$selected_permissions = array_values(array_unique(array_filter($selected_permissions, fn($id) => isset($visible[$id]))));

$pdo->beginTransaction();
try {
    $old_keys = [];
    $is_new   = empty($role_id);
    if (!$is_new) {
        // UPDATE: verify the role belongs to this company
        $stmt = $pdo->prepare('SELECT id, name, is_system FROM roles WHERE id = ? AND company_id = ? FOR UPDATE');
        $stmt->execute([$role_id, $cid]);
        $role = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$role) {
            throw new \Exception('Role not found or access denied.');
        }
        if (is_owner_role($role)) {
            throw new \Exception('The Owner role always has full access and cannot be edited.');
        }
        $op = $pdo->prepare('SELECT rp.permission_id FROM role_permissions rp WHERE rp.role_id = ?');
        $op->execute([$role_id]);
        $old_ids  = array_map('intval', $op->fetchAll(PDO::FETCH_COLUMN));
        $old_keys = array_values(array_map(fn($id) => $key_of[$id] ?? (string)$id, $old_ids));
        // System roles: allow permission changes but protect name
        if (!(bool)$role['is_system']) {
            $pdo->prepare('UPDATE roles SET name = ? WHERE id = ? AND company_id = ?')
                ->execute([$role_name, $role_id, $cid]);
        }
        // Remove only the VISIBLE permissions that were un-ticked; hidden ones are kept
        $drop = array_values(array_filter($old_ids, fn($id) => isset($visible[$id]) && !in_array($id, $selected_permissions, true)));
        if ($drop) {
            $ph = implode(',', array_fill(0, count($drop), '?'));
            $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission_id IN ($ph)")->execute(array_merge([$role_id], $drop));
        }
    } else {
        if (strcasecmp($role_name, 'Owner') === 0) {
            throw new \Exception('"Owner" is reserved for the built-in Owner role.');
        }
        $ins = $pdo->prepare('INSERT INTO roles (company_id, name, is_system) VALUES (?, ?, 0)');
        $ins->execute([$cid, $role_name]);
        $role_id = (int)$pdo->lastInsertId();
    }

    $ins_perm = $pdo->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)');
    foreach ($selected_permissions as $perm_id) {
        $ins_perm->execute([$role_id, (int)$perm_id]);
    }

    $np = $pdo->prepare('SELECT permission_id FROM role_permissions WHERE role_id = ?');
    $np->execute([$role_id]);
    $new_keys = array_values(array_map(fn($id) => $key_of[(int)$id] ?? (string)$id, $np->fetchAll(PDO::FETCH_COLUMN)));
    sort($old_keys); sort($new_keys);
    audit_event($pdo, $cid, (int)$_SESSION['user_id'], $is_new ? 'role_create' : 'role_update', 'role', (int)$role_id,
        $is_new ? null : ['name' => $role['name'], 'permissions' => $old_keys],
        ['name' => $is_new || !$role['is_system'] ? $role_name : $role['name'], 'permissions' => $new_keys,
         'added' => array_values(array_diff($new_keys, $old_keys)), 'removed' => array_values(array_diff($old_keys, $new_keys))]);

    $pdo->commit();
    flash('Role saved successfully.', 'success');

} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Error saving role: ' . $e->getMessage(), 'danger');
}

header('Location: index.php');
exit;