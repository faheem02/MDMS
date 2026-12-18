<?php
/**
 * modules/sales/customer_refund.php — v14 FIN-M4: pay a customer's advance (credit) back.
 *
 * Golden Rule (one transaction): cash_bank_vouchers (payment, customer, bank_account_id),
 * journal_entries + lines (Dr 1200 customer / Cr 1000 | 1010 | 102x — customers.balance via the engine),
 * audit_logs. Money out → needs return-posting authority (owner has it); refuses more than the advance.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/bank_engine.php';
require_once __DIR__ . '/../../includes/access_map.php';

require_login();
require_access('sales.customer_refund');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

$adv = $pdo->prepare('SELECT id, name, phone, balance FROM customers WHERE company_id = ? AND balance < -0.004 ORDER BY name');
$adv->execute([$cid]);
$advances = $adv->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $amount      = round((float)($_POST['amount'] ?? 0), 2);
    $date        = trim((string)($_POST['refund_date'] ?? date('Y-m-d')));
    $notes       = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 255);
    try {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new RuntimeException('Invalid refund date.');
        }
        if (!is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('Enter a refund amount greater than 0.');
        }
        $pdo->beginTransaction();
        $c = $pdo->prepare('SELECT id, name, balance FROM customers WHERE id = ? AND company_id = ? FOR UPDATE');
        $c->execute([$customer_id, $cid]);
        $cust = $c->fetch(PDO::FETCH_ASSOC);
        if (!$cust) {
            throw new RuntimeException('Customer not found.');
        }
        $available = round(-(float)$cust['balance'], 2);
        if ($amount > $available + 0.004) {
            throw new RuntimeException($cust['name'] . ' has an advance of PKR ' . number_format(max(0, $available), 2) . ' only — you cannot refund more than that.');
        }
        $src = liquid_resolve($pdo, $cid, (string)($_POST['refund_from'] ?? 'cash'));
        $acc = require_accounts($pdo, $cid, ['1200']);
        $pdo->prepare("INSERT INTO cash_bank_vouchers (company_id, voucher_date, voucher_type, account_id, entity_type, entity_id, amount, reference_no, memo, created_by, bank_account_id)
                       VALUES (?, ?, 'payment', ?, 'customer', ?, ?, 'REFUND', ?, ?, ?)")
            ->execute([$cid, $date, $src['account_id'], $customer_id, $amount, 'Customer refund — ' . $cust['name'] . ($notes !== '' ? ' (' . $notes . ')' : ''), $uid, $src['bank_account_id']]);
        $vid = (int)$pdo->lastInsertId();
        $je = postJournalEntry($pdo, $cid, $date, 'voucher', $vid, 'Customer refund — ' . $cust['name'], [
            ['account_id' => $acc['1200'], 'entity_type' => 'customer', 'entity_id' => $customer_id, 'debit' => $amount, 'credit' => 0.0, 'memo' => 'Advance refunded'],
            ['account_id' => $src['account_id'], 'entity_type' => 'none', 'entity_id' => null, 'debit' => 0.0, 'credit' => $amount, 'memo' => 'Refund paid from ' . $src['label']],
        ], $uid);
        $pdo->prepare('UPDATE cash_bank_vouchers SET journal_entry_id = ? WHERE id = ? AND company_id = ?')->execute([$je, $vid, $cid]);
        audit_event($pdo, $cid, $uid, 'customer_refund', 'customer', $customer_id, ['balance' => (float)$cust['balance']],
            ['refund' => $amount, 'from_account' => $src['code'], 'bank_account_id' => $src['bank_account_id'], 'voucher_id' => $vid, 'journal_id' => $je]);
        $pdo->commit();
        flash('Refund of PKR ' . number_format($amount, 2) . ' paid to ' . $cust['name'] . ' from ' . $src['label'] . '.', 'success');
        header('Location: customer_refund.php');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flash('Refund not saved: ' . $e->getMessage(), 'danger');
        header('Location: customer_refund.php' . ($customer_id ? '?customer_id=' . $customer_id : ''));
        exit;
    }
}

$sel = (int)($_GET['customer_id'] ?? 0);
$page_title = 'Customer Refund';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
?>
<div class="container-fluid py-4" style="max-width: 720px;">
    <h1 class="h4 fw-bold mb-1"><i class="bi bi-arrow-return-left me-2"></i>Customer Refund</h1>
    <p class="text-muted small mb-3">Pay back money a customer has paid in advance (or left as credit after a return).</p>
    <?php require_once __DIR__ . '/../../layout/flash.php'; ?>
    <?php if (!$advances): ?>
        <div class="alert alert-info">No customer has an advance right now — there is nothing to refund.</div>
    <?php else: ?>
    <form method="POST" class="card shadow-sm"><div class="card-body">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label class="form-label" for="refCustomer">Customer <span class="text-danger">*</span></label>
            <select name="customer_id" id="refCustomer" class="form-select" required>
                <option value="">— choose —</option>
                <?php foreach ($advances as $a): ?>
                <option value="<?= (int)$a['id'] ?>"<?= $sel === (int)$a['id'] ? ' selected' : '' ?>><?= e($a['name']) ?> — advance PKR <?= number_format(-(float)$a['balance'], 2) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-sm-6"><label class="form-label" for="refAmount">Amount (PKR) <span class="text-danger">*</span></label>
                <input type="number" name="amount" id="refAmount" class="form-control" min="0.01" step="0.01" required></div>
            <div class="col-sm-6"><label class="form-label" for="refDate">Date</label>
                <input type="date" name="refund_date" id="refDate" class="form-control" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>"></div>
        </div>
        <div class="mb-3"><label class="form-label" for="refFrom">Pay from</label><?= liquid_picker($pdo, $cid, 'refund_from', 'cash', 'refFrom') ?></div>
        <div class="mb-3"><label class="form-label" for="refNotes">Notes</label><input type="text" name="notes" id="refNotes" class="form-control" maxlength="255"></div>
        <button type="submit" class="btn btn-primary">Pay refund</button>
    </div></form>
    <?php endif; ?>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
