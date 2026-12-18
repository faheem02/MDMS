<?php
/**
 * modules/categories/index.php — Category list + modal create/edit
 * Supports parent/child hierarchy (one level deep in the list view).
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products'); require_permission('categories.view'); // v13 Step 6: same permission as the sidebar link

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

// All categories, parents first
$cats = $pdo->prepare(
    'SELECT c.*, p.name AS parent_name
     FROM categories c
     LEFT JOIN categories p ON p.id = c.parent_id
     WHERE c.company_id = ?
     ORDER BY COALESCE(c.parent_id,c.id), c.sort_order, c.name'
);
$cats->execute([$cid]);
$rows = $cats->fetchAll();

// Parent categories for the dropdown (only top-level)
$parents = $pdo->prepare('SELECT id, name FROM categories WHERE company_id = ? AND parent_id IS NULL ORDER BY name');
$parents->execute([$cid]);
$parent_opts = $parents->fetchAll();

$edit = null;
if (!empty($_GET['edit'])) {
    $es = $pdo->prepare('SELECT * FROM categories WHERE id=? AND company_id=? LIMIT 1');
    $es->execute([(int)$_GET['edit'], $cid]);
    $edit = $es->fetch() ?: null;
}

$page_title = 'Categories';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header">
    <h1 class="page-title"><i class="bi bi-tags"></i> Categories</h1>
    <?php if (user_can('products.create')): ?>
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#catModal">
        <i class="bi bi-plus-lg me-1"></i>Add Category
    </button>
    <?php endif; ?>
</div>
<div class="table-card">
    <table class="table mb-0">
        <thead><tr><th>Name</th><th>Parent</th><th>Description</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php if (empty($rows)): ?>
        <tr><td colspan="5" class="text-center py-4 text-muted-sm">No categories yet.</td></tr>
        <?php else: foreach ($rows as $r): ?>
        <tr>
            <td class="fw-600">
                <?= $r['parent_id'] ? '<span class="ms-3 text-muted-sm">└ </span>' : '' ?>
                <?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="text-muted-sm"><?= htmlspecialchars($r['parent_name'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
            <td class="text-muted-sm text-truncate-2"><?= htmlspecialchars($r['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= $r['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?></td>
            <td class="text-end">
                <?php if (user_can('products.create')): ?>
                <a href="?edit=<?= e($r['id']) ?>" class="btn btn-icon btn-outline-secondary btn-sm"><i class="bi bi-pencil"></i></a>
                <form method="POST" action="save.php" class="d-inline" onsubmit="return confirm('Delete category?')">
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

<div class="modal fade" id="catModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="save.php" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><?= $edit ? 'Edit' : 'New' ?> Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="<?= $edit ? 'update' : 'create' ?>">
                <?php if ($edit): ?><input type="hidden" name="id" value="<?= e($edit['id']) ?>"><?php endif; ?>
                <div class="mb-3">
                    <label class="form-label">Category Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" required
                           value="<?= htmlspecialchars($edit['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Parent Category <small class="text-muted">(leave blank for top-level)</small></label>
                    <select name="parent_id" class="form-select">
                        <option value="">— Top Level —</option>
                        <?php foreach ($parent_opts as $po): ?>
                        <option value="<?= e($po['id']) ?>" <?= ($edit['parent_id'] ?? null) == $po['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($po['name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Description</label>
                    <textarea name="description" class="form-control" rows="2"><?= htmlspecialchars($edit['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="is_active" value="1"
                           <?= !isset($edit) || !empty($edit['is_active']) ? 'checked' : '' ?>>
                    <label class="form-check-label">Active</label>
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
<script>document.addEventListener('DOMContentLoaded',function(){new bootstrap.Modal(document.getElementById('catModal')).show();});</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
