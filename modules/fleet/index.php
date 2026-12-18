<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('fleet');
require_permission('fleet.view');

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();

// Query today's active fleet
$stmt = $pdo->prepare("
    SELECT a.id AS assignment_id, v.id AS vehicle_id, v.registration_no, v.type AS vehicle_type, v.active,
           COALESCE(d.name, '(removed)') AS driver_name, COALESCE(ar.name, '(removed)') AS area_name, COALESCE(rt.name, '(removed)') AS route_name
    FROM delivery_driver_assignments a
    LEFT JOIN vehicles v ON v.id = a.vehicle_id
    LEFT JOIN drivers d ON d.id = a.driver_id
    LEFT JOIN areas ar ON ar.id = a.area_id
    LEFT JOIN routes rt ON rt.id = a.route_id
    WHERE a.company_id = ?
      AND (a.active_lock = 1 OR a.active_lock IS NULL)
      AND CURDATE() >= a.effective_from
      AND (a.effective_to IS NULL OR CURDATE() <= a.effective_to)
      AND a.id = (
          SELECT MAX(sub.id) FROM delivery_driver_assignments sub
          WHERE sub.vehicle_id = a.vehicle_id 
            AND sub.company_id = a.company_id
            AND (sub.active_lock = 1 OR sub.active_lock IS NULL)
            AND CURDATE() >= sub.effective_from
            AND (sub.effective_to IS NULL OR CURDATE() <= sub.effective_to)
      )
    ORDER BY ar.name, v.registration_no
");
$stmt->execute([$cid]);
$active_fleet = $stmt->fetchAll();

// Fetch expense types for the modal
$expense_types = ['Fuel', 'Maintenance', 'Tolls', 'Fines', 'Other'];

$page_title = 'Fleet Dashboard';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-0 text-gray-800"><i class="bi bi-speedometer2 me-2"></i>Fleet Dashboard</h1>
</div>

<div class="card shadow-sm mb-4 bg-white">
    <div class="card-header bg-white border-bottom fw-bold">
        <i class="bi bi-truck me-1"></i> Today's Active Fleet
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-striped mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>Vehicle</th>
                        <th>Driver</th>
                        <th>Area</th>
                        <th>Route</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($active_fleet)): ?>
                        <tr><td colspan="5" class="text-center py-4 text-muted">No active fleet assignments for today.</td></tr>
                    <?php else: ?>
                        <?php foreach ($active_fleet as $fleet): ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($fleet['registration_no'] ?? '') ?></strong> <span class="text-muted ms-1" style="font-size: 0.8em;">(Asn #<?= (int)$fleet['assignment_id'] ?>)</span>
                                    <?php if (isset($fleet['active'])): ?>
                                        <span class="badge bg-<?= $fleet['active'] ? 'success' : 'secondary' ?> ms-1" style="font-size: 0.72rem;">
                                            <?= $fleet['active'] ? 'Active' : 'Inactive' ?>
                                        </span>
                                    <?php endif; ?>
                                    <br><small class="text-muted"><?= htmlspecialchars($fleet['vehicle_type'] ?? '') ?></small>
                                </td>
                                <td><?= htmlspecialchars($fleet['driver_name'] ?? '') ?></td>
                                <td><?= htmlspecialchars($fleet['area_name'] ?? '') ?></td>
                                <td><?= htmlspecialchars($fleet['route_name'] ?? '') ?></td>
                                <td class="text-end">
                                    <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#expenseModal" 
                                        data-vehicle-id="<?= e($fleet['vehicle_id']) ?>" 
                                        data-vehicle-name="<?= htmlspecialchars($fleet['registration_no'] ?? '') ?>">
                                        <i class="bi bi-cash-stack me-1"></i> Log Expense
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Log Expense Modal -->
<div class="modal fade" id="expenseModal" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="expense_save.php">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-cash-stack me-2 text-danger"></i>Log Vehicle Expense</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-dark">
                <input type="hidden" name="vehicle_id" id="modal_vehicle_id">
                
                <div class="mb-3">
                    <label class="form-label">Vehicle</label>
                    <input type="text" class="form-control" id="modal_vehicle_name" readonly>
                </div>
                
                <div class="mb-3">
                    <label class="form-label">Expense Type <span class="text-danger">*</span></label>
                    <select class="form-select" name="expense_type" required>
                        <option value="">-- Select Type --</option>
                        <?php foreach ($expense_types as $type): ?>
                            <option value="<?= htmlspecialchars($type) ?>"><?= htmlspecialchars($type) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="mb-3">
                    <label class="form-label">Amount (PKR) <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control" required>
                </div>

                <div class="mb-3">
                    <label class="form-label">Payment Source <span class="text-danger">*</span></label>
                    <select class="form-select" name="payment_account_id" required>
                        <?php
                        $accs = $pdo->prepare("SELECT id, name, account_code FROM chart_of_accounts WHERE company_id = ? AND type = 'Asset' AND (name LIKE '%Cash%' OR name LIKE '%Bank%') AND is_active = 1 ORDER BY account_code");
                        $accs->execute([$cid]);
                        foreach ($accs->fetchAll() as $acc) {
                            echo '<option value="'.$acc['id'].'">'.htmlspecialchars($acc['name']).' ('.$acc['account_code'].')</option>';
                        }
                        ?>
                    </select>
                </div>
                
                <div class="mb-3">
                    <label class="form-label">Expense Date <span class="text-danger">*</span></label>
                    <input type="date" name="expense_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                </div>
                
                <div class="mb-3">
                    <label class="form-label">Notes</label>
                    <textarea name="notes" class="form-control" rows="2"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger">Save Expense</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var expenseModal = document.getElementById('expenseModal');
    if(expenseModal) {
        expenseModal.addEventListener('show.bs.modal', function (event) {
            var button = event.relatedTarget;
            var vId = button.getAttribute('data-vehicle-id');
            var vName = button.getAttribute('data-vehicle-name');
            
            document.getElementById('modal_vehicle_id').value = vId;
            document.getElementById('modal_vehicle_name').value = vName;
        });
    }
});
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
