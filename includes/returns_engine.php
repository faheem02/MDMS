<?php
/**
 * includes/returns_engine.php — Phase 5 (WF-01..WF-04) shared sales-return engine.
 *
 * One code path for manual returns (return_create.php), failed-delivery
 * auto-drafts (manifest_settlement.php) and posting (return_view.php).
 *
 * Tables touched by a POSTED return (Golden Rule):
 *   sales_returns / sales_return_items      — document
 *   invoice_items.returned_qty/_bonus_qty   — per-line return tracking (set at draft)
 *   stock_ledger + stock_levels             — return_in (sold + bonus units)
 *   journal_entries / journal_entry_lines   — 6100/2100 Dr, 1200|1000 + 1400 Cr, 1300 Dr / 5000 Cr
 *   customers.balance (via engine)          — subledger credit
 *   invoices.balance_due/credited_amount/status/delivery_status — document side
 */
declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/gate_pass_engine.php';   // v13.7 B1: gate-pass guard
require_once __DIR__ . '/accounting_engine.php';
require_once __DIR__ . '/module_gate.php';
require_once __DIR__ . '/settings_helpers.php';
require_once __DIR__ . '/bank_engine.php';

const MDMS_QTY_EPS = 0.0001;

/** Lock + load an invoice and enforce the WF-01/03 return eligibility rules. */
function sales_return_lock_invoice(PDO $pdo, int $cid, int $invoice_id, bool $failed_delivery): array
{
    $st = $pdo->prepare(
        'SELECT id, invoice_number, customer_id, warehouse_id, status, delivery_status,
                total_amount, tax_amount, wht_amount, amount_paid, credited_amount, balance_due
           FROM invoices WHERE id = ? AND company_id = ? FOR UPDATE'
    );
    $st->execute([$invoice_id, $cid]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inv) {
        throw new RuntimeException('Invoice not found or access denied.');
    }
    if ($inv['status'] === 'void' || $inv['delivery_status'] === 'cancelled') {
        throw new RuntimeException('Voided invoices cannot be returned.');
    }
    // v13.7 B1: goods on an open gate pass (issued / dispatched) are still in transit — no return until the
    // pass is delivered or cancelled. Invoice row is locked above; the pass is read in share mode (lock order).
    if (gate_pass_schema_ready($pdo) && ($gp = gate_pass_for_invoice($pdo, $cid, (int)$inv['id'], ['issued', 'dispatched'], true))) {
        throw new RuntimeException('Invoice is on gate pass ' . $gp['gp_number'] . ' (' . $gp['status'] . '). Mark the gate pass delivered or cancel it before posting a sales return.');
    }
    if (!$failed_delivery) {
        $delivered = in_array($inv['delivery_status'], ['delivered', 'partially_delivered'], true);
        // Counter (walk-in) sales and tenants without the fleet module hand goods over at invoicing.
        $handed_over = empty($inv['customer_id']) || !module_active('fleet');
        if (!$delivered && !$handed_over) {
            throw new RuntimeException('Goods on this invoice have not been delivered yet — returns are only allowed after delivery.');
        }
    }
    return $inv;
}

/**
 * Create a DRAFT sales return. $req = [invoice_item_id => qty]; null = all remaining (failed delivery).
 * Must run inside the caller's transaction. Returns the new sales_returns.id.
 */
