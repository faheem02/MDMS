<?php
/**
 * auth/login.php — Login page
 *
 * Session contract written on success (defined in auth_guard.php):
 *   $_SESSION['user_id']         int
 *   $_SESSION['company_id']      int
 *   $_SESSION['user_name']       string
 *   $_SESSION['is_owner']        bool
 *   $_SESSION['permission_keys'] array of string
 *   $_SESSION['active_modules']  array of string
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

// Already logged in → redirect
if (!empty($_SESSION['user_id'])) {
    header('Location: ' . DASHBOARD_URL);
    exit;
}

$flash_msg  = '';
$flash_type = 'info';
if (!empty($_SESSION['_flash']) && is_array($_SESSION['_flash'])) {
    $flash_msg  = (string)($_SESSION['_flash']['msg'] ?? '');
    $flash_type = (string)($_SESSION['_flash']['type'] ?? 'info');
    unset($_SESSION['_flash']);
}

$error = '';
$need_company = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email        = trim($_POST['email']    ?? '');
    $password     =      $_POST['password'] ?? '';
    $company_code = trim($_POST['company_code'] ?? '');

    if ($email === '' || $password === '') {
        $error = 'Email and password are required.';
    } else {
        $pdo = get_pdo();

        if (mdms_login_blocked($pdo, 'tenant', $email)) {
            $error = 'Too many failed attempts. Please wait 15 minutes and try again.';
        } else {
            // Fix SEC-03: an e-mail may exist in several tenants (uniqueness is per company).
            // Fetch every match; if more than one, the user must supply the company code (slug).
            $stmt = $pdo->prepare(
                'SELECT u.id, u.name, u.password_plain, u.is_owner, u.is_active,
                        c.id AS company_id, c.is_active AS company_active, c.slug AS company_slug,
                        c.staff_login_disabled, c.expires_at,
                        (c.is_protected = 0 AND c.expires_at IS NOT NULL AND c.expires_at <= NOW()) AS company_expired,
                        COALESCE((SELECT cm.is_active FROM company_modules cm WHERE cm.company_id = c.id AND cm.module_key = "roles_permissions" LIMIT 1), 0) AS roles_mod_active
                 FROM   users u
                 JOIN   companies c ON c.id = u.company_id
                 WHERE  u.email = ?'
                 . ($company_code !== '' ? ' AND c.slug = ?' : '')
            );
            $stmt->execute($company_code !== '' ? [$email, $company_code] : [$email]);
            $matches = $stmt->fetchAll();

            $user = null;
            if (count($matches) > 1) {
                $need_company = true;
                $error = 'This e-mail is registered with more than one company. Please enter your company code.';
            } elseif (count($matches) === 1) {
                $user = $matches[0];
            }

            if ($need_company) {
                // handled above — show the company code field
            } elseif (!$user || $password !== $user['password_plain']) {
                mdms_login_failed($pdo, 'tenant', $email);
                $error = 'Invalid email or password.';
            } elseif (!(bool)$user['is_active']) {
                $error = 'Your account is disabled. Contact your administrator.';
            } elseif (!empty($user['company_expired'])) {
                $pdo->prepare('UPDATE companies SET is_active = 0 WHERE id = ? AND is_protected = 0')
                    ->execute([(int)$user['company_id']]);
                $error = 'Your trial/subscription timer has expired and your company account was automatically disabled. Please contact your administrator.';
            } elseif ((int)$user['company_active'] === 0) {
                // Fix SEC-15: no tenant (including #1) is exempt from deactivation
                $error = 'This company account has been deactivated. Please contact support.';
            } elseif (!(bool)$user['is_owner'] && (empty($user['roles_mod_active']) || !empty($user['staff_login_disabled']))) {
                $error = empty($user['roles_mod_active'])
                    ? 'Staff login is disabled for this company (Roles & Permissions is off). Please contact your company owner.'
                    : 'Staff login has been disabled by your company owner.';
            } else {
                // ── Build permission_keys from role assignments (own company roles only) ──
                $perm_stmt = $pdo->prepare(
                    'SELECT DISTINCT p.`key`
                     FROM   user_roles   ur
                     JOIN   roles r ON r.id = ur.role_id AND r.company_id = ?
                     JOIN   role_permissions rp ON rp.role_id    = ur.role_id
                     JOIN   permissions   p  ON p.id             = rp.permission_id
                     WHERE  ur.user_id = ?'
                );
                $perm_stmt->execute([$user['company_id'], $user['id']]);
                $permission_keys = $perm_stmt->fetchAll(PDO::FETCH_COLUMN);

                // ── Build active_modules for the company ─────────────────────
                $mod_stmt = $pdo->prepare(
                    'SELECT module_key FROM company_modules
                     WHERE  company_id = ? AND is_active = 1'
                );
                $mod_stmt->execute([$user['company_id']]);
                $active_modules = $mod_stmt->fetchAll(PDO::FETCH_COLUMN);

                mdms_login_succeeded($pdo, 'tenant', $email);

                // Fix SEC-14: a tenant session must never carry platform-admin keys
                foreach (array_keys($_SESSION) as $__k) {
                    if (str_starts_with((string)$__k, 'super_admin_')) {
                        unset($_SESSION[$__k]);
                    }
                }
                unset($_SESSION['is_super_admin'], $_SESSION['company_name'], $_SESSION['company_slug']);

                // ── Write the strict session contract ────────────────────────
                session_regenerate_id(true);   // prevent session fixation
                $_SESSION['user_id']         = (int)  $user['id'];
                $_SESSION['company_id']      = (int)  $user['company_id'];
                $_SESSION['user_name']       =         $user['name'];
                $_SESSION['is_owner']        = (bool)  $user['is_owner'];
                $_SESSION['permission_keys'] =         $permission_keys;
                $_SESSION['active_modules']  =         $active_modules;

                // Update last login timestamp
                $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')
                    ->execute([$user['id']]);

                header('Location: ' . DASHBOARD_URL);
                exit;
            }
        }
    }
}

$show_company = $need_company || !empty($_POST['company_code']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>" />
  <title>Sign in — <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
  <link rel="icon" type="image/svg+xml" href="<?= BASE_URL ?>/assets/img/logo.svg" />
  <link rel="alternate icon" type="image/png" href="<?= BASE_URL ?>/assets/img/logo.png" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=DM+Serif+Display:ital@0;1&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet" />
  <style>
    :root {
      --white: #ffffff;
      --paper: #f7f5f0;
      --paper-2: #f2efe8;
      --near-black: #121212;
      --ink: #1a1a1a;
      --gold: #A07302;
      --gold-soft: #c89a2e;
      --gold-wash: rgba(160, 115, 2, 0.08);
      --gold-border: rgba(160, 115, 2, 0.25);
      --warm-gray: #6f6a61;
      --warm-gray-light: #a8a29a;
      --border-cream: #e8e4da;
      --border-dark: #2a2a2a;
      --serif: 'DM Serif Display', Georgia, 'Times New Roman', serif;
      --sans: 'Inter', system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
      --radius-sm: 8px;
      --radius-md: 12px;
      --radius-lg: 20px;
      --radius-xl: 28px;
      --error: #c0392b;
      --success: #4a8c5e;
    }

    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    html { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; }
    body {
      font-family: var(--sans);
      background-color: var(--white);
      color: var(--ink);
      font-size: 16px;
      line-height: 1.6;
      min-height: 100vh;
    }
    [hidden] { display: none !important; }
    body::after {
      content: '';
      position: fixed;
      inset: 0;
      pointer-events: none;
      z-index: 9998;
      opacity: 0.025;
      background-image: url("data:image/svg+xml,%3Csvg viewBox='0 0 256 256' xmlns='http://www.w3.org/2000/svg'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='0.9' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)'/%3E%3C/svg%3E");
    }
    a { color: inherit; text-decoration: none; }
    button { font-family: inherit; cursor: pointer; border: none; background: none; }
    svg { display: block; }

    .signin-page { display: grid; grid-template-columns: 0.9fr 1.1fr; min-height: 100vh; }

    .signin-aside {
      background-color: var(--near-black);
      color: var(--paper);
      padding: 44px 48px;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      position: relative;
      overflow: hidden;
    }
    .signin-aside::before {
      content: '';
      position: absolute;
      bottom: -220px;
      left: -140px;
      width: 560px;
      height: 560px;
      border-radius: 50%;
      background: radial-gradient(circle, rgba(160, 115, 2, 0.18) 0%, transparent 68%);
      pointer-events: none;
    }
    .aside__brand {
      display: inline-flex;
      align-items: center;
      gap: 10px;
      font-family: var(--serif);
      font-size: 1.35rem;
      letter-spacing: 0.02em;
      position: relative;
      z-index: 1;
    }
    .aside__mark {
      width: 30px;
      height: 30px;
      border-radius: 50%;
      background: var(--gold);
      color: var(--white);
      display: flex;
      align-items: center;
      justify-content: center;
      font-family: var(--serif);
      font-size: 0.95rem;
    }
    .aside__body { position: relative; z-index: 1; max-width: 380px; margin: 48px 0; }
    .aside__title {
      font-family: var(--serif);
      font-weight: 400;
      font-size: clamp(2rem, 2.6vw, 2.6rem);
      line-height: 1.12;
      letter-spacing: -0.02em;
      margin-bottom: 18px;
    }
    .aside__title em { font-style: italic; color: var(--gold-soft); }
    .aside__desc { font-size: 0.94rem; line-height: 1.7; color: var(--warm-gray-light); margin-bottom: 36px; }
    .aside__list { list-style: none; display: flex; flex-direction: column; gap: 16px; }
    .aside__list li { display: flex; align-items: flex-start; gap: 12px; font-size: 0.88rem; line-height: 1.55; color: #d7d3ca; }
    .aside__check {
      flex-shrink: 0;
      width: 18px;
      height: 18px;
      border-radius: 50%;
      background: rgba(160, 115, 2, 0.18);
      border: 1px solid rgba(160, 115, 2, 0.45);
      display: flex;
      align-items: center;
      justify-content: center;
      margin-top: 1px;
    }
    .aside__check svg { width: 10px; height: 10px; stroke: var(--gold-soft); fill: none; stroke-width: 2.5; stroke-linecap: round; stroke-linejoin: round; }
    .aside__foot {
      position: relative;
      z-index: 1;
      display: flex;
      align-items: center;
      gap: 12px;
      padding-top: 24px;
      border-top: 1px solid var(--border-dark);
      font-size: 0.74rem;
      color: var(--warm-gray-light);
    }
    .aside__avatars { display: flex; }
    .aside__avatars span {
      width: 26px;
      height: 26px;
      border-radius: 50%;
      background: #1e1e1e;
      border: 1px solid #333;
      display: flex;
      align-items: center;
      justify-content: center;
      font-family: var(--serif);
      font-size: 0.66rem;
      color: var(--gold-soft);
      margin-left: -7px;
    }
    .aside__avatars span:first-child { margin-left: 0; }

    .signin-main { display: flex; flex-direction: column; padding: 40px 48px 32px; position: relative; }
    .signin-main__top {
      display: flex;
      align-items: center;
      justify-content: flex-end;
      gap: 8px;
      font-size: 0.82rem;
      color: var(--warm-gray);
      margin-bottom: auto;
    }
    .signin-main__top a { color: var(--gold); font-weight: 500; transition: color 0.2s ease; }
    .signin-main__top a:hover { color: #8a6301; }
    .signin-main__inner { width: 100%; max-width: 440px; margin: 48px auto; }
    .signin__title { font-family: var(--serif); font-weight: 400; font-size: clamp(1.9rem, 2.8vw, 2.4rem); line-height: 1.14; letter-spacing: -0.02em; margin-bottom: 10px; }
    .signin__subtitle { font-size: 0.92rem; color: var(--warm-gray); margin-bottom: 28px; }

    .auth-alert {
      padding: 12px 14px;
      border-radius: var(--radius-sm);
      font-size: 0.84rem;
      line-height: 1.5;
      margin-bottom: 20px;
      border: 1px solid;
    }
    .auth-alert--danger { background: rgba(192, 57, 43, 0.08); border-color: rgba(192, 57, 43, 0.28); color: #96281b; }
    .auth-alert--info, .auth-alert--success { background: var(--gold-wash); border-color: var(--gold-border); color: var(--ink); }

    .form-field { margin-bottom: 18px; position: relative; }
    .form-field label {
      display: flex;
      align-items: center;
      justify-content: space-between;
      font-size: 0.78rem;
      font-weight: 500;
      color: var(--ink);
      margin-bottom: 7px;
    }
    .form-field input {
      width: 100%;
      padding: 13px 15px;
      border-radius: var(--radius-sm);
      border: 1px solid var(--border-cream);
      background: var(--white);
      font-family: var(--sans);
      font-size: 0.9rem;
      color: var(--ink);
      transition: border-color 0.2s ease, box-shadow 0.2s ease;
    }
    .form-field input::placeholder { color: var(--warm-gray-light); }
    .form-field input:focus { outline: none; border-color: var(--gold); box-shadow: 0 0 0 3px var(--gold-wash); }
    .form-field.is-invalid input { border-color: var(--error); box-shadow: 0 0 0 3px rgba(192, 57, 43, 0.08); }
    .form-error { display: none; font-size: 0.72rem; color: var(--error); margin-top: 6px; }
    .form-field.is-invalid .form-error { display: block; }
    .field-hint { display: block; font-size: 0.72rem; color: var(--warm-gray); margin-top: 6px; }

    .password-wrap { position: relative; }
    .password-wrap input { padding-right: 48px; }
    .password-toggle {
      position: absolute;
      top: 50%;
      right: 6px;
      transform: translateY(-50%);
      width: 36px;
      height: 36px;
      border-radius: var(--radius-sm);
      display: flex;
      align-items: center;
      justify-content: center;
      color: var(--warm-gray-light);
      transition: color 0.2s ease, background 0.2s ease;
    }
    .password-toggle:hover { color: var(--ink); background: var(--paper); }
    .password-toggle svg { width: 17px; height: 17px; stroke: currentColor; fill: none; stroke-width: 1.7; stroke-linecap: round; stroke-linejoin: round; }

    .signin-options { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin: 4px 0 26px; flex-wrap: wrap; }
    .checkbox-field { display: flex; align-items: center; gap: 9px; }
    .checkbox-field input[type="checkbox"] {
      appearance: none;
      -webkit-appearance: none;
      flex-shrink: 0;
      width: 17px;
      height: 17px;
      border-radius: 4px;
      border: 1px solid var(--border-cream);
      background: var(--white);
      cursor: pointer;
      position: relative;
      transition: border-color 0.2s ease, background 0.2s ease;
    }
    .checkbox-field input[type="checkbox"]:checked { background: var(--gold); border-color: var(--gold); }
    .checkbox-field input[type="checkbox"]:checked::after {
      content: '';
      position: absolute;
      left: 5px;
      top: 2px;
      width: 4px;
      height: 8px;
      border: solid var(--white);
      border-width: 0 2px 2px 0;
      transform: rotate(45deg);
    }
    .checkbox-field input[type="checkbox"]:focus-visible { outline: none; box-shadow: 0 0 0 3px var(--gold-wash); }
    .checkbox-field label { font-size: 0.8rem; color: var(--warm-gray); cursor: pointer; user-select: none; }

    .btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      font-family: var(--sans);
      font-weight: 500;
      font-size: 0.92rem;
      line-height: 1;
      padding: 15px 26px;
      border-radius: var(--radius-md);
      transition: all 0.25s cubic-bezier(0.22, 1, 0.36, 1);
      white-space: nowrap;
    }
    .btn--gold { background-color: var(--gold); color: var(--white); box-shadow: 0 0 0 1px var(--gold); }
    .btn--gold:hover:not(:disabled) { background-color: #8a6301; box-shadow: 0 0 0 1px #8a6301; transform: translateY(-1px); }
    .btn--gold:disabled { opacity: 0.75; cursor: progress; transform: none; }
    .btn--full { width: 100%; }
    .btn__spinner {
      width: 15px;
      height: 15px;
      border: 2px solid rgba(255, 255, 255, 0.35);
      border-top-color: var(--white);
      border-radius: 50%;
      animation: spin 0.7s linear infinite;
    }
    @keyframes spin { to { transform: rotate(360deg); } }

    .signin-prompt { text-align: center; font-size: 0.84rem; color: var(--warm-gray); margin-top: 26px; }
    .signin-prompt a { color: var(--gold); font-weight: 500; transition: color 0.2s ease; }
    .signin-prompt a:hover { color: #8a6301; }
    .signin-main__foot { margin-top: auto; padding-top: 28px; text-align: center; font-size: 0.72rem; color: var(--warm-gray-light); }

    @media (max-width: 980px) {
      .signin-page { grid-template-columns: 1fr; }
      .signin-aside { display: none !important; }
      .signin-main { padding: 28px 24px; min-height: 100vh; }
      .signin-main__top { justify-content: space-between; }
      .signin-main__inner { margin: 28px auto 36px; }
    }
    @media (max-width: 480px) {
      .signin-main { padding: 24px 18px 20px; }
      .signin__title { font-size: 1.7rem; }
      .signin-options { justify-content: space-between; }
    }
    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { animation-duration: 0.01ms !important; animation-iteration-count: 1 !important; transition-duration: 0.01ms !important; }
    }
  </style>
</head>
<body>

  <div class="signin-page">

    <aside class="signin-aside">
      <a href="<?= BASE_URL ?>/" class="aside__brand">
        <span class="aside__mark">B</span>
        BANAM KHATA
      </a>

      <div class="aside__body">
        <h1 class="aside__title">
          Welcome<br />
          <em>back.</em>
        </h1>
        <p class="aside__desc">
          Sign in to see your entire distribution operation in one live view —
          warehouses, routes, and orders, all in real time.
        </p>

        <ul class="aside__list">
          <li>
            <span class="aside__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
            Live inventory across every location
          </li>
          <li>
            <span class="aside__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
            Route planning and dispatch in one place
          </li>
          <li>
            <span class="aside__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
            Analytics that answer questions in seconds
          </li>
        </ul>
      </div>

      <div class="aside__foot">
        <div class="aside__avatars">
          <span>BK</span>
          <span>JR</span>
          <span>AL</span>
        </div>
        <span>Trusted by 2,400+ operators</span>
      </div>
    </aside>

    <main class="signin-main">
      <div class="signin-main__top">
        <span>New to <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?>?</span>
        <a href="<?= BASE_URL ?>/auth/onboarding.php">Create an account</a>
      </div>

      <div class="signin-main__inner">

        <form class="signin-form" id="signinForm" method="POST" action="" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>" />
          <h2 class="signin__title">Sign in to your account</h2>
          <p class="signin__subtitle">
            Enter your work email and password to continue.
          </p>

          <?php if ($error !== ''): ?>
            <div class="auth-alert auth-alert--danger" role="alert">
              <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            </div>
          <?php elseif ($flash_msg !== ''): ?>
            <div class="auth-alert auth-alert--<?= $flash_type === 'danger' ? 'danger' : 'info' ?>" role="status">
              <?= htmlspecialchars($flash_msg, ENT_QUOTES, 'UTF-8') ?>
            </div>
          <?php endif; ?>

          <div class="form-field">
            <label for="f-email">Email address</label>
            <input
              id="f-email"
              name="email"
              type="email"
              placeholder="jane@company.com"
              autocomplete="email"
              value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
              required
              autofocus
            />
            <span class="form-error">Please enter a valid email address.</span>
          </div>

          <div class="form-field" id="companyCodeGroup" <?= $show_company ? '' : 'hidden' ?>>
            <label for="f-company-code">Company code</label>
            <input
              id="f-company-code"
              name="company_code"
              type="text"
              placeholder="your-company-code"
              value="<?= htmlspecialchars($_POST['company_code'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
              <?= $need_company ? 'required' : '' ?>
            />
            <span class="field-hint">Only needed when your email is used by more than one company.</span>
            <span class="form-error">Please enter your company code.</span>
          </div>

          <div class="form-field">
            <label for="f-password">Password</label>
            <div class="password-wrap">
              <input
                id="f-password"
                name="password"
                type="password"
                placeholder="Enter your password"
                autocomplete="current-password"
                required
              />
              <button
                type="button"
                class="password-toggle"
                id="passwordToggle"
                aria-label="Show password"
                aria-pressed="false"
              >
                <svg id="eyeIcon" viewBox="0 0 24 24">
                  <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                  <circle cx="12" cy="12" r="3"/>
                </svg>
              </button>
            </div>
            <span class="form-error">Please enter your password.</span>
          </div>

          <div class="signin-options">
            <div class="checkbox-field">
              <input type="checkbox" id="f-remember" name="remember" checked />
              <label for="f-remember">Keep me signed in</label>
            </div>
          </div>

          <button type="submit" class="btn btn--gold btn--full" id="submitBtn">
            Sign in
          </button>

          <p class="signin-prompt">
            Don't have an account? <a href="<?= BASE_URL ?>/auth/onboarding.php">Start your free trial</a>
          </p>
        </form>

      </div>

      <div class="signin-main__foot">
        &copy; 2026 BANAM KHATA. All rights reserved.
      </div>
    </main>

  </div>

  <script>
    (function () {
      'use strict';

      const form = document.getElementById('signinForm');
      const submitBtn = document.getElementById('submitBtn');
      const emailInput = document.getElementById('f-email');
      const companyGroup = document.getElementById('companyCodeGroup');
      const companyInput = document.getElementById('f-company-code');
      const passwordInput = document.getElementById('f-password');
      const passwordToggle = document.getElementById('passwordToggle');
      const rememberCheckbox = document.getElementById('f-remember');

      try {
        const savedEmail = localStorage.getItem('mdms_saved_email');
        const remembered = localStorage.getItem('mdms_remember') === '1';
        if (!emailInput.value && savedEmail && remembered) {
          emailInput.value = savedEmail;
          rememberCheckbox.checked = true;
        }
      } catch (e) {}

      passwordToggle.addEventListener('click', () => {
        const isPassword = passwordInput.type === 'password';
        passwordInput.type = isPassword ? 'text' : 'password';
        passwordToggle.setAttribute('aria-pressed', String(isPassword));
        passwordToggle.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');

        const icon = document.getElementById('eyeIcon');
        if (isPassword) {
          icon.innerHTML =
            '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>' +
            '<path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>' +
            '<line x1="1" y1="1" x2="23" y2="23"/>';
        } else {
          icon.innerHTML =
            '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>' +
            '<circle cx="12" cy="12" r="3"/>';
        }
      });

      form.querySelectorAll('input').forEach((input) => {
        input.addEventListener('input', () => {
          const field = input.closest('.form-field');
          if (field) field.classList.remove('is-invalid');
        });
      });

      function validate() {
        let valid = true;

        const emailField = emailInput.closest('.form-field');
        const emailOk = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailInput.value.trim());
        emailField.classList.toggle('is-invalid', !emailOk);
        if (!emailOk) valid = false;

        if (companyGroup && !companyGroup.hidden && companyInput && companyInput.hasAttribute('required')) {
          const ccOk = companyInput.value.trim().length > 0;
          companyGroup.classList.toggle('is-invalid', !ccOk);
          if (!ccOk) valid = false;
        }

        const passwordField = passwordInput.closest('.form-field');
        const passwordOk = passwordInput.value.length >= 1;
        passwordField.classList.toggle('is-invalid', !passwordOk);
        if (!passwordOk) valid = false;

        return valid;
      }

      form.addEventListener('submit', (e) => {
        if (!validate()) {
          e.preventDefault();
          const firstInvalid = form.querySelector('.is-invalid input');
          if (firstInvalid) firstInvalid.focus();
          return;
        }

        const email = emailInput.value.trim();
        try {
          if (rememberCheckbox.checked) {
            localStorage.setItem('mdms_saved_email', email);
            localStorage.setItem('mdms_remember', '1');
          } else {
            localStorage.removeItem('mdms_saved_email');
            localStorage.removeItem('mdms_remember');
          }
        } catch (err) {}

        submitBtn.innerHTML = '<span class="btn__spinner" aria-hidden="true"></span> Signing in…';
        setTimeout(() => { submitBtn.disabled = true; }, 0);
      });
    })();
  </script>
</body>
</html>
