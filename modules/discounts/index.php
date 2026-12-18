<?php
/**
 * modules/discounts/index.php — Discount Profile list + modal create/edit
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products'); require_module('tax_discount'); /* v13: matches sidebar */ require_permission('tax_profiles.view');

$pdo = get_pdo();
$cid = (int) $_SESSION['company_id'];

$profiles = $pdo->prepare('SELECT * FROM discount_profiles WHERE company_id = ? ORDER BY side, name');
$profiles->execute([$cid]);
$rows = $profiles->fetchAll();

$edit = null;
if (!empty($_GET['edit'])) {
    $es = $pdo->prepare('SELECT * FROM discount_profiles WHERE id = ? AND company_id = ? LIMIT 1');
    $es->execute([(int)$_GET['edit'], $cid]);
    $edit = $es->fetch() ?: null;
}

$page_title = 'Discount Profiles';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <h1 class="page-title"><i class="bi bi-tag"></i> Discount Profiles</h1>
    <?php if (user_can('tax_profiles.create')): ?>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#discModal">
        <i class="bi bi-plus-lg me-1"></i>Add Discount Profile
    </button>
    <?php endif; ?>
</div>

<div class="table-card">
    <table class="table mb-0">
        <thead>
            <tr><th>Name</th><th>Side</th><th class="text-end">Standard Disc%</th><th class="text-end">Extra Disc%</th><th>Default</th><th>Status</th><th></th></tr>
        </thead>
        <tbody>
        <?php if (empty($rows)): ?>
            <tr><td colspan="7" class="text-center py-4 text-muted-sm">No discount profiles yet.</td></tr>
        <?php else: foreach ($rows as $r): ?>
        <tr>
            <td class="fw-600"><?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><span class="badge <?= $r['side']==='sale' ? 'bg-info' : 'bg-secondary' ?>"><?= e(ucfirst((string)$r['side'])) ?></span></td>
            <td class="text-end"><?= e($r['standard_discount_percent']) ?>%</td>
            <td class="text-end"><?= e($r['extra_discount_percent']) ?>%</td>
            <td><?= $r['is_default'] ? '<i class="bi bi-check-circle-fill text-success"></i>' : '' ?></td>
            <td><?= $r['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?></td>
            <td class="text-end">
                <?php if (user_can('tax_profiles.create')): ?>
                <a href="?edit=<?= e($r['id']) ?>" class="btn btn-icon btn-outline-secondary btn-sm"><i class="bi bi-pencil"></i></a>
                <form method="POST" action="save.php" class="d-inline" onsubmit="return confirm('Delete?')">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= e($r['id']) ?>">
                    <button class="btn btn-icon btn-outline-danger btn-sm"><i class="bi bi-trash"></i></button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<!-- Modal -->
<div class="modal fade" id="discModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="save.php" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><?= $edit ? 'Edit' : 'New' ?> Discount Profile</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="<?= $edit ? 'update' : 'create' ?>">
                <?php if ($edit): ?><input type="hidden" name="id" value="<?= e($edit['id']) ?>"><?php endif; ?>
                <div class="mb-3">
                    <label class="form-label">Profile Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" required
                           value="<?= htmlspecialchars($edit['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Side</label>
                    <select name="side" class="form-select">
                        <option value="sale"     <?= ($edit['side'] ?? '') === 'sale'     ? 'selected' : '' ?>>Sale</option>
                        <option value="purchase" <?= ($edit['side'] ?? '') === 'purchase' ? 'selected' : '' ?>>Purchase</option>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label">Standard Discount %</label>
                        <input type="number" name="standard_discount_percent" class="form-control" step="0.01" min="0" max="100"
                               value="<?= $edit['standard_discount_percent'] ?? 0 ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label">Extra Discount %</label>
                        <input type="number" name="extra_discount_percent" class="form-control" step="0.01" min="0" max="100"
                               value="<?= $edit['extra_discount_percent'] ?? 0 ?>">
                    </div>
                </div>
                <div class="d-flex gap-4">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="is_default" value="1"
                               <?= !empty($edit['is_default']) ? 'checked' : '' ?>>
                        <label class="form-check-label">Set as Default</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="is_active" value="1"
                               <?= !isset($edit) || !empty($edit['is_active']) ? 'checked' : '' ?>>
                        <label class="form-check-label">Active</label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<?php if ($edit): ?>
<script>document.addEventListener('DOMContentLoaded',function(){new bootstrap.Modal(document.getElementById('discModal')).show();});</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
