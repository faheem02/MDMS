<?php
/**
 * modules/settings/index.php — Company settings + password change
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/settings_helpers.php';
require_login(); require_module('core');
if (empty($_SESSION['is_owner'])) {
    header('HTTP/1.1 403 Forbidden');
    exit('Access denied. Only company owners can modify system settings.');
}

$pdo = get_pdo(); $cid = (int)$_SESSION['company_id']; $uid = (int)$_SESSION['user_id'];
$roles_mod_on = company_module_active($cid, 'roles_permissions');

// Load company
$comp = $pdo->prepare('SELECT * FROM companies WHERE id=? LIMIT 1');
$comp->execute([$cid]); $company = $comp->fetch();

// Handle POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $section = $_POST['section'] ?? '';

    if ($section === 'company') {
        $name   = trim($_POST['name'] ?? '');
        $email  = trim($_POST['email'] ?? '') ?: null;
        $phone  = trim($_POST['phone'] ?? '') ?: null;
        $addr   = trim($_POST['address'] ?? '') ?: null;
        $tax_id = trim($_POST['tax_id'] ?? '') ?: null;
        
        if ($name) {
            // STRICT WHITELISTING: Only allowed columns are updated
            $pdo->prepare('UPDATE companies SET name=?, email=?, phone=?, address=?, tax_id=? WHERE id=?')
                ->execute([$name, $email, $phone, $addr, $tax_id, $cid]);
            $_SESSION['company_name'] = $name;
            flash('Company info updated.');
        }
    } elseif ($section === 'password') {
        $cur  = trim($_POST['current_password'] ?? '');
        $newp = trim($_POST['new_password']     ?? '');
        $user_row = $pdo->prepare('SELECT password_plain FROM users WHERE id=? LIMIT 1');
        $user_row->execute([$uid]); $u = $user_row->fetch();
        if (!$u || $u['password_plain'] !== $cur) {
            flash('Current password is incorrect.','danger');
        } elseif (strlen($newp) < 4) {
            flash('New password must be at least 4 characters.','danger');
        } else {
            $pdo->prepare('UPDATE users SET password_plain=? WHERE id=?')->execute([$newp,$uid]);
            flash('Password changed.');
        }
    } elseif ($section === 'staff_access') {
        if (!$roles_mod_on) {
            flash('Roles & Permissions module is not active for this company.', 'danger');
        } else {
            $prevLock = !empty($company['staff_login_disabled']) ? 1 : 0;
            $newLock  = !empty($_POST['staff_login_disabled']) ? 1 : 0;
            $pdo->prepare('UPDATE companies SET staff_login_disabled = ? WHERE id = ?')->execute([$newLock, $cid]);
            audit_event($pdo, $cid, $uid, $newLock ? 'staff_login_disabled' : 'staff_login_enabled', 'company', $cid,
                ['staff_login_disabled' => $prevLock], ['staff_login_disabled' => $newLock]);
            flash($newLock
                ? 'Staff login disabled: all non-owner staff logins and active sessions are blocked.'
                : 'Staff login enabled: authorized staff users may now sign in.',
                $newLock ? 'warning' : 'success');
        }
    } elseif ($section === 'wht_base') {
        // v13.6 P3-7: Owner-only WHT calculation base; affects new / edited drafts only (never posted documents)
        if (empty(feature_flag($cid, 'wht_deduction'))) {
            flash('Withholding tax is not enabled for this company.', 'danger');
        } else {
            $newBase = (($_POST['wht_base'] ?? '') === 'net') ? 'net' : 'gross';
            try {
                $pdo->beginTransaction();
                form_nonce_claim($pdo, $cid);
                $lk = $pdo->prepare('SELECT wht_base FROM companies WHERE id = ? FOR UPDATE');
                $lk->execute([$cid]);
                $prevBase = (string)$lk->fetchColumn();
                if ($prevBase !== $newBase) {
                    $pdo->prepare('UPDATE companies SET wht_base = ? WHERE id = ?')->execute([$newBase, $cid]);
                    audit_event($pdo, $cid, $uid, 'wht_base_changed', 'company', $cid, ['wht_base' => $prevBase], ['wht_base' => $newBase]);
                }
                $pdo->commit();
                flash('WHT calculation base saved: ' . ($newBase === 'net' ? 'Net (excl. GST)' : 'Gross (incl. GST — FBR standard)') . '. Posted documents are not changed.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                flash('Error: ' . $e->getMessage(), 'danger');
            }
        }
    }
    header('Location: index.php'); exit;
}

$page_title = 'Settings';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="page-header">
    <h1 class="page-title"><i class="bi bi-gear"></i> Settings</h1>
</div>

<div class="row g-3">
    <!-- Company -->
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><i class="bi bi-building me-2 text-primary"></i>Company Information</div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="section" value="company">
                    <div class="mb-3">
                        <label class="form-label">Company Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required
                               value="<?= htmlspecialchars($company['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Email</label>
                        <input type="email" name="email" class="form-control"
                               value="<?= htmlspecialchars($company['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Phone</label>
                        <input type="text" name="phone" class="form-control"
                               value="<?= htmlspecialchars($company['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Address</label>
                        <textarea name="address" class="form-control" rows="3"><?= htmlspecialchars($company['address'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                    </div>
                    <div class="mb-4">
                        <label class="form-label">NTN / Tax ID</label>
                        <input type="text" name="tax_id" class="form-control"
                               value="<?= htmlspecialchars($company['tax_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <button type="submit" class="btn btn-primary fw-600">
                        <i class="bi bi-check-lg me-1"></i>Save Changes
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- Security -->
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><i class="bi bi-shield-lock me-2 text-warning"></i>Change Password</div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="section" value="password">
                    <div class="mb-3">
                        <label class="form-label">Current Password</label>
                        <input type="text" name="current_password" class="form-control" required>
                    </div>
                    <div class="mb-4">
                        <label class="form-label">New Password</label>
                        <input type="text" name="new_password" class="form-control" required>
                    </div>
                    <button type="submit" class="btn btn-warning fw-600">
                        <i class="bi bi-shield-check me-1"></i>Change Password
                    </button>
                </form>
            </div>
        </div>

        <?php if ($roles_mod_on): ?>
        <?php $staff_locked = !empty($company['staff_login_disabled']); ?>
        <div class="card mt-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-people me-2 text-gold"></i>Staff Login Access</span>
                <span class="badge bg-<?= $staff_locked ? 'danger' : 'success' ?>"><?= $staff_locked ? 'Locked' : 'Allowed' ?></span>
            </div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="section" value="staff_access">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" role="switch" id="staffLoginDisabled" name="staff_login_disabled" value="1" <?= $staff_locked ? 'checked' : '' ?>>
                        <label class="form-check-label fw-600" for="staffLoginDisabled">Disable all non-owner staff logins</label>
                    </div>
                    <p class="text-muted-sm mb-3">When enabled, non-owner staff cannot sign in and active staff sessions are signed out on their next request. Staff accounts remain intact.</p>
                    <button type="submit" class="btn btn-outline-primary btn-sm fw-600">
                        <i class="bi bi-shield-check me-1"></i>Save Access Policy
                    </button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty(feature_flag($cid, 'wht_deduction'))): ?>
        <?php $cur_wht_base = (($company['wht_base'] ?? 'gross') === 'net') ? 'net' : 'gross'; ?>
        <div class="card mt-3">
            <div class="card-header"><i class="bi bi-percent me-2 text-gold"></i>Withholding Tax (WHT) Calculation Base</div>
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="section" value="wht_base">
                    <?= form_nonce_field() ?>
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="radio" name="wht_base" id="whtGross" value="gross" <?= $cur_wht_base === 'gross' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="whtGross">Gross (incl. GST — FBR standard, Sections 236G / 236H / 153)</label>
                    </div>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="wht_base" id="whtNet" value="net" <?= $cur_wht_base === 'net' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="whtNet">Net (excl. GST)</label>
                    </div>
                    <p class="text-muted-sm mb-3">Applies to new and edited draft documents on all sales and purchase screens. Posted invoices, GRNs and returns keep the WHT they were saved with.</p>
                    <button type="submit" class="btn btn-outline-primary btn-sm fw-600"><i class="bi bi-save me-1"></i>Save WHT Base</button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- App Info -->
        <div class="card mt-3">
            <div class="card-body">
                <div class="text-muted-sm mb-2"><strong>System Info</strong></div>
                <table class="table table-sm mb-0">
                    <tr><td class="text-muted-sm">Version</td><td><?= APP_VERSION ?></td></tr>
                    <tr><td class="text-muted-sm">Company ID</td><td>#<?= e($cid) ?></td></tr>
                    <tr><td class="text-muted-sm">Package</td><td><?= htmlspecialchars($company['package_key'] ?? '—', ENT_QUOTES,'UTF-8') ?></td></tr>
                    <tr><td class="text-muted-sm">Currency</td><td><?= htmlspecialchars($company['currency'] ?? 'PKR', ENT_QUOTES,'UTF-8') ?></td></tr>
                </table>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
