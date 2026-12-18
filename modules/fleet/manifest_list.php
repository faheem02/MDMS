<?php
/**
 * modules/fleet/manifest_list.php — Manifests List (Active + History)
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('fleet.menu'); // UI-02: same rule as the sidebar link
require_module('fleet');
require_permission('fleet.view');

$cid  = (int)$_SESSION['company_id'];
$pdo  = get_pdo();
$view = $_GET['view'] ?? 'active';
$view = $view === 'history' ? 'history' : 'active';

$whereClause = $view === 'history'
    ? "AND m.status IN ('completed', 'partially_delivered')"
    : "AND m.status NOT IN ('completed', 'partially_delivered')";

$stmt = $pdo->prepare("
    SELECT
        m.id,
        m.manifest_date,
        m.status,
        m.expected_cash_total,
        m.collected_cash_total,
        COALESCE(d.name, '(removed)') AS driver_name,
        COALESCE(v.registration_no, '(removed)') AS vehicle_reg,
        COALESCE(a.name, '(removed)') AS area_name,
        COALESCE(r.name, '(removed)') AS route_name,
        COUNT(mi.id)      AS invoice_count
    FROM manifests m
    LEFT JOIN drivers  d  ON m.driver_id  = d.id
    LEFT JOIN vehicles v  ON m.vehicle_id = v.id
    LEFT JOIN areas    a  ON m.area_id    = a.id
    LEFT JOIN routes   r  ON m.route_id   = r.id
    LEFT JOIN manifest_items mi ON mi.manifest_id = m.id
    WHERE m.company_id = ?
      $whereClause
    GROUP BY m.id
    ORDER BY m.manifest_date DESC, m.id DESC
");
$stmt->execute([$cid]);
$manifests = $stmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = $view === 'history' ? 'Manifest History' : 'Active Manifests';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <h1 class="page-title">
        <i class="bi bi-truck-front me-2"></i>
        <?= $view === 'history' ? 'Manifest History' : 'Active Manifests' ?>
    </h1>
    <?php if ($view === 'active' && user_can('fleet.view')): ?>
    <a href="manifest_builder.php" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg me-1"></i>Dispatch New Manifest
    </a>
    <?php endif; ?>
</div>

<!-- View Toggle -->
<div class="btn-group mb-3" role="group">
    <a href="?view=active"
       class="btn btn-sm <?= $view === 'active' ? 'btn-primary' : 'btn-outline-primary' ?>">
        <i class="bi bi-truck-front me-1"></i>Active Manifests
    </a>
    <a href="?view=history"
       class="btn btn-sm <?= $view === 'history' ? 'btn-primary' : 'btn-outline-primary' ?>">
        <i class="bi bi-clock-history me-1"></i>History
    </a>
</div>

<div class="table-card">
    <table class="table mb-0">
        <thead>
            <tr>
                <th>Manifest #</th>
                <th>Date</th>
                <th>Driver</th>
                <th>Vehicle</th>
                <th>Area / Route</th>
                <th class="text-center">Invoices</th>
                <th class="text-end">Expected (PKR)</th>
                <?php if ($view === 'history'): ?>
                <th class="text-end">Collected (PKR)</th>
                <?php endif; ?>
                <th>Status</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($manifests)): ?>
            <tr>
                <td colspan="<?= $view === 'history' ? 10 : 9 ?>" class="text-center py-5 text-muted">
                    <i class="bi bi-truck-front d-block fs-2 mb-2"></i>
                    <?= $view === 'history' ? 'No completed manifests found.' : 'No active manifests. All caught up!' ?>
                </td>
            </tr>
        <?php else: foreach ($manifests as $m): ?>
            <tr>
                <td class="fw-700"><?= str_pad((string)$m['id'], 6, '0', STR_PAD_LEFT) ?></td>
                <td class="text-muted-sm"><?= htmlspecialchars($m['manifest_date']) ?></td>
                <td><?= htmlspecialchars($m['driver_name']) ?></td>
                <td><?= htmlspecialchars($m['vehicle_reg']) ?></td>
                <td><?= htmlspecialchars($m['area_name']) ?> / <?= htmlspecialchars($m['route_name']) ?></td>
                <td class="text-center"><?= (int)$m['invoice_count'] ?></td>
                <td class="text-end fw-600">PKR <?= number_format((float)$m['expected_cash_total'], 2) ?></td>
                <?php if ($view === 'history'): ?>
                <td class="text-end fw-600 text-success">PKR <?= number_format((float)$m['collected_cash_total'], 2) ?></td>
                <?php endif; ?>
                <td>
                    <?php
                    $badge = match($m['status']) {
                        'out_for_delivery' => 'bg-warning text-dark',
                        'completed'        => 'bg-success',
                        'partially_delivered' => 'bg-warning text-dark',
                        'draft'            => 'bg-secondary',
                        default            => 'bg-info'
                    };
                    ?>
                    <span class="badge <?= $badge ?>"><?= ucwords(str_replace('_', ' ', $m['status'])) ?></span>
                </td>
                <td class="text-end">
                    <?php if ($view === 'history'): ?>
                        <a href="manifest_view.php?id=<?= e($m['id']) ?>"
                           class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-eye me-1"></i>View PODs
                        </a>
                    <?php else: ?>
                        <a href="manifest_settlement.php?id=<?= e($m['id']) ?>"
                           class="btn btn-sm btn-success">
                            <i class="bi bi-cash-coin me-1"></i>Settle
                        </a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
