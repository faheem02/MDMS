<?php
/**
 * includes/invoice_void_helper.php — Transaction-safe invoice voiding, draft deletion,
 * and Void & Re-issue eligibility guards.
 *
 * All functions requiring DB mutations MUST run inside the caller's active PDO transaction.
 */
declare(strict_types=1);

require_once __DIR__ . '/accounting_engine.php';
require_once __DIR__ . '/gate_pass_engine.php';   // v13.7 B1: gate-pass guards

/**
 * Determine whether an invoice can be edited via atomic "Void & Re-issue".
 * Checks permissions, feature flags, delivery status, payments, returns, manifests, and SO linkage.
 *
 * @return array{ok:bool, reason:?string}
 */
function invoice_reissue_eligibility(PDO $pdo, int $cid, array $inv): array
{
    if (!user_can('invoices.void') || !user_can('invoices.create') || !can_access('sales.invoice_new')) {
        return ['ok' => false, 'reason' => 'You lack permission or Direct Invoicing is disabled for Void & Re-issue.'];
    }
    $id = (int)($inv['id'] ?? 0);
    if ($id <= 0) {
        return ['ok' => false, 'reason' => 'Invalid invoice.'];
    }
    if (($inv['status'] ?? '') === 'void') {
        return ['ok' => false, 'reason' => 'Voided invoices cannot be edited.'];
    }
    if (($inv['status'] ?? '') === 'draft') {
        return ['ok' => false, 'reason' => 'Draft invoices do not need Void & Re-issue.'];
    }
    if (!empty($inv['sales_order_id'])) {
        return ['ok' => false, 'reason' => 'Sales Order-linked invoices cannot be re-issued directly. Void the invoice first to release the Sales Order.'];
    }

    $voidable_ds = module_active('fleet') ? ['pending_delivery'] : ['pending_delivery', 'delivered'];
    if (!in_array((string)($inv['delivery_status'] ?? ''), $voidable_ds, true)) {
        return ['ok' => false, 'reason' => 'Invoice is ' . str_replace('_', ' ', (string)($inv['delivery_status'] ?? 'dispatched')) . ' and can no longer be edited or voided.'];
    }

    $onMan = $pdo->prepare('SELECT COUNT(*) FROM manifest_items WHERE invoice_id = ?');
    $onMan->execute([$id]);
    if ((int)$onMan->fetchColumn() > 0) {
        return ['ok' => false, 'reason' => 'Invoice is on a delivery manifest and cannot be edited or voided.'];
    }

    // v13.7 B1: an invoice on a live gate pass cannot be edited or voided
    if (gate_pass_schema_ready($pdo) && ($gp = gate_pass_for_invoice($pdo, $cid, $id))) {
        return ['ok' => false, 'reason' => gate_pass_void_message($gp)];
    }

    $ret = $pdo->prepare("SELECT COUNT(*) FROM sales_returns WHERE invoice_id = ? AND company_id = ? AND status IN ('draft', 'posted')");
    $ret->execute([$id, $cid]);
    if ((int)$ret->fetchColumn() > 0) {
        return ['ok' => false, 'reason' => 'Invoice has active sales returns and cannot be edited or voided.'];
    }

    $instant_paid = in_array((string)($inv['payment_mode'] ?? ''), ['cash', 'bank'], true);
    if (!empty($inv['customer_id']) && !$instant_paid && (float)($inv['amount_paid'] ?? 0) > 0.0001) {
        return ['ok' => false, 'reason' => 'Invoice has customer payments recorded. Reverse the payments first before editing/voiding.'];
    }

    // Block Re-issue if invoice carries historical tax/discount/bonus while the corresponding UI flag is OFF
    if (((float)($inv['tax_amount'] ?? 0) > 0.0001 || (float)($inv['wht_amount'] ?? 0) > 0.0001) && !tax_ui_enabled($cid)) {
        return ['ok' => false, 'reason' => 'This invoice has Tax / WHT amounts, but Tax Calculation Columns are currently disabled.'];
    }
    if ((float)($inv['discount_amount'] ?? 0) > 0.0001 && !discount_ui_enabled($cid)) {
        return ['ok' => false, 'reason' => 'This invoice has Discount amounts, but Discount Columns are currently disabled.'];
    }
    $bStmt = $pdo->prepare('SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ? AND bonus_qty > 0');
    $bStmt->execute([$id]);
    if ((int)$bStmt->fetchColumn() > 0 && empty(feature_flag($cid, 'manual_bonus_qty'))) {
        return ['ok' => false, 'reason' => 'This invoice has Bonus quantities, but Manual Bonus Qty is currently disabled.'];
    }

    return ['ok' => true, 'reason' => null];
}

