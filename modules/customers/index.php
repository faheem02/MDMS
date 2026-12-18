<?php
/**
 * modules/customers/index.php — Customer directory with full CRUD, View modal, Ledger link & safe balances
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
require_permission('customers.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$show_cl         = !empty(feature_flag($cid, 'credit_limit_enforcement'));
$has_territories = module_active('areas_routes') && feature_flag($cid, 'territory_tagging');
$can_ledger      = can_access('customers.statement');
$can_create      = user_can('customers.create');
$can_edit        = user_can('customers.edit');
$can_delete      = user_can('customers.delete');
$show_inactive   = !empty($_GET['show_inactive']);

$bookerAssignment = get_active_booker_assignment($uid, $cid);

$whereSql = 'c.company_id = ?';
$params   = [$cid];
if (empty($_SESSION['is_owner']) && $bookerAssignment) {
    $whereSql .= ' AND (c.area_id = ? OR c.created_by_booker_id = ?)';
    $params[] = (int)$bookerAssignment['area_id'];
    $params[] = $uid;
}
if (!$show_inactive) {
    $whereSql .= ' AND c.is_active = 1';
}

$custs = $pdo->prepare(
    "SELECT c.*, a.name AS area_name, r.name AS route_name
       FROM customers c
       LEFT JOIN areas a ON a.id = c.area_id AND a.company_id = c.company_id
       LEFT JOIN routes r ON r.id = c.route_id AND r.company_id = c.company_id
      WHERE {$whereSql}
      ORDER BY c.is_active DESC, c.name ASC"
);
$custs->execute($params);
$rows = $custs->fetchAll(PDO::FETCH_ASSOC);

$edit = null;
if (!empty($_GET['edit']) && $can_edit) {
    $eWhere = 'id = ? AND company_id = ?';
    $eParams = [(int)$_GET['edit'], $cid];
    if (empty($_SESSION['is_owner']) && $bookerAssignment) {
        $eWhere .= ' AND (area_id = ? OR created_by_booker_id = ?)';
        $eParams[] = (int)$bookerAssignment['area_id'];
        $eParams[] = $uid;
    }
    $es = $pdo->prepare("SELECT * FROM customers WHERE {$eWhere} LIMIT 1");
    $es->execute($eParams);
    $edit = $es->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Fetch areas for territory dropdowns (only if feature is active)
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

$page_title = 'Customers';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header">
    <h1 class="page-title"><i class="bi bi-people"></i> Customers</h1>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <a href="index.php<?= $show_inactive ? '' : '?show_inactive=1' ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-<?= $show_inactive ? 'eye-slash' : 'archive' ?> me-1"></i><?= $show_inactive ? 'Hide Inactive' : 'Show Inactive' ?>
        </a>
        <?php if ($can_create): ?>
        <button type="button" class="btn btn-primary btn-sm" id="addCustomerBtn">
            <i class="bi bi-plus-lg me-1"></i>Add Customer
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
                        <?php if ($show_cl): ?><th class="text-end">Credit Limit</th><?php endif; ?>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)): ?>
                <tr>
                    <td colspan="<?= $show_cl ? 7 : 6 ?>" class="text-center py-4 text-muted-sm">
                        <?= $show_inactive ? 'No customers found.' : 'No active customers yet.' ?>
                    </td>
                </tr>
                <?php else: foreach ($rows as $c):
                    $bal = round((float)$c['balance'], 2);
                    $balTxt = party_balance_label($bal, 'customer', false);
                    $balFull = party_balance_label($bal, 'customer', true);
                    $obTxt = party_balance_label((float)$c['opening_balance'], 'customer', false);
                    $clTxt = $c['credit_limit'] === null ? 'No limit set' : ('Rs. ' . number_format((float)$c['credit_limit'], 2));
                ?>
                <tr class="<?= empty($c['is_active']) ? 'opacity-75' : '' ?>">
                    <td class="fw-600">
                        <?php if ($can_ledger): ?>
                            <a href="statement.php?customer_id=<?= (int)$c['id'] ?>" class="text-decoration-none">
                                <?= htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') ?>
                            </a>
                        <?php else: ?>
                            <?= htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </td>
                    <td class="text-muted-sm"><?= htmlspecialchars($c['email'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="text-muted-sm"><?= htmlspecialchars($c['phone'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="text-end text-nowrap fw-600">
                        <?php if ($bal > 0.004): ?>
                            <span class="text-danger"><?= e($balTxt) ?></span>
                            <span class="badge bg-danger-subtle text-danger ms-1">Receivable</span>
                        <?php elseif ($bal < -0.004): ?>
                            <span class="text-success"><?= e($balTxt) ?></span>
                            <span class="badge bg-success-subtle text-success ms-1">Advance</span>
                        <?php else: ?>
                            <span class="text-muted"><?= e($balTxt) ?></span>
                        <?php endif; ?>
                    </td>
                    <?php if ($show_cl): ?>
                    <td class="text-end text-nowrap"><?= $c['credit_limit'] === null ? '<span class="text-muted-sm">Unlimited</span>' : ('PKR ' . number_format((float)$c['credit_limit'], 2)) ?></td>
                    <?php endif; ?>
                    <td><?= !empty($c['is_active']) ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?></td>
                    <td class="text-end text-nowrap">
                        <button type="button"
                                class="btn btn-icon btn-outline-secondary btn-sm view-cust-btn"
                                data-id="<?= (int)$c['id'] ?>"
                                data-name="<?= e($c['name']) ?>"
                                data-email="<?= e($c['email'] ?? '—') ?>"
                                data-phone="<?= e($c['phone'] ?? '—') ?>"
                                data-address="<?= e($c['address'] ?? '—') ?>"
                                data-area="<?= e($c['area_name'] ?? 'Unassigned') ?>"
                                data-route="<?= e($c['route_name'] ?? 'Unassigned') ?>"
                                data-ob="<?= e($obTxt) ?>"
                                data-balance="<?= e($balFull) ?>"
                                data-credit="<?= e($clTxt) ?>"
                                data-status="<?= !empty($c['is_active']) ? 'Active' : 'Inactive' ?>"
                                title="View Details">
                            <i class="bi bi-eye"></i>
                        </button>
                        <?php if ($can_ledger): ?>
                        <a href="statement.php?customer_id=<?= (int)$c['id'] ?>" class="btn btn-outline-primary btn-sm" title="View Ledger">
                            <i class="bi bi-journal-text me-1"></i>Ledger
                        </a>
                        <?php endif; ?>
                        <?php if ($can_edit): ?>
                        <a href="?edit=<?= (int)$c['id'] ?><?= $show_inactive ? '&amp;show_inactive=1' : '' ?>" class="btn btn-icon btn-outline-secondary btn-sm" title="Edit">
                            <i class="bi bi-pencil"></i>
                        </a>
                        <?php endif; ?>
                        <?php if (!empty($c['is_active']) && $can_delete): ?>
                        <form method="POST" action="delete.php" class="d-inline" onsubmit="return confirm('Remove or deactivate this customer?\n\nUnused customers with zero balance are deleted; customers with history are archived.')">
                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <button type="submit" class="btn btn-icon btn-outline-danger btn-sm" title="Delete / Deactivate">
                                <i class="bi bi-trash"></i>
                            </button>
                        </form>
                        <?php elseif (empty($c['is_active']) && $can_edit): ?>
                        <form method="POST" action="save.php" class="d-inline" onsubmit="return confirm('Reactivate this customer?')">
                            <input type="hidden" name="action" value="reactivate">
                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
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

<!-- View Customer Modal -->
<div class="modal fade" id="viewCustModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold"><i class="bi bi-person-badge me-2 text-primary"></i><span id="vcName"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <dl class="row mb-0 small">
                    <dt class="col-sm-4 text-muted">Status</dt><dd class="col-sm-8" id="vcStatus"></dd>
                    <dt class="col-sm-4 text-muted">Phone</dt><dd class="col-sm-8" id="vcPhone"></dd>
                    <dt class="col-sm-4 text-muted">Email</dt><dd class="col-sm-8" id="vcEmail"></dd>
                    <dt class="col-sm-4 text-muted">Address</dt><dd class="col-sm-8" id="vcAddress"></dd>
                    <?php if ($has_territories): ?>
                    <dt class="col-sm-4 text-muted">Area / Route</dt><dd class="col-sm-8" id="vcTerritory"></dd>
                    <?php endif; ?>
                    <dt class="col-sm-4 text-muted">Opening Balance</dt><dd class="col-sm-8" id="vcOb"></dd>
                    <dt class="col-sm-4 text-muted">Current Balance</dt><dd class="col-sm-8 fw-bold" id="vcBalance"></dd>
                    <?php if ($show_cl): ?>
                    <dt class="col-sm-4 text-muted">Credit Limit</dt><dd class="col-sm-8" id="vcCredit"></dd>
                    <?php endif; ?>
                </dl>
            </div>
            <div class="modal-footer">
                <?php if ($can_ledger): ?>
                <a href="#" id="vcLedgerLink" class="btn btn-primary btn-sm"><i class="bi bi-journal-text me-1"></i>View Ledger</a>
                <?php endif; ?>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Create / Edit Customer Modal -->
<?php if ($can_create || ($edit && $can_edit)): ?>
<div class="modal fade" id="custModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" action="save.php" class="modal-content" id="custForm">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="custModalTitle"><?= $edit ? 'Edit' : 'New' ?> Customer</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" id="custAction" value="<?= $edit ? 'update' : 'create' ?>">
                <input type="hidden" name="id" id="custId" value="<?= $edit ? (int)$edit['id'] : '' ?>">
                <div class="mb-3">
                    <label class="form-label">Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" id="custName" class="form-control" required value="<?= htmlspecialchars($edit['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label">Email</label>
                        <input type="email" name="email" id="custEmail" class="form-control" value="<?= htmlspecialchars($edit['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label">Phone</label>
                        <input type="text" name="phone" id="custPhone" class="form-control" value="<?= htmlspecialchars($edit['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label">Address</label>
                    <textarea name="address" id="custAddress" class="form-control" rows="2"><?= htmlspecialchars($edit['address'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                </div>
                <?php if ($has_territories): ?>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label">Area</label>
                        <select name="area_id" id="cust_area_id" class="form-select" <?= $bookerAssignment ? 'disabled' : '' ?>>
                            <option value="">— None —</option>
                            <?php foreach ($areaList as $a): ?>
                            <?php $isSelected = $bookerAssignment ? ($bookerAssignment['area_id'] == $a['id']) : (isset($edit) && $edit['area_id'] == $a['id']); ?>
                            <option value="<?= e($a['id']) ?>" <?= $isSelected ? 'selected' : '' ?>>
                                <?= htmlspecialchars($a['name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Route (Sub-Area)</label>
                        <select name="route_id" id="cust_route_id" class="form-select" <?= !empty($bookerAssignment) ? 'disabled' : '' ?>>
                            <option value="">— None / Select Route —</option>
                            <?php foreach ($editRoutes as $r): ?>
                            <option value="<?= e($r['id']) ?>" <?= ($preload_route_id == $r['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <?php if ($bookerAssignment): ?>
                <div class="mb-3">
                    <small class="text-muted"><i class="bi bi-lock"></i> Locked to your active territory assignment.</small>
                </div>
                <?php endif; ?>
                <script>
                (function() {
                    const areaEl  = document.getElementById('cust_area_id');
                    const routeEl = document.getElementById('cust_route_id');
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
                <div class="mb-3<?= $edit ? ' d-none' : '' ?>" id="custObGroup">
                    <label class="form-label">Opening Balance</label>
                    <div class="input-group">
                        <span class="input-group-text">PKR</span>
                        <input type="number" step="0.01" name="opening_balance" id="custOb" class="form-control" value="0.00">
                    </div>
                </div>
                <?php if ($show_cl): ?>
                <div class="mb-3">
                    <label class="form-label">Credit Limit</label>
                    <div class="input-group">
                        <span class="input-group-text">PKR</span>
                        <input type="number" name="credit_limit" id="custCreditLimit" class="form-control" step="0.01" min="0" value="<?= htmlspecialchars((string)($edit['credit_limit'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Unlimited">
                    </div>
                </div>
                <?php endif; ?>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="is_active" id="custActive" value="1" <?= !isset($edit) || !empty($edit['is_active']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="custActive">Active</label>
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
    document.querySelectorAll('.view-cust-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.getElementById('vcName').textContent = this.dataset.name || '';
            document.getElementById('vcStatus').textContent = this.dataset.status || '';
            document.getElementById('vcPhone').textContent = this.dataset.phone || '—';
            document.getElementById('vcEmail').textContent = this.dataset.email || '—';
            document.getElementById('vcAddress').textContent = this.dataset.address || '—';
            const terr = document.getElementById('vcTerritory');
            if (terr) terr.textContent = (this.dataset.area || 'Unassigned') + ' / ' + (this.dataset.route || 'Unassigned');
            document.getElementById('vcOb').textContent = this.dataset.ob || 'Rs. 0.00';
            document.getElementById('vcBalance').textContent = this.dataset.balance || 'Rs. 0.00';
            const cl = document.getElementById('vcCredit');
            if (cl) cl.textContent = this.dataset.credit || 'No limit set';
            const ll = document.getElementById('vcLedgerLink');
            if (ll) ll.href = 'statement.php?customer_id=' + encodeURIComponent(this.dataset.id || '');
            bootstrap.Modal.getOrCreateInstance(document.getElementById('viewCustModal')).show();
        });
    });

    const addBtn = document.getElementById('addCustomerBtn');
    const modalEl = document.getElementById('custModal');
    if (addBtn && modalEl) {
        addBtn.addEventListener('click', function () {
            document.getElementById('custModalTitle').textContent = 'New Customer';
            document.getElementById('custAction').value = 'create';
            document.getElementById('custId').value = '';
            document.getElementById('custName').value = '';
            document.getElementById('custEmail').value = '';
            document.getElementById('custPhone').value = '';
            document.getElementById('custAddress').value = '';
            const obGroup = document.getElementById('custObGroup');
            if (obGroup) obGroup.classList.remove('d-none');
            const obInp = document.getElementById('custOb');
            if (obInp) obInp.value = '0.00';
            const clInp = document.getElementById('custCreditLimit');
            if (clInp) clInp.value = '';
            document.getElementById('custActive').checked = true;
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        });
    }

    <?php if ($edit && $can_edit): ?>
    if (modalEl) bootstrap.Modal.getOrCreateInstance(modalEl).show();
    <?php endif; ?>
});
</script>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
