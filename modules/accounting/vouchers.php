<?php
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';
require_once dirname(__DIR__, 2) . '/includes/access_map.php';
require_once dirname(__DIR__, 2) . '/includes/voucher_engine.php';

require_login();
require_module('accounting_basic');

// Law 2 OR-gate: either expenses OR vouchers_full must be active + permitted; no read-only leak when both OFF
$can_expense = can_access('accounting.expenses');
$can_full    = can_access('accounting.vouchers_full');
if (!$can_expense && !$can_full) {
    http_response_code(403);
    require __DIR__ . '/../../layout/403.php';
    exit;
}

$cid = (int)$_SESSION['company_id'];
$pdo = get_pdo();
$bank_opts = bank_enabled($cid) ? bank_list($pdo, $cid) : [];

$can_owner_full = $can_full && !empty($_SESSION['is_owner']);
$tabs = [];
if ($can_expense) {
    $tabs['expense'] = 'Record Expense';
}
if ($can_full) {
    $tabs['contra']   = 'Contra (Cash ↔ Bank)';
    $tabs['drawings'] = 'Owner Drawings';
}
if ($can_owner_full) {
    $tabs['capital'] = 'Capital Injection';
    $tabs['journal'] = 'Manual Journal';
}
if (empty($tabs)) {
    http_response_code(403);
    require __DIR__ . '/../../layout/403.php';
    exit;
}

$tab = (string)($_GET['tab'] ?? '');
if ($tab === 'capital_injection') {
    $tab = 'capital';
}
if (!isset($tabs[$tab])) {
    $tab = (string)array_key_first($tabs);
}

$exp_accounts = $can_expense ? expense_accounts($pdo, $cid) : [];
$liquid       = liquid_accounts($pdo, $cid);
$locked_until = !empty(feature_flag($cid, 'day_close_lock')) ? books_locked_until($pdo, $cid) : null;
$all_accounts = [];
$customers    = [];
$suppliers    = [];

