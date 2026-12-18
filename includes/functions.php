<?php
/**
 * functions.php — Shared helper functions
 *
 * Includes:
 *  - post_stock_movement()                           Atomic ledger + balance update
 *  - create_default_branch_and_warehouse()           Onboarding helper
 *  - create_owner_role()                             Onboarding helper
 *  - activate_package()                              Tier/module enablement
 *  - seed_demo_company()                             End-to-end demo seeder
 */

declare(strict_types=1);

require_once __DIR__ . '/settings_helpers.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/wht_helper.php';   // v13.6 P3-7 shared WHT engine

/**
 * Checks if a customer's projected balance exceeds their credit limit.
 * 
 * @param PDO $pdo
 * @param int $customer_id
 * @param int $company_id Strict tenant isolation
 * @param float $invoice_balance_due Exact net amount scheduled to increase balance
 * @return string 'allow' or 'block'
 */
function check_credit_limit(PDO $pdo, int $customer_id, int $company_id, float $new_amount, int $exclude_so_id = 0): array
{
    if (!feature_flag($company_id, 'credit_limit_enforcement')) {
        return ['status' => 'allow'];
    }

    $inTx = $pdo->inTransaction();
    $stmt = $pdo->prepare(
        'SELECT credit_limit, balance FROM customers WHERE id = ? AND company_id = ? LIMIT 1'
        . ($inTx ? ' FOR UPDATE' : '')
    );
    $stmt->execute([$customer_id, $company_id]);
    $cust = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$cust || $cust['credit_limit'] === null) {
        return ['status' => 'allow'];
    }
    $limit = $cust['credit_limit'];

    $exp      = customer_credit_exposure($pdo, $customer_id, $company_id, $exclude_so_id);
    $ar       = $inTx ? round((float)$cust['balance'], 2) : $exp['ar'];
    $projected = round($ar + $exp['open_so'] + $new_amount, 2);
    if ($projected > (float)$limit + 0.005) {
        // Users with credit_override permission get a warning instead of a block
        $status = user_can('customers.credit_override') ? 'warn' : 'block';
        return ['status' => $status, 'limit' => $limit, 'projected' => $projected,
                'ar' => $ar, 'open_so' => $exp['open_so']];
    }
    return ['status' => 'allow', 'projected' => $projected];
}

/** WF-07: throw on block, return a warning string on override, null when allowed. */
function enforce_credit_limit(PDO $pdo, int $company_id, ?int $customer_id, float $amount, int $exclude_so_id = 0): ?string
{
    if (empty($customer_id) || $amount <= 0) {
        return null;
    }
    $r = check_credit_limit($pdo, (int)$customer_id, $company_id, $amount, $exclude_so_id);
    if ($r['status'] === 'allow') {
        return null;
    }
    $msg = sprintf('Credit limit exceeded (limit: %s, projected exposure: %s incl. open orders)',
                   number_format((float)$r['limit'], 2), number_format((float)$r['projected'], 2));
    if ($r['status'] === 'block') {
        throw new RuntimeException($msg . '.');
    }
    return $msg . ' — allowed via credit override permission.';
}

/**
 * Fix WF-07: live exposure = GL 1200 balance for the customer (single source of truth)
 * + the not-yet-invoiced remainder of open sales orders (net of WHT).
 */
function customer_credit_exposure(PDO $pdo, int $customer_id, int $company_id, int $exclude_so_id = 0): array
{
    $ar = $pdo->prepare(
        "SELECT COALESCE(SUM(l.debit - l.credit), 0)
           FROM journal_entry_lines l
           JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id AND a.account_code = '1200'
          WHERE l.company_id = ? AND l.entity_type = 'customer' AND l.entity_id = ?"
    );
    $ar->execute([$company_id, $customer_id]);
    $so = $pdo->prepare(
        "SELECT COALESCE(SUM(GREATEST(soi.qty - soi.invoiced_qty, 0) / soi.qty
                            * (soi.line_total - (CASE WHEN ? = 'net'
                                    THEN soi.line_total / (1 + (COALESCE(soi.gst_percent, 0) + COALESCE(soi.further_tax_percent, 0)) / 100)
                                    ELSE soi.line_total END) * COALESCE(soi.wht_percent, 0) / 100)), 0)
           FROM sales_orders so
           JOIN sales_order_items soi ON soi.sales_order_id = so.id
          WHERE so.company_id = ? AND so.customer_id = ? AND so.id <> ?
            AND so.status IN ('confirmed', 'partially_invoiced') AND soi.qty > 0"
    );
    $so->execute([company_wht_base($pdo, $company_id), $company_id, $customer_id, $exclude_so_id]);   // v13.6: WHT base aware
    return ['ar' => round((float)$ar->fetchColumn(), 2), 'open_so' => round((float)$so->fetchColumn(), 2)];
}

// ---------------------------------------------------------------------------
// post_stock_movement
// ---------------------------------------------------------------------------
/**
 * Record a stock movement atomically: insert into stock_ledger and upsert
 * stock_levels within a single PDO transaction.
 *
 * @param  PDO    $pdo
 * @param  int    $product_id
 * @param  int    $warehouse_id
 * @param  string $type         One of the ENUM values in stock_ledger.type
 * @param  float  $qty_in       Quantity received / added (0 if outbound)
 * @param  float  $qty_out      Quantity issued / removed (0 if inbound)
 * @param  string $ref_type     Reference document type, e.g. 'invoice'
 * @param  int|null $ref_id     ID of the reference document (nullable)
 * @param  array  $extra        Optional: ['unit_cost', 'notes', 'created_by']
 * @return int                  New stock_ledger.id
 * @throws RuntimeException     On any DB failure (transaction is rolled back)
 */
if (!defined('MDMS_STOCK_EPS')) {
    define('MDMS_STOCK_EPS', 0.00005);
}

/** v12 DB-02: the nominal (4-dp) unit cost of the last post_stock_movement() — use it for COGS lines.
 *  v14: any difference between the row's actual ledger value and qty x this cost (zero-qty sweep,
 *  purchase-price variance, negative-stock true-up) is queued; callers append stock_adjust_lines(). */
function last_stock_movement_cost(): float
{
    return (float)($GLOBALS['__mdms_last_move_cost'] ?? 0.0);
}

