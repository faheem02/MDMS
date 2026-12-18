<?php
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_permission('fleet.view');
require_module('fleet');

// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_permission_on_post('fleet.manage');
$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

// Handle Assignment Transaction
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'assign') {
    $driver_id = (int)$_POST['driver_id'];
    $vehicle_id = (int)$_POST['vehicle_id'];
    $area_id = (int)$_POST['area_id'];
    $route_id = (int)$_POST['route_id'];

    $eff_from_raw = trim($_POST['effective_from'] ?? '');
    $eff_to_raw   = trim($_POST['effective_to'] ?? '');

    $effective_from = !empty($eff_from_raw) ? date('Y-m-d', strtotime($eff_from_raw)) : date('Y-m-d');
    $effective_to   = !empty($eff_to_raw)   ? date('Y-m-d', strtotime($eff_to_raw))   : null;

    if ($driver_id && $vehicle_id && $area_id && $route_id) {
        try {
            $pdo->beginTransaction();

            // Release any existing lock for this driver
            $stmt = $pdo->prepare("UPDATE delivery_driver_assignments SET effective_to = NOW(), active_lock = NULL WHERE company_id = ? AND driver_id = ? AND active_lock = 1");
            $stmt->execute([$cid, $driver_id]);

            // Release any existing lock for this vehicle
            $stmt = $pdo->prepare("UPDATE delivery_driver_assignments SET effective_to = NOW(), active_lock = NULL WHERE company_id = ? AND vehicle_id = ? AND active_lock = 1");
            $stmt->execute([$cid, $vehicle_id]);

            $closeStmt = $pdo->prepare("
                UPDATE delivery_driver_assignments 
                SET effective_to = ? 
                WHERE company_id = ? 
                  AND (driver_id = ? OR vehicle_id = ?) 
                  AND effective_from < ?
                  AND (effective_to IS NULL OR effective_to > ?)
            ");
            $closeStmt->execute([$effective_from, $cid, $driver_id, $vehicle_id, $effective_from, $effective_from]);

            // Insert new locked assignment
            $stmt = $pdo->prepare("
                INSERT INTO delivery_driver_assignments 
                (company_id, driver_id, vehicle_id, area_id, route_id, active_lock, assigned_by, effective_from, effective_to) 
                VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)
            ");
            $stmt->execute([$cid, $driver_id, $vehicle_id, $area_id, $route_id, $uid, $effective_from, $effective_to]);
            $new_assignment_id = $pdo->lastInsertId();

            // Write to audit_logs
            if (function_exists('audit_log')) {
                audit_log('driver_assigned', "Assigned Driver #{$driver_id} to Vehicle #{$vehicle_id} in Area #{$area_id}");
            } else {
                $details = json_encode(["message" => "Assigned Driver ID $driver_id to Vehicle ID $vehicle_id in Area ID $area_id / Route ID $route_id"]);
                $audit = $pdo->prepare("INSERT INTO audit_logs (company_id, user_id, action, entity_type, entity_id, new_data) VALUES (?, ?, 'assign', 'delivery_driver', ?, ?)");
                $audit->execute([$cid, $uid, $new_assignment_id, $details]);
            }

            $pdo->commit();
            header("Location: assignments.php?success=1");
            exit;
        } catch (Exception $e) {
            $pdo->rollBack();
            $error = "Assignment failed: " . $e->getMessage();
        }
    }
}

// Fetch Dropdown Data
$drivers = $pdo->prepare("SELECT id, name FROM drivers WHERE company_id = ? AND active = 1 ORDER BY name");
$drivers->execute([$cid]);
$drivers = $drivers->fetchAll();

$vehicles = $pdo->prepare("SELECT id, registration_no, type FROM vehicles WHERE company_id = ? AND active = 1 ORDER BY registration_no");
$vehicles->execute([$cid]);
$vehicles = $vehicles->fetchAll();

$areas = $pdo->prepare("SELECT id, name FROM areas WHERE company_id = ? ORDER BY name");
$areas->execute([$cid]);
$areas = $areas->fetchAll();

$routes = $pdo->prepare("SELECT id, name, area_id FROM routes WHERE company_id = ? ORDER BY name");
$routes->execute([$cid]);
$routes = $routes->fetchAll();

// Fetch Active Assignments
$assignments = $pdo->prepare("
    SELECT dda.id, COALESCE(d.name, '(removed)') AS driver_name, COALESCE(v.registration_no, '(removed)') AS registration_no, COALESCE(a.name, '(removed)') AS area_name, COALESCE(r.name, '(removed)') AS route_name, COALESCE(u.name, 'System') AS assigner_name, dda.effective_from 
    FROM delivery_driver_assignments dda
    LEFT JOIN drivers d ON dda.driver_id = d.id
    LEFT JOIN vehicles v ON dda.vehicle_id = v.id
    LEFT JOIN areas a ON dda.area_id = a.id
    LEFT JOIN routes r ON dda.route_id = r.id
    LEFT JOIN users u ON dda.assigned_by = u.id
    WHERE dda.company_id = ? AND dda.active_lock = 1
      AND CURDATE() >= dda.effective_from
      AND (dda.effective_to IS NULL OR CURDATE() <= dda.effective_to)
    ORDER BY dda.effective_from DESC
");
$assignments->execute([$cid]);

$page_title = 'Delivery Driver Assignments';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<main class="content">
    <div class="container-fluid p-0">
        <h1 class="h3 mb-3">Delivery Driver Assignments</h1>
        
        <?php if(isset($error)): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="row">
            <div class="col-md-4">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0">New Assignment</h5></div>
                    <div class="card-body">
                        <form method="POST">
                            <input type="hidden" name="action" value="assign">
                            <div class="mb-3">
                                <label class="form-label">Driver</label>
                                <select name="driver_id" class="form-select" required>
                                    <option value="">Select Driver...</option>
                                    <?php foreach($drivers as $d): ?>
                                        <option value="<?= e($d['id']) ?>"><?= htmlspecialchars($d['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Vehicle</label>
                                <select name="vehicle_id" class="form-select" required>
                                    <option value="">Select Vehicle...</option>
                                    <?php foreach($vehicles as $v): ?>
                                        <option value="<?= e($v['id']) ?>"><?= htmlspecialchars($v['registration_no'] . ' - ' . $v['type']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Area</label>
                                <select name="area_id" id="areaSelect" class="form-select" required>
                                    <option value="">Select Area...</option>
                                    <?php foreach($areas as $a): ?>
                                        <option value="<?= e($a['id']) ?>"><?= htmlspecialchars($a['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Sub-Area / Route</label>
                                <select name="route_id" id="routeSelect" class="form-select" required>
                                    <option value="">Select Route...</option>
                                    <?php foreach($routes as $r): ?>
                                        <option value="<?= e($r['id']) ?>" data-area-id="<?= e($r['area_id']) ?>"><?= htmlspecialchars($r['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Effective From <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" name="effective_from" value="<?= date('Y-m-d') ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Effective To (Optional)</label>
                                <input type="date" class="form-control" name="effective_to">
                                <small class="text-muted">Leave empty for ongoing active assignment.</small>
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Assign Driver to Route</button>
                        </form>
                    </div>
                </div>
            </div>
            
            <div class="col-md-8">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0">Active Field Assignments</h5></div>
                    <div class="card-body">
                        <table class="table table-striped table-hover">
                            <thead>
                                <tr>
                                    <th>Driver</th>
                                    <th>Vehicle</th>
                                    <th>Area / Route</th>
                                    <th>Since</th>
                                    <th>Assigned By</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($a = $assignments->fetch()): ?>
                                <tr>
                                    <td class="fw-bold"><?= htmlspecialchars($a['driver_name']) ?></td>
                                    <td><span class="badge bg-secondary"><?= htmlspecialchars($a['registration_no']) ?></span></td>
                                    <td><?= htmlspecialchars($a['area_name'] . ' / ' . $a['route_name']) ?></td>
                                    <td><?= date('d-m-Y', strtotime($a['effective_from'])) ?></td>
                                    <td class="text-muted small"><?= htmlspecialchars($a['assigner_name']) ?></td>
                                    <td class="text-end">
                                        <a href="assignment_edit.php?id=<?= (int)$a['id'] ?>" class="btn btn-sm btn-outline-primary">
                                            <i class="bi bi-pencil me-1"></i> Edit
                                        </a>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<script>
document.getElementById('areaSelect').addEventListener('change', function() {
    const selectedAreaId = this.value;
    const routeSelect = document.getElementById('routeSelect');
    const options = routeSelect.querySelectorAll('option');

    routeSelect.value = '';
    options.forEach(opt => {
        if (!opt.value) {
            opt.style.display = 'block';
            return;
        }
        if (opt.getAttribute('data-area-id') === selectedAreaId) {
            opt.style.display = 'block';
        } else {
            opt.style.display = 'none';
        }
    });
});
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>

