<?php
declare(strict_types=1);
/**
 * includes/bank_engine.php — v13 Step 5: multiple bank / mobile-wallet accounts.
 *
 * Each bank_accounts row owns exactly one 102x asset account in the Chart of Accounts
 * (1020, 1021, …; 1015 is Cash-in-Transit and never used). Every money flow that can go
 * "to the bank" takes an optional bank_account_id; with none chosen — or the bank_accounts
 * flag OFF — the legacy single Bank account 1010 is used. History always stays in the GL.
 */

require_once __DIR__ . '/accounting_engine.php';

/** Banks & wallets feature usable for this company (module + flag). */
function bank_enabled(int $cid): bool
{
    return function_exists('module_active') && module_active('accounting_basic') && feature_flag($cid, 'bank_accounts');
}

/** Bank / wallet accounts of a tenant (with COA code), default first. */
function bank_list(PDO $pdo, int $cid, bool $active_only = true): array
{
    $st = $pdo->prepare('SELECT b.*, a.account_code, a.name AS coa_name
                           FROM bank_accounts b JOIN chart_of_accounts a ON a.id = b.account_id AND a.company_id = b.company_id
                          WHERE b.company_id = ?' . ($active_only ? ' AND b.is_active = 1' : '') . '
                          ORDER BY b.is_active DESC, b.is_default DESC, a.account_code');
    $st->execute([$cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Display label: "Easypaisa — 0300… (1020)". */
function bank_label(array $b): string
{
    return $b['bank_name'] . ($b['account_number'] ? ' — ' . $b['account_number'] : '') . ' (' . $b['account_code'] . ')';
}

/**
 * Resolve a posted bank_account_id for this tenant. Returns null when nothing is chosen or the
 * feature is OFF (callers fall back to 1010). Throws when the id is foreign, unknown or inactive.
 */
function bank_resolve(PDO $pdo, int $cid, $raw): ?array
{
    $id = (int)$raw;
    if ($id <= 0 || !bank_enabled($cid)) {
        return null;
    }
    $st = $pdo->prepare('SELECT b.id, b.account_id, b.bank_name, b.account_number, a.account_code
                           FROM bank_accounts b JOIN chart_of_accounts a ON a.id = b.account_id AND a.company_id = b.company_id AND a.is_active = 1
                          WHERE b.id = ? AND b.company_id = ? AND b.is_active = 1');
    $st->execute([$id, $cid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Selected bank / wallet account is not available.');
    }
    $row['id'] = (int)$row['id'];
    $row['account_id'] = (int)$row['account_id'];
    return $row;
}

/** Account id to post a "bank" leg to: the chosen 102x account, else 1010. */
function bank_gl_account(PDO $pdo, int $cid, ?array $bank): int
{
    return $bank ? (int)$bank['account_id'] : require_accounts($pdo, $cid, ['1010'])['1010'];
}

/** Next free 102x code for the tenant (1020 … 1099). */
function bank_next_code(PDO $pdo, int $cid): string
{
    $st = $pdo->prepare('SELECT 1 FROM chart_of_accounts WHERE company_id = ? AND account_code = ?');
    for ($c = 1020; $c <= 1099; $c++) {
        $st->execute([$cid, (string)$c]);
        if (!$st->fetchColumn()) {
            return (string)$c;
        }
    }
    throw new RuntimeException('No free bank account code left (1020–1099).');
}

/** GL balance (Dr − Cr) of an account, optionally up to a date. */
function bank_gl_balance(PDO $pdo, int $cid, int $account_id, ?string $to = null): float
{
    $st = $pdo->prepare('SELECT COALESCE(SUM(l.debit - l.credit), 0) FROM journal_entry_lines l
                           JOIN journal_entries h ON h.id = l.journal_entry_id AND h.company_id = l.company_id
                          WHERE l.company_id = ? AND l.account_id = ?' . ($to ? ' AND h.entry_date <= ?' : ''));
    $st->execute($to ? [$cid, $account_id, $to] : [$cid, $account_id]);
    return round((float)$st->fetchColumn(), 4);
}

/**
 * Count posted transactional references for a bank_accounts row + its linked COA 102x account.
 * Deliberately excludes audit_logs so a freshly created unused wallet can be hard-deleted.
 */
function bank_history_count(PDO $pdo, int $cid, int $bank_id, int $account_id): int
{
    $total = 0;
    $q = $pdo->prepare('SELECT COUNT(*) FROM journal_entry_lines WHERE company_id = ? AND account_id = ?');
    $q->execute([$cid, $account_id]);
    $total += (int)$q->fetchColumn();

    $q = $pdo->prepare('SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id = ? AND (bank_account_id = ? OR account_id = ? OR contra_account_id = ?)');
    $q->execute([$cid, $bank_id, $account_id, $account_id]);
    $total += (int)$q->fetchColumn();

    foreach (['payments', 'invoices', 'quick_purchases'] as $tbl) {
        $q = $pdo->prepare("SELECT COUNT(*) FROM `{$tbl}` WHERE company_id = ? AND bank_account_id = ?");
        $q->execute([$cid, $bank_id]);
        $total += (int)$q->fetchColumn();
    }
    return $total;
}

/**
 * Permanently delete an unused custom 102x bank / wallet inside the caller's PDO transaction.
 * Refuses system/1010 accounts, non-zero balances, and accounts with transactional history.
 */
function bank_delete(PDO $pdo, int $cid, int $uid, int $id): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('bank_delete must run inside a database transaction.');
    }
    $st = $pdo->prepare('SELECT b.*, a.account_code, a.is_system
                           FROM bank_accounts b
                           JOIN chart_of_accounts a ON a.id = b.account_id AND a.company_id = b.company_id
                          WHERE b.id = ? AND b.company_id = ? FOR UPDATE');
    $st->execute([$id, $cid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Bank / wallet account not found.');
    }
    if ((int)$row['is_system'] === 1 || !preg_match('/^10[2-9][0-9]$/', (string)$row['account_code'])) {
        throw new RuntimeException('System bank accounts cannot be deleted.');
    }
    $bal = bank_gl_balance($pdo, $cid, (int)$row['account_id']);
    if (abs($bal) > 0.0001) {
        throw new RuntimeException('Cannot delete ' . $row['bank_name'] . ' while its balance is non-zero (Rs. '
            . number_format(abs($bal), 2) . '). Transfer the remaining balance to Cash or another bank first.');
    }
    $hist = bank_history_count($pdo, $cid, $id, (int)$row['account_id']);
    if ($hist > 0) {
        throw new RuntimeException($row['bank_name'] . ' has past transactions in the ledger and cannot be permanently deleted. Use Archive instead to hide it while preserving accounting history.');
    }

    $pdo->prepare('DELETE FROM bank_accounts WHERE id = ? AND company_id = ?')->execute([$id, $cid]);
    $pdo->prepare('DELETE FROM chart_of_accounts WHERE id = ? AND company_id = ? AND is_system = 0')->execute([(int)$row['account_id'], $cid]);

    audit_event($pdo, $cid, $uid, 'bank_account_delete', 'bank_account', $id, [
        'bank_name' => $row['bank_name'], 'account_code' => $row['account_code'], 'account_id' => (int)$row['account_id'],
    ], null);
    return $row;
}

/**
 * Archive an inactive/used custom 102x bank / wallet inside the caller's PDO transaction (0 balance required).
 */
function bank_archive(PDO $pdo, int $cid, int $uid, int $id): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('bank_archive must run inside a database transaction.');
    }
    $st = $pdo->prepare('SELECT b.*, a.account_code, a.is_system
                           FROM bank_accounts b
                           JOIN chart_of_accounts a ON a.id = b.account_id AND a.company_id = b.company_id
                          WHERE b.id = ? AND b.company_id = ? FOR UPDATE');
    $st->execute([$id, $cid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Bank / wallet account not found.');
    }
    if ((int)$row['is_system'] === 1 || !preg_match('/^10[2-9][0-9]$/', (string)$row['account_code'])) {
        throw new RuntimeException('System bank accounts cannot be archived.');
    }
    $bal = bank_gl_balance($pdo, $cid, (int)$row['account_id']);
    if (abs($bal) > 0.0001) {
        throw new RuntimeException('Cannot archive ' . $row['bank_name'] . ' while its balance is non-zero (Rs. '
            . number_format(abs($bal), 2) . '). Transfer the remaining balance to Cash or another bank first.');
    }
    $pdo->prepare('UPDATE bank_accounts SET is_active = 0, is_default = 0 WHERE id = ? AND company_id = ?')->execute([$id, $cid]);
    audit_event($pdo, $cid, $uid, 'bank_account_archive', 'bank_account', $id,
        ['is_active' => (int)$row['is_active'], 'is_default' => (int)$row['is_default']],
        ['is_active' => 0, 'is_default' => 0]);
    return $row;
}

/** Opening-balance JE (or delta): Dr 102x / Cr 3100 (reversed when negative). Respects the period lock. */
function bank_post_opening(PDO $pdo, int $cid, int $uid, int $bank_id, int $account_id, float $delta, string $date, string $label): ?int
{
    $delta = round($delta, 2);
    if (abs($delta) < 0.005) {
        return null;
    }
    $obe = require_accounts($pdo, $cid, ['3100'])['3100'];
    $amt = abs($delta);
    $lines = [
        ['account_id' => $account_id, 'entity_type' => 'none', 'entity_id' => null,
         'debit' => $delta > 0 ? $amt : 0.0, 'credit' => $delta > 0 ? 0.0 : $amt, 'memo' => 'Opening balance — ' . $label],
        ['account_id' => $obe, 'entity_type' => 'none', 'entity_id' => null,
         'debit' => $delta > 0 ? 0.0 : $amt, 'credit' => $delta > 0 ? $amt : 0.0, 'memo' => 'Opening Balance Equity'],
    ];
    return postJournalEntry($pdo, $cid, $date, 'bank_opening_balance', $bank_id, 'Bank opening balance — ' . $label, $lines, $uid);
}

/**
 * Create (id = null) or update a bank / wallet. Caller owns the transaction.
 * Create: COA 102x + bank_accounts row + opening JE + audit. Update: details, COA name,
 * opening-balance delta JE + audit. Returns the bank_accounts id.
 */
function bank_save(PDO $pdo, int $cid, int $uid, array $d, ?int $id = null): int
{
    $name  = mb_substr(trim((string)($d['bank_name'] ?? '')), 0, 120);
    $title = mb_substr(trim((string)($d['account_title'] ?? '')), 0, 150) ?: null;
    $num   = mb_substr(trim((string)($d['account_number'] ?? '')), 0, 60) ?: null;
    $type  = in_array($d['account_type'] ?? '', ['bank', 'mobile_wallet', 'other'], true) ? $d['account_type'] : 'bank';
    $ob    = round((float)($d['opening_balance'] ?? 0), 2);
    $odate = (string)($d['opening_date'] ?? '') ?: date('Y-m-d');
    $notes = mb_substr(trim((string)($d['notes'] ?? '')), 0, 255) ?: null;
    $def   = !empty($d['is_default']) ? 1 : 0;
    $act   = array_key_exists('is_active', $d) ? (!empty($d['is_active']) ? 1 : 0) : 1;
    if ($name === '') {
        throw new RuntimeException('Bank / wallet name is required.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $odate) || !strtotime($odate)) {
        throw new RuntimeException('Invalid opening date.');
    }
    if (!is_finite($ob) || abs($ob) > 999999999999) {
        throw new RuntimeException('Invalid opening balance.');
    }
    $coa_name = $name . ($num ? ' ' . $num : '');

    if ($id === null) {
        $code = bank_next_code($pdo, $cid);
        $pdo->prepare("INSERT INTO chart_of_accounts (company_id, account_code, name, type, is_system, is_active) VALUES (?, ?, ?, 'Asset', 0, 1)")
            ->execute([$cid, $code, mb_substr($coa_name, 0, 200)]);
        $acc = (int)$pdo->lastInsertId();
        if ($def) {
            $pdo->prepare('UPDATE bank_accounts SET is_default = 0 WHERE company_id = ?')->execute([$cid]);
        }
        $pdo->prepare('INSERT INTO bank_accounts (company_id, account_id, bank_name, account_title, account_number, account_type,
                              opening_balance, opening_date, notes, is_default, is_active, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?)')
            ->execute([$cid, $acc, $name, $title, $num, $type, $ob, $odate, $notes, $def, $uid]);
        $bid = (int)$pdo->lastInsertId();
        bank_post_opening($pdo, $cid, $uid, $bid, $acc, $ob, $odate, $name);
        audit_event($pdo, $cid, $uid, 'bank_account_create', 'bank_account', $bid, null,
            ['code' => $code, 'bank_name' => $name, 'account_type' => $type, 'opening_balance' => $ob]);
        return $bid;
    }

    $st = $pdo->prepare('SELECT * FROM bank_accounts WHERE id = ? AND company_id = ? FOR UPDATE');
    $st->execute([$id, $cid]);
    $old = $st->fetch(PDO::FETCH_ASSOC);
    if (!$old) {
        throw new RuntimeException('Bank / wallet account not found.');
    }
    // v14 T1-M3: money cannot disappear from the Banks list — refuse to deactivate an account that still holds a balance
    if ($act === 0 && (int)$old['is_active'] === 1) {
        $bal = bank_gl_balance($pdo, $cid, (int)$old['account_id']);
        if (abs($bal) > 0.005) {
            throw new RuntimeException($old['bank_name'] . ' still holds PKR ' . number_format($bal, 2)
                . '. Move the balance out first with the Transfer button, then deactivate it.');
        }
    }
    if ($def) {
        $pdo->prepare('UPDATE bank_accounts SET is_default = 0 WHERE company_id = ? AND id <> ?')->execute([$cid, $id]);
    }
    $pdo->prepare('UPDATE bank_accounts SET bank_name = ?, account_title = ?, account_number = ?, account_type = ?, opening_balance = ?,
                          opening_date = ?, notes = ?, is_default = ?, is_active = ? WHERE id = ? AND company_id = ?')
        ->execute([$name, $title, $num, $type, $ob, $odate, $notes, $def, $act, $id, $cid]);
    $pdo->prepare('UPDATE chart_of_accounts SET name = ? WHERE id = ? AND company_id = ?')
        ->execute([mb_substr($coa_name, 0, 200), (int)$old['account_id'], $cid]);
    // v14 FIN-L6: an opening-balance correction belongs on the opening date (period lock respected)
    try {
        bank_post_opening($pdo, $cid, $uid, $id, (int)$old['account_id'], $ob - (float)$old['opening_balance'], $odate, $name . ' (opening balance correction)');
    } catch (PeriodLockedException $e) {
        throw new RuntimeException('The opening date ' . date('d-M-Y', strtotime($odate)) . ' is in a closed period, so the opening balance cannot be changed. '
            . 'Reopen that period, or record the difference with a Transfer instead.');
    }
    audit_event($pdo, $cid, $uid, 'bank_account_update', 'bank_account', $id,
        array_intersect_key($old, array_flip(['bank_name', 'account_title', 'account_number', 'account_type', 'opening_balance', 'is_default', 'is_active'])),
        ['bank_name' => $name, 'account_title' => $title, 'account_number' => $num, 'account_type' => $type, 'opening_balance' => $ob, 'is_default' => $def, 'is_active' => $act]);
    return $id;
}

/** <select> of active banks; empty value = default Bank (1010). */
function bank_select(array $banks, string $name = 'bank_account_id', ?int $selected = null, string $id = 'bankAccountId', string $extra = ''): string
{
    if (!$banks) {
        return '';
    }
    $sel = $selected;
    if ($sel === null) {
        foreach ($banks as $b) {
            if ((int)$b['is_default'] === 1) { $sel = (int)$b['id']; break; }
        }
    }
    $h = '<select name="' . e($name) . '" id="' . e($id) . '" class="form-select" aria-label="Bank / wallet account" ' . $extra . '>'
       . '<option value="">Main Bank Account (1010)</option>';
    foreach ($banks as $b) {
        $h .= '<option value="' . (int)$b['id'] . '"' . ((int)$b['id'] === $sel ? ' selected' : '') . '>' . e(bank_label($b)) . '</option>';
    }
    return $h . '</select>';
}

/**
 * Bank / wallet picker that shows only while the linked method <select> is a bank method
 * (bank_transfer, cheque, card — the 1010 methods of liquid_account_code()).
 */
function bank_method_group(array $banks, string $method_select_id, string $col = 'col-md-6', string $label_class = 'form-label'): string
{
    if (!$banks) {
        return '';
    }
    $gid = 'bankGroup_' . preg_replace('/\W/', '', $method_select_id);
    $sid = $method_select_id === 'paymentMethod' ? 'bankAccountId' : $gid . '_sel';
    return '<div class="' . e($col) . ' d-none" id="' . $gid . '"><label class="' . e($label_class) . '" for="' . $sid . '">Bank / Wallet</label>'
        . bank_select($banks, 'bank_account_id', null, $sid) . '</div>'
        . '<script>(function(){var m=document.getElementById(' . json_encode($method_select_id) . '),g=document.getElementById(' . json_encode($gid) . ');'
        . 'if(!m||!g)return;function s(){var b=["bank_transfer","cheque","card","bank","1010","cash_to_bank","bank_to_cash"].indexOf(m.value)>=0;g.classList.toggle("d-none",!b);g.querySelector("select").disabled=!b;}'
        . 'm.addEventListener("change",s);s();})();</script>';
}

/** SQL predicate for liquid (cash & bank) accounts: 1000, 1010 and every 102x–109x bank / wallet. */
function liquid_account_sql(string $alias = 'a'): string
{
    return "({$alias}.account_code IN ('1000','1010') OR {$alias}.account_code REGEXP '^10[2-9][0-9]$')";
}

// ─────────────────────────────────────────────────────────────────────────────
// v14 Phase C — one liquid-account vocabulary for every money screen
//   picker value 'cash' → 1000 Cash · 'bank' → 1010 Main Bank · 'b:<id>' → that active 102x bank / wallet
// ─────────────────────────────────────────────────────────────────────────────

/** Account ids a company may move money in/out of: 1000, 1010 and every ACTIVE bank / wallet (never 1015). */
function liquid_whitelist(PDO $pdo, int $cid): array
{
    $acc = require_accounts($pdo, $cid, ['1000', '1010']);
    $ok  = [(int)$acc['1000'] => '1000', (int)$acc['1010'] => '1010'];
    if (bank_enabled($cid)) {
        foreach (bank_list($pdo, $cid) as $b) {
            $ok[(int)$b['account_id']] = (string)$b['account_code'];
        }
    }
    return $ok;
}

/** Resolve a picker value to ['account_id','code','bank_account_id','method','label']. Throws on anything else. */
function liquid_resolve(PDO $pdo, int $cid, string $sel): array
{
    $acc = require_accounts($pdo, $cid, ['1000', '1010']);
    if ($sel === '' || $sel === 'cash' || $sel === '1000') {
        return ['account_id' => (int)$acc['1000'], 'code' => '1000', 'bank_account_id' => null, 'method' => 'cash', 'label' => 'Cash'];
    }
    if ($sel === 'bank' || $sel === '1010') {
        return ['account_id' => (int)$acc['1010'], 'code' => '1010', 'bank_account_id' => null, 'method' => 'bank_transfer', 'label' => 'Main Bank (1010)'];
    }
    if (preg_match('/^b:(\d+)$/', $sel, $m)) {
        $b = bank_resolve($pdo, $cid, (int)$m[1]);
        if ($b) {
            return ['account_id' => (int)$b['account_id'], 'code' => (string)$b['account_code'], 'bank_account_id' => (int)$b['id'],
                    'method' => 'bank_transfer', 'label' => $b['bank_name'] . ' (' . $b['account_code'] . ')'];
        }
    }
    throw new RuntimeException('Choose Cash, Main Bank or an active bank / wallet account.');
}

/** <select> Cash / Main Bank / each active wallet. With bank_accounts OFF only Cash and Main Bank. */
function liquid_picker(PDO $pdo, int $cid, string $name, string $selected = 'cash', string $id = '', bool $cash = true): string
{
    $id = $id ?: preg_replace('/\W/', '', $name);
    $opts = [];
    if ($cash) { $opts['cash'] = 'Cash (1000)'; }
    $opts['bank'] = 'Main Bank Account (1010)';
    if (bank_enabled($cid)) {
        foreach (bank_list($pdo, $cid) as $b) {
            $opts['b:' . (int)$b['id']] = bank_label($b);
        }
    }
    $h = '<select name="' . e($name) . '" id="' . e($id) . '" class="form-select">';
    foreach ($opts as $v => $l) {
        $h .= '<option value="' . e($v) . '"' . ($v === $selected ? ' selected' : '') . '>' . e($l) . '</option>';
    }
    return $h . '</select>';
}

/** Picker value for an account id (to pre-select the original account). */
function liquid_value_for(PDO $pdo, int $cid, int $account_id): string
{
    $acc = require_accounts($pdo, $cid, ['1000', '1010']);
    if ($account_id === (int)$acc['1000']) return 'cash';
    if ($account_id === (int)$acc['1010']) return 'bank';
    $st = $pdo->prepare('SELECT id FROM bank_accounts WHERE company_id = ? AND account_id = ? LIMIT 1');
    $st->execute([$cid, $account_id]);
    $bid = $st->fetchColumn();
    return $bid ? 'b:' . (int)$bid : 'cash';
}

/**
 * v14 FIN-H3: the liquid account a counter (instant-paid) invoice was settled to — read from history,
 * so it is right even after the bank was switched off: payments.bank_account_id → its 102x account,
 * a bank method → 1010, otherwise the settlement voucher's account, otherwise Cash 1000.
 */
function invoice_settled_account(PDO $pdo, int $cid, int $invoice_id): int
{
    $acc = require_accounts($pdo, $cid, ['1000', '1010']);
    $p = $pdo->prepare("SELECT p.method, p.bank_account_id, b.account_id AS bank_acc
                          FROM payments p LEFT JOIN bank_accounts b ON b.id = p.bank_account_id AND b.company_id = p.company_id
                         WHERE p.company_id = ? AND p.invoice_id = ? AND p.status = 'active' ORDER BY p.id LIMIT 1");
    $p->execute([$cid, $invoice_id]);
    if ($r = $p->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($r['bank_acc'])) return (int)$r['bank_acc'];
        if (in_array($r['method'], ['bank_transfer', 'cheque', 'card'], true)) return (int)$acc['1010'];
        return (int)$acc['1000'];
    }
    $v = $pdo->prepare("SELECT account_id FROM cash_bank_vouchers WHERE company_id = ? AND invoice_id = ? AND voucher_type = 'receipt' ORDER BY id LIMIT 1");
    $v->execute([$cid, $invoice_id]);
    $a = $v->fetchColumn();
    return $a ? (int)$a : (int)$acc['1000'];
}

/**
 * v14 FIN-M9: move money between any two of the company's liquid accounts (Cash ↔ Bank, Bank ↔ Bank,
 * Wallet ↔ Wallet). One transaction: contra voucher + JE (Dr to / Cr from) + audit_logs.
 */
function bank_transfer(PDO $pdo, int $cid, int $uid, string $from_sel, string $to_sel, float $amount, string $date, string $notes = ''): int
{
    $amount = round($amount, 2);
    if (!is_finite($amount) || $amount <= 0) {
        throw new RuntimeException('Enter a transfer amount greater than 0.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        throw new RuntimeException('Invalid transfer date.');
    }
    $from = liquid_resolve($pdo, $cid, $from_sel);
    $to   = liquid_resolve($pdo, $cid, $to_sel);
    if ($from['account_id'] === $to['account_id']) {
        throw new RuntimeException('Choose two different accounts.');
    }
    $memo = 'Transfer ' . $from['label'] . ' → ' . $to['label'] . ($notes !== '' ? ' — ' . mb_substr($notes, 0, 150) : '');
    $pdo->prepare("INSERT INTO cash_bank_vouchers (company_id, voucher_date, voucher_type, account_id, contra_account_id, entity_type, amount, reference_no, memo, created_by, bank_account_id)
                   VALUES (?, ?, 'contra', ?, ?, 'none', ?, 'TRANSFER', ?, ?, ?)")
        ->execute([$cid, $date, $to['account_id'], $from['account_id'], $amount, $memo, $uid, $to['bank_account_id'] ?? $from['bank_account_id']]);
    $vid = (int)$pdo->lastInsertId();
    $je = postJournalEntry($pdo, $cid, $date, 'voucher', $vid, $memo, [
        ['account_id' => $to['account_id'], 'entity_type' => 'none', 'entity_id' => null, 'debit' => $amount, 'credit' => 0.0, 'memo' => 'Transfer in'],
        ['account_id' => $from['account_id'], 'entity_type' => 'none', 'entity_id' => null, 'debit' => 0.0, 'credit' => $amount, 'memo' => 'Transfer out'],
    ], $uid);
    $pdo->prepare('UPDATE cash_bank_vouchers SET journal_entry_id = ? WHERE id = ? AND company_id = ?')->execute([$je, $vid, $cid]);
    audit_event($pdo, $cid, $uid, 'bank_transfer', 'voucher', $vid, null,
        ['from' => $from['code'], 'to' => $to['code'], 'amount' => $amount, 'date' => $date, 'journal_id' => $je]);
    return $vid;
}
