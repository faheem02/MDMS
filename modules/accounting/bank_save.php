<?php
declare(strict_types=1);
/**
 * modules/accounting/bank_save.php — v13 Step 5: create / edit a bank or mobile-wallet account.
 * One transaction: COA 102x + bank_accounts + opening-balance JE (Dr 102x / Cr 3100, period lock
 * respected) + audit. Editing the opening balance posts only the delta.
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
$id  = (int)($_POST['id'] ?? 0) ?: null;

try {
    $pdo->beginTransaction();
    $bid = bank_save($pdo, $cid, $uid, $_POST, $id);
    $pdo->commit();
    flash($id ? 'Bank / wallet account updated.' : 'Bank / wallet account added.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    flash($e instanceof RuntimeException || $e->getCode() === 0 ? $e->getMessage() : 'Could not save the bank account.', 'danger');
}
header('Location: banks.php'); exit;