function post_stock_movement(
    PDO     $pdo,
    int     $product_id,
    int     $warehouse_id,
    string  $type,
    float   $qty_in,
    float   $qty_out,
    string  $ref_type,
    ?int    $ref_id,
    array   $extra = []
): int {
    // Derive company_id from the product record
    $stmt = $pdo->prepare('SELECT company_id FROM products WHERE id = ? LIMIT 1');
    $stmt->execute([$product_id]);
    $product = $stmt->fetch();
    if (!$product) {
        throw new RuntimeException("post_stock_movement: product_id {$product_id} not found.");
    }
    $company_id = (int) $product['company_id'];
    if (!empty($_SESSION['company_id']) && (int)$_SESSION['company_id'] !== $company_id) {
        throw new RuntimeException('post_stock_movement: product does not belong to the current company.');
    }

    // Phase 9 Defensive Fallback: If no warehouse is provided, force resolution
    // to the company's active default warehouse. This prevents a zero/null
    // warehouse_id from silently writing to an invalid ledger partition.
    if ($warehouse_id <= 0) {
        $stmtWH = $pdo->prepare(
            'SELECT id FROM warehouses WHERE company_id = ? AND is_default = 1 AND is_active = 1 LIMIT 1'
        );
        $stmtWH->execute([$company_id]);
        $defWh = $stmtWH->fetchColumn();
        if (!$defWh) {
            throw new RuntimeException(
                "post_stock_movement: No active default warehouse found for company {$company_id}."
            );
        }
        $warehouse_id = (int)$defWh;
    }

    // Fix FIN-03: only values allowed by the stock_ledger.type ENUM
    $allowed_types = ['purchase_in','sale_out','adjustment_in','adjustment_out','transfer_in','transfer_out','return_in','return_out','opening'];
    if (!in_array($type, $allowed_types, true)) {
        throw new RuntimeException("post_stock_movement: invalid movement type '{$type}'.");
    }
    if ($qty_in < 0 || $qty_out < 0 || ($qty_in == 0.0 && $qty_out == 0.0)) {
        throw new RuntimeException('post_stock_movement: quantities must be positive.');
    }

    // Fix SEC-04: the warehouse must belong to the same tenant as the product
    $whChk = $pdo->prepare('SELECT 1 FROM warehouses WHERE id = ? AND company_id = ? LIMIT 1');
    $whChk->execute([$warehouse_id, $company_id]);
    if (!$whChk->fetchColumn()) {
        throw new RuntimeException('post_stock_movement: warehouse does not belong to this company.');
    }

    // Correction #8: hook into any existing parent transaction rather than
    // starting a nested one (PDO does not support nested transactions).
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }
    try {
        // 1. Get or create the stock_levels row — lock it for update
        $stmt = $pdo->prepare(
            'SELECT id, qty_on_hand
             FROM   stock_levels
             WHERE  product_id = ? AND warehouse_id = ?
             FOR UPDATE'
        );
        $stmt->execute([$product_id, $warehouse_id]);
        $level = $stmt->fetch();

        if ($level) {
            $current_qty  = (float) $level['qty_on_hand'];
            $level_id     = (int)   $level['id'];
        } else {
            // Create the stock_levels row at 0 if it doesn't exist yet
            $ins = $pdo->prepare(
                'INSERT INTO stock_levels (company_id, product_id, warehouse_id, qty_on_hand)
                 VALUES (?, ?, ?, 0.0000)'
            );
            $ins->execute([$company_id, $product_id, $warehouse_id]);
            $level_id    = (int) $pdo->lastInsertId();
            $current_qty = 0.0;
        }

        $balance_after = $current_qty + $qty_in - $qty_out;

        // v14 FIN-M3: business date of the movement (= document date); never in the future, and an
        // outflow may not be back-dated across a later costed receipt (historical valuation would break).
        $move_date = (string)($extra['date'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $move_date)) {
            $move_date = date('Y-m-d');
        }
        if ($move_date > date('Y-m-d')) {
            throw new RuntimeException('The date ' . date('d-M-Y', strtotime($move_date)) . ' is in the future. Stock can only be moved up to today.');
        }
        if ($qty_out > 0 && $move_date < date('Y-m-d') && in_array($type, ['sale_out', 'adjustment_out', 'return_out'], true)) {
            $lt = $pdo->prepare("SELECT MAX(movement_date) FROM stock_ledger WHERE company_id = ? AND product_id = ? AND qty_in > 0
                                    AND type IN ('purchase_in','opening','adjustment_in','return_in') AND movement_date > ?");
            $lt->execute([$company_id, $product_id, $move_date]);
            $later = $lt->fetchColumn();
            if ($later) {
                $nm = $pdo->prepare('SELECT name FROM products WHERE id = ?');
                $nm->execute([$product_id]);
                throw new RuntimeException('"' . (string)$nm->fetchColumn() . '" received stock on ' . date('d-M-Y', strtotime((string)$later))
                    . ', after ' . date('d-M-Y', strtotime($move_date)) . '. Back-dated stock-outs before a later receipt are not allowed — use a date on or after '
                    . date('d-M-Y', strtotime((string)$later)) . '.');
            }
        }

        // v12 INV-03: engine-level negative-stock guard (opt-in override per company)
        if ($balance_after < -MDMS_STOCK_EPS) {
            if (!function_exists('feature_flag')) {
                require_once __DIR__ . '/settings_helpers.php';
            }
            if (!feature_flag($company_id, 'allow_negative_stock')) {
                $nm = $pdo->prepare('SELECT name FROM products WHERE id = ?');
                $nm->execute([$product_id]);
                // v14 T1-L3: plain wording for shopkeepers
                throw new RuntimeException('Insufficient stock for "' . (string)$nm->fetchColumn() . '": only '
                    . rtrim(rtrim(number_format(max(0, $current_qty), 4, '.', ''), '0'), '.') . ' units in stock — you cannot remove '
                    . rtrim(rtrim(number_format($qty_out, 4, '.', ''), '0'), '.') . '.');
            }
        }

        // v12 DB-02: moving-average costing. The product row is locked so concurrent
        // movements of the same product serialise; every ledger row carries the exact
        // cost the GL used, so GL 1300 == SUM((qty_in - qty_out) * unit_cost) holds.
        if (!function_exists('product_base_unit_cost')) {
            require_once __DIR__ . '/accounting_engine.php';
        }
        $pl = $pdo->prepare('SELECT avg_cost FROM products WHERE id = ? AND company_id = ? FOR UPDATE');
        $pl->execute([$product_id, $company_id]);
        $pl->fetch();
        $oq = $pdo->prepare('SELECT COALESCE(SUM(qty_on_hand), 0) FROM stock_levels WHERE product_id = ? AND company_id = ?');
        $oq->execute([$product_id, $company_id]);
        $old_qty = (float)$oq->fetchColumn();            // company-wide, before this move
        $old_avg = product_base_unit_cost($pdo, $company_id, $product_id);
        $explicit = isset($extra['unit_cost']) && $extra['unit_cost'] !== null;
        $costed_in = ['purchase_in', 'opening', 'adjustment_in', 'return_in'];
        if (in_array($type, $costed_in, true) || $type === 'return_out') {
            $unit_cost = $explicit ? (float)$extra['unit_cost'] : $old_avg;
        } else {
            // sale_out, adjustment_out, transfer_in/out: always the current moving average
            $unit_cost = $old_avg;
        }
        $unit_cost = round(max(0.0, $unit_cost), 4);           // nominal 4-dp cost the caller's GL uses
        $new_qty   = $old_qty + $qty_in - $qty_out;              // company-wide, after this move
        $net       = $qty_in - $qty_out;
        $row_nom   = round($net * $unit_cost, 4);                // nominal ledger value of this row
        $target    = $row_nom;                                   // actual ledger value of this row
        $contra    = '5110';
        $adj_memo  = '';
        $rem_val   = null;
        $remv = function () use ($pdo, $company_id, $product_id): float {
            $s = $pdo->prepare('SELECT COALESCE(SUM(ROUND((qty_in - qty_out) * COALESCE(unit_cost, 0), 4)), 0) FROM stock_ledger WHERE company_id = ? AND product_id = ?');
            $s->execute([$company_id, $product_id]);
            return round((float)$s->fetchColumn(), 4);
        };
        $new_avg = null;
        $is_transfer = in_array($type, ['transfer_in', 'transfer_out'], true);
        if (in_array($type, $costed_in, true) && $qty_in > 0) {
            if ($old_qty < -MDMS_STOCK_EPS) {
                // v14 FIN-H2: negative-stock cost true-up — the units sold short were costed at $old_avg;
                // re-cost them at this receipt's price (Dr/Cr 5000) and average only the positive remainder.
                $rem_val = $remv();
                $covered = min($qty_in, -$old_qty);
                if ($new_qty > MDMS_STOCK_EPS) {
                    $target  = round(round($new_qty * $unit_cost, 4) - $rem_val, 4);
                    $new_avg = $unit_cost;
                } elseif ($new_qty >= -MDMS_STOCK_EPS) {
                    $target  = round(-$rem_val, 4);
                    $new_avg = $unit_cost;
                } else {
                    $target  = round($row_nom + $covered * ($old_avg - $unit_cost), 4);
                }
                $contra = '5000'; $adj_memo = 'Negative-stock cost true-up';
            } else {
                if ($old_qty <= MDMS_STOCK_EPS) {
                    // v14 FIN-L1: restocking from zero — clear any sub-paisa residue left on the ledger
                    $rem_val = $remv();
                    if (abs($rem_val) >= 0.00005) {
                        $target = round($row_nom - $rem_val, 4);
                        $adj_memo = 'Inventory rounding sweep (restock from zero)';
                    }
                }
                $new_avg = $old_qty <= MDMS_STOCK_EPS
                    ? $unit_cost
                    : (($old_qty * $old_avg) + ($qty_in * $unit_cost)) / ($old_qty + $qty_in);
            }
        } elseif (!$is_transfer && $qty_out > 0 && $old_qty > MDMS_STOCK_EPS && abs($new_qty) <= MDMS_STOCK_EPS) {
            // v14 FIN-L1 / FIN-H1: the move empties the product — stamp the row so the ledger lands on exactly 0.0000
            $rem_val = $remv();
            $target  = round(-$rem_val, 4);
            if ($type === 'return_out' && empty($extra['sweep_contra'])) { $contra = '5000'; $adj_memo = 'Purchase price variance (return empties stock)'; }
            elseif (!empty($extra['sweep_contra'])) { $contra = (string)$extra['sweep_contra']; $adj_memo = 'Inventory rounding sweep (stock reversed out)'; }
            else { $adj_memo = 'Inventory rounding sweep (stock sold out)'; }
        } elseif ($type === 'return_out' && $qty_out > 0) {
            $remaining = $old_qty - $qty_out;
            if ($remaining > MDMS_STOCK_EPS) {
                $calc = (($old_qty * $old_avg) - ($qty_out * $unit_cost)) / $remaining;
                if ($calc > 0) {
                    $new_avg = $calc;
                } else {
                    // v14 FIN-H1: returned value exceeds the carrying value — remaining units carry 0 cost
                    $rem_val = $remv();
                    $target  = round(-$rem_val, 4);
                    $new_avg = 0.0;
                    $contra = '5000'; $adj_memo = 'Purchase price variance (return exceeds carrying value)';
                }
            }
        }
        if ($new_avg !== null) {
            $pdo->prepare('UPDATE products SET avg_cost = ? WHERE id = ? AND company_id = ?')
                ->execute([round($new_avg, 4), $product_id, $company_id]);
        }
        // v14 LAW 3: keep Σ ledger value = qty × 4-dp average to 0.0001 after every (non-transfer) move.
        // A 4-dp average cannot always express a blended cost exactly (e.g. 5,550 / 55 units); the sub-paisa
        // difference is pinned to 5110 Inventory Rounding in the caller's journal. Gaps larger than rounding
        // are never hidden here (integrity checks report them).
        if (!$is_transfer && $new_qty > MDMS_STOCK_EPS && abs($target - $row_nom) < 0.00005) {
            $avg_after = round($new_avg ?? $old_avg, 4);
            $pin = round(round($new_qty * $avg_after, 4) - ($rem_val ?? $remv()), 4);
            $gap = abs($pin - $row_nom);
            if ($gap >= 0.00005 && $gap <= 0.0002 + $new_qty * 0.0001) {
                $target = $pin; $contra = '5110'; $adj_memo = 'Inventory rounding (quantity × average cost)';
            }
        }
        // Row unit cost: the nominal cost, or (when the row carries an adjustment) the 8-dp cost
        // whose ROUND(qty * unit_cost, 4) equals the target value exactly.
        $row_cost = $unit_cost;
        $adj = round($target - $row_nom, 4);
        if (abs($adj) >= 0.00005 && abs($net) > MDMS_STOCK_EPS) {
            $row_cost = round($target / $net, 8);
            for ($k = 0; $k < 400 && round($net * $row_cost, 4) != round($target, 4); $k++) {
                $row_cost = round($row_cost + ((round($net * $row_cost, 4) < $target) === ($net > 0) ? 1e-8 : -1e-8), 8);
            }
            $GLOBALS['__mdms_inv_adjust'][] = ['amount' => $adj, 'contra' => $contra, 'memo' => $adj_memo ?: 'Inventory adjustment', 'product_id' => $product_id];
        }
        $GLOBALS['__mdms_last_move_cost'] = $unit_cost;

        // 2. Insert the immutable ledger entry
        $ledger = $pdo->prepare(
            'INSERT INTO stock_ledger
                (company_id, product_id, warehouse_id, type,
                 qty_in, qty_out, balance_after, unit_cost,
                 ref_type, ref_id, notes, created_by, movement_date)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $ledger->execute([
            $company_id,
            $product_id,
            $warehouse_id,
            $type,
            $qty_in,
            $qty_out,
            $balance_after,
            $row_cost,
            $ref_type,
            $ref_id,
            $extra['notes']       ?? ($extra['memo'] ?? null),
            $extra['created_by']  ?? null,
            $move_date,
        ]);
        $ledger_id = (int) $pdo->lastInsertId();

        // 3. Update the running balance
        $upd = $pdo->prepare(
            'UPDATE stock_levels SET qty_on_hand = ? WHERE id = ?'
        );
        $upd->execute([$balance_after, $level_id]);

        if ($ownTransaction) {
            $pdo->commit();
        }
        return $ledger_id;

    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException(
            $e->getMessage(),   // v14 T1-L3: no internal function name in the user-facing message
            (int) $e->getCode(),
            $e
        );
    }
}

// ---------------------------------------------------------------------------
// create_default_branch_and_warehouse
// ---------------------------------------------------------------------------
/**
 * Create the mandatory "HQ" branch and "Main Warehouse" for a new company.
 * Both records are flagged is_default = 1.
 *
 * @param  PDO $pdo
 * @param  int $company_id
 * @return array{branch_id: int, warehouse_id: int}
 */
function create_default_branch_and_warehouse(PDO $pdo, int $company_id): array
{
    // Branch
    $stmt = $pdo->prepare(
        'INSERT INTO branches (company_id, name, is_default, is_active)
         VALUES (?, ?, 1, 1)'
    );
    $stmt->execute([$company_id, 'Head Office']);
    $branch_id = (int) $pdo->lastInsertId();

    // Warehouse linked to that branch
    $stmt = $pdo->prepare(
        'INSERT INTO warehouses (company_id, branch_id, name, is_default, is_active)
         VALUES (?, ?, ?, 1, 1)'
    );
    $stmt->execute([$company_id, $branch_id, 'Main Warehouse']);
    $warehouse_id = (int) $pdo->lastInsertId();

    return compact('branch_id', 'warehouse_id');
}

// ---------------------------------------------------------------------------
// create_owner_role
// ---------------------------------------------------------------------------
/**
 * Create a system "Owner" role for the company, grant it EVERY permission
 * in the permissions table, and assign it to the given user.
 *
 * IMPORTANT: Run this only after 006_system.sql has seeded the permissions table.
 *
 * @param  PDO $pdo
 * @param  int $company_id
 * @param  int $user_id
 * @return int  New role id
 */
function create_owner_role(PDO $pdo, int $company_id, int $user_id): int
{
    // Create the role
    $stmt = $pdo->prepare(
        'INSERT INTO roles (company_id, name, description, is_system)
         VALUES (?, ?, ?, 1)'
    );
    $stmt->execute([
        $company_id,
        'Owner',
        'Company owner — full access to all permissions',
    ]);
    $role_id = (int) $pdo->lastInsertId();

    // Attach every permission in the global catalogue
    $permissions = $pdo->query('SELECT id FROM permissions')->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($permissions)) {
        $placeholders = implode(',', array_fill(0, count($permissions), '(?,?)'));
        $values       = [];
        foreach ($permissions as $perm_id) {
            $values[] = $role_id;
            $values[] = (int) $perm_id;
        }
        $pdo->prepare(
            "INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES {$placeholders}"
        )->execute($values);
    }

    // Assign role to user
    $pdo->prepare(
        'INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)'
    )->execute([$user_id, $role_id]);

    return $role_id;
}

