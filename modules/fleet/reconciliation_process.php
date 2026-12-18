<?php
declare(strict_types=1);
/**
 * modules/fleet/reconciliation_process.php — Cash Reconciliation Processor
 * Compares physical cash received against manifest collected total,
 * clears 1015 Cash-in-Transit, posts to 1000 Cash (or 1010 Bank if chosen),
 * and routes variances to 6900 Cash Short/Over. Full double-entry integrity.
 */


require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/bank_engine.php';

require_login();
require_module('fleet');
require_permission('fleet.view');

// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_permission_on_post('fleet.manage');
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$pdo = get_pdo();
$id  = (int)($_GET['id'] ?? 0);

if ($id <= 0) {
    flash('Invalid manifest ID.', 'danger');
    header('Location: reconciliation_list.php');
    exit;
}

// ─── Fetch manifest ──────────────────────────────────────────────────────────
$mStmt = $pdo->prepare("
    SELECT m.*,
           COALESCE(d.name, '(removed)') AS driver_name,
           COALESCE(v.registration_no, '(removed)') AS vehicle_reg
    FROM manifests m
    LEFT JOIN drivers  d ON m.driver_id  = d.id
    LEFT JOIN vehicles v ON m.vehicle_id = v.id
    WHERE m.id = ? AND m.company_id = ?
");
$mStmt->execute([$id, $cid]);
$manifest = $mStmt->fetch(PDO::FETCH_ASSOC);

if (!$manifest) {
    flash('Manifest not found.', 'danger');
    header('Location: reconciliation_list.php');
    exit;
}

if ((int)$manifest['is_reconciled'] === 1) {
    flash('Manifest #' . str_pad((string)$id, 6, '0', STR_PAD_LEFT) . ' has already been reconciled.', 'warning');
    header('Location: reconciliation_list.php');
    exit;
}

if (!in_array($manifest['status'], ['completed', 'partially_delivered'], true)) {
    flash('Only completed manifests can be reconciled.', 'danger');
    header('Location: reconciliation_list.php');
    exit;
}

$error_msg = null;

// ─────────────────────────────────────────────────────────────────────────────
// POST HANDLER — Reconciliation Transaction
// ─────────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // ── Resolve COA IDs — fix FIN-21: user picks the receiving account (Cash 1000 default) ──
        $recv_code = (($_POST['receiving_account'] ?? '1000') === '1010') ? '1010' : '1000';
        $coa_map      = require_accounts($pdo, $cid, [$recv_code, '1015', '6900']);
        $coa_cash     = $coa_map[$recv_code];
        // v13.1: a bank deposit may go to a specific bank / wallet (102x) — tenant + active checked by the shared
        // resolver; none chosen or bank_accounts OFF → 1010 Bank Account. Invalid / foreign ids are refused.
        $bank = $recv_code === '1010' ? bank_resolve($pdo, $cid, $_POST['bank_account_id'] ?? null) : null;
        if ($bank) {
            $coa_cash = (int)$bank['account_id'];
        }
        $coa_transit  = $coa_map['1015'];
        $coa_variance = $coa_map['6900'];
        // ── Extract & validate inputs ─────────────────────────────────────────
        $expected_cash = (float)$manifest['collected_cash_total'];
        $actual_cash   = (float)($_POST['actual_cash'] ?? -1);
        $notes         = trim($_POST['notes'] ?? '');

        if ($actual_cash < 0) {
            throw new Exception("Actual cash amount cannot be negative.");
        }

        $variance = $actual_cash - $expected_cash;

        // ── Open transaction ──────────────────────────────────────────────────
        $pdo->beginTransaction();

        // ── Concurrency-safe update ───────────────────────────────────────────
        $lockStmt = $pdo->prepare("
            UPDATE manifests
               SET is_reconciled        = 1,
                   variance_amount      = ?,
                   reconciliation_notes = ?,
                   reconciled_by        = ?,
                   reconciled_at        = CURRENT_TIMESTAMP
             WHERE id            = ?
               AND company_id    = ?
               AND is_reconciled = 0
        ");
        $lockStmt->execute([
            $variance,
            $notes ?: null,
            $uid,
            $id,
            $cid,
        ]);

        if ($lockStmt->rowCount() === 0) {
            throw new Exception("Manifest was already reconciled by another user. Please refresh the page.");
        }

        // ── Build GL lines (only if there is cash to move) ───────────────────
        if ($expected_cash > 0.0001 || $actual_cash > 0.0001) {
            $lines = [];

            // 1. Credit 1015 Cash-in-Transit: removes the custody asset entry
            $lines[] = [
                'account_id'  => $coa_transit,
                'debit'       => 0.0,
                'credit'      => $expected_cash,
                'entity_type' => 'none',
                'entity_id'   => null,
                'memo'        => 'Clear cash in transit — Manifest #' . str_pad((string)$id, 6, '0', STR_PAD_LEFT),
            ];

            // 2. Debit receiving account (1000 Cash on Hand by default, or 1010 Bank)
            $lines[] = [
                'account_id'  => $coa_cash,
                'debit'       => $actual_cash,
                'credit'      => 0.0,
                'entity_type' => 'none',
                'entity_id'   => null,
                'memo'        => ($bank ? 'Deposited to ' . $bank['bank_name'] . ' (' . $bank['account_code'] . ')' : ($recv_code === '1010' ? 'Deposited to bank (1010)' : 'Physical cash received in vault')) . ' — Manifest #' . str_pad((string)$id, 6, '0', STR_PAD_LEFT),
            ];

            // 3. Variance leg (shorts and overs balance the entry)
            if ($variance < -0.0001) {
                // Shortage: driver handed in less than expected
                // Debit 6900 Cash Short/Over (expense)
                $lines[] = [
                    'account_id'  => $coa_variance,
                    'debit'       => abs($variance),
                    'credit'      => 0.0,
                    'entity_type' => 'none',
                    'entity_id'   => null,
                    'memo'        => 'Cash shortage on manifest #' . str_pad((string)$id, 6, '0', STR_PAD_LEFT),
                ];
            } elseif ($variance > 0.0001) {
                // Overage: driver handed in more than expected
                // Credit 6900 Cash Short/Over (income offset)
                $lines[] = [
                    'account_id'  => $coa_variance,
                    'debit'       => 0.0,
                    'credit'      => $variance,
                    'entity_type' => 'none',
                    'entity_id'   => null,
                    'memo'        => 'Cash overage on manifest #' . str_pad((string)$id, 6, '0', STR_PAD_LEFT),
                ];
            }

            // Post the balanced journal entry
            postJournalEntry(
                $pdo,
                $cid,
                date('Y-m-d'),
                'manifest_reconciliation',
                $id,
                'Manifest #' . str_pad((string)$id, 6, '0', STR_PAD_LEFT) . ' Cash Reconciliation',
                $lines,
                $uid
            );
        }

        audit_event($pdo, $cid, $uid, 'manifest_reconcile', 'manifest', $id, ['is_reconciled' => 0, 'expected_cash' => $expected_cash],
            ['is_reconciled' => 1, 'actual_cash' => $actual_cash, 'variance' => round($variance, 2), 'receiving_account' => $bank ? $bank['account_code'] : $recv_code,
             'bank_account_id' => $bank ? (int)$bank['id'] : null]); // v10 0.7 / v13.1
        $pdo->commit();

        $manifestRef = '#' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
        if (abs($variance) < 0.001) {
            flash("Manifest {$manifestRef} reconciled — Exact match. Cash-in-Transit cleared.", 'success');
        } elseif ($variance < 0) {
            flash("Manifest {$manifestRef} reconciled — Shortage of PKR " . number_format(abs($variance), 2) . " posted to Cash Short/Over.", 'warning');
        } else {
            flash("Manifest {$manifestRef} reconciled — Overage of PKR " . number_format($variance, 2) . " posted to Cash Short/Over.", 'info');
        }

        header('Location: reconciliation_list.php');
        exit;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error_msg = $e->getMessage();
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// FRONTEND
// ─────────────────────────────────────────────────────────────────────────────
$expected_cash   = (float)$manifest['collected_cash_total'];
$bank_opts       = bank_enabled($cid) ? bank_list($pdo, $cid) : [];   // v13.1
$manifest_ref    = '#' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
$page_title      = 'Reconcile Manifest ' . $manifest_ref;

require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <a href="reconciliation_list.php" class="btn btn-sm btn-outline-secondary mb-2">
            <i class="bi bi-arrow-left me-1"></i>Back to Queue
        </a>
        <h1 class="page-title mt-1">
            <i class="bi bi-cash-coin me-2"></i>Reconcile Manifest <?= htmlspecialchars($manifest_ref) ?>
        </h1>
    </div>
    <span class="badge bg-warning text-dark fs-6 px-3 py-2">
        <i class="bi bi-hourglass-split me-1"></i>Pending Reconciliation
    </span>
</div>

<?php if ($error_msg): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 mb-4" role="alert">
        <i class="bi bi-exclamation-triangle-fill fs-5"></i>
        <div><strong>Error:</strong> <?= htmlspecialchars($error_msg) ?></div>
    </div>
<?php endif; ?>

<div class="row g-4">

    <!-- ── Left: Manifest Summary Card ─────────────────────────────────────── -->
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-file-earmark-text me-1"></i>Manifest Summary
                </h6>
            </div>
            <div class="card-body">

                <dl class="row mb-0">
                    <dt class="col-5 text-muted small">Manifest</dt>
                    <dd class="col-7 fw-bold"><?= htmlspecialchars($manifest_ref) ?></dd>

                    <dt class="col-5 text-muted small">Date</dt>
                    <dd class="col-7"><?= htmlspecialchars($manifest['manifest_date']) ?></dd>

                    <dt class="col-5 text-muted small">Driver</dt>
                    <dd class="col-7"><?= htmlspecialchars($manifest['driver_name']) ?></dd>

                    <dt class="col-5 text-muted small">Vehicle</dt>
                    <dd class="col-7">
                        <span class="badge bg-secondary"><?= htmlspecialchars($manifest['vehicle_reg']) ?></span>
                    </dd>
                </dl>

                <hr>

                <!-- Expected Hand-in Callout -->
                <div class="text-center p-3 rounded"
                     style="background: var(--brand-gold-soft); border: 1px solid rgba(160,115,2,.3);">
                    <div class="text-muted small mb-1">Expected Cash Hand-in</div>
                    <div class="fw-bold fs-3 text-primary">
                        PKR <?= number_format($expected_cash, 2) ?>
                    </div>
                    <div class="text-muted small mt-1">
                        This is the total cash collected from deliveries
                        (after per-stop settlements).
                    </div>
                </div>

                <div class="alert alert-info mt-3 small mb-0 py-2">
                    <i class="bi bi-info-circle me-1"></i>
                    Reconciling will <strong>clear</strong> Account 1015 Cash-in-Transit
                    and <strong>debit</strong> the receiving account (1000 Cash on Hand by default, or the chosen bank / wallet) for the physical
                    amount received. Variances post to Account 6900 Cash Short/Over.
                </div>
            </div>
        </div>
    </div>

    <!-- ── Right: Reconciliation Form ──────────────────────────────────────── -->
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-header py-3">
                <h6 class="m-0 fw-bold text-primary">
                    <i class="bi bi-calculator me-1"></i>Cash Hand-in Entry
                </h6>
            </div>
            <div class="card-body">
                <form method="POST" id="reconcileForm">

                    <!-- Receiving account (fix FIN-21) -->
                    <div class="mb-3">
                        <label for="receiving_account" class="form-label fw-bold fs-6">Deposit cash into</label>
                        <select id="receiving_account" name="receiving_account" class="form-select">
                            <option value="1000" selected>1000 — Cash on Hand</option>
                            <option value="1010"><?= $bank_opts ? 'Bank / Wallet' : '1010 — Bank Account' ?></option>
                        </select>
                    </div>
                    <?= bank_method_group($bank_opts, 'receiving_account', 'mb-3', 'form-label fw-bold fs-6') /* v13.1: shown only for a bank deposit with bank_accounts ON */ ?>

                    <!-- Actual Cash Input -->
                    <div class="mb-4">
                        <label for="actual_cash" class="form-label fw-bold fs-6">
                            Actual Cash Received (PKR) <span class="text-danger">*</span>
                        </label>
                        <div class="input-group input-group-lg">
                            <span class="input-group-text fw-semibold">PKR</span>
                            <input type="number"
                                   id="actual_cash"
                                   name="actual_cash"
                                   class="form-control form-control-lg"
                                   step="0.01"
                                   min="0"
                                   placeholder="0.00"
                                   required
                                   autofocus
                                   value="<?= htmlspecialchars($_POST['actual_cash'] ?? '') ?>">
                        </div>
                        <div class="form-text">
                            Enter the exact physical cash counted and received from the driver.
                        </div>
                    </div>

                    <!-- Live Variance Calculator -->
                    <div class="mb-4 p-3 rounded border" id="variance_display" style="background: var(--bg-subtle); min-height: 60px;">
                        <div class="d-flex align-items-center justify-content-between">
                            <span class="fw-semibold text-muted small">Variance</span>
                            <span id="variance_badge" class="badge bg-secondary fs-6">Enter amount above</span>
                        </div>
                        <div class="d-flex align-items-center justify-content-between mt-2">
                            <span class="text-muted small">Expected:</span>
                            <span class="fw-semibold">PKR <?= number_format($expected_cash, 2) ?></span>
                        </div>
                        <div class="d-flex align-items-center justify-content-between">
                            <span class="text-muted small">Actual:</span>
                            <span class="fw-semibold" id="actual_display">—</span>
                        </div>
                        <hr class="my-2">
                        <div class="d-flex align-items-center justify-content-between">
                            <span class="fw-bold small">GL Routing:</span>
                            <span class="small text-muted" id="gl_routing_hint">—</span>
                        </div>
                    </div>

                    <!-- Notes -->
                    <div class="mb-4">
                        <label for="notes" class="form-label fw-bold">
                            Notes / Explanation
                            <span class="text-muted fw-normal small">(optional)</span>
                        </label>
                        <textarea id="notes"
                                  name="notes"
                                  class="form-control"
                                  rows="3"
                                  maxlength="1000"
                                  placeholder="e.g. PKR 50 shortage explained by damaged invoice refund at stop 3..."
                        ><?= htmlspecialchars($_POST['notes'] ?? '') ?></textarea>
                    </div>

                    <!-- Submit -->
                    <button type="submit" class="btn btn-primary btn-lg w-100" id="submitBtn">
                        <i class="bi bi-check2-circle me-1"></i>
                        Confirm &amp; Clear Transit Ledger
                    </button>

                    <p class="text-center text-muted small mt-2 mb-0">
                        <i class="bi bi-shield-lock me-1"></i>
                        This action is irreversible. A double-entry journal will be posted immediately.
                    </p>
                </form>
            </div>
        </div>
    </div>

</div>

<script>
(function () {
    const expectedCash = <?= json_encode($expected_cash) ?>;
    const actualInput  = document.getElementById('actual_cash');
    const badge        = document.getElementById('variance_badge');
    const actualDisp   = document.getElementById('actual_display');
    const glHint       = document.getElementById('gl_routing_hint');
    const varDisplay   = document.getElementById('variance_display');

    function fmt(n) {
        return 'PKR ' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    }

    function update() {
        const raw = parseFloat(actualInput.value);
        if (isNaN(raw) || actualInput.value === '') {
            badge.className      = 'badge bg-secondary fs-6';
            badge.textContent    = 'Enter amount above';
            actualDisp.textContent = '—';
            glHint.textContent   = '—';
            varDisplay.style.background = '#f8f9fa';
            return;
        }

        const variance = raw - expectedCash;
        actualDisp.textContent = fmt(raw);

        if (Math.abs(variance) < 0.005) {
            badge.className      = 'badge bg-success fs-6';
            badge.textContent    = 'Exact Match (0.00 PKR)';
            glHint.textContent   = 'DR Cash/Bank / CR 1015 Transit — no variance leg';
            varDisplay.style.background = '#d1e7dd44';
        } else if (variance < 0) {
            badge.className      = 'badge bg-danger fs-6';
            badge.textContent    = 'Shortage: ' + fmt(variance);
            glHint.textContent   = 'DR Cash/Bank + DR 6900 Short/Over / CR 1015 Transit';
            varDisplay.style.background = '#f8d7da44';
        } else {
            badge.className      = 'badge bg-info text-dark fs-6';
            badge.textContent    = 'Overage: +' + fmt(variance);
            glHint.textContent   = 'DR Cash/Bank / CR 1015 Transit + CR 6900 Short/Over';
            varDisplay.style.background = '#cff4fc44';
        }
    }

    actualInput.addEventListener('input', update);
    update();

    // Prevent double-submit
    document.getElementById('reconcileForm').addEventListener('submit', function () {
        const btn = document.getElementById('submitBtn');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status"></span>Processing…';
    });
})();
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