/**
 * Reverse sales_order_items.invoiced_qty / invoiced_bonus_qty for a voided invoice
 * and recompute the sales order status. Caller must hold an active transaction.
 */
function void_release_sales_order(PDO $pdo, int $cid, int $so_id, int $invoice_id): ?array
{
    $so = $pdo->prepare('SELECT id, status FROM sales_orders WHERE id = ? AND company_id = ? FOR UPDATE');
    $so->execute([$so_id, $cid]);
    $soRow = $so->fetch(PDO::FETCH_ASSOC);
    if (!$soRow || $soRow['status'] === 'cancelled') {
        return null;
    }
    $soi = $pdo->prepare('SELECT id, product_id, invoiced_qty, invoiced_bonus_qty FROM sales_order_items WHERE sales_order_id = ? ORDER BY id FOR UPDATE');
    $soi->execute([$so_id]);
    $soLines = $soi->fetchAll(PDO::FETCH_ASSOC);
    $upd = $pdo->prepare('UPDATE sales_order_items SET invoiced_qty = GREATEST(invoiced_qty - ?, 0), invoiced_bonus_qty = GREATEST(invoiced_bonus_qty - ?, 0) WHERE id = ? AND sales_order_id = ?');
    $ii = $pdo->prepare('SELECT sales_order_item_id, product_id, qty, bonus_qty FROM invoice_items WHERE invoice_id = ?');
    $ii->execute([$invoice_id]);
    foreach ($ii->fetchAll(PDO::FETCH_ASSOC) as $line) {
        $q = (float)$line['qty'];
        $b = (float)$line['bonus_qty'];
        foreach ($soLines as &$sl) {
            $match = $line['sales_order_item_id'] !== null
                ? (int)$sl['id'] === (int)$line['sales_order_item_id']
                : (int)$sl['product_id'] === (int)$line['product_id'] && (float)$sl['invoiced_qty'] > 0;
            if (!$match || ($q <= 0 && $b <= 0)) {
                continue;
            }
            $dq = min($q, (float)$sl['invoiced_qty']);
            $db = min($b, (float)$sl['invoiced_bonus_qty']);
            $upd->execute([$dq, $db, (int)$sl['id'], $so_id]);
            $sl['invoiced_qty'] -= $dq;
            $sl['invoiced_bonus_qty'] -= $db;
            $q -= $dq;
            $b -= $db;
        }
        unset($sl);
    }
    $st = $pdo->prepare('SELECT COALESCE(SUM(invoiced_qty), 0) inv, SUM(qty - invoiced_qty > 0.0001) open FROM sales_order_items WHERE sales_order_id = ?');
    $st->execute([$so_id]);
    $agg = $st->fetch(PDO::FETCH_ASSOC);
    $new = (float)$agg['inv'] <= 0.0001 ? 'confirmed' : ((int)$agg['open'] > 0 ? 'partially_invoiced' : 'fulfilled');
    $pdo->prepare('UPDATE sales_orders SET status = ? WHERE id = ? AND company_id = ?')->execute([$new, $so_id, $cid]);
    return [$soRow['status'], $new];
}

/**
 * Atomically void a posted invoice inside the caller's active PDO transaction.
 * Enforces every guard under FOR UPDATE lock and posts all compensating GL/stock entries
 * dated today (keeping any closed historical period untouched per ACCA rules).
 *
 * @return array{invoice_number:string, ledger_restored:float}
 */
