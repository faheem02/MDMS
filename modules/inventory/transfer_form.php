<?php
declare(strict_types=1);
/**
 * modules/inventory/transfer_form.php — Stock Transfer Engine
 *
 * Step A (no ?id): Create new draft transfer (select warehouses + date).
 * Step B (?id=N):  Manage draft — add/remove items, then complete atomically.
 *                  Completion calls post_stock_movement() twice per item
 *                  (transfer_out at source, transfer_in at destination)
 *                  inside a single PDO transaction.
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
$pdo = get_pdo();

require_once __DIR__ . '/../../includes/access_map.php';
// v10 LAW 2: an existing document stays viewable (GET ?id=); New/POST need the flag (403)
if ($_SERVER['REQUEST_METHOD'] === 'POST' || (int)($_GET['id'] ?? 0) <= 0) {
    require_access('inventory.multi_wh');
} else {
    require_access('inventory.transfers.view');
} // transfers stay behind warehouse_multi (403 when off)

// Shared: warehouses and products lists
$wh_stmt = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC');
$wh_stmt->execute([$cid]);
$warehouses = $wh_stmt->fetchAll(\PDO::FETCH_ASSOC);

$prod_stmt = $pdo->prepare("
    SELECT p.id, p.name, p.sku
    FROM products p
    WHERE p.company_id = ? AND p.is_active = 1
    ORDER BY p.name ASC
");
$prod_stmt->execute([$cid]);
$products = $prod_stmt->fetchAll(\PDO::FETCH_ASSOC);

$error_msg  = null;
$transfer   = null;
$items      = [];
$id         = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// ─────────────────────────────────────────────────────────────────────────────
// STEP B: Load existing transfer
// ─────────────────────────────────────────────────────────────────────────────
if ($id > 0) {
    $tStmt = $pdo->prepare("
        SELECT t.*,
               fw.name AS from_warehouse_name,
               tw.name AS to_warehouse_name
        FROM stock_transfers t
        JOIN warehouses fw ON t.from_warehouse_id = fw.id
        JOIN warehouses tw ON t.to_warehouse_id   = tw.id
        WHERE t.id = ? AND t.company_id = ?
        LIMIT 1
    ");
    $tStmt->execute([$id, $cid]);
    $transfer = $tStmt->fetch(\PDO::FETCH_ASSOC);

    if (!$transfer) {
        flash('Transfer not found.', 'danger');
        header('Location: transfer_list.php');
        exit;
    }

    // P3-10: include live source-warehouse available quantity on product picker
    $prod_stmt = $pdo->prepare("
        SELECT p.id, p.name, p.sku,
               COALESCE(sl.qty_on_hand, 0) AS avail_qty,
               COALESCE(uom.abbreviation, '') AS uom_abbr
        FROM products p
        LEFT JOIN stock_levels sl
               ON sl.product_id = p.id AND sl.company_id = p.company_id AND sl.warehouse_id = ?
        LEFT JOIN units_of_measure uom ON uom.id = p.base_uom_id
        WHERE p.company_id = ? AND p.is_active = 1
        ORDER BY p.name ASC
    ");
    $prod_stmt->execute([(int)$transfer['from_warehouse_id'], $cid]);
    $products = $prod_stmt->fetchAll(\PDO::FETCH_ASSOC);

    // Load items
    $iStmt = $pdo->prepare("
        SELECT sti.id, sti.qty, p.name AS product_name, p.sku, sti.product_id
        FROM stock_transfer_items sti
        JOIN products p ON sti.product_id = p.id
        WHERE sti.transfer_id = ?
        ORDER BY sti.id ASC
    ");
    $iStmt->execute([$id]);
    $items = $iStmt->fetchAll(\PDO::FETCH_ASSOC);
}

// ─────────────────────────────────────────────────────────────────────────────
// POST HANDLER
// ─────────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = trim($_POST['action'] ?? '');

    // ── A: Create New Draft Transfer ──────────────────────────────────────────
    if ($action === 'create_transfer') {
        try {
            $from_wh       = (int)($_POST['from_warehouse_id'] ?? 0);
            $to_wh         = (int)($_POST['to_warehouse_id']   ?? 0);
            $transfer_date = trim($_POST['transfer_date'] ?? date('Y-m-d'));
            $notes         = trim($_POST['notes'] ?? '');

            if ($from_wh <= 0 || $to_wh <= 0) {
                throw new \Exception('Please select both source and destination warehouses.');
            }
            if ($from_wh === $to_wh) {
                throw new \Exception('Source and destination warehouses cannot be the same.');
            }
            assert_tenant_warehouse($pdo, $cid, $from_wh); // fix SEC-04
            assert_tenant_warehouse($pdo, $cid, $to_wh);
            if (empty($transfer_date)) {
                $transfer_date = date('Y-m-d');
            }
            if (!is_valid_calendar_date($transfer_date)) {
                throw new RuntimeException('Please enter a valid calendar date.');
            }
            assert_not_future($transfer_date);
            assert_period_open($pdo, $cid, $transfer_date);

            $ins = $pdo->prepare('
                INSERT INTO stock_transfers
                    (company_id, from_warehouse_id, to_warehouse_id, transfer_date, notes, status, created_by)
                VALUES (?, ?, ?, ?, ?, \'draft\', ?)
            ');
            $ins->execute([$cid, $from_wh, $to_wh, $transfer_date, $notes ?: null, $uid]);
            $new_id = (int)$pdo->lastInsertId();

            flash('Draft transfer TR-' . str_pad((string)$new_id, 6, '0', STR_PAD_LEFT) . ' created. Add products below.', 'success');
            header('Location: transfer_form.php?id=' . $new_id);
            exit;

        } catch (\Exception $e) {
            $error_msg = $e->getMessage();
        }
    }

    // ── B: Add Item to Draft ──────────────────────────────────────────────────
    elseif ($action === 'add_item' && $id > 0) {
        try {
            if (!$transfer || $transfer['status'] !== 'draft') {
                throw new \Exception('Transfer is not in draft status.');
            }

            $product_id = (int)($_POST['product_id'] ?? 0);
            $qty        = (float)($_POST['qty']        ?? 0);

            if ($product_id <= 0) {
                throw new \Exception('Please select a product.');
            }
            if ($qty <= 0) {
                throw new \Exception('Quantity must be greater than zero.');
            }

            // Check available source stock
            $stkStmt = $pdo->prepare('
                SELECT qty_on_hand FROM stock_levels
                WHERE product_id = ? AND warehouse_id = ? AND company_id = ?
                LIMIT 1
            ');
            $stkStmt->execute([$product_id, $transfer['from_warehouse_id'], $cid]);
            $stkRow = $stkStmt->fetch(\PDO::FETCH_ASSOC);
            $available = $stkRow ? (float)$stkRow['qty_on_hand'] : 0.0;

            if ($available < $qty) {
                throw new \Exception(
                    "Insufficient stock at source warehouse (Available: " .
                    number_format($available, 2) . ", Requested: " . number_format($qty, 2) . ")."
                );
            }

            $pdo->prepare('
                INSERT INTO stock_transfer_items (transfer_id, product_id, qty)
                VALUES (?, ?, ?)
            ')->execute([$id, $product_id, $qty]);

            flash('Product added to transfer.', 'success');
            header('Location: transfer_form.php?id=' . $id);
            exit;

        } catch (\Exception $e) {
            $error_msg = $e->getMessage();
        }
    }

    // ── C: Remove Item from Draft ─────────────────────────────────────────────
    elseif ($action === 'remove_item' && $id > 0) {
        try {
            if (!$transfer || $transfer['status'] !== 'draft') {
                throw new \Exception('Transfer is not in draft status.');
            }
            $item_id = (int)($_POST['item_id'] ?? 0);
            if ($item_id <= 0) {
                throw new \Exception('Invalid item.');
            }
            $pdo->prepare('DELETE FROM stock_transfer_items WHERE id = ? AND transfer_id = ?')
                ->execute([$item_id, $id]);
            flash('Item removed from transfer.', 'success');
            header('Location: transfer_form.php?id=' . $id);
            exit;

        } catch (\Exception $e) {
            $error_msg = $e->getMessage();
        }
    }

    // ── D: Complete Transfer (Atomic) ─────────────────────────────────────────
    elseif ($action === 'complete_transfer' && $id > 0) {
        try {
            if (!$transfer || $transfer['status'] !== 'draft') {
                throw new \Exception('Transfer is not in draft status.');
            }
            if (empty($items)) {
                throw new \Exception('Cannot complete an empty transfer. Please add at least one product.');
            }

            $tr_date = trim((string)($transfer['transfer_date'] ?? ''));
            if (!is_valid_calendar_date($tr_date)) {
                throw new RuntimeException('Please enter a valid calendar date.');
            }
            assert_not_future($tr_date);
            assert_period_open($pdo, $cid, $tr_date);

            $from_wh = (int)$transfer['from_warehouse_id'];
            $to_wh   = (int)$transfer['to_warehouse_id'];

            // Aggregate demand by product_id in ascending order (prevents duplicate-line bypass & deadlocks)
            $demand = [];
            $prod_names = [];
            foreach ($items as $item) {
                $pid = (int)$item['product_id'];
                $demand[$pid] = ($demand[$pid] ?? 0.0) + (float)$item['qty'];
                $prod_names[$pid] = (string)($item['product_name'] ?? "Product #$pid");
            }
            ksort($demand, SORT_NUMERIC);
            $pids = array_keys($demand);

            $pdo->beginTransaction();

            // 1. Single-submit claim
            form_nonce_claim($pdo, $cid);

            // 2. Concurrency-safe status claim on transfer header
            $lockStmt = $pdo->prepare("
                UPDATE stock_transfers
                   SET status = 'completed',
                       completed_by = ?,
                       completed_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND company_id = ? AND status = 'draft'
            ");
            $lockStmt->execute([$uid, $id, $cid]);
            if ($lockStmt->rowCount() === 0) {
                throw new RuntimeException('Transfer was already completed or is no longer a draft. Please refresh.');
            }

            // 3. Deterministic warehouse lock (ascending warehouse_id prevents A->B vs B->A deadlocks & warehouse-archive races)
            $wh_ids = [$from_wh, $to_wh];
            sort($wh_ids, SORT_NUMERIC);
            $whLock = $pdo->prepare('
                SELECT id, name, is_active
                FROM warehouses
                WHERE company_id = ? AND id IN (?, ?)
                ORDER BY id ASC
                FOR UPDATE
            ');
            $whLock->execute([$cid, $wh_ids[0], $wh_ids[1]]);
            $locked_whs = $whLock->fetchAll(\PDO::FETCH_ASSOC);
            if (count($locked_whs) !== 2) {
                throw new RuntimeException('Source or destination warehouse was not found.');
            }
            foreach ($locked_whs as $lw) {
                if ((int)$lw['is_active'] !== 1) {
                    throw new RuntimeException('Cannot complete transfer: warehouse "' . $lw['name'] . '" is inactive.');
                }
            }

            // 4. Deterministic stock_levels pre-lock across both warehouses (product_id ASC, warehouse_id ASC)
            $ph_pids = implode(',', array_fill(0, count($pids), '?'));
            $slLock = $pdo->prepare("
                SELECT product_id, warehouse_id, qty_on_hand
                FROM stock_levels
                WHERE company_id = ? AND product_id IN ($ph_pids) AND warehouse_id IN (?, ?)
                ORDER BY product_id ASC, warehouse_id ASC
                FOR UPDATE
            ");
            $slLock->execute(array_merge([$cid], $pids, $wh_ids));
            $avail_map = array_fill_keys($pids, 0.0);
            foreach ($slLock->fetchAll(\PDO::FETCH_ASSOC) as $slRow) {
                if ((int)$slRow['warehouse_id'] === $from_wh) {
                    $avail_map[(int)$slRow['product_id']] = (float)$slRow['qty_on_hand'];
                }
            }

            $allow_neg = !empty(feature_flag($cid, 'allow_negative_stock'));
            foreach ($demand as $pid => $req_qty) {
                $avail = $avail_map[$pid] ?? 0.0;
                if (!$allow_neg && $avail < ($req_qty - 0.0001)) {
                    throw new RuntimeException(
                        'Stock changed during processing; insufficient quantity for ' .
                        $prod_names[$pid] .
                        ' (Available: ' . number_format($avail, 2) .
                        ', Required: ' . number_format($req_qty, 2) . ').'
                    );
                }
            }

            // 5. Post atomic movements in deterministic product_id ASC order with transfer_date
            foreach ($demand as $pid => $req_qty) {
                post_stock_movement(
                    $pdo,
                    $pid,
                    $from_wh,
                    'transfer_out',
                    0.0,
                    $req_qty,
                    'transfer',
                    $id,
                    [
                        'memo' => 'Transfer OUT to ' . $transfer['to_warehouse_name'],
                        'date' => $tr_date,
                        'created_by' => $uid,
                    ]
                );

                post_stock_movement(
                    $pdo,
                    $pid,
                    $to_wh,
                    'transfer_in',
                    $req_qty,
                    0.0,
                    'transfer',
                    $id,
                    [
                        'memo' => 'Transfer IN from ' . $transfer['from_warehouse_name'],
                        'date' => $tr_date,
                        'created_by' => $uid,
                    ]
                );
            }

            audit_event($pdo, $cid, $uid, 'stock_transfer_complete', 'stock_transfer', $id,
                ['status' => 'draft'],
                ['status' => 'completed', 'from_warehouse_id' => $from_wh, 'to_warehouse_id' => $to_wh, 'transfer_date' => $tr_date, 'lines' => count($demand), 'from' => $transfer['from_warehouse_name'] ?? null, 'to' => $transfer['to_warehouse_name'] ?? null]);
            $pdo->commit();

            $ref = 'TR-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
            flash(
                $ref . ' completed successfully. Stock levels updated atomically across both warehouses.',
                'success'
            );
            header('Location: transfer_form.php?id=' . $id);
            exit;

        } catch (\Throwable $e) {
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
$tr_ref     = $transfer ? 'TR-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT) : null;
$page_title = $tr_ref ? 'Stock Transfer ' . $tr_ref : 'New Stock Transfer';

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
echo render_print_letterhead($pdo, $cid, 'Stock Transfer', $tr_ref ? (string)$tr_ref : 'Draft'); // v13.6 P3-5 print letterhead
echo '<style>@media print { form, .btn, .modal, .modal-backdrop, .dropdown-menu { display: none !important; } .table td:empty, .table th:empty { padding: 0 !important; } }</style>'; // v13.6: print = letterhead + document, no form controls
?>

<div class="page-header">
    <div>
        <a href="transfer_list.php" class="btn btn-sm btn-outline-secondary mb-2">
            <i class="bi bi-arrow-left me-1"></i>Back to Transfers
        </a>
        <?php if ($transfer): ?>
        <a href="transfer_print.php?id=<?= (int)$id ?>" class="btn btn-sm btn-outline-primary mb-2 ms-1" id="transferPrintBtn"><i class="bi bi-printer me-1"></i>Print Transfer Note</a>   <!-- v13.7 B1 -->
        <?php endif; ?>
        <h1 class="page-title mt-1">
            <i class="bi bi-arrow-left-right me-2"></i>
            <?= $tr_ref ? htmlspecialchars($tr_ref) : 'New Stock Transfer' ?>
        </h1>
    </div>
    <?php if ($transfer): ?>
        <?php if ($transfer['status'] === 'draft'): ?>
            <span class="badge bg-warning text-dark fs-6 px-3 py-2">
                <i class="bi bi-pencil me-1"></i>Draft
            </span>
        <?php else: ?>
            <span class="badge bg-success fs-6 px-3 py-2">
                <i class="bi bi-check-circle me-1"></i>Completed
            </span>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php if ($error_msg): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-4" role="alert">
        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
        <div><strong>Error:</strong> <?= htmlspecialchars($error_msg) ?></div>
    </div>
<?php endif; ?>

<?php if (!$transfer): ?>
<!-- ── STEP A: Create New Draft ──────────────────────────────────────────────── -->
<div class="row justify-content-center">
    <div class="col-lg-6">
        <div class="card shadow">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-plus-circle me-1"></i>Create Stock Transfer
                </h6>
            </div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="action" value="create_transfer">

                    <div class="mb-3">
                        <label class="form-label fw-semibold">From Warehouse <span class="text-danger">*</span></label>
                        <select name="from_warehouse_id" class="form-select" required id="fromWhSel">
                            <option value="">— Select Source —</option>
                            <?php foreach ($warehouses as $wh): ?>
                                <option value="<?= e($wh['id']) ?>"><?= htmlspecialchars($wh['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold">To Warehouse <span class="text-danger">*</span></label>
                        <select name="to_warehouse_id" class="form-select" required id="toWhSel">
                            <option value="">— Select Destination —</option>
                            <?php foreach ($warehouses as $wh): ?>
                                <option value="<?= e($wh['id']) ?>"><?= htmlspecialchars($wh['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text text-danger d-none" id="sameWhWarning">
                            Source and destination must be different warehouses.
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-semibold">Transfer Date <span class="text-danger">*</span></label>
                        <input type="date" name="transfer_date" class="form-control"
                               value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required>
                    </div>

                    <div class="mb-4">
                        <label class="form-label fw-semibold">Notes <span class="text-muted fw-normal small">(optional)</span></label>
                        <textarea name="notes" class="form-control" rows="2"
                                  placeholder="Reason for transfer, reference number…"></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary btn-lg w-100 fw-semibold" id="createTransferBtn">
                        <i class="bi bi-arrow-right-circle me-1"></i>Create Draft Transfer
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
<script>
(function() {
    const fromSel = document.getElementById('fromWhSel');
    const toSel   = document.getElementById('toWhSel');
    const warn    = document.getElementById('sameWhWarning');
    const btn     = document.getElementById('createTransferBtn');

    function check() {
        const same = fromSel.value && toSel.value && fromSel.value === toSel.value;
        warn.classList.toggle('d-none', !same);
        btn.disabled = same;
    }
    fromSel.addEventListener('change', check);
    toSel.addEventListener('change', check);
})();
</script>

<?php else: ?>
<!-- ── STEP B: Manage Existing Transfer ──────────────────────────────────────── -->

<div class="row g-4">

    <!-- ── Left: Transfer Summary ────────────────────────────────────────────── -->
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-file-earmark-text me-1"></i>Transfer Summary
                </h6>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-5 text-muted small">Reference</dt>
                    <dd class="col-7 fw-bold"><?= htmlspecialchars($tr_ref) ?></dd>

                    <dt class="col-5 text-muted small">Date</dt>
                    <dd class="col-7"><?= htmlspecialchars($transfer['transfer_date']) ?></dd>

                    <dt class="col-5 text-muted small">From</dt>
                    <dd class="col-7">
                        <i class="bi bi-building me-1 text-muted"></i>
                        <?= htmlspecialchars($transfer['from_warehouse_name']) ?>
                    </dd>

                    <dt class="col-5 text-muted small">To</dt>
                    <dd class="col-7">
                        <i class="bi bi-building-check me-1 text-success"></i>
                        <?= htmlspecialchars($transfer['to_warehouse_name']) ?>
                    </dd>

                    <?php if (!empty($transfer['notes'])): ?>
                    <dt class="col-5 text-muted small">Notes</dt>
                    <dd class="col-7 small"><?= htmlspecialchars($transfer['notes']) ?></dd>
                    <?php endif; ?>
                </dl>

                <hr>

                <div class="text-center p-2 rounded"
                     style="background:<?= $transfer['status'] === 'completed' ? '#19875411' : '#ffc10711' ?>; border: 1px solid <?= $transfer['status'] === 'completed' ? '#19875466' : '#ffc10766' ?>;">
                    <div class="fw-bold fs-5 <?= $transfer['status'] === 'completed' ? 'text-success' : 'text-warning' ?>">
                        <?= count($items) ?> product<?= count($items) !== 1 ? 's' : '' ?> on this transfer
                    </div>
                </div>

                <?php if ($transfer['status'] === 'completed'): ?>
                <div class="alert alert-success mt-3 small mb-0 py-2">
                    <i class="bi bi-check-circle-fill me-1"></i>
                    Transfer complete. Inventory has been atomically moved across both warehouses.
                </div>
                <?php else: ?>
                <div class="alert alert-warning mt-3 small mb-0 py-2">
                    <i class="bi bi-info-circle me-1"></i>
                    Draft transfer. Add products below, then complete to move stock.
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ── Right: Items Table + Actions ─────────────────────────────────────── -->
    <div class="col-lg-8">

        <!-- Items Table -->
        <div class="card shadow-sm mb-4">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-list-ul me-1"></i>Transfer Items
                </h6>
            </div>
            <div class="card-body p-0">
                <?php if (empty($items)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-box d-block fs-3 mb-2"></i>
                        No products added yet. Use the form below to add items.
                    </div>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Product</th>
                                <th>SKU</th>
                                <th class="text-end">Transfer Qty</th>
                                <?php if ($transfer['status'] === 'draft'): ?>
                                <th class="text-center">Remove</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td class="fw-semibold"><?= htmlspecialchars($item['product_name']) ?></td>
                                    <td class="text-muted small font-monospace"><?= htmlspecialchars($item['sku']) ?></td>
                                    <td class="text-end fw-bold"><?= number_format((float)$item['qty'], 2) ?></td>
                                    <?php if ($transfer['status'] === 'draft'): ?>
                                    <td class="text-center">
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="action"  value="remove_item">
                                            <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    onclick="return confirm('Remove this item from the transfer?');">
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

        <?php if ($transfer['status'] === 'draft'): ?>

        <!-- Add Product Form -->
        <div class="card shadow-sm mb-4">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-plus-circle me-1"></i>Add Product to Transfer
                </h6>
            </div>
            <div class="card-body">
                <form method="POST" class="row g-3 align-items-end">
                    <input type="hidden" name="action" value="add_item">

                    <div class="col-md-6">
                        <label class="form-label fw-semibold small">Product <span class="text-danger">*</span></label>
                        <select name="product_id" class="form-select" required id="addProductSel">
                            <option value="">— Select Product —</option>
                            <?php foreach ($products as $p):
                                $av = (float)($p['avail_qty'] ?? 0);
                                $avStr = rtrim(rtrim(number_format($av, 4, '.', ''), '0'), '.');
                                $uStr = trim((string)($p['uom_abbr'] ?? ''));
                            ?>
                                <option value="<?= e($p['id']) ?>"
                                        data-sku="<?= htmlspecialchars($p['sku']) ?>"
                                        data-avail="<?= htmlspecialchars((string)$av) ?>"
                                        data-uom="<?= htmlspecialchars($uStr) ?>">
                                    <?= htmlspecialchars($p['name']) ?> [<?= htmlspecialchars($p['sku']) ?>] — Avail: <?= htmlspecialchars($avStr . ($uStr !== '' ? ' ' . $uStr : '')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text d-none" id="transferAvailHint"></div>
                    </div>

                    <div class="col-md-3">
                        <label class="form-label fw-semibold small">Quantity <span class="text-danger">*</span></label>
                        <input type="number" name="qty" id="addQtyInput" class="form-control"
                               min="0.01" step="0.01" placeholder="0.00" required>
                    </div>

                    <div class="col-md-3">
                        <button type="submit" class="btn btn-success w-100">
                            <i class="bi bi-plus-lg me-1"></i>Add Item
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Complete Transfer Button -->
        <?php if (!empty($items)): ?>
        <div class="card shadow-sm border-primary">
            <div class="card-body">
                <h6 class="fw-bold text-primary mb-3">
                    <i class="bi bi-check2-all me-1"></i>Complete & Dispatch Transfer
                </h6>
                <p class="text-muted small mb-3">
                    This action is <strong>irreversible</strong>. It will atomically:
                </p>
                <ul class="small text-muted mb-3">
                    <li>Deduct transferred quantities from <strong><?= htmlspecialchars($transfer['from_warehouse_name']) ?></strong></li>
                    <li>Add transferred quantities to <strong><?= htmlspecialchars($transfer['to_warehouse_name']) ?></strong></li>
                    <li>Record immutable <code>transfer_out</code> and <code>transfer_in</code> entries in the stock ledger</li>
                </ul>
                <form method="POST" id="completeForm">
                    <?= form_nonce_field() ?>
                    <input type="hidden" name="action" value="complete_transfer">
                    <button type="submit"
                            class="btn btn-primary btn-lg w-100 fw-semibold"
                            id="completeBtn"
                            onclick="return confirm('Complete transfer <?= htmlspecialchars($tr_ref) ?>?\n\nThis will atomically move stock between warehouses and cannot be undone.');">
                        <i class="bi bi-arrow-left-right me-1"></i>
                        Complete &amp; Dispatch Transfer
                    </button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php else: ?>
        <!-- Completed Lock Banner -->
        <div class="alert alert-success d-flex align-items-center gap-2 mb-0">
            <i class="bi bi-check-circle-fill fs-4"></i>
            <div>
                <strong>Transfer Completed.</strong>
                Inventory has been atomically transferred across both warehouses.
                Immutable <code>transfer_out</code> and <code>transfer_in</code> entries
                have been recorded in the stock ledger.
            </div>
        </div>
        <?php endif; ?>

    </div><!-- /col -->
</div><!-- /row -->

<script>
(function() {
    const prodSel = document.getElementById('addProductSel');
    const qtyInp  = document.getElementById('addQtyInput');
    const hint    = document.getElementById('transferAvailHint');
    if (prodSel && hint) {
        const fromWhName = <?= json_encode((string)$transfer['from_warehouse_name']) ?>;
        const syncAvail = () => {
            const opt = prodSel.selectedOptions[0];
            if (!opt || !opt.value) {
                hint.classList.add('d-none');
                hint.textContent = '';
                if (qtyInp) qtyInp.removeAttribute('max');
                return;
            }
            const avail = parseFloat(opt.dataset.avail || '0');
            const uom = opt.dataset.uom ? (' ' + opt.dataset.uom) : '';
            hint.textContent = 'Available in ' + fromWhName + ': ' + avail.toLocaleString('en-US', {maximumFractionDigits: 4}) + uom;
            hint.classList.remove('d-none', 'text-danger', 'text-muted');
            hint.classList.add(avail <= 0 ? 'text-danger' : 'text-muted');
            if (qtyInp) {
                if (avail > 0) qtyInp.setAttribute('max', String(avail));
                else qtyInp.removeAttribute('max');
            }
        };
        prodSel.addEventListener('change', syncAvail);
        syncAvail();
    }

    const btn = document.getElementById('completeBtn');
    const form = document.getElementById('completeForm');
    if (form && btn) {
        form.addEventListener('submit', function() {
            if (!btn.disabled) {
                setTimeout(function() {
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Processing…';
                }, 50);
            }
        });
    }
})();
</script>
<?php endif; // end $transfer check ?>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
