<?php
declare(strict_types=1);
/**
 * modules/users/index.php -- Staff User Management UI
 * Owner-only. Lists all company users with their assigned role.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login();
require_once __DIR__ . '/../../includes/module_gate.php';
require_module('roles_permissions'); // v13: matches the sidebar gate
require_permission('users.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

// ── Fetch all users with their assigned role name ─────────────────────────────
// Non-system, non-owner staff only (owners are managed by super-admin)
$users_stmt = $pdo->prepare(
    'SELECT u.id, u.name, u.email, u.is_active, u.last_login_at,
            r.id AS role_id, r.name AS role_name
     FROM users u
     LEFT JOIN user_roles ur ON ur.user_id = u.id
     LEFT JOIN roles r ON r.id = ur.role_id
     WHERE u.company_id = ? AND u.is_owner = 0
     ORDER BY u.name'
);
$users_stmt->execute([$cid]);
$users = $users_stmt->fetchAll();

// ── Fetch assignable roles (custom, non-system only) ─────────────────────────
$roles_stmt = $pdo->prepare(
    'SELECT id, name FROM roles WHERE company_id = ? AND (is_system = 0 OR name = \'Order Booker\') ORDER BY name'
);
$roles_stmt->execute([$cid]);
$assignable_roles = $roles_stmt->fetchAll();

// ── Load edit user if requested ───────────────────────────────────────────────
$edit_user = null;
if (!empty($_GET['edit'])) {
    $eu = $pdo->prepare(
        'SELECT u.id, u.name, u.email, u.is_active, ur.role_id
         FROM users u
         LEFT JOIN user_roles ur ON ur.user_id = u.id
         WHERE u.id = ? AND u.company_id = ? AND u.is_owner = 0 LIMIT 1'
    );
    $eu->execute([(int)$_GET['edit'], $cid]);
    $edit_user = $eu->fetch() ?: null;
}

$page_title = 'Staff Management';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header">
    <h1 class="page-title"><i class="bi bi-people-fill"></i> Staff Management</h1>
    <?php if (!$edit_user): ?>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#userModal">
        <i class="bi bi-plus-lg me-1"></i>Add Staff
    </button>
    <?php endif; ?>
</div>

<!-- ── User Listing ── -->
<div class="table-card mb-4">
    <table class="table mb-0">
        <thead>
            <tr>
                <th>Name</th>
                <th>Email</th>
                <th>Assigned Role</th>
                <th class="text-center">Status</th>
                <th>Last Login</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($users)): ?>
            <tr><td colspan="6" class="text-center py-4 text-muted-sm">No staff users yet.</td></tr>
        <?php else: foreach ($users as $u): ?>
            <tr>
                <td class="fw-600"><?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?></td>
                <td class="text-muted-sm"><?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?></td>
                <td>
                    <?php if ($u['role_name']): ?>
                        <span class="badge bg-secondary"><?= htmlspecialchars($u['role_name'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?php else: ?>
                        <span class="text-muted-sm">— No Role —</span>
                    <?php endif; ?>
                </td>
                <td class="text-center">
                    <?= $u['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?>
                </td>
                <td class="text-muted-sm">
                    <?= $u['last_login_at'] ? date('d M Y, H:i', strtotime($u['last_login_at'])) : '—' ?>
                </td>
                <td class="text-end">
                    <a href="?edit=<?= e($u['id']) ?>" class="btn btn-icon btn-outline-secondary btn-sm" title="Edit User">
                        <i class="bi bi-pencil"></i>
                    </a>
                </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php if ($edit_user): ?>
<!-- ── Inline Edit Form ── -->
<div class="form-section">
    <div class="form-section-title">
        <i class="bi bi-pencil-square text-primary"></i>
        Editing: <strong><?= htmlspecialchars($edit_user['name'], ENT_QUOTES, 'UTF-8') ?></strong>
        <a href="index.php" class="btn btn-sm btn-outline-secondary ms-3">Cancel</a>
    </div>
    <form method="POST" action="save.php">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="user_id" value="<?= e($edit_user['id']) ?>">
        <div class="row g-3" style="max-width:640px">
            <div class="col-md-6">
                <label class="form-label">Full Name <span class="text-danger">*</span></label>
                <input type="text" name="name" class="form-control" required
                       value="<?= htmlspecialchars($edit_user['name'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label">Email <span class="text-danger">*</span></label>
                <input type="email" name="email" class="form-control" required
                       value="<?= htmlspecialchars($edit_user['email'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label">New Password <span class="text-muted small">(leave blank to keep)</span></label>
                <input type="password" name="password" class="form-control" autocomplete="new-password">
            </div>
            <div class="col-md-6">
                <label class="form-label">Assigned Role <span class="text-danger">*</span></label>
                <select name="role_id" class="form-select" required>
                    <option value="">— Select Role —</option>
                    <?php foreach ($assignable_roles as $role): ?>
                    <option value="<?= e($role['id']) ?>"
                        <?= (int)$edit_user['role_id'] === (int)$role['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($role['name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="is_active" value="1"
                           <?= $edit_user['is_active'] ? 'checked' : '' ?>>
                    <label class="form-check-label">Active</label>
                </div>
            </div>
        </div>
        <div class="mt-3 d-flex gap-2">
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-check-circle me-1"></i>Save Changes
            </button>
            <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
</div>

<?php else: ?>
<!-- ── Add User Modal ── -->
<div class="modal fade" id="userModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="save.php" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold">Add Staff User</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="create">
                <div class="mb-3">
                    <label class="form-label">Full Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Email <span class="text-danger">*</span></label>
                    <input type="email" name="email" class="form-control" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Password <span class="text-danger">*</span></label>
                    <input type="password" name="password" class="form-control" required autocomplete="new-password">
                </div>
                <div class="mb-3">
                    <label class="form-label">Assign Role <span class="text-danger">*</span></label>
                    <select name="role_id" class="form-select" required>
                        <option value="">— Select Role —</option>
                        <?php foreach ($assignable_roles as $role): ?>
                        <option value="<?= e($role['id']) ?>"><?= htmlspecialchars($role['name'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Create Staff User</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>