<?php
declare(strict_types=1);
/**
 * modules/sales/return_view.php — Sales Return Processor & Detail View
 * For draft returns: presents Post button that atomically reverses inventory,
 * credits customer balance, and posts the double-entry GL journal.
 * For posted returns: read-only audit trail.
 */

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/returns_engine.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.returns'); // UI-02: same rule as the sidebar link
require_module('sales');
require_permission('invoices.view');
// Fix SEC-10: posting a return writes GL + stock — dedicated permission
require_permission_on_post('sales.returns.post');

$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$pdo = get_pdo();

if (!feature_flag($cid, 'sales_returns')) {
    flash('Sales Returns module is not active for your account.', 'danger');
    header('Location: index.php');
    exit;
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    flash('Invalid return ID.', 'danger');
    header('Location: returns_list.php');
    exit;
}

// ─── Fetch return header (JOIN through invoice to get customer + warehouse) ──
$bk = booker_scope_sql('i', $cid); // v10 0.5: territory lock
$hdrStmt = $pdo->prepare("
    SELECT
        sr.*,
        i.invoice_number,
        i.customer_id,
        i.warehouse_id  AS invoice_warehouse_id,
        COALESCE(c.name, 'Walk-in')          AS customer_name,
        c.id            AS customer_id
    FROM sales_returns sr
    JOIN invoices  i ON sr.invoice_id = i.id
    LEFT JOIN customers c ON i.customer_id = c.id AND c.company_id = i.company_id
    WHERE sr.id = ? AND sr.company_id = ?{$bk['sql']}
    LIMIT 1
");
$hdrStmt->execute(array_merge([$id, $cid], $bk['params']));
$return = $hdrStmt->fetch(\PDO::FETCH_ASSOC);

if (!$return) {
    flash('Sales Return not found.', 'danger');
    header('Location: returns_list.php');
    exit;
}

// v13.6 N-5: read-only target warehouse preview (GET never writes); posting re-resolves it under lock
$rt_target = null; $rt_error = '';
try {
    if ($return['status'] === 'draft') {
        $rt_target = sales_return_target_warehouse($pdo, $cid, (int)$return['invoice_warehouse_id'], false);
    } elseif (!empty($return['received_warehouse_id'])) {
        $rw = $pdo->prepare('SELECT name FROM warehouses WHERE id = ? AND company_id = ?');
        $rw->execute([(int)$return['received_warehouse_id'], $cid]);
        $rt_target = ['name' => (string)$rw->fetchColumn(), 'rerouted' => (int)$return['received_warehouse_id'] !== (int)$return['invoice_warehouse_id']];
    }
} catch (Throwable $e) {
    $rt_error = $e->getMessage();
}

// ─── Fetch line items ────────────────────────────────────────────────────────
$itemStmt = $pdo->prepare("
    SELECT
        sri.id,
        sri.product_id,
        sri.qty,
        sri.bonus_qty,
        sri.amount,
        COALESCE(p.name, 'Removed product') AS product_name,
        COALESCE(p.sku, '—') AS sku,
        (sri.amount / NULLIF(sri.qty, 0)) AS unit_price
    FROM sales_return_items sri
    LEFT JOIN products p ON sri.product_id = p.id   -- REF-02 fallback
    WHERE sri.sales_return_id = ?
    ORDER BY sri.id ASC
");
$itemStmt->execute([$id]);
$items = $itemStmt->fetchAll(\PDO::FETCH_ASSOC);

$error_msg = null;

// ─────────────────────────────────────────────────────────────────────────────
// POST HANDLER — Post Return to General Ledger
// ─────────────────────────────────────────────────────────────────────────────
// v14 T1-M5: cancel a draft (releases the reserved quantities)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_draft'])) {
    try {
        $pdo->beginTransaction();
        cancel_sales_return($pdo, $cid, $uid, $id);
        $pdo->commit();
        flash('Draft return cancelled — the invoice quantities are free again.', 'success');
        header('Location: return_view.php?id=' . $id);
        exit;
    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error_msg = $e->getMessage();
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['post_return'])) {
    try {
        // WF-04: one engine call reverses revenue (6100), output tax (2100), WHT (1400),
        // COGS (1300/5000), restocks sold + bonus units and updates the invoice document side.
        $pdo->beginTransaction();
        $opt = ['refund_from' => (string)($_POST['refund_from'] ?? ''), 'refund_mode' => ($_POST['refund_mode'] ?? 'credit') === 'refund' ? 'refund' : 'credit'];
        $res = post_sales_return($pdo, $cid, $uid, $id, $opt);   // v14 FIN-H3 / FIN-M4
        $pdo->commit();

        $sr_ref = 'SR-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
        if ($res['walkin']) {
            $how = 'refund PKR ' . number_format($res['credit'], 2) . ' paid out';
        } else {
            $how = 'invoice reduced PKR ' . number_format($res['applied'], 2)
                 . ($res['refund'] > 0 ? ', customer credit PKR ' . number_format($res['refund'], 2) : '')
                 . ($res['refunded'] > 0 ? ', refunded PKR ' . number_format($res['refunded'], 2) : '');
        }
        flash($sr_ref . ' posted: inventory restocked, GL reversed, ' . $how . '.', 'success');
        header('Location: return_view.php?id=' . $id);
        exit;

    } catch (\Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error_msg = $e->getMessage();
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// FRONTEND
// ─────────────────────────────────────────────────────────────────────────────
$sr_ref   = 'SR-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
$page_title = 'Sales Return ' . $sr_ref;

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <a href="returns_list.php" class="btn btn-sm btn-outline-secondary mb-2">
            <i class="bi bi-arrow-left me-1"></i>Back to Returns
        </a>
        <h1 class="page-title mt-1">
            <i class="bi bi-arrow-counterclockwise me-2"></i><?= htmlspecialchars($sr_ref) ?>
        </h1>
    </div>
    <?php if ($return['status'] === 'draft'): ?>
        <span class="badge bg-warning text-dark fs-6 px-3 py-2">
            <i class="bi bi-pencil me-1"></i>Draft — Pending GL Post
        </span>
    <?php else: ?>
        <span class="badge bg-success fs-6 px-3 py-2">
            <i class="bi bi-check-circle me-1"></i>Posted
        </span>
    <?php endif; ?>
</div>

<?php if ($error_msg): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-4" role="alert">
        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
        <div><strong>Error:</strong> <?= htmlspecialchars($error_msg) ?></div>
    </div>
<?php endif; ?>

<div class="row g-4">

    <!-- ── Left: Return Summary ──────────────────────────────────────────────── -->
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-file-earmark-text me-1"></i>Return Summary
                </h6>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-5 text-muted small">Reference</dt>
                    <dd class="col-7 fw-bold"><?= htmlspecialchars($sr_ref) ?></dd>

                    <dt class="col-5 text-muted small">Return Date</dt>
                    <dd class="col-7"><?= htmlspecialchars($return['return_date']) ?></dd>

                    <dt class="col-5 text-muted small">Invoice #</dt>
                    <dd class="col-7">
                        <a href="index.php" class="text-decoration-none">
                            <?= htmlspecialchars($return['invoice_number']) ?>
                        </a>
                    </dd>

                    <dt class="col-5 text-muted small">Customer</dt>
                    <dd class="col-7"><?= htmlspecialchars($return['customer_name']) ?></dd>

                    <?php if (!empty($return['reason'])): ?>
                    <dt class="col-5 text-muted small">Reason</dt>
                    <dd class="col-7"><?= htmlspecialchars($return['reason']) ?></dd>
                    <?php endif; ?>
                </dl>

                <hr>

                <div class="text-center p-3 rounded"
                     style="background: linear-gradient(135deg, <?= $return['status'] === 'posted' ? '#19875422' : '#ffc10722' ?>, <?= $return['status'] === 'posted' ? '#19875411' : '#ffc10711' ?>); border: 1px solid <?= $return['status'] === 'posted' ? '#19875466' : '#ffc10766' ?>;">
                    <div class="text-muted small mb-1">Total Return Value</div>
                    <div class="fw-bold fs-3 <?= $return['status'] === 'posted' ? 'text-success' : 'text-warning' ?>">
                        PKR <?= number_format((float)$return['total_amount'], 2) ?>
                    </div>
                </div>

                <?php if ($return['status'] === 'reversed'): /* v13 T7-01 */ ?>
                <div class="alert alert-secondary mt-3 small mb-0 py-2" id="returnReversedNote">
                    <i class="bi bi-arrow-counterclockwise me-1"></i> This return duplicated an earlier return of the same item and was reversed by a correcting journal entry. Stock, receivable and sales returns are restored.
                </div>
                <?php endif; ?>
                <?php if ($rt_error !== ''): ?>
                <div class="alert alert-danger mt-3 small mb-0 py-2" id="returnRerouteBanner"><i class="bi bi-exclamation-octagon me-1"></i><?= e($rt_error) ?></div>
                <?php elseif ($rt_target && $rt_target['rerouted']): ?>
                <div class="alert alert-info mt-3 small mb-0 py-2" id="returnRerouteBanner">
                    <i class="bi bi-signpost-split me-1"></i>
                    The invoice's warehouse is archived. Returned stock <?= $return['status'] === 'draft' ? 'will be' : 'was' ?> received into
                    <strong><?= e($rt_target['name']) ?></strong> (default warehouse), costed at the original sale cost.
                </div>
                <?php endif; ?>
                <?php if ($return['status'] === 'draft'): ?>
                <div class="alert alert-warning mt-3 small mb-0 py-2">
                    <i class="bi bi-info-circle me-1"></i>
                    Posting will <strong>restock inventory</strong>, reduce the
                    <strong>customer balance</strong>, and post entries to
                    <strong>6100 Sales Returns</strong> and <strong>1200 AR</strong>.
                </div>
                <?php else: ?>
                <div class="alert alert-success mt-3 small mb-0 py-2">
                    <i class="bi bi-check-circle-fill me-1"></i>
                    This return is posted. Stock has been returned to warehouse and customer ledger credited.
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ── Right: Line Items + Action ──────────────────────────────────────── -->
    <div class="col-lg-8">
        <div class="card shadow-sm mb-4">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-list-ul me-1"></i>Returned Items
                </h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Product</th>
                                <th>SKU</th>
                                <th class="text-end">Return Qty</th>
                                <th class="text-end">Unit Price</th>
                                <th class="text-end">Line Total (PKR)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td class="fw-semibold"><?= htmlspecialchars($item['product_name']) ?></td>
                                    <td class="text-muted small"><?= htmlspecialchars($item['sku']) ?></td>
                                    <td class="text-end"><?= number_format((float)$item['qty'], 2) ?><?php if ((float)$item['bonus_qty'] > 0): ?> <span class="small text-success">+<?= number_format((float)$item['bonus_qty'], 2) ?> bonus</span><?php endif; ?></td>
                                    <td class="text-end">
                                        PKR <?= number_format((float)($item['unit_price'] ?? 0), 4) ?>
                                    </td>
                                    <td class="text-end fw-semibold">
                                        PKR <?= number_format((float)$item['amount'], 2) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr>
                                <td colspan="4" class="text-end fw-bold">Grand Total:</td>
                                <td class="text-end fw-bold">
                                    PKR <?= number_format((float)$return['total_amount'], 2) ?>
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>

        <?php if ($return['status'] === 'draft'): ?>
        <!-- ── Post Button ─────────────────────────────────────────────────── -->
        <div class="card shadow-sm border-warning">
            <div class="card-body">
                <h6 class="fw-bold text-warning mb-3">
                    <i class="bi bi-exclamation-triangle me-1"></i>Post to General Ledger
                </h6>
                <p class="text-muted small mb-3">
                    This action is <strong>irreversible</strong>. It will:
                </p>
                <ul class="small text-muted mb-3">
                    <li>Restock all returned items to the originating warehouse</li>
                    <li>Reduce the customer's outstanding balance by PKR <?= number_format((float)$return['total_amount'], 2) ?></li>
                    <li>Debit Account 6100 (Sales Returns) and Credit Account 1200 (Accounts Receivable)</li>
                </ul>
                <?php if (user_can('sales.returns.post')): ?>
                <form method="POST" id="postReturnForm">
                    <?php
                    // v14 FIN-H3 / FIN-M4: where the money goes back from
                    require_once __DIR__ . '/../../includes/bank_engine.php';
                    $iv = $pdo->prepare('SELECT customer_id, amount_paid, balance_due FROM invoices WHERE id = ? AND company_id = ?');
                    $iv->execute([(int)$return['invoice_id'], $cid]);
                    $ivr = $iv->fetch(PDO::FETCH_ASSOC) ?: ['customer_id' => null, 'amount_paid' => 0, 'balance_due' => 0];
                    $settled = liquid_value_for($pdo, $cid, invoice_settled_account($pdo, $cid, (int)$return['invoice_id']));
                    $paid_part = max(0, (float)$return['total_amount'] - (float)$ivr['balance_due']);
                    ?>
                    <?php if (empty($ivr['customer_id'])): ?>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="refundFrom">Refund from</label>
                        <?= liquid_picker($pdo, $cid, 'refund_from', $settled, 'refundFrom') ?>
                        <div class="form-text">Defaults to the account this sale was paid into.</div>
                    </div>
                    <?php elseif ($paid_part > 0.004): ?>
                    <div class="mb-3">
                        <div class="small fw-semibold mb-1">PKR <?= number_format($paid_part, 2) ?> of this return was already paid</div>
                        <div class="form-check"><input class="form-check-input" type="radio" name="refund_mode" id="rmCredit" value="credit" checked>
                            <label class="form-check-label small" for="rmCredit">Keep as customer credit (advance)</label></div>
                        <div class="form-check"><input class="form-check-input" type="radio" name="refund_mode" id="rmRefund" value="refund">
                            <label class="form-check-label small" for="rmRefund">Refund now from</label></div>
                        <?= liquid_picker($pdo, $cid, 'refund_from', $settled, 'refundFrom') ?>
                    </div>
                    <?php endif; ?>
                    <button type="submit"
                            name="post_return"
                            class="btn btn-danger btn-lg w-100 fw-semibold"
                            id="postReturnBtn"
                            onclick="return confirm('Post <?= htmlspecialchars($sr_ref) ?>?\n\nThis will atomically reverse physical stock and credit the customer ledger.\n\nThis cannot be undone.');">
                        <i class="bi bi-arrow-counterclockwise me-1"></i>
                        Post Return to General Ledger
                    </button>
                </form>
                <form method="POST" class="mt-2" onsubmit="return confirm('Cancel this draft return? Nothing has been posted yet.');">
                    <button type="submit" name="cancel_draft" value="1" class="btn btn-outline-secondary w-100" id="cancelDraftBtn">Cancel draft</button>
                </form>
                <?php else: ?>
                <div class="alert alert-secondary small mb-0">You do not have permission to post sales returns.</div>
                <?php endif; ?>
            </div>
        </div>
        <?php elseif ($return['status'] === 'cancelled'): ?>
        <div class="alert alert-secondary mb-0"><strong>Draft cancelled.</strong> Nothing was posted; the invoice quantities were released.</div>
        <?php else: ?>
        <div class="alert alert-success d-flex align-items-center gap-2 mb-0">
            <i class="bi bi-check-circle-fill fs-4"></i>
            <div>
                <strong>Return Posted.</strong>
                Stock has been returned to warehouse and the customer ledger has been credited.
                A balanced journal entry has been recorded in the General Ledger.
            </div>
        </div>
        <?php endif; ?>
    </div>

</div>

<script>
(function () {
    const form = document.getElementById('postReturnForm');
    if (form) {
        form.addEventListener('submit', function () {
            const btn = document.getElementById('postReturnBtn');
            if (btn && !btn.disabled) {
                // Only disable after confirm dialog passes
                setTimeout(function () {
                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Posting…';
                }, 50);
            }
        });
    }
})();
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
