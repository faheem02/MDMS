<?php
/**
 * modules/sales/payment_reverse.php — v14 T1-M7: reverse a customer receipt (owner, books open).
 *
 * A receipt voucher may have settled several invoices FIFO (and left an advance row): the WHOLE voucher
 * group is reversed together so GL 1200, customers.balance and every invoice stay in step.
 * Golden Rule — ONE transaction touches: payments (status voided, voided_at, void_je_id — never deleted),
 * invoices (amount_paid / balance_due / status re-opened), journal_entries + lines (every line of the
 * receipt JE reversed: Dr 1200 customer / Cr the original 1000|1010|102x, Cr 1400 WHT, 6900 penny),
 * customers.balance (engine), audit_logs. Invoice-settlement (upfront) receipts are reversed by voiding
 * the invoice instead.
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
require_once __DIR__ . '/../../includes/access_map.php';

require_login();
require_access('sales.customer_payment');
$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$pid = (int)($_POST['payment_id'] ?? 0);
$back = (int)($_POST['invoice_id'] ?? 0) > 0 ? 'invoice_view.php?id=' . (int)$_POST['invoice_id'] : 'standalone_payment.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || $pid <= 0) {
    header('Location: ' . $back); exit;
}
if (empty($_SESSION['is_owner'])) {
    http_response_code(403);
    exit('Only the owner can reverse a payment.');
}
try {
    $pdo->beginTransaction();
    $p = $pdo->prepare('SELECT * FROM payments WHERE id = ? AND company_id = ? FOR UPDATE');
    $p->execute([$pid, $cid]);
    $pay = $p->fetch(PDO::FETCH_ASSOC);
    if (!$pay || empty($pay['customer_id'])) {
        throw new RuntimeException('Customer payment not found.');
    }
    if ($pay['status'] !== 'active') {
        throw new RuntimeException('This payment was already reversed.');
    }
    $vid = (int)($pay['voucher_id'] ?? 0);
    if ($vid <= 0) {
        throw new RuntimeException('This is an older payment that is not linked to its receipt voucher — it cannot be reversed automatically.');
    }
    $v = $pdo->prepare('SELECT * FROM cash_bank_vouchers WHERE id = ? AND company_id = ? FOR UPDATE');
    $v->execute([$vid, $cid]);
    $vou = $v->fetch(PDO::FETCH_ASSOC);
    if (!$vou || $vou['voucher_type'] !== 'receipt') {
        throw new RuntimeException('Receipt voucher not found.');
    }
    if (!empty($vou['invoice_id'])) {
        throw new RuntimeException('This was paid when the invoice was created — void the invoice instead.');
    }
    // The whole FIFO group of this voucher
    $g = $pdo->prepare("SELECT * FROM payments WHERE company_id = ? AND voucher_id = ? AND status = 'active' FOR UPDATE");
    $g->execute([$cid, $vid]);
    $group = $g->fetchAll(PDO::FETCH_ASSOC);

    // GL — reverse every line of the receipt journal (exact original liquid account, WHT, penny write-off)
    $jl = $pdo->prepare("SELECT l.account_id, l.entity_type, l.entity_id, l.debit, l.credit FROM journal_entry_lines l
                           JOIN journal_entries j ON j.id = l.journal_entry_id
                          WHERE j.company_id = ? AND j.reference_type = 'voucher' AND j.reference_id = ?");
    $jl->execute([$cid, $vid]);
    $lines = array_map(fn($l) => ['account_id' => (int)$l['account_id'], 'entity_type' => $l['entity_type'], 'entity_id' => $l['entity_id'] !== null ? (int)$l['entity_id'] : null,
                                  'debit' => (float)$l['credit'], 'credit' => (float)$l['debit'], 'memo' => 'Receipt reversed'], $jl->fetchAll(PDO::FETCH_ASSOC));
    if (!$lines) {
        throw new RuntimeException('No journal found for this receipt — it cannot be reversed automatically.');
    }
    $je = postJournalEntry($pdo, $cid, date('Y-m-d'), 'payment_reverse', $vid, 'Receipt #' . $vid . ' reversed', $lines, $uid);

    // Documents — re-open every invoice the voucher settled
    $inv = $pdo->prepare('SELECT id, total_amount, wht_amount, amount_paid, credited_amount, status FROM invoices WHERE id = ? AND company_id = ? FOR UPDATE');
    $upd = $pdo->prepare('UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ? WHERE id = ? AND company_id = ?');
    $reopened = [];
    foreach ($group as $row) {
        if (empty($row['invoice_id'])) continue;
        $inv->execute([(int)$row['invoice_id'], $cid]);
        $i = $inv->fetch(PDO::FETCH_ASSOC);
        if (!$i || $i['status'] === 'void') continue;
        $paid = round(max(0.0, (float)$i['amount_paid'] - (float)$row['amount']), 2);
        $bal  = round(max(0.0, (float)$i['total_amount'] - (float)$i['wht_amount'] - $paid - (float)$i['credited_amount']), 2);
        $st   = $bal <= 0.0001 ? 'paid' : (($paid > 0 || (float)$i['credited_amount'] > 0) ? 'partial' : 'confirmed');
        $upd->execute([$paid, $bal, $st, (int)$i['id'], $cid]);
        $reopened[] = (int)$i['id'];
    }
    $pdo->prepare("UPDATE payments SET status = 'voided', voided_at = NOW(), void_je_id = ? WHERE company_id = ? AND voucher_id = ? AND status = 'active'")
        ->execute([$je, $cid, $vid]);
    audit_event($pdo, $cid, $uid, 'payment_reverse', 'voucher', $vid,
        ['payments' => array_map(fn($r) => ['id' => (int)$r['id'], 'invoice_id' => $r['invoice_id'], 'amount' => (float)$r['amount']], $group)],
        ['status' => 'voided', 'journal_id' => $je, 'invoices_reopened' => $reopened]);
    $pdo->commit();
    flash('Receipt #' . $vid . ' reversed (' . count($group) . ' payment line' . (count($group) === 1 ? '' : 's') . '). The invoice' . (count($reopened) === 1 ? ' is' : 's are') . ' open again.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Payment not reversed: ' . $e->getMessage(), 'danger');
}
header('Location: ' . $back); exit;