function create_sales_return(PDO $pdo, int $cid, int $uid, int $invoice_id, ?array $req,
                             string $reason = '', ?int $manifest_item_id = null, bool $failed_delivery = false,
                             ?array $bonus_req = null): int
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('create_sales_return() must run inside a transaction.');
    }
    sales_return_lock_invoice($pdo, $cid, $invoice_id, $failed_delivery);

    $it = $pdo->prepare(
        'SELECT id, product_id, qty, bonus_qty, returned_qty, returned_bonus_qty, line_total
           FROM invoice_items WHERE invoice_id = ? ORDER BY id FOR UPDATE'
    );
    $it->execute([$invoice_id]);
    $lines = [];
    foreach ($it->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sold      = (float)$row['qty'];
        $remaining = round($sold - (float)$row['returned_qty'], 4);
        if ($req === null) {
            $qty = $remaining;
        } else {
            if (!array_key_exists((int)$row['id'], $req) && !array_key_exists((string)$row['id'], $req)) {
                continue;
            }
            $qty = round((float)($req[$row['id']] ?? 0), 4);
        }
        if ($qty <= MDMS_QTY_EPS || $row['product_id'] === null) {
            continue; // removed products cannot be restocked
        }
        if (!is_finite($qty) || $qty + (float)$row['returned_qty'] > $sold + MDMS_QTY_EPS) {
            throw new RuntimeException(sprintf(
                'Return qty %s for line #%d exceeds the remaining returnable qty %s (sold %s, already returned %s).',
                rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.'), $row['id'],
                rtrim(rtrim(number_format(max(0, $remaining), 4, '.', ''), '0'), '.'),
                $sold, (float)$row['returned_qty']
            ));
        }
        // v14 FIN-M10: free (bonus) units come back as WHOLE base units only — never 2.5 biscuits.
        //   full return of the line (or failed delivery) → everything still out;
        //   manual_bonus_qty ON  → the entered whole number (capped), default floor(pro-rata);
        //   manual_bonus_qty OFF → 0 on a partial return.
        $bonus_left = max(0.0, (float)$row['bonus_qty'] - (float)$row['returned_bonus_qty']);
        $line_done  = $qty + (float)$row['returned_qty'] >= $sold - MDMS_QTY_EPS;
        if ($req === null || $line_done) {
            $bonus = $bonus_left;
        } elseif (feature_flag($cid, 'manual_bonus_qty')) {
            $given = $bonus_req[(int)$row['id']] ?? null;
            $bonus = $given !== null
                ? (float)floor(max(0.0, (float)$given) + MDMS_QTY_EPS)
                : ($sold > 0 ? (float)floor((float)$row['bonus_qty'] * $qty / $sold + MDMS_QTY_EPS) : 0.0);
            $bonus = min($bonus, floor($bonus_left + MDMS_QTY_EPS));
        } else {
            $bonus = 0.0;
        }
        $lines[] = [
            'invoice_item_id' => (int)$row['id'],
            'product_id'      => (int)$row['product_id'],
            'qty'             => $qty,
            'bonus'           => $bonus,
            'amount'          => $sold > 0 ? round((float)$row['line_total'] * $qty / $sold, 4) : 0.0,
        ];
    }
    if (!$lines) {
        throw new RuntimeException($req === null
            ? 'Nothing left to return on this invoice.'
            : 'Please enter a return quantity greater than 0 for at least one item.');
    }

    $pdo->prepare(
        'INSERT INTO sales_returns (company_id, invoice_id, manifest_item_id, return_date, reason, total_amount, status, created_by)
         VALUES (?, ?, ?, CURDATE(), ?, 0, \'draft\', ?)'
    )->execute([$cid, $invoice_id, $manifest_item_id, $reason !== '' ? mb_substr($reason, 0, 255) : null, $uid]);
    $sr_id = (int)$pdo->lastInsertId();

    $ins = $pdo->prepare(
        'INSERT INTO sales_return_items (sales_return_id, invoice_item_id, product_id, qty, bonus_qty, amount)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $upd = $pdo->prepare(
        'UPDATE invoice_items SET returned_qty = returned_qty + ?, returned_bonus_qty = returned_bonus_qty + ?
          WHERE id = ? AND invoice_id = ?'
    );
    $total = 0.0;
    foreach ($lines as $l) {
        $ins->execute([$sr_id, $l['invoice_item_id'], $l['product_id'], $l['qty'], $l['bonus'], $l['amount']]);
        $upd->execute([$l['qty'], $l['bonus'], $l['invoice_item_id'], $invoice_id]);
        $total += $l['amount'];
    }
    $pdo->prepare('UPDATE sales_returns SET total_amount = ? WHERE id = ?')->execute([round($total, 2), $sr_id]);
    audit_event($pdo, $cid, $uid, 'sales_return_create', 'sales_return', $sr_id, null, ['invoice_id' => $invoice_id, 'total' => round($total, 2), 'lines' => $lines]); // v10 0.7
    return $sr_id;
}

