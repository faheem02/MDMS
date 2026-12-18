<?php
/**
 * modules/inventory/gate_passes.php — v13.7 B1: Delivery Gate Passes (read-only list).
 * Tabs: all passes (filter by status / warehouse / date) · Pending — open passes awaiting dispatch / delivery
 * and posted, non-void invoices that have no live pass yet. Gate: gate_pass flag + gate_passes.* permission.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/gate_pass_engine.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('inventory.gate_passes');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$tab = ($_GET['tab'] ?? '') === 'pending' ? 'pending' : 'all';
$f_status = in_array($_GET['status'] ?? '', ['issued', 'dispatched', 'delivered', 'cancelled'], true) ? (string)$_GET['status'] : '';
$f_wh = (int)($_GET['warehouse_id'] ?? 0);
$multi = !empty(feature_flag($cid, 'warehouse_multi'));
$can_create = can_access('inventory.gate_passes.create');

$whs = $pdo->prepare('SELECT id, name, is_active FROM warehouses WHERE company_id = ? ORDER BY is_default DESC, name');
$whs->execute([$cid]);
$warehouses = $whs->fetchAll(PDO::FETCH_ASSOC);

$sql = "SELECT gp.id, gp.gp_number, gp.gp_date, gp.status, gp.driver_name, gp.vehicle_no, gp.receiver_name, w.name AS warehouse_name,
               (SELECT COUNT(*) FROM gate_pass_items gpi WHERE gpi.gate_pass_id = gp.id) AS invoice_count,
               (SELECT COALESCE(SUM(i.total_amount), 0) FROM gate_pass_items gpi JOIN invoices i ON i.id = gpi.invoice_id AND i.company_id = gpi.company_id WHERE gpi.gate_pass_id = gp.id) AS invoice_total
          FROM gate_passes gp
          JOIN warehouses w ON w.id = gp.warehouse_id AND w.company_id = gp.company_id
         WHERE gp.company_id = ?";
$args = [$cid];
if ($tab === 'pending') {
    $sql .= " AND gp.status IN ('issued', 'dispatched')";
} elseif ($f_status !== '') {
    $sql .= ' AND gp.status = ?';
    $args[] = $f_status;
}
if ($f_wh > 0) {
    $sql .= ' AND gp.warehouse_id = ?';
    $args[] = $f_wh;
}
$st = $pdo->prepare($sql . ' ORDER BY gp.gp_date DESC, gp.id DESC LIMIT 300');
$st->execute($args);
$passes = $st->fetchAll(PDO::FETCH_ASSOC);

$unpassed = [];
if ($tab === 'pending') {
    foreach ($warehouses as $w) {
        if (!(int)$w['is_active'] || ($f_wh > 0 && $f_wh !== (int)$w['id'])) {
            continue;
        }
        foreach (gate_pass_eligible_invoices($pdo, $cid, (int)$w['id'], 200) as $inv) {
            $unpassed[] = $inv + ['warehouse_id' => (int)$w['id'], 'warehouse_name' => $w['name']];
        }
    }
}
$badge = ['issued' => 'bg-primary', 'dispatched' => 'bg-info text-dark', 'delivered' => 'bg-success', 'cancelled' => 'bg-secondary'];

$page_title = 'Delivery Gate Passes';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header d-flex flex-wrap align-items-center justify-content-between gap-2">
  <h1 class="page-title mb-0"><i class="bi bi-truck me-2"></i>Delivery Gate Passes</h1>
  <?php if ($can_create): ?><a href="gate_pass_new.php" class="btn btn-primary btn-sm" id="newGatePassBtn"><i class="bi bi-plus-lg me-1"></i>New Gate Pass</a><?php endif; ?>
</div>
<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?= $tab === 'all' ? 'active' : '' ?>" href="gate_passes.php">All Passes</a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'pending' ? 'active' : '' ?>" href="gate_passes.php?tab=pending" id="pendingTab">Pending</a></li>
</ul>
<form method="get" class="d-flex flex-wrap gap-2 align-items-end mb-3">
  <?php if ($tab === 'pending'): ?><input type="hidden" name="tab" value="pending"><?php else: ?>
  <div><label class="form-label small mb-1" for="fSt">Status</label>
    <select class="form-select form-select-sm" name="status" id="fSt"><option value="">All</option>
      <?php foreach (array_keys($badge) as $s): ?><option value="<?= $s ?>" <?= $f_status === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option><?php endforeach; ?>
    </select></div>
  <?php endif; ?>
  <?php if ($multi): ?>
  <div><label class="form-label small mb-1" for="fWh">Warehouse</label>
    <select class="form-select form-select-sm" name="warehouse_id" id="fWh"><option value="0">All</option>
      <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['id'] ?>" <?= $f_wh === (int)$w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option><?php endforeach; ?>
    </select></div>
  <?php endif; ?>
  <button class="btn btn-outline-primary btn-sm">Filter</button>
</form>

<div class="card shadow-sm mb-3">
  <div class="card-header fw-600"><?= $tab === 'pending' ? 'Open passes (issued / dispatched)' : 'Gate passes' ?></div>
  <div class="table-responsive">
  <table class="table table-sm table-hover mb-0 align-middle" id="gpTable">
    <thead><tr><th>GP #</th><th>Date</th><?php if ($multi): ?><th>Warehouse</th><?php endif; ?><th>Driver / Vehicle</th><th class="text-end">Invoices</th><th class="text-end">Value</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($passes as $g): ?>
      <tr>
        <td class="fw-600"><?= e($g['gp_number']) ?></td>
        <td><?= e(date('d-M-Y', strtotime((string)$g['gp_date']))) ?></td>
        <?php if ($multi): ?><td><?= e($g['warehouse_name']) ?></td><?php endif; ?>
        <td class="small"><?= e(trim(($g['driver_name'] ?? '') . ' · ' . ($g['vehicle_no'] ?? ''), ' ·')) ?: '<span class="text-muted">—</span>' ?></td>
        <td class="text-end"><?= (int)$g['invoice_count'] ?></td>
        <td class="text-end"><?= number_format((float)$g['invoice_total'], 2) ?></td>
        <td><span class="badge <?= $badge[$g['status']] ?? 'bg-secondary' ?>"><?= e(ucfirst((string)$g['status'])) ?></span></td>
        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="gate_pass_view.php?id=<?= (int)$g['id'] ?>"><i class="bi bi-eye me-1"></i>View</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$passes): ?><tr><td colspan="<?= $multi ? 8 : 7 ?>" class="text-muted">No gate passes<?= $tab === 'pending' ? ' awaiting dispatch or delivery' : '' ?>.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>

<?php if ($tab === 'pending'): ?>
<div class="card shadow-sm mb-3">
  <div class="card-header fw-600 d-flex justify-content-between"><span>Undelivered invoices without a gate pass</span><span class="small text-muted"><?= count($unpassed) ?></span></div>
  <div class="table-responsive">
  <table class="table table-sm mb-0 align-middle" id="unpassedTable">
    <thead><tr><th>Invoice</th><th>Date</th><th>Customer</th><?php if ($multi): ?><th>Warehouse</th><?php endif; ?><th class="text-end">Value</th><?php if ($can_create): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($unpassed as $u): ?>
      <tr data-invoice-id="<?= (int)$u['id'] ?>">
        <td class="fw-600"><?= e($u['invoice_number']) ?></td>
        <td><?= e(date('d-M-Y', strtotime((string)$u['invoice_date']))) ?></td>
        <td><?= e($u['customer_name']) ?></td>
        <?php if ($multi): ?><td><?= e($u['warehouse_name']) ?></td><?php endif; ?>
        <td class="text-end"><?= number_format((float)$u['total_amount'], 2) ?></td>
        <?php if ($can_create): ?><td class="text-end"><a class="btn btn-sm btn-outline-primary" href="gate_pass_new.php?warehouse_id=<?= (int)$u['warehouse_id'] ?>&amp;pre=<?= (int)$u['id'] ?>">Pass</a></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    <?php if (!$unpassed): ?><tr><td colspan="<?= ($multi ? 5 : 4) + ($can_create ? 1 : 0) ?>" class="text-muted">Every posted invoice is on a gate pass.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
