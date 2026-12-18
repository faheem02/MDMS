<?php
/**
 * admin/login.php — Super-admin login
 *
 * Authenticates against the super_admins table.
 * On success:
 *   1. Wipes all tenant session variables (prevents session contamination).
 *   2. Regenerates session ID (prevents session fixation).
 *   3. Writes the super-admin session contract.
 *   4. Logs the login event to audit_logs (super_admin_id set, company_id/user_id NULL).
 *   5. Redirects to /admin/company_modules.php.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

// Already logged in as super-admin → redirect
if (!empty($_SESSION['super_admin_id'])) {
    header('Location: ' . BASE_URL . '/admin/company_modules.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email']    ?? '');
    $password =      $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $error = 'Email and password are required.';
    } else {
        $pdo = get_pdo();
        if (mdms_login_blocked($pdo, 'admin', $email)) {
            $error = 'Too many failed attempts. Please wait 15 minutes and try again.';
        } else {
        $stmt = $pdo->prepare(
            'SELECT id, name, email, password_plain, is_active
             FROM   super_admins
             WHERE  email = ?
             LIMIT  1'
        );
        $stmt->execute([$email]);
        $admin = $stmt->fetch();

        if (!$admin || $password !== $admin['password_plain']) {
            mdms_login_failed($pdo, 'admin', $email);
            $error = 'Invalid email or password.';
        } elseif (!(bool) $admin['is_active']) {
            $error = 'This super-admin account is disabled.';
        } else {
            // ── 1. Wipe ALL existing tenant session variables ─────────────
            // Golden Rule: list every key the tenant login.php can write.
            $tenant_keys = [
                'user_id', 'company_id', 'user_name',
                'is_owner', 'permission_keys', 'active_modules', 'company_name',
            ];
            mdms_login_succeeded($pdo, 'admin', $email);
            foreach ($tenant_keys as $key) {
                unset($_SESSION[$key]);
            }

            // ── 2. Regenerate session ID ──────────────────────────────────
            session_regenerate_id(true);

            // ── 3. Write super-admin session contract ─────────────────────
            $_SESSION['super_admin_id']    = (int)    $admin['id'];
            $_SESSION['super_admin_name']  =           $admin['name'];
            $_SESSION['super_admin_email'] =           $admin['email'];

            // ── 4. Update last login + write audit log ────────────────────
            $pdo->prepare(
                'UPDATE super_admins SET last_login_at = NOW() WHERE id = ?'
            )->execute([$admin['id']]);

            $pdo->prepare(
                'INSERT INTO audit_logs
                    (company_id, user_id, super_admin_id, action,
                     entity_type, entity_id, ip_address, user_agent)
                 VALUES (NULL, NULL, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $admin['id'],
                'super_admin.login',
                'super_admins',
                $admin['id'],
                $_SERVER['REMOTE_ADDR']  ?? null,
                isset($_SERVER['HTTP_USER_AGENT'])
                    ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
            ]);

            // ── 5. Redirect ───────────────────────────────────────────────
            header('Location: ' . BASE_URL . '/admin/company_modules.php');
            exit;
        }
        }
    }
}

$page_title = 'Super-Admin Login';
// Inline minimal HTML — does NOT use layout/header.php to stay fully isolated
// from the tenant layout and its BASE_URL assumptions.
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Super-Admin Login | <?= APP_NAME ?></title>
<?php require __DIR__ . '/../layout/auth_head.php'; ?>
</head>
<body class="admin-login-page min-vh-100 d-flex align-items-center justify-content-center p-4">

<div class="admin-login-shell">

            <div class="card admin-card">
                <div class="card-body p-4 p-sm-5">

                    <!-- Brand -->
                    <div class="text-center mb-4">
                        <div class="d-flex align-items-center justify-content-center gap-2 mb-3">
                            <div class="auth-logo-pill m-0"><img src="<?= BASE_URL ?>/assets/img/logo.svg" alt="<?= APP_NAME ?> logo"></div>
                        </div>
                        <h1 class="h4 fw-bold mb-1">BANAM KHATA</h1>
                        <span class="admin-badge">Super-Admin</span>
                        <p class="text-muted small mt-2 mb-0">System administration portal</p>
                    </div>

                    <!-- Error -->
                    <?php if ($error): ?>
                    <div id="adminLoginError"
                         class="alert alert-danger alert-dismissible fade show py-2" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                        <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
                    </div>
                    <?php endif; ?>

                    <!-- Form -->
                    <form id="superAdminLoginForm" method="POST" action="" novalidate>
                        <div class="mb-3">
                            <label for="saEmail" class="form-label fw-semibold">Email</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light">
                                    <i class="bi bi-envelope text-muted"></i>
                                </span>
                                <input type="email"
                                       id="saEmail"
                                       name="email"
                                       class="form-control"
                                       placeholder="admin@platform.com"
                                       value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                       required autofocus>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="saPassword" class="form-label fw-semibold">Password</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light">
                                    <i class="bi bi-lock text-muted"></i>
                                </span>
                                <input type="password"
                                       id="saPassword"
                                       name="password"
                                       class="form-control"
                                       placeholder="••••••••"
                                       required>
                                <button class="btn btn-outline-secondary" type="button"
                                        id="saTogglePw" title="Show/hide password">
                                    <i class="bi bi-eye" id="saTogglePwIcon"></i>
                                </button>
                            </div>
                        </div>

                        <div class="d-grid">
                            <button id="saLoginBtn" type="submit"
                                    class="btn btn-danger btn-lg fw-semibold admin-login-submit">
                                <i class="bi bi-shield-check me-1"></i> Sign In as Super-Admin
                            </button>
                        </div>
                    </form>

                </div>
            </div>

            <p class="text-center text-white-50 small mt-4 mb-0">
                &copy; 2026 BANAM KHATA &mdash; v<?= APP_VERSION ?>
                &nbsp;|&nbsp;
                <a href="<?= LOGIN_URL ?>" class="text-white-50">Tenant Login</a>
            </p>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.getElementById('saTogglePw').addEventListener('click', function () {
    const pw   = document.getElementById('saPassword');
    const icon = document.getElementById('saTogglePwIcon');
    pw.type = pw.type === 'password' ? 'text' : 'password';
    icon.classList.toggle('bi-eye');
    icon.classList.toggle('bi-eye-slash');
});
</script>
</body>
</html>
