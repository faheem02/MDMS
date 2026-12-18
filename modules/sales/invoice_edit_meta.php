<?php
/**
 * modules/sales/invoice_edit_meta.php — Non-financial edit (Due Date & Notes only) for posted/draft invoices.
 * Keeps GL, stock ledger, and totals untouched per Law 1 immutability rules.
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/access_map.php';

require_login();
require_access('sales.invoice.edit_meta');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo      = get_pdo();
$cid      = (int)$_SESSION['company_id'];
$uid      = (int)$_SESSION['user_id'];
$id       = (int)($_POST['id'] ?? 0);
$due_raw  = trim((string)($_POST['due_date'] ?? ''));
$due_date = $due_raw !== '' ? $due_raw : null;
$notes    = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 2000);
$notesVal = $notes !== '' ? $notes : null;
$returnTo = ($_POST['return_to'] ?? '') === 'index' ? 'index.php' : ('invoice_view.php?id=' . $id);

if ($id <= 0) {
    flash('Invalid invoice.', 'danger');
    header('Location: index.php');
    exit;
}
if ($due_date !== null && !is_valid_calendar_date($due_date)) {   // v13.4.1 P3-1
    flash('Invalid due date.', 'danger');
    header('Location: ' . $returnTo);
    exit;
}

$pdo->beginTransaction();
try {
    $bk = booker_scope_sql('i', $cid);
    $st = $pdo->prepare('SELECT i.id, i.invoice_number, i.status, i.due_date, i.notes FROM invoices i WHERE i.id = ? AND i.company_id = ?' . $bk['sql'] . ' LIMIT 1 FOR UPDATE');
    $st->execute(array_merge([$id, $cid], $bk['params']));
    $inv = $st->fetch(PDO::FETCH_ASSOC);

    if (!$inv) {
        throw new RuntimeException('Invoice not found or access denied.');
    }
    if ($inv['status'] === 'void') {
        throw new RuntimeException('Voided invoices cannot be modified.');
    }

    $pdo->prepare('UPDATE invoices SET due_date = ?, notes = ? WHERE id = ? AND company_id = ?')
        ->execute([$due_date, $notesVal, $id, $cid]);

    audit_event(
        $pdo,
        $cid,
        $uid,
        'invoice_edit_meta',
        'invoice',
        $id,
        ['due_date' => $inv['due_date'], 'notes' => $inv['notes']],
        ['due_date' => $due_date, 'notes' => $notesVal]
    );

    $pdo->commit();
    flash("Updated details for invoice {$inv['invoice_number']}.");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Could not update invoice: ' . $e->getMessage(), 'danger');
}

header('Location: ' . $returnTo);
exit;
