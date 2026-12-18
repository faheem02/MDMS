<?php
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('fleet.menu'); // UI-02: same rule as the sidebar link
require_module('fleet');
require_permission('fleet.view');

// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_permission_on_post('fleet.manage');
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$pdo = get_pdo();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $driver_id = (int)($_POST['driver_id'] ?? 0);
    $vehicle_id = (int)($_POST['vehicle_id'] ?? 0);
    $area_id = (int)($_POST['area_id'] ?? 0);
    $route_id = (int)($_POST['route_id'] ?? 0);
    $invoice_ids = $_POST['invoice_ids'] ?? [];

    if ($driver_id <= 0 || $vehicle_id <= 0 || $area_id <= 0 || $route_id <= 0 || empty($invoice_ids)) {
        flash('Missing required fields or no invoices selected.', 'danger');
        header('Location: manifest_builder.php');
        exit;
    }

    try {
        $pdo->beginTransaction();

        // Fix SEC-07: every referenced master record must belong to this tenant and be active
        $own = [
            ['SELECT 1 FROM drivers  WHERE id = ? AND company_id = ? AND active = 1',  [$driver_id, $cid],  'Invalid or inactive driver.'],
            ['SELECT 1 FROM vehicles WHERE id = ? AND company_id = ? AND active = 1',  [$vehicle_id, $cid], 'Invalid or inactive vehicle.'],
            ['SELECT 1 FROM areas    WHERE id = ? AND company_id = ? AND is_active = 1', [$area_id, $cid],  'Invalid or inactive area.'],
            ['SELECT 1 FROM routes   WHERE id = ? AND company_id = ? AND area_id = ? AND is_active = 1', [$route_id, $cid, $area_id], 'Invalid route for the selected area.'],
        ];
        foreach ($own as [$sql, $args, $msg]) {
            $chk = $pdo->prepare($sql);
            $chk->execute($args);
            if (!$chk->fetchColumn()) {
                throw new Exception($msg);
            }
        }
        $invoice_ids = array_values(array_unique(array_map('intval', (array)$invoice_ids)));

        $placeholders = implode(',', array_fill(0, count($invoice_ids), '?'));
        $params = $invoice_ids;
        $params[] = $cid;

        $stmt = $pdo->prepare("SELECT id, balance_due FROM invoices WHERE id IN ($placeholders) AND company_id = ? AND delivery_status = 'pending_delivery' AND status NOT IN ('void', 'draft') ORDER BY id ASC FOR UPDATE"); // WF-02 (v13.7: ascending lock order)
        $stmt->execute($params);
        $locked_invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($locked_invoices) !== count($invoice_ids)) {
            throw new Exception("One or more invoices are no longer available for dispatch. Please refresh and try again.");
        }
        // v13.7 B1: an invoice on a live gate pass is dispatched by hand — never also by manifest
        require_once __DIR__ . '/../../includes/gate_pass_engine.php';
        if (gate_pass_schema_ready($pdo)) {
            foreach (array_column($locked_invoices, 'id') as $lockedId) {
                if ($gpRow = gate_pass_for_invoice($pdo, $cid, (int)$lockedId, GP_LIVE_STATUSES, true)) {
                    throw new Exception('An invoice is already on gate pass ' . $gpRow['gp_number'] . ' (' . $gpRow['status'] . ') and cannot be added to a manifest.');
                }
            }
        }

        $expected_cash_total = array_sum(array_column($locked_invoices, 'balance_due'));
        $manifest_date = date('Y-m-d');

        $manifestStmt = $pdo->prepare("
            INSERT INTO manifests (company_id, driver_id, vehicle_id, area_id, route_id, manifest_date, status, expected_cash_total, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, 'out_for_delivery', ?, ?, NOW())
        ");
        $manifestStmt->execute([$cid, $driver_id, $vehicle_id, $area_id, $route_id, $manifest_date, $expected_cash_total, $uid]);
        $manifest_id = $pdo->lastInsertId();

        $itemStmt = $pdo->prepare("INSERT INTO manifest_items (manifest_id, invoice_id, delivery_status) VALUES (?, ?, 'pending')");
        $invUpdStmt = $pdo->prepare("UPDATE invoices SET delivery_status = 'on_manifest' WHERE id = ? AND company_id = ?");

        foreach ($locked_invoices as $inv) {
            $itemStmt->execute([$manifest_id, $inv['id']]);
            $invUpdStmt->execute([$inv['id'], $cid]);
        }

        $pdo->commit();
        header('Location: manifest_print.php?id=' . $manifest_id);
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('Error creating manifest: ' . $e->getMessage(), 'danger');
        header('Location: manifest_builder.php');
        exit;
    }
}

