<?php
/**
 * modules/inventory/gate_pass_view.php — v13.7 B1: one gate pass (read-only on GET).
 * Shows the pass, its invoices (immutable once issued — cancel and re-issue to change them), lifecycle
 * buttons by permission, and the print menu (bulk invoice print only when receipt_print is ON).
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
$id  = (int)($_GET['id'] ?? 0);
$g = $pdo->prepare('SELECT gp.*, w.name AS warehouse_name, cu.name AS created_by_name, du.name AS dispatched_by_name,
                           lu.name AS delivered_by_name, xu.name AS cancelled_by_name
                      FROM gate_passes gp
                      JOIN warehouses w ON w.id = gp.warehouse_id AND w.company_id = gp.company_id
                      LEFT JOIN users cu ON cu.id = gp.created_by
                      LEFT JOIN users du ON du.id = gp.dispatched_by
                      LEFT JOIN users lu ON lu.id = gp.delivered_by
                      LEFT JOIN users xu ON xu.id = gp.cancelled_by
                     WHERE gp.id = ? AND gp.company_id = ? LIMIT 1');
$g->execute([$id, $cid]);
$gp = $g->fetch(PDO::FETCH_ASSOC);
if (!$gp) {
    http_response_code(404);
    flash('Gate pass not found.', 'danger');
    header('Location: gate_passes.php');
    exit;
}
$it = $pdo->prepare("SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.status, COALESCE(c.name, 'Walk-in Customer') AS customer_name,
                            gpi.active_lock
                       FROM gate_pass_items gpi
                       JOIN invoices i ON i.id = gpi.invoice_id AND i.company_id = gpi.company_id
                       LEFT JOIN customers c ON c.id = i.customer_id AND c.company_id = i.company_id
                      WHERE gpi.gate_pass_id = ? AND gpi.company_id = ? ORDER BY i.id");
$it->execute([$id, $cid]);
$invoices = $it->fetchAll(PDO::FETCH_ASSOC);
$open = in_array($gp['status'], ['issued', 'dispatched'], true);
$can_dispatch = can_access('inventory.gate_passes.dispatch');
$can_cancel   = can_access('inventory.gate_passes.cancel');
$can_bulk     = can_access('inventory.gate_passes.bulk_invoices');
$badge = ['issued' => 'bg-primary', 'dispatched' => 'bg-info text-dark', 'delivered' => 'bg-success', 'cancelled' => 'bg-secondary'];
$modes = ['challan' => 'Gate Pass / Challan', 'loading' => 'Loading Sheet', 'godown' => 'Godown Picking Summary', 'packlist' => 'Packing List'];

$page_title = 'Gate Pass ' . $gp['gp_number'];
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header d-flex flex-wrap align-items-center justify-content-between gap-2">
  <div>
    <a href="gate_passes.php" class="btn btn-sm btn-outline-secondary mb-2"><i class="bi bi-arrow-left me-1"></i>Gate Passes</a>
    <h1 class="page-title mb-0"><i class="bi bi-truck me-2"></i><?= e($gp['gp_number']) ?>
      <span class="badge <?= $badge[$gp['status']] ?? 'bg-secondary' ?> fs-6 align-middle ms-1" id="gpStatus"><?= e(ucfirst((string)$gp['status'])) ?></span></h1>
  </div>
  <div class="d-flex flex-wrap gap-2 justify-content-end">
    <div class="dropdown">
      <button class="btn btn-outline-primary btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" id="gpPrintMenu"><i class="bi bi-printer me-1"></i>Print</button>
      <ul class="dropdown-menu dropdown-menu-end">
        <?php foreach ($modes as $m => $lbl): ?><li><a class="dropdown-item" href="gate_pass_print.php?id=<?= (int)$id ?>&amp;mode=<?= $m ?>" data-mode="<?= $m ?>"><?= e($lbl) ?></a></li><?php endforeach; ?>
        <?php if ($can_bulk): ?><li><hr class="dropdown-divider"></li><li><a class="dropdown-item" href="gate_pass_print.php?id=<?= (int)$id ?>&amp;mode=bulk_invoices" data-mode="bulk_invoices">All Invoices (bulk print)</a></li><?php endif; ?>
      </ul>
    </div>
    <?php if ($gp['status'] === 'issued' && $can_dispatch): ?>
    <form method="post" action="gate_pass_action.php" class="d-inline m-0"><?= form_nonce_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="dispatch">
      <button class="btn btn-info btn-sm" id="gpDispatch"><i class="bi bi-box-arrow-right me-1"></i>Dispatch</button></form>
    <?php endif; ?>
    <?php if ($open && $can_dispatch): ?>
    <form method="post" action="gate_pass_action.php" class="d-inline m-0" onsubmit="return confirm('Mark this gate pass delivered? Its invoices can then be returned, but can no longer be voided or put on another pass.');"><?= form_nonce_field() ?><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="deliver">
      <button class="btn btn-success btn-sm" id="gpDeliver"><i class="bi bi-check2-all me-1"></i>Mark Delivered</button></form>
    <?php endif; ?>
    <?php if ($open && $can_cancel): ?>
    <button class="btn btn-outline-danger btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#gpCancelBox" aria-expanded="false" id="gpCancelToggle"><i class="bi bi-x-circle me-1"></i>Cancel Pass</button>
    <?php endif; ?>
  </div>
</div>

<?php if ($open && $can_cancel): ?>
<div class="collapse mb-3" id="gpCancelBox">
  <form method="post" action="gate_pass_action.php" class="card card-body border-danger-subtle"><?= form_nonce_field() ?>
    <input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="action" value="cancel">
    <label class="form-label small" for="gpCancelReason">Reason for cancelling (required)</label>
    <div class="d-flex flex-wrap gap-2">
      <input type="text" class="form-control form-control-sm flex-grow-1" style="min-width:200px" name="cancel_reason" id="gpCancelReason" maxlength="255" required>
      <button class="btn btn-danger btn-sm" id="gpCancelSubmit">Cancel Gate Pass</button>
    </div>
    <div class="form-text">The invoices are released — they can be put on a new pass or voided.</div>
  </form>
</div>
<?php endif; ?>

<div class="row g-3 mb-3">
  <div class="col-lg-5">
    <div class="card shadow-sm h-100"><div class="card-body small">
      <dl class="row mb-0">
        <dt class="col-5 text-muted fw-normal">Date</dt><dd class="col-7 fw-600"><?= e(date('d-M-Y', strtotime((string)$gp['gp_date']))) ?></dd>
        <dt class="col-5 text-muted fw-normal">Warehouse</dt><dd class="col-7"><?= e($gp['warehouse_name']) ?></dd>
        <dt class="col-5 text-muted fw-normal">Driver</dt><dd class="col-7"><?= e((string)($gp['driver_name'] ?? '')) ?: '—' ?></dd>
        <dt class="col-5 text-muted fw-normal">Vehicle</dt><dd class="col-7"><?= e((string)($gp['vehicle_no'] ?? '')) ?: '—' ?></dd>
        <dt class="col-5 text-muted fw-normal">Receiver</dt><dd class="col-7"><?= e((string)($gp['receiver_name'] ?? '')) ?: '—' ?></dd>
        <dt class="col-5 text-muted fw-normal">Issued by</dt><dd class="col-7"><?= e((string)($gp['created_by_name'] ?? '')) ?></dd>
        <?php if ($gp['dispatched_at']): ?><dt class="col-5 text-muted fw-normal">Dispatched</dt><dd class="col-7"><?= e(date('d-M-Y H:i', strtotime((string)$gp['dispatched_at']))) ?> · <?= e((string)$gp['dispatched_by_name']) ?></dd><?php endif; ?>
        <?php if ($gp['delivered_at']): ?><dt class="col-5 text-muted fw-normal">Delivered</dt><dd class="col-7"><?= e(date('d-M-Y H:i', strtotime((string)$gp['delivered_at']))) ?> · <?= e((string)$gp['delivered_by_name']) ?></dd><?php endif; ?>
        <?php if ($gp['cancelled_at']): ?><dt class="col-5 text-muted fw-normal">Cancelled</dt><dd class="col-7"><?= e(date('d-M-Y H:i', strtotime((string)$gp['cancelled_at']))) ?> · <?= e((string)$gp['cancelled_by_name']) ?><br><span class="text-danger"><?= e((string)$gp['cancel_reason']) ?></span></dd><?php endif; ?>
        <?php if (!empty($gp['notes'])): ?><dt class="col-5 text-muted fw-normal">Notes</dt><dd class="col-7"><?= nl2br(e((string)$gp['notes'])) ?></dd><?php endif; ?>
      </dl>
    </div></div>
  </div>
  <div class="col-lg-7">
    <div class="card shadow-sm h-100">
      <div class="card-header fw-600 d-flex justify-content-between"><span>Invoices on this pass</span><span class="small text-muted"><?= count($invoices) ?></span></div>
      <div class="table-responsive">
      <table class="table table-sm mb-0 align-middle" id="gpInvoiceList">
        <thead><tr><th>Invoice</th><th>Date</th><th>Customer</th><th class="text-end">Value</th></tr></thead>
        <tbody>
        <?php $tot = 0.0; foreach ($invoices as $inv): $tot += (float)$inv['total_amount']; ?>
          <tr><td><a href="../sales/invoice_view.php?id=<?= (int)$inv['id'] ?>" class="fw-600"><?= e($inv['invoice_number']) ?></a></td>
              <td><?= e(date('d-M-Y', strtotime((string)$inv['invoice_date']))) ?></td><td><?= e($inv['customer_name']) ?></td>
              <td class="text-end"><?= number_format((float)$inv['total_amount'], 2) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr class="fw-600"><td colspan="3">Total</td><td class="text-end"><?= number_format($tot, 2) ?></td></tr></tfoot>
      </table>
      </div>
      <div class="card-footer small text-muted">Invoices on an issued pass cannot be changed — cancel the pass and issue a new one.</div>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
