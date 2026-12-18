<?php
/**
 * modules/sales/quotation_cancel.php — Cancel (Reject) a Quotation
 *
 * GET ?id=<quotation_id>
 * SECURITY: Enforces company_id tenant isolation. Only cancellable statuses allowed.
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';

require_login();
require_module('sales');

$cid = (int)$_SESSION['company_id'];
require_once dirname(__DIR__, 2) . '/includes/access_map.php';
require_access('sales.quotations.cancel'); // v13.1: quotations flag + (quotations.cancel | invoices.edit); 403 otherwise

$uid = (int)$_SESSION['user_id'];
// Fix SEC-11: state-changing action — POST + CSRF only
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: quotations_list.php');
    exit;
}
$id  = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    flash('Invalid quotation ID.', 'danger');
    header('Location: quotations_list.php');
    exit;
}

$pdo = get_pdo();

// Fetch with strict tenant isolation (Golden Rule)
$stmt = $pdo->prepare("SELECT id, status FROM quotations WHERE id = ? AND company_id = ? LIMIT 1");
$stmt->execute([$id, $cid]);
$quotation = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$quotation) {
    flash('Quotation not found or access denied.', 'danger');
    header('Location: quotations_list.php');
    exit;
}

// Only allow cancelling active/open statuses
$cancellable = ['draft', 'sent', 'accepted'];
if (!in_array($quotation['status'], $cancellable, true)) {
    flash("Quotation cannot be cancelled in its current status ('{$quotation['status']}').", 'danger');
    header("Location: quotation_view.php?id={$id}");
    exit;
}

// Update to 'rejected' — valid ENUM value per quotations schema
try {
    $pdo->beginTransaction();
    $lk = $pdo->prepare("SELECT status FROM quotations WHERE id = ? AND company_id = ? FOR UPDATE");
    $lk->execute([$id, $cid]);
    $old = (string)$lk->fetchColumn();
    if (!in_array($old, $cancellable, true)) {
        throw new Exception("status changed to '{$old}'");
    }
    $pdo->prepare("UPDATE quotations SET status = 'rejected', updated_at = NOW() WHERE id = ? AND company_id = ?")
        ->execute([$id, $cid]);
    audit_event($pdo, $cid, $uid, 'quotation_cancel', 'quotation', $id, ['status' => $old], ['status' => 'rejected']);   // v13.1
    $pdo->commit();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Error cancelling quotation: ' . $e->getMessage(), 'danger');
    header("Location: quotation_view.php?id={$id}");
    exit;
}

$_SESSION['flash_success'] = 'Quotation has been rejected/cancelled.';
header("Location: quotation_view.php?id={$id}");
exit;
