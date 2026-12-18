<?php
/**
 * admin/logout.php — Super-admin logout
 * Logs the logout event to audit_logs, then destroys the session.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';

// Fix SEC-11/16: logout is a state change — POST + CSRF only (token checked in session.php)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . (!empty($_SESSION['super_admin_id']) ? BASE_URL . '/admin/company_modules.php' : DASHBOARD_URL));
    exit;
}
require_once __DIR__ . '/../config/database.php';

// Log the logout before destroying the session (we still need the ID)
if (!empty($_SESSION['super_admin_id'])) {
    try {
        $pdo = get_pdo();
        $pdo->prepare(
            'INSERT INTO audit_logs
                (company_id, user_id, super_admin_id, action, entity_type, entity_id, ip_address)
             VALUES (NULL, NULL, ?, ?, ?, ?, ?)'
        )->execute([
            (int) $_SESSION['super_admin_id'],
            'super_admin.logout',
            'super_admins',
            (int) $_SESSION['super_admin_id'],
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) {
        // Silently fail — logout must always succeed regardless of DB issues
        error_log('super_admin logout audit failed: ' . $e->getMessage());
    }
}

// Destroy session data and invalidate the cookie
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(), '', time() - 42000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );
}
session_destroy();

header('Location: ' . BASE_URL . '/admin/login.php');
exit;