// ---------------------------------------------------------------------------
// activate_package
// ---------------------------------------------------------------------------
/**
 * Enable all modules bundled in a given package for a company.
 * Uses INSERT ... ON DUPLICATE KEY UPDATE to safely upsert.
 *
 * @param  PDO    $pdo
 * @param  int    $company_id
 * @param  string $package_key  e.g. 'tier1', 'tier2', 'tier3'
 * @return int    Number of module rows processed
 * @throws RuntimeException if the package key is not found
 */
function activate_package(PDO $pdo, int $company_id, string $package_key): int
{
    // Phase 0 (TG-05): the packages table is the ONLY source of module bundles — no PHP arrays.
    $stmt = $pdo->prepare('SELECT module_keys FROM packages WHERE `key` = ? AND is_active = 1 LIMIT 1');
    $stmt->execute([$package_key]);
    $package = $stmt->fetch();
    if (!$package) {
        throw new RuntimeException("activate_package: package '{$package_key}' not found.");
    }
    $module_keys = json_decode((string)$package['module_keys'], true) ?: [];

    $valid_mods = array_flip($pdo->query('SELECT `key` FROM modules')->fetchAll(PDO::FETCH_COLUMN));
    $module_keys = array_values(array_filter($module_keys, static fn($k) => isset($valid_mods[(string)$k])));

    $pdo->prepare('UPDATE company_modules SET is_active = 0 WHERE company_id = ?')->execute([$company_id]);
    if (empty($module_keys)) {
        return 0;
    }

    $count = 0;
    $upsert = $pdo->prepare(
        'INSERT INTO company_modules (company_id, module_key, is_active)
         VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE is_active = 1, activated_at = CURRENT_TIMESTAMP'
    );
    foreach ($module_keys as $key) {
        $upsert->execute([$company_id, $key]);
        $count++;
    }
    return $count;
}

