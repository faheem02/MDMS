<?php
/**
 * auth/logout.php — Destroy session and redirect to login.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';

// Fix SEC-11/16: logout is a state change — POST + CSRF only (token checked in session.php)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . (!empty($_SESSION['super_admin_id']) ? BASE_URL . '/admin/company_modules.php' : DASHBOARD_URL));
    exit;
}

// Destroy session data and the cookie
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

header('Location: ' . LOGIN_URL);
exit;
