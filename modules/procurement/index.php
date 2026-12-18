<?php
/**
 * modules/procurement/index.php
 *
 * ─────────────────────────────────────────────────────────────────────
 * AMENDMENT #8 GATE TEST TARGET:
 * A Tier 1 company (demo-traders-ltd) does NOT have the 'procurement'
 * module active. Visiting this page after logging in as that company's
 * owner must return HTTP 403 and the "Module Not Available" page.
 * ─────────────────────────────────────────────────────────────────────
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login();
require_module('procurement');          // ← GATE: blocks Tier 1 companies
require_permission('purchases.view');

// v14 Phase F: the old Phase-2 placeholder is retired — Purchases is the real page
header('Location: ' . BASE_URL . '/modules/purchases/index.php', true, 302);
exit;
