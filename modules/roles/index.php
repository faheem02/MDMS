<?php
declare(strict_types=1);
/**
 * modules/roles/index.php -- Role Management UI
 * Strictly scoped to session company_id. Owner-only access.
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
require_permission('roles.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

// Load roles with user counts
$roles_stmt = $pdo->prepare(
    'SELECT r.id, r.name, r.is_system,
            COUNT(DISTINCT ur.user_id) AS user_count
     FROM roles r
     LEFT JOIN user_roles ur ON ur.role_id = r.id
     WHERE r.company_id = ?
     GROUP BY r.id
     ORDER BY r.is_system DESC, r.name'
);
$roles_stmt->execute([$cid]);
$roles = $roles_stmt->fetchAll();

$perms_stmt = $pdo->query('SELECT id, `key`, label, module_key FROM permissions ORDER BY module_key, `key`');
$all_permissions = $perms_stmt->fetchAll();
// v13 Step 6: only permissions for modules / features that are ON for this company
$all_ids = array_map(fn($p) => (int)$p['id'], $all_permissions);
$all_permissions = array_values(array_filter($all_permissions, fn($p) => permission_available((string)$p['key'], $p['module_key'])));
$visible_ids = array_map(fn($p) => (int)$p['id'], $all_permissions);
$can_manage = !empty($_SESSION['is_owner']);   // save.php / delete.php are owner-only

$tier_map = [
    'core'                => 'Sales, Stock & Customers',
    'customers_suppliers' => 'Sales, Stock & Customers',
    'products'            => 'Sales, Stock & Customers',
    'inventory'           => 'Sales, Stock & Customers',
    'sales'               => 'Sales, Stock & Customers',
    'purchases'           => 'Purchases',
    'tax_discount'        => 'Sales, Stock & Customers',
    'roles_permissions'   => 'Sales, Stock & Customers',
    'accounting_basic'    => 'Accounts',
    'procurement'         => 'Purchases',
    'accounting_full'     => 'Accounts',
    'warehouse_multi'     => 'Warehouses, Fleet & Routes',
    'van_sales'           => 'Warehouses, Fleet & Routes',
    'fleet'               => 'Warehouses, Fleet & Routes',
    'areas_routes'        => 'Warehouses, Fleet & Routes'
];

$tiered_perms = [
    'Sales, Stock & Customers'     => [],
    'Purchases'                   => [],
    'Accounts'                    => [],
    'Warehouses, Fleet & Routes'    => [],
    'Other Modules'               => []
];
// v13.7 B1: key-prefix groups for permissions stored under a broad module (gate passes live under inventory)
$perm_group_override = ['gate_passes.' => ['Warehouses, Fleet & Routes', 'gate_pass']];
foreach ($all_permissions as $p) {
    $tier = $tier_map[$p['module_key']] ?? 'Other Modules';
    $bucket = $p['module_key'];
    foreach ($perm_group_override as $prefix => [$grpTier, $grpBucket]) {
        if (str_starts_with((string)$p['key'], $prefix)) {
            $tier = $grpTier;
            $bucket = $grpBucket;
            break;
        }
    }
    $tiered_perms[$tier][$bucket][] = $p;
}

// Load edit role if requested
$edit_role = null;
$edit_role_perms = [];
if (!empty($_GET['edit'])) {
    $er = $pdo->prepare('SELECT id, name, is_system FROM roles WHERE id = ? AND company_id = ? LIMIT 1');
    $er->execute([(int)$_GET['edit'], $cid]);
    $edit_role = $er->fetch() ?: null;
    if ($edit_role) {
        $ep = $pdo->prepare('SELECT permission_id FROM role_permissions WHERE role_id = ?');
        $ep->execute([$edit_role['id']]);
        $edit_role_perms = array_map('intval', $ep->fetchAll(PDO::FETCH_COLUMN));
    }
    if ($edit_role && !$can_manage) {
        $edit_role = null;
    }
}

$page_title = 'Role Management';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header">
    <h1 class="page-title"><i class="bi bi-shield-lock"></i> Role Management</h1>
    <?php if (!$edit_role && $can_manage): ?>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#roleModal" id="addRoleBtn">
        <i class="bi bi-plus-lg me-1"></i>Add Role
    </button>
    <?php endif; ?>
</div>

<div class="table-card mb-4">
    <table class="table mb-0">
        <thead>
            <tr><th>Role Name</th><th class="text-center">Users</th><th class="text-center">Type</th><th></th></tr>
        </thead>
        <tbody>
        <?php if (empty($roles)): ?>
            <tr><td colspan="4" class="text-center py-4 text-muted-sm">No roles yet.</td></tr>
        <?php else: foreach ($roles as $r): ?>
            <tr>
                <td class="fw-600"><?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?></td>
                <td class="text-center"><?= (int)$r['user_count'] ?></td>
                <td class="text-center">
                    <?= $r['is_system'] ? '<span class="badge bg-primary">System</span>' : '<span class="badge bg-secondary">Custom</span>' ?>
                </td>
                <td class="text-end">
                    <?php if ($can_manage && !is_owner_role($r)): ?>
                    <a href="?edit=<?= e($r['id']) ?>" class="btn btn-icon btn-outline-secondary btn-sm" title="Edit Permissions" aria-label="Edit permissions of <?= e($r['name']) ?>"><i class="bi bi-pencil"></i></a>
                    <?php elseif (is_owner_role($r)): ?>
                    <span class="small text-muted">Full access</span>
                    <?php endif; ?>
                    <?php if ($can_manage && !$r['is_system'] && (int)$r['user_count'] === 0): ?>
                    <form method="POST" action="delete.php" class="d-inline m-0" onsubmit="return confirm('Delete this role?')">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <button type="submit" class="btn btn-icon btn-outline-danger btn-sm" title="Delete Role"><i class="bi bi-trash"></i></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php if ($edit_role && is_owner_role($edit_role)): ?>
<div class="alert alert-info" id="ownerRoleNote"><i class="bi bi-shield-check me-1"></i> The <strong>Owner</strong> role always has full access and cannot be edited or deleted, so the owner can never be locked out.</div>
<?php elseif ($edit_role): ?>
<?php $hidden_held = count(array_diff($edit_role_perms, $visible_ids)); ?>
<div class="form-section">
    <div class="form-section-title">
        <i class="bi bi-pencil-square text-primary"></i>
        Editing: <strong><?= htmlspecialchars($edit_role['name'], ENT_QUOTES, 'UTF-8') ?></strong>
        <a href="index.php" class="btn btn-sm btn-outline-secondary ms-3">Cancel</a>
    </div>
    <form method="POST" action="save.php" id="editRoleForm">
        <input type="hidden" name="role_id" value="<?= e($edit_role['id']) ?>">
        <div class="mb-3" style="max-width:400px">
            <label class="form-label">Role Name <span class="text-danger">*</span></label>
            <input type="text" name="role_name" class="form-control" required
                   value="<?= htmlspecialchars($edit_role['name'], ENT_QUOTES, 'UTF-8') ?>"
                   <?= $edit_role['is_system'] ? 'readonly' : '' ?>>
            <?php if ($edit_role['is_system']): ?>
            <div class="form-text text-muted">System role names cannot be changed.</div>
            <?php endif; ?>
        </div>

        <?php if ($hidden_held): ?>
        <div class="alert alert-secondary py-2 small" id="hiddenPermsNote"><?= $hidden_held ?> permission(s) for features that are switched off are kept on this role and come back when those features are switched on.</div>
        <?php endif; ?>
        <div class="mb-3 d-flex flex-wrap gap-2 align-items-center">
            <span class="text-muted-sm me-1">Quick Presets:</span>
            <button type="button" class="btn btn-outline-info btn-sm" id="presetSalesRep"><i class="bi bi-receipt me-1"></i>Sales Rep</button>
            <button type="button" class="btn btn-outline-primary btn-sm fw-bold" id="presetOrderBooker"><i class="bi bi-briefcase me-1"></i> Order Booker</button>
            <button type="button" class="btn btn-outline-success btn-sm" id="presetStoreKeeper"><i class="bi bi-boxes me-1"></i>Store Keeper</button>
            <button type="button" class="btn btn-outline-warning btn-sm" id="presetAccountant"><i class="bi bi-calculator me-1"></i>Accountant</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="presetClear"><i class="bi bi-x-circle me-1"></i>Clear All</button>
        </div>

        <?php foreach ($tiered_perms as $tier_name => $modules): ?>
        <?php if (empty($modules)) { continue; } ?>
        <h5 class="fw-bold text-primary border-bottom pb-2 mt-4 mb-3"><?= htmlspecialchars($tier_name, ENT_QUOTES, 'UTF-8') ?></h5>
        <?php foreach ($modules as $module => $module_perms): ?>
        <div class="card mb-3">
            <div class="card-header py-2 d-flex align-items-center gap-2">
                <strong class="text-capitalize"><?= htmlspecialchars(str_replace('_', ' ', $module), ENT_QUOTES, 'UTF-8') ?></strong>
                <button type="button" class="btn btn-link btn-sm p-0 ms-auto module-toggle-all"
                        data-module="<?= htmlspecialchars($module, ENT_QUOTES, 'UTF-8') ?>">Toggle All</button>
            </div>
            <div class="card-body py-2">
                <div class="row g-2">
                <?php foreach ($module_perms as $p): ?>
                    <div class="col-md-4 col-sm-6">
                        <div class="form-check">
                            <input class="form-check-input perm-checkbox"
                                   type="checkbox" name="permissions[]"
                                   value="<?= e($p['id']) ?>"
                                   id="perm_<?= e($p['id']) ?>"
                                   data-key="<?= htmlspecialchars($p['key'], ENT_QUOTES, 'UTF-8') ?>"
                                   data-module="<?= htmlspecialchars($module, ENT_QUOTES, 'UTF-8') ?>"   <?php /* v13.7: display bucket (Toggle All scope) */ ?>
                                   <?= in_array((int)$p['id'], $edit_role_perms, true) ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="perm_<?= e($p['id']) ?>">
                                <?= htmlspecialchars($p['label'], ENT_QUOTES, 'UTF-8') ?>
                                <span class="text-muted d-block" style="font-size:0.7rem"><?= htmlspecialchars($p['key'], ENT_QUOTES, 'UTF-8') ?></span>
                            </label>
                        </div>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endforeach; ?>

        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary"><i class="bi bi-check-circle me-1"></i>Save Role & Permissions</button>
            <a href="index.php" class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
