<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/accounting_engine.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';
require_once dirname(__DIR__, 2) . '/includes/access_map.php';
require_once dirname(__DIR__, 2) . '/includes/voucher_engine.php';

require_login();
require_module('accounting_basic');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (!can_access('accounting.expenses') && !can_access('accounting.vouchers_full')) {
        http_response_code(403);
        require __DIR__ . '/../../layout/403.php';
        exit;
    }
    header('Location: vouchers.php');
    exit;
}

$cid   = (int)$_SESSION['company_id'];
$uid   = (int)$_SESSION['user_id'];
$pdo   = get_pdo();
$vtype = (string)($_POST['voucher_type'] ?? '');

// Mandatory Correction #3 (3A): Hard-reject deprecated duplicate party receipt/payment voucher POSTs
if (in_array($vtype, ['receipt', 'payment'], true)) {
    http_response_code(403);
    exit('Party receipts and payments are not accepted here. Use Customers -> Customer Payment or Suppliers -> Supplier Payment.');
}

// Strict Law 2 gate per voucher type
if ($vtype === 'expense') {
    require_access('accounting.expenses');
} elseif (in_array($vtype, ['contra', 'drawings', 'capital_injection', 'journal'], true)) {
    require_access('accounting.vouchers_full');
} else {
    http_response_code(403);
    exit('Unsupported voucher type.');
}

$tabKey = $vtype === 'capital_injection' ? 'capital' : $vtype;
$back = (($_POST['return_to'] ?? '') === 'cash_book')
    ? ('cash_book.php?date=' . urlencode((string)($_POST['voucher_date'] ?? '')))
    : ('vouchers.php?tab=' . $tabKey);

try {
    if (!feature_flag($cid, (string)voucher_type_flag($vtype))) {
        http_response_code(403);
        exit('This voucher type is switched off for your company.');
    }

    assert_valid_date((string)($_POST['voucher_date'] ?? date('Y-m-d')), 'Voucher date');   // v13.4.1 P3-1 (before any write)

    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);   // v14 T1-M6: prevent duplicate submits

    $res = post_cash_voucher($pdo, $cid, $uid, $vtype, [
        'date'               => (string)($_POST['voucher_date'] ?? date('Y-m-d')),
        'amount'             => $_POST['amount'] ?? 0,
        'memo'               => $_POST['memo'] ?? '',
        'reference_no'       => $_POST['reference_no'] ?? null,
        'liquid'             => $_POST['liquid'] ?? null,
        'paid_from'          => $_POST['paid_from'] ?? '1000',
        'expense_account_id' => $_POST['expense_account_id'] ?? 0,
        'direction'          => $_POST['direction'] ?? 'cash_to_bank',
        'lines'              => $_POST['lines'] ?? [],
        'bank_account_id'    => $_POST['bank_account_id'] ?? null,
    ]);

    $pdo->commit();
    $label = ucwords(str_replace('_', ' ', $vtype));
    flash(
        $label . ' posted' . ($res['voucher_id'] ? ' — Voucher #' . $res['voucher_id'] : ' — JE #' . $res['journal_id'])
        . ' (PKR ' . number_format($res['amount'], 2) . ').',
        'success'
    );
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash($e->getMessage(), 'danger');
}

header('Location: ' . $back);
exit;
