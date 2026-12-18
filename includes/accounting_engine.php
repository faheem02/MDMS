<?php

/**
 * accounting_engine.php — single entry point for every General Ledger posting.
 *
 * Fix FIN-22 (defensive validation):
 *   - must run inside the caller's transaction (atomic with the business document)
 *   - at least two non-zero lines, no negative amounts, a line is debit XOR credit
 *   - every account must belong to the company and be active
 *   - AR (1200) / AP (2000) lines must carry a customer / supplier entity (fix FIN-04)
 *   - the entity must belong to the same company
 *   - debits must equal credits (|Dr - Cr| <= 0.001)
 *
 * The engine is the ONLY place that maintains the cached customers.balance /
 * suppliers.balance columns. Controllers must never update them directly
 * (fix FIN-01 / FIN-02).
 *
 * SIGN CONVENTION (used by the rebuild in database/remediation_v7.sql):
 *   customers.balance += debit  - credit   (positive = customer owes us)
 *   suppliers.balance += credit - debit    (positive = we owe the supplier)
 */

declare(strict_types=1);

/** v11 ACC-03: thrown when a posting date falls inside a closed (locked) period. */
class PeriodLockedException extends RuntimeException {}

/** Locked-through date for a company (Y-m-d) or null when the books are open. */
function books_locked_until(PDO $pdo, int $company_id): ?string
{
    try {
        $st = $pdo->prepare('SELECT books_locked_until FROM companies WHERE id = ?');
        $st->execute([$company_id]);
        $d = $st->fetchColumn();
        return $d ? (string)$d : null;
    } catch (PDOException $e) {
        return null; // pre-v11 schema
    }
}

/** Throw PeriodLockedException if $date <= books_locked_until. */
function assert_period_open(PDO $pdo, int $company_id, string $date): void
{
    // LAW 2: with day_close_lock switched OFF the stored lock is dormant (never traps postings)
    if (!function_exists('feature_flag')) {
        require_once __DIR__ . '/settings_helpers.php';
    }
    if (function_exists('feature_flag') && !feature_flag($company_id, 'day_close_lock')) {
        return;
    }
    $lock = books_locked_until($pdo, $company_id);
    if ($lock !== null && $date <= $lock) {
        throw new PeriodLockedException('Books are closed through ' . strtoupper(date('d-M-Y', strtotime($lock)))
            . '. Reopen the period or select a later date.');
    }
}

/** v14 FIN-M3: refuse business dates after today (Asia/Karachi), with a friendly message. */
function assert_not_future(string $date): void
{
    if ($date > date('Y-m-d')) {
        throw new RuntimeException('The date ' . date('d-M-Y', strtotime($date)) . ' is in the future. Banam Khata records transactions up to today only.');
    }
}