/**
 * Post a DRAFT return (WF-04). Must run inside the caller's transaction.
 * Returns ['journal_id'=>int, 'credit'=>float, 'applied'=>float, 'refund'=>float].
 */
function post_sales_return(PDO $pdo, int $cid, int $uid, int $sr_id, array $opt = []): array
{
    // v14 FIN-H3 / FIN-M4: $opt['refund_from'] = liquid picker value ('cash' | 'bank' | 'b:<id>');
    //                       $opt['refund_mode'] = 'credit' (default, named) | 'refund' (pay the paid part back now)
    if (!$pdo->inTransaction()) {
        throw new LogicException('post_sales_return() must run inside a transaction.');
    }
    $hdr = $pdo->prepare('SELECT id, invoice_id, status FROM sales_returns WHERE id = ? AND company_id = ? FOR UPDATE');
    $hdr->execute([$sr_id, $cid]);
    $sr = $hdr->fetch(PDO::FETCH_ASSOC);
    if (!$sr) {
        throw new RuntimeException('Sales return not found.');
    }
    if ($sr['status'] !== 'draft') {
        throw new RuntimeException('This sales return has already been posted.');
    }
    // A failed-delivery draft may be posted while the invoice is still 'returned' (never delivered)
    $inv = sales_return_lock_invoice($pdo, $cid, (int)$sr['invoice_id'], true);
    $ref = 'SR-' . str_pad((string)$sr_id, 6, '0', STR_PAD_LEFT);

    $it = $pdo->prepare('SELECT product_id, qty, bonus_qty, amount FROM sales_return_items WHERE sales_return_id = ?');
    $it->execute([$sr_id]);
    $items = $it->fetchAll(PDO::FETCH_ASSOC);
    $gross = round(array_sum(array_map(fn($r) => (float)$r['amount'], $items)), 2);

    // v13.6 N-5: the invoice's own warehouse if still active, else the active default (both locked)
    $tw = sales_return_target_warehouse($pdo, $cid, (int)$inv['warehouse_id'], true);
    $wh = $tw['warehouse_id'];
    assert_tenant_warehouse($pdo, $cid, $wh);
    $pdo->prepare('UPDATE sales_returns SET received_warehouse_id = ? WHERE id = ? AND company_id = ?')->execute([$wh, $sr_id, $cid]);
    if ($tw['rerouted']) {
        audit_event($pdo, $cid, $uid, 'return_rerouted', 'sales_return', $sr_id,
            ['warehouse_id' => (int)$inv['warehouse_id'], 'warehouse' => $tw['original_name']],
            ['warehouse_id' => $wh, 'warehouse' => $tw['name'], 'cogs' => 'original sale cost']);
    }

    // 1. Stock — sold units AND bonus units come back (WF-03)
    $cogs_items = [];
    foreach ($items as $r) {
        $units = (float)$r['qty'] + (float)$r['bonus_qty'];
        if ($units <= MDMS_QTY_EPS || empty($r['product_id'])) {
            continue;
        }
        // v12 DB-02: restock at the ORIGINAL sale cost (what COGS relieved), blended back into avg_cost
        $oc = $pdo->prepare("SELECT SUM(qty_out * unit_cost) / NULLIF(SUM(qty_out), 0) FROM stock_ledger
                              WHERE company_id = ? AND ref_type = 'invoice' AND ref_id = ? AND product_id = ? AND type = 'sale_out'");
        $oc->execute([$cid, (int)$inv['id'], (int)$r['product_id']]);
        $orig = $oc->fetchColumn();
        $unit_cost = ($orig !== null && $orig !== false) ? round((float)$orig, 4) : product_base_unit_cost($pdo, $cid, (int)$r['product_id']);
        post_stock_movement($pdo, (int)$r['product_id'], $wh, 'return_in', $units, 0.0, 'sales_return', $sr_id,
            ['created_by' => $uid, 'unit_cost' => $unit_cost, 'notes' => 'Restock from ' . $ref]);
        $cogs_items[] = ['product_id' => (int)$r['product_id'], 'base_qty' => $units, 'unit_cost' => last_stock_movement_cost()];
    }

    // 2. GL — reverse revenue, output tax, WHT and COGS in the invoice's own proportions
    $is_walkin = empty($inv['customer_id']);
    $acc = require_accounts($pdo, $cid, ['1000', '1200', '1300', '1400', '2100', '5000', '6100']);
    $inv_total = (float)$inv['total_amount'];
    $tax  = $inv_total > 0 ? round($gross * (float)$inv['tax_amount'] / $inv_total, 2) : 0.0;
    $wht  = ($inv_total > 0 && !$is_walkin) ? round($gross * (float)$inv['wht_amount'] / $inv_total, 2) : 0.0;
    $net  = round($gross - $tax, 2);
    $credit = round($gross - $wht, 2);        // what the customer no longer owes / is refunded

    $lines = [];
    $refund_rows = [];
    if ($gross > 0) {
        $lines[] = ['account_id' => $acc['6100'], 'entity_type' => 'none', 'entity_id' => null,
                    'debit' => $net, 'credit' => 0.0, 'memo' => 'Sales return ' . $ref];
        if ($tax > 0) {
            $lines[] = ['account_id' => $acc['2100'], 'entity_type' => 'none', 'entity_id' => null,
                        'debit' => $tax, 'credit' => 0.0, 'memo' => 'Output tax reversal ' . $ref];
        }
        if ($is_walkin) {
            // v14 FIN-H3: refund from the exact account the counter sale was settled to (1000, 1010 or the
            // 102x wallet), unless the user picked another active liquid account.
            $rf = !empty($opt['refund_from']) ? liquid_resolve($pdo, $cid, (string)$opt['refund_from']) : null;
            $refund_acc = $rf ? (int)$rf['account_id'] : invoice_settled_account($pdo, $cid, (int)$inv['id']);
            $lines[] = ['account_id' => $refund_acc, 'entity_type' => 'none', 'entity_id' => null,
                        'debit' => 0.0, 'credit' => $credit, 'memo' => 'Refund (walk-in) ' . $ref];
            $refund_rows[] = [$refund_acc, $credit, null];
        } else {
            $lines[] = ['account_id' => $acc['1200'], 'entity_type' => 'customer', 'entity_id' => (int)$inv['customer_id'],
                        'debit' => 0.0, 'credit' => $credit, 'memo' => 'Customer credit ' . $ref];
        }
        if ($wht > 0) {
            $lines[] = ['account_id' => $acc['1400'], 'entity_type' => 'none', 'entity_id' => null,
                        'debit' => 0.0, 'credit' => $wht, 'memo' => 'WHT reversal ' . $ref];
        }
    }
    // v14 FIN-M4: a paid named sale — keep the paid part as customer credit (default) or refund it now
    $applied = 0.0;
    if (!$is_walkin && $credit > 0) {
        $applied = round(min($credit, max(0.0, (float)$inv['balance_due'])), 2);
    }
    $refunded = 0.0;
    if (!$is_walkin && ($opt['refund_mode'] ?? 'credit') === 'refund') {
        $refunded = round($credit - $applied, 2);
        if ($refunded > 0.004) {
            $rf = !empty($opt['refund_from']) ? liquid_resolve($pdo, $cid, (string)$opt['refund_from']) : null;
            $refund_acc = $rf ? (int)$rf['account_id'] : invoice_settled_account($pdo, $cid, (int)$inv['id']);
            $lines[] = ['account_id' => $acc['1200'], 'entity_type' => 'customer', 'entity_id' => (int)$inv['customer_id'],
                        'debit' => $refunded, 'credit' => 0.0, 'memo' => 'Refund paid to customer ' . $ref];
            $lines[] = ['account_id' => $refund_acc, 'entity_type' => 'none', 'entity_id' => null,
                        'debit' => 0.0, 'credit' => $refunded, 'memo' => 'Refund ' . $ref];
            $refund_rows[] = [$refund_acc, $refunded, (int)$inv['customer_id']];
        } else {
            $refunded = 0.0;
        }
    }
    [, $cogs_lines] = post_sale_cogs($pdo, $cid, $cogs_items, $acc, true);
    $lines = array_merge($lines, $cogs_lines);
    $lines = array_merge($lines, stock_adjust_lines($pdo, $cid));   // v14 FIN-H2: true-up if restocking negative stock

    $je_id = 0;
    if (count($lines) >= 2) {
        $je_id = postJournalEntry($pdo, $cid, date('Y-m-d'), 'sales_return', $sr_id,
            'Sales Return ' . $ref . ' — Invoice ' . $inv['invoice_number'], $lines, $uid);
    }

    // v14: every refund is a money-out voucher (register + cash book), linked to the invoice and bank
    foreach ($refund_rows as [$racc, $ramt, $rcust]) {
        $bk = $pdo->prepare('SELECT id FROM bank_accounts WHERE company_id = ? AND account_id = ? LIMIT 1');
        $bk->execute([$cid, $racc]);
        $rbank = $bk->fetchColumn();
        $pdo->prepare("INSERT INTO cash_bank_vouchers (company_id, voucher_date, voucher_type, account_id, entity_type, entity_id, amount,
                              reference_no, memo, created_by, journal_entry_id, bank_account_id, invoice_id)
                       VALUES (?, ?, 'payment', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$cid, date('Y-m-d'), $racc, $rcust ? 'customer' : 'none', $rcust, $ramt, $ref, 'Refund for ' . $ref . ' — Invoice ' . $inv['invoice_number'],
                       $uid, $je_id ?: null, $rbank ?: null, (int)$inv['id']]);
    }

    // 3. Document side — unpaid part reduces balance_due; paid part stays as customer credit (or was refunded)
    $new_bal      = round((float)$inv['balance_due'] - $applied, 2);
    $new_credited = round((float)$inv['credited_amount'] + $applied, 2);
    $new_status   = $inv['status'];
    if ($new_bal <= 0.0001) {
        $new_status = 'paid';
    } elseif ((float)$inv['amount_paid'] > 0 || $new_credited > 0) {
        $new_status = 'partial';
    }
    $open = $pdo->prepare(
        'SELECT COUNT(*) FROM invoice_items ii
          WHERE ii.invoice_id = ? AND ii.qty - COALESCE((
                SELECT SUM(sri.qty) FROM sales_return_items sri
                  JOIN sales_returns r ON r.id = sri.sales_return_id
                 WHERE sri.invoice_item_id = ii.id AND (r.status = \'posted\' OR r.id = ?)), 0) > 0.0001'
    );
    $open->execute([(int)$inv['id'], $sr_id]);
    $delivery = (int)$open->fetchColumn() === 0 ? 'returned' : $inv['delivery_status'];
    $pdo->prepare(
        'UPDATE invoices SET balance_due = ?, credited_amount = ?, status = ?, delivery_status = ?
          WHERE id = ? AND company_id = ?'
    )->execute([max(0.0, $new_bal), $new_credited, $new_status, $delivery, (int)$inv['id'], $cid]);

    $pdo->prepare('UPDATE sales_returns SET status = \'posted\', total_amount = ? WHERE id = ? AND company_id = ? AND status = \'draft\'')
        ->execute([$gross, $sr_id, $cid]);

    audit_event($pdo, $cid, $uid, 'sales_return_post', 'sales_return', $sr_id, ['status' => 'draft'],
        ['status' => 'posted', 'journal_id' => $je_id, 'credit' => $credit, 'applied' => $applied, 'refunded' => $refunded,
         'refund_accounts' => array_map(fn($r) => $r[0], $refund_rows)]); // v10 0.7 / v14
    return ['journal_id' => $je_id, 'credit' => $credit, 'applied' => $applied,
            'refund' => round($credit - $applied - $refunded, 2), 'refunded' => $refunded, 'walkin' => $is_walkin];
}

/**
 * v14 T1-M5: cancel a DRAFT sales return. Releases the quantities the draft reserved on the invoice
 * (invoice_items.returned_qty / returned_bonus_qty) so the invoice can be returned again or voided.
 * No stock or GL was touched by the draft, so nothing else moves. Must run inside the caller's transaction.
 */
function cancel_sales_return(PDO $pdo, int $cid, int $uid, int $sr_id): void
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('cancel_sales_return() must run inside a transaction.');
    }
    $h = $pdo->prepare('SELECT id, invoice_id, status, total_amount FROM sales_returns WHERE id = ? AND company_id = ? FOR UPDATE');
    $h->execute([$sr_id, $cid]);
    $sr = $h->fetch(PDO::FETCH_ASSOC);
    if (!$sr) {
        throw new RuntimeException('Sales return not found.');
    }
    if ($sr['status'] !== 'draft') {
        throw new RuntimeException('Only a draft return can be cancelled (this one is ' . $sr['status'] . ').');
    }
    $it = $pdo->prepare('SELECT invoice_item_id, qty, bonus_qty FROM sales_return_items WHERE sales_return_id = ?');
    $it->execute([$sr_id]);
    $rel = $pdo->prepare('UPDATE invoice_items SET returned_qty = GREATEST(0, returned_qty - ?), returned_bonus_qty = GREATEST(0, returned_bonus_qty - ?)
                           WHERE id = ? AND invoice_id = ?');
    $lines = $it->fetchAll(PDO::FETCH_ASSOC);
    foreach ($lines as $l) {
        $rel->execute([(float)$l['qty'], (float)$l['bonus_qty'], (int)$l['invoice_item_id'], (int)$sr['invoice_id']]);
    }
    $pdo->prepare("UPDATE sales_returns SET status = 'cancelled' WHERE id = ? AND company_id = ? AND status = 'draft'")->execute([$sr_id, $cid]);
    audit_event($pdo, $cid, $uid, 'sales_return_cancel', 'sales_return', $sr_id, ['status' => 'draft'], ['status' => 'cancelled', 'released' => $lines]);
}

/**
 * v13.6 N-5: where returned stock goes. The invoice's warehouse when it is still active; when it has been
 * archived (or is missing) the tenant's active DEFAULT warehouse. With $lock both rows are taken FOR UPDATE
 * (invoice warehouse first, then the default) so an archive / set-default cannot race the posting.
 * @return array{warehouse_id:int,name:string,rerouted:bool,original_name:string}
 */
function sales_return_target_warehouse(PDO $pdo, int $cid, int $inv_wh, bool $lock = false): array
{
    $fu = $lock ? ' FOR UPDATE' : '';
    $orig = null;
    if ($inv_wh > 0) {
        $st = $pdo->prepare('SELECT id, name, is_active FROM warehouses WHERE id = ? AND company_id = ?' . $fu);
        $st->execute([$inv_wh, $cid]);
        $orig = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($orig && (int)$orig['is_active'] === 1) {
            return ['warehouse_id' => (int)$orig['id'], 'name' => (string)$orig['name'], 'rerouted' => false, 'original_name' => (string)$orig['name']];
        }
    }
    $dw = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id = ? AND is_active = 1 AND is_default = 1 ORDER BY id ASC LIMIT 1' . $fu);
    $dw->execute([$cid]);
    $d = $dw->fetch(PDO::FETCH_ASSOC);
    if (!$d) {
        throw new RuntimeException('The invoice warehouse is archived and there is no active default warehouse. Set a default warehouse first.');
    }
    return ['warehouse_id' => (int)$d['id'], 'name' => (string)$d['name'], 'rerouted' => $inv_wh > 0,
            'original_name' => $orig ? (string)$orig['name'] : ''];
}
