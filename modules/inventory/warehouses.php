<?php
declare(strict_types=1);
/**
 * modules/inventory/warehouses.php — Warehouse Master Data Management
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/gate_pass_engine.php';   // v13.7 B1
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('inventory.warehouses');
require_module('inventory');
require_permission('inventory.view');

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();

// ── Tier 3 Route Guard ─────────────────────────────────────────────────────
// Multi-Warehouse management is gated behind the warehouse_multi feature flag.
// Redirect before executing any POST handler or DB work so direct URL access
// cannot bypass the Super Admin toggle.
if (empty(feature_flag($cid, 'warehouse_multi'))) {
    flash('Multi-Warehouse management is only available on Tier 3.', 'warning');
    header('Location: ' . BASE_URL . '/modules/inventory/index.php');
    exit;
}

// Keep $multi_wh for template compat (always true past the guard above)
$multi_wh = true;

// v13.6 P3-6: warehouses.manage = create / edit / set default; warehouses.archive = deactivate / reactivate
$can_wh_manage  = user_can('warehouses.manage');
$can_wh_archive = user_can('warehouses.archive');

// ─── SET DEFAULT (atomic: both rows locked in id order) ────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_default'])) {
    require_permission('warehouses.manage');
    try {
        $target = (int)($_POST['id'] ?? 0);
        $uid    = (int)$_SESSION['user_id'];
        $pdo->beginTransaction();
        form_nonce_claim($pdo, $cid);
        $lk = $pdo->prepare('SELECT id, name, is_default, is_active FROM warehouses WHERE company_id = ? AND (is_default = 1 OR id = ?) ORDER BY id ASC FOR UPDATE');
        $lk->execute([$cid, $target]);
        $rows = [];
        $old  = [];
        foreach ($lk->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $wid = (int)$r['id'];
            $rows[$wid] = $r;
            if ((int)$r['is_default'] === 1) {
                $old[] = $wid;
            }
        }
        if (!isset($rows[$target])) {
            throw new RuntimeException('Warehouse not found.');
        }
        if ((int)$rows[$target]['is_active'] !== 1) {
            throw new RuntimeException('Only an active warehouse can be the default.');
        }
        if ($old !== [$target]) {
            $pdo->prepare('UPDATE warehouses SET is_default = 0 WHERE company_id = ? AND is_default = 1 AND id <> ?')->execute([$cid, $target]);
            $pdo->prepare('UPDATE warehouses SET is_default = 1 WHERE id = ? AND company_id = ?')->execute([$target, $cid]);
            audit_event($pdo, $cid, $uid, 'warehouse_set_default', 'warehouse', $target, ['default_ids' => $old], ['default_ids' => [$target]]);
        }
        $pdo->commit();
        flash('"' . $rows[$target]['name'] . '" is now the default warehouse.', 'success');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        flash($e->getMessage(), 'danger');
    }
    header('Location: warehouses.php');
    exit;
}

// ─── POST HANDLER ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_warehouse'])) {
    require_permission('warehouses.manage');

    try {
        $id        = (int)($_POST['id'] ?? 0);
        $name      = trim($_POST['name'] ?? '');
        $address   = trim($_POST['address'] ?? '') ?: null;
        $is_active = !empty($_POST['is_active']) ? 1 : 0;
        $uid       = (int)$_SESSION['user_id'];

        if ($name === '') {
            throw new RuntimeException('Warehouse name cannot be empty.');
        }

        $pdo->beginTransaction();

        // Check for duplicate name inside transaction (locking read avoids stale snapshot)
        $dupStmt = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND name = ? AND id != ? FOR UPDATE');
        $dupStmt->execute([$cid, $name, $id]);
        if ($dupStmt->fetch()) {
            throw new RuntimeException('A warehouse with this name already exists.');
        }

        if ($id > 0) {
            $lockStmt = $pdo->prepare('SELECT id, name, address, is_default, is_active FROM warehouses WHERE id = ? AND company_id = ? FOR UPDATE');
            $lockStmt->execute([$id, $cid]);
            $row = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                throw new RuntimeException('Warehouse not found.');
            }

            if (($_POST['keep_active'] ?? '0') === '1') {   // v13.6: locked checkbox (default WH / no archive right) keeps the current state
                $is_active = (int)$row['is_active'];
            }
            $was_active    = (int)$row['is_active'] === 1;
            $deactivating  = $was_active && $is_active === 0;
            $reactivating  = !$was_active && $is_active === 1;
            if (($deactivating || $reactivating) && !$can_wh_archive) {
                throw new RuntimeException('You do not have permission to archive or reactivate warehouses.');
            }

            if ($deactivating) {
                if ((int)$row['is_default'] === 1) {
                    throw new RuntimeException('The default warehouse cannot be deactivated.');
                }

                // Lock stock levels for this warehouse and reject any non-zero product balance
                $stkStmt = $pdo->prepare('SELECT COUNT(*) FROM stock_levels WHERE company_id = ? AND warehouse_id = ? AND ABS(qty_on_hand) > 0.0001 FOR UPDATE');
                $stkStmt->execute([$cid, $id]);
                if ((int)$stkStmt->fetchColumn() > 0) {
                    throw new RuntimeException('Cannot deactivate "' . $row['name'] . '" while it holds non-zero stock. Transfer or adjust stock to zero first.');
                }

                // Reject if open documents or active route/fleet entities still reference this warehouse
                $refChecks = [
                    ['SELECT COUNT(*) FROM stock_transfers WHERE company_id = ? AND status = \'draft\' AND (from_warehouse_id = ? OR to_warehouse_id = ?)', [$cid, $id, $id], 'draft stock transfers'],
                    ['SELECT COUNT(*) FROM sales_orders WHERE company_id = ? AND warehouse_id = ? AND status IN (\'draft\', \'confirmed\', \'partially_invoiced\')', [$cid, $id], 'open sales orders'],
                    ['SELECT COUNT(*) FROM cycle_counts WHERE company_id = ? AND warehouse_id = ? AND status IN (\'draft\', \'counted\')', [$cid, $id], 'open cycle counts'],
                    ['SELECT COUNT(*) FROM stock_adjustments WHERE company_id = ? AND warehouse_id = ? AND status = \'draft\'', [$cid, $id], 'draft stock adjustments'],
                    ['SELECT COUNT(*) FROM areas WHERE company_id = ? AND warehouse_id = ? AND is_active = 1', [$cid, $id], 'active areas'],
                    ['SELECT COUNT(*) FROM vehicles WHERE company_id = ? AND warehouse_id = ? AND active = 1', [$cid, $id], 'active vehicles'],
                ];
                if (gate_pass_schema_ready($pdo)) {   // v13.7 B1: open gate passes still dispatch from this warehouse
                    $refChecks[] = ['SELECT COUNT(*) FROM gate_passes WHERE company_id = ? AND warehouse_id = ? AND status IN (\'issued\', \'dispatched\')', [$cid, $id], 'open gate passes'];
                }
                foreach ($refChecks as [$sql, $params, $label]) {
                    $chk = $pdo->prepare($sql);
                    $chk->execute($params);
                    if ((int)$chk->fetchColumn() > 0) {
                        throw new RuntimeException('Cannot deactivate "' . $row['name'] . '" while it is linked to ' . $label . '.');
                    }
                }
            }

            $pdo->prepare('UPDATE warehouses SET name = ?, address = ?, is_active = ? WHERE id = ? AND company_id = ?')
                ->execute([$name, $address, $is_active, $id, $cid]);

            $audit_action = $deactivating ? 'warehouse_deactivate' : ($reactivating ? 'warehouse_reactivate' : 'warehouse_update');
            audit_event($pdo, $cid, $uid, $audit_action, 'warehouse', $id,
                ['name' => $row['name'], 'address' => $row['address'], 'is_active' => (int)$row['is_active']],
                ['name' => $name, 'address' => $address, 'is_active' => $is_active]);

            $pdo->commit();
            flash('Warehouse updated successfully.', 'success');

        } else {
            if (!$multi_wh) {
                throw new RuntimeException('Adding multiple warehouses requires the Tier 3 Multi-Warehouse add-on.');
            }

            if ($is_active === 0 && !$can_wh_archive) { $is_active = 1; }   // creating an archived warehouse needs archive rights
            $pdo->prepare('INSERT INTO warehouses (company_id, name, address, is_default, is_active) VALUES (?, ?, ?, 0, ?)')
                ->execute([$cid, $name, $address, $is_active]);
            $new_id = (int)$pdo->lastInsertId();

            audit_event($pdo, $cid, $uid, 'warehouse_create', 'warehouse', $new_id, null,
                ['name' => $name, 'address' => $address, 'is_active' => $is_active]);

            $pdo->commit();
            flash('New warehouse created successfully.', 'success');
        }

        header('Location: warehouses.php');
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e->getMessage(), 'danger');
    }
}

// ─── DATA FETCH ───────────────────────────────────────────────────────────────
$stmt = $pdo->prepare("
    SELECT w.*, 
           (SELECT COUNT(*) FROM stock_levels sl WHERE sl.warehouse_id = w.id AND sl.company_id = w.company_id AND ABS(sl.qty_on_hand) > 0.0001) AS active_products_count
    FROM warehouses w 
    WHERE w.company_id = ? 
    ORDER BY w.is_default DESC, w.id ASC
");
$stmt->execute([$cid]);
$warehouses = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ─── UI LAYOUT ────────────────────────────────────────────────────────────────
$page_title = 'Warehouses';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title"><i class="bi bi-building me-2"></i> Warehouses</h1>
        <p class="text-muted small mb-0">Manage physical locations and distribution centers.</p>
    </div>
    
    <?php if ($can_wh_manage): ?>
        <?php if ($multi_wh): ?>
            <button class="btn btn-primary btn-sm" onclick="openWarehouseModal()">
                <i class="bi bi-plus-lg me-1"></i> Add Warehouse
            </button>
        <?php else: ?>
            <span class="d-inline-block" tabindex="0" data-bs-toggle="tooltip" title="Requires Multi-Warehouse Tier 3 Add-on">
                <button class="btn btn-primary btn-sm" disabled style="pointer-events: none;">
                    <i class="bi bi-plus-lg me-1"></i> Add Warehouse
                </button>
            </span>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">Warehouse Facilities</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>ID</th>
                        <th>Warehouse Name</th>
                        <th>Address</th>
                        <th class="text-center">Active Stocked SKUs</th>
                        <th class="text-center">Status</th>
                        <th class="text-center">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($warehouses as $wh): ?>
                        <tr>
                            <td class="text-muted small">WH-<?= str_pad((string)$wh['id'], 3, '0', STR_PAD_LEFT) ?></td>
                            <td class="fw-semibold">
                                <?= htmlspecialchars($wh['name']) ?>
                                <?php if ($wh['is_default']): ?>
                                    <span class="badge bg-info text-dark ms-2">Default</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-muted small">
                                <?= $wh['address'] ? nl2br(htmlspecialchars($wh['address'])) : '<em class="text-muted">Not specified</em>' ?>
                            </td>
                            <td class="text-center">
                                <span class="badge bg-secondary rounded-pill">
                                    <?= (int)$wh['active_products_count'] ?>
                                </span>
                            </td>
                            <td class="text-center">
                                <?php if ($wh['is_active']): ?>
                                    <span class="badge bg-success">Active</span>
                                <?php else: ?>
                                    <span class="badge bg-danger">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <?php if ($can_wh_manage): ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary"
                                            onclick="openWarehouseModal(<?= htmlspecialchars(json_encode([
                                                'id' => $wh['id'],
                                                'name' => $wh['name'],
                                                'address' => (string)$wh['address'],
                                                'is_active' => $wh['is_active'],
                                                'is_default' => $wh['is_default']
                                            ])) ?>)">
                                        <i class="bi bi-pencil me-1"></i> Edit
                                    </button>
                                    <?php if (!$wh['is_default'] && $wh['is_active']): ?>
                                    <form method="POST" class="d-inline m-0" onsubmit="return confirm('Make this the default warehouse? Returns from archived warehouses and new documents will use it.');">
                                        <input type="hidden" name="set_default" value="1"><input type="hidden" name="id" value="<?= (int)$wh['id'] ?>"><?= form_nonce_field() ?>
                                        <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-star me-1"></i> Set Default</button>
                                    </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php if ($can_wh_manage): ?>
<!-- Warehouse Modal -->
<div class="modal fade" id="warehouseModal" tabindex="-1" aria-labelledby="warehouseModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title fs-6 fw-bold" id="warehouseModalLabel">Warehouse Setup</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="id" id="modal_wh_id" value="0">
                <input type="hidden" name="keep_active" id="modal_wh_keep" value="0">
                <input type="hidden" name="save_warehouse" value="1">
                
                <div class="mb-3">
                    <label class="form-label fw-semibold">Warehouse Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" id="modal_wh_name" class="form-control" required maxlength="100" placeholder="e.g. Main Distribution Center">
                </div>
                
                <div class="mb-3">
                    <label class="form-label fw-semibold">Address / Location</label>
                    <textarea name="address" id="modal_wh_address" class="form-control" rows="3" placeholder="Physical street address..."></textarea>
                </div>
                
                <div class="mb-3 form-check">
                    <input type="checkbox" name="is_active" id="modal_wh_active" class="form-check-input" value="1" checked <?= $can_wh_archive ? '' : 'data-locked="1"' ?>>
                    <label class="form-check-label fw-semibold" for="modal_wh_active">Active Facility</label>
                    <div class="form-text" id="modal_wh_active_help">Inactive warehouses cannot be selected for new transactions.</div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-save me-1"></i> Save Warehouse</button>
            </div>
        </form>
    </div>
</div>

<script>
let whModal;
document.addEventListener('DOMContentLoaded', function() {
    whModal = new bootstrap.Modal(document.getElementById('warehouseModal'));
    
    // Enable tooltips
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'))
    var tooltipList = tooltipTriggerList.map(function (tooltipTriggerEl) {
      return new bootstrap.Tooltip(tooltipTriggerEl)
    });
});

function openWarehouseModal(data = null) {
    const idInput = document.getElementById('modal_wh_id');
    const nameInput = document.getElementById('modal_wh_name');
    const addressInput = document.getElementById('modal_wh_address');
    const activeInput = document.getElementById('modal_wh_active');
    const title = document.getElementById('warehouseModalLabel');
    
    if (data) {
        title.textContent = 'Edit Warehouse';
        idInput.value = data.id;
        nameInput.value = data.name;
        addressInput.value = data.address || '';
        activeInput.checked = parseInt(data.is_active) === 1;
        
        // Prevent deactivating default warehouse via UI (v13.6: keep_active tells the server to keep the state)
        const archLocked = activeInput.dataset.locked === '1';
        document.getElementById('modal_wh_keep').value = (parseInt(data.is_default) === 1 || archLocked) ? '1' : '0';
        if (archLocked && parseInt(data.is_default) !== 1) {
            activeInput.disabled = true;
            document.getElementById('modal_wh_active_help').textContent = 'Archiving or reactivating requires the Archive Warehouses permission.';
        } else if (parseInt(data.is_default) === 1) {
            activeInput.disabled = true;
            document.getElementById('modal_wh_active_help').innerHTML = '<span class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i> The default warehouse must remain active.</span>';
        } else {
            activeInput.disabled = false;
            document.getElementById('modal_wh_active_help').textContent = 'Inactive warehouses cannot be selected for new transactions.';
        }
    } else {
        title.textContent = 'Add New Warehouse';
        idInput.value = '0';
        nameInput.value = '';
        addressInput.value = '';
        activeInput.checked = true;
        activeInput.disabled = false;
        document.getElementById('modal_wh_keep').value = '0';
        document.getElementById('modal_wh_active_help').textContent = 'Inactive warehouses cannot be selected for new transactions.';
    }
    
    whModal.show();
}
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
