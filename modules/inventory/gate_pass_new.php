<?php
/**
 * modules/inventory/gate_pass_new.php — v13.7 B1: issue a delivery gate pass for posted invoices of ONE warehouse.
 * GET renders (no writes). POST = one transaction: form_nonce_claim → gate_pass_create()
 * (invoices FOR UPDATE ascending → warehouse FOR UPDATE → re-verify → GP-YYYYMM-#### → items → audit).
 * warehouse_multi OFF: the active default warehouse is used and the picker is hidden.
 * fleet module ON: optional vehicle / driver pickers (validated server-side); OFF: forced NULL.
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
require_access('inventory.gate_passes.create');

$pdo   = get_pdo();
$cid   = (int)$_SESSION['company_id'];
$uid   = (int)$_SESSION['user_id'];
$multi = !empty(feature_flag($cid, 'warehouse_multi'));
$fleet = company_module_active($cid, 'fleet');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $in = [
        'warehouse_id'  => (int)($_POST['warehouse_id'] ?? 0),
        'gp_date'       => (string)($_POST['gp_date'] ?? ''),
        'invoice_ids'   => (array)($_POST['invoice_ids'] ?? []),
        'driver_name'   => (string)($_POST['driver_name'] ?? ''),
        'vehicle_no'    => (string)($_POST['vehicle_no'] ?? ''),
        'receiver_name' => (string)($_POST['receiver_name'] ?? ''),
        'notes'         => (string)($_POST['notes'] ?? ''),
        'vehicle_id'    => $fleet ? (int)($_POST['vehicle_id'] ?? 0) : 0,
        'driver_id'     => $fleet ? (int)($_POST['driver_id'] ?? 0) : 0,
    ];
    try {
        $pdo->beginTransaction();
        form_nonce_claim($pdo, $cid);
        $gp = gate_pass_create($pdo, $cid, $uid, $in);
        $pdo->commit();
        flash('Gate pass ' . $gp['gp_number'] . ' issued for ' . count(gp_clean_ids($in['invoice_ids'])) . ' invoice(s).', 'success');
        header('Location: gate_pass_view.php?id=' . $gp['id']);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e instanceof PDOException && str_contains($e->getMessage(), 'uq_gpi_active_inv')
            ? 'One of these invoices was just put on another gate pass. Refresh and try again.'
            : $e->getMessage(), 'danger');
        header('Location: gate_pass_new.php?warehouse_id=' . (int)$in['warehouse_id']);
        exit;
    }
}

// ── GET ──────────────────────────────────────────────────────────────────────
$whs = $pdo->prepare('SELECT id, name, is_default FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, name');
$whs->execute([$cid]);
$warehouses = $whs->fetchAll(PDO::FETCH_ASSOC);
$wh_id = gate_pass_resolve_warehouse($pdo, $cid, (int)($_GET['warehouse_id'] ?? 0));
if ($multi && !in_array($wh_id, array_map('intval', array_column($warehouses, 'id')), true)) {
    $wh_id = $warehouses ? (int)$warehouses[0]['id'] : 0;
}
$invoices = $wh_id > 0 ? gate_pass_eligible_invoices($pdo, $cid, $wh_id) : [];
$pre = (int)($_GET['pre'] ?? 0);
$vehicles = $drivers = [];
if ($fleet) {
    $v = $pdo->prepare('SELECT id, registration_no FROM vehicles WHERE company_id = ? AND active = 1 ORDER BY registration_no');
    $v->execute([$cid]);
    $vehicles = $v->fetchAll(PDO::FETCH_ASSOC);
    $d = $pdo->prepare('SELECT id, name FROM drivers WHERE company_id = ? AND active = 1 ORDER BY name');
    $d->execute([$cid]);
    $drivers = $d->fetchAll(PDO::FETCH_ASSOC);
}

$page_title = 'New Gate Pass';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="page-header d-flex flex-wrap align-items-center justify-content-between gap-2">
  <h1 class="page-title mb-0"><i class="bi bi-truck me-2"></i>New Gate Pass</h1>
  <a href="gate_passes.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Gate Passes</a>
</div>

<?php if ($multi): ?>
<form method="get" class="d-flex flex-wrap align-items-end gap-2 mb-3" id="whPicker">
  <div><label class="form-label small mb-1" for="whSel">Dispatch warehouse</label>
    <select class="form-select form-select-sm" name="warehouse_id" id="whSel" onchange="this.form.submit()">
      <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['id'] ?>" <?= $wh_id === (int)$w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option><?php endforeach; ?>
    </select></div>
  <noscript><button class="btn btn-outline-primary btn-sm">Show invoices</button></noscript>
</form>
<?php endif; ?>

<form method="post" action="gate_pass_new.php" id="gpForm">
  <?= form_nonce_field() ?>
  <input type="hidden" name="warehouse_id" value="<?= (int)$wh_id ?>">
  <div class="card shadow-sm mb-3">
    <div class="card-body">
      <div class="row g-2">
        <div class="col-sm-6 col-lg-3"><label class="form-label small mb-1" for="gpDate">Gate pass date</label>
          <input type="date" class="form-control form-control-sm" name="gp_date" id="gpDate" required max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></div>
        <?php if ($fleet): ?>
        <div class="col-sm-6 col-lg-3"><label class="form-label small mb-1" for="gpVehicle">Vehicle (fleet)</label>
          <select class="form-select form-select-sm" name="vehicle_id" id="gpVehicle"><option value="0">— none —</option>
            <?php foreach ($vehicles as $v): ?><option value="<?= (int)$v['id'] ?>"><?= e($v['registration_no']) ?></option><?php endforeach; ?></select></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label small mb-1" for="gpDriver">Driver (fleet)</label>
          <select class="form-select form-select-sm" name="driver_id" id="gpDriver"><option value="0">— none —</option>
            <?php foreach ($drivers as $d): ?><option value="<?= (int)$d['id'] ?>"><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <div class="col-sm-6 col-lg-3"><label class="form-label small mb-1" for="gpDriverName">Driver name</label>
          <input type="text" class="form-control form-control-sm" name="driver_name" id="gpDriverName" maxlength="120"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label small mb-1" for="gpVehicleNo">Vehicle no.</label>
          <input type="text" class="form-control form-control-sm" name="vehicle_no" id="gpVehicleNo" maxlength="60"></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label small mb-1" for="gpReceiver">Receiver</label>
          <input type="text" class="form-control form-control-sm" name="receiver_name" id="gpReceiver" maxlength="120"></div>
        <div class="col-12"><label class="form-label small mb-1" for="gpNotes">Notes</label>
          <textarea class="form-control form-control-sm" name="notes" id="gpNotes" rows="2" maxlength="2000"></textarea></div>
      </div>
    </div>
  </div>

  <div class="card shadow-sm mb-3">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
      <span class="fw-600">Invoices ready to dispatch<?= $multi && $wh_id ? ' — ' . e((string)(array_column($warehouses, 'name', 'id')[$wh_id] ?? '')) : '' ?></span>
      <span class="small text-muted"><span id="gpSelCount">0</span> selected · <span id="gpSelValue">0.00</span></span>
    </div>
    <div class="table-responsive">
    <table class="table table-sm table-hover mb-0 align-middle" id="gpInvoices">
      <thead><tr><th style="width:36px"><input type="checkbox" class="form-check-input" id="gpAll" aria-label="Select all invoices"></th><th>Invoice</th><th>Date</th><th>Customer</th><th class="text-end">Units</th><th class="text-end">Value</th></tr></thead>
      <tbody>
      <?php foreach ($invoices as $inv): ?>
        <tr>
          <td><input type="checkbox" class="form-check-input gp-inv" name="invoice_ids[]" value="<?= (int)$inv['id'] ?>" data-date="<?= e((string)$inv['invoice_date']) ?>" data-value="<?= e((string)$inv['total_amount']) ?>" id="inv<?= (int)$inv['id'] ?>" <?= $pre === (int)$inv['id'] ? 'checked' : '' ?>></td>
          <td><label for="inv<?= (int)$inv['id'] ?>" class="fw-600 mb-0"><?= e($inv['invoice_number']) ?></label></td>
          <td><?= e(date('d-M-Y', strtotime((string)$inv['invoice_date']))) ?></td>
          <td><?= e($inv['customer_name']) ?></td>
          <td class="text-end"><?= rtrim(rtrim(number_format((float)$inv['base_units'], 4, '.', ','), '0'), '.') ?></td>
          <td class="text-end"><?= number_format((float)$inv['total_amount'], 2) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$invoices): ?><tr><td colspan="6" class="text-muted">No posted invoices are waiting for a gate pass<?= $multi ? ' in this warehouse' : '' ?>.</td></tr><?php endif; ?>
      </tbody>
    </table>
    </div>
  </div>
  <div id="gpDateWarn" class="alert alert-warning small d-none" role="alert"></div>
  <button type="submit" class="btn btn-primary" id="gpSubmit" <?= $invoices ? '' : 'disabled' ?>><i class="bi bi-check2-circle me-1"></i>Issue Gate Pass</button>
</form>
<script>
(function () {
  const boxes = Array.from(document.querySelectorAll('.gp-inv'));
  const all = document.getElementById('gpAll');
  const dateEl = document.getElementById('gpDate');
  const warn = document.getElementById('gpDateWarn');
  const submit = document.getElementById('gpSubmit');
  function refresh() {
    const sel = boxes.filter(b => b.checked);
    document.getElementById('gpSelCount').textContent = sel.length;
    document.getElementById('gpSelValue').textContent = sel.reduce((s, b) => s + (parseFloat(b.dataset.value) || 0), 0).toLocaleString('en-PK', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const maxDate = sel.reduce((m, b) => (b.dataset.date > m ? b.dataset.date : m), '');
    const tooEarly = maxDate && dateEl.value && dateEl.value < maxDate;
    warn.classList.toggle('d-none', !tooEarly);
    warn.textContent = tooEarly ? 'The gate pass date cannot be before the latest selected invoice (' + maxDate + ').' : '';
    if (submit) submit.disabled = sel.length === 0 || !!tooEarly;
    if (all) all.checked = sel.length > 0 && sel.length === boxes.length;
  }
  boxes.forEach(b => b.addEventListener('change', refresh));
  if (all) all.addEventListener('change', () => { boxes.forEach(b => { b.checked = all.checked; }); refresh(); });
  if (dateEl) dateEl.addEventListener('change', refresh);
  refresh();
})();
</script>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