if ($can_owner_full) {
    $aa = $pdo->prepare("SELECT id, account_code, name FROM chart_of_accounts WHERE company_id = ? AND is_active = 1 AND account_code NOT IN ('1000','1010','1015','1290','1300','1400','2100','2150') AND account_code NOT LIKE '102%' AND id NOT IN (SELECT account_id FROM bank_accounts WHERE company_id = ?) ORDER BY account_code");
    $aa->execute([$cid, $cid]);
    $all_accounts = $aa->fetchAll(PDO::FETCH_ASSOC);

    $custStmt = $pdo->prepare('SELECT id, name FROM customers WHERE company_id = ? AND is_active = 1 ORDER BY name ASC');
    $custStmt->execute([$cid]);
    $customers = $custStmt->fetchAll(PDO::FETCH_ASSOC);

    $suppStmt = $pdo->prepare('SELECT id, name FROM suppliers WHERE company_id = ? AND is_active = 1 ORDER BY name ASC');
    $suppStmt->execute([$cid]);
    $suppliers = $suppStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch Recent Vouchers (v16 Decision 4B: when vouchers_full is OFF, show expense vouchers only)
$vWhere = " WHERE v.company_id = ?"
        . (!$can_full ? " AND v.voucher_type = 'expense'" : '')
        . (!empty($_GET['id']) ? ' AND v.id = ?' : '');
$vStmt = $pdo->prepare("
    SELECT v.*, a.name AS account_name, ca.name AS contra_name,
           c.name AS customer_name, s.name AS supplier_name
      FROM cash_bank_vouchers v
      LEFT JOIN chart_of_accounts a  ON v.account_id = a.id AND a.company_id = v.company_id
      LEFT JOIN chart_of_accounts ca ON ca.id = v.contra_account_id AND ca.company_id = v.company_id
      LEFT JOIN customers c ON v.entity_id = c.id AND v.entity_type = 'customer' AND c.company_id = v.company_id
      LEFT JOIN suppliers s ON v.entity_id = s.id AND v.entity_type = 'supplier' AND s.company_id = v.company_id
    {$vWhere}
     ORDER BY v.id DESC LIMIT 50
");
$vStmt->execute(!empty($_GET['id']) ? [$cid, (int)$_GET['id']] : [$cid]);
$vouchers = $vStmt->fetchAll(PDO::FETCH_ASSOC);

$manual_journals = [];
if ($can_full) {
    $mj = $pdo->prepare("SELECT je.id, je.entry_date, je.memo, SUM(l.debit) AS total
                           FROM journal_entries je
                           JOIN journal_entry_lines l ON l.journal_entry_id = je.id
                          WHERE je.company_id = ? AND je.reference_type = 'manual_journal'" . (!empty($_GET['je']) ? ' AND je.id = ?' : '') . "
                          GROUP BY je.id, je.entry_date, je.memo ORDER BY je.id DESC LIMIT 20");
    $mj->execute(!empty($_GET['je']) ? [$cid, (int)$_GET['je']] : [$cid]);
    $manual_journals = $mj->fetchAll(PDO::FETCH_ASSOC);
}

$show_wht_col = !empty(feature_flag($cid, 'wht_deduction'));
$min_date     = $locked_until ? date('Y-m-d', strtotime($locked_until . ' +1 day')) : '';
$today        = date('Y-m-d');

if ($can_expense && $can_full) {
    $page_title    = 'Expenses & Vouchers';
    $page_subtitle = 'Record expenses, bank transfers, drawings, owner capital & manual journals';
} elseif ($can_expense) {
    $page_title    = 'Expense Management';
    $page_subtitle = 'Record and track business expenses paid from cash or bank';
} else {
    $page_title    = 'Vouchers';
    $page_subtitle = 'Record bank transfers, drawings, owner capital & manual journals';
}
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="container-fluid py-4">
    <?= render_print_letterhead($pdo, $cid, $can_full ? $page_title : 'Expense Register') ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
        <div>
            <h1 class="h3 mb-0"><?= e($page_title) ?></h1>
            <p class="text-muted-sm mb-0 no-print"><?= e($page_subtitle) ?></p>
        </div>
        <div class="d-flex gap-2 no-print">
            <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        </div>
    </div>

    <div class="row g-4">
        <!-- Voucher Form -->
        <div class="col-lg-5 no-print">
            <?php if ($locked_until): ?>
            <div class="alert alert-warning small py-2 mb-3">
                <i class="bi bi-lock-fill me-1"></i>
                Books are closed through <strong><?= e(strtoupper(date('d-M-Y', strtotime($locked_until)))) ?></strong>. Choose a later date.
            </div>
            <?php endif; ?>

            <ul class="nav nav-tabs mb-0">
                <?php foreach ($tabs as $k => $lbl): ?>
                <li class="nav-item">
                    <a class="nav-link <?= $tab === $k ? 'active fw-semibold' : '' ?>" href="?tab=<?= e($k) ?>"><?= e($lbl) ?></a>
                </li>
                <?php endforeach; ?>
            </ul>

            <?php if ($tab === 'expense'): ?>
            <div class="card shadow-sm border-top-0">
                <div class="card-body">
                    <form action="voucher_save.php" method="POST" id="expenseForm">
                        <?= form_nonce_field() ?>
                        <input type="hidden" name="voucher_type" value="expense">
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label form-label-sm">Date</label>
                                <input type="date" name="voucher_date" class="form-control form-control-sm" value="<?= e($today) ?>" min="<?= e($min_date) ?>" max="<?= e($today) ?>" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label form-label-sm">Amount (PKR)</label>
                                <input type="number" name="amount" class="form-control form-control-sm" step="0.01" min="0.01" required>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label form-label-sm">Expense Head</label>
                            <select name="expense_account_id" class="form-select form-select-sm" required>
                                <option value="">Select…</option>
                                <?php foreach ($exp_accounts as $a): ?>
                                <option value="<?= (int)$a['id'] ?>">[<?= e($a['account_code']) ?>] <?= e($a['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label form-label-sm" for="expLiquid">Paid From</label>
                            <?= liquid_picker($pdo, $cid, 'liquid', 'cash', 'expLiquid') ?>
                        </div>
                        <div class="mb-3">
                            <label class="form-label form-label-sm">Note</label>
                            <input type="text" name="memo" class="form-control form-control-sm" maxlength="255" placeholder="e.g. Electricity bill, delivery fuel">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm w-100 fw-600">Record Expense</button>
                    </form>
                </div>
            </div>

            <?php elseif ($tab === 'contra'): ?>
            <div class="card shadow-sm border-top-0">
                <div class="card-body">
                    <form action="voucher_save.php" method="POST">
                        <?= form_nonce_field() ?>
                        <input type="hidden" name="voucher_type" value="contra">
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label form-label-sm">Date</label>
                                <input type="date" name="voucher_date" class="form-control form-control-sm" value="<?= e($today) ?>" min="<?= e($min_date) ?>" max="<?= e($today) ?>" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label form-label-sm">Amount (PKR)</label>
                                <input type="number" name="amount" class="form-control form-control-sm" step="0.01" min="0.01" required>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label form-label-sm">Direction</label>
                            <select name="direction" id="contraDir" class="form-select form-select-sm">
                                <option value="cash_to_bank">Cash → Bank (deposit) · Dr 1010 / Cr 1000</option>
                                <option value="bank_to_cash">Bank → Cash (withdrawal) · Dr 1000 / Cr 1010</option>
                            </select>
                        </div>
                        <?= bank_method_group($bank_opts, 'contraDir', 'mb-2', 'form-label form-label-sm') ?>
                        <div class="mb-2">
                            <label class="form-label form-label-sm">Reference</label>
                            <input type="text" name="reference_no" class="form-control form-control-sm" maxlength="100">
                        </div>
                        <div class="mb-3">
                            <label class="form-label form-label-sm">Memo</label>
                            <input type="text" name="memo" class="form-control form-control-sm" maxlength="255">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm w-100 fw-600">Post Contra</button>
                    </form>
                </div>
            </div>

            <?php elseif ($tab === 'drawings'): ?>
            <div class="card shadow-sm border-top-0">
                <div class="card-body">
                    <form action="voucher_save.php" method="POST">
                        <?= form_nonce_field() ?>
                        <input type="hidden" name="voucher_type" value="drawings">
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label form-label-sm">Date</label>
                                <input type="date" name="voucher_date" class="form-control form-control-sm" value="<?= e($today) ?>" min="<?= e($min_date) ?>" max="<?= e($today) ?>" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label form-label-sm">Amount (PKR)</label>
                                <input type="number" name="amount" class="form-control form-control-sm" step="0.01" min="0.01" required>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label form-label-sm" for="drawLiquid">Taken From</label>
                            <?= liquid_picker($pdo, $cid, 'liquid', 'cash', 'drawLiquid') ?>
                            <div class="form-text">Posts Dr 3200 Owner Drawings / Cr Cash or Bank.</div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label form-label-sm">Reference</label>
                            <input type="text" name="reference_no" class="form-control form-control-sm" maxlength="100">
                        </div>
                        <div class="mb-3">
                            <label class="form-label form-label-sm">Memo</label>
                            <input type="text" name="memo" class="form-control form-control-sm" maxlength="255">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm w-100 fw-600">Post Drawings</button>
                    </form>
                </div>
            </div>

            <?php elseif ($tab === 'capital'): ?>
            <div class="card shadow-sm border-top-0">
                <div class="card-body">
                    <form action="voucher_save.php" method="POST">
                        <?= form_nonce_field() ?>
                        <input type="hidden" name="voucher_type" value="capital_injection">
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label form-label-sm">Date</label>
                                <input type="date" name="voucher_date" class="form-control form-control-sm" value="<?= e($today) ?>" min="<?= e($min_date) ?>" max="<?= e($today) ?>" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label form-label-sm">Amount (PKR)</label>
                                <input type="number" name="amount" class="form-control form-control-sm" step="0.01" min="0.01" required>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label form-label-sm" for="capLiquid">Deposited Into</label>
                            <?= liquid_picker($pdo, $cid, 'liquid', 'cash', 'capLiquid') ?>
                            <div class="form-text">Posts Dr Cash or Bank / Cr 3000 Owner's Equity.</div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label form-label-sm">Reference</label>
                            <input type="text" name="reference_no" class="form-control form-control-sm" maxlength="100">
                        </div>
                        <div class="mb-3">
                            <label class="form-label form-label-sm">Memo</label>
                            <input type="text" name="memo" class="form-control form-control-sm" maxlength="255" placeholder="Owner capital investment">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm w-100 fw-600">Post Capital Injection</button>
                    </form>
                </div>
            </div>

            <?php elseif ($tab === 'journal'): ?>
            <div class="card shadow-sm border-top-0">
                <div class="card-body">
                    <form action="voucher_save.php" method="POST" id="mjForm">
                        <?= form_nonce_field() ?>
                        <input type="hidden" name="voucher_type" value="journal">
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <label class="form-label form-label-sm">Date</label>
                                <input type="date" name="voucher_date" class="form-control form-control-sm" value="<?= e($today) ?>" min="<?= e($min_date) ?>" max="<?= e($today) ?>" required>
                            </div>
                            <div class="col-6">
                                <label class="form-label form-label-sm">Memo</label>
                                <input type="text" name="memo" class="form-control form-control-sm" maxlength="255" required>
                            </div>
                        </div>
                        <table class="table table-sm mb-2" id="mjTable">
                            <thead>
                                <tr><th>Account</th><th style="width:20%">Debit</th><th style="width:20%">Credit</th><th style="width:32px"></th></tr>
                            </thead>
                            <tbody>
                            <?php for ($i = 0; $i < 4; $i++): ?>
                            <tr class="mj-row">
                                <td>
                                    <select name="lines[<?= $i ?>][account_id]" class="form-select form-select-sm mj-acc">
                                        <option value="">—</option>
                                        <?php foreach ($all_accounts as $a): ?>
                                        <option value="<?= (int)$a['id'] ?>" data-code="<?= e($a['account_code']) ?>"><?= e($a['account_code'] . ' ' . $a['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <select name="lines[<?= $i ?>][entity_id]" class="form-select form-select-sm mt-1 d-none mj-party"><option value="">Party…</option></select>
                                    <input type="hidden" name="lines[<?= $i ?>][entity_type]" value="none" class="mj-etype">
                                </td>
                                <td><input type="number" step="0.01" min="0" name="lines[<?= $i ?>][debit]" class="form-control form-control-sm mj-dr"></td>
                                <td><input type="number" step="0.01" min="0" name="lines[<?= $i ?>][credit]" class="form-control form-control-sm mj-cr"></td>
                                <td class="text-end"><button type="button" class="btn btn-link btn-sm text-danger p-0 mj-del" title="Remove row">&times;</button></td>
                            </tr>
                            <?php endfor; ?>
                            </tbody>
                            <tfoot>
                                <tr><th class="text-end">Totals</th><th id="mjDr">0.00</th><th id="mjCr">0.00</th><th></th></tr>
                            </tfoot>
                        </table>
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="mjAddLine">+ Add Line</button>
                            <small class="text-muted-sm" id="mjRowCount">4 lines</small>
                        </div>
                        <div class="form-text mb-2">Cash/Bank (1000/1010/102x), Cash-in-Transit (1015), Suspense (1290), Inventory (1300), and Tax/WHT (1400/2100/2150) are excluded — use operational workflows. 1200 / 2000 lines need a party.</div>
                        <button type="submit" class="btn btn-dark btn-sm w-100" id="mjSubmit" disabled>Post Manual Journal</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Recent Vouchers Table -->
        <div class="col-lg-7 flex-grow-1">
            <div class="card shadow-sm mb-4">
                <div class="card-header card-header-accent py-2">
                    <span class="fw-bold"><i class="bi bi-clock-history me-1 text-gold"></i> <?= $can_full ? 'Recent Vouchers' : 'Recent Expenses' ?></span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Type</th>
                                    <th>Account</th>
                                    <th>Entity / Memo</th>
                                    <th class="text-end">Amount</th>
                                    <?php if ($show_wht_col): ?><th class="text-end">WHT</th><?php endif; ?>
                                    <th>Ref #</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($vouchers)): ?>
                                    <tr><td colspan="<?= $show_wht_col ? 7 : 6 ?>" class="text-center py-4 text-muted-sm"><?= $can_full ? 'No recent vouchers found.' : 'No recent expenses found.' ?></td></tr>
                                <?php else: ?>
                                    <?php foreach ($vouchers as $v): ?>
                                        <tr>
                                            <td class="text-nowrap"><?= htmlspecialchars($v['voucher_date']) ?></td>
                                            <td>
                                                <?php if ($v['voucher_type'] === 'receipt'): ?>
                                                    <span class="badge bg-success">Receipt</span>
                                                <?php elseif ($v['voucher_type'] === 'payment'): ?>
                                                    <span class="badge bg-danger">Payment</span>
                                                <?php elseif ($v['voucher_type'] === 'capital_injection'): ?>
                                                    <span class="badge bg-primary">Capital</span>
                                                <?php elseif ($v['voucher_type'] === 'expense'): ?>
                                                    <span class="badge bg-warning text-dark">Expense</span>
                                                <?php elseif ($v['voucher_type'] === 'contra'): ?>
                                                    <span class="badge bg-info text-dark">Contra</span>
                                                <?php elseif ($v['voucher_type'] === 'drawings'): ?>
                                                    <span class="badge bg-dark">Drawings</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">Journal</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?= htmlspecialchars((string)$v['account_name']) ?>
                                                <?php if (!empty($v['contra_name'])): ?>
                                                    <div class="small text-muted">→ <?= htmlspecialchars($v['contra_name']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php
                                                    if ($v['entity_type'] === 'customer') echo htmlspecialchars((string)$v['customer_name']);
                                                    elseif ($v['entity_type'] === 'supplier') echo htmlspecialchars((string)$v['supplier_name']);
                                                    else echo htmlspecialchars(mb_strimwidth((string)($v['memo'] ?? '-'), 0, 40, '…'));
                                                ?>
                                            </td>
                                            <td class="text-end fw-bold text-nowrap"><?= number_format((float)$v['amount'], 2) ?></td>
                                            <?php if ($show_wht_col): ?><td class="text-end text-muted text-nowrap"><?= number_format((float)$v['wht_amount'], 2) ?></td><?php endif; ?>
                                            <td class="text-nowrap"><?= htmlspecialchars($v['reference_no'] ?? '-') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php if ($manual_journals): ?>
            <div class="card shadow-sm mb-4">
                <div class="card-header py-2"><h6 class="m-0 fw-bold">Manual Journals</h6></div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>JE #</th><th>Date</th><th>Memo</th><th class="text-end">Amount</th></tr></thead>
                            <tbody>
                            <?php foreach ($manual_journals as $j): ?>
                                <tr><td><?= (int)$j['id'] ?></td><td><?= e($j['entry_date']) ?></td><td><?= e($j['memo']) ?></td><td class="text-end"><?= number_format((float)$j['total'], 2) ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const mj = document.getElementById('mjForm');
    if (mj) {
        const cust = <?= json_encode($customers, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        const supp = <?= json_encode($suppliers, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        const mjTbody = mj.querySelector('#mjTable tbody');
        const mjAddBtn = document.getElementById('mjAddLine');
        const mjRowCount = document.getElementById('mjRowCount');
        const firstAccSel = mjTbody ? mjTbody.querySelector('select.mj-acc') : null;
        const accOptionsHtml = firstAccSel ? firstAccSel.innerHTML : '<option value="">—</option>';
        let nextIdx = mjTbody ? mjTbody.querySelectorAll('tr.mj-row').length : 0;

        const syncRowCount = () => {
            if (!mjTbody || !mjRowCount) return;
            const n = mjTbody.querySelectorAll('tr.mj-row').length;
            mjRowCount.textContent = n + (n === 1 ? ' line' : ' lines');
        };
        const recalc = () => {
            let d = 0, c = 0;
            mj.querySelectorAll('.mj-dr').forEach(i => d += parseFloat(i.value || 0));
            mj.querySelectorAll('.mj-cr').forEach(i => c += parseFloat(i.value || 0));
            document.getElementById('mjDr').textContent = d.toFixed(2);
            document.getElementById('mjCr').textContent = c.toFixed(2);
            document.getElementById('mjSubmit').disabled = !(d > 0 && Math.abs(d - c) < 0.005);
        };
        mj.addEventListener('input', recalc);
        if (mjTbody) {
            mjTbody.addEventListener('change', (e) => {
                const sel = e.target.closest('select.mj-acc');
                if (!sel) return;
                const td = sel.closest('td'), party = td.querySelector('.mj-party'), et = td.querySelector('.mj-etype');
                const code = sel.selectedOptions[0]?.dataset.code || '';
                const list = code === '1200' ? cust : (code === '2000' ? supp : null);
                party.innerHTML = '<option value="">Party…</option>';
                if (list) {
                    list.forEach(p => party.add(new Option(p.name, p.id)));
                    party.classList.remove('d-none');
                    party.required = true;
                    et.value = code === '1200' ? 'customer' : 'supplier';
                } else {
                    party.classList.add('d-none');
                    party.required = false;
                    et.value = 'none';
                }
            });
            mjTbody.addEventListener('click', (e) => {
                const btn = e.target.closest('.mj-del');
                if (!btn) return;
                const rows = mjTbody.querySelectorAll('tr.mj-row');
                if (rows.length <= 2) return;
                btn.closest('tr.mj-row').remove();
                syncRowCount();
                recalc();
            });
        }
        if (mjAddBtn && mjTbody) {
            mjAddBtn.addEventListener('click', () => {
                if (mjTbody.querySelectorAll('tr.mj-row').length >= 25) return;
                const idx = nextIdx++;
                const tr = document.createElement('tr');
                tr.className = 'mj-row';
                tr.innerHTML = '<td>' +
                    '<select name="lines[' + idx + '][account_id]" class="form-select form-select-sm mj-acc">' + accOptionsHtml + '</select>' +
                    '<select name="lines[' + idx + '][entity_id]" class="form-select form-select-sm mt-1 d-none mj-party"><option value="">Party…</option></select>' +
                    '<input type="hidden" name="lines[' + idx + '][entity_type]" value="none" class="mj-etype">' +
                    '</td>' +
                    '<td><input type="number" step="0.01" min="0" name="lines[' + idx + '][debit]" class="form-control form-control-sm mj-dr"></td>' +
                    '<td><input type="number" step="0.01" min="0" name="lines[' + idx + '][credit]" class="form-control form-control-sm mj-cr"></td>' +
                    '<td class="text-end"><button type="button" class="btn btn-link btn-sm text-danger p-0 mj-del" title="Remove row">&times;</button></td>';
                mjTbody.appendChild(tr);
                syncRowCount();
                recalc();
            });
        }
        syncRowCount();
    }
});
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
