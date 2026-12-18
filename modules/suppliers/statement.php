<?php
/**
 * modules/suppliers/statement.php — Supplier Statement (delegates to shared _party_statement.php)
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
require_access('suppliers.statement');
require_module('customers_suppliers');

$party     = 'supplier';
$partyType = 'supplier';
$viewMode  = 'statement';
$pageTitle = 'Supplier Ledger';
define('MDMS_PARTY_STATEMENT', true);
require dirname(__DIR__) . '/accounting/_party_statement.php';
