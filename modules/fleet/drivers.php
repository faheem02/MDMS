<?php
/*
 * WARNING: PHASE 8 (FLEET MANAGEMENT) INTEGRATION
 * Phase 8 will reuse this exact table and file. It will ALTER the `drivers` table to add 
 * license info and enriched fields. Do NOT create a second drivers table in Phase 8.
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
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        if ($name !== '') {
            $stmt =$pdo->prepare("INSERT INTO drivers (company_id, name, phone) VALUES (?, ?, ?)");
            $stmt->execute([$cid, $name,$phone]);
            header("Location: drivers.php?success=Driver added successfully");
            exit;
        }
    } 
    elseif ($_POST['action'] === 'edit') {
        $id = (int)$_POST['id'];
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        if ($id &&$name !== '') {
            $stmt =$pdo->prepare("UPDATE drivers SET name = ?, phone = ? WHERE id = ? AND company_id = ?");
            $stmt->execute([$name,$phone, $id,$cid]);
            header("Location: drivers.php?success=Driver updated successfully");
            exit;
        }
    }
    elseif ($_POST['action'] === 'toggle') {
        $id = (int)$_POST['id'];
        if ($id) {
            $stmt =$pdo->prepare("UPDATE drivers SET active = NOT active WHERE id = ? AND company_id = ?");
            $stmt->execute([$id,$cid]);
            header("Location: drivers.php?success=Driver status updated");
            exit;
        }
    }
}

// Fetch Driver for Editing if Requested
$edit_data = null;
if (isset($_GET['edit'])) {
    $edit_stmt =$pdo->prepare("SELECT * FROM drivers WHERE id = ? AND company_id = ?");
    $edit_stmt->execute([(int)$_GET['edit'],$cid]);
    $edit_data =$edit_stmt->fetch();
}

// Fetch All Drivers for Tenant
$drivers =$pdo->prepare("SELECT * FROM drivers WHERE company_id = ? ORDER BY name ASC");
$drivers->execute([$cid]);

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<main class="content">
    <div class="container-fluid p-0">
        <h1 class="h3 mb-3">Drivers Master Data</h1>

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
                        <h5 class="card-title mb-0"><?= $edit_data ? 'Edit Driver' : 'Add New Driver' ?></h5>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="drivers.php">
                            <input type="hidden" name="action" value="<?= $edit_data ? 'edit' : 'add' ?>">
                            <?php if ($edit_data): ?>
                                <input type="hidden" name="id" value="<?= (int)$edit_data['id'] ?>">
                            <?php endif; ?>
                            <div class="mb-3">
                                <label class="form-label">Driver Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="name" value="<?= $edit_data ? htmlspecialchars($edit_data['name']) : '' ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Phone</label>
                                <input type="text" class="form-control" name="phone" value="<?= $edit_data ? htmlspecialchars($edit_data['phone']) : '' ?>">
                            </div>
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary"><?= $edit_data ? 'Update Driver' : 'Save Driver' ?></button>
                                <?php if ($edit_data): ?>
                                    <a href="drivers.php" class="btn btn-outline-secondary">Cancel</a>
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
                                    <th>Name</th>
                                    <th>Phone</th>
                                    <th>Status</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($d =$drivers->fetch()): ?>
                                <tr>
                                    <td class="fw-bold"><?= htmlspecialchars($d['name']) ?></td>
                                    <td><?= htmlspecialchars($d['phone'] ?? '-') ?></td>
                                    <td>
                                        <span class="badge <?= $d['active'] ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= $d['active'] ? 'Active' : 'Inactive' ?>
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <a href="?edit=<?= (int)$d['id'] ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                        <form method="POST" action="drivers.php" class="d-inline">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                            <button type="submit" class="btn btn-sm <?= $d['active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                                                <?= $d['active'] ? 'Deactivate' : 'Activate' ?>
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
