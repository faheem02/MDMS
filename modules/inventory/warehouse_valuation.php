<?php
/**
 * modules/inventory/warehouse_valuation.php — v13.7 B1: Per-Warehouse Stock Valuation (read-only).
 *
 * Gate: warehouse_valuation flag (requires_flag warehouse_multi, resolved by feature_flag()) + inventory.view.
 * Values stock_levels × products.avg_cost per warehouse — INCLUDING inactive products that still hold stock —
 * with Box + Loose split when packaging_uom is ON. The footer reconciles company-wide:
 *   Σ stock_levels × avg_cost  ·  stock ledger Σ ROUND((in − out) × unit_cost, 4)  ·  GL 1300 balance.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/gate_pass_engine.php';   // gate_pass_pack_map / gate_pass_split helpers

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('inventory.warehouse_valuation');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

$f_wh  = (int)($_GET['warehouse_id'] ?? 0);
$f_cat = (int)($_GET['category_id'] ?? 0);
$f_q   = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);

$whs = $pdo->prepare('SELECT id, name, is_active, is_default FROM warehouses WHERE company_id = ? ORDER BY is_default DESC, name');
$whs->execute([$cid]);
$warehouses = $whs->fetchAll(PDO::FETCH_ASSOC);
$cats = $pdo->prepare('SELECT id, name FROM categories WHERE company_id = ? ORDER BY name');
$cats->execute([$cid]);
$categories = $cats->fetchAll(PDO::FETCH_ASSOC);

$sql = "SELECT w.id AS warehouse_id, w.name AS warehouse_name, w.is_active AS wh_active,
               p.id AS product_id, p.sku, p.name AS product_name, p.is_active AS product_active,
               COALESCE(cat.name, 'Uncategorised') AS category_name, bu.name AS base_uom,
               sl.qty_on_hand, p.avg_cost, ROUND(sl.qty_on_hand * p.avg_cost, 4) AS value
          FROM stock_levels sl
          JOIN warehouses w ON w.id = sl.warehouse_id AND w.company_id = sl.company_id
          JOIN products p ON p.id = sl.product_id AND p.company_id = sl.company_id
          LEFT JOIN categories cat ON cat.id = p.category_id AND cat.company_id = p.company_id
          LEFT JOIN units_of_measure bu ON bu.id = p.base_uom_id
         WHERE sl.company_id = ? AND ABS(sl.qty_on_hand) > 0.0001";
$args = [$cid];
if ($f_wh > 0)  { $sql .= ' AND sl.warehouse_id = ?'; $args[] = $f_wh; }
if ($f_cat > 0) { $sql .= ' AND p.category_id = ?'; $args[] = $f_cat; }
if ($f_q !== '') { $sql .= ' AND (p.name LIKE ? OR p.sku LIKE ?)'; $args[] = '%' . $f_q . '%'; $args[] = '%' . $f_q . '%'; }
$st = $pdo->prepare($sql . ' ORDER BY w.is_default DESC, w.name, category_name, p.name');
$st->execute($args);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$packMap = gate_pass_pack_map($pdo, $cid, array_column($rows, 'product_id'));
$show_pack = !empty(feature_flag($cid, 'packaging_uom'));
$byWh = [];
foreach ($rows as $r) {
    $byWh[(int)$r['warehouse_id']]['name'] = $r['warehouse_name'];
    $byWh[(int)$r['warehouse_id']]['active'] = (int)$r['wh_active'];
    $byWh[(int)$r['warehouse_id']]['rows'][] = $r;
}

// Company-wide reconciliation (independent of the filters)
$rc = $pdo->prepare(
    "SELECT
        (SELECT COALESCE(SUM(ROUND(sl.qty_on_hand * p.avg_cost, 4)), 0) FROM stock_levels sl
           JOIN products p ON p.id = sl.product_id AND p.company_id = sl.company_id WHERE sl.company_id = ?) AS levels_value,
        (SELECT COALESCE(SUM(ROUND((qty_in - qty_out) * COALESCE(unit_cost, 0), 4)), 0) FROM stock_ledger WHERE company_id = ?) AS ledger_value,
        (SELECT COALESCE(SUM(l.debit - l.credit), 0) FROM journal_entry_lines l
           JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id
          WHERE l.company_id = ? AND a.account_code = '1300') AS gl_1300,
        (SELECT COUNT(*) FROM (SELECT s.product_id, s.warehouse_id, s.qty_on_hand,
                                      (SELECT COALESCE(SUM(x.qty_in - x.qty_out), 0) FROM stock_ledger x
                                        WHERE x.company_id = s.company_id AND x.product_id = s.product_id AND x.warehouse_id = s.warehouse_id) AS lq
                                 FROM stock_levels s WHERE s.company_id = ?) t WHERE ABS(t.qty_on_hand - t.lq) > 0.0001) AS qty_mismatches"
);
$rc->execute([$cid, $cid, $cid, $cid]);
$rec = $rc->fetch(PDO::FETCH_ASSOC);
$var_gl     = round((float)$rec['gl_1300'] - (float)$rec['ledger_value'], 4);
$var_levels = round((float)$rec['levels_value'] - (float)$rec['ledger_value'], 4);
$filtered   = $f_wh > 0 || $f_cat > 0 || $f_q !== '';

$fq = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ','), '0'), '.');
$page_title = 'Stock Valuation by Warehouse';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, $cid, 'Stock Valuation by Warehouse', 'As of ' . date('d-M-Y') . ($filtered ? ' · filtered' : ''));
?>
<style>
@media print {
  .no-print, .sidebar, nav.navbar, #sidebar { display: none !important; }
  .card { border: 0 !important; box-shadow: none !important; }
  .table { font-size: 11px; }
  .wh-block { break-inside: avoid; }
}
</style>
<div class="page-header d-flex flex-wrap align-items-center justify-content-between gap-2 no-print d-print-none">
  <h1 class="page-title mb-0"><i class="bi bi-cash-stack me-2 text-gold"></i>Stock Valuation by Warehouse</h1>
  <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
</div>

<form method="get" class="card shadow-sm mb-3 no-print d-print-none" id="valFilters">
  <div class="card-body d-flex flex-wrap gap-2 align-items-end">
    <div><label class="form-label small mb-1" for="fWh">Warehouse</label>
      <select class="form-select form-select-sm" name="warehouse_id" id="fWh"><option value="0">All warehouses</option>
        <?php foreach ($warehouses as $w): ?><option value="<?= (int)$w['id'] ?>" <?= $f_wh === (int)$w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?><?= (int)$w['is_active'] ? '' : ' (archived)' ?></option><?php endforeach; ?>
      </select></div>
    <div><label class="form-label small mb-1" for="fCat">Category</label>
      <select class="form-select form-select-sm" name="category_id" id="fCat"><option value="0">All categories</option>
        <?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $f_cat === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
      </select></div>
    <div><label class="form-label small mb-1" for="fQ">Product</label>
      <input type="search" class="form-control form-control-sm" name="q" id="fQ" value="<?= e($f_q) ?>" placeholder="Name or SKU"></div>
    <button class="btn btn-primary btn-sm">Apply</button>
    <?php if ($filtered): ?><a class="btn btn-link btn-sm" href="warehouse_valuation.php">Clear</a><?php endif; ?>
  </div>
</form>

<?php if (!$byWh): ?>
<div class="card shadow-sm mb-3"><div class="card-body text-muted">No stock on hand<?= $filtered ? ' for these filters' : '' ?>.</div></div>
<?php endif; ?>

<?php $grandQty = 0.0; $grandVal = 0.0; foreach ($byWh as $wid => $w): $subQty = 0.0; $subVal = 0.0; ?>
<div class="card shadow-sm mb-3 wh-block" data-warehouse-id="<?= (int)$wid ?>">
  <div class="card-header d-flex justify-content-between align-items-center">
    <span class="fw-600"><i class="bi bi-building me-1"></i><?= e($w['name']) ?><?= $w['active'] ? '' : ' <span class="badge bg-secondary ms-1">Archived</span>' ?></span>
    <span class="small text-muted"><?= count($w['rows']) ?> product<?= count($w['rows']) === 1 ? '' : 's' ?></span>
  </div>
  <div class="table-responsive">
    <table class="table table-sm mb-0 align-middle">
      <thead><tr><th>Product</th><th>Category</th><th class="text-end">Base Qty</th><?php if ($show_pack): ?><th class="text-end">Box + Loose</th><?php endif; ?><th class="text-end">Avg Cost</th><th class="text-end">Valuation</th></tr></thead>
      <tbody>
      <?php foreach ($w['rows'] as $r): $subQty += (float)$r['qty_on_hand']; $subVal += (float)$r['value']; ?>
        <tr<?= (int)$r['product_active'] ? '' : ' class="table-warning" data-inactive-product="1"' ?>>
          <td><?= e($r['product_name']) ?><?php if (!empty($r['sku'])): ?> <span class="small text-muted"><?= e($r['sku']) ?></span><?php endif; ?>
              <?= (int)$r['product_active'] ? '' : ' <span class="badge bg-warning text-dark">Inactive</span>' ?></td>
          <td class="small"><?= e($r['category_name']) ?></td>
          <td class="text-end"><?= $fq($r['qty_on_hand']) ?> <span class="small text-muted"><?= e((string)$r['base_uom']) ?></span></td>
          <?php if ($show_pack): ?><td class="text-end small"><?= e(gate_pass_split((float)$r['qty_on_hand'], $packMap[(int)$r['product_id']] ?? null)) ?></td><?php endif; ?>
          <td class="text-end"><?= number_format((float)$r['avg_cost'], 4) ?></td>
          <td class="text-end"><?= number_format((float)$r['value'], 2) ?></td>
        </tr>
      <?php endforeach; $grandQty += $subQty; $grandVal += $subVal; ?>
      </tbody>
      <tfoot><tr class="fw-600"><td colspan="2">Subtotal — <?= e($w['name']) ?></td><td class="text-end"><?= $fq($subQty) ?></td><?php if ($show_pack): ?><td></td><?php endif; ?><td></td>
        <td class="text-end" data-subtotal="<?= number_format($subVal, 4, '.', '') ?>"><?= number_format($subVal, 2) ?></td></tr></tfoot>
    </table>
  </div>
</div>
<?php endforeach; ?>

<?php if ($byWh): ?>
<div class="card shadow-sm mb-3"><div class="card-body d-flex justify-content-between fw-700">
  <span>Total<?= $filtered ? ' (filtered)' : '' ?> — <?= count($byWh) ?> warehouse<?= count($byWh) === 1 ? '' : 's' ?></span>
  <span id="valGrandTotal" data-value="<?= number_format($grandVal, 4, '.', '') ?>">PKR <?= number_format($grandVal, 2) ?></span>
</div></div>
<?php endif; ?>

<div class="card shadow-sm mb-3 wh-block" id="glReconciliation">
  <div class="card-header fw-600"><i class="bi bi-check2-square me-1"></i>GL 1300 Reconciliation <span class="small text-muted fw-normal">— company-wide, all warehouses<?= $filtered ? ', ignores the filters above' : '' ?></span></div>
  <div class="table-responsive">
  <table class="table table-sm mb-0">
    <tbody>
      <tr><td>Total stock levels valuation (Σ qty × avg cost)</td><td class="text-end" data-k="levels"><?= number_format((float)$rec['levels_value'], 4) ?></td></tr>
      <tr><td>Stock ledger valuation (Σ (in − out) × unit cost)</td><td class="text-end" data-k="ledger"><?= number_format((float)$rec['ledger_value'], 4) ?></td></tr>
      <tr><td>GL account 1300 (Inventory) balance</td><td class="text-end" data-k="gl"><?= number_format((float)$rec['gl_1300'], 4) ?></td></tr>
      <tr class="fw-700"><td>Variance — GL 1300 vs stock ledger</td>
        <td class="text-end <?= abs($var_gl) < 0.0001 ? 'text-success' : 'text-danger' ?>" id="varGl" data-variance="<?= number_format($var_gl, 4, '.', '') ?>"><?= number_format($var_gl, 4) ?></td></tr>
      <tr><td>Variance — stock levels vs stock ledger <span class="small text-muted">(average-cost rounding)</span></td>
        <td class="text-end <?= abs($var_levels) < 0.0001 ? 'text-success' : (abs($var_levels) < 0.05 ? 'text-warning' : 'text-danger') ?>" id="varLevels" data-variance="<?= number_format($var_levels, 4, '.', '') ?>"><?= number_format($var_levels, 4) ?></td></tr>
      <tr><td>Warehouse quantity check (stock levels = Σ stock ledger)</td>
        <td class="text-end <?= (int)$rec['qty_mismatches'] === 0 ? 'text-success' : 'text-danger' ?>" id="qtyCheck" data-mismatches="<?= (int)$rec['qty_mismatches'] ?>"><?= (int)$rec['qty_mismatches'] === 0 ? 'All match' : (int)$rec['qty_mismatches'] . ' mismatch(es)' ?></td></tr>
    </tbody>
  </table>
  </div>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
