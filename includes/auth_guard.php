<?php
/**
 * auth_guard.php
 * Provides require_login() — redirect to login if no valid session exists.
 *
 * SESSION CONTRACT (set by login.php on successful authentication):
 *   $_SESSION['user_id']         int    — users.id
 *   $_SESSION['company_id']      int    — companies.id
 *   $_SESSION['user_name']       string — users.name
 *   $_SESSION['is_owner']        bool   — true if users.is_owner = 1
 *   $_SESSION['permission_keys'] array  — flat list of permission key strings
 *                                         e.g. ['products.view','invoices.create']
 *   $_SESSION['active_modules']  array  — flat list of active module_key strings
 *                                         for the company  e.g. ['core','products']
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/permission_gate.php';

/**
 * Terminate the request and redirect to login if the user is not authenticated.
 * Call this at the top of every protected page.
 */
function require_login(): void
{
    if (empty($_SESSION['user_id']) || empty($_SESSION['company_id'])) {
        header('Location: ' . LOGIN_URL);
        exit;
    }

    // Instant Module & Feature Flag Revocation: Refresh active modules + features on every authenticated request
    static $modules_checked = false; // Request-lifecycle guard only (deduplicates calls within a single execution; resets per HTTP request)
    if (!$modules_checked && !empty($_SESSION['company_id'])) {
        require_once __DIR__ . '/../config/database.php';
        $pdo = get_pdo();
        if (isset($pdo)) {
            // Architecture Tradeoff: Executes an unconditional query per authenticated request to enforce real-time module/flag revocation without requiring relogin. Revisit with a last-updated cache invalidation strategy before high-concurrency production scaling.
            $stmt = $pdo->prepare('SELECT module_key FROM company_modules WHERE company_id = ? AND is_active = 1');
            $stmt->execute([(int)$_SESSION['company_id']]);
            $_SESSION['active_modules'] = $stmt->fetchAll(PDO::FETCH_COLUMN);

            $fStmt = $pdo->prepare('SELECT feature_key FROM company_features WHERE company_id = ? AND is_active = 1');
            $fStmt->execute([(int)$_SESSION['company_id']]);
            $_SESSION['company_features'] = $fStmt->fetchAll(PDO::FETCH_COLUMN);

            $modules_checked = true;
        }
    }

    static $company_status_checked = false;
    if (!$company_status_checked && !empty($_SESSION['company_id'])) {
        if (!isset($pdo)) {
            require_once __DIR__ . '/../config/database.php';
            $pdo = get_pdo();
        }
        $compStmt = $pdo->prepare(
            'SELECT id, slug, is_active, staff_login_disabled,
                    (is_protected = 0 AND expires_at IS NOT NULL AND expires_at <= NOW()) AS is_expired
               FROM companies WHERE id = ? LIMIT 1'
        );
        $compStmt->execute([(int)$_SESSION['company_id']]);
        $compRow = $compStmt->fetch(PDO::FETCH_ASSOC);

        if ($compRow && !empty($compRow['is_expired'])) {
            $pdo->prepare('UPDATE companies SET is_active = 0 WHERE id = ? AND is_protected = 0')
                ->execute([(int)$compRow['id']]);
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['_flash'] = [
                'msg'  => 'Your trial/subscription timer has expired and your company account was automatically disabled. Please contact your administrator.',
                'type' => 'danger',
            ];
            header('Location: ' . (defined('LOGIN_URL') ? LOGIN_URL : '/auth/login.php'));
            exit;
        } elseif ($compRow && (int)$compRow['is_active'] !== 1) {
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['_flash'] = ['msg' => 'Your company account has been deactivated. Please contact administrator.', 'type' => 'danger'];
            header('Location: ' . (defined('LOGIN_URL') ? LOGIN_URL : '/auth/login.php'));
            exit;
        }
        $company_status_checked = true;
    }

    // Fix SEC-08: re-validate the user and reload permissions on every request so
    // deactivation, ownership changes and role edits take effect immediately.
    static $user_checked = false;
    if (!$user_checked) {
        if (!isset($pdo)) {
            require_once __DIR__ . '/../config/database.php';
            $pdo = get_pdo();
        }
        $uStmt = $pdo->prepare('SELECT is_active, is_owner FROM users WHERE id = ? AND company_id = ? LIMIT 1');
        $uStmt->execute([(int)$_SESSION['user_id'], (int)$_SESSION['company_id']]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$uRow || (int)$uRow['is_active'] !== 1) {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['_flash'] = ['msg' => 'Your account is disabled or no longer exists.', 'type' => 'danger'];
            header('Location: ' . LOGIN_URL);
            exit;
        }
        $_SESSION['is_owner'] = (bool)$uRow['is_owner'];

        // P2-8 Caution 2: Block & immediately sign out non-owner staff when roles_permissions is OFF
        // OR the company owner enabled staff_login_disabled. Keep Owner sessions unaffected.
        if (!(bool)$uRow['is_owner']) {
            $rolesActive = in_array('roles_permissions', $_SESSION['active_modules'] ?? [], true);
            $staffLocked = !empty($compRow['staff_login_disabled']);
            if (!$rolesActive || $staffLocked) {
                $kickMsg = !$rolesActive
                    ? 'Staff login is disabled for this company (Roles & Permissions is off). Please contact your company owner.'
                    : 'Staff login has been disabled by your company owner.';
                $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                    || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
                $_SESSION = [];
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_regenerate_id(true);
                }
                if ($isAjax) {
                    http_response_code(403);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['error' => $kickMsg, 'code' => 'STAFF_LOGIN_BLOCKED']);
                    exit;
                }
                $_SESSION['_flash'] = ['msg' => $kickMsg, 'type' => 'danger'];
                header('Location: ' . (defined('LOGIN_URL') ? LOGIN_URL : '/auth/login.php'));
                exit;
            }
        }
        $pStmt = $pdo->prepare(
            'SELECT DISTINCT p.`key` FROM user_roles ur
             JOIN roles r ON r.id = ur.role_id AND r.company_id = ?
             JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = ?'
        );
        $pStmt->execute([(int)$_SESSION['company_id'], (int)$_SESSION['user_id']]);
        $_SESSION['permission_keys'] = $pStmt->fetchAll(PDO::FETCH_COLUMN);
        // A tenant request must never carry platform-admin context (fix SEC-14)
        unset($_SESSION['super_admin_id'], $_SESSION['is_super_admin']);
        $user_checked = true;
    }
}
