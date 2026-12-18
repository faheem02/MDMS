<?php
/**
 * modules/fleet/manifest_settlement.php — Manifest Settlement Engine (Mobile-First)
 *
 * Live field application for drivers on mobile devices. Processes items individually (per-stop),
 * posting financial/stock ledgers immediately while leaving the rest of the manifest open.
 *
 * Golden Rule compliance:
 *   Cash collection touches: manifest_items, manifests, invoices,
 *   journal_entries, journal_entry_lines, customers (via accounting_engine).
 *   Failed delivery touches: manifest_items, invoices, sales_returns,
 *   sales_return_items.
 *
 * Accounting (delivered invoices with cash collected):
 *   DR  Cash in Transit  (1015)  [entity: none]
 *   CR  Accounts Receivable (1200) [entity: customer]
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/returns_engine.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';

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

$req_sig   = feature_flag($cid, 'pod_signature');
$req_gps   = feature_flag($cid, 'pod_gps');
$req_photo = feature_flag($cid, 'pod_photo');

// ─────────────────────────────────────────────────────────────────────────────
// POST HANDLER — Single-Stop Settlement Transaction
// ─────────────────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $manifest_id = (int)($_POST['manifest_id'] ?? 0);
    $mi_id       = (int)($_POST['settle_item_id'] ?? 0);

    if ($manifest_id <= 0 || $mi_id <= 0) {
        flash('Invalid submission.', 'danger');
        header('Location: manifest_list.php');
        exit;
    }

    try {
        $pdo->beginTransaction();

        // 1. Lock & validate manifest
        $mStmt = $pdo->prepare(
            'SELECT id, status, expected_cash_total FROM manifests
             WHERE id = ? AND company_id = ? FOR UPDATE'
        );
        $mStmt->execute([$manifest_id, $cid]);
        $manifest = $mStmt->fetch(PDO::FETCH_ASSOC);

        if (!$manifest) {
            throw new Exception('Manifest not found or access denied.');
        }
        if (in_array($manifest['status'], ['completed', 'partially_delivered'], true)) {
            throw new Exception('This manifest has already been settled.');
        }

        // 2. Required COA accounts (exact codes — no fuzzy name matching)
        $acc    = require_accounts($pdo, $cid, ['1015', '1200']);
        $cit_id = $acc['1015'];
        $ar_id  = $acc['1200'];

        $settle_date      = date('Y-m-d');
        $item_status      = $_POST['status'] ?? 'delivered';
        $posted_invoice   = (int)($_POST['invoice_id'] ?? 0);
        $notes            = trim($_POST['notes'] ?? '');
        $delivered_amount = (float)($_POST['delivered_amount'] ?? 0);
        $pod_reference    = trim($_POST['pod_reference'] ?? '');
        $pod_sig          = !empty($_POST['pod_signature']) ? $_POST['pod_signature'] : null;
        $pod_lat          = !empty($_POST['pod_lat'])       ? (float)$_POST['pod_lat']  : null;
        $pod_lng          = !empty($_POST['pod_lng'])       ? (float)$_POST['pod_lng']  : null;
        $pod_photo        = !empty($_POST['pod_photo'])     ? $_POST['pod_photo']       : null;

        // Fix WF-05: whitelist the outcome
        if (!in_array($item_status, ['delivered', 'failed'], true)) {
            throw new Exception('Invalid delivery outcome.');
        }

        // Fix FIN-08: the invoice is bound by the manifest stop itself, never trusted from POST
        $miStmt = $pdo->prepare(
            "SELECT mi.invoice_id FROM manifest_items mi
             JOIN manifests m ON m.id = mi.manifest_id AND m.company_id = ?
             WHERE mi.id = ? AND mi.manifest_id = ? FOR UPDATE"
        );
        $miStmt->execute([$cid, $mi_id, $manifest_id]);
        $invoice_id = (int)$miStmt->fetchColumn();
        if ($invoice_id <= 0) {
            throw new Exception("Manifest stop not found.");
        }
        if ($posted_invoice > 0 && $posted_invoice !== $invoice_id) {
            throw new Exception("Invoice does not match this manifest stop.");
        }
        $delivered_amount = round($delivered_amount, 2);

        // Fix SEC-12: POD artefacts must be inline PNG/JPEG data URIs only (max ~2 MB)
        $pod_re = '#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=\r\n]+$#';
        foreach (['signature' => $pod_sig, 'photo' => $pod_photo] as $pod_kind => $pod_val) {
            if ($pod_val !== null && (strlen($pod_val) > 2800000 || !preg_match($pod_re, $pod_val))) {
                throw new Exception("Invalid POD {$pod_kind} format. Only PNG/JPEG images are accepted.");
            }
        }
        $pod_reference = mb_substr($pod_reference, 0, 100);
        if ($pod_lat !== null && ($pod_lat < -90 || $pod_lat > 90))   { $pod_lat = null; }
        if ($pod_lng !== null && ($pod_lng < -180 || $pod_lng > 180)) { $pod_lng = null; }

        if ($item_status === 'delivered') {
            if ($req_sig && empty($pod_sig)) {
                throw new Exception("Customer signature is required for delivery.");
            }
            if ($req_photo && empty($pod_photo)) {
                throw new Exception("Delivery photo proof is required.");
            }
        }

        // Lock invoice row
        $invFetchStmt = $pdo->prepare(
            'SELECT id, invoice_number, customer_id, total_amount, balance_due, amount_paid, status
             FROM invoices WHERE id = ? AND company_id = ? FOR UPDATE'
        );
        $invFetchStmt->execute([$invoice_id, $cid]);
        $inv = $invFetchStmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            throw new Exception("Invoice not found.");
        }

        // Prepare statements
        $miUpdateStmt = $pdo->prepare(
            'UPDATE manifest_items
             SET delivery_status = ?, delivered_amount = ?, notes = ?,
                 pod_reference = ?, pod_signature = ?, pod_lat = ?, pod_lng = ?, pod_photo = ?,
                 pod_timestamp = CURRENT_TIMESTAMP
             WHERE id = ? AND manifest_id = ? AND delivery_status = \'pending\''
        );
        $invDelivStmt = $pdo->prepare(
            'UPDATE invoices SET delivery_status = ? WHERE id = ? AND company_id = ?'
        );
        // Fix FIN-07: values computed in PHP from the locked row (MySQL evaluates SET
        // left-to-right, so an IF() on balance_due would see the already-reduced value).
        $invPayStmt = $pdo->prepare(
            'UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ? WHERE id = ? AND company_id = ?'
        );

        if ($item_status === 'failed') {
            // ── FAILED ────────────────────────────────────────────────────────
            $delivered_amount = 0.0;
            $miUpdateStmt->execute(['failed', 0, $notes, $pod_reference, $pod_sig, $pod_lat, $pod_lng, null, $mi_id, $manifest_id]);
            if ($miUpdateStmt->rowCount() === 0) {
                throw new Exception("Item already settled or invalid.");
            }
            $invDelivStmt->execute(['returned', $invoice_id, $cid]);

            // Fix WF-03: draft return through the shared engine — only the still-returnable
            // qty (sold − already returned) plus pro-rata bonus, linked per invoice line.
            create_sales_return($pdo, $cid, $uid, $invoice_id, null,
                'Failed delivery — Manifest #' . $manifest_id, $mi_id, true);

            // Fix WF-05: a failed stop no longer contributes to the cash the driver must bring back
            $pdo->prepare(
                'UPDATE manifests SET expected_cash_total = GREATEST(expected_cash_total - ?, 0) WHERE id = ? AND company_id = ?'
            )->execute([max(0.0, (float)$inv['balance_due']), $manifest_id, $cid]);

        } else {
            // ── DELIVERED ─────────────────────────────────────────────────────
            $delivered_amount = min($delivered_amount, (float)$inv['balance_due']);
            $delivered_amount = max(0.0, $delivered_amount);

            $miUpdateStmt->execute(['delivered', $delivered_amount, $notes, $pod_reference, $pod_sig, $pod_lat, $pod_lng, $pod_photo, $mi_id, $manifest_id]);
            if ($miUpdateStmt->rowCount() === 0) {
                throw new Exception("Item already settled or invalid.");
            }
            $invDelivStmt->execute(['delivered', $invoice_id, $cid]);

            if ($delivered_amount > 0.0) {
                if (empty($inv['customer_id'])) {
                    // Fix FIN-04: walk-in invoices are cash sales, already paid at invoicing
                    throw new Exception('Walk-in invoices are already settled in cash; no collection can be recorded.');
                }
                $new_paid = round((float)$inv['amount_paid'] + $delivered_amount, 2);
                $new_bal  = round((float)$inv['balance_due'] - $delivered_amount, 2);
                $invPayStmt->execute([$new_paid, max(0.0, $new_bal), $new_bal <= 0.0001 ? 'paid' : 'partial', $invoice_id, $cid]);
                $pdo->prepare(
                    "INSERT INTO payments (company_id, invoice_id, customer_id, amount, payment_date, method, reference, notes, created_by)
                     VALUES (?, ?, ?, ?, ?, 'cash', ?, ?, ?)"
                )->execute([$cid, $invoice_id, (int)$inv['customer_id'], $delivered_amount, $settle_date,
                            'MAN-' . $manifest_id, 'Collected on delivery — Manifest #' . $manifest_id, $uid]);

                postJournalEntry(
                    $pdo,
                    $cid,
                    $settle_date,
                    'customer_receipt',
                    $invoice_id,
                    "Manifest #{$manifest_id} — Invoice #{$invoice_id} Collection",
                    [
                        [
                            'account_id'  => $cit_id,
                            'entity_type' => 'none',
                            'entity_id'   => null,
                            'debit'       => $delivered_amount,
                            'credit'      => 0,
                            'memo'        => "Cash collected — Manifest #{$manifest_id}",
                        ],
                        [
                            'account_id'  => $ar_id,
                            'entity_type' => 'customer',
                            'entity_id'   => $inv['customer_id'],
                            'debit'       => 0,
                            'credit'      => $delivered_amount,
                            'memo'        => "AR cleared — Invoice #{$invoice_id}",
                        ],
                    ],
                    $uid
                );

                $pdo->prepare(
                    'UPDATE journal_entries
                     SET manifest_id = ?
                     WHERE reference_type = ? AND reference_id = ?
                       AND manifest_id IS NULL AND company_id = ?
                     ORDER BY id DESC LIMIT 1'
                )->execute([$manifest_id, 'customer_receipt', $invoice_id, $cid]);
            }
        }

        // Dynamic Manifest Completion Check
        $pendingStmt = $pdo->prepare("SELECT COUNT(*) FROM manifest_items WHERE manifest_id = ? AND delivery_status = 'pending'");
        $pendingStmt->execute([$manifest_id]);
        $pendingCount = (int)$pendingStmt->fetchColumn();

        if ($pendingCount === 0) {
            // Fix WF-05: any failed stop closes the manifest as partially_delivered
            $failStmt = $pdo->prepare("SELECT COUNT(*) FROM manifest_items WHERE manifest_id = ? AND delivery_status = 'failed'");
            $failStmt->execute([$manifest_id]);
            $final = (int)$failStmt->fetchColumn() > 0 ? 'partially_delivered' : 'completed';
            $pdo->prepare(
                'UPDATE manifests
                 SET status = ?, collected_cash_total = (SELECT COALESCE(SUM(delivered_amount), 0) FROM manifest_items WHERE manifest_id = ?)
                 WHERE id = ? AND company_id = ?'
            )->execute([$final, $manifest_id, $manifest_id, $cid]);
            $msg = $final === 'completed'
                ? "Stop settled successfully. Manifest is now completely settled."
                : "Stop settled. Manifest closed as PARTIALLY DELIVERED (failed stops have draft returns).";
        } else {
            $msg = "Stop settled successfully. {$pendingCount} stops remaining.";
        }

        audit_event($pdo, $cid, $uid, 'manifest_settlement', 'manifest', $manifest_id, null, ['message' => $msg]); // v10 0.7
        $pdo->commit();
        flash($msg, 'success');
        header('Location: manifest_settlement.php?id=' . $manifest_id);
        exit;

    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Settlement error: ' . $e->getMessage(), 'danger');
        header('Location: manifest_settlement.php?id=' . $manifest_id);
        exit;
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// GET — Render Mobile-First Settlement UI
// ─────────────────────────────────────────────────────────────────────────────
$manifest_id = (int)($_GET['id'] ?? 0);
if ($manifest_id <= 0) {
    flash('Invalid manifest.', 'danger');
    header('Location: manifest_list.php');
    exit;
}

$mStmt = $pdo->prepare("
    SELECT m.*, COALESCE(d.name, '(removed)') AS driver_name, COALESCE(v.registration_no, '(removed)') AS vehicle_reg, COALESCE(a.name, '(removed)') AS area_name, COALESCE(r.name, '(removed)') AS route_name
    FROM manifests m
    LEFT JOIN drivers d ON m.driver_id = d.id
    LEFT JOIN vehicles v ON m.vehicle_id = v.id
    LEFT JOIN areas a ON m.area_id = a.id
    LEFT JOIN routes r ON m.route_id = r.id
    WHERE m.id = ? AND m.company_id = ?
");
$mStmt->execute([$manifest_id, $cid]);
$manifest = $mStmt->fetch(PDO::FETCH_ASSOC);

if (!$manifest) {
    flash('Manifest not found.', 'danger');
    header('Location: manifest_list.php');
    exit;
}

$itemStmt = $pdo->prepare("
    SELECT mi.id, mi.invoice_id, mi.delivery_status, mi.delivered_amount, mi.notes,
           mi.pod_reference, mi.pod_signature, mi.pod_lat, mi.pod_lng, mi.pod_photo, mi.pod_timestamp,
           i.invoice_number, i.balance_due, i.total_amount, COALESCE(c.name, 'Walk-in') AS customer_name
    FROM manifest_items mi
    JOIN invoices i ON mi.invoice_id = i.id
    LEFT JOIN customers c ON i.customer_id = c.id AND c.company_id = i.company_id
    WHERE mi.manifest_id = ?
    ORDER BY
        CASE WHEN mi.delivery_status = 'pending' THEN 0 ELSE 1 END,
        i.invoice_number ASC
");
$itemStmt->execute([$manifest_id]);
$items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Settle Manifest #' . str_pad((string)$manifest_id, 6, '0', STR_PAD_LEFT);
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <div>
        <a href="manifest_list.php" class="btn btn-sm btn-outline-secondary mb-2">
            <i class="bi bi-arrow-left me-1"></i>Back to Manifests
        </a>
        <h1 class="page-title mt-1">
            <i class="bi bi-phone me-2"></i>
            Live Settlement — Manifest #<?= str_pad((string)$manifest_id, 6, '0', STR_PAD_LEFT) ?>
        </h1>
    </div>
</div>

<!-- Manifest Meta Banner -->
<div class="card shadow-sm mb-4 border-0 bg-light">
    <div class="card-body py-3">
        <div class="row gx-4 gy-2 text-sm">
            <div class="col-12 col-md-6"><span class="text-muted">Driver:</span> <strong><?= htmlspecialchars($manifest['driver_name']) ?></strong></div>
            <div class="col-12 col-md-6"><span class="text-muted">Vehicle:</span> <strong><?= htmlspecialchars($manifest['vehicle_reg']) ?></strong></div>
            <div class="col-12 col-md-6"><span class="text-muted">Route:</span> <strong><?= htmlspecialchars($manifest['area_name']) ?> / <?= htmlspecialchars($manifest['route_name']) ?></strong></div>
            <div class="col-12 col-md-6"><span class="text-muted">Expected:</span>
                <strong class="text-primary fs-5">PKR <?= number_format((float)$manifest['expected_cash_total'], 2) ?></strong>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <?php foreach ($items as $item): ?>
    <div class="col-12 col-md-6 col-lg-4 mb-3">
        <div class="card shadow-sm h-100 <?= $item['delivery_status'] !== 'pending' ? 'bg-light border-0' : 'border-primary' ?>">
            <div class="card-header d-flex justify-content-between align-items-center <?= $item['delivery_status'] === 'pending' ? 'bg-gold-soft' : 'bg-transparent' ?>">
                <h6 class="m-0 fw-bold">
                    <?= htmlspecialchars($item['invoice_number']) ?>
                </h6>
                <?php if ($item['delivery_status'] === 'delivered'): ?>
                    <span class="badge bg-success">Delivered</span>
                <?php elseif ($item['delivery_status'] === 'failed'): ?>
                    <span class="badge bg-danger">Failed</span>
                <?php else: ?>
                    <span class="badge bg-warning text-dark">Pending</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <div class="mb-3">
                    <div class="fw-bold fs-5 text-dark"><?= htmlspecialchars($item['customer_name']) ?></div>
                    <div class="text-muted small">Balance Due: <strong class="text-primary">PKR <?= number_format((float)$item['balance_due'], 2) ?></strong></div>
                </div>

                <?php if ($item['delivery_status'] !== 'pending'): ?>
                    <!-- Read-only Completed Stop -->
                    <div class="mb-2">
                        <label class="text-muted small d-block mb-1">Cash Collected:</label>
                        <strong class="fs-6 text-<?= (float)$item['delivered_amount'] > 0 ? 'success' : 'muted' ?>">
                            PKR <?= number_format((float)$item['delivered_amount'], 2) ?>
                        </strong>
                    </div>
                    <?php if (!empty($item['pod_signature']) && str_starts_with((string)$item['pod_signature'], 'data:image/')): ?>
                        <div class="mb-2">
                            <img src="<?= htmlspecialchars($item['pod_signature']) ?>" alt="POD Signature" class="img-thumbnail" style="max-height: 80px;">
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($item['notes'])): ?>
                        <div class="mb-2">
                            <label class="text-muted small d-block mb-0">Notes:</label>
                            <span class="text-dark"><?= htmlspecialchars($item['notes']) ?></span>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <!-- Active Pending Stop Form -->
                    <form method="POST" class="stop-form" id="form_<?= e($item['id']) ?>">
                        <input type="hidden" name="manifest_id" value="<?= e($manifest_id) ?>">
                        <input type="hidden" name="settle_item_id" value="<?= e($item['id']) ?>">
                        <input type="hidden" name="invoice_id" value="<?= e($item['invoice_id']) ?>">

                        <div class="mb-3">
                            <label class="form-label small fw-bold">Outcome</label>
                            <select name="status" class="form-select status-select" data-row="<?= e($item['id']) ?>" data-balance="<?= (float)$item['balance_due'] ?>">
                                <option value="delivered" selected>Delivered</option>
                                <option value="failed">Failed / Returned</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Cash Collected (PKR)</label>
                            <input type="number" step="0.01" min="0" max="<?= (float)$item['balance_due'] ?>"
                                   name="delivered_amount" id="cash_<?= e($item['id']) ?>"
                                   value="<?= (float)$item['balance_due'] ?>"
                                   class="form-control fw-bold text-success">
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Notes</label>
                            <input type="text" name="notes" class="form-control" placeholder="Optional notes">
                        </div>

                        <!-- POD Data hidden fields -->
                        <input type="hidden" name="pod_reference" id="pod_ref_<?= e($item['id']) ?>" value="">
                        <input type="hidden" name="pod_signature" id="pod_sig_<?= e($item['id']) ?>" value="">
                        <input type="hidden" name="pod_lat"       id="pod_lat_<?= e($item['id']) ?>" value="">
                        <input type="hidden" name="pod_lng"       id="pod_lng_<?= e($item['id']) ?>" value="">
                        <input type="hidden" name="pod_photo"     id="pod_photo_<?= e($item['id']) ?>" value="">

                        <button type="button" class="btn btn-outline-info w-100 mb-3" id="btn_pod_<?= e($item['id']) ?>" onclick="openPodModal(<?= e($item['id']) ?>)">
                            <i class="bi bi-card-checklist me-1"></i> Capture Details
                        </button>

                        <button type="submit" class="btn btn-success w-100 btn-submit-stop">
                            <i class="bi bi-check2-circle me-1"></i>Settle This Stop
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- POD Modal -->
<div class="modal fade" id="podModal" tabindex="-1" aria-labelledby="podModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content border-0 shadow">
            <div class="modal-header card-header-accent">
                <h5 class="modal-title fw-bold" id="podModalLabel">
                    <i class="bi bi-pen me-2"></i>Proof of Delivery
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <!-- Reference -->
                <div class="mb-4">
                    <label class="form-label fw-bold">Reference / Slip #</label>
                    <input type="text" id="modal_pod_ref" class="form-control form-control-lg" placeholder="Enter receipt or slip number">
                </div>

                <!-- GPS -->
                <?php if ($req_gps): ?>
                <div class="mb-4">
                    <label class="form-label fw-bold">GPS Location</label>
                    <div class="d-flex align-items-center mb-2">
                        <button type="button" class="btn btn-outline-primary btn-sm" id="btnGps">
                            <i class="bi bi-geo-alt me-1"></i>Capture GPS
                        </button>
                        <span id="gps_status_text" class="ms-2 small text-muted">Not captured</span>
                    </div>
                    <div class="row g-2">
                        <div class="col"><input type="text" id="modal_pod_lat" class="form-control text-center" readonly placeholder="Latitude"></div>
                        <div class="col"><input type="text" id="modal_pod_lng" class="form-control text-center" readonly placeholder="Longitude"></div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Signature Canvas -->
                <?php if ($req_sig): ?>
                <div class="mb-3">
                    <label class="form-label fw-bold">Customer Signature</label>
                    <div class="border rounded p-1 bg-white mb-2" style="display:inline-block; width:100%;">
                        <canvas id="signatureCanvas" width="640" height="200"
                                class="pod-canvas" style="background:#FFFFFF;">
                        </canvas>
                    </div>
                    <div class="d-flex justify-content-between align-items-center">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="btnClearSig">
                            <i class="bi bi-eraser me-1"></i>Clear
                        </button>
                        <span class="text-muted small fw-bold" id="sigStatus">No signature drawn</span>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Camera Photo -->
                <?php if ($req_photo): ?>
                <div class="mb-3" id="pod_photo_section">
                    <label class="form-label fw-bold"><i class="bi bi-camera me-1"></i>Delivery Photo Proof</label>
                    <input type="file" id="pod_photo_input" class="form-control form-control-sm" accept="image/*" capture="environment">
                    <div id="photo_preview_container" class="mt-2 text-center" style="display:none;">
                        <img id="photo_preview" src="" style="max-height: 140px; border: 1px solid var(--border-color); border-radius: 4px;" alt="Delivery Proof">
                        <div class="d-flex justify-content-center align-items-center gap-2 mt-1">
                            <span class="small text-muted" id="photo_size_badge"></span>
                            <button type="button" class="btn btn-link btn-sm text-danger p-0 text-decoration-none" id="btn_clear_photo">Remove</button>
                        </div>
                    </div>
                    <input type="hidden" id="modal_pod_photo" value="">
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer bg-light border-0">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success px-4" id="btnSavePod">
                    <i class="bi bi-check2-circle me-1"></i>Save POD Data
                </button>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    let currentPodItemId = null;
    let isDrawing        = false;
    let canvasHasData    = false;
    let isSignatureDrawn = false;
    const canvas = document.getElementById('signatureCanvas');
    const ctx = canvas ? canvas.getContext('2d') : null;

    // ── Status-select ──────────────────────────────────────────────────────────
    document.querySelectorAll('.status-select').forEach(sel => {
        sel.addEventListener('change', function () {
            const rowId   = this.dataset.row;
            const balance = parseFloat(this.dataset.balance) || 0;
            const cashInp = document.getElementById('cash_' + rowId);
            if (this.value === 'failed') {
                cashInp.value    = '0.00';
                cashInp.readOnly = true;
                cashInp.classList.add('bg-light', 'text-muted');
            } else {
                cashInp.readOnly = false;
                cashInp.value    = balance.toFixed(2);
                cashInp.classList.remove('bg-light', 'text-muted');
            }
        });
    });

    // ── Form Validation ────────────────────────────────────────────────────────
    document.querySelectorAll('.stop-form').forEach(form => {
        form.addEventListener('submit', function (e) {
            const statusSel = this.querySelector('.status-select').value;
            const rowId = this.querySelector('input[name="settle_item_id"]').value;
            const sigVal = document.getElementById('pod_sig_' + rowId).value;
            const invoiceNum = this.closest('.card').querySelector('.card-header h6').innerText.trim();

            if (statusSel === 'delivered') {
                <?php if ($req_sig): ?>
                if (!sigVal || sigVal.length < 50) {
                    e.preventDefault();
                    const btn = document.getElementById('btn_pod_' + rowId);
                    btn.classList.remove('btn-outline-info', 'btn-success');
                    btn.classList.add('btn-danger');
                    alert("Invoice #" + invoiceNum + " is marked as Delivered but is missing a customer signature.");
                    return;
                }
                <?php endif; ?>
                
                <?php if ($req_photo): ?>
                const photoVal = document.getElementById('pod_photo_' + rowId).value;
                if (!photoVal) {
                    e.preventDefault();
                    const btn = document.getElementById('btn_pod_' + rowId);
                    btn.classList.remove('btn-outline-info', 'btn-success');
                    btn.classList.add('btn-danger');
                    alert("Invoice #" + invoiceNum + " is marked as Delivered but is missing a delivery photo.");
                    return;
                }
                <?php endif; ?>
            }
            if (!confirm(`Confirm settlement for ${invoiceNum}? This action cannot be undone.`)) {
                e.preventDefault();
            } else {
                // Prevent double submit
                const btnSubmit = this.querySelector('.btn-submit-stop');
                btnSubmit.disabled = true;
                btnSubmit.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Processing...';
            }
        });
    });

    // ── POD Modal ──────────────────────────────────────────────────────────────
    const podModalEl  = document.getElementById('podModal');
    const podModal    = new bootstrap.Modal(podModalEl);

    window.openPodModal = function(itemId) {
        currentPodItemId = itemId;
        canvasHasData    = false;

        const refModal = document.getElementById('modal_pod_ref');
        if (refModal) refModal.value = document.getElementById('pod_ref_' + itemId)?.value || '';
        
        <?php if ($req_gps): ?>
        const latModal = document.getElementById('modal_pod_lat');
        if (latModal) latModal.value = document.getElementById('pod_lat_' + itemId)?.value || '';
        const lngModal = document.getElementById('modal_pod_lng');
        if (lngModal) lngModal.value = document.getElementById('pod_lng_' + itemId)?.value || '';
        const gpsStatus = document.getElementById('gps_status_text');
        if (gpsStatus) {
            gpsStatus.textContent = document.getElementById('pod_lat_' + itemId)?.value ? 'GPS Captured ✓' : 'Not captured';
        }
        <?php endif; ?>

        <?php if ($req_sig): ?>
        if (canvas && ctx) {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
        }
        const sigStatusEl = document.getElementById('sigStatus');
        if (sigStatusEl) sigStatusEl.textContent = 'No signature drawn';

        const sigInput = document.getElementById('pod_sig_' + itemId);
        const existingSig = sigInput ? sigInput.value : '';
        if (existingSig && existingSig.length > 50) {
            if (canvas && ctx) {
                const img = new Image();
                img.onload = () => ctx.drawImage(img, 0, 0);
                img.src    = existingSig;
            }
            canvasHasData = true;
            isSignatureDrawn = true;
            if (sigStatusEl) {
                sigStatusEl.textContent = 'Signature loaded ✓';
                sigStatusEl.classList.add('text-success');
            }
        } else {
            isSignatureDrawn = false;
            if (sigStatusEl) sigStatusEl.classList.remove('text-success');
        }
        <?php endif; ?>

        <?php if ($req_photo): ?>
        const photoInput = document.getElementById('pod_photo_input');
        if (photoInput) photoInput.value = '';
        
        const photoPreviewCon = document.getElementById('photo_preview_container');
        const photoPreview = document.getElementById('photo_preview');
        const modalPodPhoto = document.getElementById('modal_pod_photo');
        
        const existingPhoto = document.getElementById('pod_photo_' + itemId)?.value;
        if (existingPhoto) {
            if (modalPodPhoto) modalPodPhoto.value = existingPhoto;
            if (photoPreview) photoPreview.src = existingPhoto;
            if (photoPreviewCon) photoPreviewCon.style.display = 'block';
        } else {
            if (modalPodPhoto) modalPodPhoto.value = '';
            if (photoPreview) photoPreview.src = '';
            if (photoPreviewCon) photoPreviewCon.style.display = 'none';
        }
        <?php endif; ?>

        podModal.show();
    };

    // ── Geolocation ────────────────────────────────────────────────────────────
    const btnGps = document.getElementById('btnGps');
    if (btnGps) {
        btnGps.addEventListener('click', function () {
            if (!navigator.geolocation) {
                alert('Geolocation is not supported by this browser.');
                return;
            }
            this.disabled = true;
            this.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span> Capturing…';
            const btn = this;
            navigator.geolocation.getCurrentPosition(
                function(position) {
                    const lat = position.coords.latitude.toFixed(8);
                    const lng = position.coords.longitude.toFixed(8);
                    const accuracy = Math.round(position.coords.accuracy);

                    // Update modal input displays
                    const latInput = document.getElementById('modal_pod_lat');
                    const lngInput = document.getElementById('modal_pod_lng');
                    const statusSpan = document.getElementById('gps_status_text');

                    if (latInput) latInput.value = lat;
                    if (lngInput) lngInput.value = lng;
                    if (statusSpan) {
                        statusSpan.className = 'text-success fw-bold ms-2 small';
                        statusSpan.innerHTML = '<i class="bi bi-check-circle"></i> Locked (±' + accuracy + 'm)';
                    }
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-geo-alt-fill me-1"></i>Captured';
                    btn.classList.replace('btn-outline-primary', 'btn-success');
                },
                function(error) {
                    let msg = "Unable to retrieve location.";
                    switch(error.code) {
                        case error.PERMISSION_DENIED:
                            msg = "Location permission denied. Please allow GPS access in your browser settings.";
                            break;
                        case error.POSITION_UNAVAILABLE:
                            msg = "GPS signal unavailable. Ensure location hardware is enabled.";
                            break;
                        case error.TIMEOUT:
                            msg = "GPS request timed out. Retrying with clearer sky view recommended.";
                            break;
                    }
                    alert(msg);
                    const statusSpan = document.getElementById('gps_status_text');
                    if (statusSpan) {
                        statusSpan.className = 'text-danger ms-2 small';
                        statusSpan.innerText = 'GPS Failed: ' + error.message;
                    }
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-geo-alt me-1"></i>Capture GPS';
                },
                {
                    enableHighAccuracy: true,
                    timeout: 15000,
                    maximumAge: 0
                }
            );
        });
    }

    // ── Canvas Signature ───────────────────────────────────────────────────────
    if (canvas && ctx) {
        function getPos(e) {
            const rect = canvas.getBoundingClientRect();
            const scaleX = canvas.width  / rect.width;
            const scaleY = canvas.height / rect.height;
            const clientX = e.touches ? e.touches[0].clientX : e.clientX;
            const clientY = e.touches ? e.touches[0].clientY : e.clientY;
            return {
                x: (clientX - rect.left) * scaleX,
                y: (clientY - rect.top)  * scaleY
            };
        }

        canvas.addEventListener('mousedown',  e => { isDrawing = true; const p = getPos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); });
        canvas.addEventListener('mousemove',  e => { 
            if (!isDrawing) return; 
            const p = getPos(e); 
            ctx.lineWidth = 2; 
            ctx.lineCap = 'round'; 
            ctx.strokeStyle = '#000'; 
            ctx.lineTo(p.x, p.y); 
            ctx.stroke(); 
            canvasHasData = true; 
            isSignatureDrawn = true; 
            const sigStatus = document.getElementById('sigStatus');
            if (sigStatus) {
                sigStatus.textContent = 'Signature drawn ✓'; 
                sigStatus.classList.add('text-success');
            }
        });
        canvas.addEventListener('mouseup',    () => { isDrawing = false; });
        canvas.addEventListener('mouseout',   () => { isDrawing = false; });

        canvas.addEventListener('touchstart', e => { e.preventDefault(); isDrawing = true; const p = getPos(e); ctx.beginPath(); ctx.moveTo(p.x, p.y); }, { passive: false });
        canvas.addEventListener('touchmove',  e => { 
            e.preventDefault(); 
            if (!isDrawing) return; 
            const p = getPos(e); 
            ctx.lineWidth = 2; 
            ctx.lineCap = 'round'; 
            ctx.strokeStyle = '#000'; 
            ctx.lineTo(p.x, p.y); 
            ctx.stroke(); 
            canvasHasData = true; 
            isSignatureDrawn = true; 
            const sigStatus = document.getElementById('sigStatus');
            if (sigStatus) {
                sigStatus.textContent = 'Signature drawn ✓'; 
                sigStatus.classList.add('text-success');
            }
        }, { passive: false });
        canvas.addEventListener('touchend',   e => { e.preventDefault(); isDrawing = false; }, { passive: false });

        <?php if ($req_sig): ?>
        const btnClearSig = document.getElementById('btnClearSig');
        if (btnClearSig) {
            btnClearSig.addEventListener('click', () => {
                ctx.clearRect(0, 0, canvas.width, canvas.height);
                canvasHasData = false;
                isSignatureDrawn = false;
                const sigStatus = document.getElementById('sigStatus');
                if (sigStatus) {
                    sigStatus.textContent = 'Cleared';
                    sigStatus.classList.remove('text-success');
                }
            });
        }
        <?php endif; ?>
    }

    <?php if ($req_photo): ?>
    const photoInput = document.getElementById('pod_photo_input');
    if (photoInput) {
        photoInput.addEventListener('change', function() {
            const file = this.files[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = function(e) {
                const img = new Image();
                img.onload = function() {
                    const canvas = document.createElement('canvas');
                    const maxDim = 800;
                    let width = img.width;
                    let height = img.height;
                    if (width > height && width > maxDim) {
                        height = Math.round((height * maxDim) / width);
                        width = maxDim;
                    } else if (height > maxDim) {
                        width = Math.round((width * maxDim) / height);
                        height = maxDim;
                    }
                    canvas.width = width;
                    canvas.height = height;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(img, 0, 0, width, height);
                    const compressed = canvas.toDataURL('image/jpeg', 0.7);
                    document.getElementById('modal_pod_photo').value = compressed;
                    document.getElementById('photo_preview').src = compressed;
                    document.getElementById('photo_preview_container').style.display = 'block';
                    const kb = Math.round(compressed.length * 0.75 / 1024);
                    document.getElementById('photo_size_badge').innerText = `~${kb} KB`;
                };
                img.src = e.target.result;
            };
            reader.readAsDataURL(file);
        });
    }
    const btnClearPhoto = document.getElementById('btn_clear_photo');
    if (btnClearPhoto) {
        btnClearPhoto.addEventListener('click', function() {
            if (photoInput) photoInput.value = '';
            document.getElementById('modal_pod_photo').value = '';
            document.getElementById('photo_preview').src = '';
            document.getElementById('photo_preview_container').style.display = 'none';
        });
    }
    <?php endif; ?>

    // ── Save POD ───────────────────────────────────────────────────────────────
    const btnSavePod = document.getElementById('btnSavePod');
    if (btnSavePod) {
        btnSavePod.addEventListener('click', function () {
            if (!currentPodItemId) return;

            <?php if ($req_sig): ?>
            if (!isSignatureDrawn) {
                alert("A customer signature is strictly required before saving Proof of Delivery.");
                return;
            }
            <?php endif; ?>

            <?php if ($req_photo): ?>
            const modalPodPhoto = document.getElementById('modal_pod_photo');
            const photoVal = modalPodPhoto ? modalPodPhoto.value : '';
            if (!photoVal) {
                alert("A delivery photo is strictly required before saving.");
                return;
            }
            <?php endif; ?>

            const id = currentPodItemId;
            const refEl = document.getElementById('pod_ref_' + id);
            const modalRefEl = document.getElementById('modal_pod_ref');
            if (refEl) refEl.value = modalRefEl ? modalRefEl.value : '';
            
            <?php if ($req_gps): ?>
            const latEl = document.getElementById('pod_lat_' + id);
            const modalLatEl = document.getElementById('modal_pod_lat');
            if (latEl && modalLatEl) latEl.value = modalLatEl.value;

            const lngEl = document.getElementById('pod_lng_' + id);
            const modalLngEl = document.getElementById('modal_pod_lng');
            if (lngEl && modalLngEl) lngEl.value = modalLngEl.value;
            <?php endif; ?>
            
            <?php if ($req_sig): ?>
            const sigEl = document.getElementById('pod_sig_' + id);
            if (sigEl) sigEl.value = (canvas && canvasHasData) ? canvas.toDataURL('image/png') : '';
            <?php endif; ?>

            <?php if ($req_photo): ?>
            const targetInput = document.getElementById('pod_photo_' + id);
            if (targetInput && modalPodPhoto) targetInput.value = modalPodPhoto.value;
            <?php endif; ?>

            const btn = document.getElementById('btn_pod_' + id);
            if (btn) {
                btn.classList.remove('btn-outline-info', 'btn-danger');
                btn.classList.add('btn-success');
                btn.innerHTML = '<i class="bi bi-check2-circle me-1"></i>POD Captured';
            }

            podModal.hide();
        });
    }
});
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
