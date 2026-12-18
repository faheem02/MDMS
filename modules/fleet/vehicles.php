<?php
/*
 * WARNING: PHASE 8 (FLEET MANAGEMENT) INTEGRATION
 * Phase 8 will reuse this exact table and file. It will ALTER the `vehicles` table to add 
 * capacity, warehouse branches, and link vehicle_expenses. Do NOT create a second vehicles table in Phase 8.
 * Furthermore, this table completely replaces the need for a separate "vehicle_assignments" table in Phase 8.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/module_gate.php';

require_login();
require_permission('fleet.view');
require_module('fleet');

// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_permission_on_post('fleet.manage');
$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

// Handle POST Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] === 'add') {
        $reg = trim($_POST['registration_no'] ?? '');
        $type = trim($_POST['type'] ?? '');
        if ($reg !== '') {
            $stmt =$pdo->prepare("INSERT INTO vehicles (company_id, registration_no, type) VALUES (?, ?, ?)");
            $stmt->execute([$cid, $reg,$type]);
            header("Location: vehicles.php?success=Vehicle added successfully");
            exit;
        }
    }
    elseif ($_POST['action'] === 'edit') {
        $id = (int)$_POST['id'];
        $reg = trim($_POST['registration_no'] ?? '');
        $type = trim($_POST['type'] ?? '');
        if ($id &&$reg !== '') {
            $stmt =$pdo->prepare("UPDATE vehicles SET registration_no = ?, type = ? WHERE id = ? AND company_id = ?");
            $stmt->execute([$reg,$type, $id,$cid]);
            header("Location: vehicles.php?success=Vehicle updated successfully");
            exit;
        }
    }
    elseif ($_POST['action'] === 'toggle') {
        $id = (int)$_POST['id'];
        if ($id) {
            $stmt =$pdo->prepare("UPDATE vehicles SET active = NOT active WHERE id = ? AND company_id = ?");
            $stmt->execute([$id,$cid]);
            header("Location: vehicles.php?success=Vehicle status updated");
            exit;
        }
    }
}

// Fetch Vehicle for Editing if Requested
$edit_data = null;
if (isset($_GET['edit'])) {
    $edit_stmt =$pdo->prepare("SELECT * FROM vehicles WHERE id = ? AND company_id = ?");
    $edit_stmt->execute([(int)$_GET['edit'],$cid]);
    $edit_data =$edit_stmt->fetch();
}

// Fetch All Vehicles for Tenant
$vehicles =$pdo->prepare("SELECT * FROM vehicles WHERE company_id = ? ORDER BY registration_no ASC");
$vehicles->execute([$cid]);

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<main class="content">
    <div class="container-fluid p-0">
        <h1 class="h3 mb-3">Vehicles Master Data</h1>

        <?php if (isset($_GET['success'])): ?>
            <div class="alert alert-success alert-dismissible fade show" role="alert">
                <?= htmlspecialchars($_GET['success']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        <?php endif; ?>

        <div class="row">
            <div class="col-md-4">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0"><?= $edit_data ? 'Edit Vehicle' : 'Add New Vehicle' ?></h5>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="vehicles.php">
                            <input type="hidden" name="action" value="<?= $edit_data ? 'edit' : 'add' ?>">
                            <?php if ($edit_data): ?>
                                <input type="hidden" name="id" value="<?= (int)$edit_data['id'] ?>">
                            <?php endif; ?>
                            <div class="mb-3">
                                <label class="form-label">Registration No. <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="registration_no" value="<?= $edit_data ? htmlspecialchars($edit_data['registration_no']) : '' ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Vehicle Type</label>
                                <input type="text" class="form-control" name="type" placeholder="e.g. Truck, Van, Bike" value="<?= $edit_data ? htmlspecialchars($edit_data['type']) : '' ?>">
                            </div>
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary"><?= $edit_data ? 'Update Vehicle' : 'Save Vehicle' ?></button>
                                <?php if ($edit_data): ?>
                                    <a href="vehicles.php" class="btn btn-outline-secondary">Cancel</a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <div class="col-md-8">
                <div class="card">
                    <div class="card-body">
                        <table class="table table-striped table-hover align-middle">
                            <thead>
                                <tr>
                                    <th>Registration No.</th>
                                    <th>Type</th>
                                    <th>Status</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($v =$vehicles->fetch()): ?>
                                <tr>
                                    <td class="fw-bold"><?= htmlspecialchars($v['registration_no']) ?></td>
                                    <td><?= htmlspecialchars($v['type'] ?? '-') ?></td>
                                    <td>
                                        <span class="badge <?= $v['active'] ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= $v['active'] ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <a href="?edit=<?= (int)$v['id'] ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                        <form method="POST" action="vehicles.php" class="d-inline">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="id" value="<?= (int)$v['id'] ?>">
                                            <button type="submit" class="btn btn-sm <?= $v['active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                                                <?= $v['active'] ? 'Deactivate' : 'Activate' ?>
                                            </button>
                                        </form>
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
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