</div>

<script>
// Fix UI-01: presets use only keys that exist in `permissions` AND are checked by the code
const PRESETS = {
    orderBooker: [
        'customers.view', 'invoices.view', 'invoices.create', 'products.view'
    ],
    salesRep:    ['invoices.create', 'invoices.view', 'customers.view', 'products.view', 'inventory.stock.view', 'payments.create'],
    storeKeeper: ['inventory.view', 'inventory.stock.view', 'inventory.adjust', 'products.view',
                  'purchases.quick_purchase.create', 'purchases.quick_purchase.view'],
    accountant:  [
        'invoices.view', 'purchases.quick_purchase.view', 'purchases.view',
        'customers.view', 'customers.create', 'customers.edit',
        'suppliers.view', 'suppliers.create', 'suppliers.edit',
        'payments.create', 'expenses.create', 'suppliers.payment.create',
        // accounting_basic
        'accounts.view', 'journals.view', 'journals.create', 'reports.pl',
        // accounting_full
        'ap.view', 'ar.view', 'reports.balance_sheet'
    ]
};
function applyPreset(keys) {
    document.querySelectorAll('.perm-checkbox').forEach(cb => { cb.checked = keys.includes(cb.dataset.key); });
}
document.getElementById('presetSalesRep').addEventListener('click',    () => applyPreset(PRESETS.salesRep));
const btnOrderBooker = document.getElementById('presetOrderBooker');
if (btnOrderBooker) {
    btnOrderBooker.addEventListener('click', () => applyPreset(PRESETS.orderBooker));
}
document.getElementById('presetStoreKeeper').addEventListener('click', () => applyPreset(PRESETS.storeKeeper));
document.getElementById('presetAccountant').addEventListener('click',  () => applyPreset(PRESETS.accountant));
document.getElementById('presetClear').addEventListener('click', () => {
    document.querySelectorAll('.perm-checkbox').forEach(cb => cb.checked = false);
});
document.querySelectorAll('.module-toggle-all').forEach(btn => {
    btn.addEventListener('click', () => {
        const mod = btn.dataset.module;
        const boxes = document.querySelectorAll(`.perm-checkbox[data-module="${mod}"]`);
        const allChecked = Array.from(boxes).every(b => b.checked);
        boxes.forEach(b => b.checked = !allChecked);
    });
});
</script>

<?php elseif ($can_manage): ?>
<div class="modal fade" id="roleModal" tabindex="-1" aria-labelledby="roleModalTitle" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="save.php" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="roleModalTitle">New Role</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="role_id" value="">
                <div class="mb-3">
                    <label class="form-label">Role Name <span class="text-danger">*</span></label>
                    <input type="text" name="role_name" class="form-control" required placeholder="e.g. Sales Manager">
                </div>
                <div class="form-text text-muted">You can assign permissions after creating the role.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Create Role</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>