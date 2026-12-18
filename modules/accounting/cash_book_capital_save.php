<?php
declare(strict_types=1);
/**
 * modules/accounting/cash_book_capital_save.php — v13.4.2 Opening Cash / Owner Capital Injection from Cash Book.
 * Works when cash_book is ON (even if vouchers_full is OFF in Tier 1); voucher_save.php keeps its own
 * vouchers_full=OFF 403 guard intact.
 * Atomic single PDO TX: form_nonce_claim -> cash_bank_vouchers (capital_injection) -> postJournalEntry -> audit_event.
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';
require_once dirname(__DIR__, 2) . '/includes/flash_helpers.php';
require_once dirname(__DIR__, 2) . '/includes/accounting_engine.php';
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
require_once dirname(__DIR__, 2) . '/includes/access_map.php';

require_login();
require_module('accounting_basic');
require_access('accounting.cash_book.capital');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: cash_book.php');
    exit;
}

$pdo          = get_pdo();
$cid          = (int)$_SESSION['company_id'];
$uid          = (int)$_SESSION['user_id'];
$date         = trim((string)($_POST['capital_date'] ?? ''));
$redirectDate = is_valid_calendar_date($date) ? $date : date('Y-m-d');

try {
    assert_valid_date($date, 'Date');
    assert_not_future($date);
    assert_period_open($pdo, $cid, $date);

    $amount = round((float)($_POST['amount'] ?? 0), 2);
    if (!is_finite($amount) || $amount <= 0) {
        throw new RuntimeException('Amount must be greater than zero.');
    }

    $memo    = mb_substr(trim((string)($_POST['memo'] ?? '')), 0, 255);
    $dest    = liquid_resolve($pdo, $cid, trim((string)($_POST['liquid'] ?? 'cash')));
    $acc3000 = (int)require_accounts($pdo, $cid, ['3000'])['3000'];
    $vMemo   = $memo !== '' ? $memo : 'Opening cash / Owner capital';

    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);

    $pdo->prepare(
        'INSERT INTO cash_bank_vouchers
             (company_id, voucher_date, voucher_type, account_id, contra_account_id,
              entity_type, entity_id, amount, wht_amount, reference_no, memo, created_by, created_at, bank_account_id)
         VALUES (?, ?, \'capital_injection\', ?, ?, NULL, NULL, ?, 0, NULL, ?, ?, NOW(), ?)'
    )->execute([$cid, $date, $dest['account_id'], $acc3000, $amount, $vMemo, $uid, $dest['bank_account_id']]);
    $vid = (int)$pdo->lastInsertId();

    $je = postJournalEntry(
        $pdo,
        $cid,
        $date,
        'voucher',
        $vid,
        $vMemo . " (V#{$vid})",
        [
            ['account_id' => $dest['account_id'], 'entity_type' => 'none', 'entity_id' => null,
             'debit' => $amount, 'credit' => 0.00, 'memo' => 'Capital Injection (Owner Investment)'],
            ['account_id' => $acc3000, 'entity_type' => 'none', 'entity_id' => null,
             'debit' => 0.00, 'credit' => $amount, 'memo' => 'Capital Injection (Owner Investment)'],
        ],
        $uid
    );
    $pdo->prepare('UPDATE cash_bank_vouchers SET journal_entry_id = ? WHERE id = ? AND company_id = ?')->execute([$je, $vid, $cid]);

    audit_event($pdo, $cid, $uid, 'cash_book_capital_add', 'voucher', $vid, null, [
        'type'             => 'capital_injection',
        'date'             => $date,
        'amount'           => $amount,
        'debit_account_id' => $dest['account_id'],
        'debit_code'       => $dest['code'],
        'credit_account_id'=> $acc3000,
        'journal_id'       => $je,
        'bank_account_id'  => $dest['bank_account_id'],
        'memo'             => $memo,
    ]);
    $pdo->commit();

    if ($dest['code'] === '1000') {
        flash('Added Rs. ' . number_format($amount, 2) . ' capital to Cash (1000).', 'success');
    } else {
        flash('Added Rs. ' . number_format($amount, 2) . ' capital to ' . $dest['label'] . ' — view in Bank Ledger.', 'success');
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash($e->getMessage(), 'danger');
}

header('Location: cash_book.php?date=' . urlencode($redirectDate));
exit;
