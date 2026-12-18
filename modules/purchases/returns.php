<?php
/**
 * modules/purchases/returns.php
 *
 * Simple Purchase Returns — gated behind feature_flag 'purchase_returns'.
 *
 * GOLDEN RULE — every submitted return atomically touches:
 *   1. Procurement  → purchase_returns + purchase_return_items
 *   2. Inventory    → stock_levels via post_stock_movement() (qty_out)
 *   3. AP/Vendor    → suppliers.current_balance (reduce liability)
 *   4. General Ledger → journal_entries + journal_entry_lines via
 *                        postJournalEntry()  Dr AP 2000 / Cr Ret 6200
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/accounting_engine.php';
require_once __DIR__ . '/../../includes/bank_engine.php';     // v16 2B: liquid_picker() / liquid_resolve()
require_once __DIR__ . '/../../includes/ledger_reports.php';  // v16: party_balance_label()

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('purchases.returns'); // UI-02: same rule as the sidebar link
require_module('procurement');

$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];

// v10 LAW 2: list/history stays readable; creating a return (POST + AJAX helpers) needs the flag
$can_create_return = can_access('purchases.returns.create');
if (!$can_create_return && ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['ajax_action']))) {
    http_response_code(403);
    exit('Purchase Returns is not enabled for this company.');
}

$pdo = get_pdo();
$has_multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
$has_po       = can_access('purchases.po');   // v16 A3: PO sources only with purchase_orders ON

$resolveDefaultWarehouse = static function (PDO $pdo, int $companyId): int {
    $def = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1');
    $def->execute([$companyId]);
    $wid = (int)($def->fetchColumn() ?: 0);
    if ($wid === 0) {
        $any = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 1');
        $any->execute([$companyId]);
        $wid = (int)($any->fetchColumn() ?: 0);
    }
    return $wid;
};

if (isset($_GET['ajax_action'])) {
    ob_clean();
    header('Content-Type: application/json');
    $cid = (int)$_SESSION['company_id'];
    
    if ($_GET['ajax_action'] === 'get_pos') {
        $supplier_id = (int)$_GET['supplier_id'];
        $stmt = $pdo->prepare("SELECT id, po_number, po_date FROM purchase_orders WHERE supplier_id = ? AND company_id = ? AND status IN ('partially_received', 'received') ORDER BY id DESC");
        $stmt->execute([$supplier_id, $cid]);
        $out = can_access('purchases.po') ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []; // v13: PO sources only with purchase_orders ON
        // v10 0.6: quick purchases with returnable qty are selectable sources too
        $qs = $pdo->prepare("SELECT CONCAT('qp:', q.id) AS id, CONCAT('QP-', q.id) AS po_number, q.purchase_date AS po_date
                               FROM quick_purchases q JOIN quick_purchase_items qi ON qi.quick_purchase_id = q.id
                              WHERE q.supplier_id = ? AND q.company_id = ? AND COALESCE(q.status, 'posted') <> 'void'   -- v16 A1
                              GROUP BY q.id HAVING SUM(qi.base_qty - COALESCE(qi.returned_qty,0)) > 0 ORDER BY q.id DESC");
        $qs->execute([$supplier_id, $cid]);
        echo json_encode(array_merge($out, $qs->fetchAll(PDO::FETCH_ASSOC)));
        exit;
    }

    if ($_GET['ajax_action'] === 'get_po_items' && str_starts_with((string)($_GET['po_id'] ?? ''), 'qp:')) {
        $qp_id = (int)substr((string)$_GET['po_id'], 3);
        $warehouse_id = $has_multi_wh ? (int)($_GET['warehouse_id'] ?? 0) : 0;
        if ($warehouse_id <= 0) {
            $warehouse_id = $resolveDefaultWarehouse($pdo, $cid);
        }
        $stmt = $pdo->prepare("
            SELECT qi.product_id, p.sku, p.name, SUM(qi.base_qty) AS po_qty, SUM(COALESCE(qi.returned_qty,0)) AS returned_qty,
                   SUM(qi.base_qty - COALESCE(qi.returned_qty,0)) AS eligible_qty,
                   ROUND(SUM(qi.line_total - qi.gst_amount - qi.further_tax_amount) / NULLIF(SUM(qi.base_qty),0), 4) AS cost_price,
                   ROUND(SUM(qi.gst_amount + qi.further_tax_amount) / NULLIF(SUM(qi.base_qty),0), 4) AS tax_amount, 0 AS discount_amount,
                   COALESCE((SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id = qi.product_id AND warehouse_id = ? AND company_id = ?), 0) AS current_stock
              FROM quick_purchase_items qi
              JOIN quick_purchases q ON q.id = qi.quick_purchase_id AND q.company_id = ?
              JOIN products p ON p.id = qi.product_id AND p.company_id = q.company_id
             WHERE q.id = ? AND COALESCE(q.status, 'posted') <> 'void'
             GROUP BY qi.product_id, p.sku, p.name
            HAVING eligible_qty > 0");
        $stmt->execute([$warehouse_id, $cid, $cid, $qp_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }

    if ($_GET['ajax_action'] === 'get_po_items') {
        $po_id = (int)$_GET['po_id'];
        $warehouse_id = $has_multi_wh ? (int)($_GET['warehouse_id'] ?? 0) : 0;
        if ($warehouse_id <= 0) {
            $warehouse_id = $resolveDefaultWarehouse($pdo, $cid);
        }
        
        $stmt = $pdo->prepare("
            SELECT 
                i.product_id, p.sku, p.name, 
                i.base_qty as po_qty, i.returned_qty,
                (COALESCE(i.received_qty, 0) - COALESCE(i.returned_qty, 0)) as eligible_qty,
                COALESCE(i.received_unit_cost, i.net_unit_price) as cost_price,
                ROUND(IF(i.base_qty > 0, (i.tax_amount / i.base_qty) * IF(i.net_unit_price > 0, COALESCE(i.received_unit_cost, i.net_unit_price) / i.net_unit_price, 1), 0), 4) as tax_amount, 0 as discount_amount,
                COALESCE((SELECT SUM(qty_on_hand) FROM stock_levels WHERE product_id = i.product_id AND warehouse_id = ? AND company_id = ?), 0) as current_stock
            FROM purchase_order_items i
            JOIN purchase_orders po ON po.id = i.po_id AND po.company_id = ?
            JOIN products p ON i.product_id = p.id AND p.company_id = po.company_id
            WHERE i.po_id = ? AND (COALESCE(i.received_qty, 0) - COALESCE(i.returned_qty, 0)) > 0
        ");
        $stmt->execute([$warehouse_id, $cid, $cid, $po_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }
    
    if ($_GET['ajax_action'] === 'get_item_info') {
        $prod_id = (int)($_GET['product_id'] ?? 0);
        $wh_id = $has_multi_wh ? (int)($_GET['warehouse_id'] ?? 0) : 0;
        if ($wh_id <= 0) {
            $wh_id = $resolveDefaultWarehouse($pdo, $cid);
        }
        $qty = 0.00;
        $cost = 0.00;
        
        if ($prod_id && $wh_id) {
            $stmt = $pdo->prepare("SELECT COALESCE(SUM(qty_on_hand), 0) FROM stock_levels WHERE product_id = ? AND warehouse_id = ? AND company_id = ?");
            $stmt->execute([$prod_id, $wh_id, $cid]);
            $qty = (float)$stmt->fetchColumn();
        }
        if ($prod_id) {
            $cost = round(product_base_unit_cost($pdo, $cid, $prod_id), 4);
        }
        echo json_encode(['qty_on_hand' => $qty, 'unit_cost' => $cost]);
        exit;
    }
}

// ════════════════════════════════════════════════════════════════════════════
// POST HANDLER — Atomic 4-module transaction
// ════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $supplier_id  = (int)($_POST['supplier_id']  ?? 0);
        $warehouse_id = $has_multi_wh ? (int)($_POST['warehouse_id'] ?? 0) : 0;
        if (!$has_multi_wh || $warehouse_id <= 0) {
            $warehouse_id = $resolveDefaultWarehouse($pdo, $cid);
        }
        $return_date  = trim($_POST['return_date']  ?? '');
        $reason       = trim($_POST['reason']        ?? '');
        $srcRaw       = (string)($_POST['purchase_order_id'] ?? '');
        $qp_id        = str_starts_with($srcRaw, 'qp:') ? (int)substr($srcRaw, 3) : null;
        $po_id        = ($qp_id === null && $srcRaw !== '') ? (int)$srcRaw : null;
        if ($qp_id === null && !empty($_POST['quick_purchase_id'])) {
            $qp_id = (int)$_POST['quick_purchase_id'];
        }

        // ── Basic field validation ──────────────────────────────────────────
        if (!$supplier_id || !$warehouse_id || !$return_date) {
            throw new RuntimeException('Supplier, warehouse, and date are required.');
        }
        if (!is_valid_calendar_date($return_date)) {   // v13.4.1 P3-1
            throw new RuntimeException('Invalid return date format.');
        }
        assert_not_future($return_date);                 // v16 A2
        assert_period_open($pdo, $cid, $return_date);    // v16 A2 (dormant when day_close_lock is OFF)

        // v16 2B: settlement — keep as supplier credit (khata) or take an immediate cash / bank refund
        $settlement_mode = (string)($_POST['settlement_mode'] ?? 'credit');
        if (!in_array($settlement_mode, ['credit', 'refund'], true)) {
            throw new RuntimeException('Invalid settlement mode.');
        }
        $refund_liquid = $settlement_mode === 'refund'
            ? liquid_resolve($pdo, $cid, (string)($_POST['refund_liquid'] ?? 'cash'))
            : null;
        if ($po_id !== null && !$has_po) {
            throw new RuntimeException('Purchase orders are not enabled for this company.');
        }

        // Fix SEC-05: supplier, warehouse and PO must all belong to this tenant
        $sChk = $pdo->prepare('SELECT 1 FROM suppliers WHERE id = ? AND company_id = ?');
        $sChk->execute([$supplier_id, $cid]);
        if (!$sChk->fetchColumn()) {
            throw new RuntimeException('Invalid or unauthorized supplier.');
        }
        $wChk = $pdo->prepare('SELECT 1 FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1');
        $wChk->execute([$warehouse_id, $cid]);
        if (!$wChk->fetchColumn()) {
            throw new RuntimeException('Invalid or unauthorized warehouse.');
        }
        if ($qp_id !== null) {
            $qChk = $pdo->prepare("SELECT 1 FROM quick_purchases WHERE id = ? AND company_id = ? AND supplier_id = ? AND COALESCE(status, 'posted') <> 'void'");   // v16 A1
            $qChk->execute([$qp_id, $cid, $supplier_id]);
            if (!$qChk->fetchColumn()) {
                throw new RuntimeException('Quick purchase not found for this supplier (or it was voided).');
            }
        }
        if ($po_id !== null) {
            $pChk = $pdo->prepare('SELECT 1 FROM purchase_orders WHERE id = ? AND company_id = ? AND supplier_id = ?');
            $pChk->execute([$po_id, $cid, $supplier_id]);
            if (!$pChk->fetchColumn()) {
                throw new RuntimeException('Purchase order not found for this supplier.');
            }
        }

        // ── Build validated items array ─────────────────────────────────────
        $items = [];
        

        $items_raw = $_POST['items'] ?? [];
        $pids = $_POST['product_id'] ?? [];
        if (!empty($pids) && is_array($pids)) {
            foreach ($pids as $index => $pid) {
                $items_raw[$index] = [
                    'product_id' => $pid,
                    'quantity'   => $_POST['quantity'][$index] ?? 0,
                    'unit_price' => $_POST['unit_price'][$index] ?? 0,
                    'subtotal'   => $_POST['subtotal'][$index] ?? 0,
                ];
            }
        }

        // Fix FIN-11: a return is valued at what we actually paid — the original PO line
        // (net cost + input tax per base unit) or, without a PO, the supplier's latest
        // quick-purchase line / latest recorded landed cost. Client prices are ignored.
        $poLine = $pdo->prepare(
            'SELECT poi.base_qty, poi.received_qty, poi.returned_qty, poi.net_unit_price, poi.received_unit_cost, poi.tax_amount
               FROM purchase_order_items poi
               JOIN purchase_orders po ON po.id = poi.po_id AND po.company_id = ?
              WHERE poi.po_id = ? AND poi.product_id = ? LIMIT 1'
        );
        $qpLine = $pdo->prepare(
            'SELECT qi.base_qty, qi.line_total, qi.gst_amount, qi.further_tax_amount
               FROM quick_purchase_items qi
               JOIN quick_purchases q ON q.id = qi.quick_purchase_id AND q.company_id = ?
              WHERE q.supplier_id = ? AND qi.product_id = ? AND qi.base_qty > 0
              ORDER BY q.id DESC LIMIT 1'
        );
        $ledgerCost = $pdo->prepare(
            "SELECT unit_cost FROM stock_ledger
              WHERE company_id = ? AND product_id = ? AND type = 'purchase_in' AND unit_cost IS NOT NULL
              ORDER BY id DESC LIMIT 1"
        );
        $prodOwn = $pdo->prepare('SELECT 1 FROM products WHERE id = ? AND company_id = ?');

        $merged = [];
        foreach ($items_raw as $index => $row) {
            $product_id = (int)($row['product_id'] ?? 0);
            $item_qty   = round((float)($_POST['quantity'][$index] ?? ($row['quantity'] ?? 0)), 2);
            if (!$product_id || $item_qty <= 0) {
                continue; // skip blank rows
            }
            $merged[$product_id] = ($merged[$product_id] ?? 0) + $item_qty;
        }
        foreach ($merged as $product_id => $item_qty) {
            $prodOwn->execute([$product_id, $cid]);
            if (!$prodOwn->fetchColumn()) {
                throw new RuntimeException("Product #{$product_id} not found.");
            }
            $unit_net = null; $unit_tax = 0.0;
            if ($po_id !== null) {
                $poLine->execute([$cid, $po_id, $product_id]);
                $pl = $poLine->fetch(PDO::FETCH_ASSOC);
                if (!$pl) {
                    throw new RuntimeException("Product #{$product_id} is not on the selected purchase order.");
                }
                $returnable = round((float)$pl['received_qty'] - (float)$pl['returned_qty'], 4); // v10 0.6: cap by RECEIVED
                if ($item_qty - $returnable > 0.0001) {
                    throw new RuntimeException("Return qty {$item_qty} exceeds the returnable qty {$returnable} on the purchase order.");
                }
                $unit_net  = $pl['received_unit_cost'] !== null ? (float)$pl['received_unit_cost'] : (float)$pl['net_unit_price'];
                $orig_net  = (float)$pl['net_unit_price'];
                $tax_ratio = $orig_net > 0 ? ($unit_net / $orig_net) : 1.0;
                $unit_tax  = ((float)$pl['base_qty'] > 0 ? (float)$pl['tax_amount'] / (float)$pl['base_qty'] : 0.0) * $tax_ratio;
            } elseif ($qp_id !== null) {
                $qs = $pdo->prepare('SELECT SUM(qi.base_qty) bq, SUM(COALESCE(qi.returned_qty,0)) rq, SUM(qi.line_total) lt,
                                            SUM(qi.gst_amount + qi.further_tax_amount) tx
                                       FROM quick_purchase_items qi JOIN quick_purchases q ON q.id = qi.quick_purchase_id AND q.company_id = ?
                                      WHERE q.id = ? AND qi.product_id = ?');
                $qs->execute([$cid, $qp_id, $product_id]);
                $qr = $qs->fetch(PDO::FETCH_ASSOC);
                if (!$qr || (float)$qr['bq'] <= 0) {
                    throw new RuntimeException("Product #{$product_id} is not on the selected quick purchase.");
                }
                $returnable = round((float)$qr['bq'] - (float)$qr['rq'], 4);
                if ($item_qty - $returnable > 0.0001) {
                    throw new RuntimeException("Return qty {$item_qty} exceeds the returnable qty {$returnable} on the quick purchase.");
                }
                $unit_net = ((float)$qr['lt'] - (float)$qr['tx']) / (float)$qr['bq'];
                $unit_tax = (float)$qr['tx'] / (float)$qr['bq'];
            } else {
                $qpLine->execute([$cid, $supplier_id, $product_id]);
                if ($ql = $qpLine->fetch(PDO::FETCH_ASSOC)) {
                    $tax = (float)$ql['gst_amount'] + (float)$ql['further_tax_amount'];
                    $unit_net = ((float)$ql['line_total'] - $tax) / (float)$ql['base_qty'];
                    $unit_tax = $tax / (float)$ql['base_qty'];
                } else {
                    $ledgerCost->execute([$cid, $product_id]);
                    $lc = $ledgerCost->fetchColumn();
                    $unit_net = $lc !== false ? (float)$lc : product_base_unit_cost($pdo, $cid, $product_id);
                }
            }
            // v8: historical integrity — input tax recorded on the SOURCE PO / quick purchase is
            // always reversed, even if the company's tax UI flag has since been switched off.
            $net   = round($item_qty * $unit_net, 2);
            $taxV  = round($item_qty * $unit_tax, 2);
            if ($net <= 0) {
                throw new RuntimeException("No purchase cost found for product #{$product_id}; cannot value the return.");
            }
            $items[] = [
                'product_id'      => $product_id,
                'quantity'        => $item_qty,
                'unit_price'      => round($unit_net, 4), // v10 DB-01: 4dp so stock_ledger matches GL
                'tax_amount'      => $taxV,
                'discount_amount' => 0.00,
                'net_amount'      => $net,
                'subtotal'        => round($net + $taxV, 2),
            ];
        }
        if (empty($items)) {
            throw new RuntimeException('At least one valid line item is required.');
        }

        $total_amount = round(array_sum(array_column($items, 'subtotal')), 2);
        $total_tax_amount = round(array_sum(array_column($items, 'tax_amount')), 2);
        $total_discount_amount = round(array_sum(array_column($items, 'discount_amount')), 2);

        // ── GL accounts (all required) ──
        $accounts = require_accounts($pdo, $cid, ['2000', '1300', '2100']);

        // ════════════════════════════════════════════════════════════════════
        // BEGIN ATOMIC TRANSACTION
        // ════════════════════════════════════════════════════════════════════
        $pdo->beginTransaction();
        form_nonce_claim($pdo, $cid);   // v16 A2: double-submit guard (first step inside the TX)

        // v13.4.1 P1-1: lock the source Quick Purchase row FIRST (same lock order as quick_purchase_void.php:
        // quick_purchases -> quick_purchase_items) and re-check it is still posted, so a concurrent void
        // and return on the same QP can never both succeed.
        if ($qp_id !== null && $qp_id > 0) {
            $qpLock = $pdo->prepare('SELECT id, status FROM quick_purchases WHERE id = ? AND company_id = ? AND supplier_id = ? FOR UPDATE');
            $qpLock->execute([$qp_id, $cid, $supplier_id]);
            $qp_lock = $qpLock->fetch(PDO::FETCH_ASSOC);
            if (!$qp_lock || ($qp_lock['status'] ?? 'posted') === 'void') {
                throw new RuntimeException('This quick purchase was voided — a return can no longer be recorded against it.');
            }
        }

        // Fix WF-06: stock check runs INSIDE the transaction with row locks,
        // aggregated per product so duplicate lines cannot over-draw.
        $need = [];
        foreach ($items as $line) {
            $need[$line['product_id']] = ($need[$line['product_id']] ?? 0.0) + (float)$line['quantity'];
        }
        $chk  = $pdo->prepare(
            'SELECT qty_on_hand FROM stock_levels
             WHERE company_id = ? AND product_id = ? AND warehouse_id = ? FOR UPDATE'
        );
        $prod = $pdo->prepare('SELECT name FROM products WHERE id = ? AND company_id = ? LIMIT 1');
        foreach ($need as $pid => $qty) {
            $chk->execute([$cid, $pid, $warehouse_id]);
            $onHand = (float)($chk->fetchColumn() ?: 0);
            if ($onHand + 0.00001 < $qty) {
                $prod->execute([$pid, $cid]);
                $pname = $prod->fetchColumn() ?: "Product #{$pid}";
                throw new RuntimeException('Insufficient stock for "' . $pname . '": only ' . $onHand . ' units in stock — you cannot return ' . $qty . '.');
            }
        }

        // Fix WF-06: race-free numbering from the locked sequence table
        $return_number = next_document_number($pdo, $cid, 'purchase_return');

        // 1. Procurement — master record
        $masterStmt = $pdo->prepare(
            'INSERT INTO purchase_returns
                 (company_id, supplier_id, warehouse_id, purchase_order_id, quick_purchase_id, return_number, return_date,
                  total_amount, reason, status, created_by)
             VALUES (?,?,?,?,?,?,?,?,?,\'posted\',?)'
        );
        $masterStmt->execute([
            $cid, $supplier_id, $warehouse_id, $po_id, $qp_id, $return_number, $return_date,
            $total_amount, $reason ?: null, $uid,
        ]);
        $return_id = (int)$pdo->lastInsertId();

        // 1b. Procurement — line items
        $lineStmt = $pdo->prepare(
            'INSERT INTO purchase_return_items
                 (purchase_return_id, product_id, quantity, unit_price, tax_amount, discount_amount, subtotal)
             VALUES (?,?,?,?,?,?,?)'
        );

        // 2. Inventory — stock reduction per line
        foreach ($items as $line) {
            $lineStmt->execute([
                $return_id,
                $line['product_id'],
                $line['quantity'],
                $line['unit_price'],
                $line['tax_amount'],
                $line['discount_amount'],
                $line['subtotal'],
            ]);

            // post_stock_movement(pdo, product_id, warehouse_id, type, qty_in, qty_out, ref_type, ref_id)
            post_stock_movement(
                $pdo,
                $line['product_id'],
                $warehouse_id,
                'return_out',            // fix FIN-03: valid enum
                0.0,                     // qty_in  = 0 (leaving warehouse)
                $line['quantity'],       // qty_out = returned qty
                'purchase_return',
                $return_id,
                ['created_by' => $uid, 'unit_cost' => $line['unit_price'], 'date' => $return_date]   // v14 FIN-M3
            );
            $pr_ledger_value = ($pr_ledger_value ?? 0.0) + round((float)$line['quantity'] * round(last_stock_movement_cost(), 4), 4);   // v13 T1-07

            // v10 0.6: atomic, capped increment of the source document's returned_qty.
            // Allocated line-by-line under row locks; any shortfall aborts the whole transaction.
            if ($po_id !== null || $qp_id !== null) {
                if ($po_id !== null) {
                    $lk = $pdo->prepare('SELECT poi.id, COALESCE(poi.received_qty,0) - COALESCE(poi.returned_qty,0) AS room
                                           FROM purchase_order_items poi JOIN purchase_orders po ON po.id = poi.po_id AND po.company_id = ?
                                          WHERE poi.po_id = ? AND poi.product_id = ? ORDER BY poi.id FOR UPDATE');
                    $lk->execute([$cid, $po_id, $line['product_id']]);
                    $upd = $pdo->prepare('UPDATE purchase_order_items SET returned_qty = COALESCE(returned_qty,0) + ? WHERE id = ?');
                } else {
                    $lk = $pdo->prepare('SELECT qi.id, qi.base_qty - COALESCE(qi.returned_qty,0) AS room
                                           FROM quick_purchase_items qi JOIN quick_purchases q ON q.id = qi.quick_purchase_id AND q.company_id = ?
                                          WHERE q.id = ? AND qi.product_id = ? ORDER BY qi.id FOR UPDATE');
                    $lk->execute([$cid, $qp_id, $line['product_id']]);
                    $upd = $pdo->prepare('UPDATE quick_purchase_items SET returned_qty = COALESCE(returned_qty,0) + ? WHERE id = ?');
                }
                $left = (float)$line['quantity'];
                foreach ($lk->fetchAll(PDO::FETCH_ASSOC) as $src) {
                    $take = min($left, max(0.0, (float)$src['room']));
                    if ($take > 0) {
                        $upd->execute([$take, (int)$src['id']]);
                        $left -= $take;
                    }
                    if ($left <= 0.00001) {
                        break;
                    }
                }
                if ($left > 0.0001) {
                    throw new RuntimeException('Return quantity exceeds the received/purchased quantity still returnable on the source document.');
                }
            }
        }

        // 3. Accounts Payable — reduce supplier liability.
        //    Handled inside postJournalEntry() below: the supplier-tagged AP debit line
        //    decrements suppliers.balance atomically (no separate UPDATE, avoids double-count).

        // Fix FIN-11: Dr AP (supplier) / Cr Inventory 1300 (net cost) / Cr Input Tax 2100
        $total_net = round(array_sum(array_column($items, 'net_amount')), 2);
        $lines = [
            ['account_id' => $accounts['2000'], 'entity_type' => 'supplier', 'entity_id' => $supplier_id,
             'debit' => $total_amount, 'credit' => 0.00, 'memo' => 'AP reduced — Purchase Return #' . $return_number],
            ['account_id' => $accounts['1300'], 'entity_type' => 'none', 'entity_id' => null,
             'debit' => 0.00, 'credit' => $total_net, 'memo' => 'Inventory returned to supplier — ' . $return_number],
        ];
        if ($total_tax_amount > 0) {
            $lines[] = ['account_id' => $accounts['2100'], 'entity_type' => 'none', 'entity_id' => null,
                        'debit' => 0.00, 'credit' => $total_tax_amount, 'memo' => 'Input Tax Reversal — ' . $return_number];
        }
        $lines = je_penny_plug($lines, 1);
        // v14 FIN-M2: reverse the supplier WHT in proportion (Dr 2150 WHT Payable / Cr 2000 supplier) —
        // always from the source document's own figures, even if tax_columns_ui was switched OFF since.
        $ret_wht = 0.0;
        if ($qp_id !== null || $po_id !== null) {
            // WHT actually withheld = the 2150 credits posted for the source document (QP or PO receipts)
            $sw = $pdo->prepare("SELECT d.total_amount,
                                        (SELECT COALESCE(SUM(l.credit - l.debit), 0) FROM journal_entry_lines l
                                           JOIN journal_entries j ON j.id = l.journal_entry_id
                                           JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code = '2150'
                                          WHERE j.company_id = d.company_id AND j.reference_type = ? AND j.reference_id = d.id) AS wht_amount,
                                        (SELECT COALESCE(SUM(l.credit), 0) FROM journal_entry_lines l
                                           JOIN journal_entries j ON j.id = l.journal_entry_id
                                           JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code = '2000'
                                          WHERE j.company_id = d.company_id AND j.reference_type = ? AND j.reference_id = d.id) AS ap_gross
                                   FROM " . ($qp_id !== null ? 'quick_purchases' : 'purchase_orders') . " d WHERE d.id = ? AND d.company_id = ?");
            $ref_t = $qp_id !== null ? 'purchase' : 'purchase_order';
            $sw->execute([$ref_t, $ref_t, $qp_id ?? $po_id, $cid]);
            $srcd = $sw->fetch(PDO::FETCH_ASSOC);
            $denom = ($po_id !== null && (float)($srcd['ap_gross'] ?? 0) > 0) ? (float)$srcd['ap_gross'] : (float)($srcd['total_amount'] ?? 0);
            if ($srcd && (float)$srcd['wht_amount'] > 0 && $denom > 0) {
                $ret_wht = round(min((float)$srcd['wht_amount'], (float)$srcd['wht_amount'] * $total_amount / $denom), 2);
            }
        }
        if ($ret_wht > 0) {
            $acc2150 = require_accounts($pdo, $cid, ['2150'])['2150'];
            $lines[] = ['account_id' => $acc2150, 'entity_type' => 'none', 'entity_id' => null,
                        'debit' => $ret_wht, 'credit' => 0.00, 'memo' => 'WHT reversal — ' . $return_number];
            $lines[] = ['account_id' => $accounts['2000'], 'entity_type' => 'supplier', 'entity_id' => $supplier_id,
                        'debit' => 0.00, 'credit' => $ret_wht, 'memo' => 'WHT no longer withheld — ' . $return_number];
        }
        $lines = array_merge($lines, inventory_rounding_lines($pdo, $cid, -$total_net, -round($pr_ledger_value ?? 0.0, 4)));   // v13 T1-07: Cr 1300 = ledger value out
        $lines = array_merge($lines, stock_adjust_lines($pdo, $cid));   // v14 FIN-H1: purchase-price variance when the return empties stock

        $return_je_id = postJournalEntry(
            $pdo,
            $cid,
            $return_date,
            'purchase_return',
            $return_id,
            'Purchase Return #' . $return_number,
            $lines,
            $uid
        );

        // v16 2B: immediate refund received — paired JE in the SAME transaction.
        // Dr Cash / Bank / Wallet  /  Cr 2000 AP (supplier) for the net AP credit just created,
        // so the supplier balance is unchanged by the return and the money lands in the liquid account.
        $refund_je_id = null;
        $net_ap_credit = round($total_amount - $ret_wht, 2);
        if ($refund_liquid !== null && $net_ap_credit > 0) {
            $refund_je_id = postJournalEntry(
                $pdo,
                $cid,
                $return_date,
                'purchase_return_refund',
                $return_id,
                'Refund received — Purchase Return #' . $return_number . ' (' . $refund_liquid['label'] . ')',
                [
                    ['account_id' => $refund_liquid['account_id'], 'entity_type' => 'none', 'entity_id' => null,
                     'debit' => $net_ap_credit, 'credit' => 0.00, 'memo' => 'Refund received — ' . $return_number],
                    ['account_id' => $accounts['2000'], 'entity_type' => 'supplier', 'entity_id' => $supplier_id,
                     'debit' => 0.00, 'credit' => $net_ap_credit, 'memo' => 'Return settled by refund — ' . $return_number],
                ],
                $uid
            );
        }

        audit_event($pdo, $cid, $uid, 'purchase_return_create', 'purchase_return', $return_id, null, [
            'return_number' => $return_number, 'po_id' => $po_id, 'quick_purchase_id' => $qp_id, 'total' => $total_amount, 'items' => $items,
            'return_je_id' => $return_je_id, 'settlement_mode' => $settlement_mode,
            'refund_account_code' => $refund_liquid['code'] ?? null, 'refund_amount' => $refund_je_id ? $net_ap_credit : 0.0, 'refund_je_id' => $refund_je_id,
        ]); // v10 0.7 / v16 2B
        $pdo->commit();
        // ════════════════════════════════════════════════════════════════════
        // END TRANSACTION
        // ════════════════════════════════════════════════════════════════════

        flash("Purchase Return {$return_number} posted successfully."
            . ($refund_je_id ? ' Refund of PKR ' . number_format($net_ap_credit, 2) . ' received into ' . $refund_liquid['label'] . '.' : ''), 'success');
        header('Location: ' . BASE_URL . '/modules/purchases/returns.php');
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('Error saving return: ' . $e->getMessage(), 'danger');
    }
}

// ════════════════════════════════════════════════════════════════════════════
// LIST DATA
// ════════════════════════════════════════════════════════════════════════════
$returns = $pdo->prepare(
    'SELECT pr.id, pr.return_number, pr.return_date, pr.total_amount, pr.status, pr.reason,
            s.name AS supplier_name, w.name AS warehouse_name,
            u.name AS created_by_name, pr.created_at
     FROM purchase_returns pr
     LEFT JOIN suppliers  s ON s.id = pr.supplier_id
     LEFT JOIN warehouses w ON w.id = pr.warehouse_id
     LEFT JOIN users      u ON u.id = pr.created_by
     WHERE pr.company_id = ?
     ORDER BY pr.created_at DESC
     LIMIT 200'
);
$returns->execute([$cid]);
$returnList = $returns->fetchAll();

// Form helpers
$suppliers = $pdo->prepare(
    'SELECT id, name, phone, balance FROM suppliers WHERE company_id = ? AND is_active = 1 ORDER BY name'
);
$suppliers->execute([$cid]);
$supplierList = $suppliers->fetchAll();

$warehouses = $pdo->prepare(
    'SELECT id, name FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY name'
);
$warehouses->execute([$cid]);
$warehouseList = $warehouses->fetchAll();

$products = $pdo->prepare(
    'SELECT p.id, p.name, p.sku FROM products p WHERE p.company_id = ? AND p.is_active = 1 ORDER BY p.name'
);
$products->execute([$cid]);
$productList = $products->fetchAll();

$po_list = [];
if ($has_po) {   // v16 A3: never preload PO sources when purchase_orders is OFF
    try {
        $poStmt = $pdo->prepare('SELECT id, po_number FROM purchase_orders WHERE company_id = ? AND status IN ("partially_received", "received") ORDER BY id DESC');
        $poStmt->execute([$cid]);
        $po_list = $poStmt->fetchAll();
    } catch (Throwable $e) {}
}
$default_wh_id = $resolveDefaultWarehouse($pdo, $cid);
$pr_locked_until = !empty(feature_flag($cid, 'day_close_lock')) ? books_locked_until($pdo, $cid) : null;
$pr_min_date = $pr_locked_until ? date('Y-m-d', strtotime($pr_locked_until . ' +1 day')) : '';
$src_label   = $has_po ? 'Source PO / Quick Purchase (Optional)' : 'Source Purchase (Optional)';
$src_blank   = $has_po ? '— Blind Return (No PO) —' : '— Return Without Bill —';

$currency = defined('CURRENCY_SYMBOL') ? CURRENCY_SYMBOL : 'Rs';
$pageTitle = 'Purchase Returns';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
?>

<div class="app-content">
<div class="container-fluid px-4 py-4">

    <!-- Page Header -->
    <?= render_print_letterhead($pdo, $cid, 'Purchase Returns Register') ?>
    <div class="d-flex align-items-center justify-content-between mb-4 gap-2">
        <div>
            <h1 class="h4 fw-bold mb-0">
                <i class="bi bi-arrow-return-left me-2 text-warning"></i>Purchase Returns
            </h1>
            <p class="text-muted small mb-0 mt-1 no-print">Record and track goods returned to suppliers</p>
        </div>
        <div class="d-flex gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
<?php if ($can_create_return): ?>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newReturnModal">
            <i class="bi bi-plus-lg me-1"></i>New Return
        </button>
        <?php endif; ?>
        </div>
    </div>

    <?php require_once __DIR__ . '/../../layout/flash.php'; ?>

    <!-- Returns Table -->
    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Return #</th>
                            <th>Date</th>
                            <th>Supplier</th>
                            <?php if ($has_multi_wh): ?><th>Warehouse</th><?php endif; ?>
                            <th class="text-end">Amount</th>
                            <th>Status</th>
                            <th>Reason</th>
                            <th>Posted By</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($returnList)): ?>
                        <tr>
                            <td colspan="<?= $has_multi_wh ? 8 : 7 ?>" class="text-center py-5 text-muted">
                                <i class="bi bi-inbox fs-2 d-block mb-2"></i>
                                No purchase returns recorded yet.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($returnList as $r): ?>
                        <tr onclick="window.location='return_view.php?id=<?= e($r['id']) ?>';" style="cursor: pointer;" class="align-middle">
                            <td><a href="return_view.php?id=<?= e($r['id']) ?>" class="fw-semibold text-primary text-decoration-none"><?= htmlspecialchars($r['return_number']) ?></a></td>
                            <td><?= htmlspecialchars($r['return_date']) ?></td>
                            <td><?= htmlspecialchars($r['supplier_name'] ?? '—') ?></td>
                            <?php if ($has_multi_wh): ?><td><?= htmlspecialchars($r['warehouse_name'] ?? '—') ?></td><?php endif; ?>
                            <td class="text-end fw-semibold"><?= e($currency) ?> <?= number_format((float)$r['total_amount'], 2) ?></td>
                            <td>
                                <?php $st = $r['status']; ?>
                                <span class="badge <?= $st === 'posted' ? 'bg-success-subtle text-success' : ($st === 'voided' ? 'bg-danger-subtle text-danger' : 'bg-secondary-subtle text-secondary') ?>">
                                    <?= ucfirst($st) ?>
                                </span>
                            </td>
                            <td class="text-muted small"><?= htmlspecialchars(mb_strimwidth($r['reason'] ?? '', 0, 60, '…')) ?></td>
                            <td class="text-muted small"><?= htmlspecialchars($r['created_by_name'] ?? '—') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</div>

<!-- ════════════════════════════════════════════════════════════
     NEW RETURN MODAL
════════════════════════════════════════════════════════════ -->
<div class="modal fade no-print" id="newReturnModal" tabindex="-1" aria-labelledby="newReturnModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header border-0 pb-0">
        <h5 class="modal-title fw-bold" id="newReturnModalLabel">
            <i class="bi bi-arrow-return-left me-2 text-warning"></i>New Purchase Return
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>

      <form method="POST" action="" id="returnForm">
        <div class="modal-body pt-3">
          <?php
            $show_tax = feature_flag($cid, 'tax_columns_ui') || feature_flag($cid, 'tax_engine');
            $show_disc = feature_flag($cid, 'discount_columns_ui');
          ?>


          <?= form_nonce_field() /* v16 A2 */ ?>
          <?php if (!$has_multi_wh): /* v16 A4: hidden default warehouse lives OUTSIDE the grid */ ?>
          <input type="hidden" name="warehouse_id" id="warehouse_id" value="<?= (int)$default_wh_id ?>">
          <?php endif; ?>

          <!-- Header Row (v16: dynamic grid — no empty slots whatever toggles are OFF) -->
          <div class="mdms-auto-grid mb-4">
            <div>
              <label class="form-label fw-semibold" for="returnSupplier">Supplier <span class="text-danger">*</span></label>
              <select name="supplier_id" id="returnSupplier" class="form-select" required
                      autocomplete="off" data-mdms-combobox="supplier" data-placeholder="Search supplier...">
                <option value="">— Select Supplier —</option>
                <?php foreach ($supplierList as $s): $balLbl = party_balance_label((float)($s['balance'] ?? 0), 'supplier', false); ?>
                  <option value="<?= e($s['id']) ?>" data-balance="<?= e($s['balance'] ?? 0) ?>" data-balance-label="<?= e($balLbl) ?>"
                          data-code="<?= e($s['id']) ?>" data-phone="<?= e($s['phone'] ?? '') ?>"><?= htmlspecialchars($s['name']) ?> (<?= e($balLbl) ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php if ($has_multi_wh): ?>
            <div>
              <label class="form-label fw-semibold" for="warehouse_id">Warehouse <span class="text-danger">*</span></label>
              <select name="warehouse_id" id="warehouse_id" class="form-select" required>
                <option value="">— Select Warehouse —</option>
                <?php foreach ($warehouseList as $w): ?>
                  <option value="<?= e($w['id']) ?>"><?= htmlspecialchars($w['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
            <div>
              <label class="form-label fw-semibold" for="returnDate">Return Date <span class="text-danger">*</span></label>
              <input type="date" name="return_date" id="returnDate" class="form-control" required
                     value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"<?= $pr_min_date !== '' ? ' min="' . e($pr_min_date) . '"' : '' ?>>
            </div>
            <div>
              <label class="form-label fw-semibold" for="purchase_order_id"><?= e($src_label) ?></label>
              <select name="purchase_order_id" id="purchase_order_id" class="form-select" data-blank-label="<?= e($src_blank) ?>">
                <option value=""><?= e($src_blank) ?></option>
                <?php foreach ($po_list as $po): ?>
                  <option value="<?= e($po['id']) ?>"><?= htmlspecialchars($po['po_number']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label class="form-label fw-semibold" for="prSettlement">Settlement / Refund Mode</label>
              <select name="settlement_mode" id="prSettlement" class="form-select">
                <option value="credit" selected>Adjust Supplier Balance / Credit (Khata)</option>
                <option value="refund">Immediate Refund Received (Cash / Bank / Wallet)</option>
              </select>
            </div>
            <div id="prRefundWrap" class="d-none">
              <label class="form-label fw-semibold" for="prRefundLiquid">Refund Received Into</label>
              <?= liquid_picker($pdo, $cid, 'refund_liquid', 'cash', 'prRefundLiquid') ?>
            </div>
          </div>

          <!-- Line Items -->
          <div class="d-flex align-items-center justify-content-between mb-2">
            <h6 class="mb-0 fw-semibold">Return Items</h6>
            <button type="button" class="btn btn-sm btn-outline-primary" id="addReturnLine">
                <i class="bi bi-plus-lg me-1"></i>Add Line
            </button>
          </div>

          <div class="table-responsive mb-3">
            <table class="table table-bordered align-middle mb-0" id="returnLinesTable">
              <thead class="table-light">
                <tr>
                  <th style="min-width:260px">Product</th>
                  <th style="min-width:120px">Return Qty</th>
                  <th style="min-width:130px">Unit Cost</th>
                  <?php if ($show_tax): ?><th>Tax</th><?php endif; ?>
                  <?php if ($show_disc): ?><th>Discount</th><?php endif; ?>
                  <th style="min-width:120px" class="text-end">Line Total</th>
                  <th style="width:44px"></th>
                </tr>
              </thead>
              <tbody id="returnLinesBody">
                <!-- injected by JS -->
              </tbody>
            </table>
          </div>

          <template id="blankRowTemplate">
              <tr>
                  <td>
                      <input type="text" class="form-control product-search" placeholder="Search product…" autocomplete="off" required>
                      <input type="hidden" name="product_id[]" class="product-id-field" value="">
                      <small class="text-muted d-block mt-1 stock-display">Stock: --</small>
                  </td>
                  <td><input type="number" step="0.01" name="quantity[]" class="form-control return-qty" required placeholder="0.00"></td>
                  <td><input type="number" step="0.01" name="unit_price[]" class="form-control unit-cost" required placeholder="0.00"></td>
                  <?php if ($show_tax): ?>
                      <td><input type="number" step="0.01" name="tax_amount[]" class="form-control item-tax" value="0.00"></td>
                  <?php endif; ?>
                  <?php if ($show_disc): ?>
                      <td><input type="number" step="0.01" name="discount_amount[]" class="form-control item-disc" value="0.00"></td>
                  <?php endif; ?>
                  <td><input type="number" step="0.01" name="subtotal[]" class="form-control line-total" value="0.00" readonly></td>
                  <td><button type="button" class="btn btn-danger btn-sm remove-row"><i class="bi bi-x"></i></button></td>
              </tr>
          </template>

          <!-- Totals -->
          <div class="row justify-content-end mb-3">
            <div class="col-md-4">
              <div class="card bg-light border-0">
                <div class="card-body py-2 px-3">
                  <div class="d-flex justify-content-between fw-bold">
                    <span>Total Return Amount</span>
                    <span id="returnGrandTotal"><?= e($currency) ?> 0.00</span>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Reason -->
          <div class="mb-2">
            <label class="form-label fw-semibold">Reason / Notes</label>
            <textarea name="reason" class="form-control" rows="2"
                      placeholder="Damaged goods, wrong item, quality issue…"></textarea>
          </div>

        </div><!-- /.modal-body -->

        <div class="modal-footer border-0 pt-0">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
          <button type="submit" class="btn btn-warning fw-semibold" id="submitReturn">
            <i class="bi bi-check2-circle me-1"></i>Post Return
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<style>
#prProductPortal {
    position: fixed;
    z-index: 9999;
    margin: 0;
    padding: 0.25rem 0;
    list-style: none;
    background: var(--bg-card, #ffffff);
    color: var(--text-primary, #1f2937);
    border: 1px solid var(--border-color, #dee2e6);
    border-radius: 0.5rem;
    box-shadow: 0 0.75rem 1.5rem rgba(0, 0, 0, 0.18);
    overflow-y: auto;
    display: none;
}
#prProductPortal .pr-item {
    padding: 0.45rem 0.75rem;
    cursor: pointer;
    border-bottom: 1px solid var(--border-color, rgba(0, 0, 0, 0.06));
}
#prProductPortal .pr-item:last-child {
    border-bottom: 0;
}
#prProductPortal .pr-item:hover,
#prProductPortal .pr-item.active {
    background: rgba(160, 115, 2, 0.14);
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const showTax = <?= isset($show_tax) && $show_tax ? 'true' : 'false' ?>;
    const showDisc = <?= isset($show_disc) && $show_disc ? 'true' : 'false' ?>;
    const prCsrfToken = (document.querySelector('meta[name="csrf-token"]') || {}).content
        || <?= json_encode($_SESSION['csrf_token'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const escHtml = window.mdmsEsc || function (str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    };
    const tbody = document.getElementById('returnLinesBody');
    const poSelect = document.querySelector('select[name="purchase_order_id"]');
    const modal = document.getElementById('newReturnModal');

    function getReturnWarehouseId() {
        const whEl = document.getElementById('warehouse_id')
                  || document.getElementById('returnWarehouse')
                  || document.querySelector('[name="warehouse_id"]');
        return whEl ? String(whEl.value || '').trim() : '';
    }

    // v16 2B: reveal the Cash / Bank / Wallet picker only for an immediate refund
    const settleSel  = document.getElementById('prSettlement');
    const refundWrap = document.getElementById('prRefundWrap');
    function syncSettlement() {
        if (settleSel && refundWrap) refundWrap.classList.toggle('d-none', settleSel.value !== 'refund');
    }
    if (settleSel) {
        settleSel.addEventListener('change', syncSettlement);
        syncSettlement();
    }

    // 1. Supplier change -> Fetch POs (Delegated)
    document.addEventListener('change', function(e) {
        if (e.target && e.target.name === 'supplier_id') {
            let supplierId = e.target.value;
            if (poSelect) {
                poSelect.innerHTML = '';
                poSelect.add(new Option(poSelect.dataset.blankLabel || '— Return Without Bill —', ''));
                if (supplierId) {
                    fetch(`?ajax_action=get_pos&supplier_id=${encodeURIComponent(supplierId)}`)
                        .then(res => res.json())
                        .then(data => {
                            data.forEach(po => {
                                poSelect.add(new Option(`${po.po_number} (${po.po_date})`, String(po.id))); // fix SEC-12: no HTML parsing
                            });
                        }).catch(err => console.error("AJAX Error:", err));
                }
            }
        }
    });

    // 2. PO or Warehouse change -> Auto-fill Items (Delegated)
    document.addEventListener('change', function(e) {
        if (e.target && (e.target.name === 'purchase_order_id' || e.target.name === 'warehouse_id')) {
            let poId = poSelect ? poSelect.value : '';
            let warehouseId = getReturnWarehouseId();
            
            if (poId && tbody) {
                fetch(`?ajax_action=get_po_items&po_id=${encodeURIComponent(poId)}&warehouse_id=${encodeURIComponent(warehouseId)}`)
                    .then(res => res.json())
                    .then(data => {
                        tbody.innerHTML = ''; // Clear rows
                        data.forEach(item => {
                            let maxReturn = Math.min(parseFloat(item.eligible_qty), parseFloat(item.current_stock));
                            let taxInput = showTax ? `<td><input type="number" step="0.01" name="tax_amount[]" class="form-control item-tax" value="${item.tax_amount}" readonly></td>` : '';
                            let discInput = showDisc ? `<td><input type="number" step="0.01" name="discount_amount[]" class="form-control item-disc" value="${item.discount_amount}" readonly></td>` : '';
                            
                            let row = `<tr>
                                <td>
                                    <input type="hidden" name="product_id[]" value="${item.product_id}">
                                    <input type="text" class="form-control" value="${escHtml(item.name)} (${escHtml(item.sku)})" readonly>
                                    <small class="text-muted d-block mt-1">Purchased Qty: ${item.po_qty} | Stock: ${item.current_stock}</small>
                                </td>
                                <td><input type="number" step="0.01" name="quantity[]" class="form-control return-qty" max="${maxReturn}" placeholder="Max: ${maxReturn}"></td>
                                <td><input type="number" step="0.01" name="unit_price[]" class="form-control unit-cost" value="${item.cost_price}" readonly></td>
                                ${taxInput}
                                ${discInput}
                                <td><input type="number" step="0.01" name="subtotal[]" class="form-control line-total" value="0.00" readonly></td>
                                <td><button type="button" class="btn btn-danger btn-sm remove-row"><i class="bi bi-x"></i></button></td>
                            </tr>`;
                            tbody.insertAdjacentHTML('beforeend', row);
                        });
                        calculateGrandTotal();
                    }).catch(err => console.error("AJAX Error:", err));
            }
        }
    });

    function recalcReturnRow(row) {
        if (!row) return;
        let qtyInput = row.querySelector('.return-qty');
        let qty = qtyInput ? (parseFloat(qtyInput.value) || 0) : 0;
        let maxAttr = qtyInput ? qtyInput.getAttribute('max') : null;
        let max = maxAttr !== null && maxAttr !== '' ? parseFloat(maxAttr) : Infinity;

        if (qty > max && max > 0) {
            qty = max;
            qtyInput.value = max;
        }

        let costInput = row.querySelector('.unit-cost');
        let cost = costInput ? (parseFloat(costInput.value) || 0) : 0;
        
        let taxInput = row.querySelector('.item-tax');
        let tax = showTax && taxInput ? (parseFloat(taxInput.value) || 0) : 0;
        
        let discInput = row.querySelector('.item-disc');
        let disc = showDisc && discInput ? (parseFloat(discInput.value) || 0) : 0;

        let lineTotal = (qty * cost) + tax - disc;
        let lineTotalInput = row.querySelector('.line-total');
        if (lineTotalInput) {
            lineTotalInput.value = lineTotal >= 0 ? lineTotal.toFixed(2) : '0.00';
        }
        calculateGrandTotal();
    }

    // 3. Line Total Calculation (Delegated)
    document.addEventListener('input', function(e) {
        if (e.target && (e.target.classList.contains('return-qty') || e.target.classList.contains('unit-cost') || e.target.classList.contains('item-tax') || e.target.classList.contains('item-disc'))) {
            recalcReturnRow(e.target.closest('tr'));
        }
    });

    // ── Fixed Body Portal Product Search for Manual Return Rows ─────────────
    const portal = document.createElement('ul');
    portal.id = 'prProductPortal';
    portal.setAttribute('role', 'listbox');
    document.body.appendChild(portal);

    let activeInput = null;
    let activeRow   = null;
    let activeItems = [];
    let activeIdx   = -1;
    let debounceId  = null;
    let fetchCtrl   = null;

    function closePortal() {
        clearTimeout(debounceId);
        if (fetchCtrl) {
            fetchCtrl.abort();
            fetchCtrl = null;
        }
        portal.style.display = 'none';
        portal.replaceChildren();
        activeInput = null;
        activeRow   = null;
        activeItems = [];
        activeIdx   = -1;
    }

    function repositionPortal() {
        if (!activeInput || portal.style.display === 'none') return;
        const rect = activeInput.getBoundingClientRect();
        if (rect.width === 0 && rect.height === 0) {
            closePortal();
            return;
        }
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const width = Math.min(vw - 16, Math.max(rect.width, 320));
        const left = Math.max(8, Math.min(rect.left, vw - width - 8));
        const spaceBelow = vh - rect.bottom - 10;
        const spaceAbove = rect.top - 10;

        portal.style.width = width + 'px';
        portal.style.left  = left + 'px';

        if (spaceBelow >= 140 || spaceBelow >= spaceAbove) {
            portal.style.top       = (rect.bottom + 3) + 'px';
            portal.style.bottom    = 'auto';
            portal.style.maxHeight = Math.max(110, Math.min(250, spaceBelow)) + 'px';
        } else {
            portal.style.top       = 'auto';
            portal.style.bottom    = (vh - rect.top + 3) + 'px';
            portal.style.maxHeight = Math.max(110, Math.min(250, spaceAbove)) + 'px';
        }
    }

    function setActiveIndex(nextIdx) {
        const nodes = portal.querySelectorAll('.pr-item');
        nodes.forEach(n => n.classList.remove('active'));
        activeIdx = nextIdx;
        if (activeIdx >= 0 && nodes[activeIdx]) {
            nodes[activeIdx].classList.add('active');
            nodes[activeIdx].scrollIntoView({ block: 'nearest' });
        }
    }

    function selectReturnProduct(row, input, prod) {
        if (!row || !input || !prod) return;
        input.value = prod.name || '';
        const pidFld = row.querySelector('.product-id-field');
        if (pidFld) pidFld.value = prod.id || '';

        const costInp = row.querySelector('.unit-cost');
        const baseCost = parseFloat(prod.base_purchase_cost ?? prod.base_cost_price ?? prod.cost_price ?? 0);
        if (costInp) costInp.value = baseCost.toFixed(2);

        const stockFld = row.querySelector('.stock-display');
        const stockVal = parseFloat(prod.current_stock ?? 0);
        if (stockFld) {
            stockFld.textContent = 'Stock: ' + stockVal.toLocaleString('en-PK', { maximumFractionDigits: 2 })
                + (prod.base_uom_abbr ? ' ' + prod.base_uom_abbr : '');
        }

        closePortal();
        recalcReturnRow(row);
    }

    function renderPortal(input, row, data) {
        if (!document.body.contains(input)) {
            closePortal();
            return;
        }
        activeInput = input;
        activeRow   = row;
        activeItems = Array.isArray(data) ? data : [];
        activeIdx   = -1;

        if (!activeItems.length) {
            const emptyLi = document.createElement('li');
            emptyLi.className = 'px-3 py-2 text-muted small';
            emptyLi.textContent = 'No matching products found.';
            portal.replaceChildren(emptyLi);
            portal.style.display = 'block';
            repositionPortal();
            return;
        }

        const frag = document.createDocumentFragment();
        activeItems.forEach((prod, idx) => {
            const li = document.createElement('li');
            li.className = 'pr-item';
            li.setAttribute('role', 'option');

            const topRow = document.createElement('div');
            topRow.className = 'd-flex justify-content-between align-items-center gap-2';

            const nameSpan = document.createElement('span');
            nameSpan.className = 'fw-600 small text-truncate';
            nameSpan.textContent = prod.name || '';

            const stockVal = parseFloat(prod.current_stock ?? 0);
            const stockBadge = document.createElement('span');
            stockBadge.className = stockVal > 0 ? 'badge bg-success-subtle text-success border border-success-subtle' : 'badge bg-secondary-subtle text-secondary border border-secondary-subtle';
            stockBadge.style.fontSize = '.7rem';
            stockBadge.textContent = 'Stock: ' + stockVal.toLocaleString('en-PK', { maximumFractionDigits: 2 })
                + (prod.base_uom_abbr ? ' ' + prod.base_uom_abbr : '');

            topRow.replaceChildren(nameSpan, stockBadge);

            const metaDiv = document.createElement('div');
            metaDiv.className = 'text-muted';
            metaDiv.style.fontSize = '.74rem';
            const baseCost = parseFloat(prod.base_purchase_cost ?? prod.base_cost_price ?? prod.cost_price ?? 0);
            metaDiv.textContent = `${prod.sku || 'No SKU'} · Cost: PKR ${baseCost.toFixed(2)}/${prod.base_uom_name || 'unit'}`;

            li.replaceChildren(topRow, metaDiv);
            li.addEventListener('mouseenter', () => setActiveIndex(idx));
            li.addEventListener('mousedown', (e) => {
                e.preventDefault();
                selectReturnProduct(row, input, prod);
            });
            frag.appendChild(li);
        });

        portal.replaceChildren(frag);
        portal.style.display = 'block';
        repositionPortal();
    }

    function queryProducts(input) {
        const row = input.closest('tr');
        if (!row) return;
        const q    = input.value.trim();
        const whId = getReturnWarehouseId();

        if (fetchCtrl) fetchCtrl.abort();
        fetchCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;

        const url = `../sales/product_lookup.php?mode=purchase&q=${encodeURIComponent(q)}&warehouse_id=${encodeURIComponent(whId)}`;
        const fetchOpts = {
            credentials: 'same-origin',
            headers: {
                'X-CSRF-Token': prCsrfToken,
                'X-Requested-With': 'XMLHttpRequest'
            }
        };
        if (fetchCtrl) fetchOpts.signal = fetchCtrl.signal;

        fetch(url, fetchOpts)
            .then(res => {
                if (!res.ok) throw new Error(`HTTP ${res.status}: ${res.statusText}`);
                return res.json();
            })
            .then(data => {
                if (document.activeElement === input) {
                    renderPortal(input, row, data);
                }
            })
            .catch(err => {
                if (err && err.name === 'AbortError') return;
                console.error('Product lookup failed:', err);
            });
    }

    if (tbody) {
        tbody.addEventListener('focusin', (e) => {
            if (!e.target.classList || !e.target.classList.contains('product-search')) return;
            queryProducts(e.target);
        });

        tbody.addEventListener('click', (e) => {
            if (!e.target.classList || !e.target.classList.contains('product-search')) return;
            if (portal.style.display === 'none' || activeInput !== e.target) {
                queryProducts(e.target);
            }
        });

        tbody.addEventListener('input', (e) => {
            if (!e.target.classList || !e.target.classList.contains('product-search')) return;
            const input = e.target;
            const row   = input.closest('tr');
            if (row) {
                const pidField = row.querySelector('.product-id-field');
                if (pidField) pidField.value = '';
            }
            clearTimeout(debounceId);
            debounceId = setTimeout(() => queryProducts(input), 150);
        });

        tbody.addEventListener('keydown', (e) => {
            if (!e.target.classList || !e.target.classList.contains('product-search')) return;
            const input = e.target;
            const row   = input.closest('tr');

            if (e.key === 'Escape') {
                e.stopPropagation();
                closePortal();
                return;
            }
            if (e.key === 'ArrowDown' && portal.style.display !== 'none' && activeItems.length) {
                e.preventDefault();
                setActiveIndex((activeIdx + 1) % activeItems.length);
                return;
            }
            if (e.key === 'ArrowUp' && portal.style.display !== 'none' && activeItems.length) {
                e.preventDefault();
                setActiveIndex((activeIdx - 1 + activeItems.length) % activeItems.length);
                return;
            }
            if (e.key === 'Enter') {
                e.preventDefault();
                if (portal.style.display !== 'none' && activeItems.length) {
                    const chosen = activeItems[activeIdx >= 0 ? activeIdx : 0];
                    selectReturnProduct(row, input, chosen);
                } else {
                    queryProducts(input);
                }
            }
        });
    }

    document.addEventListener('mousedown', (e) => {
        if (portal.style.display === 'none') return;
        if (portal.contains(e.target) || e.target === activeInput) return;
        closePortal();
    });

    document.addEventListener('scroll', repositionPortal, true);
    window.addEventListener('resize', repositionPortal);

    // 4. Delegated Manual Row Adder & Remover
    document.addEventListener('click', function(e) {
        // Add Row
        let addBtn = e.target.closest('#addReturnLine');
        if (addBtn) {
            let tplNode = document.getElementById('blankRowTemplate');
            if (tplNode && tbody) {
                tbody.insertAdjacentHTML('beforeend', tplNode.innerHTML);
            }
        }
        
        // Remove Row
        let removeBtn = e.target.closest('.remove-row');
        if (removeBtn) {
            let row = removeBtn.closest('tr');
            if (row) {
                if (activeRow === row) closePortal();
                row.remove();
                calculateGrandTotal();
            }
        }
    });

    // 5. Bootstrap Modal Lifecycle Hooks for Auto-Init
    if (modal) {
        modal.addEventListener('shown.bs.modal', function() {
            if (tbody && tbody.children.length === 0 && poSelect && !poSelect.value) {
                let addBtn = document.getElementById('addReturnLine');
                if (addBtn) addBtn.click();
            }
        });
        
        modal.addEventListener('hidden.bs.modal', function() {
            closePortal();
            if (poSelect && !poSelect.value && tbody) {
                tbody.innerHTML = '';
                calculateGrandTotal();
            }
        });
    }

    function calculateGrandTotal() {
        let gt = 0;
        document.querySelectorAll('.line-total').forEach(function(input) {
            gt += parseFloat(input.value) || 0;
        });
        let display = document.getElementById('returnGrandTotal') || document.getElementById('grandTotalDisplay');
        if (display) {
            display.textContent = 'Rs ' + gt.toFixed(2);
        }
    }
});
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
