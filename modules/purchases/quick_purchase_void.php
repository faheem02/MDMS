<?php
/**
 * modules/purchases/quick_purchase_void.php — v14 T1-H2: void a posted Quick Purchase.
 *
 * Golden Rule — ONE transaction touches: quick_purchases (status/voided_at/void_je_id), stock_ledger +
 * stock_levels + products.avg_cost (every received unit goes back out at its ORIGINAL cost; a residue
 * at zero quantity is swept to 5110), journal_entries + lines (every line of the purchase JE reversed:
 * Dr 2000 supplier or Dr 1000/1010/102x back, Cr 1300, Cr 2100 input tax, Dr 2150 WHT — suppliers.balance
 * via the engine), audit_logs. Period lock + future-date guard via postJournalEntry().
 * Refused when a purchase return exists against it or when fewer units are on hand than were received.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/access_map.php';

require_login();
require_module('customers_suppliers');
require_access('purchases.quick_purchase.create');   // quick_purchase flag + permission

$id = (int)($_POST['id'] ?? 0);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || $id <= 0) {
    header('Location: index.php'); exit;
}
$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

try {
    $pdo->beginTransaction();
    $q = $pdo->prepare('SELECT * FROM quick_purchases WHERE id = ? AND company_id = ? FOR UPDATE');
    $q->execute([$id, $cid]);
    $qp = $q->fetch(PDO::FETCH_ASSOC);
    if (!$qp) {
        throw new RuntimeException('Purchase not found.');
    }
    if (($qp['status'] ?? 'posted') === 'void') {
        throw new RuntimeException('This purchase is already void.');
    }
    // v13.4.1 P1-1: lock order quick_purchases (above) -> quick_purchase_items (here), same as purchases/returns.php
    $ret = $pdo->prepare('SELECT returned_qty FROM quick_purchase_items WHERE quick_purchase_id = ? FOR UPDATE');
    $ret->execute([$id]);
    if (array_sum(array_map('floatval', $ret->fetchAll(PDO::FETCH_COLUMN))) > 0.0001) {
        throw new RuntimeException('Goods from this purchase were already returned to the supplier — it cannot be voided.');
    }
    // What this purchase put into stock (exact rows, exact costs)
    $mv = $pdo->prepare("SELECT product_id, warehouse_id, SUM(qty_in) AS q, SUM(ROUND(qty_in * unit_cost, 4)) AS v
                           FROM stock_ledger WHERE company_id = ? AND ref_type = 'quick_purchase' AND ref_id = ? AND qty_in > 0
                          GROUP BY product_id, warehouse_id");
    $mv->execute([$cid, $id]);
    $moves = $mv->fetchAll(PDO::FETCH_ASSOC);
    $oh = $pdo->prepare('SELECT COALESCE(SUM(qty_on_hand), 0) FROM stock_levels WHERE company_id = ? AND product_id = ? AND warehouse_id = ?');
    $nm = $pdo->prepare('SELECT name FROM products WHERE id = ?');
    foreach ($moves as $m) {
        $oh->execute([$cid, (int)$m['product_id'], (int)$m['warehouse_id']]);
        if ((float)$oh->fetchColumn() + 0.0001 < (float)$m['q']) {
            $nm->execute([(int)$m['product_id']]);
            throw new RuntimeException('Only part of "' . (string)$nm->fetchColumn() . '" from this purchase is still in stock (some was sold) — it cannot be voided.');
        }
    }
    // 1. Stock back out at the original cost
    $sv = $pdo->prepare('SELECT COALESCE(SUM(ROUND((qty_in - qty_out) * COALESCE(unit_cost, 0), 4)), 0) FROM stock_ledger WHERE company_id = ?');
    $sv->execute([$cid]);
    $before = (float)$sv->fetchColumn();
    foreach ($moves as $m) {
        $uc = (float)$m['q'] > 0 ? round((float)$m['v'] / (float)$m['q'], 4) : 0.0;
        post_stock_movement($pdo, (int)$m['product_id'], (int)$m['warehouse_id'], 'return_out', 0.0, (float)$m['q'], 'quick_purchase_void', $id,
            ['unit_cost' => $uc, 'created_by' => $uid, 'notes' => 'Void of QP-' . $id, 'sweep_contra' => '5110']);
    }
    $sv->execute([$cid]);
    $ledger_delta = round((float)$sv->fetchColumn() - $before, 4);

    // 2. GL — reverse every line of the purchase journal(s)
    $jl = $pdo->prepare("SELECT l.account_id, l.entity_type, l.entity_id, l.debit, l.credit FROM journal_entry_lines l
                           JOIN journal_entries j ON j.id = l.journal_entry_id
                          WHERE j.company_id = ? AND j.reference_type = 'purchase' AND j.reference_id = ?");
    $jl->execute([$cid, $id]);
    $lines = [];
    foreach ($jl->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lines[] = ['account_id' => (int)$l['account_id'], 'entity_type' => $l['entity_type'], 'entity_id' => $l['entity_id'] !== null ? (int)$l['entity_id'] : null,
                    'debit' => (float)$l['credit'], 'credit' => (float)$l['debit'], 'memo' => 'Void of QP-' . $id];
    }
    if (!$lines) {
        throw new RuntimeException('No journal found for this purchase (legacy record) — it cannot be voided automatically.');
    }
    // GL 1300 must move by exactly the stock-ledger value taken out (sub-paisa difference → 5110)
    $acc1300 = require_accounts($pdo, $cid, ['1300'])['1300'];
    $lines = array_merge($lines, stock_adjust_lines($pdo, $cid));
    $gl1300 = 0.0;
    foreach ($lines as $l) { if ((int)$l['account_id'] === (int)$acc1300) { $gl1300 += (float)$l['debit'] - (float)$l['credit']; } }
    $lines = array_merge($lines, inventory_rounding_lines($pdo, $cid, round($gl1300, 4), $ledger_delta));
    $je = postJournalEntry($pdo, $cid, date('Y-m-d'), 'quick_purchase_void', $id, 'Void of Quick Purchase QP-' . $id, $lines, $uid);

    // Reverse any named-supplier upfront settlement JE and soft-void linked payment row
    $settle_void_je = null;
    $sl = $pdo->prepare("SELECT l.account_id, l.entity_type, l.entity_id, l.debit, l.credit FROM journal_entry_lines l
                           JOIN journal_entries j ON j.id = l.journal_entry_id
                          WHERE j.company_id = ? AND j.reference_type = 'purchase_settlement' AND j.reference_id = ?");
    $sl->execute([$cid, $id]);
    $rev_settle = [];
    foreach ($sl->fetchAll(PDO::FETCH_ASSOC) as $srow) {
        $rev_settle[] = [
            'account_id'  => (int)$srow['account_id'],
            'entity_type' => $srow['entity_type'],
            'entity_id'   => $srow['entity_id'] !== null ? (int)$srow['entity_id'] : null,
            'debit'       => (float)$srow['credit'],
            'credit'      => (float)$srow['debit'],
            'memo'        => 'Void upfront payment for QP-' . $id,
        ];
    }
    if ($rev_settle) {
        $settle_void_je = postJournalEntry(
            $pdo,
            $cid,
            date('Y-m-d'),
            'quick_purchase_void',
            $id,
            'Void upfront payment for QP-' . $id,
            $rev_settle,
            $uid
        );
        if (!empty($qp['supplier_id'])) {
            $pdo->prepare("UPDATE payments SET status = 'voided', voided_at = NOW(), void_je_id = ?
                            WHERE company_id = ? AND supplier_id = ? AND reference = ? AND status = 'active'")
                ->execute([$settle_void_je, $cid, (int)$qp['supplier_id'], 'QP-' . $id]);
        }
    }

    // 3. Document
    $pdo->prepare("UPDATE quick_purchases SET status = 'void', voided_at = NOW(), void_je_id = ? WHERE id = ? AND company_id = ?")->execute([$je, $id, $cid]);
    audit_event($pdo, $cid, $uid, 'quick_purchase_void', 'quick_purchase', $id,
        ['status' => 'posted', 'total_amount' => (float)$qp['total_amount'], 'supplier_id' => $qp['supplier_id']],
        ['status' => 'void', 'journal_id' => $je, 'settlement_void_je_id' => $settle_void_je, 'stock_value_out' => $ledger_delta]);
    $pdo->commit();
    flash('Quick Purchase QP-' . $id . ' voided: stock taken back out, journal reversed.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Purchase not voided: ' . $e->getMessage(), 'danger');
}
header('Location: purchase_view.php?id=' . $id); exit;
