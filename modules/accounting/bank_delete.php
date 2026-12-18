<?php
declare(strict_types=1);
/**
 * modules/accounting/bank_delete.php — v13.4.2 Safe Delete / Archive for custom 102x banks & mobile wallets.
 * Atomic single PDO TX with FOR UPDATE locking, 0-balance & 0-history guards on delete.
 */
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/flash_helpers.php';
require_once dirname(__DIR__, 2) . '/includes/bank_engine.php';
require_once dirname(__DIR__, 2) . '/includes/access_map.php';

require_login();
require_module('accounting_basic');
require_access('accounting.banks.manage');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: banks.php');
    exit;
}

$pdo    = get_pdo();
$cid    = (int)$_SESSION['company_id'];
$uid    = (int)$_SESSION['user_id'];
$id     = (int)($_POST['id'] ?? 0);
$action = strtolower(trim((string)($_POST['action'] ?? 'delete')));

try {
    if ($id <= 0 || !in_array($action, ['delete', 'archive'], true)) {
        throw new RuntimeException('Invalid bank account action.');
    }
    $pdo->beginTransaction();
    if ($action === 'archive') {
        $row = bank_archive($pdo, $cid, $uid, $id);
        $pdo->commit();
        flash($row['bank_name'] . ' (' . $row['account_code'] . ') archived. Its accounting history remains intact.', 'success');
    } else {
        $row = bank_delete($pdo, $cid, $uid, $id);
        $pdo->commit();
        flash($row['bank_name'] . ' (' . $row['account_code'] . ') permanently deleted.', 'success');
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash($e->getMessage(), 'danger');
}

header('Location: banks.php');
exit;
