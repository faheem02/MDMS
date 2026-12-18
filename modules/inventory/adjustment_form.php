<?php
declare(strict_types=1);
/**
 * modules/inventory/adjustment_form.php — Stock Adjustment Engine
 *
 * Step A (no ?id): Create a new draft adjustment (warehouse, date, reason, notes).
 * Step B (?id=N):  Manage draft — add/remove items, then post atomically via
 *                  post_stock_movement() to the immutable stock ledger.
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
    require_access('inventory.adjust.doc');   // v13: multi-line adjustment documents are Tier 2+ (Tier 1 uses Stock Levels)
} else {
    require_access('inventory.adjust.view');
} // v10 0.3: all tiers via stock_adjustments flag (403 when off)

$pdo = get_pdo();

// Shared lookups
$wh_multi = !empty(feature_flag($cid, 'warehouse_multi')); // v10 0.3: single-warehouse tiers use the default only
$wh_stmt = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id = ? AND is_active = 1' . ($wh_multi ? '' : ' AND is_default = 1') . ' ORDER BY is_default DESC, name ASC');
$wh_stmt->execute([$cid]);
$warehouses = $wh_stmt->fetchAll(\PDO::FETCH_ASSOC);

$prod_stmt = $pdo->prepare('SELECT p.id, p.name, p.sku FROM products p WHERE p.company_id = ? AND p.is_active = 1 ORDER BY p.name ASC');
$prod_stmt->execute([$cid]);
$products = $prod_stmt->fetchAll(\PDO::FETCH_ASSOC);

$reason_labels = [
    'damage'         => ['label' => 'Damage',          'badge' => 'bg-danger'],
    'expiry'         => ['label' => 'Expiry',          'badge' => 'bg-warning text-dark'],
    'shrinkage'      => ['label' => 'Shrinkage',       'badge' => 'bg-secondary'],
    'count_variance' => ['label' => 'Count Variance',  'badge' => 'bg-info text-dark'],
    'other'          => ['label' => 'Other',           'badge' => 'bg-dark'],
];

$error_msg  = null;
$adj        = null;
$items      = [];
$id         = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// ─── Load existing adjustment ────────────────────────────────────────────────
if ($id > 0) {
    $aStmt = $pdo->prepare('
        SELECT sa.*, w.name AS warehouse_name
        FROM stock_adjustments sa
        JOIN warehouses w ON sa.warehouse_id = w.id
        WHERE sa.id = ? AND sa.company_id = ?
        LIMIT 1
    ');
    $aStmt->execute([$id, $cid]);
    $adj = $aStmt->fetch(\PDO::FETCH_ASSOC);

    if (!$adj) {
        flash('Adjustment not found.', 'danger');
        header('Location: adjustments_list.php');
        exit;
    }

    $iStmt = $pdo->prepare('
        SELECT sai.id, sai.product_id, sai.qty_in, sai.qty_out,
               p.name AS product_name, p.sku
        FROM stock_adjustment_items sai
        JOIN products p ON sai.product_id = p.id
        WHERE sai.adjustment_id = ?
        ORDER BY sai.id ASC
    ');
    $iStmt->execute([$id]);
    $items = $iStmt->fetchAll(\PDO::FETCH_ASSOC);
}

// ─────────────────────────────────────────────────────────────────────────────
// POST HANDLER
// ─────────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim($_POST['action'] ?? '');

    // ── A: Create New Draft ───────────────────────────────────────────────────
    if ($action === 'create_adjustment') {
        try {
            $warehouse_id    = (int)($_POST['warehouse_id'] ?? 0);
            if (!$wh_multi) {
                $dw = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1');
                $dw->execute([$cid]);
                $warehouse_id = (int)$dw->fetchColumn();
            }
            $adjustment_date = trim($_POST['adjustment_date'] ?? date('Y-m-d'));
            $reason_code     = trim($_POST['reason_code'] ?? '');
            $notes           = trim($_POST['notes'] ?? '');

            if ($warehouse_id <= 0) {
                throw new \Exception('Please select a warehouse.');
            }
            assert_tenant_warehouse($pdo, $cid, $warehouse_id); // fix SEC-04
            if (!array_key_exists($reason_code, $reason_labels)) {
                throw new \Exception('Please select a valid reason code.');
            }

            $ins = $pdo->prepare('
                INSERT INTO stock_adjustments
                    (company_id, warehouse_id, adjustment_date, reason_code, notes, status, created_by)
                VALUES (?, ?, ?, ?, ?, \'draft\', ?)
            ');
            $ins->execute([$cid, $warehouse_id, $adjustment_date ?: date('Y-m-d'), $reason_code, $notes ?: null, $uid]);
            $new_id = (int)$pdo->lastInsertId();

            flash('Draft adjustment ADJ-' . str_pad((string)$new_id, 6, '0', STR_PAD_LEFT) . ' created. Add items below.', 'success');
            header('Location: adjustment_form.php?id=' . $new_id);
            exit;

        } catch (\Exception $e) {
            $error_msg = $e->getMessage();
        }
    }

    // ── B: Add Item ───────────────────────────────────────────────────────────
    elseif ($action === 'add_item' && $id > 0) {
        try {
            if (!$adj || $adj['status'] !== 'draft') {
                throw new \Exception('Adjustment is not in draft status.');
            }

            $product_id = (int)($_POST['product_id'] ?? 0);
            $qty_in     = (float)($_POST['qty_in']  ?? 0);
            $qty_out    = (float)($_POST['qty_out'] ?? 0);

            if ($product_id <= 0) {
                throw new \Exception('Please select a product.');
            }
            if ($qty_in <= 0 && $qty_out <= 0) {
                throw new \Exception('Enter a Qty In (addition) or Qty Out (removal) greater than zero.');
            }
            if ($qty_in > 0 && $qty_out > 0) {
                throw new \Exception('Enter either Qty In or Qty Out — not both.');
            }

            $pdo->prepare('INSERT INTO stock_adjustment_items (adjustment_id, product_id, qty_in, qty_out) VALUES (?, ?, ?, ?)')
                ->execute([$id, $product_id, $qty_in, $qty_out]);

            flash('Item added.', 'success');
            header('Location: adjustment_form.php?id=' . $id);
            exit;

        } catch (\Exception $e) {
            $error_msg = $e->getMessage();
        }
    }

    // ── C: Remove Item ────────────────────────────────────────────────────────
    elseif ($action === 'remove_item' && $id > 0) {
        try {
            if (!$adj || $adj['status'] !== 'draft') {
                throw new \Exception('Adjustment is not in draft status.');
            }
            $item_id = (int)($_POST['item_id'] ?? 0);
            if ($item_id <= 0) {
                throw new \Exception('Invalid item.');
            }
            $pdo->prepare('DELETE FROM stock_adjustment_items WHERE id = ? AND adjustment_id = ?')
                ->execute([$item_id, $id]);
            flash('Item removed.', 'success');
            header('Location: adjustment_form.php?id=' . $id);
            exit;

        } catch (\Exception $e) {
            $error_msg = $e->getMessage();
        }
    }

    // ── D: Post Adjustment (Atomic) ───────────────────────────────────────────
    elseif ($action === 'post_adjustment' && $id > 0) {
        try {
            if (!$adj || $adj['status'] !== 'draft') {
                throw new \Exception('Adjustment is not in draft status.');
            }
            if (empty($items)) {
                throw new \Exception('Cannot post an empty adjustment. Please add at least one item.');
            }

            $pdo->beginTransaction();

            // Concurrency-safe status lock
            $lockStmt = $pdo->prepare("
                UPDATE stock_adjustments
                   SET status = 'posted'
                 WHERE id = ? AND company_id = ? AND status = 'draft'
            ");
            $lockStmt->execute([$id, $cid]);
            if ($lockStmt->rowCount() === 0) {
                throw new \Exception('Adjustment was already posted by another session. Please refresh.');
            }

            $adj_ref = 'ADJ-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
            $memo    = 'Stock adjustment ' . $adj_ref . ' (' . $adj['reason_code'] . ')';

            foreach ($items as $item) {
                if ((float)$item['qty_in'] > 0) {
                    post_stock_movement(
                        $pdo,
                        (int)$item['product_id'],
                        (int)$adj['warehouse_id'],
                        'adjustment_in',
                        (float)$item['qty_in'],
                        0.0,
                        'adjustment',
                        $id,
                        ['memo' => $memo, 'created_by' => $uid]
                    );
                }
                if ((float)$item['qty_out'] > 0) {
                    post_stock_movement(
                        $pdo,
                        (int)$item['product_id'],
                        (int)$adj['warehouse_id'],
                        'adjustment_out',
                        0.0,
                        (float)$item['qty_out'],
                        'adjustment',
                        $id,
                        ['memo' => $memo, 'created_by' => $uid]
                    );
                }
            }

            // Fix FIN-19: GL side of the adjustment (Dr/Cr 5100 vs 1300 at cost)
            post_inventory_valuation($pdo, $cid, array_map(fn($it) => [
                'product_id' => (int)$it['product_id'], 'qty_in' => (float)$it['qty_in'], 'qty_out' => (float)$it['qty_out'],
            ], $items), 'stock_adjustment', $id, $memo, $uid, '5100');

            audit_event($pdo, $cid, $uid, 'stock_adjustment_post', 'stock_adjustment', $id, ['status' => 'draft'], ['status' => 'posted', 'items' => $items]); // v10 0.7
            $pdo->commit();

            flash($adj_ref . ' posted successfully. Stock ledger and GL updated.', 'success');
            header('Location: adjustment_form.php?id=' . $id);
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
$adj_ref    = $adj ? 'ADJ-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT) : null;
$page_title = $adj_ref ? 'Adjustment ' . $adj_ref : 'New Stock Adjustment';

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, $cid, 'Stock Adjustment', $adj_ref ? (string)$adj_ref : 'Draft'); // v13.6 P3-5 print letterhead
echo '<style>@media print { form, .btn, .modal, .modal-backdrop, .dropdown-menu { display: none !important; } .table td:empty, .table th:empty { padding: 0 !important; } }</style>'; // v13.6: print = letterhead + document, no form controls
?>

<div class="page-header">
    <div>
        <a href="adjustments_list.php" class="btn btn-sm btn-outline-secondary mb-2">
            <i class="bi bi-arrow-left me-1"></i>Back to Adjustments
        </a>
        <h1 class="page-title mt-1">
            <i class="bi bi-sliders me-2"></i>
            <?= $adj_ref ? htmlspecialchars($adj_ref) : 'New Stock Adjustment' ?>
        </h1>
    </div>
    <?php if ($adj): ?>
        <?php $rc = $reason_labels[$adj['reason_code']] ?? ['label' => $adj['reason_code'], 'badge' => 'bg-secondary']; ?>
        <div class="d-flex gap-2 align-items-center">
            <span class="badge <?= e($rc['badge']) ?> fs-6 px-3 py-2"><?= e($rc['label']) ?></span>
            <?php if ($adj['status'] === 'draft'): ?>
                <span class="badge bg-warning text-dark fs-6 px-3 py-2">Draft</span>
            <?php else: ?>
                <span class="badge bg-success fs-6 px-3 py-2"><i class="bi bi-check-circle me-1"></i>Posted</span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php if ($error_msg): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-4">
        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
        <div><strong>Error:</strong> <?= htmlspecialchars($error_msg) ?></div>
    </div>
<?php endif; ?>

<?php if (!$adj): ?>
<!-- ── STEP A: Create New Draft ──────────────────────────────────────────────── -->
<div class="row justify-content-center">
    <div class="col-lg-6">
        <div class="card shadow">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-plus-circle me-1"></i>Create Stock Adjustment
                </h6>
            </div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="action" value="create_adjustment">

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
                        <label class="form-label fw-semibold">Adjustment Date <span class="text-danger">*</span></label>
                        <input type="date" name="adjustment_date" class="form-control"
                               value="<?= date('Y-m-d') ?>" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold">Reason Code <span class="text-danger">*</span></label>
                        <select name="reason_code" class="form-select" required>
                            <option value="">— Select Reason —</option>
                            <?php foreach ($reason_labels as $code => $rc): if ($code === 'count_variance' && !feature_flag($cid, 'warehouse_multi')) continue; ?>
                                <option value="<?= e($code) ?>"><?= e($rc['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (feature_flag($cid, 'warehouse_multi')): /* v13: no cycle-count jargon for small shops */ ?>
                        <div class="form-text">Count Variance is for manual corrections; cycle counts create their own.</div>
                        <?php endif; ?>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-semibold">Notes <span class="text-muted fw-normal small">(optional)</span></label>
                        <textarea name="notes" class="form-control" rows="2"
                                  placeholder="e.g. Products damaged in flood, batch expiry Jan-2027…"></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg w-100 fw-semibold">
                        <i class="bi bi-arrow-right-circle me-1"></i>Create Draft Adjustment
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php else: ?>
<!-- ── STEP B: Manage Existing Adjustment ────────────────────────────────────── -->

