<?php
/**
 * auth/onboarding.php — Tenant Sign Up & Atomic Provisioning
 *
 * Atomically provisions:
 *   companies, chart_of_accounts (seed_default_coa), company_modules (activate_package),
 *   company_features (seed_package_features), branches & default warehouse, base UOM,
 *   owner users row (password_plain), Owner role (create_owner_role),
 *   document_sequences, and audit_logs inside a single PDO transaction.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php';

// Already logged in — go to dashboard
if (!empty($_SESSION['user_id'])) {
    header('Location: ' . DASHBOARD_URL);
    exit;
}

$pdo   = get_pdo();
$error = '';

$raw_plan = strtolower(trim((string)($_POST['plan'] ?? $_GET['plan'] ?? 'tier2')));
$selected_plan = match ($raw_plan) {
    'tier1', 'starter', '1', 'tier 1' => 'tier1',
    'tier3', 'custom', 'premium', 'enterprise', '3', 'tier 3' => 'tier3',
    default => 'tier2',
};
// v12 ON-01: self-signup is capped at Tier 2. A Custom / Tier 3 request is recorded for a
// specialist follow-up and provisioned as Tier 2 for the 14-day trial.
$requested_package = $selected_plan === 'tier3' ? 'tier3' : null;
$provision_plan    = $selected_plan === 'tier3' ? 'tier2' : $selected_plan;
$error_link = false;
$tier_num = match ($selected_plan) {
    'tier1' => 1,
    'tier3' => 3,
    default => 2,
};

$form_name    = trim((string)($_POST['name'] ?? $_POST['user_name'] ?? ''));
$form_email   = trim((string)($_POST['email'] ?? $_POST['user_email'] ?? $_POST['company_email'] ?? ''));
$form_company = trim((string)($_POST['company'] ?? $_POST['company_name'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once __DIR__ . '/../includes/security.php';
    $user_pass = (string)($_POST['password'] ?? $_POST['user_pass'] ?? '');
    $has_terms = !empty($_POST['terms']);
    $client_ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $dupUser = $pdo->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1');
    $dupUser->execute([$form_email]);

    $signup_blocked = mdms_signup_blocked($pdo, $client_ip);
    if (!$signup_blocked) {
        mdms_signup_record($pdo, $client_ip, $form_email, false);   // every attempt counts toward the hourly cap
    }
    if ($signup_blocked) {
        // v12 ON-02: max 5 signups per IP per hour
        http_response_code(429);
        $error = 'Too many sign-up attempts from your network. Please try again in an hour.';
    } elseif ($form_name === '' || mb_strlen($form_name) < 2) {
        $error = 'Please enter your full name.';
    } elseif (!filter_var($form_email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid work email.';
    } elseif ($form_company === '' || mb_strlen($form_company) < 2) {
        $error = 'Please enter your company name.';
    } elseif (strlen($user_pass) < 8) {
        $error = 'Please create a password with at least 8 characters.';
    } elseif (!$has_terms) {
        $error = 'Please agree to the Terms of Service and Privacy Policy to continue.';
    } elseif ($dupUser->fetchColumn()) {
        // v12 ON-02: one login per email across all tenants
        $error = 'An account with this email already exists. Please sign in instead.';
        $error_link = true;
    } else {
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($form_company));
        $slug = trim((string)$slug, '-');
        if ($slug === '') {
            $slug = 'company-' . substr(bin2hex(random_bytes(4)), 0, 6);
        }

        $dup = $pdo->prepare('SELECT id FROM companies WHERE slug = ? LIMIT 1');
        $dup->execute([$slug]);
        if ($dup->fetch()) {
            $slug .= '-' . substr(bin2hex(random_bytes(3)), 0, 4);
        }

        try {
            $pdo->beginTransaction();

            // 1. Company (default 14-day trial window)
            $pdo->prepare(
                "INSERT INTO companies (name, slug, email, country, currency, package_key, requested_package, is_active, trial_duration_value, trial_duration_unit, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1, 14, 'days', DATE_ADD(NOW(), INTERVAL 14 DAY))"
            )->execute([
                $form_company,
                $slug,
                $form_email,
                'Pakistan',
                'PKR',
                $provision_plan,
                $requested_package,
            ]);
            $company_id = (int)$pdo->lastInsertId();

            // 2-4. COA template, package modules & tier features
            seed_default_coa($pdo, $company_id);
            activate_package($pdo, $company_id, $provision_plan);
            seed_package_features($pdo, $company_id, $provision_plan);

            // 5. Default branch + warehouse (is_default = 1)
            $org = create_default_branch_and_warehouse($pdo, $company_id);

            // 6. Base UOM
            $pdo->prepare(
                'INSERT INTO units_of_measure (company_id, name, abbreviation, is_base, is_active)
                 VALUES (?, "Piece", "Pcs", 1, 1)'
            )->execute([$company_id]);

            // 7. Owner User (SEC-02 plaintext password contract)
            $pdo->prepare(
                'INSERT INTO users (company_id, name, email, password_plain, is_owner, is_active)
                 VALUES (?, ?, ?, ?, 1, 1)'
            )->execute([$company_id, $form_name, $form_email, $user_pass]);
            $user_id = (int)$pdo->lastInsertId();

            // 8. Owner Role & full permissions
            create_owner_role($pdo, $company_id, $user_id);

            // 9. Document sequences
            $pdo->prepare(
                'INSERT IGNORE INTO document_sequences (company_id, doc_type, prefix, last_number, pad_length)
                 VALUES (?, "invoice", "INV-", 0, 5), (?, "sku", "SKU-", 0, 4)'
            )->execute([$company_id, $company_id]);

            // 10. Audit log
            $pdo->prepare(
                'INSERT INTO audit_logs
                    (company_id, user_id, action, entity_type, entity_id, new_data, ip_address, user_agent)
                 VALUES (?, ?, "company.onboarded", "company", ?, ?, ?, ?)'
            )->execute([
                $company_id,
                $user_id,
                $company_id,
                json_encode([
                    'company'      => $form_company,
                    'slug'         => $slug,
                    'package_key'  => $provision_plan,
                    'requested_package' => $requested_package,
                    'warehouse_id' => $org['warehouse_id'] ?? null,
                ]),
                $_SERVER['REMOTE_ADDR'] ?? null,
                isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
            ]);

            // 11. Active modules + permission keys
            $mods = $pdo->prepare('SELECT module_key FROM company_modules WHERE company_id = ? AND is_active = 1');
            $mods->execute([$company_id]);
            $active_modules = $mods->fetchAll(PDO::FETCH_COLUMN);

            $perms_row = $pdo->prepare(
                'SELECT DISTINCT p.`key`
                 FROM permissions p
                 JOIN role_permissions rp ON rp.permission_id = p.id
                 JOIN user_roles ur ON ur.role_id = rp.role_id
                 WHERE ur.user_id = ?'
            );
            $perms_row->execute([$user_id]);
            $permission_keys = $perms_row->fetchAll(PDO::FETCH_COLUMN);

            $pdo->commit();

            // Isolate from any platform-admin session keys (SEC-14)
            foreach (array_keys($_SESSION) as $__k) {
                if (str_starts_with((string)$__k, 'super_admin_')) {
                    unset($_SESSION[$__k]);
                }
            }
            unset($_SESSION['is_super_admin'], $_SESSION['_onboard'], $_SESSION['_onboard_co']);

            session_regenerate_id(true);
            $_SESSION['user_id']         = $user_id;
            $_SESSION['company_id']      = $company_id;
            $_SESSION['company_name']    = $form_company;
            $_SESSION['company_slug']    = $slug;
            $_SESSION['user_name']       = $form_name;
            $_SESSION['is_owner']        = true;
            $_SESSION['active_modules']  = $active_modules;
            $_SESSION['permission_keys'] = $permission_keys;

            $pdo->prepare('UPDATE signup_attempts SET succeeded = 1 WHERE ip_address = ? AND email = ? ORDER BY id DESC LIMIT 1')->execute([$client_ip, mb_substr($form_email, 0, 190)]);
            flash($requested_package
                ? 'Welcome to ' . APP_NAME . '! Your 14-day trial runs on Tier 2. A specialist will contact you shortly to set up your Custom (Tier 3) package.'
                : 'Welcome to ' . APP_NAME . '! Your account is ready.');
            header('Location: ' . DASHBOARD_URL);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Setup failed: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>" />
  <title>Create your account — <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></title>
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

    .signup-page { display: grid; grid-template-columns: 0.9fr 1.1fr; min-height: 100vh; }

    .signup-aside {
      background-color: var(--near-black);
      color: var(--paper);
      padding: 44px 48px;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      position: relative;
      overflow: hidden;
    }
    .signup-aside::before {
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

    .signup-main { display: flex; flex-direction: column; padding: 40px 48px 32px; position: relative; }
    .signup-main__top {
      display: flex;
      align-items: center;
      justify-content: flex-end;
      gap: 8px;
      font-size: 0.82rem;
      color: var(--warm-gray);
      margin-bottom: auto;
    }
    .signup-main__top a { color: var(--gold); font-weight: 500; transition: color 0.2s ease; }
    .signup-main__top a:hover { color: #8a6301; }
    .signup-main__inner { width: 100%; max-width: 440px; margin: 40px auto; }
    .signup__eyebrow {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      background-color: var(--gold-wash);
      border: 1px solid var(--gold-border);
      color: var(--gold);
      font-size: 0.7rem;
      font-weight: 600;
      letter-spacing: 0.12em;
      text-transform: uppercase;
      padding: 5px 12px;
      border-radius: 100px;
      margin-bottom: 20px;
    }
    .signup__title { font-family: var(--serif); font-weight: 400; font-size: clamp(1.9rem, 2.8vw, 2.4rem); line-height: 1.14; letter-spacing: -0.02em; margin-bottom: 10px; }
    .signup__subtitle { font-size: 0.92rem; color: var(--warm-gray); margin-bottom: 28px; }

    .auth-alert {
      padding: 12px 14px;
      border-radius: var(--radius-sm);
      font-size: 0.84rem;
      line-height: 1.5;
      margin-bottom: 20px;
      border: 1px solid rgba(192, 57, 43, 0.28);
      background: rgba(192, 57, 43, 0.08);
      color: #96281b;
    }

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
    .form-field input,
    .form-field select {
      width: 100%;
      padding: 13px 15px;
      border-radius: var(--radius-sm);
      border: 1px solid var(--border-cream);
      background: var(--white);
      font-family: var(--sans);
      font-size: 0.9rem;
      color: var(--ink);
      transition: border-color 0.2s ease, box-shadow 0.2s ease;
      appearance: none;
    }
    .form-field select {
      background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' fill='none' stroke='%236f6a61' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
      background-repeat: no-repeat;
      background-position: right 15px center;
      padding-right: 38px;
      cursor: pointer;
    }
    .form-field input::placeholder { color: var(--warm-gray-light); }
    .form-field input:focus, .form-field select:focus { outline: none; border-color: var(--gold); box-shadow: 0 0 0 3px var(--gold-wash); }
    .form-field.is-invalid input, .form-field.is-invalid select { border-color: var(--error); box-shadow: 0 0 0 3px rgba(192, 57, 43, 0.08); }
    .form-error { display: none; font-size: 0.72rem; color: var(--error); margin-top: 6px; }
    .form-field.is-invalid .form-error { display: block; }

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

    .strength { display: flex; align-items: center; gap: 10px; margin-top: 9px; opacity: 0; transition: opacity 0.25s ease; }
    .strength.is-active { opacity: 1; }
    .strength__bars { display: flex; gap: 4px; flex: 1; }
    .strength__bars span { height: 4px; flex: 1; border-radius: 100px; background: var(--border-cream); transition: background 0.25s ease; }
    .strength__label { font-size: 0.68rem; font-weight: 600; letter-spacing: 0.02em; color: var(--warm-gray-light); min-width: 52px; text-align: right; transition: color 0.25s ease; }
    .strength[data-score="1"] .strength__bars span:nth-child(1) { background: #c0392b; }
    .strength[data-score="1"] .strength__label { color: #c0392b; }
    .strength[data-score="2"] .strength__bars span:nth-child(-n+2) { background: #d08c26; }
    .strength[data-score="2"] .strength__label { color: #b8761b; }
    .strength[data-score="3"] .strength__bars span:nth-child(-n+3) { background: var(--gold); }
    .strength[data-score="3"] .strength__label { color: var(--gold); }
    .strength[data-score="4"] .strength__bars span { background: var(--success); }
    .strength[data-score="4"] .strength__label { color: var(--success); }

    .checkbox-field { display: flex; align-items: flex-start; gap: 10px; margin: 22px 0 24px; }
    .checkbox-field input[type="checkbox"] {
      appearance: none;
      -webkit-appearance: none;
      flex-shrink: 0;
      width: 17px;
      height: 17px;
      margin-top: 2px;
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
    .checkbox-field.is-invalid input[type="checkbox"] { border-color: var(--error); }
    .checkbox-field label { font-size: 0.78rem; line-height: 1.55; color: var(--warm-gray); cursor: pointer; }
    .checkbox-field label a { color: var(--gold); text-decoration: underline; text-underline-offset: 2px; }
    .checkbox-error { display: none; font-size: 0.72rem; color: var(--error); margin-top: -14px; margin-bottom: 18px; }
    .checkbox-field.is-invalid ~ .checkbox-error { display: block; }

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

    .form-note { font-size: 0.72rem; color: var(--warm-gray-light); text-align: center; margin-top: 20px; line-height: 1.6; }
    .signup-main__foot { margin-top: auto; padding-top: 28px; text-align: center; font-size: 0.72rem; color: var(--warm-gray-light); }

    @media (max-width: 980px) {
      .signup-page { grid-template-columns: 1fr; }
      .signup-aside { display: none !important; }
      .signup-main { padding: 28px 24px; min-height: 100vh; }
      .signup-main__top { justify-content: space-between; }
      .signup-main__inner { margin: 28px auto 36px; }
    }
    @media (max-width: 480px) {
      .signup-main { padding: 24px 18px 20px; }
      .signup__title { font-size: 1.7rem; }
    }
    @media (prefers-reduced-motion: reduce) {
      *, *::before, *::after { animation-duration: 0.01ms !important; animation-iteration-count: 1 !important; transition-duration: 0.01ms !important; }
    }
  </style>
</head>
<body>

  <div class="signup-page">

    <aside class="signup-aside">
      <a href="<?= BASE_URL ?>/" class="aside__brand">
        <span class="aside__mark">B</span>
        BANAM KHATA
      </a>

      <div class="aside__body">
        <h1 class="aside__title">
          Move goods.<br />
          <em>Know everything.</em>
        </h1>
        <p class="aside__desc">
          Start your 14-day free trial and see your entire distribution
          operation in one live view — warehouses, routes, and orders.
        </p>

        <ul class="aside__list">
          <li>
            <span class="aside__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
            Real-time inventory across every location
          </li>
          <li>
            <span class="aside__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
            Dynamic route planning and dispatch
          </li>
          <li>
            <span class="aside__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
            Analytics that answer questions in seconds
          </li>
          <li>
            <span class="aside__check"><svg viewBox="0 0 12 12"><polyline points="2 6 5 9 10 3"/></svg></span>
            No credit card required to get started
          </li>
        </ul>
      </div>

      <div class="aside__foot">
        <div class="aside__avatars">
          <span>BK</span>
          <span>JR</span>
          <span>AL</span>
        </div>
        <span>Join 2,400+ operators on <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></span>
      </div>
    </aside>

    <main class="signup-main">
      <div class="signup-main__top">
        <span>Already have an account?</span>
        <a href="<?= BASE_URL ?>/auth/login.php">Sign in</a>
      </div>

      <div class="signup-main__inner">

        <form class="signup-form" id="signupForm" method="POST" action="" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>" />
          <span class="signup__eyebrow">14-day free trial</span>
          <h2 class="signup__title">Create your <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> account</h2>
          <p class="signup__subtitle">
            No credit card required. Cancel anytime.
          </p>

          <?php if ($error !== ''): ?>
            <div class="auth-alert" role="alert">
              <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
              <?php if ($error_link): ?> <a href="login.php">Go to sign in</a><?php endif; ?>
            </div>
          <?php endif; ?>

          <div class="form-field">
            <label for="f-name">Full name</label>
            <input
              id="f-name"
              name="name"
              type="text"
              placeholder="Jane Cooper"
              autocomplete="name"
              value="<?= htmlspecialchars($form_name, ENT_QUOTES, 'UTF-8') ?>"
              required
            />
            <span class="form-error">Please enter your full name.</span>
          </div>

          <div class="form-field">
            <label for="f-email">Work email</label>
            <input
              id="f-email"
              name="email"
              type="email"
              placeholder="jane@company.com"
              autocomplete="email"
              value="<?= htmlspecialchars($form_email, ENT_QUOTES, 'UTF-8') ?>"
              required
            />
            <span class="form-error">Please enter a valid work email.</span>
          </div>

          <div class="form-field">
            <label for="f-company">Company</label>
            <input
              id="f-company"
              name="company"
              type="text"
              placeholder="Northline Distribution"
              autocomplete="organization"
              value="<?= htmlspecialchars($form_company, ENT_QUOTES, 'UTF-8') ?>"
              required
            />
            <span class="form-error">Please enter your company name.</span>
          </div>

          <div class="form-field">
            <label for="f-plan">Plan</label>
            <select id="f-plan" name="plan">
              <option value="tier1"<?= $selected_plan === 'tier1' ? ' selected' : '' ?>>Tier 1 — Core Distribution</option>
              <option value="tier2"<?= $selected_plan === 'tier2' ? ' selected' : '' ?>>Tier 2 — Growth &amp; Multi-Warehouse</option>
              <option value="tier3"<?= $selected_plan === 'tier3' ? ' selected' : '' ?>>Custom — Full Enterprise Suite (specialist setup · trial on Tier 2)</option>
            </select>
          </div>

          <div class="form-field">
            <label for="f-password">Password</label>
            <div class="password-wrap">
              <input
                id="f-password"
                name="password"
                type="password"
                placeholder="Create a strong password"
                autocomplete="new-password"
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
            <div class="strength" id="strength" data-score="0">
              <div class="strength__bars">
                <span></span><span></span><span></span><span></span>
              </div>
              <span class="strength__label" id="strengthLabel">—</span>
            </div>
            <span class="form-error">Please create a password with at least 8 characters.</span>
          </div>

          <div class="checkbox-field" id="termsField">
            <input type="checkbox" id="f-terms" name="terms" value="1"<?= !empty($_POST['terms']) ? ' checked' : '' ?> required />
            <label for="f-terms">
              I agree to the <a href="#">Terms of Service</a> and
              <a href="#">Privacy Policy</a>.
            </label>
          </div>
          <p class="checkbox-error" id="termsError">
            Please accept the terms to continue.
          </p>

          <button type="submit" class="btn btn--gold btn--full" id="submitBtn">
            Start free trial
          </button>

          <p class="form-note">
            By creating an account you agree to receive product updates from
            <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?>. You can unsubscribe at any time.
          </p>
        </form>

      </div>

      <div class="signup-main__foot">
        &copy; 2026 BANAM KHATA. All rights reserved.
      </div>
    </main>

  </div>

  <script>
    (function () {
      'use strict';

      const form = document.getElementById('signupForm');
      const submitBtn = document.getElementById('submitBtn');
      const planSelect = document.getElementById('f-plan');
      const passwordInput = document.getElementById('f-password');
      const passwordToggle = document.getElementById('passwordToggle');
      const strength = document.getElementById('strength');
      const strengthLabel = document.getElementById('strengthLabel');
      const termsField = document.getElementById('termsField');
      const termsCheckbox = document.getElementById('f-terms');

      const params = new URLSearchParams(window.location.search);
      const planParam = (params.get('plan') || '').trim().toLowerCase();
      if (planParam) {
        const legacyMap = { starter: 'tier1', growth: 'tier2', enterprise: 'tier3', custom: 'tier3', premium: 'tier3' };
        const target = legacyMap[planParam] || planParam;
        const match = Array.from(planSelect.options).find((opt) => opt.value.toLowerCase() === target);
        if (match) planSelect.value = match.value;
      }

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

      function scorePassword(value) {
        if (!value) return 0;
        let score = 0;
        if (value.length >= 8) score++;
        if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
        if (/\d/.test(value)) score++;
        if (/[^A-Za-z0-9]/.test(value)) score++;
        if (value.length < 6) score = Math.min(score, 1);
        return score;
      }

      const labels = ['—', 'Weak', 'Fair', 'Good', 'Strong'];
      passwordInput.addEventListener('input', () => {
        const value = passwordInput.value;
        const score = scorePassword(value);

        if (value.length === 0) {
          strength.classList.remove('is-active');
          strength.dataset.score = '0';
          strengthLabel.textContent = '—';
          return;
        }

        strength.classList.add('is-active');
        strength.dataset.score = String(score);
        strengthLabel.textContent = labels[score];
      });

      form.querySelectorAll('input').forEach((input) => {
        input.addEventListener('input', () => {
          const field = input.closest('.form-field');
          if (field) field.classList.remove('is-invalid');
          if (input === termsCheckbox) termsField.classList.remove('is-invalid');
        });
      });

      termsCheckbox.addEventListener('change', () => {
        if (termsCheckbox.checked) termsField.classList.remove('is-invalid');
      });

      function validate() {
        let valid = true;

        form.querySelectorAll('input[required]:not([type="checkbox"])').forEach((input) => {
          const field = input.closest('.form-field');
          const value = input.value.trim();
          let ok = true;

          if (input.type === 'email') {
            ok = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
          } else if (input.type === 'password') {
            ok = value.length >= 8;
          } else {
            ok = value.length > 1;
          }

          if (field) field.classList.toggle('is-invalid', !ok);
          if (!ok) valid = false;
        });

        if (!termsCheckbox.checked) {
          termsField.classList.add('is-invalid');
          valid = false;
        }

        return valid;
      }

      form.addEventListener('submit', (e) => {
        if (!validate()) {
          e.preventDefault();
          const firstInvalid = form.querySelector('.is-invalid input, .is-invalid select');
          if (firstInvalid) firstInvalid.focus();
          return;
        }

        submitBtn.innerHTML = '<span class="btn__spinner" aria-hidden="true"></span> Creating account…';
        setTimeout(() => { submitBtn.disabled = true; }, 0);
      });
    })();
  </script>
</body>
</html>
