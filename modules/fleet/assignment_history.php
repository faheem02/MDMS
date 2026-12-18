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

$stmt = $pdo->prepare("
    SELECT a.id AS assignment_id, COALESCE(v.registration_no, '(removed)') AS registration_no, v.type AS vehicle_type,
           COALESCE(d.name, '(removed)') AS driver_name, COALESCE(ar.name, '(removed)') AS area_name, COALESCE(rt.name, '(removed)') AS route_name,
           a.effective_from, a.effective_to
    FROM delivery_driver_assignments a
    LEFT JOIN vehicles v ON v.id = a.vehicle_id
    LEFT JOIN drivers d ON d.id = a.driver_id
    LEFT JOIN areas ar ON ar.id = a.area_id
    LEFT JOIN routes rt ON rt.id = a.route_id
    WHERE a.company_id = ?
    ORDER BY a.effective_from DESC, a.id DESC
");
$stmt->execute([$cid]);
$history = $stmt->fetchAll();

$page_title = 'Assignment History';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<main class="content">
    <div class="container-fluid p-0">
        <h1 class="h3 mb-3">Assignment History Ledger</h1>

        <div class="card shadow-sm">
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-striped mb-0 align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Effective From</th>
                                <th>Effective To</th>
                                <th>Driver</th>
                                <th>Vehicle</th>
                                <th>Area / Route</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($history)): ?>
                                <tr><td colspan="5" class="text-center py-4 text-muted">No assignment history found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($history as $h): ?>
                                    <tr>
                                        <td class="fw-bold"><?= htmlspecialchars($h['effective_from']) ?></td>
                                        <td>
                                            <?php if ($h['effective_to']): ?>
                                                <?= htmlspecialchars($h['effective_to']) ?>
                                            <?php else: ?>
                                                <span class="badge bg-success">Ongoing</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($h['driver_name']) ?></td>
                                        <td>
                                            <?= htmlspecialchars($h['registration_no']) ?>
                                            <small class="text-muted d-block"><?= htmlspecialchars($h['vehicle_type']) ?></small>
                                        </td>
                                        <td><?= htmlspecialchars($h['area_name'] . ' / ' . $h['route_name']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
