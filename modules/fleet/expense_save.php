<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';

require_login();
require_module('fleet');

// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_permission('fleet.manage');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$pdo = get_pdo();

$vehicle_id   = (int)($_POST['vehicle_id'] ?? 0);
$expense_type = trim($_POST['expense_type'] ?? '');
$amount       = (float)($_POST['amount'] ?? 0);
$expense_date = trim($_POST['expense_date'] ?? date('Y-m-d'));
$notes        = trim($_POST['notes'] ?? '');
$payment_account_id = (int)($_POST['payment_account_id'] ?? 0);

if ($vehicle_id <= 0 || $amount <= 0 || $expense_type === '' || $payment_account_id <= 0) {
    flash('Invalid expense submission.', 'danger');
    header('Location: index.php');
    exit;
}

try {
    $pdo->beginTransaction();

    // 1. Validate Vehicle
    $stmt = $pdo->prepare("SELECT registration_no FROM vehicles WHERE id = ? AND company_id = ?");
    $stmt->execute([$vehicle_id, $cid]);
    $vehicle = $stmt->fetch();
    if (!$vehicle) throw new Exception("Invalid vehicle.");

    // 2. Locate the 6300 (Vehicle & Fleet Expense) account
    $stmtAcc = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE company_id = ? AND account_code = '6300' LIMIT 1");
    $stmtAcc->execute([$cid]);
    $expense_account_id = $stmtAcc->fetchColumn();
    if (!$expense_account_id) throw new Exception("Vehicle & Fleet Expense account (6300) not found. Please ensure it is seeded.");

    // 3. Validate Payment Source Account
    $stmtSrc = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE id = ? AND company_id = ? AND type = 'Asset'");
    $stmtSrc->execute([$payment_account_id, $cid]);
    if (!$stmtSrc->fetchColumn()) throw new Exception("Invalid payment source account.");

    // 4. Insert Expense
    $ins = $pdo->prepare("
        INSERT INTO vehicle_expenses (company_id, vehicle_id, expense_type, amount, expense_date, notes, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $ins->execute([$cid, $vehicle_id, $expense_type, $amount, $expense_date, $notes, $uid]);
    $expense_id = (int)$pdo->lastInsertId();

    // 5. Golden Rule: Post Journal Entry
    $je_lines = [
        [
            'account_id'  => $expense_account_id,
            'entity_type' => 'none',
            'entity_id'   => null,
            'debit'       => $amount,
            'credit'      => 0.0,
            'memo'        => "{$expense_type} for Vehicle {$vehicle['registration_no']}"
        ],
        [
            'account_id'  => $payment_account_id,
            'entity_type' => 'none',
            'entity_id'   => null,
            'debit'       => 0.0,
            'credit'      => $amount,
            'memo'        => "Payment for Vehicle Expense #{$expense_id}"
        ]
    ];

    $exp_je = postJournalEntry(
        $pdo, 
        $cid, 
        $expense_date, 
        'vehicle_expense', 
        $expense_id, 
        "Vehicle Expense: {$expense_type} ({$vehicle['registration_no']})", 
        $je_lines, 
        $uid
    );
    audit_event($pdo, $cid, $uid, 'vehicle_expense', 'vehicle_expense', (int)$expense_id, null,
        ['amount' => $amount, 'type' => $expense_type, 'date' => $expense_date, 'journal_id' => $exp_je]);   // v14 FIN-M8

    $pdo->commit();
    flash('Vehicle expense logged successfully.', 'success');
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Failed to log expense: ' . $e->getMessage(), 'danger');
}

header('Location: index.php');
exit;
