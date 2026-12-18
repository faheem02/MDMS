<?php
/**
 * modules/sales/payment_save.php — Record a payment against an invoice
 *
 * Golden Rule — ONE PDO transaction updates:
 *   form_nonces, payments, invoices (incl. credited_amount in balance calculation),
 *   cash_bank_vouchers (journal_entry_id set; invoice_id kept NULL for payment_reverse.php),
 *   journal_entries + journal_entry_lines + customers.balance (via postJournalEntry),
 *   and audit_logs (via audit_event).
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/bank_engine.php';
require_login(); require_module('sales'); require_permission('payments.create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo        = get_pdo();
$cid        = (int)$_SESSION['company_id'];
$uid        = (int)$_SESSION['user_id'];
$invoice_id = (int)($_POST['invoice_id'] ?? 0);
$amount     = (float)($_POST['amount'] ?? 0);
$pay_date   = trim((string)($_POST['payment_date'] ?? date('Y-m-d')));
$method     = in_array($_POST['method'] ?? '', ['cash', 'card', 'bank_transfer', 'cheque', 'other'], true)
              ? $_POST['method'] : 'cash';
$reference  = mb_substr(trim((string)($_POST['reference'] ?? '')), 0, 100) ?: null;
$notes      = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 500) ?: null;

if ($invoice_id <= 0 || !is_finite($amount) || $amount <= 0) {
    flash('Invalid payment data.', 'danger');
    header('Location: ' . ($invoice_id > 0 ? 'invoice_view.php?id=' . $invoice_id : 'index.php'));
    exit;
}
$amount = round($amount, 2);
if ($amount <= 0.0) {
    flash('Payment amount must be greater than zero.', 'danger');
    header('Location: invoice_view.php?id=' . $invoice_id);
    exit;
}
if (!is_valid_calendar_date($pay_date)) {   // v13.4.1 P3-1
    flash('Invalid payment date.', 'danger');
    header('Location: invoice_view.php?id=' . $invoice_id);
    exit;
}

$pdo->beginTransaction();
try {
    form_nonce_claim($pdo, $cid);   // v14 T1-M6: reject replayed / double-click submits

    $bk = booker_scope_sql('i', $cid);
    $inv_row = $pdo->prepare(
        'SELECT i.id, i.invoice_number, i.customer_id, i.total_amount, i.wht_amount, i.credited_amount,
                i.amount_paid, i.balance_due, i.status, i.area_id, i.delivery_status, i.payment_mode
           FROM invoices i
          WHERE i.id = ? AND i.company_id = ?' . $bk['sql'] . '
          LIMIT 1
          FOR UPDATE'
    );
    $inv_row->execute(array_merge([$invoice_id, $cid], $bk['params']));
    $inv = $inv_row->fetch(PDO::FETCH_ASSOC);

    if (!$inv) {
        throw new RuntimeException('Invoice not found or access denied.');
    }
    if (!in_array((string)$inv['status'], ['confirmed', 'partial'], true)) {
        if ($inv['status'] === 'paid') {
            throw new RuntimeException('Invoice is already fully paid.');
        }
        throw new RuntimeException('Only confirmed or partially paid invoices can receive payments.');
    }

    // Fix FIN-04: walk-in invoices are cash sales settled at invoicing; they never sit in AR.
    if (empty($inv['customer_id'])) {
        throw new RuntimeException('Walk-in invoices are settled at the time of sale.');
    }
    $customer_id = (int)$inv['customer_id'];

    // Server-side active delivery enforcement (mirrors invoice_view.php badge)
    if (module_active('fleet') && !empty($inv['area_id']) && in_array((string)($inv['delivery_status'] ?? ''), ['pending_delivery', 'on_manifest'], true)) {
        throw new RuntimeException('Payment for this routed invoice must be recorded via delivery manifest settlement.');
    }

    $current_due = round((float)$inv['balance_due'], 2);
    if ($current_due <= 0.0) {
        throw new RuntimeException('Invoice is already fully paid.');
    }
    if ($amount > $current_due + 0.005) {
        throw new RuntimeException('Amount received exceeds balance due (PKR ' . number_format($current_due, 2) . '). Use Customer Payment to record an advance.');
    }
    $amount = round(min($amount, $current_due), 2);

    // v13 Step 5: a bank method may name a bank / wallet (102x); otherwise 1010
    $bank = liquid_account_code($method) === '1010' ? bank_resolve($pdo, $cid, $_POST['bank_account_id'] ?? null) : null;
    $bank_account_id = $bank ? (int)$bank['id'] : null;

    // 1. Insert payment record
    $pdo->prepare(
        'INSERT INTO payments (company_id, invoice_id, customer_id, amount, payment_date, method, reference, notes, created_by, bank_account_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$cid, $invoice_id, $customer_id, $amount, $pay_date, $method, $reference, $notes, $uid, $bank_account_id]);
    $payment_id = (int)$pdo->lastInsertId();

    // 2. Recalculate invoice amounts — includes credited_amount (F-01 fix)
    $new_paid        = round((float)$inv['amount_paid'] + $amount, 2);
    $new_balance_due = round((float)$inv['total_amount'] - (float)$inv['wht_amount'] - (float)$inv['credited_amount'] - $new_paid, 2);

    $penny_absorbed = 0.0;
    if ($new_balance_due > 0 && $new_balance_due <= 0.01) {
        $penny_absorbed  = $new_balance_due;
        $new_balance_due = 0.00;
        $new_status      = 'paid';
    } elseif ($new_balance_due <= 0) {
        $new_balance_due = 0.00;
        $new_status      = 'paid';
    } else {
        $new_status = 'partial';
    }

    $pdo->prepare(
        'UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ? WHERE id = ? AND company_id = ?'
    )->execute([$new_paid, $new_balance_due, $new_status, $invoice_id, $cid]);

    // 3. Receipt voucher + GL (keep invoice_id = NULL on cbv so payment_reverse.php stays compatible)
    $codes    = $penny_absorbed > 0 ? ['1000', '1010', '1200', '6900'] : ['1000', '1010', '1200'];
    $accounts = require_accounts($pdo, $cid, $codes);
    $liquid_account_id = $bank ? (int)$bank['account_id'] : $accounts[liquid_account_code($method)];
    $ar_credit = round($amount + $penny_absorbed, 2);
    $vMemo     = $notes ? ($notes . ' (Invoice ' . $inv['invoice_number'] . ')') : ('Payment against Invoice ' . $inv['invoice_number']);

    $pdo->prepare(
        "INSERT INTO cash_bank_vouchers (company_id, voucher_date, voucher_type, account_id, entity_type, entity_id, amount, reference_no, memo, created_by, bank_account_id)
         VALUES (?, ?, 'receipt', ?, 'customer', ?, ?, ?, ?, ?, ?)"
    )->execute([$cid, $pay_date, $liquid_account_id, $customer_id, $amount, $reference ?: $inv['invoice_number'], $vMemo, $uid, $bank_account_id]);
    $voucher_id = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE payments SET voucher_id = ? WHERE id = ? AND company_id = ?')->execute([$voucher_id, $payment_id, $cid]);

    $pay_je_lines = [
        ['account_id' => $liquid_account_id, 'entity_type' => 'none', 'entity_id' => null,
         'debit' => $amount, 'credit' => 0.0, 'memo' => 'Cash/Bank Receipt'],
        ['account_id' => $accounts['1200'], 'entity_type' => 'customer', 'entity_id' => $customer_id,
         'debit' => 0.0, 'credit' => $ar_credit, 'memo' => 'Payment offset against AR'],
    ];
    if ($penny_absorbed > 0) {
        $pay_je_lines[] = ['account_id' => $accounts['6900'], 'entity_type' => 'none', 'entity_id' => null,
                           'debit' => $penny_absorbed, 'credit' => 0.0, 'memo' => 'Rounding write-off'];
    }
    $je_id = postJournalEntry($pdo, $cid, $pay_date, 'voucher', $voucher_id, 'Payment for Invoice ' . $inv['invoice_number'], $pay_je_lines, $uid);
    $pdo->prepare('UPDATE cash_bank_vouchers SET journal_entry_id = ? WHERE id = ? AND company_id = ?')->execute([$je_id, $voucher_id, $cid]);

    audit_event($pdo, $cid, $uid, 'invoice_payment', 'invoice', $invoice_id, null, [
        'payment_id'      => $payment_id,
        'voucher_id'      => $voucher_id,
        'journal_id'      => $je_id,
        'bank_account_id' => $bank_account_id,
        'amount'          => $amount,
        'date'            => $pay_date,
    ]);
    $pdo->commit();
    flash('Payment of PKR ' . number_format($amount, 2) . ' recorded.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Payment failed: ' . $e->getMessage(), 'danger');
}

header('Location: invoice_view.php?id=' . $invoice_id);
exit;