// Fetch drivers for the dropdown
$driversStmt = $pdo->prepare("SELECT id, name FROM drivers WHERE company_id = ? AND active = 1 ORDER BY name ASC");
$driversStmt->execute([$cid]);
$drivers = $driversStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch vehicles
$vehStmt = $pdo->prepare("SELECT id, registration_no FROM vehicles WHERE company_id = ? AND active = 1 ORDER BY registration_no ASC");
$vehStmt->execute([$cid]);
$vehicles = $vehStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch areas
$areaStmt = $pdo->prepare("SELECT id, name FROM areas WHERE company_id = ? AND is_active = 1 ORDER BY name ASC");
$areaStmt->execute([$cid]);
$areas = $areaStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch routes (linked to tenant areas)
$routeStmt = $pdo->prepare("SELECT r.id, r.name, r.area_id FROM routes r JOIN areas a ON r.area_id = a.id WHERE a.company_id = ? ORDER BY r.name ASC");
$routeStmt->execute([$cid]);
$routes = $routeStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Dispatch Manifest Builder';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 text-gray-800 mb-0">Dispatch Manifest Builder</h1>
    </div>

    <form method="POST" id="manifestForm">
        <div class="card shadow mb-4">
            <div class="card-header py-3">
                <h6 class="m-0 font-weight-bold text-primary">Manifest Details</h6>
            </div>
            <div class="card-body">
                <div class="row gx-3 gy-2 align-items-center">
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Select Driver</label>
                        <select name="driver_id" id="driverSelect" class="form-select form-select-sm" required>
                            <option value="">-- Choose Driver --</option>
                            <?php foreach ($drivers as $d): ?>
                                <option value="<?= e($d['id']) ?>"><?= htmlspecialchars($d['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Select Vehicle</label>
                        <select name="vehicle_id" id="vehicleId" class="form-select form-select-sm" required>
                            <option value="">-- Choose Vehicle --</option>
                            <?php foreach ($vehicles as $v): ?>
                                <option value="<?= e($v['id']) ?>"><?= htmlspecialchars($v['registration_no']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Select Area</label>
                        <select name="area_id" id="areaId" class="form-select form-select-sm" required>
                            <option value="">-- Choose Area --</option>
                            <?php foreach ($areas as $a): ?>
                                <option value="<?= e($a['id']) ?>"><?= htmlspecialchars($a['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small mb-0">Select Route</label>
                        <select name="route_id" id="routeId" class="form-select form-select-sm" required>
                            <option value="">-- Choose Route --</option>
                            <?php foreach ($routes as $r): ?>
                                <option value="<?= e($r['id']) ?>" data-area="<?= e($r['area_id']) ?>"><?= htmlspecialchars($r['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow mb-4">
            <div class="card-header py-3 d-flex justify-content-between align-items-center">
                <h6 class="m-0 font-weight-bold text-primary">Pending Invoices for Route</h6>
                <div id="summaryBanner" class="badge bg-info p-2" style="font-size:0.9rem; display:none;">
                    0 invoices selected | Total Value: PKR 0.00
                </div>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm" id="invoicesTable">
                        <thead class="table-light">
                            <tr>
                                <th style="width: 50px;" class="text-center">Select</th>
                                <th>Invoice #</th>
                                <th>Date</th>
                                <th>Customer</th>
                                <th>Address</th>
                                <th class="text-end">Balance Due</th>
                            </tr>
                        </thead>
                        <tbody id="invoicesBody">
                            <tr><td colspan="6" class="text-center text-muted">Select a driver to load pending invoices.</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="mt-3 text-end">
                    <button type="submit" id="btnSubmit" class="btn btn-success" disabled>Create Manifest</button>
                </div>
            </div>
        </div>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const driverSelect = document.getElementById('driverSelect');
    const vehicleId = document.getElementById('vehicleId');
    const areaId = document.getElementById('areaId');
    const routeId = document.getElementById('routeId');
    const invoicesBody = document.getElementById('invoicesBody');
    const btnSubmit = document.getElementById('btnSubmit');
    const summaryBanner = document.getElementById('summaryBanner');

    function updateSummary() {
        const checkboxes = document.querySelectorAll('.invoice-cb:checked');
        let count = checkboxes.length;
        let total = 0;
        
        checkboxes.forEach(cb => {
            total += parseFloat(cb.dataset.val) || 0;
        });

        if (count > 0) {
            summaryBanner.style.display = 'inline-block';
            summaryBanner.textContent = `${count} invoices selected | Total Value: PKR ${total.toFixed(2)}`;
            btnSubmit.disabled = false;
        } else {
            summaryBanner.style.display = 'none';
            btnSubmit.disabled = true;
        }
    }

    function fetchInvoices(area, route) {
        fetch(`api_get_pending_invoices.php?area_id=${area}&route_id=${route}`)
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    if (data.data.length === 0) {
                        invoicesBody.innerHTML = '<tr><td colspan="6" class="text-center text-muted">No pending invoices for this route.</td></tr>';
                    } else {
                        let html = '';
                        data.data.forEach(inv => {
                            html += `
                                <tr>
                                    <td class="text-center">
                                        <input type="checkbox" name="invoice_ids[]" value="${parseInt(inv.id, 10)}" class="form-check-input invoice-cb" data-val="${parseFloat(inv.balance_due) || 0}">
                                    </td>
                                    <td>${mdmsEsc(inv.invoice_number)}</td>
                                    <td>${mdmsEsc(inv.invoice_date)}</td>
                                    <td>${mdmsEsc(inv.customer_name)}</td>
                                    <td>${mdmsEsc(inv.customer_address || '')}</td>
                                    <td class="text-end">${parseFloat(inv.balance_due).toFixed(2)}</td>
                                </tr>
                            `;
                        });
                        invoicesBody.innerHTML = html;
                        
                        document.querySelectorAll('.invoice-cb').forEach(cb => {
                            cb.addEventListener('change', updateSummary);
                        });
                    }
                } else {
                    invoicesBody.innerHTML = `<tr><td colspan="6" class="text-center text-danger">Error: ${mdmsEsc(data.error)}</td></tr>`;
                }
                updateSummary();
            })
            .catch(err => {
                invoicesBody.innerHTML = '<tr><td colspan="6" class="text-center text-danger">Network error loading invoices.</td></tr>';
            });
    }

    driverSelect.addEventListener('change', function() {
        const did = this.value;
        if (!did) {
            vehicleId.value = '';
            areaId.value = '';
            routeId.value = '';
            invoicesBody.innerHTML = '<tr><td colspan="6" class="text-center text-muted">Select a driver to load pending invoices.</td></tr>';
            updateSummary();
            return;
        }

        fetch(`api_get_driver_assignment.php?driver_id=${did}`)
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    vehicleId.value = data.data.vehicle_id;
                    areaId.value = data.data.area_id;
                    routeId.value = data.data.route_id;
                    fetchInvoices(data.data.area_id, data.data.route_id);
                } else {
                    vehicleId.value = '';
                    areaId.value = '';
                    routeId.value = '';
                    invoicesBody.innerHTML = `<tr><td colspan="6" class="text-center text-danger">${mdmsEsc(data.error)}</td></tr>`;
                    updateSummary();
                }
            })
            .catch(err => {
                console.error(err);
                alert("Failed to fetch driver assignment.");
            });
    });
    function handleManualChange() {
        const aId = areaId.value;
        const rId = routeId.value;
        if (aId && rId) {
            fetchInvoices(aId, rId);
        } else {
            invoicesBody.innerHTML = '<tr><td colspan="6" class="text-center text-muted">Select area and route to load pending invoices.</td></tr>';
            updateSummary();
        }
    }

    areaId.addEventListener('change', handleManualChange);
    routeId.addEventListener('change', handleManualChange);
});
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
