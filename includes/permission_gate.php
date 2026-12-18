<?php
/**
 * permission_gate.php
 * Provides user_can($key) and require_permission($key).
 *
 * Reads from the SESSION CONTRACT defined in auth_guard.php:
 *   $_SESSION['is_owner']        — owners bypass all permission checks
 *   $_SESSION['permission_keys'] — array of allowed permission key strings
 */

declare(strict_types=1);

/**
 * Check whether the currently logged-in user holds the given permission.
 *
 * @param  string $key  Permission key, e.g. 'products.create'
 * @return bool
 */
function user_can(string $key): bool
{
    // Company owners bypass tenant permission restrictions.
    // Fix SEC-14: super-admin session keys no longer grant tenant permissions.
    if (!empty($_SESSION['is_owner']) && !empty($_SESSION['user_id'])) {
        return true;
    }
    $granted = $_SESSION['permission_keys'] ?? [];
    return in_array($key, $granted, true);
}

/**
 * Terminate the request with HTTP 403 if the user lacks the given permission.
 *
 * @param  string $key  Permission key, e.g. 'products.create'
 */
function require_permission(string $key): void
{
    if (!user_can($key)) {
        http_response_code(403);
        // Include a styled 403 page if available, otherwise plain text
        $page403 = __DIR__ . '/../layout/403.php';
        if (file_exists($page403)) {
            require $page403;
        } else {
            echo '<h1>403 — Access Denied</h1>';
            echo '<p>You do not have permission to perform this action.</p>';
        }
        exit;
    }
}

/**
 * Require a permission only for state-changing (POST) requests.
 * Read-only GET views keep their existing view permission.
 */
function require_permission_on_post(string $key): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        require_permission($key);
    }
}
