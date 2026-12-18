<?php
declare(strict_types=1);
/**
 * modules/inventory/cycle_form.php — Cycle Count Engine
 *
 * Step A (no ?id):    Create new draft cycle count. Auto-seeds all active products
 *                     with their current expected quantities from stock_levels.
 * Step B (status=draft):   Display product table with counted_qty inputs for
 *                           physical count entry. POST saves counts → 'counted'.
 * Step C (status=counted): Display variance report. POST processes variances →
 *                           creates formal stock_adjustments record, calls
 *                           post_stock_movement() per discrepancy, → 'adjusted'.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';

require_login();
require_module('inventory');
require_permission('inventory.adjust');

$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

require_once __DIR__ . '/../../includes/access_map.php';
// v10 LAW 2: an existing document stays viewable (GET ?id=); New/POST need the flag (403)
if ($_SERVER['REQUEST_METHOD'] === 'POST' || (int)($_GET['id'] ?? 0) <= 0) {
    require_access('inventory.adjust.doc');   // v13: cycle counts are Tier 2+ (warehouse_multi)
} else {
    require_access('inventory.adjust.view');
} // v10 0.3

$pdo = get_pdo();

$wh_multi = !empty(feature_flag($cid, 'warehouse_multi')); // v10 0.3: single-warehouse tiers use the default only
$wh_stmt = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id = ? AND is_active = 1' . ($wh_multi ? '' : ' AND is_default = 1') . ' ORDER BY is_default DESC, name ASC');
$wh_stmt->execute([$cid]);
$warehouses = $wh_stmt->fetchAll(\PDO::FETCH_ASSOC);

$error_msg = null;
$cycle     = null;
$items     = [];
$id        = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// ─── Load existing cycle count ───────────────────────────────────────────────
if ($id > 0) {
    $cStmt = $pdo->prepare('
        SELECT cc.*, w.name AS warehouse_name
        FROM cycle_counts cc
        JOIN warehouses w ON cc.warehouse_id = w.id
        WHERE cc.id = ? AND cc.company_id = ?
        LIMIT 1
    ');
    $cStmt->execute([$id, $cid]);
    $cycle = $cStmt->fetch(\PDO::FETCH_ASSOC);

    if (!$cycle) {
        flash('Cycle count not found.', 'danger');
        header('Location: cycle_list.php');
        exit;
    }

    $iStmt = $pdo->prepare('
        SELECT cci.id, cci.product_id, cci.expected_qty, cci.counted_qty, cci.variance_qty,
               p.name AS product_name, p.sku
        FROM cycle_count_items cci
        JOIN products p ON cci.product_id = p.id
        WHERE cci.cycle_count_id = ?
        ORDER BY p.name ASC
    ');
    $iStmt->execute([$id]);
    $items = $iStmt->fetchAll(\PDO::FETCH_ASSOC);
}

// ─────────────────────────────────────────────────────────────────────────────
// POST HANDLER
// ─────────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim($_POST['action'] ?? '');

    // ── A: Create New Cycle Count ─────────────────────────────────────────────
    if ($action === 'create_cycle_count') {
        try {
            $warehouse_id = (int)($_POST['warehouse_id'] ?? 0);
            if (!$wh_multi) {
                $dw = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1');
                $dw->execute([$cid]);
                $warehouse_id = (int)$dw->fetchColumn();
            }
            $count_date   = trim($_POST['count_date'] ?? date('Y-m-d'));
            $notes        = trim($_POST['notes'] ?? '');

            if ($warehouse_id <= 0) {
                throw new \Exception('Please select a warehouse.');
            }
            assert_tenant_warehouse($pdo, $cid, $warehouse_id); // fix SEC-04

            $pdo->beginTransaction();

            $ins = $pdo->prepare('
                INSERT INTO cycle_counts (company_id, warehouse_id, count_date, notes, status, created_by)
                VALUES (?, ?, ?, ?, \'draft\', ?)
            ');
            $ins->execute([$cid, $warehouse_id, $count_date ?: date('Y-m-d'), $notes ?: null, $uid]);
            $cycle_id = (int)$pdo->lastInsertId();

            // Auto-seed all active products with current expected quantities
            $seedStmt = $pdo->prepare('
                INSERT INTO cycle_count_items (cycle_count_id, product_id, expected_qty)
                SELECT ?, p.id, COALESCE(sl.qty_on_hand, 0.0000)
                  FROM products p
                  LEFT JOIN stock_levels sl
                         ON p.id = sl.product_id
                        AND sl.warehouse_id = ?
                        AND sl.company_id   = ?
                 WHERE p.company_id = ? AND p.is_active = 1
            ');
            $seedStmt->execute([$cycle_id, $warehouse_id, $cid, $cid]);
            audit_event($pdo, $cid, $uid, 'cycle_count_create', 'cycle_count', $cycle_id, null, ['warehouse_id' => $warehouse_id]); // v10 0.7

            $pdo->commit();

            $ref = 'CC-' . str_pad((string)$cycle_id, 6, '0', STR_PAD_LEFT);
            flash($ref . ' created with all active products. Enter physical counts below.', 'success');
            header('Location: cycle_form.php?id=' . $cycle_id);
            exit;

        } catch (\Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_msg = $e->getMessage();
        }
    }

    // ── B: Save Physical Counts (draft → counted) ─────────────────────────────
    elseif ($action === 'save_counts' && $id > 0) {
        try {
            if (!$cycle || $cycle['status'] !== 'draft') {
                throw new \Exception('Cycle count is not in draft status.');
            }

            $counted_post = $_POST['counted_qty'] ?? [];
            if (empty($counted_post)) {
                throw new \Exception('No counted quantities submitted.');
            }

            $updStmt = $pdo->prepare('
                UPDATE cycle_count_items
                   SET counted_qty  = ?,
                       variance_qty = ? - expected_qty
                 WHERE id = ? AND cycle_count_id = ?
            ');

            foreach ($counted_post as $item_id => $counted_val) {
                $item_id    = (int)$item_id;
                $counted    = (float)$counted_val;
                $updStmt->execute([$counted, $counted, $item_id, $id]);
            }

            $pdo->prepare("UPDATE cycle_counts SET status = 'counted' WHERE id = ?")
                ->execute([$id]);

            flash('Physical counts recorded. Review variances and process adjustments.', 'success');
            header('Location: cycle_form.php?id=' . $id);
            exit;

        } catch (\Exception $e) {
            $error_msg = $e->getMessage();
        }
    }

    // ── C: Process Variances (counted → adjusted) ─────────────────────────────
    elseif ($action === 'process_variances' && $id > 0) {
        try {
            if (!$cycle || $cycle['status'] !== 'counted') {
                throw new \Exception('Cycle count must be in counted status to process variances.');
            }

            // Fetch only items with non-zero variance
            $varStmt = $pdo->prepare('
                SELECT cci.id, cci.product_id, cci.variance_qty,
                       p.name AS product_name
                FROM cycle_count_items cci
                JOIN products p ON cci.product_id = p.id
                WHERE cci.cycle_count_id = ?
                  AND cci.variance_qty IS NOT NULL
                  AND cci.variance_qty != 0.0000
            ');
            $varStmt->execute([$id]);
            $discrepancies = $varStmt->fetchAll(\PDO::FETCH_ASSOC);

            $cc_ref = 'CC-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);

            $pdo->beginTransaction();

            $adj_id = null;

            if (!empty($discrepancies)) {
                // Create a formally posted stock_adjustment (no draft step since this is system-generated)
                $adjIns = $pdo->prepare('
                    INSERT INTO stock_adjustments
                        (company_id, warehouse_id, adjustment_date, reason_code, notes, status, created_by)
                    VALUES (?, ?, CURDATE(), \'count_variance\', ?, \'posted\', ?)
                ');
                $adj_note = 'Auto-generated from Cycle Count ' . $cc_ref;
                $adjIns->execute([$cid, $cycle['warehouse_id'], $adj_note, $uid]);
                $adj_id = (int)$pdo->lastInsertId();

                $adjItemStmt = $pdo->prepare('
                    INSERT INTO stock_adjustment_items (adjustment_id, product_id, qty_in, qty_out)
                    VALUES (?, ?, ?, ?)
                ');

                foreach ($discrepancies as $item) {
                    $variance = (float)$item['variance_qty'];

                    if ($variance < 0) {
                        // Shortage: stock is less than expected → adjustment_out
                        $abs_var = abs($variance);
                        $adjItemStmt->execute([$adj_id, $item['product_id'], 0, $abs_var]);

                        post_stock_movement(
                            $pdo,
                            (int)$item['product_id'],
                            (int)$cycle['warehouse_id'],
                            'adjustment_out',
                            0.0,
                            $abs_var,
                            'cycle_count',
                            $id,
                            ['memo' => 'Cycle count variance (shortage) — ' . $cc_ref,
                             'created_by' => $uid]
                        );

                    } else {
                        // Overage: stock is more than expected → adjustment_in
                        $adjItemStmt->execute([$adj_id, $item['product_id'], $variance, 0]);

                        post_stock_movement(
                            $pdo,
                            (int)$item['product_id'],
                            (int)$cycle['warehouse_id'],
                            'adjustment_in',
                            $variance,
                            0.0,
                            'cycle_count',
                            $id,
                            ['memo' => 'Cycle count variance (overage) — ' . $cc_ref,
                             'created_by' => $uid]
                        );
                    }
                }

                // Fix FIN-19: count variance hits the GL (5100 vs 1300 at cost)
                post_inventory_valuation($pdo, $cid, array_map(function ($it) {
                    $v = (float)$it['variance_qty'];
                    return ['product_id' => (int)$it['product_id'], 'qty_in' => max(0.0, $v), 'qty_out' => max(0.0, -$v)];
                }, $discrepancies), 'stock_adjustment', (int)$adj_id, 'Cycle count variance — ' . $cc_ref, $uid, '5100');
            }

            // Lock cycle count as adjusted (concurrency-safe)
            $lockStmt = $pdo->prepare("
                UPDATE cycle_counts
                   SET status = 'adjusted',
                       linked_adjustment_id = ?
                 WHERE id = ? AND company_id = ? AND status = 'counted'
            ");
            $lockStmt->execute([$adj_id, $id, $cid]);
            if ($lockStmt->rowCount() === 0) {
                throw new \Exception('Cycle count was already processed by another session. Please refresh.');
            }
            audit_event($pdo, $cid, $uid, 'cycle_count_adjust', 'cycle_count', $id, ['status' => 'counted'], ['status' => 'adjusted', 'adjustment_id' => $adj_id]); // v10 0.7

            $pdo->commit();

            if ($adj_id) {
                $adj_ref = 'ADJ-' . str_pad((string)$adj_id, 6, '0', STR_PAD_LEFT);
                flash(
                    count($discrepancies) . ' variance(s) processed. ' . $adj_ref .
                    ' auto-created and posted to the stock ledger.',
                    'success'
                );
            } else {
                flash($cc_ref . ' processed. No variances found — stock levels match perfectly.', 'success');
            }

            header('Location: cycle_form.php?id=' . $id);
            exit;

        } catch (\Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_msg = $e->getMessage();
        }
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// FRONTEND
// ─────────────────────────────────────────────────────────────────────────────
$cc_ref     = $cycle ? 'CC-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT) : null;
$page_title = $cc_ref ? 'Cycle Count ' . $cc_ref : 'New Cycle Count';

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <a href="cycle_list.php" class="btn btn-sm btn-outline-secondary mb-2">
            <i class="bi bi-arrow-left me-1"></i>Back to Cycle Counts
        </a>
        <h1 class="page-title mt-1">
            <i class="bi bi-clipboard-check me-2"></i>
            <?= $cc_ref ? htmlspecialchars($cc_ref) : 'New Cycle Count' ?>
        </h1>
    </div>
    <?php if ($cycle): ?>
        <?php if ($cycle['status'] === 'draft'): ?>
            <span class="badge bg-warning text-dark fs-6 px-3 py-2"><i class="bi bi-pencil me-1"></i>Enter Counts</span>
        <?php elseif ($cycle['status'] === 'counted'): ?>
            <span class="badge bg-info text-dark fs-6 px-3 py-2"><i class="bi bi-check me-1"></i>Counts Recorded</span>
        <?php else: ?>
            <span class="badge bg-success fs-6 px-3 py-2"><i class="bi bi-check-circle me-1"></i>Variances Adjusted</span>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php if ($error_msg): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-4">
        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
        <div><strong>Error:</strong> <?= htmlspecialchars($error_msg) ?></div>
    </div>
<?php endif; ?>

<?php if (!$cycle): ?>
<!-- ── STEP A: Create New Cycle Count ────────────────────────────────────────── -->
<div class="row justify-content-center">
    <div class="col-lg-6">
        <div class="card shadow">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-plus-circle me-1"></i>Create Cycle Count
                </h6>
            </div>
            <div class="card-body">
                <div class="alert alert-info small mb-3">
                    <i class="bi bi-info-circle me-1"></i>
                    All active products for the selected warehouse will be auto-seeded with their
                    current <strong>expected quantities</strong> from the stock ledger.
                </div>
                <form method="POST">
                    <input type="hidden" name="action" value="create_cycle_count">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Warehouse <span class="text-danger">*</span></label>
                        <select name="warehouse_id" class="form-select" required>
                            <option value="">— Select Warehouse —</option>
                            <?php foreach ($warehouses as $wh): ?>
                                <option value="<?= e($wh['id']) ?>"><?= htmlspecialchars($wh['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Count Date <span class="text-danger">*</span></label>
                        <input type="date" name="count_date" class="form-control"
                               value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="mb-4">
                        <label class="form-label fw-semibold">Notes <span class="text-muted fw-normal small">(optional)</span></label>
                        <textarea name="notes" class="form-control" rows="2"
                                  placeholder="Monthly count, end-of-quarter audit…"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg w-100 fw-semibold">
                        <i class="bi bi-clipboard-plus me-1"></i>Create Cycle Count
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php elseif ($cycle['status'] === 'draft'): ?>
<!-- ── STEP B: Enter Physical Counts ─────────────────────────────────────────── -->

<div class="card shadow mb-3">
    <div class="card-header py-3 d-flex align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-input-cursor-text me-1"></i>
            Enter Physical Counts — <?= htmlspecialchars($cycle['warehouse_name']) ?>
            <span class="text-muted fw-normal small ms-2"><?= htmlspecialchars($cycle['count_date']) ?></span>
        </h6>
        <span class="badge bg-secondary"><?= count($items) ?> products</span>
    </div>
    <div class="card-body p-0">
        <form method="POST" id="countForm">
            <input type="hidden" name="action" value="save_counts">
            <div class="table-responsive">
                <table class="table table-bordered table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Product</th>
                            <th>SKU</th>
                            <th class="text-end">Expected Qty <small class="text-muted">(System)</small></th>
                            <th class="text-center" style="min-width: 150px;">
                                Physical Count <span class="text-danger">*</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($item['product_name']) ?></td>
                                <td class="text-muted small font-monospace"><?= htmlspecialchars($item['sku']) ?></td>
                                <td class="text-end text-muted"><?= number_format((float)$item['expected_qty'], 2) ?></td>
                                <td class="text-center">
                                    <input type="number"
                                           name="counted_qty[<?= e($item['id']) ?>]"
                                           class="form-control form-control-sm text-center"
                                           min="0"
                                           step="1"
                                           value="<?= number_format((float)$item['expected_qty'], 0, '.', '') ?>"
                                           required>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="p-3 border-top">
                <button type="submit" class="btn btn-primary btn-lg w-100 fw-semibold" id="saveCountsBtn"
                        onclick="return confirm('Record these physical counts?\n\nYou will be able to review variances before any stock adjustments are posted.');">
                    <i class="bi bi-clipboard-check me-1"></i>Record &amp; Review Counts
                </button>
            </div>
        </form>
    </div>
</div>

<?php elseif ($cycle['status'] === 'counted'): ?>
<!-- ── STEP C: Review Variances ───────────────────────────────────────────────── -->

<?php
$has_variances = false;
foreach ($items as $item) {
    if ((float)($item['variance_qty'] ?? 0) != 0) { $has_variances = true; break; }
}
?>

<div class="row g-4 mb-4">
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary"><i class="bi bi-info-circle me-1"></i>Count Summary</h6>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-5 text-muted small">Reference</dt>
                    <dd class="col-7 fw-bold"><?= e($cc_ref) ?></dd>
                    <dt class="col-5 text-muted small">Warehouse</dt>
                    <dd class="col-7"><?= htmlspecialchars($cycle['warehouse_name']) ?></dd>
                    <dt class="col-5 text-muted small">Date</dt>
                    <dd class="col-7"><?= htmlspecialchars($cycle['count_date']) ?></dd>
                    <dt class="col-5 text-muted small">Products</dt>
                    <dd class="col-7"><?= count($items) ?></dd>
                </dl>
                <hr>
                <?php
                $shortage_count = 0; $overage_count = 0; $match_count = 0;
                foreach ($items as $it) {
                    $v = (float)($it['variance_qty'] ?? 0);
                    if ($v < 0) $shortage_count++;
                    elseif ($v > 0) $overage_count++;
                    else $match_count++;
                }
                ?>
                <div class="d-flex gap-2 flex-wrap">
                    <span class="badge bg-success">✓ <?= $match_count ?> Match<?= $match_count !== 1 ? 'es' : '' ?></span>
                    <?php if ($shortage_count): ?>
                    <span class="badge bg-danger">↓ <?= $shortage_count ?> Shortage<?= $shortage_count !== 1 ? 's' : '' ?></span>
                    <?php endif; ?>
                    <?php if ($overage_count): ?>
                    <span class="badge bg-warning text-dark">↑ <?= $overage_count ?> Overage<?= $overage_count !== 1 ? 's' : '' ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <?php if ($has_variances): ?>
        <div class="card shadow-sm border-warning mb-0">
            <div class="card-body">
                <h6 class="fw-bold text-warning mb-3"><i class="bi bi-exclamation-triangle me-1"></i>Process Variances</h6>
                <p class="text-muted small mb-3">
                    This action is <strong>irreversible</strong>. A formal <strong>ADJ-XXXXXX</strong> record
                    will be auto-created and posted immediately, updating the immutable stock ledger for all
                    <?= $shortage_count + $overage_count ?> discrepant product<?= ($shortage_count + $overage_count) !== 1 ? 's' : '' ?>.
                </p>
                <form method="POST" id="processVarForm">
                    <input type="hidden" name="action" value="process_variances">
                    <button type="submit" class="btn btn-warning btn-lg w-100 fw-semibold text-dark" id="processVarBtn"
                            onclick="return confirm('Process all variances for <?= htmlspecialchars($cc_ref) ?>?\n\nA formal stock adjustment will be auto-posted to the ledger. This cannot be undone.');">
                        <i class="bi bi-arrow-counterclockwise me-1"></i>Process Variances &amp; Adjust Inventory
                    </button>
                </form>
            </div>
        </div>
        <?php else: ?>
        <div class="alert alert-success d-flex align-items-center gap-2 mb-0">
            <i class="bi bi-check-circle-fill fs-4"></i>
            <div>
                <strong>Perfect Match!</strong> All physical counts match the expected quantities.
                No stock adjustments are needed.
            </div>
        </div>
        <form method="POST" class="mt-3">
            <input type="hidden" name="action" value="process_variances">
            <button type="submit" class="btn btn-success w-100 fw-semibold">
                <i class="bi bi-check2-all me-1"></i>Close Cycle Count (No Variances)
            </button>
        </form>
        <?php endif; ?>
    </div>
</div>

<!-- Variance Table -->
<div class="card shadow-sm">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-table me-1"></i>Variance Report
        </h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-bordered table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Product</th>
                        <th>SKU</th>
                        <th class="text-end">Expected</th>
                        <th class="text-end">Counted</th>
                        <th class="text-end">Variance</th>
                        <th class="text-center">Result</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                        <?php
                        $variance = (float)($item['variance_qty'] ?? 0);
                        if ($variance < 0) {
                            $row_class = 'table-danger';
                            $badge     = '<span class="badge bg-danger">Shortage</span>';
                            $var_fmt   = '<span class="text-danger fw-bold">' . number_format($variance, 2) . '</span>';
                        } elseif ($variance > 0) {
                            $row_class = 'table-warning';
                            $badge     = '<span class="badge bg-warning text-dark">Overage</span>';
                            $var_fmt   = '<span class="text-warning fw-bold">+' . number_format($variance, 2) . '</span>';
                        } else {
                            $row_class = '';
                            $badge     = '<span class="badge bg-success">Match</span>';
                            $var_fmt   = '<span class="text-muted">0.00</span>';
                        }
                        ?>
                        <tr class="<?= $row_class ?>">
                            <td class="fw-semibold"><?= htmlspecialchars($item['product_name']) ?></td>
                            <td class="text-muted small font-monospace"><?= htmlspecialchars($item['sku']) ?></td>
                            <td class="text-end"><?= number_format((float)$item['expected_qty'], 2) ?></td>
                            <td class="text-end"><?= number_format((float)$item['counted_qty'], 2) ?></td>
                            <td class="text-end"><?= $var_fmt ?></td>
                            <td class="text-center"><?= $badge ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php else: ?>
<!-- ── STEP D: Adjusted — Read-Only Reconciliation Report ────────────────────── -->

<div class="row g-4 mb-4">
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary"><i class="bi bi-file-earmark-check me-1"></i>Completed Count</h6>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-5 text-muted small">Reference</dt>
                    <dd class="col-7 fw-bold"><?= e($cc_ref) ?></dd>
                    <dt class="col-5 text-muted small">Warehouse</dt>
                    <dd class="col-7"><?= htmlspecialchars($cycle['warehouse_name']) ?></dd>
                    <dt class="col-5 text-muted small">Date</dt>
                    <dd class="col-7"><?= htmlspecialchars($cycle['count_date']) ?></dd>
                </dl>
                <hr>
                <?php if ($cycle['linked_adjustment_id']): ?>
                <div class="text-center">
                    <p class="text-muted small mb-1">Linked Adjustment</p>
                    <a href="adjustment_form.php?id=<?= e($cycle['linked_adjustment_id']) ?>"
                       class="btn btn-outline-success btn-sm">
                        <i class="bi bi-box-arrow-up-right me-1"></i>
                        ADJ-<?= str_pad((string)$cycle['linked_adjustment_id'], 6, '0', STR_PAD_LEFT) ?>
                    </a>
                </div>
                <?php else: ?>
                <div class="text-center text-muted small">
                    <i class="bi bi-check-circle-fill text-success me-1"></i>
                    No variances — no adjustment needed.
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="alert alert-success d-flex align-items-center gap-2">
            <i class="bi bi-check-circle-fill fs-4"></i>
            <div>
                <strong>Cycle Count Complete.</strong>
                All variances have been posted to the immutable stock ledger.
                The count is now locked and read-only.
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header py-3">
        <h6 class="m-0 fw-bold text-primary">
            <i class="bi bi-table me-1"></i>Reconciliation Report (Read-Only)
        </h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-bordered table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Product</th>
                        <th>SKU</th>
                        <th class="text-end">Expected</th>
                        <th class="text-end">Counted</th>
                        <th class="text-end">Variance</th>
                        <th class="text-center">Result</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                        <?php
                        $variance = (float)($item['variance_qty'] ?? 0);
                        if ($variance < 0) {
                            $badge   = '<span class="badge bg-danger">Shortage</span>';
                            $var_fmt = '<span class="text-danger fw-bold">' . number_format($variance, 2) . '</span>';
                        } elseif ($variance > 0) {
                            $badge   = '<span class="badge bg-warning text-dark">Overage</span>';
                            $var_fmt = '<span class="text-warning fw-bold">+' . number_format($variance, 2) . '</span>';
                        } else {
                            $badge   = '<span class="badge bg-success">Match</span>';
                            $var_fmt = '<span class="text-muted">0.00</span>';
                        }
                        ?>
                        <tr>
                            <td class="fw-semibold"><?= htmlspecialchars($item['product_name']) ?></td>
                            <td class="text-muted small font-monospace"><?= htmlspecialchars($item['sku']) ?></td>
                            <td class="text-end"><?= number_format((float)$item['expected_qty'], 2) ?></td>
                            <td class="text-end"><?= number_format((float)$item['counted_qty'], 2) ?></td>
                            <td class="text-end"><?= $var_fmt ?></td>
                            <td class="text-center"><?= $badge ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php endif; ?>

<script>
(function() {
    const processBtn = document.getElementById('processVarBtn');
    const processForm = document.getElementById('processVarForm');
    if (processForm && processBtn) {
        processForm.addEventListener('submit', function() {
            if (!processBtn.disabled) {
                setTimeout(function() {
                    processBtn.disabled = true;
                    processBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Processing…';
                }, 50);
            }
        });
    }
    const saveBtn = document.getElementById('saveCountsBtn');
    const saveForm = document.getElementById('countForm');
    if (saveForm && saveBtn) {
        saveForm.addEventListener('submit', function() {
            if (!saveBtn.disabled) {
                setTimeout(function() {
                    saveBtn.disabled = true;
                    saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Saving…';
                }, 50);
            }
        });
    }
})();
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
