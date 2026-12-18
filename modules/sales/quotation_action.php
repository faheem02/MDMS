<?php
/**
 * modules/sales/quotation_action.php — v13.6 Stage A (A2 / P3-12): quotation lifecycle actions.
 * POST only (global CSRF in session.php) + form nonce + FOR UPDATE + audit_event, one transaction.
 *   mark_sent      draft            -> sent
 *   mark_accepted  draft|sent       -> accepted
 *   mark_rejected  draft|sent|accepted -> rejected
 *   mark_expired   draft|sent|accepted (expiry_date < today) -> expired
 * A past-dated quotation is persisted as 'expired' (and committed) before any other action is refused.
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';

require_login();
require_module('sales');
require_once dirname(__DIR__, 2) . '/includes/access_map.php';
require_access('sales.quotations.action');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: quotations_list.php');
    exit;
}

$cid    = (int)$_SESSION['company_id'];
$uid    = (int)$_SESSION['user_id'];
$qid    = (int)($_POST['id'] ?? 0);
$action = (string)($_POST['action'] ?? '');

$rules = [
    'mark_sent'     => [['draft'], 'sent'],
    'mark_accepted' => [['draft', 'sent'], 'accepted'],
    'mark_rejected' => [['draft', 'sent', 'accepted'], 'rejected'],
    'mark_expired'  => [['draft', 'sent', 'accepted'], 'expired'],
];

$pdo = get_pdo();
try {
    if (!isset($rules[$action])) {
        throw new RuntimeException('Unknown quotation action.');
    }
    [$from, $to] = $rules[$action];
    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);
    $st = $pdo->prepare('SELECT id, status, expiry_date, quotation_number FROM quotations WHERE id = ? AND company_id = ? FOR UPDATE');
    $st->execute([$qid, $cid]);
    $q = $st->fetch(PDO::FETCH_ASSOC);
    if (!$q) {
        throw new RuntimeException('Quotation not found.');
    }
    $past = !empty($q['expiry_date']) && (string)$q['expiry_date'] < date('Y-m-d');
    if ($action === 'mark_expired' && !$past) {
        throw new RuntimeException('This quotation has not reached its expiry date yet.');
    }
    if (!in_array($q['status'], $from, true)) {
        throw new RuntimeException('This action is not allowed while the quotation is ' . $q['status'] . '.');
    }
    if ($past && $to !== 'rejected') {
        $to = 'expired';   // past its validity: only Expired (or Rejected) can be recorded
    }
    $pdo->prepare('UPDATE quotations SET status = ? WHERE id = ? AND company_id = ?')->execute([$to, $qid, $cid]);
    audit_event($pdo, $cid, $uid, 'quotation_' . $to, 'quotation', $qid, ['status' => $q['status']], ['status' => $to]);
    $pdo->commit();
    if ($past && $action !== 'mark_expired' && $action !== 'mark_rejected') {
        $_SESSION['flash_error'] = 'Quotation ' . $q['quotation_number'] . ' expired on ' . $q['expiry_date'] . ' and has been marked Expired.';
    } else {
        $_SESSION['flash_success'] = 'Quotation ' . $q['quotation_number'] . ' marked ' . ucfirst($to) . '.';
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['flash_error'] = $e->getMessage();
}
header('Location: quotation_view.php?id=' . $qid);
exit;
