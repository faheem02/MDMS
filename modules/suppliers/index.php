<?php
/**
 * modules/suppliers/index.php — Supplier directory with full CRUD, View modal, Ledger link & safe balances
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/access_map.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_once __DIR__ . '/../../includes/ledger_reports.php';

require_login();
require_module('customers_suppliers');
require_permission('suppliers.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$has_territories = module_active('areas_routes') && feature_flag($cid, 'territory_tagging');
$can_ledger      = can_access('suppliers.statement');
$can_create      = user_can('suppliers.create');
$can_edit        = user_can('suppliers.edit');
$can_delete      = user_can('suppliers.delete');
$show_inactive   = !empty($_GET['show_inactive']);

$bookerAssignment = get_active_booker_assignment($uid, $cid);

$whereSql = 's.company_id = ?' . ($show_inactive ? '' : ' AND s.is_active = 1');
$sups = $pdo->prepare(
    "SELECT s.*, a.name AS area_name, r.name AS route_name
       FROM suppliers s
       LEFT JOIN areas a ON a.id = s.area_id AND a.company_id = s.company_id
       LEFT JOIN routes r ON r.id = s.route_id AND r.company_id = s.company_id
      WHERE {$whereSql}
      ORDER BY s.is_active DESC, s.name ASC"
);
$sups->execute([$cid]);
$rows = $sups->fetchAll(PDO::FETCH_ASSOC);

$edit = null;
if (!empty($_GET['edit']) && $can_edit) {
    $es = $pdo->prepare('SELECT * FROM suppliers WHERE id = ? AND company_id = ? LIMIT 1');
    $es->execute([(int)$_GET['edit'], $cid]);
    $edit = $es->fetch(PDO::FETCH_ASSOC) ?: null;
}

$areaList   = [];
$editRoutes = [];
$preload_route_id = null;
if ($has_territories) {
    $aStmt = $pdo->prepare('SELECT id, name FROM areas WHERE company_id = ? AND is_active = 1 ORDER BY name');
    $aStmt->execute([$cid]);
    $areaList = $aStmt->fetchAll(PDO::FETCH_ASSOC);

    $preload_area_id = null;
    if (!empty($bookerAssignment)) {
        $preload_area_id  = $bookerAssignment['area_id'];
        $preload_route_id = $bookerAssignment['route_id'];
    } elseif (!empty($edit['area_id'])) {
        $preload_area_id  = $edit['area_id'];
        $preload_route_id = $edit['route_id'] ?? null;
    }

    if (!empty($preload_area_id)) {
        $rStmt = $pdo->prepare('SELECT id, name FROM routes WHERE area_id = ? AND company_id = ? AND is_active = 1 ORDER BY name ASC');
        $rStmt->execute([(int)$preload_area_id, $cid]);
        $editRoutes = $rStmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$page_title = 'Suppliers';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header">
    <h1 class="page-title"><i class="bi bi-truck"></i> Suppliers</h1>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <a href="index.php<?= $show_inactive ? '' : '?show_inactive=1' ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-<?= $show_inactive ? 'eye-slash' : 'archive' ?> me-1"></i><?= $show_inactive ? 'Hide Inactive' : 'Show Inactive' ?>
        </a>
        <?php if ($can_create): ?>
        <button type="button" class="btn btn-primary btn-sm" id="addSupplierBtn">
            <i class="bi bi-plus-lg me-1"></i>Add Supplier
        </button>
        <?php endif; ?>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Phone</th>
                        <th class="text-end">Balance</th>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                <tr>
                    <td colspan="6" class="text-center py-4 text-muted-sm">
                        <?= $show_inactive ? 'No suppliers found.' : 'No active suppliers yet.' ?>
                    </td>
                </tr>
                <?php else: foreach ($rows as $s):
                    $bal     = round((float)$s['balance'], 2);
                    $balTxt  = party_balance_label($bal, 'supplier', false);
                    $balFull = party_balance_label($bal, 'supplier', true);
                    $obTxt   = party_balance_label((float)$s['opening_balance'], 'supplier', false);
                ?>
                <tr class="<?= empty($s['is_active']) ? 'opacity-75' : '' ?>">
                    <td class="fw-600">
                        <?php if ($can_ledger): ?>
                            <a href="statement.php?supplier_id=<?= (int)$s['id'] ?>" class="text-decoration-none">
                                <?= htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') ?>
                            </a>
                        <?php else: ?>
                            <?= htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </td>
                    <td class="text-muted-sm"><?= htmlspecialchars($s['email'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="text-muted-sm"><?= htmlspecialchars($s['phone'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="text-end text-nowrap fw-600">
                        <?php if ($bal > 0.004): ?>
                            <span class="text-danger"><?= e($balTxt) ?></span>
                            <span class="badge bg-danger-subtle text-danger ms-1">Payable</span>
                        <?php elseif ($bal < -0.004): ?>
                            <span class="text-success"><?= e($balTxt) ?></span>
                            <span class="badge bg-success-subtle text-success ms-1">Advance</span>
                        <?php else: ?>
                            <span class="text-muted"><?= e($balTxt) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= !empty($s['is_active']) ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?></td>
                    <td class="text-end text-nowrap">
                        <button type="button"
                                class="btn btn-icon btn-outline-secondary btn-sm view-sup-btn"
                                data-id="<?= (int)$s['id'] ?>"
                                data-name="<?= e($s['name']) ?>"
                                data-email="<?= e($s['email'] ?? '—') ?>"
                                data-phone="<?= e($s['phone'] ?? '—') ?>"
                                data-address="<?= e($s['address'] ?? '—') ?>"
                                data-area="<?= e($s['area_name'] ?? 'Unassigned') ?>"
                                data-route="<?= e($s['route_name'] ?? 'Unassigned') ?>"
                                data-ob="<?= e($obTxt) ?>"
                                data-balance="<?= e($balFull) ?>"
                                data-status="<?= !empty($s['is_active']) ? 'Active' : 'Inactive' ?>"
                                title="View Details">
                            <i class="bi bi-eye"></i>
                        </button>
                        <?php if ($can_ledger): ?>
                        <a href="statement.php?supplier_id=<?= (int)$s['id'] ?>" class="btn btn-outline-primary btn-sm" title="View Ledger">
                            <i class="bi bi-journal-text me-1"></i>Ledger
                        </a>
                        <?php endif; ?>
                        <?php if ($can_edit): ?>
                        <a href="?edit=<?= (int)$s['id'] ?><?= $show_inactive ? '&amp;show_inactive=1' : '' ?>" class="btn btn-icon btn-outline-secondary btn-sm" title="Edit">
                            <i class="bi bi-pencil"></i>
                        </a>
                        <?php endif; ?>
                        <?php if (!empty($s['is_active']) && $can_delete): ?>
                        <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Remove or deactivate this supplier?\n\nUnused suppliers with zero balance are deleted; suppliers with history are archived.')">
                            <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                            <button type="submit" class="btn btn-icon btn-outline-danger btn-sm" title="Delete / Deactivate">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                        <?php elseif (empty($s['is_active']) && $can_edit): ?>
                        <form method="POST" action="save.php" class="d-inline" onsubmit="return confirm('Reactivate this supplier?')">
                            <input type="hidden" name="action" value="reactivate">
                            <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                            <button type="submit" class="btn btn-outline-success btn-sm" title="Reactivate">
                                <i class="bi bi-arrow-counterclockwise me-1"></i>Reactivate
                            </button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- View Supplier Modal -->
<div class="modal fade" id="viewSupModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-truck me-2 text-primary"></i><span id="vsName"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <dl class="row mb-0 small">
                    <dt class="col-sm-4 text-muted">Status</dt><dd class="col-sm-8" id="vsStatus"></dd>
                    <dt class="col-sm-4 text-muted">Phone</dt><dd class="col-sm-8" id="vsPhone"></dd>
                    <dt class="col-sm-4 text-muted">Email</dt><dd class="col-sm-8" id="vsEmail"></dd>
                    <dt class="col-sm-4 text-muted">Address</dt><dd class="col-sm-8" id="vsAddress"></dd>
                    <?php if ($has_territories): ?>
                    <dt class="col-sm-4 text-muted">Area / Route</dt><dd class="col-sm-8" id="vsTerritory"></dd>
                    <?php endif; ?>
                    <dt class="col-sm-4 text-muted">Opening Balance</dt><dd class="col-sm-8" id="vsOb"></dd>
                    <dt class="col-sm-4 text-muted">Current Balance</dt><dd class="col-sm-8 fw-bold" id="vsBalance"></dd>
                </dl>
            </div>
            <div class="modal-footer">
                <?php if ($can_ledger): ?>
                <a href="#" id="vsLedgerLink" class="btn btn-primary btn-sm"><i class="bi bi-journal-text me-1"></i>View Ledger</a>
                <?php endif; ?>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Create / Edit Supplier Modal -->
<?php if ($can_create || ($edit && $can_edit)): ?>
<div class="modal fade" id="supModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="save.php" class="modal-content" id="supForm">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="supModalTitle"><?= $edit ? 'Edit' : 'New' ?> Supplier</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="supAction" value="<?= $edit ? 'update' : 'create' ?>">
                <input type="hidden" name="id" id="supId" value="<?= $edit ? (int)$edit['id'] : '' ?>">
                <div class="mb-3">
                    <label class="form-label">Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" id="supName" class="form-control" required value="<?= htmlspecialchars($edit['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label">Email</label>
                        <input type="email" name="email" id="supEmail" class="form-control" value="<?= htmlspecialchars($edit['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label">Phone</label>
                        <input type="text" name="phone" id="supPhone" class="form-control" value="<?= htmlspecialchars($edit['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Address</label>
                    <textarea name="address" id="supAddress" class="form-control" rows="2"><?= htmlspecialchars($edit['address'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <?php if ($has_territories): ?>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label">Area</label>
                        <select name="area_id" id="supp_area_id" class="form-select">
                            <option value="">— None —</option>
                            <?php foreach ($areaList as $a): ?>
                            <option value="<?= e($a['id']) ?>" <?= isset($edit) && $edit['area_id'] == $a['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Route (Sub-Area)</label>
                        <select name="route_id" id="supp_route_id" class="form-select" <?= !empty($bookerAssignment) ? 'disabled' : '' ?>>
                            <option value="">— None / Select Route —</option>
                            <?php foreach ($editRoutes as $r): ?>
                            <option value="<?= e($r['id']) ?>" <?= ($preload_route_id == $r['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <script>
                (function() {
                    const areaEl  = document.getElementById('supp_area_id');
                    const routeEl = document.getElementById('supp_route_id');
                    if (!areaEl || !routeEl) return;
                    function loadRoutes(areaId) {
                        routeEl.innerHTML = '<option value="">Loading...</option>';
                        if (!areaId) { routeEl.innerHTML = '<option value="">— None —</option>'; return; }
                        fetch('<?= BASE_URL ?>/modules/distribution/ajax_get_routes.php?area_id=' + encodeURIComponent(areaId))
                            .then(r => r.json())
                            .then(data => {
                                routeEl.innerHTML = '<option value="">— None —</option>';
                                data.forEach(r => {
                                    const opt = document.createElement('option');
                                    opt.value = r.id; opt.textContent = r.name;
                                    routeEl.appendChild(opt);
                                });
                            });
                    }
                    areaEl.addEventListener('change', () => loadRoutes(areaEl.value));
                })();
                </script>
                <?php endif; ?>
                <div class="mb-3<?= $edit ? ' d-none' : '' ?>" id="supObGroup">
                    <label class="form-label">Opening Balance (Payable)</label>
                    <div class="input-group">
                        <span class="input-group-text">PKR</span>
                        <input type="number" step="0.01" name="opening_balance" id="supOb" class="form-control" value="0.00">
                    </div>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="is_active" id="supActive" value="1" <?= !isset($edit) || !empty($edit['is_active']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="supActive">Active</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.view-sup-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('vsName').textContent = this.dataset.name || '';
            document.getElementById('vsStatus').textContent = this.dataset.status || '';
            document.getElementById('vsPhone').textContent = this.dataset.phone || '—';
            document.getElementById('vsEmail').textContent = this.dataset.email || '—';
            document.getElementById('vsAddress').textContent = this.dataset.address || '—';
            const terr = document.getElementById('vsTerritory');
            if (terr) terr.textContent = (this.dataset.area || 'Unassigned') + ' / ' + (this.dataset.route || 'Unassigned');
            document.getElementById('vsOb').textContent = this.dataset.ob || 'Rs. 0.00';
            document.getElementById('vsBalance').textContent = this.dataset.balance || 'Rs. 0.00';
            const ll = document.getElementById('vsLedgerLink');
            if (ll) ll.href = 'statement.php?supplier_id=' + encodeURIComponent(this.dataset.id || '');
            bootstrap.Modal.getOrCreateInstance(document.getElementById('viewSupModal')).show();
        });
    });

    const addBtn = document.getElementById('addSupplierBtn');
    const modalEl = document.getElementById('supModal');
    if (addBtn && modalEl) {
        addBtn.addEventListener('click', function () {
            document.getElementById('supModalTitle').textContent = 'New Supplier';
            document.getElementById('supAction').value = 'create';
            document.getElementById('supId').value = '';
            document.getElementById('supName').value = '';
            document.getElementById('supEmail').value = '';
            document.getElementById('supPhone').value = '';
            document.getElementById('supAddress').value = '';
            const obGroup = document.getElementById('supObGroup');
            if (obGroup) obGroup.classList.remove('d-none');
            const obInp = document.getElementById('supOb');
            if (obInp) obInp.value = '0.00';
            document.getElementById('supActive').checked = true;
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        });
    }

    <?php if ($edit && $can_edit): ?>
    if (modalEl) bootstrap.Modal.getOrCreateInstance(modalEl).show();
    <?php endif; ?>
});
</script>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