// ---------------------------------------------------------------------------
// seed_demo_company
// ---------------------------------------------------------------------------
/**
 * End-to-end demo company seeder. Creates one company with Tier 1 modules,
 * a default branch & warehouse, a base UOM, an owner user, and an Owner role.
 *
 * Returns a summary array of all created IDs for verification.
 *
 * @param  PDO $pdo
 * @return array
 */
function seed_demo_company(PDO $pdo): array
{
    $pdo->beginTransaction();
    try {
        // ── 1. Company ────────────────────────────────────────────────────
        $stmt = $pdo->prepare(
            'INSERT INTO companies
                (name, slug, email, phone, country, currency, package_key, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            'Demo Traders Ltd.',
            'demo-traders-ltd',
            'admin@demotradersltd.com',
            '+92-300-0000001',
            'Pakistan',
            'PKR',
            'tier1',
        ]);
        $company_id = (int) $pdo->lastInsertId();

        // ── 2. Activate Tier 1 package immediately after company insert ───
        //    (Amendment #3: activate_package called right after company row)
        $pdo->commit();  // Commit company row so FK checks pass for company_modules
        $pdo->beginTransaction();

        $modules_activated = activate_package($pdo, $company_id, 'tier1');

        // ── 3. Default branch + warehouse ────────────────────────────────
        $org = create_default_branch_and_warehouse($pdo, $company_id);

        // ── 4. Default UOM — "Piece" (per-company, seeded here not in SQL) ─
        //    (Amendment #5: per-company data lives in seeder, not 006_system.sql)
        $stmt = $pdo->prepare(
            'INSERT INTO units_of_measure
                (company_id, name, abbreviation, is_base, is_active)
             VALUES (?, ?, ?, 1, 1)'
        );
        $stmt->execute([$company_id, 'Piece', 'Pcs']);
        $uom_id = (int) $pdo->lastInsertId();
        seed_default_coa($pdo, $company_id);
        seed_package_features($pdo, $company_id, 1);

        // ── 5. Owner user ─────────────────────────────────────────────────
        $stmt = $pdo->prepare(
            'INSERT INTO users
                (company_id, name, email, password_plain, is_owner, is_active)
             VALUES (?, ?, ?, ?, 1, 1)'
        );
        $stmt->execute([
            $company_id,
            'Demo Owner',
            'admin@demotradersltd.com',
            'Demo@1234',
        ]);
        $user_id = (int) $pdo->lastInsertId();

        // ── 6. Owner role (grants all seeded permissions) ─────────────────
        //    Amendment #6: permissions MUST be seeded before this call.
        $role_id = create_owner_role($pdo, $company_id, $user_id);

        // ── 7. Document sequence for invoices ────────────────────────────
        $pdo->prepare(
            'INSERT INTO document_sequences (company_id, doc_type, prefix, last_number, pad_length)
             VALUES (?, ?, ?, 0, 5)'
        )->execute([$company_id, 'invoice', 'INV-']);

        // ── 8. Company settings ───────────────────────────────────────────
        $settings = [
            ['fiscal_year_start', '01-07'],
            ['invoice_terms',     'Payment due within 30 days.'],
        ];
        $set_stmt = $pdo->prepare(
            'INSERT INTO settings (company_id, `key`, value) VALUES (?, ?, ?)'
        );
        foreach ($settings as [$k, $v]) {
            $set_stmt->execute([$company_id, $k, $v]);
        }

        $pdo->commit();

        return [
            'company_id'        => $company_id,
            'branch_id'         => $org['branch_id'],
            'warehouse_id'      => $org['warehouse_id'],
            'uom_id'            => $uom_id,
            'user_id'           => $user_id,
            'role_id'           => $role_id,
            'modules_activated' => $modules_activated,
            'login_email'       => 'admin@demotradersltd.com',
            'login_password'    => 'Demo@1234',
        ];

    } catch (Throwable $e) {
        $pdo->rollBack();
        throw new RuntimeException(
            'seed_demo_company failed: ' . $e->getMessage(),
            (int) $e->getCode(),
            $e
        );
    }
}
// ---------------------------------------------------------------------------
// Flash message helpers
// ---------------------------------------------------------------------------
require_once __DIR__ . '/flash_helpers.php';

