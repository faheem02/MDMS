<?php
/**
 * modules/sales/standalone_payment.php — Record Customer Payment
 * Two-column workspace with searchable Customer & Target Invoice comboboxes,
 * live 1000 Cash on Hand balance card, and Recent Payments ledger table.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/access_map.php';
require_once __DIR__ . '/../../includes/ledger_reports.php';

require_login();
require_access('sales.customer_payment');
require_module('customers_suppliers');

$pdo = get_pdo();
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
$bank_opts = bank_enabled((int)$_SESSION['company_id']) ? bank_list($pdo, (int)$_SESSION['company_id']) : [];   // v13 Step 5
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

$bookerAssignment = function_exists('get_active_booker_assignment')
    ? get_active_booker_assignment($uid, $cid)
    : null;

$custSql = 'SELECT id, name, phone, balance FROM customers WHERE company_id = ? AND is_active = 1';
$custParams = [$cid];
if (empty($_SESSION['is_owner']) && $bookerAssignment) {
    $custSql .= ' AND (area_id = ? OR created_by_booker_id = ?)';
    $custParams[] = (int)$bookerAssignment['area_id'];
    $custParams[] = $uid;
}
$custSql .= ' ORDER BY name';

$cStmt = $pdo->prepare($custSql);
$cStmt->execute($custParams);
$customers = $cStmt->fetchAll(PDO::FETCH_ASSOC);

// Open customer invoices eligible for settlement (exclude on_manifest fleet invoices)
$invSql = "
    SELECT id, customer_id, invoice_number, invoice_date, total_amount, balance_due
      FROM invoices
     WHERE company_id = ?
       AND customer_id IS NOT NULL
       AND status NOT IN ('void', 'draft', 'paid')
       AND COALESCE(delivery_status, '') <> 'on_manifest'
       AND balance_due > 0
     ORDER BY invoice_date ASC, id ASC
";
$iStmt = $pdo->prepare($invSql);
$iStmt->execute([$cid]);
$openInvoices = $iStmt->fetchAll(PDO::FETCH_ASSOC);

// Live 1000 Cash on Hand balance from GL
$cashStmt = $pdo->prepare("
    SELECT COALESCE(SUM(jel.debit - jel.credit), 0)
      FROM journal_entry_lines jel
      JOIN chart_of_accounts coa ON coa.id = jel.account_id
     WHERE jel.company_id = ? AND coa.company_id = ? AND coa.account_code = '1000'
");
$cashStmt->execute([$cid, $cid]);
$currentCashBalance = (float)$cashStmt->fetchColumn();

// 15 most recent customer payments (scoped to Booker territory for non-owners)
$recSql = "
    SELECT p.id, p.payment_date, p.amount, p.method, p.reference, p.notes, p.invoice_id,
           c.name AS customer_name,
           i.invoice_number,
           COALESCE((
               SELECT cbv.wht_amount
                 FROM cash_bank_vouchers cbv
                WHERE cbv.company_id = p.company_id
                  AND cbv.voucher_type = 'receipt'
                  AND cbv.entity_type = 'customer'
                  AND cbv.entity_id = p.customer_id
                  AND cbv.voucher_date = p.payment_date
                  AND (CONCAT('CR-', cbv.id) = p.reference
                       OR CONCAT('RV-', cbv.id) = p.reference
                       OR (p.reference IS NOT NULL AND p.reference <> '' AND p.reference = cbv.reference_no))
                ORDER BY cbv.id DESC LIMIT 1
           ), 0.00) AS wht_amount
      FROM payments p
      JOIN customers c ON c.id = p.customer_id AND c.company_id = p.company_id
      LEFT JOIN invoices i ON i.id = p.invoice_id AND i.company_id = p.company_id
     WHERE p.company_id = ? AND p.customer_id IS NOT NULL AND p.status = 'active'
";
$recParams = [$cid];
if (empty($_SESSION['is_owner']) && $bookerAssignment) {
    $recSql .= ' AND (c.area_id = ? OR c.created_by_booker_id = ?)';
    $recParams[] = (int)$bookerAssignment['area_id'];
    $recParams[] = $uid;
}
$recSql .= ' ORDER BY p.payment_date DESC, p.id DESC LIMIT 15';

$rStmt = $pdo->prepare($recSql);
$rStmt->execute($recParams);
$recentPayments = $rStmt->fetchAll(PDO::FETCH_ASSOC);

$show_wht = !empty(feature_flag($cid, 'wht_deduction'));   // v13.6 N-3: WHT only when wht_deduction is ON
$preCustomerId = (int)($_GET['customer_id'] ?? 0);

$page_title = 'Record Customer Payment';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-0">Record Customer Payment</h2>
        <p class="text-muted-sm mb-0">Record customer payments — automatically settles oldest unpaid bills first</p>
    </div>
    <a href="<?= BASE_URL ?>/modules/customers/index.php" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left"></i> Back to Customers
    </a>
</div>

<div class="row g-4 align-items-start">
    <!-- Left Column: Payment Form + Current Cash Balance -->
    <div class="col-lg-5">
        <div class="card shadow-sm">
            <div class="card-header card-header-accent fw-bold">
                <i class="bi bi-cash-coin me-1 text-gold"></i> New Customer Payment
            </div>
            <div class="card-body">
                <form action="standalone_payment_save.php" method="POST">
                    <?= form_nonce_field() /* v14 T1-M6 */ ?>

                    <div class="mb-3">
                        <label class="form-label form-label-sm fw-bold">Customer <span class="text-danger">*</span></label>
                        <select name="customer_id" id="customer_id" class="form-select form-select-sm"
                                autocomplete="off"
                                data-mdms-combobox="customer"
                                data-placeholder="Search customer by name, ID, or phone..." required>
                            <option value="">-- Select Customer --</option>
                            <?php foreach ($customers as $c): ?>
                                <option value="<?= e($c['id']) ?>"
                                        data-balance="<?= e($c['balance']) ?>"
                                        data-balance-label="<?= e(party_balance_label((float)$c['balance'], 'customer', false)) ?>"
                                        data-code="<?= e($c['id']) ?>"
                                        data-phone="<?= e($c['phone'] ?? '') ?>"
                                        <?= $preCustomerId === (int)$c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') ?> (<?= e(party_balance_label((float)$c['balance'], 'customer', false)) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label form-label-sm fw-bold">Target Invoice <small class="text-muted fw-normal">(Optional)</small></label>
                        <select name="invoice_id" id="invoice_id" class="form-select form-select-sm"
                                autocomplete="off"
                                data-mdms-combobox="invoice"
                                data-pinned-first="1"
                                data-placeholder="Search invoice # or settle oldest bills first...">
                            <option value="" selected>Auto-Settle Oldest Bills First</option>
                        </select>
                        <div class="form-text text-muted small" id="openInvSummary">
                            Select a customer to pick a specific bill, or leave on automatic oldest-first.
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-<?= $show_wht ? '4' : '6' ?>">
                            <label class="form-label form-label-sm fw-bold">Payment Date <span class="text-danger">*</span></label>
                            <input type="date" name="payment_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div class="col-md-<?= $show_wht ? '4' : '6' ?>">
                            <label class="form-label form-label-sm fw-bold">Amount <span class="text-danger">*</span></label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text">Rs</span>
                                <input type="number" name="amount" id="payment_amount" class="form-control" step="0.01" min="0.01" required>
                            </div>
                        </div>
                        <?php if ($show_wht): ?>
                        <div class="col-md-4">
                            <label class="form-label form-label-sm fw-bold">WHT Amount</label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text">Rs</span>
                                <input type="number" name="wht_amount" id="wht_amount" class="form-control" step="0.01" min="0" value="0.00">
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label class="form-label form-label-sm fw-bold">Method <span class="text-danger">*</span></label>
                            <select name="method" id="paymentMethod" class="form-select form-select-sm" required>
                                <option value="cash">Cash (1000)</option>
                                <option value="bank_transfer">Bank Transfer (1010)</option>
                                <option value="cheque">Cheque (1010)</option>
                                <option value="card">Card (1010)</option>
                                <option value="other">Other (Cash 1000)</option>
                            </select>
                        </div>
                        <?= bank_method_group($bank_opts, 'paymentMethod', 'col-md-6 order-md-last mt-2', 'form-label form-label-sm fw-bold') ?>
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
                            <i class="bi bi-check-circle me-1"></i> Save Customer Payment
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
                                <th>Customer</th>
                                <th>Allocation / Invoice #</th>
                                <th>Method</th>
                                <th class="text-end">Amount</th>
                                <th>Reference</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentPayments)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-5 text-muted-sm">
                                    <i class="bi bi-inbox d-block fs-3 mb-2"></i>
                                    No payment records found
                                </td>
                            </tr>
                            <?php else: ?>
                                <?php foreach ($recentPayments as $rp): ?>
                                <?php $whtVal = (float)($rp['wht_amount'] ?? 0); ?>
                                <tr>
                                    <td class="text-nowrap text-muted-sm"><?= e($rp['payment_date']) ?></td>
                                    <td class="fw-600"><?= e($rp['customer_name']) ?></td>
                                    <td>
                                        <?php if (!empty($rp['invoice_id']) && !empty($rp['invoice_number'])): ?>
                                            <a href="<?= BASE_URL ?>/modules/sales/invoice_view.php?id=<?= e($rp['invoice_id']) ?>" class="fw-600 text-decoration-none">
                                                <?= e($rp['invoice_number']) ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="badge bg-gold-soft text-gold">Advance / Unallocated</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap"><?= e(ucwords(str_replace('_', ' ', (string)$rp['method']))) ?></td>
                                    <td class="text-end text-nowrap fw-600">
                                        Rs. <?= number_format((float)$rp['amount'], 2) ?>
                                        <?php if ($whtVal > 0): ?>
                                            <br><span class="badge bg-warning-subtle text-warning border border-warning-subtle" style="font-size:.68rem;">WHT Rs. <?= number_format($whtVal, 2) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-muted-sm text-nowrap"><?= e($rp['reference'] ?: '—') ?></td>
                                    <td class="text-muted-sm" style="max-width:160px;">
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

