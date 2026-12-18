<?php
/**
 * modules/suppliers/delete.php — Safe Supplier Delete / Archive (Decision 2A + Law 1)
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
require_permission('suppliers.delete');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$id  = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    flash('Invalid supplier.', 'danger');
    header('Location: index.php');
    exit;
}

$pdo->beginTransaction();
try {
    $st = $pdo->prepare('SELECT id, name, balance, is_active FROM suppliers WHERE id = ? AND company_id = ? LIMIT 1 FOR UPDATE');
    $st->execute([$id, $cid]);
    $supp = $st->fetch(PDO::FETCH_ASSOC);

    if (!$supp) {
        throw new RuntimeException('Supplier not found or access denied.');
    }

    if (abs((float)$supp['balance']) > 0.005) {
        throw new RuntimeException(
            'Cannot remove ' . $supp['name'] . ': current balance is '
            . party_balance_label((float)$supp['balance'], 'supplier')
            . '. Settle or refund the balance first.'
        );
    }

    $refChecks = [
        ['SELECT COUNT(*) FROM quick_purchases WHERE company_id = ? AND supplier_id = ?', [$cid, $id]],
        ['SELECT COUNT(*) FROM purchase_orders WHERE company_id = ? AND supplier_id = ?', [$cid, $id]],
        ['SELECT COUNT(*) FROM purchase_returns WHERE company_id = ? AND supplier_id = ?', [$cid, $id]],
        ['SELECT COUNT(*) FROM payments WHERE company_id = ? AND supplier_id = ?', [$cid, $id]],
        ["SELECT COUNT(*) FROM cash_bank_vouchers WHERE company_id = ? AND entity_type = 'supplier' AND entity_id = ?", [$cid, $id]],
        ["SELECT COUNT(*) FROM credit_debit_notes WHERE company_id = ? AND entity_type = 'supplier' AND entity_id = ?", [$cid, $id]],
        ["SELECT COUNT(*) FROM journal_entry_lines WHERE company_id = ? AND entity_type = 'supplier' AND entity_id = ?", [$cid, $id]],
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
        $pdo->prepare('DELETE FROM suppliers WHERE id = ? AND company_id = ?')->execute([$id, $cid]);
        audit_event($pdo, $cid, $uid, 'supplier_delete', 'supplier', $id, ['name' => $supp['name'], 'balance' => 0], null);
        $pdo->commit();
        flash('Supplier "' . $supp['name'] . '" permanently deleted.');
    } else {
        $pdo->prepare('UPDATE suppliers SET is_active = 0 WHERE id = ? AND company_id = ?')->execute([$id, $cid]);
        audit_event($pdo, $cid, $uid, 'supplier_archive', 'supplier', $id, ['is_active' => (int)$supp['is_active']], ['is_active' => 0]);
        $pdo->commit();
        flash('Supplier "' . $supp['name'] . '" archived (set inactive) because past transactions exist — ledger history preserved.', 'warning');
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash($e->getMessage(), 'danger');
}

header('Location: index.php');
exit;
