<?php
require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/auth_guard.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once dirname(__DIR__, 2) . '/includes/module_gate.php';
require_once dirname(__DIR__, 2) . '/includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('customers.statement');   // v14 Phase F: same page as Customers → Statement (customer_360_view)

// Fix RPT-03: GL-driven statement (opening b/f, linked source documents, FIFO aging tie-out)
$party     = 'customer';
$partyType = 'customer';
$viewMode  = 'ledger';
$pageTitle = 'Customer Ledger (GL 1200)';
define('MDMS_PARTY_STATEMENT', true);
require __DIR__ . '/_party_statement.php';
