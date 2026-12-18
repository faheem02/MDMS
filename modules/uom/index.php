<?php
/**
 * modules/uom/index.php — Units of Measure management
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products'); require_permission('uom.view'); // v13 Step 6: same as the sidebar link

$pdo = get_pdo(); $cid = (int)$_SESSION['company_id'];

// Handle quick save
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('products.create');
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        $name  = trim($_POST['name'] ?? '');
        $abbr  = trim($_POST['abbreviation'] ?? '');
        $base  = !empty($_POST['is_base']) ? 1 : 0;
        if ($name && $abbr) {
            $pdo->prepare('INSERT INTO units_of_measure (company_id,name,abbreviation,is_base,is_active) VALUES (?,?,?,?,1)')
                ->execute([$cid,$name,$abbr,$base]);
            flash('UoM created.');
        }
    } elseif ($action === 'delete') {
        // Referenced master data is archived, never hard-deleted (REF-02 pattern)
        $__res = delete_or_archive($pdo, 'units_of_measure', (int)($_POST['id'] ?? 0), $cid, [['products','base_uom_id'],['product_uom_conversions','from_uom_id'],['product_uom_conversions','to_uom_id'],['invoice_items','uom_id'],['invoice_items','bonus_uom_id'],['quotation_items','uom_id'],['quotation_items','bonus_uom_id'],['sales_order_items','uom_id'],['sales_order_items','bonus_uom_id']]);
        flash($__res === 'archived' ? 'Unit of measure is in use, so it was archived (set inactive) instead of deleted.'
            : ($__res === 'deleted' ? 'Unit of measure deleted.' : 'Unit of measure not found.'), 'warning');
    }
    header('Location: index.php'); exit;
}

$uoms = $pdo->prepare('SELECT * FROM units_of_measure WHERE company_id=? ORDER BY is_base DESC, name');
$uoms->execute([$cid]); $rows = $uoms->fetchAll();

$page_title = 'Units of Measure';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header">
    <h1 class="page-title"><i class="bi bi-rulers"></i> Units of Measure</h1>
</div>
<div class="row g-3">
    <div class="col-lg-8">
        <div class="table-card">
            <table class="table mb-0">
                <thead><tr><th>Name</th><th>Abbreviation</th><th>Base Unit</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php if (empty($rows)): ?>
                <tr><td colspan="5" class="text-center py-4 text-muted-sm">No units yet.</td></tr>
                <?php else: foreach ($rows as $u): ?>
                <tr>
                    <td class="fw-600"><?= htmlspecialchars($u['name'], ENT_QUOTES,'UTF-8') ?></td>
                    <td class="font-monospace text-muted-sm"><?= htmlspecialchars($u['abbreviation'], ENT_QUOTES,'UTF-8') ?></td>
                    <td><?= $u['is_base'] ? '<i class="bi bi-check-circle-fill text-primary"></i> Base' : '' ?></td>
                    <td><?= $u['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?></td>
                    <td class="text-end">
                        <?php if (user_can('products.create')): ?>
                        <form method="POST" class="d-inline" onsubmit="return confirm('Delete this UoM?')">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= e($u['id']) ?>">
                            <button class="btn btn-icon btn-outline-danger btn-sm"><i class="bi bi-trash"></i></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if (user_can('products.create')): ?>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header fw-600">Add Unit</div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="action" value="create">
                    <div class="mb-3">
                        <label class="form-label">Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required placeholder="e.g. Carton">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Abbreviation <span class="text-danger">*</span></label>
                        <input type="text" name="abbreviation" class="form-control" required placeholder="e.g. Ctn">
                    </div>
                    <div class="form-check mb-4">
                        <input class="form-check-input" type="checkbox" name="is_base" value="1">
                        <label class="form-check-label">Mark as base unit</label>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Add Unit</button>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