// user_can() and require_permission() are defined exclusively in
// includes/permission_gate.php — do NOT redeclare them here.

// ---------------------------------------------------------------------------
// Document sequence generator
// ---------------------------------------------------------------------------
/**
 * Atomically increment and return the next formatted document number.
 * Uses SELECT ... FOR UPDATE to prevent race conditions.
 *
 * @param  PDO    $pdo
 * @param  int    $company_id
 * @param  string $doc_type   e.g. 'invoice', 'sku'
 * @return string             e.g. 'INV-00042'
 * @throws RuntimeException   If the sequence row is not found.
 */
/**
 * Atomic per-company document number (document_sequences row FOR UPDATE — never COUNT+1).
 * v13.7 B1: optional $default_prefix / $default_pad seed a NEW sequence (e.g. gate passes:
 * doc_type 'gate_pass_202612', prefix 'GP-202612-', pad 4 → GP-202612-0001). Existing callers unchanged.
 */
function next_document_number(PDO $pdo, int $company_id, string $doc_type, ?string $default_prefix = null, int $default_pad = 5): string
{
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $row = $pdo->prepare(
            'SELECT id, prefix, last_number, pad_length
             FROM   document_sequences
             WHERE  company_id = ? AND doc_type = ?
             FOR UPDATE'
        );
        $row->execute([$company_id, $doc_type]);
        $seq = $row->fetch();

        if (!$seq) {
            // Auto-create a bare sequence rather than throwing
            $prefix = $default_prefix ?? (['invoice' => 'INV-', 'purchase_return' => 'PRN-', 'sku' => 'SKU-'][$doc_type] ?? '');
            $pad    = max(1, min(10, $default_pad));
            $pdo->prepare(
                'INSERT INTO document_sequences (company_id, doc_type, prefix, last_number, pad_length)
                 VALUES (?, ?, ?, 0, ?)'
            )->execute([$company_id, $doc_type, $prefix, $pad]);
            $seq = ['id' => $pdo->lastInsertId(), 'prefix' => $prefix, 'last_number' => 0, 'pad_length' => $pad];
        }

        $next = (int) $seq['last_number'] + 1;
        $pdo->prepare(
            'UPDATE document_sequences SET last_number = ? WHERE id = ?'
        )->execute([$next, $seq['id']]);

        if ($ownTx) {
            $pdo->commit();
        }
        return $seq['prefix'] . str_pad((string) $next, (int) $seq['pad_length'], '0', STR_PAD_LEFT);

    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException('next_document_number failed: ' . $e->getMessage());
    }
}

