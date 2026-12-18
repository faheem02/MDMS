<?php
/**
 * modules/inventory/index.php — Stock Levels + Add Stock form
 * Two tabs: Stock Levels table and Add Stock entry.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/opening_stock_helper.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_login(); require_module('inventory'); require_permission('inventory.view');

$pdo       = get_pdo();
$cid       = (int)$_SESSION['company_id'];
$show_pack = !empty(feature_flag($cid, 'packaging_uom'));

// ── HANDLE POST ───────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── Bin Location Update ──────────────────────────────────────────────────
    if ($action === 'update_bin') {
        require_permission('inventory.adjust');
        $sl_id       = (int)($_POST['sl_id'] ?? 0);
        $bin_location = trim($_POST['bin_location'] ?? '');
        if ($sl_id > 0) {
            $pdo->prepare('UPDATE stock_levels SET bin_location = ? WHERE id = ? AND company_id = ?')
                ->execute([$bin_location ?: null, $sl_id, $cid]);
            flash('Bin location updated successfully.');
        } else {
            flash('Invalid stock level ID.', 'danger');
        }
        header('Location: index.php?tab=levels'); exit;
    }

    // ── v13 Step 1: "+ Adjust / Opening Stock" modal — two modes ───────────
    require_permission('inventory.adjust');
    if ($action === 'quick_adjust' && !feature_flag($cid, 'stock_adjustments')) {   // v14 LAW 2: flag OFF → 403
        http_response_code(403);
        exit('Stock adjustments are switched off for your company.');
    }
    $uid          = (int)$_SESSION['user_id'];
    $product_id   = (int)($_POST['product_id'] ?? 0);
    $warehouse_id = (int)($_POST['warehouse_id'] ?? 0);
    $qty          = (float)($_POST['qty'] ?? $_POST['qty_in'] ?? 0);
    $cost_raw     = trim((string)($_POST['unit_cost'] ?? ''));
    $cost_given   = $cost_raw !== '';                 // v14 FIN-L4: an explicit 0 is a real zero cost; blank = use catalogue cost
    $unit_cost    = (float)$cost_raw;
    $notes        = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500) ?: null;
    $entry_uom    = $show_pack ? (int)($_POST['entry_uom'] ?? 0) : 0;
    $mode         = $action === 'quick_adjust' ? 'quick_adjust' : 'opening';
    $back         = 'index.php?tab=levels';
    try {
        if ($mode === 'opening' && (float)($_POST['qty_out'] ?? 0) > 0) {
            throw new RuntimeException('Opening stock is Qty In only. Use Quick Stock Adjustment to remove stock.');
        }
        if ($product_id <= 0) {
            throw new RuntimeException('Choose a product.');
        }
        if (!is_finite($qty) || $qty <= 0) {
            throw new RuntimeException('Enter a quantity greater than 0.');
        }
        if ($cost_given && (!is_finite($unit_cost) || $unit_cost < 0)) {
            throw new RuntimeException('Unit cost cannot be negative.');
        }

        if ($mode === 'opening') {
            $pdo->beginTransaction();
            form_nonce_claim($pdo, $cid);
            $open_res = post_opening_stock($pdo, $cid, $uid, $product_id, $qty, [
                'warehouse_id' => $warehouse_id,
                'entry_uom_id' => $entry_uom,
                'unit_cost'    => $cost_given ? $unit_cost : null,
                'notes'        => $notes,
                'source'       => 'inventory_modal',
            ]);
            $pdo->commit();
            flash('Opening stock recorded: ' . rtrim(rtrim(number_format($open_res['base_qty'], 4, '.', ''), '0'), '.') . ' × ' . $open_res['product_name'] . ' at PKR ' . number_format($open_res['unit_cost'], 4) . ' per unit'
                . ($open_res['cost_given'] ? '' : ' (catalogue cost — no cost was entered)') . '.', 'success');
        } else {
            // Single-warehouse shops always use the default warehouse
            if (!feature_flag($cid, 'warehouse_multi') || $warehouse_id <= 0) {
                $dw = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1');
                $dw->execute([$cid]);
                $warehouse_id = (int)$dw->fetchColumn();
            }
            // Entry unit: packaging -> base units only when packaging_uom is ON
            if ($show_pack && $entry_uom > 0) {
                $cs = $pdo->prepare('SELECT to_uom_id, factor FROM product_uom_conversions WHERE product_id = ? AND company_id = ? LIMIT 1');
                $cs->execute([$product_id, $cid]);
                $uom_conv = $cs->fetch();
                if ($uom_conv && $entry_uom === (int)$uom_conv['to_uom_id']) {
                    $factor = max(1.0, (float)$uom_conv['factor']);
                    $qty *= $factor;
                }
            }

            $pdo->beginTransaction();
            form_nonce_claim($pdo, $cid);
            assert_tenant_warehouse($pdo, $cid, $warehouse_id); // SEC-04
            $pn = $pdo->prepare('SELECT name FROM products WHERE id = ? AND company_id = ? AND is_active = 1');
            $pn->execute([$product_id, $cid]);
            $pname = $pn->fetchColumn();
            if ($pname === false) {
                throw new RuntimeException('Product not found.');
            }
            $reasons = ['damaged' => 'damage', 'expired' => 'expiry', 'lost' => 'shrinkage', 'correction' => 'other'];
            $reason = (string)($_POST['reason'] ?? '');
            if (!isset($reasons[$reason])) {
                throw new RuntimeException('Choose a reason (Damaged, Expired, Lost / Shrinkage or Correction).');
            }
            $dir = (string)($_POST['direction'] ?? 'out');
            if ($dir === 'in' && $reason !== 'correction') {
                throw new RuntimeException('Only a Correction can add stock.');
            }
            $in = $dir === 'in';
            if (!feature_flag($cid, 'stock_adjustments')) {
                throw new RuntimeException('Stock adjustments are switched off for your company.');
            }
            // A posted adjustment document keeps the history (Recent adjustments, adjustments list)
            $pdo->prepare("INSERT INTO stock_adjustments (company_id, warehouse_id, adjustment_date, reason_code, notes, status, created_by, created_at)
                           VALUES (?, ?, CURDATE(), ?, ?, 'posted', ?, NOW())")
                ->execute([$cid, $warehouse_id, $reasons[$reason], $notes ?? ('Quick adjustment: ' . $reason), $uid]);
            $adj_id = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO stock_adjustment_items (adjustment_id, product_id, qty_in, qty_out) VALUES (?, ?, ?, ?)')
                ->execute([$adj_id, $product_id, $in ? $qty : 0, $in ? 0 : $qty]);
            $ref = 'ADJ-' . str_pad((string)$adj_id, 6, '0', STR_PAD_LEFT);
            $memo = 'Stock adjustment ' . $ref . ' (' . $reason . ')';
            post_stock_movement($pdo, $product_id, $warehouse_id, $in ? 'adjustment_in' : 'adjustment_out', $in ? $qty : 0.0, $in ? 0.0 : $qty,
                'adjustment', $adj_id, ['memo' => $memo, 'notes' => $notes, 'created_by' => $uid]);
            $uc = last_stock_movement_cost();
            $je = post_inventory_valuation($pdo, $cid, [['product_id' => $product_id, 'qty_in' => $in ? $qty : 0, 'qty_out' => $in ? 0 : $qty, 'unit_cost' => $uc]],
                'stock_adjustment', $adj_id, $memo, $uid, '5100');   // 1300 vs 5100 Inventory Shrinkage & Loss
            audit_event($pdo, $cid, $uid, 'stock_adjustment_post', 'stock_adjustment', $adj_id, null,
                ['mode' => 'quick', 'reason' => $reason, 'product_id' => $product_id, 'qty_in' => $in ? $qty : 0, 'qty_out' => $in ? 0 : $qty, 'unit_cost' => $uc, 'journal_id' => $je]);
            $pdo->commit();
            flash($ref . ' posted: ' . ($in ? '+' : '−') . rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.') . ' × ' . $pname . '.', 'success');
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash($e->getMessage(), 'danger');
    }
    header('Location: ' . $back); exit;
}

// Multi-warehouse filter
$filter_wh = (int)($_GET['warehouse_id'] ?? 0);
$multi_wh  = feature_flag($cid, 'warehouse_multi');

// ── Stock Levels ──────────────────────────────────────────────────────────────
$levelsSQL = '
    SELECT sl.id AS sl_id, p.id AS product_id, p.name AS product_name, p.sku,
           w.name AS warehouse_name, w.id AS warehouse_id,
           sl.qty_on_hand, p.reorder_level,
           sl.bin_location
    FROM stock_levels sl
    JOIN products   p ON p.id = sl.product_id
    JOIN warehouses w ON w.id = sl.warehouse_id
    WHERE sl.company_id = ?';
$levelsParams = [$cid];
if ($filter_wh > 0) {
    $levelsSQL    .= ' AND sl.warehouse_id = ?';
    $levelsParams[] = $filter_wh;
}
$levelsSQL .= ' ORDER BY p.name, w.name';
$levels = $pdo->prepare($levelsSQL);
$levels->execute($levelsParams);
$stock_rows = $levels->fetchAll();

// Products dropdown (with UoM profiles)
$prods = $pdo->prepare('
    SELECT p.id, p.name, p.sku,
           bu.id AS base_id, bu.name AS base_name,
           pu.id AS pack_id, pu.name AS pack_name,
           COALESCE(puc.factor, 1) AS factor
    FROM products p
    LEFT JOIN units_of_measure bu ON bu.id = p.base_uom_id
    LEFT JOIN product_uom_conversions puc ON puc.product_id = p.id AND puc.company_id = p.company_id
    LEFT JOIN units_of_measure pu ON pu.id = puc.to_uom_id
    WHERE p.company_id=? AND p.is_active=1
    ORDER BY p.name
');
$prods->execute([$cid]); $prod_opts = $prods->fetchAll();

// Warehouses dropdown
$whs = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id=? AND is_active=1 ORDER BY is_default DESC, name');
$whs->execute([$cid]); $wh_opts = $whs->fetchAll();
$default_wh = !empty($wh_opts) ? $wh_opts[0]['id'] : 0;

$active_tab = 'levels'; // v13: single screen; entry happens in the modal
$can_adjust_ui = user_can('inventory.adjust');
$can_quick_adj = $can_adjust_ui && feature_flag($cid, 'stock_adjustments');   // v14 LAW 2
$has_opening = [];
foreach ($pdo->query("SELECT DISTINCT product_id FROM stock_ledger WHERE company_id = " . (int)$cid . " AND type = 'opening'")->fetchAll(PDO::FETCH_COLUMN) as $hp) {
    $has_opening[(int)$hp] = true;
}
$rm = $pdo->prepare("SELECT sl.created_at, sl.type, sl.qty_in, sl.qty_out, sl.unit_cost, sl.notes, p.name AS product_name, u.name AS user_name, sa.reason_code
                       FROM stock_ledger sl
                       JOIN products p ON p.id = sl.product_id AND p.company_id = sl.company_id
                       LEFT JOIN users u ON u.id = sl.created_by
                       LEFT JOIN stock_adjustments sa ON sl.ref_type = 'adjustment' AND sa.id = sl.ref_id AND sa.company_id = sl.company_id
                      WHERE sl.company_id = ? AND sl.type IN ('opening','adjustment_in','adjustment_out')
                      ORDER BY sl.id DESC LIMIT 15");
$rm->execute([$cid]);
$recent_moves = $rm->fetchAll(PDO::FETCH_ASSOC);
$page_title = 'Inventory';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<?php
$invWhLabel = 'All Warehouses';
if ($filter_wh > 0) {
    foreach ($wh_opts as $wh) {
        if ((int)$wh['id'] === $filter_wh) {
            $invWhLabel = 'Warehouse: ' . $wh['name'];
            break;
        }
    }
}
echo render_print_letterhead($pdo, $cid, 'Stock Levels Report', $invWhLabel . ' · ' . count($stock_rows) . ' item(s)');
?>
<div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h1 class="page-title mb-0"><i class="bi bi-archive"></i> Inventory</h1>
    <div class="d-flex align-items-center gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        <?php if ($can_adjust_ui): ?>
        <button type="button" class="btn btn-primary fw-semibold" id="stockEntryBtn" data-bs-toggle="modal" data-bs-target="#stockEntryModal" data-stock-mode="<?= $can_quick_adj ? 'adjust' : 'opening' ?>">
            <i class="bi bi-plus-lg me-1"></i><?= $can_quick_adj ? 'Adjust / Opening Stock' : 'Opening Stock' ?>
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- Stock Levels Tab -->

<?php if ($multi_wh): ?>
<!-- Warehouse Filter -->
<div class="card shadow-sm mb-3 no-print">
    <div class="card-body py-2">
        <form method="GET" class="row g-2 align-items-center">
            <input type="hidden" name="tab" value="levels">
            <div class="col-auto">
                <label class="col-form-label fw-semibold small">Filter by Warehouse:</label>
            </div>
            <div class="col-auto">
                <select name="warehouse_id" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="0" <?= $filter_wh === 0 ? 'selected' : '' ?>>All Warehouses</option>
                    <?php foreach ($wh_opts as $wh): ?>
                        <option value="<?= e($wh['id']) ?>" <?= $filter_wh === (int)$wh['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($wh['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($filter_wh > 0): ?>
            <div class="col-auto">
                <a href="?tab=levels" class="btn btn-sm btn-outline-secondary">Clear</a>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="table-card">
    <table class="table mb-0">
        <thead><tr>
            <th>SKU</th><th>Product</th><th>Warehouse</th>
            <?php if ($multi_wh): ?><th>Bin / Rack</th><?php endif; ?>
            <th class="text-end">On Hand</th><th class="text-end">Reorder Level</th><th>Alert</th>
            <?php if (user_can('inventory.adjust')): ?><th class="text-center no-print">Actions</th><?php endif; ?>
        </tr></thead>
        <tbody>
        <?php if (empty($stock_rows)): ?>
        <tr><td colspan="8" class="text-center py-5 text-muted-sm">
            <i class="bi bi-archive d-block fs-2 mb-2"></i>
            No stock recorded yet.<?php if ($can_adjust_ui): ?> <a href="#" data-bs-toggle="modal" data-bs-target="#stockEntryModal" data-stock-mode="opening">Add your opening stock</a>.<?php endif; ?>
        </td></tr>
        <?php else: foreach ($stock_rows as $r): $low = ((float)$r['qty_on_hand'] <= (float)$r['reorder_level']); ?>
        <tr>
            <td class="font-monospace text-muted-sm"><?= htmlspecialchars($r['sku'], ENT_QUOTES, 'UTF-8') ?></td>
            <td class="fw-600"><?= htmlspecialchars($r['product_name'], ENT_QUOTES, 'UTF-8') ?></td>
            <td class="text-muted-sm"><?= htmlspecialchars($r['warehouse_name'], ENT_QUOTES, 'UTF-8') ?></td>
            <?php if ($multi_wh): ?>
            <td>
                <?php if (!empty($r['bin_location'])): ?>
                    <span class="badge bg-secondary font-monospace"><?= htmlspecialchars($r['bin_location']) ?></span>
                <?php else: ?>
                    <span class="text-muted small">—</span>
                <?php endif; ?>
                <?php if (user_can('inventory.adjust')): ?>
                <button type="button" class="btn btn-link btn-sm p-0 ms-1 text-muted bin-edit-btn no-print"
                        data-sl-id="<?= e($r['sl_id']) ?>"
                        data-current-bin="<?= htmlspecialchars($r['bin_location'] ?? '') ?>"
                        data-product="<?= htmlspecialchars($r['product_name']) ?>"
                        data-warehouse="<?= htmlspecialchars($r['warehouse_name']) ?>"
                        title="Edit Bin Location">
                    <i class="bi bi-pencil-square"></i>
                </button>
                <?php endif; ?>
            </td>
            <?php endif; ?>
            <td class="text-end fw-600"><?= number_format((float)$r['qty_on_hand'], 2) ?></td>
            <td class="text-end text-muted-sm"><?= number_format((float)$r['reorder_level'], 2) ?></td>
            <td><?= ($low && (float)$r['reorder_level'] > 0) ? '<span class="badge badge-low-stock">Low Stock</span>' : '' ?></td>
            <?php if (user_can('inventory.adjust')): ?>
            <td class="text-center no-print">
                <!-- bin edit already handled via modal above -->
            </td>
            <?php endif; ?>
        </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php if ($multi_wh && user_can('inventory.adjust')): ?>
<!-- Bin Edit Modal -->
<div class="modal fade no-print" id="binEditModal" tabindex="-1" aria-labelledby="binEditModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h6 class="modal-title" id="binEditModalLabel"><i class="bi bi-geo me-1"></i>Edit Bin Location</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="POST">
        <input type="hidden" name="action" value="update_bin">
        <input type="hidden" name="sl_id" id="binSlId" value="">
        <div class="modal-body">
          <p class="text-muted small mb-2" id="binProductLabel"></p>
          <label class="form-label fw-semibold small">Bin / Rack Location</label>
          <input type="text" name="bin_location" id="binLocationInput"
                 class="form-control font-monospace"
                 maxlength="50"
                 placeholder="e.g. A1-03, RACK-B2">
          <div class="form-text">Leave empty to clear the bin assignment.</div>
        </div>
        <div class="modal-footer py-2">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-sm btn-primary">Save</button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
document.querySelectorAll('.bin-edit-btn').forEach(function(btn) {
    btn.addEventListener('click', function() {
        document.getElementById('binSlId').value           = this.dataset.slId;
        document.getElementById('binLocationInput').value  = this.dataset.currentBin;
        document.getElementById('binProductLabel').textContent =
            this.dataset.product + ' @ ' + this.dataset.warehouse;
        new bootstrap.Modal(document.getElementById('binEditModal')).show();
    });
});
</script>
<?php endif; ?>

<?php if ($recent_moves): ?>
<!-- v13: recent opening / adjustment history (small shops: no separate adjustments page needed) -->
<div class="card mt-4 no-print">
    <div class="card-header d-flex justify-content-between align-items-center" role="button" data-bs-toggle="collapse" data-bs-target="#recentAdj" aria-expanded="false" aria-controls="recentAdj">
        <span><i class="bi bi-clock-history me-2"></i>Recent stock adjustments &amp; opening stock</span>
        <i class="bi bi-chevron-down"></i>
    </div>
    <div class="collapse" id="recentAdj">
        <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
            <thead class="table-light"><tr><th>Date</th><th>Product</th><th>Type</th><th class="text-end">Qty</th><th class="text-end">Unit cost</th><th>Note</th><th>By</th></tr></thead>
            <tbody>
            <?php foreach ($recent_moves as $m): $q = (float)$m['qty_in'] - (float)$m['qty_out']; ?>
                <tr>
                    <td class="small"><?= e(date('d M Y H:i', strtotime((string)$m['created_at']))) ?></td>
                    <td><?= e($m['product_name']) ?></td>
                    <td><span class="badge <?= $m['type'] === 'opening' ? 'bg-success' : ($q < 0 ? 'bg-danger' : 'bg-info text-dark') ?>"><?= e($m['type'] === 'opening' ? 'Opening' : ($m['reason_code'] ? ucfirst((string)$m['reason_code']) : 'Adjustment')) ?></span></td>
                    <td class="text-end <?= $q < 0 ? 'text-danger' : 'text-success' ?>"><?= ($q > 0 ? '+' : '') . rtrim(rtrim(number_format($q, 4, '.', ''), '0'), '.') ?></td>
                    <td class="text-end"><?= number_format((float)$m['unit_cost'], 2) ?></td>
                    <td class="small text-muted"><?= e((string)($m['notes'] ?? '')) ?></td>
                    <td class="small"><?= e((string)($m['user_name'] ?? 'System')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($can_adjust_ui): ?>
<!-- v13 Step 1: one modal, two modes -->
<div class="modal fade no-print" id="stockEntryModal" tabindex="-1" aria-labelledby="stockEntryModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <form method="POST" id="stockEntryForm">
        <?= form_nonce_field() ?>
        <input type="hidden" name="action" id="stockEntryAction" value="quick_adjust">
        <div class="modal-header">
          <h5 class="modal-title" id="stockEntryModalLabel"><i class="bi bi-plus-slash-minus me-2"></i>Adjust / Opening Stock</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        </div>
        <div class="modal-body">
          <div class="btn-group w-100 mb-3" role="group" aria-label="Entry mode">
            <?php if ($can_quick_adj): ?>
            <input type="radio" class="btn-check" name="entry_mode" id="modeAdjust" value="quick_adjust" checked>
            <label class="btn btn-outline-primary" for="modeAdjust"><i class="bi bi-arrow-left-right me-1"></i>Quick Stock Adjustment</label>
            <?php endif; ?>
            <input type="radio" class="btn-check" name="entry_mode" id="modeOpening" value="opening"<?= $can_quick_adj ? '' : ' checked' ?>>
            <label class="btn btn-outline-success" for="modeOpening"><i class="bi bi-box-arrow-in-down me-1"></i>Add Opening Stock</label>
          </div>
          <div class="mb-3">
            <label class="form-label" for="stockProduct">Product <span class="text-danger">*</span></label>
            <select name="product_id" id="stockProduct" class="form-select" required>
              <option value="">— Select product —</option>
              <?php foreach ($prod_opts as $pr): ?>
              <option value="<?= (int)$pr['id'] ?>" data-base-id="<?= e($pr['base_id']) ?>" data-base-name="<?= e((string)$pr['base_name']) ?>"
                      data-pack-id="<?= $show_pack ? e($pr['pack_id']) : '' ?>" data-pack-name="<?= $show_pack ? e((string)$pr['pack_name']) : '' ?>"
                      data-has-opening="<?= isset($has_opening[(int)$pr['id']]) ? '1' : '0' ?>"><?= e($pr['name'] . ' [' . $pr['sku'] . ']') ?></option>
              <?php endforeach; ?>
            </select>
            <div class="form-text d-none text-danger" id="openingTakenHint">This product already has opening stock — use Quick Stock Adjustment.</div>
          </div>
          <?php if ($multi_wh): ?>
          <div class="mb-3">
            <label class="form-label" for="stockWarehouse">Warehouse <span class="text-danger">*</span></label>
            <select name="warehouse_id" id="stockWarehouse" class="form-select" required>
              <?php foreach ($wh_opts as $wh): ?><option value="<?= (int)$wh['id'] ?>" <?= $wh['id'] == $default_wh ? 'selected' : '' ?>><?= e($wh['name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <?php endif; ?>
          <div class="row g-2 mb-3 adjust-only">
            <div class="col-7">
              <label class="form-label" for="stockReason">Reason <span class="text-danger">*</span></label>
              <select name="reason" id="stockReason" class="form-select">
                <option value="damaged">Damaged</option>
                <option value="expired">Expired</option>
                <option value="lost">Lost / Shrinkage</option>
                <option value="correction">Correction</option>
              </select>
            </div>
            <div class="col-5">
              <label class="form-label" for="stockDirection">Direction</label>
              <select name="direction" id="stockDirection" class="form-select">
                <option value="out">Remove (−)</option>
                <option value="in" disabled>Add (+)</option>
              </select>
            </div>
          </div>
          <div class="row g-2 mb-3">
            <div class="col-7">
              <label class="form-label" for="stockQty">Quantity <span class="text-danger">*</span></label>
              <input type="number" name="qty" id="stockQty" class="form-control" step="0.01" min="0.01" required>
            </div>
            <div class="col-5">
              <label class="form-label" for="stockUom">Unit</label>
              <select name="entry_uom" id="stockUom" class="form-select"><option value="">Base unit</option></select>
            </div>
          </div>
          <div class="mb-3 opening-only d-none">
            <label class="form-label" for="stockCost" id="stockCostLabel"><span id="stockCostLabelText">Opening Cost per Base Unit</span> <small class="text-muted">(leave blank to use the product cost; enter 0 for free stock)</small></label>
            <div class="input-group"><span class="input-group-text">PKR</span><input type="number" name="unit_cost" id="stockCost" class="form-control" step="0.01" min="0"></div>
            <div class="form-text">Posts Dr 1300 Inventory / Cr 3100 Opening Balance Equity. Quantity in only.</div>
          </div>
          <div class="form-text adjust-only mb-2">Posts the stock value between 1300 Inventory and 5100 Inventory Shrinkage &amp; Loss.</div>
          <div class="mb-1">
            <label class="form-label" for="stockNotes">Note</label>
            <input type="text" name="notes" id="stockNotes" class="form-control" maxlength="255" placeholder="Optional">
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-primary" id="stockEntrySubmit">Post Adjustment</button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const f = document.getElementById('stockEntryForm');
    if (!f) return;
    const act = document.getElementById('stockEntryAction'), prod = document.getElementById('stockProduct'),
          uom = document.getElementById('stockUom'), reason = document.getElementById('stockReason'),
          dir = document.getElementById('stockDirection'), submit = document.getElementById('stockEntrySubmit'),
          hint = document.getElementById('openingTakenHint'), costLbl = document.getElementById('stockCostLabelText');
    const showPack = <?= $show_pack ? 'true' : 'false' ?>;
    function mode() { return document.querySelector('input[name=entry_mode]:checked').value; }
    function syncCostLabel() {
        if (!costLbl) return;
        const uOpt = uom.selectedOptions[0];
        const txt = (uOpt && uOpt.dataset.unitLabel) ? uOpt.dataset.unitLabel : 'Base Unit';
        costLbl.textContent = 'Opening Cost per ' + txt;
    }
    function sync() {
        const opening = mode() === 'opening';
        act.value = opening ? 'opening' : 'quick_adjust';
        f.querySelectorAll('.adjust-only').forEach(el => el.classList.toggle('d-none', opening));
        f.querySelectorAll('.opening-only').forEach(el => el.classList.toggle('d-none', !opening));
        const inOpt = dir.querySelector('option[value=in]');
        inOpt.disabled = reason.value !== 'correction';
        if (inOpt.disabled) dir.value = 'out';
        const o = prod.selectedOptions[0];
        const taken = opening && o && o.dataset.hasOpening === '1';
        hint.classList.toggle('d-none', !taken);
        submit.disabled = taken;
        submit.textContent = opening ? 'Add Opening Stock' : 'Post Adjustment';
        syncCostLabel();
    }
    prod.addEventListener('change', function () {
        const o = this.selectedOptions[0];
        uom.innerHTML = '';
        if (o && o.dataset.baseId) {
            const bo = new Option((o.dataset.baseName || 'Base') + ' (base)', o.dataset.baseId);
            bo.dataset.unitLabel = o.dataset.baseName || 'Base Unit';
            uom.add(bo);
        } else {
            const defO = new Option('Base unit', '');
            defO.dataset.unitLabel = 'Base Unit';
            uom.add(defO);
        }
        if (showPack && o && o.dataset.packId) {
            const po = new Option((o.dataset.packName || 'Pack') + ' (packaging)', o.dataset.packId);
            po.dataset.unitLabel = o.dataset.packName || 'Packaging Unit';
            uom.add(po);
        }
        sync();
    });
    uom.addEventListener('change', syncCostLabel);
    f.querySelectorAll('input[name=entry_mode]').forEach(r => r.addEventListener('change', sync));
    reason.addEventListener('change', sync);
    document.querySelectorAll('[data-stock-mode]').forEach(b => b.addEventListener('click', () => {
        const m = document.getElementById(b.dataset.stockMode === 'opening' ? 'modeOpening' : 'modeAdjust') || document.getElementById('modeOpening'); m.checked = true; sync();
    }));
    sync();
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