<script>
document.addEventListener('DOMContentLoaded', function () {
    const openInvoices = <?= json_encode($openInvoices, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const custSelect   = document.getElementById('customer_id');
    const invSelect    = document.getElementById('invoice_id');
    const summaryEl    = document.getElementById('openInvSummary');

    function syncOpenInvoices() {
        const cid = parseInt(custSelect.value || '0', 10);
        invSelect.innerHTML = '';

        const defaultOpt = document.createElement('option');
        defaultOpt.value = '';
        defaultOpt.selected = true;
        defaultOpt.textContent = 'Auto-Settle Oldest Bills First';
        invSelect.appendChild(defaultOpt);

        if (!cid) {
            summaryEl.textContent = 'Select a customer to pick a specific bill, or leave on automatic oldest-first.';
            if (window.MDMSCombobox && window.MDMSCombobox.refresh) {
                window.MDMSCombobox.refresh(invSelect);
            }
            return;
        }

        const list = openInvoices.filter(inv => parseInt(inv.customer_id, 10) === cid);
        if (!list.length) {
            summaryEl.textContent = 'No open invoices — payment will be recorded as an unallocated advance on the customer ledger.';
            invSelect.value = '';
            if (window.MDMSCombobox && window.MDMSCombobox.refresh) {
                window.MDMSCombobox.refresh(invSelect);
            }
            return;
        }

        let totalDue = 0;
        list.forEach(inv => {
            const due = parseFloat(inv.balance_due || 0);
            totalDue += due;
            const opt = document.createElement('option');
            opt.value = String(inv.id);
            opt.dataset.code = String(inv.invoice_number || '');
            opt.dataset.balance = String(due);
            opt.textContent = `${inv.invoice_number} — ${inv.invoice_date} — Due: Rs. ${due.toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
            invSelect.appendChild(opt);
        });

        invSelect.value = '';
        summaryEl.textContent = `${list.length} open invoice${list.length === 1 ? '' : 's'} totaling Rs. ${totalDue.toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} (oldest bills settled first if left on Auto-Settle).`;
        if (window.MDMSCombobox && window.MDMSCombobox.refresh) {
            window.MDMSCombobox.refresh(invSelect);
        }
    }

    if (custSelect && invSelect && summaryEl) {
        custSelect.addEventListener('change', syncOpenInvoices);
        syncOpenInvoices();
    }
});
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
