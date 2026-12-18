<?php
/**
 * modules/sales/invoice_void.php — Void a posted invoice or hard-delete an unposted draft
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
require_once __DIR__ . '/../../includes/invoice_void_helper.php';

require_login();
require_module('sales');
require_permission('invoices.void');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$id  = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    flash('Invoice not found.', 'danger');
    header('Location: index.php');
    exit;
}

$pdo->beginTransaction();
try {
    $st = $pdo->prepare('SELECT status FROM invoices WHERE id = ? AND company_id = ? LIMIT 1 FOR UPDATE');
    $st->execute([$id, $cid]);
    $status = $st->fetchColumn();

    if ($status === false) {
        throw new RuntimeException('Invoice not found or access denied.');
    }

    if ($status === 'draft') {
        $num = delete_draft_invoice_in_tx($pdo, $cid, $uid, $id);
        $pdo->commit();
        flash("Draft invoice {$num} deleted.", 'warning');
        header('Location: index.php');
        exit;
    }

    void_invoice_in_tx($pdo, $cid, $uid, $id);
    $pdo->commit();
    flash('Invoice voided.', 'warning');
    header('Location: index.php');
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash($e->getMessage(), 'danger');
    header('Location: invoice_view.php?id=' . $id);
    exit;
}