function postJournalEntry(PDO $pdo, int $company_id, string $date, string $ref_type, int $ref_id, string $memo, array $lines, int $user_id): int {
    if (!$pdo->inTransaction()) {
        throw new Exception('postJournalEntry must be called inside a database transaction.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
        throw new Exception('Journal entry date is invalid.');
    }
    // v14 FIN-M3: no future-dated postings (cash book, dashboard and P&L would silently miss them)
    assert_not_future($date);
    // v11 ACC-03: engine-level period lock (Day Close). Every posting path goes through here.
    assert_period_open($pdo, $company_id, $date);

    // Normalise + drop zero lines
    $clean = [];
    foreach ($lines as $line) {
        $debit  = round((float)($line['debit']  ?? 0), 4);
        $credit = round((float)($line['credit'] ?? 0), 4);
        if ($debit < 0 || $credit < 0) {
            throw new Exception('Journal lines cannot contain negative amounts.');
        }
        if ($debit > 0 && $credit > 0) {
            throw new Exception('A journal line cannot be both a debit and a credit.');
        }
        if ($debit == 0.0 && $credit == 0.0) {
            continue;
        }
        $entity_type = $line['entity_type'] ?? 'none';
        if (!in_array($entity_type, ['customer', 'supplier', 'none'], true)) {
            throw new Exception('Invalid journal entity type.');
        }
        $entity_id = !empty($line['entity_id']) ? (int)$line['entity_id'] : null;
        if ($entity_type === 'none') {
            $entity_id = null;
        } elseif ($entity_id === null) {
            throw new Exception("A {$entity_type} journal line requires an entity id.");
        }
        $clean[] = [
            'account_id'  => (int)($line['account_id'] ?? 0),
            'entity_type' => $entity_type,
            'entity_id'   => $entity_id,
            'debit'       => $debit,
            'credit'      => $credit,
            'memo'        => (string)($line['memo'] ?? ''),
        ];
    }

    if (count($clean) < 2) {
        throw new Exception('A journal entry needs at least two non-zero lines.');
    }

    $total_debits = 0.0;
    $total_credits = 0.0;
    foreach ($clean as $l) {
        $total_debits  += $l['debit'];
        $total_credits += $l['credit'];
    }
    if (abs($total_debits - $total_credits) > 0.001) {
        throw new Exception(sprintf('Journal entry does not balance (Dr %.2f / Cr %.2f).', $total_debits, $total_credits));
    }

    // Account ownership + control-account entity rule
    $accIds = array_values(array_unique(array_column($clean, 'account_id')));
    $ph = implode(',', array_fill(0, count($accIds), '?'));
    $accStmt = $pdo->prepare("SELECT id, account_code FROM chart_of_accounts WHERE company_id = ? AND is_active = 1 AND id IN ($ph)");
    $accStmt->execute(array_merge([$company_id], $accIds));
    $accMap = $accStmt->fetchAll(PDO::FETCH_KEY_PAIR);
    $custChk = $pdo->prepare('SELECT 1 FROM customers WHERE id = ? AND company_id = ?');
    $suppChk = $pdo->prepare('SELECT 1 FROM suppliers WHERE id = ? AND company_id = ?');
    foreach ($clean as $l) {
        if (!isset($accMap[$l['account_id']])) {
            throw new Exception('Journal line references an account that does not belong to this company or is inactive.');
        }
        $code = (string)$accMap[$l['account_id']];
        if ($code === '1200' && $l['entity_type'] !== 'customer') {
            throw new Exception('Accounts Receivable lines must be tagged to a customer.');
        }
        if ($code === '2000' && $l['entity_type'] !== 'supplier') {
            throw new Exception('Accounts Payable lines must be tagged to a supplier.');
        }
        if ($l['entity_type'] === 'customer') {
            $custChk->execute([$l['entity_id'], $company_id]);
            if (!$custChk->fetchColumn()) throw new Exception('Journal line customer does not belong to this company.');
        } elseif ($l['entity_type'] === 'supplier') {
            $suppChk->execute([$l['entity_id'], $company_id]);
            if (!$suppChk->fetchColumn()) throw new Exception('Journal line supplier does not belong to this company.');
        }
    }

    $jeStmt = $pdo->prepare("
        INSERT INTO journal_entries (company_id, entry_date, reference_type, reference_id, memo, created_by)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $jeStmt->execute([$company_id, $date, $ref_type, $ref_id, $memo, $user_id]);
    $je_id = (int)$pdo->lastInsertId();

    $jelStmt = $pdo->prepare("
        INSERT INTO journal_entry_lines (journal_entry_id, company_id, account_id, entity_type, entity_id, debit, credit, memo)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $updCustomerStmt = $pdo->prepare("UPDATE customers SET balance = balance + (? - ?) WHERE id = ? AND company_id = ?");
    $updSupplierStmt = $pdo->prepare("UPDATE suppliers SET balance = balance + (? - ?) WHERE id = ? AND company_id = ?");

    foreach ($clean as $l) {
        $jelStmt->execute([$je_id, $company_id, $l['account_id'], $l['entity_type'], $l['entity_id'], $l['debit'], $l['credit'], $l['memo']]);
        if ($l['entity_type'] === 'customer') {
            $updCustomerStmt->execute([$l['debit'], $l['credit'], $l['entity_id'], $company_id]);
        } elseif ($l['entity_type'] === 'supplier') {
            $updSupplierStmt->execute([$l['credit'], $l['debit'], $l['entity_id'], $company_id]);
        }
    }

    return $je_id;
}

/**
 * Resolve a set of account codes to ids for a company; throws when any is missing.
 * @return array<string,int> code => id
 */
function require_accounts(PDO $pdo, int $company_id, array $codes): array
{
    $ph = implode(',', array_fill(0, count($codes), '?'));
    $st = $pdo->prepare("SELECT account_code, id FROM chart_of_accounts WHERE company_id = ? AND is_active = 1 AND account_code IN ($ph)");
    $st->execute(array_merge([$company_id], array_map('strval', $codes)));
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $code => $id) {
        $map[(string)$code] = (int)$id;
    }
    $missing = array_diff(array_map('strval', $codes), array_keys($map));
    if ($missing) {
        throw new Exception('Accounting setup incomplete: missing account(s) ' . implode(', ', $missing) . ' in the Chart of Accounts.');
    }
    return $map;
}

/**
 * Weighted/catalog base-unit cost of a product (used for COGS on every sales path — fix FIN-05).
 */
function product_base_unit_cost(PDO $pdo, int $company_id, int $product_id): float
{
    // v12 DB-02: moving average (per base unit) is the costing source of truth;
    // cost_price is only a purchase-price hint and the fallback before any costed receipt.
    try {
        $st = $pdo->prepare('SELECT cost_price, price_basis, avg_cost FROM products WHERE id = ? AND company_id = ?');
        $st->execute([$product_id, $company_id]);
    } catch (PDOException $e) { // pre-v12 schema
        $st = $pdo->prepare('SELECT cost_price, price_basis, 0 AS avg_cost FROM products WHERE id = ? AND company_id = ?');
        $st->execute([$product_id, $company_id]);
    }
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) {
        return 0.0;
    }
    if ((float)$p['avg_cost'] > 0) {
        return (float)$p['avg_cost'];
    }
    // v14 FIN-L4: once a product has costed stock history, an average of 0 is a real zero cost
    // (free stock); the catalogue cost_price is only the fallback before any costed receipt.
    try {
        $h = $pdo->prepare('SELECT 1 FROM stock_ledger WHERE company_id = ? AND product_id = ? AND qty_in > 0 AND unit_cost IS NOT NULL LIMIT 1');
        $h->execute([$company_id, $product_id]);
        if ($h->fetchColumn()) {
            return 0.0;
        }
    } catch (PDOException $e) { /* pre-v12 schema */ }
    $cost = (float)$p['cost_price'];
    if (($p['price_basis'] ?? 'base') === 'packaging') {
        $cv = $pdo->prepare('SELECT MAX(factor) FROM product_uom_conversions WHERE product_id = ? AND company_id = ?');
        $cv->execute([$product_id, $company_id]);
        $f = (float)$cv->fetchColumn();
        if ($f > 1) {
            $cost = $cost / $f;
        }
    }
    return $cost;
}

/**
 * Fix FIN-05: shared COGS posting. Returns the two GL lines (Dr 5000 / Cr 1300)
 * for a set of base-unit quantities sold, valued at product_base_unit_cost().
 * Every sales path (direct invoice, SO conversion) calls this so margins are
 * computed identically; returns/voids reverse it with $reverse = true.
 *
 * @param array<int,array{product_id:int,base_qty:float}> $items
 * @param array<string,int> $accounts must contain '5000' and '1300'
 * @return array{0:float,1:array<int,array>} [total cost, je lines]
 */
function post_sale_cogs(PDO $pdo, int $company_id, array $items, array $accounts, bool $reverse = false): array
{
    $total = 0.0;
    foreach ($items as $it) {
        $qty = (float)$it['base_qty'];
        if ($qty <= 0 || empty($it['product_id'])) {
            continue;
        }
        // v12: callers pass the exact cost post_stock_movement() stamped (ledger == GL)
        $uc = isset($it['unit_cost']) ? (float)$it['unit_cost'] : product_base_unit_cost($pdo, $company_id, (int)$it['product_id']);
        $total += round($qty * round($uc, 4), 4);   // v13 T1-07: same 4-dp value the stock ledger holds
    }
    $total = round($total, 4);
    if ($total <= 0) {
        return [0.0, []];
    }
    $cogs = ['account_id' => $accounts['5000'], 'entity_type' => 'none', 'entity_id' => null, 'memo' => $reverse ? 'COGS reversal' : 'Cost of Goods Sold'];
    $inv  = ['account_id' => $accounts['1300'], 'entity_type' => 'none', 'entity_id' => null, 'memo' => $reverse ? 'Inventory restored' : 'Inventory relieved'];
    if ($reverse) {
        $cogs += ['debit' => 0.0, 'credit' => $total];
        $inv  += ['debit' => $total, 'credit' => 0.0];
    } else {
        $cogs += ['debit' => $total, 'credit' => 0.0];
        $inv  += ['debit' => 0.0, 'credit' => $total];
    }
    return [$total, [$cogs, $inv]];
}

/**
 * Fix FIN-06: push any rounding difference onto one line so Dr == Cr exactly.
 * $plugIndex is the index of the line that absorbs the difference.
 */
function inventory_rounding_lines(PDO $pdo, int $company_id, float $gl_1300, float $ledger_value): array
{
    // v13 T1-07: document totals are 2-dp, stock ledger costs are 4-dp per unit. Post the sub-cent
    // difference so GL 1300 equals the ledger value exactly.
    // v14 FIN-L3: contra is 5110 Inventory Rounding (never 5100 Shrinkage & Loss).
    $diff = round($ledger_value - $gl_1300, 4);
    if (abs($diff) < 0.00005) {
        return [];
    }
    $acc = require_accounts($pdo, $company_id, ['1300', '5110']);
    $a = abs($diff);
    return [
        ['account_id' => $acc['1300'], 'entity_type' => 'none', 'entity_id' => null, 'debit' => $diff > 0 ? $a : 0.0, 'credit' => $diff > 0 ? 0.0 : $a, 'memo' => 'Inventory cost rounding'],
        ['account_id' => $acc['5110'], 'entity_type' => 'none', 'entity_id' => null, 'debit' => $diff > 0 ? 0.0 : $a, 'credit' => $diff > 0 ? $a : 0.0, 'memo' => 'Inventory cost rounding'],
    ];
}

/**
 * v14 FIN-H1 / FIN-H2 / FIN-L1: drain the inventory adjustments queued by post_stock_movement()
 * (zero-qty sweep → 5110, purchase-price variance / negative-stock true-up → 5000) and return the
 * balanced GL lines (1300 vs contra). Every caller appends these to the JE of the same document,
 * inside the same transaction, so GL 1300 == stock-ledger value to 0.0000.
 */
function stock_adjust_lines(PDO $pdo, int $company_id): array
{
    $q = $GLOBALS['__mdms_inv_adjust'] ?? [];
    $GLOBALS['__mdms_inv_adjust'] = [];
    $by = [];
    foreach ($q as $a) {
        $k = $a['contra'] . '|' . $a['memo'];
        $by[$k] = ['contra' => $a['contra'], 'memo' => $a['memo'], 'amount' => round(($by[$k]['amount'] ?? 0.0) + (float)$a['amount'], 4)];
    }
    $lines = [];
    foreach ($by as $b) {
        $amt = $b['amount'];
        if (abs($amt) < 0.00005) continue;
        $acc = require_accounts($pdo, $company_id, ['1300', $b['contra']]);
        $a = abs($amt);
        $lines[] = ['account_id' => $acc['1300'], 'entity_type' => 'none', 'entity_id' => null, 'debit' => $amt > 0 ? $a : 0.0, 'credit' => $amt > 0 ? 0.0 : $a, 'memo' => $b['memo']];
        $lines[] = ['account_id' => $acc[$b['contra']], 'entity_type' => 'none', 'entity_id' => null, 'debit' => $amt > 0 ? 0.0 : $a, 'credit' => $amt > 0 ? $a : 0.0, 'memo' => $b['memo']];
    }
    return $lines;
}

/** v14: true when post_stock_movement() queued adjustments that are not yet posted. */
function stock_adjust_pending(): bool
{
    return !empty($GLOBALS['__mdms_inv_adjust']);
}

function je_penny_plug(array $lines, int $plugIndex): array
{
    $dr = 0.0; $cr = 0.0;
    foreach ($lines as $l) { $dr += (float)($l['debit'] ?? 0); $cr += (float)($l['credit'] ?? 0); }
    $diff = round($dr - $cr, 2);
    if (abs($diff) >= 0.005 && isset($lines[$plugIndex])) {
        if ((float)($lines[$plugIndex]['credit'] ?? 0) > 0) {
            $lines[$plugIndex]['credit'] = round((float)$lines[$plugIndex]['credit'] + $diff, 2);
        } else {
            $lines[$plugIndex]['debit'] = round((float)$lines[$plugIndex]['debit'] - $diff, 2);
        }
    }
    return $lines;
}

/** Cash (1000) or Bank (1010) for a payment method. */
function liquid_account_code(string $method): string
{
    return in_array($method, ['bank_transfer', 'cheque', 'card'], true) ? '1010' : '1000';
}

/**
 * Fix FIN-12: post an opening-balance movement for a customer or supplier.
 *   customer, +delta : Dr 1200 (customer) / Cr 3100 Opening Balance Equity
 *   supplier, +delta : Dr 3100            / Cr 2000 (supplier)
 * Negative deltas reverse the sides. The engine updates the cached balance.
 */
function post_opening_balance(PDO $pdo, int $company_id, string $party, int $party_id, float $delta, int $user_id, string $date = ''): ?int
{
    $delta = round($delta, 2);
    if (abs($delta) < 0.005) {
        return null;
    }
    if (!in_array($party, ['customer', 'supplier'], true)) {
        throw new Exception('Invalid opening balance party.');
    }
    $code = $party === 'customer' ? '1200' : '2000';
    $acc  = require_accounts($pdo, $company_id, [$code, '3100']);
    $amt  = abs($delta);
    // "Party side" is debited for a customer increase and credited for a supplier increase
    $partyDebit = ($party === 'customer') === ($delta > 0);
    $lines = [
        ['account_id' => $acc[$code], 'entity_type' => $party, 'entity_id' => $party_id,
         'debit' => $partyDebit ? $amt : 0.0, 'credit' => $partyDebit ? 0.0 : $amt, 'memo' => 'Opening balance'],
        ['account_id' => $acc['3100'], 'entity_type' => 'none', 'entity_id' => null,
         'debit' => $partyDebit ? 0.0 : $amt, 'credit' => $partyDebit ? $amt : 0.0, 'memo' => 'Opening Balance Equity'],
    ];
    return postJournalEntry($pdo, $company_id, $date !== '' ? $date : date('Y-m-d'), 'opening_balance', $party_id,
        ucfirst($party) . " #{$party_id} opening balance", $lines, $user_id);
}

/**
 * Fix FIN-19: value a set of stock in/out movements at cost and post the GL side.
 *   net gain  : Dr 1300 Inventory / Cr $contra
 *   net loss  : Dr $contra        / Cr 1300 Inventory
 * $contra is 5100 (shrinkage / count variance) or 3100 (opening stock).
 * @param array<int,array{product_id:int,qty_in:float,qty_out:float}> $moves
 */
function post_inventory_valuation(PDO $pdo, int $company_id, array $moves, string $ref_type, int $ref_id, string $memo, int $user_id, string $contra = '5100', string $date = ''): ?int
{
    $value = 0.0;
    foreach ($moves as $m) {
        $net = (float)($m['qty_in'] ?? 0) - (float)($m['qty_out'] ?? 0);
        if (abs($net) < 0.00001) continue;
        $value += round($net * round(isset($m['unit_cost']) ? (float)$m['unit_cost'] : product_base_unit_cost($pdo, $company_id, (int)$m['product_id']), 4), 4);
    }
    $value = round($value, 4);   // v13 T1-07: 4-dp, equal to the stock-ledger value
    $extra = stock_adjust_lines($pdo, $company_id);   // v14: sweep / true-up of these same moves
    if (abs($value) < 0.00005 && !$extra) {
        return null;   // zero-cost items: nothing to value
    }
    $lines = [];
    if (abs($value) >= 0.00005) {
        $acc = require_accounts($pdo, $company_id, ['1300', $contra]);
        $amt = abs($value);
        $gain = $value > 0;
        $lines[] = ['account_id' => $acc['1300'], 'entity_type' => 'none', 'entity_id' => null,
                    'debit' => $gain ? $amt : 0.0, 'credit' => $gain ? 0.0 : $amt, 'memo' => 'Inventory valuation'];
        $lines[] = ['account_id' => $acc[$contra], 'entity_type' => 'none', 'entity_id' => null,
                    'debit' => $gain ? 0.0 : $amt, 'credit' => $gain ? $amt : 0.0, 'memo' => $memo];
    }
    return postJournalEntry($pdo, $company_id, $date !== '' ? $date : date('Y-m-d'), $ref_type, $ref_id, $memo, array_merge($lines, $extra), $user_id);
}
