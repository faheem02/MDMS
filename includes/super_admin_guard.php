<?php
/**
 * includes/super_admin_guard.php
 * Provides require_super_admin() — the gate for all /admin/* pages.
 *
 * SESSION CONTRACT for super-admin (set by /admin/login.php):
 *   $_SESSION['super_admin_id']    int    — super_admins.id
 *   $_SESSION['super_admin_name']  string — super_admins.name
 *   $_SESSION['super_admin_email'] string — super_admins.email
 *
 * ISOLATION RULE:
 *   Super-admin sessions and tenant sessions are mutually exclusive.
 *   /admin/login.php clears all tenant keys on super-admin login.
 *   This guard does NOT check require_login(), require_module(), or
 *   require_permission() — those belong to the tenant layer only.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/permission_gate.php';

/**
 * Terminate the request and redirect to /admin/login.php if the request
 * does not carry a valid super-admin session.
 */
function require_super_admin(): void
{
    if (empty($_SESSION['super_admin_id'])) {
        header('Location: ' . BASE_URL . '/admin/login.php');
        exit;
    }
}
