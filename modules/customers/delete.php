<?php
/**
 * modules/customers/delete.php — Safe Customer Delete / Archive (Decision 2A + Law 1)
 *
 * - Blocks removal when abs(balance) > 0.005 (2A).
 * - Hard-deletes ONLY when 0 rows exist across ALL referencing tables (incl. credit_debit_notes & journal_entry_lines).
 * - Otherwise archives (is_active = 0) so GL / statements never break or lose party names.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/ledger_reports.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_module('customers_suppliers');
require_permission('customers.delete');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$id  = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    flash('Invalid customer.', 'danger');
    header('Location: index.php');
    exit;
}

$bookerAssignment = get_active_booker_assignment($uid, $cid);

$pdo->beginTransaction();
try {
    $sql = 'SELECT id, name, balance, is_active FROM customers WHERE id = ? AND company_id = ?';
    $params = [$id, $cid];
    if (empty($_SESSION['is_owner']) && $bookerAssignment) {
        $sql .= ' AND (area_id = ? OR created_by_booker_id = ?)';
        $params[] = (int)$bookerAssignment['area_id'];
        $params[] = $uid;
    }
    $st = $pdo->prepare($sql . ' LIMIT 1 FOR UPDATE');
    $st->execute($params);
    $cust = $st->fetch(PDO::FETCH_ASSOC);

    if (!$cust) {
        throw new RuntimeException('Customer not found or access denied.');
    }

    if (abs((float)$cust['balance']) > 0.005) {
        throw new RuntimeException(
            'Cannot remove ' . $cust['name'] . ': current balance is '
            . party_balance_label((float)$cust['balance'], 'customer')
            . '. Settle or refund the balance first.'
        );
    }

    $refChecks = [
        ['SELECT COUNT(*) FROM invoices WHERE company_id = ? AND customer_id = ?', [$cid, $id]],
        ['SELECT COUNT(*) FROM payments WHERE company_id = ? AND customer_id = ?', [$cid, $id]],
        ['SELECT COUNT(*) FROM sales_orders WHERE company_id = ? AND customer_id = ?', [$cid, $id]],
        ['SELECT COUNT(*) FROM quotations WHERE company_id = ? AND customer_id = ?', [$cid, $id]],
        ["SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id = ? AND entity_type = 'customer' AND entity_id = ?", [$cid, $id]],
        ["SELECT COUNT(*) FROM credit_debit_notes WHERE company_id = ? AND entity_type = 'customer' AND entity_id = ?", [$cid, $id]],
        ["SELECT COUNT(*) FROM journal_entry_lines WHERE company_id = ? AND entity_type = 'customer' AND entity_id = ?", [$cid, $id]],
    ];

    $hasRefs = false;
    foreach ($refChecks as [$qSql, $qParams]) {
        $q = $pdo->prepare($qSql);
        $q->execute($qParams);
        if ((int)$q->fetchColumn() > 0) {
            $hasRefs = true;
            break;
        }
    }

    if (!$hasRefs) {
        $pdo->prepare('DELETE FROM customers WHERE id = ? AND company_id = ?')->execute([$id, $cid]);
        audit_event($pdo, $cid, $uid, 'customer_delete', 'customer', $id, ['name' => $cust['name'], 'balance' => 0], null);
        $pdo->commit();
        flash('Customer "' . $cust['name'] . '" permanently deleted.');
    } else {
        $pdo->prepare('UPDATE customers SET is_active = 0 WHERE id = ? AND company_id = ?')->execute([$id, $cid]);
        audit_event($pdo, $cid, $uid, 'customer_archive', 'customer', $id, ['is_active' => (int)$cust['is_active']], ['is_active' => 0]);
        $pdo->commit();
        flash('Customer "' . $cust['name'] . '" archived (set inactive) because past transactions exist — ledger history preserved.', 'warning');
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash($e->getMessage(), 'danger');
}

header('Location: index.php');
exit;