<div class="row g-4">

    <!-- Summary Card -->
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary"><i class="bi bi-file-earmark-text me-1"></i>Adjustment Summary</h6>
            </div>
            <div class="card-body">
                <?php $rc = $reason_labels[$adj['reason_code']] ?? ['label' => $adj['reason_code'], 'badge' => 'bg-secondary']; ?>
                <dl class="row mb-0">
                    <dt class="col-5 text-muted small">Reference</dt>
                    <dd class="col-7 fw-bold"><?= e($adj_ref) ?></dd>
                    <dt class="col-5 text-muted small">Date</dt>
                    <dd class="col-7"><?= htmlspecialchars($adj['adjustment_date']) ?></dd>
                    <dt class="col-5 text-muted small">Warehouse</dt>
                    <dd class="col-7"><?= htmlspecialchars($adj['warehouse_name']) ?></dd>
                    <dt class="col-5 text-muted small">Reason</dt>
                    <dd class="col-7"><span class="badge <?= e($rc['badge']) ?>"><?= e($rc['label']) ?></span></dd>
                    <?php if (!empty($adj['notes'])): ?>
                    <dt class="col-5 text-muted small">Notes</dt>
                    <dd class="col-7 small"><?= htmlspecialchars($adj['notes']) ?></dd>
                    <?php endif; ?>
                </dl>
                <hr>
                <div class="text-center p-2 rounded"
                     style="background:<?= $adj['status'] === 'posted' ? '#19875411' : '#ffc10711' ?>; border:1px solid <?= $adj['status'] === 'posted' ? '#19875466' : '#ffc10766' ?>;">
                    <div class="fw-bold fs-5 <?= $adj['status'] === 'posted' ? 'text-success' : 'text-warning' ?>">
                        <?= count($items) ?> line item<?= count($items) !== 1 ? 's' : '' ?>
                    </div>
                </div>
                <?php if ($adj['status'] === 'draft'): ?>
                <div class="alert alert-warning mt-3 small mb-0 py-2">
                    <i class="bi bi-info-circle me-1"></i>
                    Draft — add products below then post to the stock ledger.
                </div>
                <?php else: ?>
                <div class="alert alert-success mt-3 small mb-0 py-2">
                    <i class="bi bi-check-circle-fill me-1"></i>
                    Posted. Stock ledger updated with immutable entries.
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Items + Actions -->
    <div class="col-lg-8">

        <!-- Items Table -->
        <div class="card shadow-sm mb-4">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary"><i class="bi bi-list-ul me-1"></i>Adjustment Items</h6>
            </div>
            <div class="card-body p-0">
                <?php if (empty($items)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-box d-block fs-3 mb-2"></i>
                        No products added yet.
                    </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Product</th>
                                <th>SKU</th>
                                <th class="text-end text-success">Qty In (+)</th>
                                <th class="text-end text-danger">Qty Out (−)</th>
                                <?php if ($adj['status'] === 'draft'): ?><th class="text-center">Remove</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td class="fw-semibold"><?= htmlspecialchars($item['product_name']) ?></td>
                                    <td class="text-muted small font-monospace"><?= htmlspecialchars($item['sku']) ?></td>
                                    <td class="text-end <?= (float)$item['qty_in'] > 0 ? 'text-success fw-bold' : 'text-muted' ?>">
                                        <?= (float)$item['qty_in'] > 0 ? '+' . number_format((float)$item['qty_in'], 2) : '—' ?>
                                    </td>
                                    <td class="text-end <?= (float)$item['qty_out'] > 0 ? 'text-danger fw-bold' : 'text-muted' ?>">
                                        <?= (float)$item['qty_out'] > 0 ? '−' . number_format((float)$item['qty_out'], 2) : '—' ?>
                                    </td>
                                    <?php if ($adj['status'] === 'draft'): ?>
                                    <td class="text-center">
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="action"  value="remove_item">
                                            <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    onclick="return confirm('Remove this item?');">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($adj['status'] === 'draft'): ?>

        <!-- Add Item Form -->
        <div class="card shadow-sm mb-4">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary"><i class="bi bi-plus-circle me-1"></i>Add Product</h6>
            </div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="action" value="add_item">
                    <div class="row g-3 align-items-end">
                        <div class="col-md-5">
                            <label class="form-label fw-semibold small">Product <span class="text-danger">*</span></label>
                            <select name="product_id" class="form-select" required>
                                <option value="">— Select Product —</option>
                                <?php foreach ($products as $p): ?>
                                    <option value="<?= e($p['id']) ?>">
                                        <?= htmlspecialchars($p['name']) ?> [<?= htmlspecialchars($p['sku']) ?>]
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-success">Qty In (+)</label>
                            <input type="number" name="qty_in" class="form-control"
                                   min="0" step="0.01" value="0">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small text-danger">Qty Out (−)</label>
                            <input type="number" name="qty_out" class="form-control"
                                   min="0" step="0.01" value="0">
                        </div>
                        <div class="col-md-1">
                            <button type="submit" class="btn btn-success w-100">
                                <i class="bi bi-plus-lg"></i>
                            </button>
                        </div>
                    </div>
                    <div class="form-text mt-2">Enter <strong>Qty In</strong> to add stock, or <strong>Qty Out</strong> to reduce it — not both.</div>
                </form>
            </div>
        </div>

        <!-- Post Button -->
        <?php if (!empty($items)): ?>
        <div class="card shadow-sm border-danger">
            <div class="card-body">
                <h6 class="fw-bold text-danger mb-3"><i class="bi bi-check2-all me-1"></i>Post Adjustment to Stock Ledger</h6>
                <p class="text-muted small mb-3">
                    This action is <strong>irreversible</strong>. All items will be posted to the immutable
                    <code>stock_ledger</code> with reason code <strong><?= htmlspecialchars(($reason_labels[$adj['reason_code']] ?? ['label' => $adj['reason_code']])['label']) ?></strong>.
                </p>
                <form method="POST" id="postAdjForm">
                    <input type="hidden" name="action" value="post_adjustment">
                    <button type="submit" class="btn btn-danger btn-lg w-100 fw-semibold" id="postAdjBtn"
                            onclick="return confirm('Post <?= htmlspecialchars($adj_ref) ?> to the stock ledger?\n\nThis cannot be undone.');">
                        <i class="bi bi-arrow-up-circle me-1"></i>Post Adjustment to Stock Ledger
                    </button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php else: ?>
        <div class="alert alert-success d-flex align-items-center gap-2 mb-0">
            <i class="bi bi-check-circle-fill fs-4"></i>
            <div>
                <strong>Adjustment Posted.</strong>
                All line items have been recorded as immutable
                <code>adjustment_in</code> / <code>adjustment_out</code> entries in the stock ledger.
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<script>
(function() {
    const form = document.getElementById('postAdjForm');
    const btn  = document.getElementById('postAdjBtn');
    if (form && btn) {
        form.addEventListener('submit', function() {
            if (!btn.disabled) {
                setTimeout(function() {
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Posting…';
                }, 50);
            }
        });
    }
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