function void_invoice_in_tx(PDO $pdo, int $cid, int $uid, int $invoice_id, array $opts = []): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('void_invoice_in_tx() must be called inside an active database transaction.');
    }

    $bk = booker_scope_sql('i', $cid);
    $invStmt = $pdo->prepare(
        'SELECT i.id, i.invoice_number, i.invoice_date, i.warehouse_id, i.total_amount, i.discount_amount,
                i.tax_amount, i.wht_amount, i.customer_id, i.amount_paid, i.delivery_status,
                i.sales_order_id, i.status, i.payment_mode
           FROM invoices i
          WHERE i.id = ? AND i.company_id = ?' . $bk['sql'] . '
          LIMIT 1
          FOR UPDATE'
    );
    $invStmt->execute(array_merge([$invoice_id, $cid], $bk['params']));
    $row = $invStmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        throw new RuntimeException('Invoice not found or access denied.');
    }
    if ($row['status'] === 'void') {
        throw new RuntimeException('Invoice is already voided.');
    }
    if ($row['status'] === 'draft') {
        throw new RuntimeException('Draft invoices should be deleted, not voided.');
    }

    $voidable_ds = module_active('fleet') ? ['pending_delivery'] : ['pending_delivery', 'delivered'];
    if (!in_array((string)$row['delivery_status'], $voidable_ds, true)) {
        throw new RuntimeException('Invoice is ' . str_replace('_', ' ', (string)$row['delivery_status']) . ' — it can no longer be voided. Use a Sales Return instead.');
    }

    $onMan = $pdo->prepare('SELECT COUNT(*) FROM manifest_items WHERE invoice_id = ?');
    $onMan->execute([$invoice_id]);
    if ((int)$onMan->fetchColumn() > 0) {
        throw new RuntimeException('Invoice is on a delivery manifest and cannot be voided.');
    }
    // v13.7 B1: invoice row is locked above (lock order invoices → gate_passes); read the pass in share mode
    if (gate_pass_schema_ready($pdo) && ($gp = gate_pass_for_invoice($pdo, $cid, $invoice_id, GP_LIVE_STATUSES, true))) {
        throw new RuntimeException(gate_pass_void_message($gp));
    }

    $ret = $pdo->prepare("SELECT COUNT(*) FROM sales_returns WHERE invoice_id = ? AND company_id = ? AND status IN ('draft', 'posted')");
    $ret->execute([$invoice_id, $cid]);
    if ((int)$ret->fetchColumn() > 0) {
        throw new RuntimeException('Invoice has sales returns recorded against it and cannot be voided.');
    }

    $instant_paid = in_array((string)($row['payment_mode'] ?? ''), ['cash', 'bank'], true);
    if ((float)($row['amount_paid'] ?? 0) > 0.0001 && !empty($row['customer_id']) && !$instant_paid) {
        throw new RuntimeException('This invoice has payments. Reverse them first (Reverse button under Payment History), then void it.');
    }

    if (!empty($opts['for_reissue'])) {
        $elig = invoice_reissue_eligibility($pdo, $cid, $row);
        if (!$elig['ok']) {
            throw new RuntimeException((string)$elig['reason']);
        }
    }

    // Mark void + terminal delivery state so no manifest/return flow can pick it up again
    $pdo->prepare('UPDATE invoices SET status = "void", balance_due = 0, delivery_status = "cancelled" WHERE id = ? AND company_id = ?')
        ->execute([$invoice_id, $cid]);

    // Reverse upfront settlement voucher if instant cash/bank invoice for a named customer
    $settle_rev_je = null;
    if ($instant_paid && !empty($row['customer_id'])) {
        $sv = $pdo->prepare(
            "SELECT v.id, je.id AS je_id
               FROM cash_bank_vouchers v
               JOIN journal_entries je ON je.company_id = v.company_id AND je.reference_type = 'voucher' AND je.reference_id = v.id
              WHERE v.company_id = ? AND v.voucher_type = 'receipt' AND v.entity_type = 'customer' AND v.entity_id = ?
                AND (v.invoice_id = ? OR (v.invoice_id IS NULL AND v.reference_no = ?))
              FOR UPDATE"
        );
        $sv->execute([$cid, (int)$row['customer_id'], $invoice_id, $row['invoice_number']]);
        foreach ($sv->fetchAll(PDO::FETCH_ASSOC) as $vrow) {
            $vl = $pdo->prepare('SELECT account_id, entity_type, entity_id, debit, credit FROM journal_entry_lines WHERE journal_entry_id = ?');
            $vl->execute([(int)$vrow['je_id']]);
            $rev = array_map(static fn($l) => [
                'account_id'  => $l['account_id'],
                'entity_type' => $l['entity_type'],
                'entity_id'   => $l['entity_id'],
                'debit'       => $l['credit'],
                'credit'      => $l['debit'],
                'memo'        => 'Void: settlement reversal',
            ], $vl->fetchAll(PDO::FETCH_ASSOC));
            if ($rev) {
                $settle_rev_je = postJournalEntry($pdo, $cid, date('Y-m-d'), 'invoice_void', $invoice_id, 'Void settlement reversal for ' . $row['invoice_number'], $rev, $uid);
            }
        }
    }

    $voided_payments = [];
    if ($instant_paid || empty($row['customer_id'])) {
        $op = $pdo->prepare("SELECT id, amount, method, payment_date, reference FROM payments WHERE invoice_id = ? AND company_id = ? AND status = 'active'");
        $op->execute([$invoice_id, $cid]);
        $voided_payments = $op->fetchAll(PDO::FETCH_ASSOC);
        $pdo->prepare("UPDATE payments SET status = 'voided', voided_at = NOW(), void_je_id = ? WHERE invoice_id = ? AND company_id = ? AND status = 'active'")
            ->execute([$settle_rev_je, $invoice_id, $cid]);
        $pdo->prepare('UPDATE invoices SET amount_paid = 0 WHERE id = ? AND company_id = ?')->execute([$invoice_id, $cid]);
    }

    $so_change = null;
    if (!empty($row['sales_order_id'])) {
        $so_change = void_release_sales_order($pdo, $cid, (int)$row['sales_order_id'], $invoice_id);
    }

    $gl_restored = 0.0;
    $ledger_restored = 0.0;

    $je_stmt = $pdo->prepare("SELECT id FROM journal_entries WHERE reference_type = 'invoice' AND reference_id = ? AND company_id = ? LIMIT 1");
    $je_stmt->execute([$invoice_id, $cid]);
    $je = $je_stmt->fetch(PDO::FETCH_ASSOC);

    if ($je) {
        $lines_stmt = $pdo->prepare('SELECT account_id, entity_type, entity_id, debit, credit FROM journal_entry_lines WHERE journal_entry_id = ?');
        $lines_stmt->execute([$je['id']]);
        $reversal_lines = [];
        foreach ($lines_stmt->fetchAll(PDO::FETCH_ASSOC) as $line) {
            $reversal_lines[] = [
                'account_id'  => $line['account_id'],
                'entity_type' => $line['entity_type'],
                'entity_id'   => $line['entity_id'],
                'debit'       => $line['credit'],
                'credit'      => $line['debit'],
                'memo'        => 'Void Reversal',
            ];
        }
        $acc1300 = (int)require_accounts($pdo, $cid, ['1300'])['1300'];
        foreach ($reversal_lines as $rl) {
            if ((int)$rl['account_id'] === $acc1300) {
                $gl_restored += (float)$rl['debit'] - (float)$rl['credit'];
            }
        }
        if (!empty($reversal_lines)) {
            $void_je = postJournalEntry($pdo, $cid, date('Y-m-d'), 'invoice_void', $invoice_id, 'Void Reversal for Invoice ' . $row['invoice_number'], $reversal_lines, $uid);
            $pdo->prepare("UPDATE payments SET void_je_id = ? WHERE invoice_id = ? AND company_id = ? AND status = 'voided' AND void_je_id IS NULL")
                ->execute([$void_je, $invoice_id, $cid]);
        }
    }

    // Restore stock at exact original sale_out unit cost
    $items_stmt = $pdo->prepare('
        SELECT i.product_id, i.qty, i.bonus_qty
          FROM invoice_items i
         WHERE i.invoice_id = ?
    ');
    $items_stmt->execute([$invoice_id]);
    $wh_id = (int)$row['warehouse_id'];
    $origCost = $pdo->prepare("SELECT SUM(qty_out*unit_cost)/NULLIF(SUM(qty_out),0) FROM stock_ledger
                               WHERE company_id = ? AND ref_type = 'invoice' AND ref_id = ? AND product_id = ? AND type = 'sale_out'");
    foreach ($items_stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $restore_qty = (float)$item['qty'] + (float)$item['bonus_qty'];
        if ($restore_qty > 0 && !empty($item['product_id'])) {
            $origCost->execute([$cid, $invoice_id, (int)$item['product_id']]);
            $c = $origCost->fetchColumn();
            post_stock_movement(
                $pdo,
                (int)$item['product_id'],
                $wh_id,
                'return_in',
                $restore_qty,
                0.0,
                'invoice',
                $invoice_id,
                ['unit_cost' => ($c !== null && $c !== false) ? (float)$c : null, 'created_by' => $uid, 'notes' => 'Invoice Void Reversal']
            );
            $ledger_restored += round($restore_qty * round(last_stock_movement_cost(), 4), 4);
        }
    }

    $round = inventory_rounding_lines($pdo, $cid, round($gl_restored, 4), round($ledger_restored, 4));
    $round = array_merge($round, stock_adjust_lines($pdo, $cid));
    if ($round) {
        postJournalEntry($pdo, $cid, date('Y-m-d'), 'invoice_void', $invoice_id, 'Void inventory rounding for ' . $row['invoice_number'], $round, $uid);
    }

    audit_event(
        $pdo,
        $cid,
        $uid,
        (string)($opts['audit_action'] ?? 'invoice_void'),
        'invoice',
        $invoice_id,
        [
            'status'             => $row['status'] ?? null,
            'total_amount'       => $row['total_amount'] ?? null,
            'amount_paid'        => $row['amount_paid'] ?? null,
            'payment_mode'       => $row['payment_mode'] ?? null,
            'payments'           => $voided_payments,
            'sales_order_id'     => $row['sales_order_id'] ?? null,
            'sales_order_status' => $so_change[0] ?? null,
        ],
        [
            'status'             => 'void',
            'sales_order_status' => $so_change[1] ?? null,
            'inventory_restored' => round($ledger_restored, 4),
        ]
    );

    return [
        'invoice_number'  => (string)$row['invoice_number'],
        'ledger_restored' => round($ledger_restored, 4),
    ];
}

/**
 * Hard-delete an unposted draft invoice ONLY when 0 GL, stock, payment, return, or manifest records exist.
 * Caller must hold an active transaction.
 */
function delete_draft_invoice_in_tx(PDO $pdo, int $cid, int $uid, int $invoice_id): string
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('delete_draft_invoice_in_tx() must be called inside an active database transaction.');
    }

    $bk = booker_scope_sql('i', $cid);
    $st = $pdo->prepare('SELECT i.id, i.invoice_number, i.status, i.total_amount FROM invoices i WHERE i.id = ? AND i.company_id = ?' . $bk['sql'] . ' LIMIT 1 FOR UPDATE');
    $st->execute(array_merge([$invoice_id, $cid], $bk['params']));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Draft invoice not found or access denied.');
    }
    if ($row['status'] !== 'draft') {
        throw new RuntimeException('Only unposted draft invoices can be deleted. Posted invoices must be voided.');
    }

    $checks = [
        ["SELECT COUNT(*) FROM journal_entries WHERE company_id = ? AND reference_type = 'invoice' AND reference_id = ?", [$cid, $invoice_id], 'journal entries'],
        ["SELECT COUNT(*) FROM stock_ledger WHERE company_id = ? AND ref_type = 'invoice' AND ref_id = ?", [$cid, $invoice_id], 'stock movements'],
        ["SELECT COUNT(*) FROM payments WHERE company_id = ? AND invoice_id = ?", [$cid, $invoice_id], 'payments'],
        ["SELECT COUNT(*) FROM sales_returns WHERE company_id = ? AND invoice_id = ?", [$cid, $invoice_id], 'sales returns'],
        ["SELECT COUNT(*) FROM manifest_items WHERE invoice_id = ?", [$invoice_id], 'manifest items'],
    ];
    foreach ($checks as [$sql, $params, $label]) {
        $q = $pdo->prepare($sql);
        $q->execute($params);
        if ((int)$q->fetchColumn() > 0) {
            throw new RuntimeException("Cannot delete draft invoice: linked {$label} already exist.");
        }
    }

    $pdo->prepare('DELETE FROM invoices WHERE id = ? AND company_id = ? AND status = "draft"')->execute([$invoice_id, $cid]);
    audit_event($pdo, $cid, $uid, 'invoice_draft_delete', 'invoice', $invoice_id, [
        'invoice_number' => $row['invoice_number'],
        'total_amount'   => $row['total_amount'],
    ], null);

    return (string)$row['invoice_number'];
}
