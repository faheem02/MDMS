<?php
declare(strict_types=1);
/**
 * modules/accounting/banks.php — v13 Step 5: Banks & Mobile Wallets.
 * Lists each bank / wallet with its 102x code and closing balance from the GL.
 * Gate: accounting.banks (module accounting_basic + flag bank_accounts).
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/flash_helpers.php';
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
require_once dirname(__DIR__, 2) . '/includes/ledger_reports.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_module('accounting_basic');
require_access('accounting.banks');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$banks = bank_list($pdo, $cid, false);
$can_manage = can_access('accounting.banks.manage');
$main = require_accounts($pdo, $cid, ['1010'])['1010'];
$main_bal = bank_gl_balance($pdo, $cid, $main);
$types = ['bank' => 'Bank', 'mobile_wallet' => 'Mobile Wallet', 'other' => 'Other'];
$total = $main_bal;
foreach ($banks as &$b) {
    $b['_bal']  = bank_gl_balance($pdo, $cid, (int)$b['account_id']);
    $b['_hist'] = bank_history_count($pdo, $cid, (int)$b['id'], (int)$b['account_id']);
    if ($b['is_active']) $total += $b['_bal'];
}
unset($b);

$page_title = 'Banks & Mobile Wallets';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="container-fluid py-4">
    <?= render_print_letterhead($pdo, $cid, 'Banks & Mobile Wallets') ?>
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <h1 class="h3 mb-0" id="banksTitle">Banks &amp; Mobile Wallets</h1>
        <div class="d-flex flex-wrap gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        <?php if ($can_manage): ?>
<?php if (can_access('accounting.banks.manage')): ?>
        <button type="button" class="btn btn-outline-primary fw-bold" id="transferBtn" data-bs-toggle="modal" data-bs-target="#transferModal"><i class="bi bi-arrow-left-right me-1"></i>Transfer</button>
        <?php endif; ?>
                <button type="button" class="btn btn-primary fw-bold" id="addBankBtn" data-bs-toggle="modal" data-bs-target="#bankModal" data-mode="add">
            <i class="bi bi-plus-lg me-1"></i> Add Bank / Wallet
        </button>
        <?php endif; ?>
        </div>
    </div>
    <div class="card shadow-sm">
        <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="banksTable">
            <thead class="table-light"><tr><th>Code</th><th>Bank / Wallet</th><th>Type</th><th>Account No.</th><th class="text-end">Opening</th><th class="text-end">Closing Balance</th><th class="text-end no-print">Actions</th></tr></thead>
            <tbody>
            <tr>
                <td>1010</td><td class="fw-semibold">Main Bank Account <span class="badge bg-light text-dark border">default fallback</span></td><td>Bank</td><td>—</td><td class="text-end">—</td>
                <td class="text-end fw-bold" data-code="1010"><?= e(dr_cr($main_bal)) ?></td>
                <td class="text-end no-print"><a class="btn btn-sm btn-outline-secondary" href="bank_ledger.php?account=main">View Ledger</a></td>
            </tr>
            <?php foreach ($banks as $b):
                $can_hard_del = ($b['_hist'] === 0 && abs((float)$b['_bal']) <= 0.0001);
                $can_arch     = ($b['is_active'] && $b['_hist'] > 0 && abs((float)$b['_bal']) <= 0.0001);
            ?>
            <tr class="<?= $b['is_active'] ? '' : 'text-muted' ?>">
                <td><?= e($b['account_code']) ?></td>
                <td class="fw-semibold"><?= e($b['bank_name']) ?><?= $b['account_title'] ? '<div class="small text-muted">' . e($b['account_title']) . '</div>' : '' ?>
                    <?= $b['is_default'] ? '<span class="badge bg-primary">Default</span>' : '' ?><?= $b['is_active'] ? '' : '<span class="badge bg-secondary">Inactive</span>' ?></td>
                <td><?= e($types[$b['account_type']] ?? $b['account_type']) ?></td>
                <td><?= e($b['account_number'] ?? '—') ?></td>
                <td class="text-end"><?= number_format((float)$b['opening_balance'], 2) ?></td>
                <td class="text-end fw-bold" data-code="<?= e($b['account_code']) ?>"><?= e(dr_cr($b['_bal'])) ?></td>
                <td class="text-end text-nowrap no-print">
                    <a class="btn btn-sm btn-outline-secondary" href="bank_ledger.php?bank_id=<?= (int)$b['id'] ?>">View Ledger</a>
                    <?php if ($can_manage): ?>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#bankModal" data-mode="edit"
                            data-bank='<?= e(json_encode(array_intersect_key($b, array_flip(['id','bank_name','account_title','account_number','account_type','opening_balance','opening_date','notes','is_default','is_active'])))) ?>'>Edit</button>
                    <?php if ($can_hard_del): ?>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#bankDeleteModal"
                            data-id="<?= (int)$b['id'] ?>" data-name="<?= e($b['bank_name'] . ' (' . $b['account_code'] . ')') ?>" data-action="delete"
                            title="Unused account (Rs. 0.00 balance &amp; no transactions) — delete permanently">Delete</button>
                    <?php elseif ($can_arch): ?>
                    <button type="button" class="btn btn-sm btn-outline-warning" data-bs-toggle="modal" data-bs-target="#bankDeleteModal"
                            data-id="<?= (int)$b['id'] ?>" data-name="<?= e($b['bank_name'] . ' (' . $b['account_code'] . ')') ?>" data-action="archive"
                            title="Has ledger history — archive to hide while preserving accounting history">Archive</button>
                    <?php elseif ($b['is_active']): ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary" disabled
                            title="Balance must be Rs. 0.00 before deleting or archiving">Delete</button>
                    <?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr class="table-light"><th colspan="5" class="text-end">Total in banks &amp; wallets</th><th class="text-end" id="banksTotal"><?= e(dr_cr($total)) ?></th><th class="no-print"></th></tr></tfoot>
        </table>
        </div>
    </div>
    <?php if (!$banks): ?><p class="text-muted mt-3 mb-0">No banks or wallets yet. Add one (e.g. Meezan Bank, Easypaisa, JazzCash) to receive and pay through it; until then bank payments post to Main Bank Account (1010).</p><?php endif; ?>
</div>

<?php if ($can_manage): ?>
<?php if (can_access('accounting.banks.manage')): ?>
<!-- v14 FIN-M9: move money between Cash, the Main Bank and any wallet -->
<div class="modal fade no-print" id="transferModal" tabindex="-1" aria-labelledby="transferModalTitle" aria-hidden="true">
  <div class="modal-dialog"><form class="modal-content" method="POST" action="bank_transfer.php" id="transferForm">
    <?= csrf_field() ?>
    <div class="modal-header"><h2 class="modal-title h5" id="transferModalTitle">Transfer money</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body row g-2">
      <div class="col-12"><label class="form-label" for="trFrom">From</label><?= liquid_picker($pdo, $cid, 'from', 'cash', 'trFrom') ?></div>
      <div class="col-12"><label class="form-label" for="trTo">To</label><?= liquid_picker($pdo, $cid, 'to', 'bank', 'trTo') ?></div>
      <div class="col-6"><label class="form-label" for="trAmount">Amount (PKR)</label><input type="number" name="amount" id="trAmount" class="form-control" min="0.01" step="0.01" required></div>
      <div class="col-6"><label class="form-label" for="trDate">Date</label><input type="date" name="transfer_date" id="trDate" class="form-control" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>"></div>
      <div class="col-12"><label class="form-label" for="trNotes">Notes</label><input type="text" name="notes" id="trNotes" class="form-control" maxlength="150"></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Transfer</button></div>
  </form></div>
</div>
<?php endif; ?>
<div class="modal fade no-print" id="bankModal" tabindex="-1" aria-labelledby="bankModalTitle" aria-hidden="true">
  <div class="modal-dialog"><form class="modal-content" method="POST" action="bank_save.php" id="bankForm">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="id" id="bank_id" value="">
    <div class="modal-header"><h2 class="modal-title h5" id="bankModalTitle">Add Bank / Wallet</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body row g-2">
      <div class="col-12"><label class="form-label" for="bank_name">Bank / wallet name *</label><input class="form-control" name="bank_name" id="bank_name" maxlength="120" required placeholder="e.g. Meezan Bank, Easypaisa"></div>
      <div class="col-sm-6"><label class="form-label" for="account_type">Type</label><select class="form-select" name="account_type" id="account_type"><?php foreach ($types as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></div>
      <div class="col-sm-6"><label class="form-label" for="account_number">Account / mobile no.</label><input class="form-control" name="account_number" id="account_number" maxlength="60"></div>
      <div class="col-12"><label class="form-label" for="account_title">Account title</label><input class="form-control" name="account_title" id="account_title" maxlength="150"></div>
      <div class="col-sm-6"><label class="form-label" for="opening_balance">Opening balance</label><input class="form-control text-end" type="number" step="0.01" name="opening_balance" id="opening_balance" value="0"></div>
      <div class="col-sm-6"><label class="form-label" for="opening_date">Opening date</label><input class="form-control" type="date" name="opening_date" id="opening_date" value="<?= date('Y-m-d') ?>"></div>
      <div class="col-12"><label class="form-label" for="bank_notes">Notes</label><input class="form-control" name="notes" id="bank_notes" maxlength="255"></div>
      <div class="col-6 form-check ms-2"><input class="form-check-input" type="checkbox" name="is_default" value="1" id="is_default"><label class="form-check-label" for="is_default">Default for bank payments</label></div>
      <div class="col-5 form-check" id="activeWrap"><input type="hidden" name="is_active" value="0"><input class="form-check-input" type="checkbox" name="is_active" value="1" id="is_active" checked><label class="form-check-label" for="is_active">Active</label></div>
      <div class="col-12 small text-muted">Opening balance posts Dr bank / Cr Opening Balance Equity (3100). Changing it later posts only the difference.</div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="bankSaveBtn">Save</button></div>
  </form></div>
</div>
<script>
document.getElementById('bankModal').addEventListener('show.bs.modal', function (ev) {
    var btn = ev.relatedTarget, d = btn && btn.dataset.bank ? JSON.parse(btn.dataset.bank) : null, f = document.getElementById('bankForm');
    f.reset();
    document.getElementById('bankModalTitle').textContent = d ? 'Edit Bank / Wallet' : 'Add Bank / Wallet';
    document.getElementById('bank_id').value = d ? d.id : '';
    document.getElementById('activeWrap').style.display = d ? '' : 'none';
    if (d) {
        ['bank_name','account_title','account_number','account_type','opening_balance','opening_date'].forEach(function (k) { if (d[k] !== null) f.elements[k].value = d[k]; });
        f.elements['notes'].value = d.notes || '';
        f.elements['is_default'].checked = d.is_default == 1;
        f.elements['is_active'].checked = d.is_active == 1;
    }
});
</script>
<div class="modal fade no-print" id="bankDeleteModal" tabindex="-1" aria-labelledby="bankDeleteModalTitle" aria-hidden="true">
  <div class="modal-dialog"><form class="modal-content" method="POST" action="bank_delete.php">
    <?= csrf_field() ?>
    <input type="hidden" name="id" id="bankDelId" value="">
    <input type="hidden" name="action" id="bankDelAction" value="delete">
    <div class="modal-header"><h2 class="modal-title h5" id="bankDeleteModalTitle">Delete Bank / Wallet</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
      <p class="mb-0" id="bankDelMsg"></p>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
      <button type="submit" class="btn btn-danger" id="bankDelSubmit">Confirm</button>
    </div>
  </form></div>
</div>
<script>
document.getElementById('bankDeleteModal').addEventListener('show.bs.modal', function (ev) {
    var btn = ev.relatedTarget;
    if (!btn) return;
    var act  = btn.dataset.action || 'delete';
    var name = btn.dataset.name || 'this account';
    document.getElementById('bankDelId').value = btn.dataset.id || '';
    document.getElementById('bankDelAction').value = act;
    var title = document.getElementById('bankDeleteModalTitle');
    var msg   = document.getElementById('bankDelMsg');
    var sub   = document.getElementById('bankDelSubmit');
    if (act === 'archive') {
        title.textContent = 'Archive Bank / Wallet';
        msg.textContent   = 'Archive ' + name + '? It has past ledger entries so it will be hidden from active pickers while keeping accounting history intact.';
        sub.className     = 'btn btn-warning';
        sub.textContent   = 'Archive Account';
    } else {
        title.textContent = 'Delete Bank / Wallet';
        msg.textContent   = 'Permanently delete ' + name + ' and its unused COA account? This cannot be undone.';
        sub.className     = 'btn btn-danger';
        sub.textContent   = 'Delete Permanently';
    }
});
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
