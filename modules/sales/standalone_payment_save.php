<?php
/**
 * modules/sales/standalone_payment_save.php — Golden-Rule Customer Payment Pipeline
 *
 * Atomically executes in one DB transaction:
 *   1. Validates tenant ownership of customer (and optional target invoice).
 *   2. Inserts cash_bank_vouchers receipt record.
 *   3. Allocates (amount + wht_amount) FIFO across open invoices (selected invoice first),
 *      updating invoices.amount_paid, balance_due, status ('paid' | 'partial') and inserting
 *      payments rows (plus an unallocated advance row if receipt exceeds open balance).
 *   4. Posts balanced GL journal entry via postJournalEntry()
 *      (Dr 1000 Cash / 1010 Bank, Dr 1400 WHT Advance if > 0, Cr 1200 AR customer-tagged)
 *      which automatically syncs customers.balance.
 *   5. Writes an audit_logs record.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/bank_engine.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/access_map.php';

require_login();
require_access('sales.customer_payment');
require_module('customers_suppliers');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: standalone_payment.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

$bookerAssignment = function_exists('get_active_booker_assignment')
    ? get_active_booker_assignment($uid, $cid)
    : null;

$customer_id     = (int)($_POST['customer_id'] ?? 0);
$pref_invoice_id = !empty($_POST['invoice_id']) ? (int)$_POST['invoice_id'] : 0;
$payment_date    = trim((string)($_POST['payment_date'] ?? date('Y-m-d')));
$amount          = (float)($_POST['amount'] ?? 0);
$show_wht        = !empty(feature_flag($cid, 'wht_deduction'));   // v13.6 N-3: forged wht_amount ignored when wht_deduction is OFF
$wht_amount      = $show_wht ? (float)($_POST['wht_amount'] ?? 0) : 0.0;
$method_raw      = trim((string)($_POST['method'] ?? 'cash'));
$reference       = mb_substr(trim((string)($_POST['reference'] ?? '')), 0, 100);
$notes           = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 1000);

$allowed_methods = ['cash', 'card', 'bank_transfer', 'cheque', 'other'];
$method = in_array($method_raw, $allowed_methods, true) ? $method_raw : 'cash';

if (!is_valid_calendar_date($payment_date)) {   // v13.4.1 P3-1
    flash('Invalid payment date.', 'danger');
    header('Location: standalone_payment.php');
    exit;
}

if ($customer_id <= 0 || !is_finite($amount) || !is_finite($wht_amount) || $amount <= 0 || $wht_amount < 0) {
    flash('Please select a customer and enter a valid positive payment amount.', 'danger');
    header('Location: standalone_payment.php');
    exit;
}

$amount     = round($amount, 2);
$wht_amount = round($wht_amount, 2);
if ($amount <= 0.0) {
    flash('Payment amount must be greater than zero.', 'danger');
    header('Location: standalone_payment.php');
    exit;
}

$pdo->beginTransaction();
try {
    form_nonce_claim($pdo, $cid);   // v14 T1-M6: refuse a replayed / double-clicked form
    // 1. Lock & validate tenant ownership + Booker territory scoping of customer
    $cStmt = $pdo->prepare('SELECT id, name, balance, area_id, created_by_booker_id FROM customers WHERE id = ? AND company_id = ? LIMIT 1 FOR UPDATE');
    $cStmt->execute([$customer_id, $cid]);
    $customer = $cStmt->fetch(PDO::FETCH_ASSOC);
    if (!$customer) {
        throw new RuntimeException('Invalid or unauthorized customer.');
    }
    if (empty($_SESSION['is_owner']) && $bookerAssignment) {
        $inTerritory = ((int)($customer['area_id'] ?? 0) === (int)$bookerAssignment['area_id'])
                    || ((int)($customer['created_by_booker_id'] ?? 0) === $uid);
        if (!$inTerritory) {
            throw new RuntimeException('Unauthorized customer for your assigned territory.');
        }
    }

    if ($pref_invoice_id > 0) {
        $iChk = $pdo->prepare(
            "SELECT id FROM invoices
              WHERE id = ? AND company_id = ? AND customer_id = ?
                AND status NOT IN ('void', 'draft', 'paid')
                AND COALESCE(delivery_status, '') <> 'on_manifest'
                AND balance_due > 0
              LIMIT 1"
        );
        $iChk->execute([$pref_invoice_id, $cid, $customer_id]);
        if (!$iChk->fetchColumn()) {
            throw new RuntimeException('Selected target invoice is invalid, on an active manifest, or has no open balance.');
        }
    }

    // 2. Resolve chart of accounts for Cash/Bank, AR, and WHT
    $neededCodes = $wht_amount > 0 ? ['1000', '1010', '1200', '1400'] : ['1000', '1010', '1200'];
    $accounts    = require_accounts($pdo, $cid, $neededCodes);
    $liquid_id   = $accounts[liquid_account_code($method)];
    // v13 Step 5: a bank method may name a bank / wallet (102x); otherwise 1010
    $bank = liquid_account_code($method) === '1010' ? bank_resolve($pdo, $cid, $_POST['bank_account_id'] ?? null) : null;
    $bank_account_id = $bank ? (int)$bank['id'] : null;
    if ($bank) {
        $liquid_id = (int)$bank['account_id'];
    }

    // 3. Record receipt header in cash_bank_vouchers
    $vMemo = $notes !== '' ? $notes : 'Customer Payment Receipt';
    $vStmt = $pdo->prepare(
        "INSERT INTO cash_bank_vouchers
            (company_id, voucher_date, voucher_type, account_id, entity_type, entity_id,
             amount, wht_amount, reference_no, memo, created_by, created_at, bank_account_id)
         VALUES (?, ?, 'receipt', ?, 'customer', ?, ?, ?, ?, ?, ?, NOW(), ?)"
    );
    $vStmt->execute([
        $cid,
        $payment_date,
        $liquid_id,
        $customer_id,
        $amount,
        $wht_amount,
        $reference !== '' ? $reference : null,
        $vMemo,
        $uid,
        $bank_account_id,
    ]);
    $voucher_id = (int)$pdo->lastInsertId();

    // 4. Lock open customer invoices (excluding active on_manifest) & allocate FIFO (chosen invoice first)
    $openStmt = $pdo->prepare(
        "SELECT id, invoice_number, total_amount, wht_amount, amount_paid, balance_due
           FROM invoices
          WHERE company_id = ? AND customer_id = ?
            AND status NOT IN ('void', 'draft', 'paid')
            AND COALESCE(delivery_status, '') <> 'on_manifest'
            AND balance_due > 0
          ORDER BY (id = ?) DESC, invoice_date ASC, id ASC
          FOR UPDATE"
    );
    $openStmt->execute([$cid, $customer_id, $pref_invoice_id]);
    $openInvoices = $openStmt->fetchAll(PDO::FETCH_ASSOC);

    $payIns = $pdo->prepare(
        "INSERT INTO payments (company_id, invoice_id, customer_id, amount, payment_date, method, reference, notes, created_by, bank_account_id, voucher_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $invUpd = $pdo->prepare(
        "UPDATE invoices SET amount_paid = ?, balance_due = ?, status = ? WHERE id = ? AND company_id = ?"
    );

    $to_apply   = round($amount + $wht_amount, 2);
    $refVal     = $reference !== '' ? $reference : ('CR-' . $voucher_id);
    $applied_to = [];

    foreach ($openInvoices as $oi) {
        if ($to_apply <= 0.0001) {
            break;
        }
        $apply   = round(min($to_apply, (float)$oi['balance_due']), 2);
        $newPaid = round((float)$oi['amount_paid'] + $apply, 2);
        $newBal  = round((float)$oi['balance_due'] - $apply, 2);
        $newStat = $newBal <= 0.0001 ? 'paid' : 'partial';

        $invUpd->execute([$newPaid, max(0.0, $newBal), $newStat, (int)$oi['id'], $cid]);

        $lineNote = $notes !== ''
            ? $notes
            : ('Customer Payment #' . $voucher_id . ($wht_amount > 0 ? ' (incl. WHT)' : ''));
        $payIns->execute([
            $cid,
            (int)$oi['id'],
            $customer_id,
            $apply,
            $payment_date,
            $method,
            $refVal,
            $lineNote,
            $uid,
            $bank_account_id,
            $voucher_id,   // v14 T1-M7
        ]);

        $applied_to[] = $oi['invoice_number'];
        $to_apply     = round($to_apply - $apply, 2);
    }

    if ($to_apply > 0.0001) {
        $advNote = ($notes !== '' ? $notes . ' — ' : 'Customer Payment #' . $voucher_id . ' — ') . 'unallocated advance';
        $payIns->execute([
            $cid,
            null,
            $customer_id,
            $to_apply,
            $payment_date,
            $method,
            $refVal,
            $advNote,
            $uid,
            $bank_account_id,
            $voucher_id,   // v14 T1-M7
        ]);
    }

    // 5. Post balanced double-entry GL (postJournalEntry maintains customers.balance)
    $total_ar_credit = round($amount + $wht_amount, 2);
    $je_lines = [
        [
            'account_id'  => $liquid_id,
            'entity_type' => 'none',
            'entity_id'   => null,
            'debit'       => $amount,
            'credit'      => 0.0,
            'memo'        => 'Customer Payment Received (' . $method . ')',
        ],
    ];
    if ($wht_amount > 0) {
        $je_lines[] = [
            'account_id'  => $accounts['1400'],
            'entity_type' => 'none',
            'entity_id'   => null,
            'debit'       => $wht_amount,
            'credit'      => 0.0,
            'memo'        => 'WHT Advance Deducted',
        ];
    }
    $je_lines[] = [
        'account_id'  => $accounts['1200'],
        'entity_type' => 'customer',
        'entity_id'   => $customer_id,
        'debit'       => 0.0,
        'credit'      => $total_ar_credit,
        'memo'        => 'Customer Receipt Settlement',
    ];

    $je_id = postJournalEntry($pdo, $cid, $payment_date, 'voucher', $voucher_id, $vMemo, $je_lines, $uid);
    $pdo->prepare('UPDATE cash_bank_vouchers SET journal_entry_id = ? WHERE id = ? AND company_id = ?')->execute([$je_id, $voucher_id, $cid]);

    // Fetch updated customer balance computed by postJournalEntry()
    $balStmt = $pdo->prepare('SELECT balance FROM customers WHERE id = ? AND company_id = ? LIMIT 1');
    $balStmt->execute([$customer_id, $cid]);
    $updatedBalance = (float)$balStmt->fetchColumn();

    // 6. Audit Log
    $auditPayload = json_encode([
        'voucher_id'      => $voucher_id,
        'customer_id'     => $customer_id,
        'amount'          => $amount,
        'wht_amount'      => $wht_amount,
        'method'          => $method,
        'reference'       => $refVal,
        'allocated_to'    => $applied_to,
        'unallocated_adv' => $to_apply > 0.0001 ? $to_apply : 0.0,
        'new_balance'     => $updatedBalance,
    ]);
    audit_event($pdo, $cid, $uid, 'customer_payment.created', 'customer', $customer_id, null, $auditPayload);   // v14 FIN-M8: shared audit helper

    $pdo->commit();

    $allocMsg = $applied_to
        ? ' Applied to: ' . implode(', ', $applied_to) . '.'
        : ' Recorded as advance on account.';
    flash(
        'Customer payment of PKR ' . number_format($amount, 2) . ' recorded.' . $allocMsg
        . ' Updated balance: PKR ' . number_format($updatedBalance, 2) . '.',
        'success'
    );
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Error recording customer payment: ' . $e->getMessage(), 'danger');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
header('Location: standalone_payment.php');
exit;
