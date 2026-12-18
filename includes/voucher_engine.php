<?php
declare(strict_types=1);
require_once __DIR__ . '/bank_engine.php';

/**
 * includes/voucher_engine.php — v11 Phase 1A (ACC-01 / ACC-03)
 * One pipeline for non-party cash/bank vouchers, used by vouchers.php (voucher_save.php)
 * and the Cash Book (cash_book.php):
 *   expense           Dr 6xxx expense      / Cr 1000|1010|102x  flag: expenses
 *   contra            Dr 1010|102x / Cr 1000 (or reverse)   flag: vouchers_full
 *   drawings          Dr 3200 Owner Draw   / Cr 1000|1010|102x  flag: vouchers_full
 *   capital_injection Dr 1000|1010|102x    / Cr 3000 Equity     flag: vouchers_full (owner only)
 *   over_short        Dr 1000 / Cr 6900 (over) or reverse       flag: cash_book
 *   journal           balanced manual JE (owner only)         flag: vouchers_full
 * LAW 1: cash_bank_vouchers + journal_entries/lines (postJournalEntry) + audit_event
 * are written by the caller's single transaction (this function requires one).
 * The period lock is enforced inside postJournalEntry().
 */

require_once __DIR__ . '/accounting_engine.php';
require_once __DIR__ . '/settings_helpers.php';

/** Flag that must be ON to CREATE a voucher of this type. */
function voucher_type_flag(string $type): ?string
{
    return ['expense' => 'expenses', 'contra' => 'vouchers_full', 'drawings' => 'vouchers_full',
            'capital_injection' => 'vouchers_full', 'journal' => 'vouchers_full', 'over_short' => 'cash_book'][$type] ?? null;
}

