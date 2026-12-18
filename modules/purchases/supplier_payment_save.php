<?php
/**
 * modules/purchases/supplier_payment_save.php
 * 
 * ARCHITECTURAL ALIGNMENT NOTE (Step 2):
 * Future customer/supplier statement queries must filter directly by `customer_id` 
 * or `supplier_id` on the `payments` table. The `invoice_id` column should be 
 * treated strictly as supplementary context (for linking to a specific bill if it exists), 
 * rather than as a primary filtering criteria.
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
require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('suppliers.payment');
require_module('customers_suppliers');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: supplier_payment.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

$supplier_id  = (int)($_POST['supplier_id'] ?? 0);
$amount       = (float)($_POST['amount'] ?? 0);
$payment_date = trim($_POST['payment_date'] ?? date('Y-m-d'));
$method       = trim($_POST['method'] ?? 'cash');
$reference    = trim($_POST['reference'] ?? '');
$notes        = trim($_POST['notes'] ?? '');

$amount = round($amount, 2);
if (!is_valid_calendar_date($payment_date)) {   // v13.4.1 P3-1
    flash('Invalid payment date.', 'danger');
    header('Location: supplier_payment.php');
    exit;
}
$sOwn = $pdo->prepare('SELECT 1 FROM suppliers WHERE id = ? AND company_id = ?');
$sOwn->execute([$supplier_id, $cid]);
if (!$sOwn->fetchColumn()) {
    $supplier_id = 0;
}
if ($supplier_id <= 0 || $amount <= 0) {
    flash('Invalid supplier or amount.', 'danger');
    header('Location: supplier_payment.php');
    exit;
}

// Allowed methods
$allowed_methods = ['cash', 'card', 'bank_transfer', 'cheque', 'other'];
if (!in_array($method, $allowed_methods, true)) {
    $method = 'cash';
}

$pdo->beginTransaction();
try {
    form_nonce_claim($pdo, $cid);   // v14 T1-M6: refuse a replayed / double-clicked form
    // v13 Step 5: a bank method may name a bank / wallet (102x); otherwise 1010
    $bank = liquid_account_code($method) === '1010' ? bank_resolve($pdo, $cid, $_POST['bank_account_id'] ?? null) : null;
    $bank_account_id = $bank ? (int)$bank['id'] : null;
    // Insert into payments
    $stmt = $pdo->prepare("
        INSERT INTO payments 
        (company_id, supplier_id, invoice_id, amount, payment_date, method, reference, notes, created_by, bank_account_id)
        VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $cid,
        $supplier_id,
        $amount,
        $payment_date,
        $method,
        $reference ?: null,
        $notes ?: null,
        $uid,
        $bank_account_id,
    ]);
    
    // CAPTURE THE PAYMENT ID FOR THE LEDGER REFERENCE
    $payment_id = $pdo->lastInsertId();
    
    // Fix FIN-15: route through the accounting engine (balance assertion, tenant checks,
    // subledger cache). Cash vs Bank follows the payment method.
    $accounts = require_accounts($pdo, $cid, ['1000', '1010', '2000']);
    $liquid   = $bank ? (int)$bank['account_id'] : $accounts[liquid_account_code($method)];
    postJournalEntry($pdo, $cid, $payment_date, 'supplier_payment', (int)$payment_id, 'Payment to Supplier', [
        ['account_id' => $accounts['2000'], 'entity_type' => 'supplier', 'entity_id' => $supplier_id,
         'debit' => $amount, 'credit' => 0.0, 'memo' => 'Supplier Payment'],
        ['account_id' => $liquid, 'entity_type' => 'none', 'entity_id' => null,
         'debit' => 0.0, 'credit' => $amount, 'memo' => 'Payment Disbursed (' . $method . ')'],
    ], $uid);

    audit_event($pdo, $cid, $uid, 'supplier_payment', 'supplier', $supplier_id, null, ['payment_id' => (int)$payment_id, 'amount' => $amount, 'method' => $method, 'bank_account_id' => $bank_account_id]); // v10 0.7
    $pdo->commit();
    flash('Supplier payment recorded successfully.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Error recording payment: ' . $e->getMessage(), 'danger');
}

header('Location: supplier_payment.php');
exit;
