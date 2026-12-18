<?php
/**
 * modules/inventory/gate_pass_print.php — v13.7 B1: gate pass print documents (read-only).
 *   mode=challan        Gate pass / delivery challan: pass details, invoices, 4 signature blocks
 *   mode=loading        Loading sheet: Σ base qty per product across the pass (Box + Loose when packaging_uom
 *                       is ON), bonus shown separately; optional &by=customer|salesman breakdown
 *   mode=godown         Godown picking summary: warehouse → category → product
 *   mode=packlist       Packing list: every invoice with its lines
 *   mode=bulk_invoices  Every invoice on the pass, one per page — needs gate_pass AND receipt_print (else 403);
 *                       uses the same sheet as sales/invoice_print.php (header / footer labels, formats).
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
$mode = (string)($_GET['mode'] ?? 'challan');
$modes = ['challan' => 'Gate Pass / Delivery Challan', 'loading' => 'Loading Sheet', 'godown' => 'Godown Picking Summary',
          'packlist' => 'Packing List', 'bulk_invoices' => 'Invoices'];
if (!isset($modes[$mode])) {
    $mode = 'challan';
}
require_access($mode === 'bulk_invoices' ? 'inventory.gate_passes.bulk_invoices' : 'inventory.gate_passes.print');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$id  = (int)($_GET['id'] ?? 0);
$g = $pdo->prepare('SELECT gp.*, w.name AS warehouse_name, cu.name AS created_by_name
                      FROM gate_passes gp
                      JOIN warehouses w ON w.id = gp.warehouse_id AND w.company_id = gp.company_id
                      LEFT JOIN users cu ON cu.id = gp.created_by
                     WHERE gp.id = ? AND gp.company_id = ? LIMIT 1');
$g->execute([$id, $cid]);
$gp = $g->fetch(PDO::FETCH_ASSOC);
if (!$gp) {
    http_response_code(404);
    exit('Gate pass not found.');
}

// ── bulk invoices: standalone document, one invoice sheet per page ─────────────
if ($mode === 'bulk_invoices') {
    require_once __DIR__ . '/../../includes/invoice_print_render.php';
    $formats = invoice_print_formats($cid);
    if (!$formats) {
        http_response_code(403);
        exit('All print formats are switched off for your company.');
    }
    $format = (string)($_GET['format'] ?? '');
    if ($format !== '' && !isset($formats[$format])) {
        http_response_code(403);
        exit('This print format is switched off for your company.');
    }
    if ($format === '') {
        $format = (string)array_key_first($formats);
    }
    $ids = $pdo->prepare('SELECT invoice_id FROM gate_pass_items WHERE gate_pass_id = ? AND company_id = ? ORDER BY invoice_id');
    $ids->execute([$id, $cid]);
    $sheets = [];
    $skipped = 0;
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $n => $iid) {
        $doc = invoice_print_sheet($pdo, $cid, (int)$iid, $format);
        if ($doc === null) {
            $skipped++;
            continue;
        }
        $sheets[] = str_replace('id="printSheet"', 'id="printSheet-' . (int)$iid . '" data-invoice-id="' . (int)$iid . '"', $doc['html']);
    }
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    ?><!doctype html>
<html lang="en" data-format="<?= $h($format) ?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $h($gp['gp_number']) ?> · Invoices</title>
<style>
<?= invoice_print_css($format) ?>
.sheet + .sheet { break-before: page; page-break-before: always; }
@media screen { .sheet + .sheet { margin-top: 24px; } }
</style>
</head>
<body>
<div class="toolbar" role="toolbar" aria-label="Print options">
    <a href="gate_pass_view.php?id=<?= (int)$id ?>">← <?= $h($gp['gp_number']) ?></a>
    <span><?= count($sheets) ?> invoice<?= count($sheets) === 1 ? '' : 's' ?><?= $skipped ? ' · ' . $skipped . ' outside your scope' : '' ?></span>
    <span class="sp"></span>
    <?php foreach ($formats as $k => $lbl): ?>
    <a href="gate_pass_print.php?id=<?= (int)$id ?>&amp;mode=bulk_invoices&amp;format=<?= $h($k) ?>" class="fmt-btn<?= $k === $format ? ' on' : '' ?>"><?= $h($lbl) ?></a>
    <?php endforeach; ?>
    <button type="button" onclick="window.print()">Print</button>
</div>
<?= implode("\n", $sheets) ?>
</body>
</html>
<?php
    exit;
}

// ── operational documents ──────────────────────────────────────────────────
$lines = gate_pass_lines($pdo, $cid, $id);
$packMap = gate_pass_pack_map($pdo, $cid, array_column($lines, 'product_id'));
$show_pack = !empty(feature_flag($cid, 'packaging_uom'));
$fq = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ','), '0'), '.');
$split = fn(float $q, int $pid) => gate_pass_split($q, $packMap[$pid] ?? null);
$by = in_array($_GET['by'] ?? '', ['customer', 'salesman'], true) ? (string)$_GET['by'] : '';

$invoices = [];
foreach ($lines as $l) {
    $invoices[(int)$l['invoice_id']] ??= ['no' => $l['invoice_number'], 'date' => $l['invoice_date'], 'customer' => $l['customer_name'], 'salesman' => $l['salesman'], 'lines' => []];
    $invoices[(int)$l['invoice_id']]['lines'][] = $l;
}
$tot = $pdo->prepare('SELECT i.id, i.total_amount FROM gate_pass_items gpi JOIN invoices i ON i.id = gpi.invoice_id AND i.company_id = gpi.company_id WHERE gpi.gate_pass_id = ? AND gpi.company_id = ?');
$tot->execute([$id, $cid]);
$invTotals = $tot->fetchAll(PDO::FETCH_KEY_PAIR);

$agg = [];      // product → totals (+ breakdown)
foreach ($lines as $l) {
    $pid = (int)$l['product_id'];
    $agg[$pid] ??= ['name' => $l['product_name'], 'sku' => $l['sku'], 'category' => $l['category_name'], 'uom' => $l['base_uom'], 'qty' => 0.0, 'bonus' => 0.0, 'by' => []];
    $agg[$pid]['qty'] += (float)$l['qty'];
    $agg[$pid]['bonus'] += (float)$l['bonus_qty'];
    if ($by !== '') {
        $k = $by === 'customer' ? (string)$l['customer_name'] : ((string)$l['salesman'] !== '' ? (string)$l['salesman'] : '—');
        $agg[$pid]['by'][$k] = ($agg[$pid]['by'][$k] ?? 0.0) + (float)$l['qty'] + (float)$l['bonus_qty'];
    }
}
uasort($agg, fn($a, $b) => [$a['category'], $a['name']] <=> [$b['category'], $b['name']]);

$page_title = $modes[$mode] . ' ' . $gp['gp_number'];
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<style>
.doc-sheet .mdms-print-letterhead { display: block !important; }
.doc-sheet { max-width: 210mm; }
.sig-row { display: flex; flex-wrap: wrap; gap: 18px; margin-top: 48px; }
.sig-row > div { flex: 1 1 120px; border-top: 1px solid #333; padding-top: 4px; text-align: center; font-size: .8rem; color: #555; }
.inv-block { break-inside: avoid; }
@media print {
  @page { size: A4; margin: 10mm; }
  .no-print, .sidebar, nav.navbar, #sidebar { display: none !important; }
  .doc-sheet { max-width: none; box-shadow: none !important; border: 0 !important; }
  .table { font-size: 11px; }
}
</style>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3 no-print d-print-none">
  <a href="gate_pass_view.php?id=<?= (int)$id ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i><?= e($gp['gp_number']) ?></a>
  <div class="btn-group btn-group-sm flex-wrap" role="group" aria-label="Document">
    <?php foreach (['challan' => 'Challan', 'loading' => 'Loading Sheet', 'godown' => 'Godown Summary', 'packlist' => 'Packing List'] as $m => $lbl): ?>
    <a class="btn btn-outline-primary<?= $m === $mode ? ' active' : '' ?>" href="?id=<?= (int)$id ?>&amp;mode=<?= $m ?>"><?= $lbl ?></a>
    <?php endforeach; ?>
  </div>
  <?php if ($mode === 'loading'): ?>
  <div class="btn-group btn-group-sm" role="group" aria-label="Breakdown">
    <a class="btn btn-outline-secondary<?= $by === '' ? ' active' : '' ?>" href="?id=<?= (int)$id ?>&amp;mode=loading">Totals</a>
    <a class="btn btn-outline-secondary<?= $by === 'customer' ? ' active' : '' ?>" href="?id=<?= (int)$id ?>&amp;mode=loading&amp;by=customer">By customer</a>
    <a class="btn btn-outline-secondary<?= $by === 'salesman' ? ' active' : '' ?>" href="?id=<?= (int)$id ?>&amp;mode=loading&amp;by=salesman">By salesman</a>
  </div>
  <?php endif; ?>
  <button type="button" class="btn btn-primary btn-sm" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
</div>

<div class="card shadow-sm doc-sheet" id="gpDoc" data-mode="<?= e($mode) ?>">
  <div class="card-body">
    <?= render_print_letterhead($pdo, $cid, $modes[$mode], $gp['gp_number'] . ' · ' . date('d-M-Y', strtotime((string)$gp['gp_date']))) ?>
    <div class="row g-2 my-2 small">
      <div class="col-6 col-md-3"><div class="text-muted">Gate pass</div><div class="fw-600"><?= e($gp['gp_number']) ?></div></div>
      <div class="col-6 col-md-3"><div class="text-muted">Date</div><div class="fw-600"><?= e(date('d-M-Y', strtotime((string)$gp['gp_date']))) ?></div></div>
      <div class="col-6 col-md-3"><div class="text-muted">Warehouse</div><div class="fw-600"><?= e($gp['warehouse_name']) ?></div></div>
      <div class="col-6 col-md-3"><div class="text-muted">Status</div><div class="fw-600"><?= e(ucfirst((string)$gp['status'])) ?></div></div>
      <?php if ($mode === 'challan'): ?>
      <div class="col-6 col-md-3"><div class="text-muted">Driver</div><div><?= e((string)($gp['driver_name'] ?? '')) ?: '—' ?></div></div>
      <div class="col-6 col-md-3"><div class="text-muted">Vehicle</div><div><?= e((string)($gp['vehicle_no'] ?? '')) ?: '—' ?></div></div>
      <div class="col-6 col-md-3"><div class="text-muted">Receiver</div><div><?= e((string)($gp['receiver_name'] ?? '')) ?: '—' ?></div></div>
      <div class="col-6 col-md-3"><div class="text-muted">Invoices</div><div><?= count($invoices) ?></div></div>
      <?php endif; ?>
    </div>

<?php if ($mode === 'challan'): ?>
    <div class="table-responsive">
    <table class="table table-sm table-bordered mb-0" id="docTable">
      <thead class="table-light"><tr><th style="width:5%">#</th><th>Invoice</th><th>Date</th><th>Customer</th><th class="text-end">Units</th><th class="text-end">Value</th></tr></thead>
      <tbody>
      <?php $n = 0; $vt = 0.0; foreach ($invoices as $iid => $inv): $n++; $u = array_sum(array_map(fn($l) => (float)$l['qty'] + (float)$l['bonus_qty'], $inv['lines'])); $vt += (float)($invTotals[$iid] ?? 0); ?>
        <tr><td><?= $n ?></td><td class="fw-600"><?= e($inv['no']) ?></td><td><?= e(date('d-M-Y', strtotime((string)$inv['date']))) ?></td><td><?= e($inv['customer']) ?></td>
            <td class="text-end"><?= $fq($u) ?></td><td class="text-end"><?= number_format((float)($invTotals[$iid] ?? 0), 2) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="fw-600"><td colspan="5">Total value</td><td class="text-end"><?= number_format($vt, 2) ?></td></tr></tfoot>
    </table>
    </div>
    <?php if (!empty($gp['notes'])): ?><p class="small mt-2 mb-0"><strong>Notes:</strong> <?= nl2br(e((string)$gp['notes'])) ?></p><?php endif; ?>
    <div class="sig-row"><div>Prepared by<?= !empty($gp['created_by_name']) ? ': ' . e((string)$gp['created_by_name']) : '' ?></div><div>Checked by</div><div>Gate security</div><div>Receiver</div></div>

<?php elseif ($mode === 'loading'): ?>
    <div class="table-responsive">
    <table class="table table-sm table-bordered mb-0" id="docTable">
      <thead class="table-light"><tr><th>Product</th><th class="text-end">Qty (base)</th><?php if ($show_pack): ?><th class="text-end">Box + Loose</th><?php endif; ?><th class="text-end">Bonus</th><th class="text-end">Total to load</th></tr></thead>
      <tbody>
      <?php $tq = $tb = 0.0; foreach ($agg as $pid => $a): $tq += $a['qty']; $tb += $a['bonus']; ?>
        <tr data-product-id="<?= (int)$pid ?>"><td><?= e($a['name']) ?><?php if (!empty($a['sku'])): ?> <span class="small text-muted"><?= e($a['sku']) ?></span><?php endif; ?></td>
            <td class="text-end"><?= $fq($a['qty']) ?> <span class="small text-muted"><?= e((string)$a['uom']) ?></span></td>
            <?php if ($show_pack): ?><td class="text-end"><?= e($split($a['qty'], (int)$pid)) ?></td><?php endif; ?>
            <td class="text-end"><?= $a['bonus'] > 0 ? $fq($a['bonus']) : '—' ?></td>
            <td class="text-end fw-600"><?= e($split($a['qty'] + $a['bonus'], (int)$pid)) ?></td></tr>
        <?php if ($by !== ''): foreach ($a['by'] as $k => $q): ?>
        <tr class="small text-muted"><td class="ps-4">↳ <?= e($k) ?></td><td class="text-end" colspan="<?= $show_pack ? 3 : 2 ?>"></td><td class="text-end"><?= e($split($q, (int)$pid)) ?></td></tr>
        <?php endforeach; endif; ?>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="fw-600"><td>Total base units</td><td class="text-end"><?= $fq($tq) ?></td><?php if ($show_pack): ?><td></td><?php endif; ?><td class="text-end"><?= $fq($tb) ?></td><td class="text-end" id="loadTotal"><?= $fq($tq + $tb) ?></td></tr></tfoot>
    </table>
    </div>
    <div class="sig-row"><div>Loaded by</div><div>Checked by</div><div>Driver</div></div>

<?php elseif ($mode === 'godown'): ?>
    <h2 class="h6 mt-2"><?= e($gp['warehouse_name']) ?></h2>
    <div class="table-responsive">
    <table class="table table-sm table-bordered mb-0" id="docTable">
      <thead class="table-light"><tr><th>Product</th><th class="text-end">Qty (base)</th><?php if ($show_pack): ?><th class="text-end">Box + Loose</th><?php endif; ?><th class="text-end">Bonus</th><th class="text-end">Pick total</th><th style="width:12%">Picked ✓</th></tr></thead>
      <tbody>
      <?php $cat = null; foreach ($agg as $pid => $a): if ($a['category'] !== $cat): $cat = $a['category']; ?>
        <tr class="table-light"><td colspan="<?= $show_pack ? 6 : 5 ?>" class="fw-600"><?= e((string)$cat) ?></td></tr>
      <?php endif; ?>
        <tr><td class="ps-3"><?= e($a['name']) ?></td><td class="text-end"><?= $fq($a['qty']) ?></td>
            <?php if ($show_pack): ?><td class="text-end"><?= e($split($a['qty'], (int)$pid)) ?></td><?php endif; ?>
            <td class="text-end"><?= $a['bonus'] > 0 ? $fq($a['bonus']) : '—' ?></td><td class="text-end fw-600"><?= e($split($a['qty'] + $a['bonus'], (int)$pid)) ?></td><td></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <div class="sig-row"><div>Picked by</div><div>Store keeper</div></div>

<?php else: ?>
    <?php foreach ($invoices as $iid => $inv): ?>
    <div class="inv-block mb-3" data-invoice-id="<?= (int)$iid ?>">
      <div class="d-flex flex-wrap justify-content-between small fw-600 border-bottom pb-1 mb-1"><span><?= e($inv['no']) ?> · <?= e($inv['customer']) ?></span><span><?= e(date('d-M-Y', strtotime((string)$inv['date']))) ?></span></div>
      <div class="table-responsive">
      <table class="table table-sm mb-0">
        <thead><tr><th>Product</th><th class="text-end">Qty</th><?php if ($show_pack): ?><th class="text-end">Box + Loose</th><?php endif; ?><th class="text-end">Bonus</th></tr></thead>
        <tbody>
        <?php foreach ($inv['lines'] as $l): ?>
          <tr><td><?= e($l['product_name']) ?></td><td class="text-end"><?= $fq($l['qty']) ?></td>
              <?php if ($show_pack): ?><td class="text-end"><?= e($split((float)$l['qty'], (int)$l['product_id'])) ?></td><?php endif; ?>
              <td class="text-end"><?= (float)$l['bonus_qty'] > 0 ? $fq($l['bonus_qty']) : '—' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </div>
    <?php endforeach; ?>
    <div class="sig-row"><div>Packed by</div><div>Checked by</div><div>Receiver</div></div>
<?php endif; ?>
  </div>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