function get_active_booker_assignment(int $user_id, int $company_id): ?array {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM booker_assignments WHERE user_id = ? AND company_id = ? AND active_lock = 1 LIMIT 1");
    $stmt->execute([$user_id, $company_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ---------------------------------------------------------------------------
// Tenant seeding templates (fix SEC-13 / REF-05)
// ---------------------------------------------------------------------------
/**
 * Seed the standard Chart of Accounts for a company from a static template.
 * Idempotent (INSERT IGNORE on uq company_id+account_code).
 */
function seed_default_coa(PDO $pdo, int $company_id): void
{
    $accounts = [
        ['1000', 'Cash on Hand', 'Asset', 1],
        ['1010', 'Bank Account', 'Asset', 1],
        ['1015', 'Cash in Transit', 'Asset', 1],
        ['1200', 'Accounts Receivable', 'Asset', 1],
        ['1290', 'Legacy Walk-in Receivable Suspense', 'Asset', 1],
        ['1300', 'Inventory', 'Asset', 1],
        ['1400', 'WHT Advance (Receivable)', 'Asset', 1],
        ['2000', 'Accounts Payable', 'Liability', 1],
        ['2100', 'Tax Payable', 'Liability', 1],
        ['2150', 'WHT Payable', 'Liability', 1],
        ['3000', "Owner's Equity", 'Equity', 1],
        ['3100', 'Opening Balance Equity', 'Equity', 1],
        ['3200', 'Owner Drawings', 'Equity', 1],
        ['4000', 'Sales Revenue', 'Revenue', 1],
        ['5000', 'Cost of Goods Sold / COGS', 'Expense', 1],
        ['5100', 'Inventory Shrinkage & Loss', 'Expense', 1],
        ['5110', 'Inventory Rounding', 'Expense', 1],          // v14 FIN-L3
        ['6000', 'General Expenses', 'Expense', 1],
        ['6110', 'Shop Rent', 'Expense', 1],
        ['6120', 'Salaries & Wages', 'Expense', 1],
        ['6130', 'Electricity & Utilities', 'Expense', 1],
        ['6140', 'Freight & Transport', 'Expense', 1],
        ['6150', 'Tea, Stationery & Misc', 'Expense', 1],
        ['6100', 'Sales Returns & Allowances', 'Expense', 1],
        ['6200', 'Purchase Returns & Allowances', 'Expense', 1],
        ['6300', 'Vehicle & Fleet Expense', 'Expense', 1],
        ['6900', 'Cash Over/Short', 'Expense', 1],
    ];
    $stmt = $pdo->prepare(
        'INSERT IGNORE INTO chart_of_accounts (company_id, account_code, name, type, is_system, is_active)
         VALUES (?, ?, ?, ?, ?, 1)'
    );
    foreach ($accounts as [$code, $name, $type, $sys]) {
        $stmt->execute([$company_id, $code, $name, $type, $sys]);
    }
}

/**
 * Seed company_features for a package (Phase 0, TG-04/TG-05).
 * Reads exclusively from package_features + feature_flags; every registered flag gets an
 * explicit 0/1 row. $package may be a package key ('tier1') or a legacy tier number (1/2/3).
 */
function seed_package_features(PDO $pdo, int $company_id, int|string $package): void
{
    $package_key = is_int($package) || ctype_digit((string)$package) ? 'tier' . (int)$package : (string)$package;
    $chk = $pdo->prepare('SELECT 1 FROM packages WHERE `key` = ?');
    $chk->execute([$package_key]);
    if (!$chk->fetchColumn()) {
        throw new RuntimeException("seed_package_features: package '{$package_key}' not found.");
    }
    $pdo->prepare(
        'INSERT INTO company_features (company_id, feature_key, is_active)
         SELECT ?, f.feature_key,
                EXISTS (SELECT 1 FROM package_features pf WHERE pf.package_key = ? AND pf.feature_key = f.feature_key)
           FROM feature_flags f
         ON DUPLICATE KEY UPDATE is_active = VALUES(is_active)'
    )->execute([$company_id, $package_key]);
    enforce_flag_dependencies($pdo, $company_id);   // v13.7 B0: a package can never seed an orphaned child flag
}

/** Phase 0 (ON-04): one place that knows which tenants are protected from delete/deactivate/timer. */
function is_protected_company(PDO $pdo, int $company_id): bool
{
    $st = $pdo->prepare('SELECT is_protected FROM companies WHERE id = ? LIMIT 1');
    $st->execute([$company_id]);
    return (int)$st->fetchColumn() === 1;
}

/**
 * Phase 0 (ACC-02): audit row written INSIDE the caller's transaction (Golden Rule).
 */
function audit_event(PDO $pdo, int $company_id, ?int $user_id, string $action, string $entity_type, ?int $entity_id,
                     $old_data = null, $new_data = null): void
{
    $enc = static fn($d) => $d === null ? null : (is_string($d) ? $d : json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    $pdo->prepare(
        'INSERT INTO audit_logs (company_id, user_id, action, entity_type, entity_id, old_data, new_data, ip_address, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $company_id ?: null, $user_id ?: null, $action, $entity_type, $entity_id,
        $enc($old_data), $enc($new_data),
        $_SERVER['REMOTE_ADDR'] ?? null,
        isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
    ]);
}

/**
 * Phase 0 (DB-13): territory lock for Order Bookers. Returns ['sql' => ' AND (...)', 'params' => [...]]
 * to append to any query on a table aliased $alias that has area_id and booker_id columns.
 * Owners and non-booker staff get an empty clause.
 */
function booker_scope_sql(string $alias, int $company_id, bool $hasBookerCol = true): array
{
    if (!empty($_SESSION['is_owner']) || !function_exists('get_active_booker_assignment')) {
        return ['sql' => '', 'params' => []];
    }
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $ba  = get_active_booker_assignment($uid, $company_id);
    if (!$ba) {
        return ['sql' => '', 'params' => []];
    }
    $a = preg_replace('/[^a-z0-9_]/i', '', $alias);
    if ($hasBookerCol) {
        return ['sql' => " AND ({$a}.area_id = ? OR {$a}.booker_id = ?)", 'params' => [(int)$ba['area_id'], $uid]];
    }
    return ['sql' => " AND {$a}.area_id = ?", 'params' => [(int)$ba['area_id']]];
}

/** True when the current user is a territory-locked Order Booker (used to pick read paths). */
function is_territory_booker(int $company_id): bool
{
    return booker_scope_sql('x', $company_id)['sql'] !== '';
}

/**
 * Fix SEC-04: throw unless the warehouse belongs to the company (and is active).
 */
function assert_tenant_warehouse(PDO $pdo, int $company_id, int $warehouse_id): void
{
    $st = $pdo->prepare('SELECT 1 FROM warehouses WHERE id = ? AND company_id = ? AND is_active = 1 LIMIT 1');
    $st->execute([$warehouse_id, $company_id]);
    if (!$st->fetchColumn()) {
        throw new RuntimeException('Invalid or unauthorized warehouse.');
    }
}

/**
 * Fix REF-02 / REF-04: delete a master record only when nothing references it;
 * otherwise archive it (is_active = 0) so history, statements and reports keep
 * resolving the name. Returns 'deleted' | 'archived' | 'not_found'.
 *
 * @param array<int,array{0:string,1:string}> $refs [table, column] pairs that reference the record
 */
function delete_or_archive(PDO $pdo, string $table, int $id, int $company_id, array $refs, string $activeCol = 'is_active'): string
{
    $own = $pdo->prepare("SELECT 1 FROM `{$table}` WHERE id = ? AND company_id = ?");
    $own->execute([$id, $company_id]);
    if (!$own->fetchColumn()) {
        return 'not_found';
    }
    foreach ($refs as [$refTable, $refCol]) {
        $exists = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($refTable))->fetchColumn();
        if (!$exists) {
            continue;
        }
        $st = $pdo->prepare("SELECT 1 FROM `{$refTable}` WHERE `{$refCol}` = ? LIMIT 1");
        $st->execute([$id]);
        if ($st->fetchColumn()) {
            $pdo->prepare("UPDATE `{$table}` SET `{$activeCol}` = 0 WHERE id = ? AND company_id = ?")->execute([$id, $company_id]);
            return 'archived';
        }
    }
    try {
        $pdo->prepare("DELETE FROM `{$table}` WHERE id = ? AND company_id = ?")->execute([$id, $company_id]);
        return 'deleted';
    } catch (PDOException $e) {
        // Unknown FK reference: never fail with a raw SQL error — archive instead
        if ((int)($e->errorInfo[1] ?? 0) === 1451) {
            $pdo->prepare("UPDATE `{$table}` SET `{$activeCol}` = 0 WHERE id = ? AND company_id = ?")->execute([$id, $company_id]);
            return 'archived';
        }
        throw $e;
    }
}

/**
 * v10 0.4 (LAW 2): downgrade impact guard. Given the NEW module and feature sets
 * for a company, return blocking reasons and non-blocking warnings.
 * @return array{block:string[],warn:string[]}
 */
function feature_downgrade_check(PDO $pdo, int $company_id, array $new_modules, array $new_features): array
{
    $out = ['block' => [], 'warn' => []];
    $whOff    = !in_array('inventory', $new_modules, true) || !in_array('warehouse_multi', $new_features, true);
    $fleetOff = !in_array('fleet', $new_modules, true);
    $soOff    = !in_array('sales', $new_modules, true) || !in_array('sales_orders', $new_features, true) || !in_array('quotations', $new_features, true);

    if ($whOff) {
        $st = $pdo->prepare('SELECT w.name, ROUND(SUM(sl.qty_on_hand),4) q FROM stock_levels sl
                               JOIN warehouses w ON w.id = sl.warehouse_id AND w.company_id = sl.company_id
                              WHERE sl.company_id = ? AND w.is_default = 0 AND sl.qty_on_hand <> 0
                              GROUP BY w.id, w.name');
        $st->execute([$company_id]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $out['block'][] = 'Multi-Warehouse cannot be turned off: non-default warehouses still hold stock ('
                . implode(', ', array_map(fn($r) => $r['name'] . ' = ' . (float)$r['q'], $rows))
                . '). Use "Consolidate Stock to Default Warehouse" first.';
        }
    }
    if ($fleetOff) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM manifests WHERE company_id = ? AND status IN ('draft','out_for_delivery')");
        $st->execute([$company_id]);
        $open = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT COALESCE(SUM(l.debit - l.credit),0) FROM journal_entry_lines l
                               JOIN chart_of_accounts a ON a.id = l.account_id AND a.account_code = '1015'
                              WHERE l.company_id = ?");
        $st->execute([$company_id]);
        $transit = round((float)$st->fetchColumn(), 2);
        if ($open > 0 || abs($transit) >= 0.01) {
            $out['block'][] = "Fleet cannot be turned off: {$open} open manifest(s) (draft/out for delivery) and cash-in-transit (GL 1015) = "
                . number_format($transit, 2) . '. Settle/reconcile manifests or release invoices first.';
        }
    }
    if ($soOff) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM sales_orders WHERE company_id = ? AND status IN ('draft','confirmed','partially_invoiced')");   // v13.6: same open set as everywhere ('invoiced' alias = closed);
        $st->execute([$company_id]);
        $so = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT COUNT(*) FROM quotations WHERE company_id = ? AND status NOT IN ('converted','rejected','expired','cancelled')");
        $st->execute([$company_id]);
        $q = (int)$st->fetchColumn();
        if ($so + $q > 0) {
            $out['warn'][] = "Sales Orders / Quotations switched off with {$so} open sales order(s) and {$q} open quotation(s). They are hidden while OFF, kept intact in the database and come back when switched ON.";
        }
    }
    if (!in_array('roles_permissions', $new_modules, true)) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM users WHERE company_id = ? AND is_owner = 0 AND is_active = 1');
        $st->execute([$company_id]);
        $staffCount = (int)$st->fetchColumn();
        if ($staffCount > 0) {
            $out['warn'][] = "Roles & Permissions switched off while {$staffCount} active staff user(s) exist. Staff & Roles menus are hidden and non-owner staff logins are blocked while OFF; existing accounts stay intact in the database.";
        }
    }
    return $out;
}

