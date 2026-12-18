<?php
/**
 * modules/inventory/transfer_print.php — v13.7 B1: printable Stock Transfer Note (read-only, A4 / A5).
 * Gate: warehouse_multi + (inventory.adjust | inventory.transfer) — the same rule as the transfer screens.
 * Independent of receipt_print. Packs + Loose column only when packaging_uom is ON.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/gate_pass_engine.php';   // pack map / split helpers

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('inventory.transfer_print');

$pdo  = get_pdo();
$cid  = (int)$_SESSION['company_id'];
$id   = (int)($_GET['id'] ?? 0);
$size = ($_GET['size'] ?? 'a4') === 'a5' ? 'a5' : 'a4';

$t = $pdo->prepare('SELECT t.*, fw.name AS from_name, tw.name AS to_name, cu.name AS created_by_name, du.name AS completed_by_name
                      FROM stock_transfers t
                      JOIN warehouses fw ON fw.id = t.from_warehouse_id AND fw.company_id = t.company_id
                      JOIN warehouses tw ON tw.id = t.to_warehouse_id AND tw.company_id = t.company_id
                      LEFT JOIN users cu ON cu.id = t.created_by
                      LEFT JOIN users du ON du.id = t.completed_by
                     WHERE t.id = ? AND t.company_id = ? LIMIT 1');
$t->execute([$id, $cid]);
$tr = $t->fetch(PDO::FETCH_ASSOC);
if (!$tr) {
    http_response_code(404);
    flash('Transfer not found.', 'danger');
    header('Location: transfer_list.php');
    exit;
}
$it = $pdo->prepare('SELECT sti.product_id, sti.qty, p.name AS product_name, p.sku, bu.name AS base_uom
                       FROM stock_transfer_items sti
                       JOIN products p ON p.id = sti.product_id AND p.company_id = ?
                       LEFT JOIN units_of_measure bu ON bu.id = p.base_uom_id
                      WHERE sti.transfer_id = ? ORDER BY sti.id');
$it->execute([$cid, $id]);
$items = $it->fetchAll(PDO::FETCH_ASSOC);
$show_pack = !empty(feature_flag($cid, 'packaging_uom'));
$packMap = gate_pass_pack_map($pdo, $cid, array_column($items, 'product_id'));
$tr_ref = 'TR-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
$fq = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ','), '0'), '.');

$page_title = 'Transfer Note ' . $tr_ref;
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<style>
.doc-sheet .mdms-print-letterhead { display: block !important; }
.doc-sheet { max-width: <?= $size === 'a5' ? '148mm' : '210mm' ?>; }
.sig-row { display: flex; gap: 24px; margin-top: 48px; }
.sig-row > div { flex: 1; border-top: 1px solid #333; padding-top: 4px; text-align: center; font-size: .8rem; color: #555; }
@media print {
  @page { size: <?= $size === 'a5' ? 'A5' : 'A4' ?>; margin: 10mm; }
  .no-print, .sidebar, nav.navbar, #sidebar { display: none !important; }
  .doc-sheet { max-width: none; box-shadow: none !important; border: 0 !important; }
}
</style>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3 no-print d-print-none">
  <a href="transfer_form.php?id=<?= (int)$id ?>" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Back</a>
  <div class="btn-group btn-group-sm" role="group" aria-label="Paper size">
    <a class="btn btn-outline-primary<?= $size === 'a4' ? ' active' : '' ?>" href="?id=<?= (int)$id ?>&amp;size=a4">A4</a>
    <a class="btn btn-outline-primary<?= $size === 'a5' ? ' active' : '' ?>" href="?id=<?= (int)$id ?>&amp;size=a5">A5</a>
  </div>
  <button type="button" class="btn btn-primary btn-sm" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
</div>
<div class="card shadow-sm doc-sheet" id="transferNote">
  <div class="card-body">
    <?= render_print_letterhead($pdo, $cid, 'Stock Transfer Note', $tr_ref) ?>
    <div class="row g-2 my-2 small">
      <div class="col-6"><div class="text-muted">Transfer #</div><div class="fw-600"><?= e($tr_ref) ?></div></div>
      <div class="col-3"><div class="text-muted">Date</div><div class="fw-600"><?= e(date('d-M-Y', strtotime((string)$tr['transfer_date']))) ?></div></div>
      <div class="col-3"><div class="text-muted">Status</div><div class="fw-600"><?= e(ucfirst((string)$tr['status'])) ?></div></div>
      <div class="col-12"><div class="text-muted">From → To</div><div class="fw-600" id="trRoute"><?= e($tr['from_name']) ?> &rarr; <?= e($tr['to_name']) ?></div></div>
      <?php if (!empty($tr['notes'])): ?><div class="col-12"><div class="text-muted">Notes</div><div><?= nl2br(e((string)$tr['notes'])) ?></div></div><?php endif; ?>
    </div>
    <div class="table-responsive">
    <table class="table table-sm table-bordered mb-0" id="transferItems">
      <thead class="table-light"><tr><th style="width:5%">#</th><th>Product</th><th class="text-end">Base Qty</th><?php if ($show_pack): ?><th class="text-end">Packs + Loose</th><?php endif; ?></tr></thead>
      <tbody>
      <?php $tot = 0.0; foreach ($items as $i => $r): $tot += (float)$r['qty']; ?>
        <tr><td><?= $i + 1 ?></td><td><?= e($r['product_name']) ?><?php if (!empty($r['sku'])): ?> <span class="small text-muted"><?= e($r['sku']) ?></span><?php endif; ?></td>
            <td class="text-end"><?= $fq($r['qty']) ?> <span class="small text-muted"><?= e((string)$r['base_uom']) ?></span></td>
            <?php if ($show_pack): ?><td class="text-end"><?= e(gate_pass_split((float)$r['qty'], $packMap[(int)$r['product_id']] ?? null)) ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
      <?php if (!$items): ?><tr><td colspan="<?= $show_pack ? 4 : 3 ?>" class="text-muted">No items on this transfer.</td></tr><?php endif; ?>
      </tbody>
      <tfoot><tr class="fw-600"><td colspan="2">Total base units</td><td class="text-end"><?= $fq($tot) ?></td><?php if ($show_pack): ?><td></td><?php endif; ?></tr></tfoot>
    </table>
    </div>
    <div class="sig-row">
      <div>Prepared by<?= !empty($tr['created_by_name']) ? ': ' . e((string)$tr['created_by_name']) : '' ?></div>
      <div>Dispatched by</div>
      <div>Received by<?= !empty($tr['completed_by_name']) ? ': ' . e((string)$tr['completed_by_name']) : '' ?></div>
    </div>
  </div>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
