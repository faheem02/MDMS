<?php
/**
 * admin/company_create.php — v13.6 Stage A (A4): Super Admin "Create Tenant".
 * Super Admin guard + global CSRF + one-time form nonce. ONE transaction, following the self-serve
 * onboarding sequence exactly (auth/onboarding.php): company (unique code + email, package_key set)
 * -> default COA -> package modules -> package feature flags -> default branch + warehouse -> UoMs
 * (Piece base, Box, Carton) -> Owner user (existing user-creation pattern, unchanged) -> Owner role with
 * full permissions -> document sequences -> audit. Any failure rolls the whole tenant back.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/flash_helpers.php';
require_once __DIR__ . '/../includes/super_admin_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_super_admin();

$pdo  = get_pdo();
$pkgs = $pdo->query('SELECT `key`, label FROM packages WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$in   = ['name' => '', 'code' => '', 'email' => '', 'phone' => '', 'package' => 'tier1', 'owner_name' => '', 'owner_email' => '', 'trial_days' => '0'];
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    foreach ($in as $k => $_) {
        $in[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $owner_pass = (string)($_POST['owner_password'] ?? '');
    $code  = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($in['code'] !== '' ? $in['code'] : $in['name'])), '-');
    $trial = max(0, min(365, (int)$in['trial_days']));

    if (mb_strlen($in['name']) < 2) {
        $error = 'Enter the company name.';
    } elseif ($code === '' || strlen($code) > 60) {
        $error = 'Enter a company code (letters, numbers, dashes).';
    } elseif (!filter_var($in['email'], FILTER_VALIDATE_EMAIL) || !filter_var($in['owner_email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter valid company and owner email addresses.';
    } elseif (!isset($pkgs[$in['package']])) {
        $error = 'Choose a package.';
    } elseif (mb_strlen($in['owner_name']) < 2) {
        $error = "Enter the owner's name.";
    } elseif (strlen($owner_pass) < 8) {
        $error = 'The owner password must be at least 8 characters.';
    } else {
        try {
            $pdo->beginTransaction();
            form_nonce_claim($pdo, 0);   // platform scope: a replayed / double-clicked submit creates nothing
            // uniqueness under lock (code = slug; company email; owner login email across all tenants)
            $u = $pdo->prepare('SELECT 1 FROM companies WHERE slug = ? OR email = ? LIMIT 1 FOR UPDATE');
            $u->execute([$code, $in['email']]);
            if ($u->fetchColumn()) {
                throw new RuntimeException('A company with this code or email already exists.');
            }
            $u = $pdo->prepare('SELECT 1 FROM users WHERE email = ? LIMIT 1 FOR UPDATE');
            $u->execute([$in['owner_email']]);
            if ($u->fetchColumn()) {
                throw new RuntimeException('A user with this owner email already exists.');
            }

            // 1. Company
            $pdo->prepare(
                'INSERT INTO companies (name, slug, email, phone, country, currency, package_key, requested_package, is_active,
                                        trial_duration_value, trial_duration_unit, expires_at)
                 VALUES (?, ?, ?, ?, "Pakistan", "PKR", ?, ?, 1, ?, "days", ' . ($trial > 0 ? 'DATE_ADD(NOW(), INTERVAL ' . $trial . ' DAY)' : 'NULL') . ')'
            )->execute([$in['name'], $code, $in['email'], $in['phone'] !== '' ? $in['phone'] : null, $in['package'], $in['package'], $trial > 0 ? $trial : 14]);
            $company_id = (int)$pdo->lastInsertId();

            // 2-4. COA, package modules, package feature flags
            seed_default_coa($pdo, $company_id);
            activate_package($pdo, $company_id, $in['package']);
            seed_package_features($pdo, $company_id, $in['package']);

            // 5. Default branch + warehouse
            $org = create_default_branch_and_warehouse($pdo, $company_id);

            // 6. UoMs: Piece (base), Box, Carton
            $pdo->prepare('INSERT INTO units_of_measure (company_id, name, abbreviation, is_base, is_active)
                           VALUES (?, "Piece", "Pcs", 1, 1), (?, "Box", "Box", 0, 1), (?, "Carton", "Ctn", 0, 1)')
                ->execute([$company_id, $company_id, $company_id]);

            // 7. Owner user — same contract as auth/onboarding.php (unchanged)
            $pdo->prepare('INSERT INTO users (company_id, name, email, password_plain, is_owner, is_active) VALUES (?, ?, ?, ?, 1, 1)')
                ->execute([$company_id, $in['owner_name'], $in['owner_email'], $owner_pass]);
            $user_id = (int)$pdo->lastInsertId();

            // 8. Owner role + full permissions
            create_owner_role($pdo, $company_id, $user_id);

            // 9. Document sequences
            $pdo->prepare('INSERT IGNORE INTO document_sequences (company_id, doc_type, prefix, last_number, pad_length)
                           VALUES (?, "invoice", "INV-", 0, 5), (?, "sku", "SKU-", 0, 4)')
                ->execute([$company_id, $company_id]);

            // 10. Audit (actor = super admin)
            $pdo->prepare("INSERT INTO audit_logs (company_id, user_id, super_admin_id, action, entity_type, entity_id, new_data, ip_address, created_at)
                           VALUES (?, NULL, ?, 'company_created_by_admin', 'company', ?, ?, ?, NOW())")
                ->execute([$company_id, (int)$_SESSION['super_admin_id'], $company_id,
                           json_encode(['name' => $in['name'], 'code' => $code, 'package_key' => $in['package'], 'owner_user_id' => $user_id,
                                        'warehouse_id' => $org['warehouse_id'] ?? null, 'trial_days' => $trial]),
                           $_SERVER['REMOTE_ADDR'] ?? null]);

            $pdo->commit();
            flash('Tenant "' . $in['name'] . '" created (company #' . $company_id . ', ' . $pkgs[$in['package']] . '). The owner can sign in with ' . $in['owner_email'] . '.', 'success');
            header('Location: company_modules.php?id=' . $company_id);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage();
        }
    }
}

$page_title = 'Create Tenant';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') ?> | <?= APP_NAME ?> Admin</title>
<?php require __DIR__ . '/../layout/auth_head.php'; ?>
    <style>
        .admin-navbar { background: #121212 !important; border-bottom: 2px solid var(--brand-gold); }
        .admin-card { background: var(--bg-card); color: var(--text-primary); border: 1px solid var(--border-color); border-radius: .75rem; box-shadow: var(--shadow-sm); }
        .admin-card .card-header { background: var(--bg-subtle); border-bottom: 1px solid var(--border-color); }
    </style>
</head>
<body>
<nav class="navbar navbar-dark admin-navbar px-4">
    <span class="navbar-brand fw-bold">BANAM KHATA <span class="admin-badge ms-1">Admin</span></span>
    <a href="company_modules.php" class="btn btn-sm btn-outline-light"><i class="bi bi-arrow-left me-1"></i>Companies</a>
</nav>
<div class="container py-4" style="max-width: 760px;">
    <?php require_once __DIR__ . '/../layout/flash.php'; ?>
    <?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form method="POST" class="admin-card" autocomplete="off">
        <div class="card-header px-4 py-3"><h1 class="h6 fw-bold mb-0"><i class="bi bi-building-add me-2 text-primary"></i>Create Tenant</h1></div>
        <div class="card-body p-4">
            <?= form_nonce_field() ?>
            <div class="row g-3">
                <div class="col-md-8"><label class="form-label">Company name *</label><input name="name" class="form-control" required maxlength="150" value="<?= e($in['name']) ?>"></div>
                <div class="col-md-4"><label class="form-label">Company code *</label><input name="code" class="form-control" maxlength="60" placeholder="e.g. al-noor-traders" value="<?= e($in['code']) ?>"></div>
                <div class="col-md-6"><label class="form-label">Company email *</label><input type="email" name="email" class="form-control" required value="<?= e($in['email']) ?>"></div>
                <div class="col-md-6"><label class="form-label">Phone</label><input name="phone" class="form-control" maxlength="30" value="<?= e($in['phone']) ?>"></div>
                <div class="col-md-6"><label class="form-label">Package *</label>
                    <select name="package" class="form-select"><?php foreach ($pkgs as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $in['package'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-6"><label class="form-label">Trial days <small class="text-muted">(0 = no expiry)</small></label><input type="number" name="trial_days" min="0" max="365" class="form-control" value="<?= e($in['trial_days']) ?>"></div>
                <div class="col-12"><hr class="my-1"><div class="small text-muted">Owner login</div></div>
                <div class="col-md-6"><label class="form-label">Owner name *</label><input name="owner_name" class="form-control" required maxlength="120" value="<?= e($in['owner_name']) ?>"></div>
                <div class="col-md-6"><label class="form-label">Owner email *</label><input type="email" name="owner_email" class="form-control" required value="<?= e($in['owner_email']) ?>"></div>
                <div class="col-md-6"><label class="form-label">Owner password * <small class="text-muted">(min 8)</small></label><input type="password" name="owner_password" class="form-control" required minlength="8" autocomplete="new-password"></div>
            </div>
            <p class="small text-muted mt-3 mb-0">Creates the company with its chart of accounts, package modules and features, a default branch and warehouse, Piece / Box / Carton units, and the owner with full permissions — all in one step.</p>
        </div>
        <div class="px-4 pb-4"><button type="submit" class="btn btn-primary fw-bold"><i class="bi bi-check2-circle me-1"></i>Create Tenant</button></div>
    </form>
</div>
</body>
</html>