// ---------------------------------------------------------------------------
// v14 T1-M6: one-time form nonces. The hidden field is printed on every money form; the save
// script claims it INSIDE its DB transaction (unique key) — a replay or double-click is refused
// with 0 duplicate writes, and a rolled-back attempt frees the nonce so the user can retry.
// ---------------------------------------------------------------------------
function form_nonce_field(): string
{
    return '<input type="hidden" name="form_nonce" value="' . bin2hex(random_bytes(16)) . '">';
}

function form_nonce_claim(PDO $pdo, int $company_id): void
{
    $n = (string)($_POST['form_nonce'] ?? '');
    if ($n === '') {
        return;   // older clients / API calls without a nonce keep working
    }
    if (!preg_match('/^[a-f0-9]{32}$/', $n)) {
        throw new RuntimeException('This form has expired. Please reload the page and try again.');
    }
    if (!$pdo->inTransaction()) {
        throw new LogicException('form_nonce_claim() must run inside the save transaction.');
    }
    try {
        $pdo->prepare('INSERT INTO form_nonces (company_id, nonce) VALUES (?, ?)')->execute([$company_id, $n]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new RuntimeException('This transaction was already submitted.');
        }
        throw $e;
    }
    if (random_int(1, 200) === 1) {
        $pdo->prepare('DELETE FROM form_nonces WHERE created_at < NOW() - INTERVAL 3 DAY')->execute();
    }
}