/** Expense accounts offered on the expense form: active 6xxx, excluding contra-revenue / system buckets. */
function expense_accounts(PDO $pdo, int $cid): array
{
    $st = $pdo->prepare("SELECT id, account_code, name FROM chart_of_accounts
                          WHERE company_id = ? AND is_active = 1 AND type = 'Expense' AND account_code LIKE '6%'
                            AND account_code NOT IN ('6100','6200','6900')
                          ORDER BY account_code");
    $st->execute([$cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Cash (1000) / Bank (1010) accounts of this tenant, keyed by code. */
function liquid_accounts(PDO $pdo, int $cid): array
{
    $st = $pdo->prepare("SELECT account_code, id, name FROM chart_of_accounts
                          WHERE company_id = ? AND is_active = 1 AND account_code IN ('1000','1010') ORDER BY account_code");
    $st->execute([$cid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['account_code']] = $r;
    }
    return $out;
}

/**
 * Post one voucher. Must run inside the caller's transaction.
 * @return array{voucher_id:?int, journal_id:int, amount:float}
 */
function post_cash_voucher(PDO $pdo, int $cid, int $uid, string $type, array $in): array
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('post_cash_voucher must run inside a transaction.');
    }
    $flag = voucher_type_flag($type);
    if ($flag === null) {
        throw new RuntimeException('Unsupported voucher type.');
    }
    if (!feature_flag($cid, $flag)) {
        throw new RuntimeException('This voucher type is switched off for your company.');
    }
    $date = (string)($in['date'] ?? date('Y-m-d'));
    if (!is_valid_calendar_date($date)) {
        throw new RuntimeException('Invalid voucher date.');
    }
    assert_not_future($date, 'Voucher date');
    $memo = mb_substr(trim((string)($in['memo'] ?? '')), 0, 1000);
    $ref  = isset($in['reference_no']) && trim((string)$in['reference_no']) !== '' ? mb_substr(trim((string)$in['reference_no']), 0, 100) : null;

    // ── Manual journal (owner only) ─────────────────────────────────────────
    if ($type === 'journal') {
        if (empty($_SESSION['is_owner'])) {
            throw new RuntimeException('Only the company owner can post a manual journal.');
        }
        $codes = $pdo->prepare('SELECT account_code FROM chart_of_accounts WHERE id = ? AND company_id = ? AND is_active = 1');
        $bankAccChk = $pdo->prepare('SELECT 1 FROM bank_accounts WHERE company_id = ? AND account_id = ? LIMIT 1');
        $custChk = $pdo->prepare('SELECT 1 FROM customers WHERE id = ? AND company_id = ? LIMIT 1');
        $suppChk = $pdo->prepare('SELECT 1 FROM suppliers WHERE id = ? AND company_id = ? LIMIT 1');
        $lines = [];
        foreach ((array)($in['lines'] ?? []) as $l) {
            $dr = round((float)($l['debit'] ?? 0), 2);
            $cr = round((float)($l['credit'] ?? 0), 2);
            $aid = (int)($l['account_id'] ?? 0);
            if ($aid <= 0 && $dr == 0.0 && $cr == 0.0) {
                continue; // blank row
            }
            if ($dr < 0 || $cr < 0 || ($dr > 0 && $cr > 0)) {
                throw new RuntimeException('Each journal line must have either a non-negative debit or credit.');
            }
            $codes->execute([$aid, $cid]);
            $code = $codes->fetchColumn();
            if ($code === false) {
                throw new RuntimeException('Invalid or inactive account on a journal line.');
            }
            $code = (string)$code;
            $et = (string)($l['entity_type'] ?? 'none');
            $eid = !empty($l['entity_id']) ? (int)$l['entity_id'] : null;
            if ($code === '1300') {
                throw new RuntimeException('Inventory (1300) cannot be adjusted by a manual journal. Use Stock Adjustments so stock and GL stay tied.');
            }
            if (in_array($code, ['1015', '1290', '1400', '2100', '2150'], true)) {
                throw new RuntimeException('System/control account (' . $code . ') cannot be adjusted via Manual Journal. Use the dedicated operational module so subledgers and tax registers stay tied.');
            }
            $bankAccChk->execute([$cid, $aid]);
            if ($code === '1000' || $code === '1010' || strpos($code, '102') === 0 || $bankAccChk->fetchColumn()) {
                throw new RuntimeException('Cash and Bank/Wallet accounts (' . $code . ') cannot be posted via Manual Journal. Use Vouchers, Cash Book, or Payments so cash/bank registers stay reconciled.');
            }
            if ($code === '1200') {
                if ($et !== 'customer' || !$eid) {
                    throw new RuntimeException('Accounts Receivable (1200) lines need a customer.');
                }
                $custChk->execute([$eid, $cid]);
                if (!$custChk->fetchColumn()) {
                    throw new RuntimeException('Selected customer does not belong to this company.');
                }
            }
            if ($code === '2000') {
                if ($et !== 'supplier' || !$eid) {
                    throw new RuntimeException('Accounts Payable (2000) lines need a supplier.');
                }
                $suppChk->execute([$eid, $cid]);
                if (!$suppChk->fetchColumn()) {
                    throw new RuntimeException('Selected supplier does not belong to this company.');
                }
            }
            if (!in_array($code, ['1200', '2000'], true)) {
                $et = 'none';
                $eid = null;
            }
            $lines[] = ['account_id' => $aid, 'entity_type' => $et, 'entity_id' => $eid, 'debit' => $dr, 'credit' => $cr,
                        'memo' => mb_substr((string)($l['memo'] ?? $memo), 0, 255)];
        }
        $je = postJournalEntry($pdo, $cid, $date, 'manual_journal', 0, $memo !== '' ? $memo : 'Manual journal', $lines, $uid);
        $pdo->prepare('UPDATE journal_entries SET reference_id = id WHERE id = ? AND company_id = ?')->execute([$je, $cid]);
        $total = array_sum(array_column($lines, 'debit'));
        audit_event($pdo, $cid, $uid, 'manual_journal', 'journal_entry', $je, null, ['date' => $date, 'memo' => $memo, 'lines' => $lines]);
        return ['voucher_id' => null, 'journal_id' => $je, 'amount' => round($total, 2)];
    }

    // ── Single-amount vouchers ───────────────────────────────────────────────
    $amount = round((float)($in['amount'] ?? 0), 2);
    if ($type !== 'over_short' && (!is_finite($amount) || $amount <= 0)) {
        throw new RuntimeException('Amount must be greater than zero.');
    }
    $liq = liquid_accounts($pdo, $cid);
    // Support unified liquid_picker ('cash' / 'bank' / 'b:<id>') as well as legacy paid_from + bank_account_id
    $bank = null;
    $resolvedLiquid = null;
    if (in_array($type, ['expense', 'drawings', 'capital_injection'], true) && isset($in['liquid']) && trim((string)$in['liquid']) !== '') {
        $resolvedLiquid = liquid_resolve($pdo, $cid, trim((string)$in['liquid']));
        $bank_id = $resolvedLiquid['bank_account_id'];
        if ($bank_id !== null) {
            $bank = ['id' => $bank_id, 'account_id' => $resolvedLiquid['account_id'], 'account_code' => $resolvedLiquid['code'], 'bank_name' => $resolvedLiquid['label']];
        }
    } else {
        $uses_bank = $type === 'contra' || (in_array($type, ['expense', 'drawings', 'capital_injection'], true) && (string)($in['paid_from'] ?? '1000') === '1010');
        $bank = $uses_bank ? bank_resolve($pdo, $cid, $in['bank_account_id'] ?? null) : null;
        if ($bank) {
            $liq['1010'] = ['id' => $bank['account_id'], 'account_code' => $bank['account_code'], 'name' => $bank['bank_name']];
        }
    }
    $acc = require_accounts($pdo, $cid, ['1000']);
    $cash = (int)$acc['1000'];

    $voucher_primary_acc = null;
    $voucher_contra_acc  = null;
    switch ($type) {
        case 'expense':
            if ($resolvedLiquid !== null) {
                $credit_id = (int)$resolvedLiquid['account_id'];
            } else {
                $src = (string)($in['paid_from'] ?? '1000');
                if (!isset($liq[$src])) {
                    throw new RuntimeException('Choose Cash (1000) or Bank (1010).');
                }
                $credit_id = (int)$liq[$src]['id'];
            }
            $exp = (int)($in['expense_account_id'] ?? 0);
            $ok = array_filter(expense_accounts($pdo, $cid), fn($r) => (int)$r['id'] === $exp);
            if (!$ok) {
                throw new RuntimeException('Choose a valid expense account (6xxx).');
            }
            $debit_id = $exp;
            $vtype = 'expense';
            $label = 'Expense: ' . (reset($ok)['name']);
            break;
        case 'contra':
            if (!isset($liq['1000'], $liq['1010'])) {
                throw new RuntimeException('Both Cash (1000) and Bank (1010) accounts are required for a contra voucher.');
            }
            $dir = (string)($in['direction'] ?? 'cash_to_bank');
            [$debit_id, $credit_id] = $dir === 'bank_to_cash'
                ? [(int)$liq['1000']['id'], (int)$liq['1010']['id']]
                : [(int)$liq['1010']['id'], (int)$liq['1000']['id']];
            $vtype = 'contra';
            $label = $dir === 'bank_to_cash' ? 'Contra: Bank → Cash' : 'Contra: Cash → Bank';
            break;
        case 'drawings':
            if ($resolvedLiquid !== null) {
                $credit_id = (int)$resolvedLiquid['account_id'];
            } else {
                $src = (string)($in['paid_from'] ?? '1000');
                if (!isset($liq[$src])) {
                    throw new RuntimeException('Choose Cash (1000) or Bank (1010).');
                }
                $credit_id = (int)$liq[$src]['id'];
            }
            $debit_id = (int)require_accounts($pdo, $cid, ['3200'])['3200'];
            $vtype = 'drawings';
            $label = 'Owner drawings';
            break;
        case 'capital_injection':
            if (empty($_SESSION['is_owner'])) {
                throw new RuntimeException('Only the company owner can post capital injections.');
            }
            if ($resolvedLiquid !== null) {
                $debit_id = (int)$resolvedLiquid['account_id'];
            } else {
                $src = (string)($in['paid_from'] ?? '1000');
                if (!isset($liq[$src])) {
                    throw new RuntimeException('Choose Cash (1000) or Bank (1010).');
                }
                $debit_id = (int)$liq[$src]['id'];
            }
            $credit_id = (int)require_accounts($pdo, $cid, ['3000'])['3000'];
            $vtype = 'capital_injection';
            $label = 'Capital Injection (Owner Investment)';
            $voucher_primary_acc = $debit_id;
            $voucher_contra_acc  = $credit_id;
            break;
        case 'over_short':
            // $amount = counted - expected (signed). Over (+): Dr 1000 / Cr 6900. Short (-): Dr 6900 / Cr 1000.
            if (abs($amount) < 0.005) {
                throw new RuntimeException('Counted cash equals the expected balance — nothing to post.');
            }
            $os = (int)require_accounts($pdo, $cid, ['6900'])['6900'];
            [$debit_id, $credit_id] = $amount > 0 ? [$cash, $os] : [$os, $cash];
            $vtype = 'journal';
            $label = $amount > 0 ? 'Cash over (physical count)' : 'Cash short (physical count)';
            $amount = abs($amount);
            break;
        default:
            throw new RuntimeException('Unsupported voucher type.');
    }

    $voucher_primary_acc = $voucher_primary_acc ?? $credit_id;
    $voucher_contra_acc  = $voucher_contra_acc  ?? $debit_id;

    // Voucher row: account_id + contra_account_id
    $pdo->prepare('INSERT INTO cash_bank_vouchers (company_id, voucher_date, voucher_type, account_id, contra_account_id,
                       entity_type, entity_id, amount, wht_amount, reference_no, memo, created_by, created_at, bank_account_id)
                   VALUES (?, ?, ?, ?, ?, NULL, NULL, ?, 0, ?, ?, ?, NOW(), ?)')
        ->execute([$cid, $date, $vtype, $voucher_primary_acc, $voucher_contra_acc, $amount, $ref, $memo !== '' ? $memo : $label, $uid, $bank ? (int)$bank['id'] : null]);
    $vid = (int)$pdo->lastInsertId();

    $je = postJournalEntry($pdo, $cid, $date, $type === 'over_short' ? 'cash_over_short' : 'voucher', $vid,
        ($memo !== '' ? $memo : $label) . " (V#{$vid})", [
            ['account_id' => $debit_id,  'entity_type' => 'none', 'entity_id' => null, 'debit' => $amount, 'credit' => 0.0, 'memo' => $label],
            ['account_id' => $credit_id, 'entity_type' => 'none', 'entity_id' => null, 'debit' => 0.0, 'credit' => $amount, 'memo' => $label],
        ], $uid);
    $pdo->prepare('UPDATE cash_bank_vouchers SET journal_entry_id = ? WHERE id = ? AND company_id = ?')->execute([$je, $vid, $cid]);

    audit_event($pdo, $cid, $uid, 'voucher_' . $type, 'voucher', $vid, null,
        ['type' => $type, 'date' => $date, 'amount' => $amount, 'debit_account_id' => $debit_id,
         'credit_account_id' => $credit_id, 'journal_id' => $je, 'memo' => $memo, 'counted' => $in['counted'] ?? null,
         'expected' => $in['expected'] ?? null, 'bank_account_id' => $bank ? (int)$bank['id'] : null]);
    return ['voucher_id' => $vid, 'journal_id' => $je, 'amount' => $amount];
}
