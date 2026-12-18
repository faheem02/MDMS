<?php
/**
 * admin/company_delete.php — permanently delete a tenant and ALL of its data.
 *
 * Fix REF-01:
 *   - The table list is discovered from information_schema (every table with a
 *     company_id column), so new tenant tables are never forgotten again.
 *   - Child tables without company_id (invoice_items, journal lines' parents, …)
 *     are deleted through their tenant-scoped parent first.
 *   - FOREIGN_KEY_CHECKS stay ON. Tables are deleted in dependency-safe passes:
 *     a DELETE refused by an FK (1451) is retried after the referencing table
 *     has been emptied. If no progress can be made, everything is rolled back.
 *   - The whole operation is one transaction: all-or-nothing.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/flash_helpers.php';
require_once __DIR__ . '/../includes/super_admin_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_super_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: company_modules.php');
    exit;
}

$company_id = (int)(filter_input(INPUT_POST, 'company_id', FILTER_VALIDATE_INT) ?: 0);
if ($company_id <= 0) {
    flash('Invalid request.', 'danger');
    header('Location: company_modules.php');
    exit;
}

if ($company_id === 1) {
    flash('Demo Traders Ltd. is the protected primary demo account and cannot be deleted.', 'danger');
    header('Location: company_modules.php');
    exit;
}

$pdo = get_pdo();

/** Child tables that carry no company_id: [table, fk column, tenant-scoped parent table] */
$CHILD_TABLES = [
    ['invoice_items',          'invoice_id',        'invoices'],
    ['manifest_items',         'manifest_id',       'manifests'],
    ['quotation_items',        'quotation_id',      'quotations'],
    ['sales_order_items',      'sales_order_id',    'sales_orders'],
    ['sales_return_items',     'sales_return_id',   'sales_returns'],
    ['purchase_order_items',   'po_id',             'purchase_orders'],
    ['purchase_return_items',  'purchase_return_id','purchase_returns'],
    ['quick_purchase_items',   'quick_purchase_id', 'quick_purchases'],
    ['stock_adjustment_items', 'adjustment_id',     'stock_adjustments'],
    ['stock_transfer_items',   'transfer_id',       'stock_transfers'],
    ['cycle_count_items',      'cycle_count_id',    'cycle_counts'],
    ['price_list_items',       'price_list_id',     'price_lists'],
    ['role_permissions',       'role_id',           'roles'],
    ['user_roles',             'user_id',           'users'],
];

try {
    $chk = $pdo->prepare('SELECT id, name, slug FROM companies WHERE id = ?');
    $chk->execute([$company_id]);
    $company = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$company) {
        throw new RuntimeException('Company not found.');
    }
    if (is_protected_company($pdo, (int)$company['id'])) {
        flash('Demo Traders Ltd. is the protected primary demo account and cannot be deleted.', 'danger');
        header('Location: company_modules.php');
        exit;
    }

    // Every tenant table (has company_id), discovered dynamically
    $tenantTables = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'company_id' AND TABLE_NAME <> 'companies'"
    )->fetchAll(PDO::FETCH_COLUMN);
    $existing = array_flip($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));

    $pdo->beginTransaction();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    // v14 FIN-L10: Super Admin (authenticated above) deleting an unprotected tenant is the ONE app path
    // allowed past the journal / stock-ledger immutability triggers — reset right after commit/rollback.
    $pdo->exec('SET @mdms_allow_system_op = 1');

    // 1. Children of tenant parents (no company_id of their own)
    foreach ($CHILD_TABLES as [$child, $fk, $parent]) {
        if (!isset($existing[$child], $existing[$parent])) {
            continue;
        }
        $pdo->prepare("DELETE c FROM `{$child}` c JOIN `{$parent}` p ON p.id = c.`{$fk}` WHERE p.company_id = ?")
            ->execute([$company_id]);
    }

    // 2. Break self-references that would block a single-statement delete
    if (isset($existing['categories'])) {
        $pdo->prepare('UPDATE categories SET parent_id = NULL WHERE company_id = ?')->execute([$company_id]);
    }

    // 3. Tenant tables in dependency-safe passes (FK checks ON)
    $pending = $tenantTables;
    for ($pass = 0; $pending && $pass < 25; $pass++) {
        $blocked = [];
        foreach ($pending as $table) {
            $pdo->exec("SAVEPOINT del_{$pass}");
            try {
                $pdo->prepare("DELETE FROM `{$table}` WHERE company_id = ?")->execute([$company_id]);
                $pdo->exec("RELEASE SAVEPOINT del_{$pass}");
            } catch (PDOException $e) {
                $pdo->exec("ROLLBACK TO SAVEPOINT del_{$pass}");
                if ((int)($e->errorInfo[1] ?? 0) !== 1451) {
                    throw $e;
                }
                $blocked[] = $table;
            }
        }
        if (count($blocked) === count($pending)) {
            throw new RuntimeException('Cannot resolve delete order for: ' . implode(', ', $blocked));
        }
        $pending = $blocked;
    }
    if ($pending) {
        throw new RuntimeException('Delete did not complete for: ' . implode(', ', $pending));
    }

    // 4. The company row itself
    $pdo->prepare('DELETE FROM companies WHERE id = ?')->execute([$company_id]);

    // 5. Platform audit trail (company_id NULL so it survives the tenant)
    $pdo->prepare(
        "INSERT INTO audit_logs (company_id, user_id, super_admin_id, action, entity_type, entity_id, ip_address, created_at)
         VALUES (NULL, NULL, ?, 'company_deleted', 'company', ?, ?, NOW())"
    )->execute([(int)$_SESSION['super_admin_id'], $company_id, $_SERVER['REMOTE_ADDR'] ?? null]);

    $pdo->commit();
    $pdo->exec('SET @mdms_allow_system_op = 0');
    flash('Company "' . $company['name'] . '" and all associated data permanently deleted.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('SET @mdms_allow_system_op = 0');
    error_log('Company Deletion Error: ' . $e->getMessage());
    flash('Company could not be deleted; nothing was changed. ' . $e->getMessage(), 'danger');
}

header('Location: company_modules.php');
exit;
