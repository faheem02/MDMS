<?php
/**
 * modules/inventory/gate_pass_action.php — v13.7 B1: gate pass lifecycle (POST only).
 *   dispatch  issued → dispatched                      (gate_passes.manage)
 *   deliver   issued | dispatched → delivered          (gate_passes.manage)  — releases active_lock
 *   cancel    issued | dispatched → cancelled + reason (gate_passes.cancel)  — releases active_lock
 * Global CSRF + form_nonce_claim + one transaction (invoices FIRST, then the pass) + audit_event.
 * Never touches invoices.delivery_status, stock_ledger or journal_entries.
 */
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/gate_pass_engine.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
$action = (string)($_POST['action'] ?? '');
require_access($action === 'cancel' ? 'inventory.gate_passes.cancel' : 'inventory.gate_passes.dispatch');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: gate_passes.php');
    exit;
}
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
$id  = (int)($_POST['id'] ?? 0);
$pdo = get_pdo();
try {
    if (!in_array($action, ['dispatch', 'deliver', 'cancel'], true)) {
        throw new RuntimeException('Unknown gate pass action.');
    }
    $pdo->beginTransaction();
    form_nonce_claim($pdo, $cid);
    $res = gate_pass_transition($pdo, $cid, $uid, $id, $action, (string)($_POST['cancel_reason'] ?? ''));
    $pdo->commit();
    flash('Gate pass ' . $res['gp_number'] . ' ' . ['dispatch' => 'dispatched', 'deliver' => 'marked delivered', 'cancel' => 'cancelled'][$action] . '.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash($e->getMessage(), 'danger');
}
header('Location: gate_pass_view.php?id=' . $id);
exit;
