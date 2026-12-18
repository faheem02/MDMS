<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('fleet');

// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_permission('fleet.view');
require_permission_on_post('fleet.manage');
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$pdo = get_pdo();

$id = (int)($_GET['id'] ?? 0);

// Fetch existing assignment
$stmt = $pdo->prepare("SELECT * FROM delivery_driver_assignments WHERE id = ? AND company_id = ?");
$stmt->execute([$id, $cid]);
$assignment = $stmt->fetch();

if (!$assignment) {
    flash("Assignment not found.", "danger");
    header("Location: assignments.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $driver_id = (int)$_POST['driver_id'];
    $vehicle_id = (int)$_POST['vehicle_id'];
    $area_id = (int)$_POST['area_id'];
    $route_id = (int)$_POST['route_id'];

    $eff_from_raw = trim($_POST['effective_from'] ?? '');
    $eff_to_raw   = trim($_POST['effective_to'] ?? '');

    $effective_from = !empty($eff_from_raw) ? date('Y-m-d', strtotime($eff_from_raw)) : date('Y-m-d');
    $effective_to   = !empty($eff_to_raw)   ? date('Y-m-d', strtotime($eff_to_raw))   : null;

    if ($effective_to && strtotime($effective_to) < strtotime($effective_from)) {
        flash("Effective To cannot be earlier than Effective From.", "danger");
    } elseif ($driver_id && $vehicle_id && $area_id && $route_id) {
        try {
            $pdo->beginTransaction();

            $upd = $pdo->prepare("
                UPDATE delivery_driver_assignments 
                SET driver_id = ?, vehicle_id = ?, area_id = ?, route_id = ?, effective_from = ?, effective_to = ?
                WHERE id = ? AND company_id = ?
            ");
            $upd->execute([$driver_id, $vehicle_id, $area_id, $route_id, $effective_from, $effective_to, $id, $cid]);

            if (function_exists('audit_log')) {
                audit_log('driver_assignment_edited', "Edited Assignment #{$id}: Driver #{$driver_id}, Vehicle #{$vehicle_id}, Area #{$area_id}");
            } else {
                $details = json_encode(["message" => "Edited Assignment ID $id"]);
                $audit = $pdo->prepare("INSERT INTO audit_logs (company_id, user_id, action, entity_type, entity_id, new_data) VALUES (?, ?, 'edit_assign', 'delivery_driver', ?, ?)");
                $audit->execute([$cid, $uid, $id, $details]);
            }

            $pdo->commit();
            flash("Assignment updated successfully.", "success");
            header("Location: assignments.php");
            exit;
        } catch (Exception $e) {
            $pdo->rollBack();
            flash("Failed to update assignment: " . $e->getMessage(), "danger");
        }
    } else {
        flash("Please fill in all required fields.", "danger");
    }
}

// Fetch Dropdowns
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

$page_title = 'Edit Driver Assignment';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<main class="content">
    <div class="container-fluid p-0">
        <h1 class="h3 mb-3">Edit Driver Assignment #<?= e($id) ?></h1>

        <div class="card">
            <div class="card-body">
                <form method="POST">
                    <div class="mb-3">
                        <label class="form-label">Driver</label>
                        <select name="driver_id" class="form-select" required>
                            <?php foreach($drivers as $d): ?>
                                <option value="<?= e($d['id']) ?>" <?= $d['id'] == $assignment['driver_id'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Vehicle</label>
                        <select name="vehicle_id" class="form-select" required>
                            <?php foreach($vehicles as $v): ?>
                                <option value="<?= e($v['id']) ?>" <?= $v['id'] == $assignment['vehicle_id'] ? 'selected' : '' ?>><?= htmlspecialchars($v['registration_no'] . ' - ' . $v['type']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Area</label>
                        <select name="area_id" id="areaSelect" class="form-select" required>
                            <?php foreach($areas as $a): ?>
                                <option value="<?= e($a['id']) ?>" <?= $a['id'] == $assignment['area_id'] ? 'selected' : '' ?>><?= htmlspecialchars($a['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Sub-Area / Route</label>
                        <select name="route_id" id="routeSelect" class="form-select" required>
                            <?php foreach($routes as $r): ?>
                                <option value="<?= e($r['id']) ?>" data-area-id="<?= e($r['area_id']) ?>" <?= $r['id'] == $assignment['route_id'] ? 'selected' : '' ?>><?= htmlspecialchars($r['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Effective From <span class="text-danger">*</span></label>
                        <input type="date" class="form-control" name="effective_from" value="<?= date('Y-m-d', strtotime($assignment['effective_from'])) ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Effective To (Optional)</label>
                        <input type="date" class="form-control" name="effective_to" value="<?= $assignment['effective_to'] ? date('Y-m-d', strtotime($assignment['effective_to'])) : '' ?>">
                    </div>
                    <div class="d-flex justify-content-end gap-2 mt-4">
                        <a href="assignments.php" class="btn btn-secondary">Cancel</a>
                        <button type="submit" class="btn btn-primary">Save Changes</button>
                    </div>
                </form>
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
        if (!opt.value) return;
        opt.style.display = (opt.getAttribute('data-area-id') === selectedAreaId) ? 'block' : 'none';
    });
});
// Trigger once on load to respect pre-selected area
document.getElementById('areaSelect').dispatchEvent(new Event('change'));
// Then re-select the existing route manually since we just cleared it
document.getElementById('routeSelect').value = "<?= e($assignment['route_id']) ?>";
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
