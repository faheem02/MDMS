<?php
/**
 * modules/purchases/supplier_payment.php — Standalone Supplier Payment
 * Two-column workspace with searchable Supplier combobox, live 1000 Cash on Hand
 * balance card, and Recent Payments ledger table.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_once __DIR__ . '/../../includes/ledger_reports.php';
require_access('suppliers.payment');
require_module('customers_suppliers');

$pdo = get_pdo();
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
$bank_opts = bank_enabled((int)$_SESSION['company_id']) ? bank_list($pdo, (int)$_SESSION['company_id']) : [];   // v13 Step 5
$cid = (int)$_SESSION['company_id'];

// Fetch active suppliers (with phone & balance for searchable combobox)
$stmt = $pdo->prepare('SELECT id, name, phone, balance FROM suppliers WHERE company_id = ? AND is_active = 1 ORDER BY name');
$stmt->execute([$cid]);
$suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Live 1000 Cash on Hand balance from GL
$cashStmt = $pdo->prepare("
    SELECT COALESCE(SUM(jel.debit - jel.credit), 0)
      FROM journal_entry_lines jel
      JOIN chart_of_accounts coa ON coa.id = jel.account_id
     WHERE jel.company_id = ? AND coa.company_id = ? AND coa.account_code = '1000'
");
$cashStmt->execute([$cid, $cid]);
$currentCashBalance = (float)$cashStmt->fetchColumn();

// 15 most recent supplier payments
$recStmt = $pdo->prepare("
    SELECT p.id, p.payment_date, p.amount, p.method, p.reference, p.notes,
           s.name AS supplier_name,
           COALESCE((
               SELECT cbv.wht_amount
                 FROM cash_bank_vouchers cbv
                WHERE cbv.company_id = p.company_id
                  AND cbv.voucher_type = 'payment'
                  AND cbv.entity_type = 'supplier'
                  AND cbv.entity_id = p.supplier_id
                  AND cbv.voucher_date = p.payment_date
                  AND (CONCAT('PV-', cbv.id) = p.reference
                       OR (p.reference IS NOT NULL AND p.reference <> '' AND p.reference = cbv.reference_no))
                ORDER BY cbv.id DESC LIMIT 1
           ), 0.00) AS wht_amount
      FROM payments p
      JOIN suppliers s ON s.id = p.supplier_id AND s.company_id = p.company_id
     WHERE p.company_id = ? AND p.supplier_id IS NOT NULL AND p.status = 'active'
     ORDER BY p.payment_date DESC, p.id DESC
     LIMIT 15
");
$recStmt->execute([$cid]);
$recentPayments = $recStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Record Supplier Payment';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-0">Record Supplier Payment</h2>
        <p class="text-muted-sm mb-0">Disburse vendor payments &amp; post live AP / Cash-Bank ledger entries</p>
    </div>
    <a href="index.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left"></i> Back to Purchases</a>
</div>

<div class="row g-4 align-items-start">
    <!-- Left Column: Payment Form + Current Cash Balance -->
    <div class="col-lg-5">
        <div class="card shadow-sm">
            <div class="card-header card-header-accent fw-bold">
                <i class="bi bi-cash-coin me-1 text-gold"></i> New Supplier Payment
            </div>
            <div class="card-body">
                <form action="supplier_payment_save.php" method="POST">
                    <?= form_nonce_field() /* v14 T1-M6 */ ?>

                    <div class="mb-3">
                        <label class="form-label form-label-sm fw-bold">Supplier <span class="text-danger">*</span></label>
                        <select name="supplier_id" id="supplier_id" class="form-select form-select-sm"
                                autocomplete="off"
                                data-mdms-combobox="supplier"
                                data-placeholder="Search supplier..." required>
                            <option value="">-- Select Supplier --</option>
                            <?php foreach ($suppliers as $s): ?>
                                <option value="<?= e($s['id']) ?>"
                                        data-balance="<?= e($s['balance']) ?>"
                                        data-balance-label="<?= e(party_balance_label((float)$s['balance'], 'supplier', false)) ?>"
                                        data-code="<?= e($s['id']) ?>"
                                        data-phone="<?= e($s['phone'] ?? '') ?>">
                                    <?= htmlspecialchars($s['name'], ENT_QUOTES, 'UTF-8') ?> (<?= e(party_balance_label((float)$s['balance'], 'supplier', false)) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label class="form-label form-label-sm fw-bold">Payment Date <span class="text-danger">*</span></label>
                            <input type="date" name="payment_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label form-label-sm fw-bold">Amount <span class="text-danger">*</span></label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text">Rs</span>
                                <input type="number" name="amount" class="form-control" step="0.01" min="0.01" required>
                            </div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label class="form-label form-label-sm fw-bold">Method <span class="text-danger">*</span></label>
                            <select name="method" id="supplierPayMethod" class="form-select form-select-sm" required>
                                <option value="cash">Cash (1000)</option>
                                <option value="bank_transfer">Bank Transfer (1010)</option>
                                <option value="cheque">Cheque (1010)</option>
                                <option value="card">Card (1010)</option>
                                <option value="other">Other (Cash 1000)</option>
                            </select>
                        </div>
                        <?= bank_method_group($bank_opts, 'supplierPayMethod', 'col-md-6 order-md-last mt-2', 'form-label form-label-sm fw-bold') ?>
                        <div class="col-md-6">
                            <label class="form-label form-label-sm fw-bold">Reference #</label>
                            <input type="text" name="reference" class="form-control form-control-sm" placeholder="e.g. TRx, Chq #">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label form-label-sm fw-bold">Notes</label>
                        <textarea name="notes" class="form-control form-control-sm" rows="2" placeholder="Optional remarks..."></textarea>
                    </div>

                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary btn-sm fw-600 py-2">
                            <i class="bi bi-check-circle me-1"></i> Save Supplier Payment
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="card shadow-sm mt-3">
            <div class="card-body d-flex justify-content-between align-items-center py-3">
                <div>
                    <div class="text-muted-sm text-uppercase fw-600">Current Cash Balance</div>
                    <div class="small text-muted">Account 1000 — Cash on Hand</div>
                </div>
                <div class="fs-4 fw-700 text-gold">
                    Rs. <?= number_format($currentCashBalance, 2) ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Right Column: Recent Payments -->
    <div class="col-lg-7">
        <div class="card shadow-sm">
            <div class="card-header card-header-accent d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="bi bi-clock-history me-1 text-gold"></i> Recent Payments</span>
                <span class="badge bg-gold-soft text-gold">Latest 15</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Supplier</th>
                                <th>Method</th>
                                <th class="text-end">Amount</th>
                                <th>Reference</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentPayments)): ?>
                            <tr>
                                <td colspan="6" class="text-center py-5 text-muted-sm">
                                    <i class="bi bi-inbox d-block fs-3 mb-2"></i>
                                    No payment records found
                                </td>
                            </tr>
                            <?php else: ?>
                                <?php foreach ($recentPayments as $rp): ?>
                                <?php $whtVal = (float)($rp['wht_amount'] ?? 0); ?>
                                <tr>
                                    <td class="text-nowrap text-muted-sm"><?= e($rp['payment_date']) ?></td>
                                    <td class="fw-600"><?= e($rp['supplier_name']) ?></td>
                                    <td class="text-nowrap"><?= e(ucwords(str_replace('_', ' ', (string)$rp['method']))) ?></td>
                                    <td class="text-end text-nowrap fw-600">
                                        Rs. <?= number_format((float)$rp['amount'], 2) ?>
                                        <?php if ($whtVal > 0): ?>
                                            <br><span class="badge bg-warning-subtle text-warning border border-warning-subtle" style="font-size:.68rem;">WHT Rs. <?= number_format($whtVal, 2) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-muted-sm text-nowrap"><?= e($rp['reference'] ?: '—') ?></td>
                                    <td class="text-muted-sm" style="max-width:180px;">
                                        <span class="d-inline-block text-truncate w-100" title="<?= e($rp['notes'] ?? '') ?>">
                                            <?= e($rp['notes'] ?: '—') ?>
                                        </span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