/**
 * v14 Phase G: info banner on reports whose window starts before the company's books start date
 * (companies.books_start_date — set for tenants whose early test-era history was corrected).
 */
function books_start_banner(int $cid, string $from): string
{
    static $memo = [];
    if (!array_key_exists($cid, $memo)) {
        try {
            $st = get_pdo()->prepare('SELECT books_start_date FROM companies WHERE id = ?');
            $st->execute([$cid]);
            $memo[$cid] = $st->fetchColumn() ?: null;
        } catch (Throwable $e) {
            $memo[$cid] = null;
        }
    }
    $start = $memo[$cid];
    if ($start === null || $from === '' || $from >= $start) {
        return '';
    }
    $d = date('j M Y', strtotime($start));
    return '<div class="alert alert-info d-flex align-items-start gap-2 small" role="note" id="booksStartBanner">'
         . '<i class="bi bi-info-circle mt-1"></i><div>Your books start on <strong>' . htmlspecialchars($d, ENT_QUOTES, 'UTF-8')
         . '</strong>. Entries before this date come from the setup period and were corrected on the day before; '
         . 'use reports from ' . htmlspecialchars($d, ENT_QUOTES, 'UTF-8') . ' onward for your real figures.</div></div>';
}

/**
 * Commercial A4 print-only letterhead shared across registers & reports.
 */
function render_print_letterhead(PDO $pdo, int $cid, string $reportTitle, string $subtitle = ''): string
{
    static $coCache = [];
    if (!array_key_exists($cid, $coCache)) {
        try {
            $st = $pdo->prepare('SELECT name, address, phone, email FROM companies WHERE id = ? LIMIT 1');
            $st->execute([$cid]);
            $coCache[$cid] = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $coCache[$cid] = [];
        }
    }
    $co = $coCache[$cid];
    $coName = trim((string)($co['name'] ?? APP_NAME));
    $coMeta = implode(' · ', array_filter([
        trim((string)($co['address'] ?? '')),
        trim((string)($co['phone'] ?? '')),
        trim((string)($co['email'] ?? '')),
    ]));
    $printedAt = date('d-M-Y H:i');

    $html = '<div class="mdms-print-letterhead d-none d-print-block">'
          . '<div class="d-flex justify-content-between align-items-start gap-3">'
          . '<div>'
          . '<div class="fs-4 fw-bold lh-sm">' . htmlspecialchars($coName, ENT_QUOTES, 'UTF-8') . '</div>';
    if ($coMeta !== '') {
        $html .= '<div class="small text-muted">' . htmlspecialchars($coMeta, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $html .= '</div>'
           . '<div class="text-end">'
           . '<div class="fs-5 fw-bold lh-sm">' . htmlspecialchars($reportTitle, ENT_QUOTES, 'UTF-8') . '</div>';
    if ($subtitle !== '') {
        $html .= '<div class="small">' . htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    $html .= '<div class="small text-muted">Printed: ' . htmlspecialchars($printedAt, ENT_QUOTES, 'UTF-8') . '</div>'
           . '</div></div></div>';
    return $html;
}

/**
 * v13.4.1 P3-1: a real calendar date in YYYY-MM-DD form (rejects 2026-02-31, 2026-13-45, …).
 */
function is_valid_calendar_date(string $date): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/**
 * v13.4.1 P3-1: throw a friendly RuntimeException (caught by each handler's existing
 * try/catch → flash) when a submitted date is not a real calendar date.
 */
function assert_valid_date(string $date, string $label = 'Date'): void
{
    if (!is_valid_calendar_date($date)) {
        throw new RuntimeException($label . ' "' . $date . '" is not a valid calendar date. Please pick a real date.');
    }
}
