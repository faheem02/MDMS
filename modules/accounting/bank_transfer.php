<?php
declare(strict_types=1);
/**
 * modules/accounting/bank_transfer.php — v14 FIN-M9: Cash ↔ Bank, Bank ↔ Bank, Wallet ↔ Wallet transfer.
 * One transaction (bank_transfer()): contra voucher + JE Dr to / Cr from (period lock + future-date
 * guard in the engine) + audit_logs. Works on Tier 1 whenever bank_accounts is ON (no vouchers_full needed).
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/flash_helpers.php';
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_module('accounting_basic');
require_access('accounting.banks.manage');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: banks.php'); exit;
}
$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$uid = (int)$_SESSION['user_id'];
try {
    $pdo->beginTransaction();
    bank_transfer($pdo, $cid, $uid, (string)($_POST['from'] ?? ''), (string)($_POST['to'] ?? ''), (float)($_POST['amount'] ?? 0),
                  trim((string)($_POST['transfer_date'] ?? date('Y-m-d'))), trim((string)($_POST['notes'] ?? '')));
    $pdo->commit();
    flash('Transfer of PKR ' . number_format((float)($_POST['amount'] ?? 0), 2) . ' recorded.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash('Transfer not saved: ' . $e->getMessage(), 'danger');
}
header('Location: banks.php'); exit;
