<?php
/**
 * includes/opening_stock_helper.php — Atomic one-time Opening Stock engine.
 *
 * Shared by Inventory modal (modules/inventory/index.php) and Master Product
 * creation (modules/products/save.php). Enforces strictly ONE opening stock
 * entry per (company_id, product_id), deterministic lock ordering, calendar /
 * future / closed-period checks, Law 2 feature gates, and audit parity.
 */
declare(strict_types=1);

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/accounting_engine.php';
require_once __DIR__ . '/settings_helpers.php';

/**
 * Record one-time opening stock for a product inside an active PDO transaction.
 *
 * @param array{
 *   warehouse_id?: int,
 *   entry_uom_id?: int,
 *   unit_cost?: ?float,
 *   opening_date?: ?string,
 *   notes?: ?string,
 *   source?: string
 * } $opts
 * @return array{
 *   ledger_id: int,
 *   journal_id: ?int,
 *   base_qty: float,
 *   unit_cost: float,
 *   value: float,
 *   product_name: string,
 *   warehouse_id: int,
 *   cost_given: bool
 * }
 */
function post_opening_stock(PDO $pdo, int $cid, int $uid, int $product_id, float $qty, array $opts = []): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('post_opening_stock() must run inside an active database transaction.');
    }
    if ($product_id <= 0) {
        throw new RuntimeException('Choose a product.');
    }
    if (!is_finite($qty) || $qty <= 0) {
        throw new RuntimeException('Enter a quantity greater than 0.');
    }

    $opening_date = trim((string)($opts['opening_date'] ?? ''));
    if ($opening_date === '') {
        $opening_date = date('Y-m-d');
    }
    if (!is_valid_calendar_date($opening_date)) {
        throw new RuntimeException('Opening date "' . $opening_date . '" is not a valid calendar date.');
    }
    assert_not_future($opening_date);
    assert_period_open($pdo, $cid, $opening_date);

    $cost_given = array_key_exists('unit_cost', $opts) && $opts['unit_cost'] !== null;
    $unit_cost  = $cost_given ? (float)$opts['unit_cost'] : null;
    if ($cost_given && (!is_finite($unit_cost) || $unit_cost < 0)) {
        throw new RuntimeException('Unit cost cannot be negative.');
    }

    // Resolve and lock target warehouse (Law 2: warehouse_multi OFF always uses default active warehouse)
    $multi_wh = !empty(feature_flag($cid, 'warehouse_multi'));
    $wh_id    = $multi_wh ? (int)($opts['warehouse_id'] ?? 0) : 0;
    if ($wh_id <= 0) {
        $dw = $pdo->prepare('SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1');
        $dw->execute([$cid]);
        $wh_id = (int)$dw->fetchColumn();
        if ($wh_id <= 0) {
            throw new RuntimeException('No active default warehouse found.');
        }
    }
    assert_tenant_warehouse($pdo, $cid, $wh_id);

    $whLock = $pdo->prepare('SELECT id, name, is_active FROM warehouses WHERE id = ? AND company_id = ? FOR UPDATE');
    $whLock->execute([$wh_id, $cid]);
    $whRow = $whLock->fetch(PDO::FETCH_ASSOC);
    if (!$whRow || (int)$whRow['is_active'] !== 1) {
        throw new RuntimeException('Selected warehouse is inactive or not found.');
    }

    // Lock product before checking duplicate opening to serialize concurrent requests without gap-locking stock_levels
    $pLock = $pdo->prepare('SELECT id, name, cost_price, price_basis FROM products WHERE id = ? AND company_id = ? AND is_active = 1 FOR UPDATE');
    $pLock->execute([$product_id, $cid]);
    $prod = $pLock->fetch(PDO::FETCH_ASSOC);
    if (!$prod) {
        throw new RuntimeException('Product not found.');
    }
    $pname = (string)$prod['name'];

    // P2-6: strictly ONE opening stock entry per (company_id, product_id) ever (no setup-window bypass).
    // FOR UPDATE locking read guarantees InnoDB sees committed rows from concurrent requests under REPEATABLE READ.
    $dupOpen = $pdo->prepare("SELECT 1 FROM stock_ledger WHERE company_id = ? AND product_id = ? AND type = 'opening' LIMIT 1 FOR UPDATE");
    $dupOpen->execute([$cid, $product_id]);
    if ($dupOpen->fetchColumn()) {
        throw new RuntimeException('"' . $pname . '" already has opening stock. Use Quick Stock Adjustment for later changes.');
    }

    // Packaging conversion (Law 2: packaging_uom OFF ignores any submitted entry_uom_id)
    $convStmt = $pdo->prepare('SELECT to_uom_id, factor FROM product_uom_conversions WHERE product_id = ? AND company_id = ? ORDER BY id ASC');
    $convStmt->execute([$product_id, $cid]);
    $convs = $convStmt->fetchAll(PDO::FETCH_ASSOC);

    $pack_on      = !empty(feature_flag($cid, 'packaging_uom'));
    $entry_uom_id = $pack_on ? (int)($opts['entry_uom_id'] ?? 0) : 0;
    $used_pack    = false;
    $entry_factor = 1.0;
    if ($pack_on && $entry_uom_id > 0) {
        foreach ($convs as $c) {
            if ((int)$c['to_uom_id'] === $entry_uom_id && (float)$c['factor'] > 0) {
                $used_pack    = true;
                $entry_factor = max(1.0, (float)$c['factor']);
                break;
            }
        }
    }

    $base_qty = $used_pack ? ($qty * $entry_factor) : $qty;
    if (!is_finite($base_qty) || $base_qty <= 0) {
        throw new RuntimeException('Enter a quantity greater than 0.');
    }

    // Caution 2: explicit base-unit cost normalization & blank-cost fallback
    if ($cost_given) {
        $base_unit_cost = ($used_pack && $unit_cost > 0) ? ($unit_cost / $entry_factor) : (float)$unit_cost;
    } else {
        $cat_cost = (float)($prod['cost_price'] ?? 0);
        if ((string)($prod['price_basis'] ?? 'base') === 'packaging' && !empty($convs)) {
            $max_factor = 1.0;
            foreach ($convs as $c) {
                if ((float)$c['factor'] > $max_factor) {
                    $max_factor = (float)$c['factor'];
                }
            }
            if ($max_factor > 1.0) {
                $cat_cost = $cat_cost / $max_factor;
            }
        }
        if ($cat_cost <= 0) {
            throw new RuntimeException(
                'Enter an Opening Unit Cost for "' . $pname . '" (Trade Cost is 0, or enter 0 explicitly for free stock).'
            );
        }
        $base_unit_cost = $cat_cost;
    }

    $notes_raw = trim((string)($opts['notes'] ?? ''));
    $notes     = $notes_raw !== '' ? mb_substr($notes_raw, 0, 500) : 'Opening stock';
    $source    = trim((string)($opts['source'] ?? 'inventory_modal')) ?: 'inventory_modal';

    $ledger_id = post_stock_movement(
        $pdo,
        $product_id,
        $wh_id,
        'opening',
        $base_qty,
        0.0,
        'manual',
        null,
        [
            'unit_cost'  => $base_unit_cost,
            'date'       => $opening_date,
            'notes'      => $notes,
            'created_by' => $uid,
        ]
    );

    $cost  = last_stock_movement_cost();
    $value = round($base_qty * round($cost, 4), 4);
    $je    = null;

    $ob_lines = [];
    if ($value >= 0.00005) {
        $acc = require_accounts($pdo, $cid, ['1300', '3100']);
        $ob_lines = [
            ['account_id' => $acc['1300'], 'entity_type' => 'none', 'entity_id' => null, 'debit' => $value, 'credit' => 0.0, 'memo' => 'Opening stock'],
            ['account_id' => $acc['3100'], 'entity_type' => 'none', 'entity_id' => null, 'debit' => 0.0, 'credit' => $value, 'memo' => 'Opening Balance Equity'],
        ];
    }
    $ob_lines = array_merge($ob_lines, stock_adjust_lines($pdo, $cid));
    if ($ob_lines) {
        $je = postJournalEntry($pdo, $cid, $opening_date, 'opening_stock', (int)$ledger_id, 'Opening stock — ' . $pname, $ob_lines, $uid);
    }

    audit_event(
        $pdo,
        $cid,
        $uid,
        'opening_stock',
        'product',
        $product_id,
        null,
        [
            'source'       => $source,
            'warehouse_id' => $wh_id,
            'qty'          => $base_qty,
            'unit_cost'    => $cost,
            'value'        => $value,
            'ledger_id'    => (int)$ledger_id,
            'journal_id'   => $je,
            'opening_date' => $opening_date,
        ]
    );

    return [
        'ledger_id'    => (int)$ledger_id,
        'journal_id'   => $je,
        'base_qty'     => $base_qty,
        'unit_cost'    => $cost,
        'value'        => $value,
        'product_name' => $pname,
        'warehouse_id' => $wh_id,
        'cost_given'   => $cost_given,
    ];
}
