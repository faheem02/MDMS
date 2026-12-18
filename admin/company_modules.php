<?php
/**
 * admin/company_modules.php — Super-Admin: Company Module Management
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/flash_helpers.php';
require_once __DIR__ . '/../includes/super_admin_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/settings_helpers.php';

require_super_admin();

$pdo = get_pdo();

// Auto-disable any expired non-flagship tenant on Super Admin page load
$pdo->exec("UPDATE companies SET is_active = 0 WHERE is_protected = 0 AND is_active = 1 AND expires_at IS NOT NULL AND expires_at <= NOW()");

// If an ID is provided, show the edit UI for that company
$edit_id = (int)($_GET['id'] ?? 0);
$edit_company = null;
if ($edit_id > 0) {
    $stmt = $pdo->prepare(
        'SELECT id, name, slug, package_key, is_active, is_protected, trial_duration_value, trial_duration_unit, expires_at,
                (expires_at IS NOT NULL AND expires_at <= NOW()) AS is_expired,
                CASE WHEN expires_at IS NULL THEN NULL ELSE GREATEST(0, CEIL(TIMESTAMPDIFF(SECOND, NOW(), expires_at) / 86400)) END AS days_remaining
           FROM companies WHERE id = ?'
    );
    $stmt->execute([$edit_id]);
    $edit_company = $stmt->fetch();
}

$page_title = 'Company Module Management';

// Fetch lists
$companies = $pdo->query(
    'SELECT c.id, c.name, c.slug, c.email, c.package_key, c.is_active, c.is_protected,
            c.trial_duration_value, c.trial_duration_unit, c.expires_at,
            (c.expires_at IS NOT NULL AND c.expires_at <= NOW()) AS is_expired,
            CASE WHEN c.expires_at IS NULL THEN NULL ELSE GREATEST(0, CEIL(TIMESTAMPDIFF(SECOND, NOW(), c.expires_at) / 86400)) END AS days_remaining,
            COUNT(cm.id) AS active_module_count,
            (SELECT email FROM users WHERE company_id = c.id ORDER BY is_owner DESC, id ASC LIMIT 1) AS owner_email
     FROM   companies c
     LEFT JOIN company_modules cm ON cm.company_id = c.id AND cm.is_active = 1
     GROUP BY c.id
     ORDER BY c.created_at DESC'
)->fetchAll();

$formatTimerStatus = static function (array $co): array {
    $isDemo = ((int)($co['is_protected'] ?? 0) === 1);
    if ($isDemo) {
        return ['badge' => 'bg-warning-subtle text-warning border border-warning-subtle', 'icon' => 'bi-shield-lock-fill', 'text' => 'Primary Demo · No Timer'];
    }
    $val = (int)($co['trial_duration_value'] ?? 0);
    if ($val === 0 || empty($co['expires_at'])) {
        return ['badge' => 'bg-info-subtle text-info border border-info-subtle', 'icon' => 'bi-infinity', 'text' => 'No Timer (Unlimited)'];
    }
    if (!empty($co['is_expired'])) {
        return ['badge' => 'bg-danger-subtle text-danger border border-danger-subtle', 'icon' => 'bi-clock-history', 'text' => 'Expired — Auto-Disabled'];
    }
    $days = max(1, (int)($co['days_remaining'] ?? 0));
    $dt   = date('d-M-Y', strtotime((string)$co['expires_at']));
    return ['badge' => 'bg-success-subtle text-success border border-success-subtle', 'icon' => 'bi-hourglass-split', 'text' => "Expires {$dt} ({$days} " . ($days === 1 ? 'day' : 'days') . ' left)'];
};

$all_modules = $pdo->query('SELECT `key`, label, tier, description FROM modules WHERE is_active = 1 ORDER BY sort_order, label')->fetchAll();
$packages = $pdo->query('SELECT `key`, label, module_keys FROM packages WHERE is_active = 1')->fetchAll();
// v13.7 B0: package labels come from the packages table; package_key IS NULL is the manual "Custom" state
$pkg_label_map = array_column($packages, 'label', 'key');
$package_badge = static function (?string $key) use ($pkg_label_map): string {
    if ($key === null || $key === '') {
        return '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle pkg-badge" data-pkg="">Custom (Manual)</span>';
    }
    $lbl = $pkg_label_map[$key] ?? $key;
    return '<span class="badge bg-secondary pkg-badge" data-pkg="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($lbl, ENT_QUOTES, 'UTF-8') . '</span>';
};

// Pre-load active modules for the selected company
$active_company_modules = [];
if ($edit_company) {
    $stmt = $pdo->prepare('SELECT module_key FROM company_modules WHERE company_id = ? AND is_active = 1');
    $stmt->execute([$edit_id]);
    $active_company_modules = $stmt->fetchAll(PDO::FETCH_COLUMN);
}

// Pre-load all feature flags mapped by module
$all_flags = $pdo->query("SELECT * FROM feature_flags ORDER BY module_key, FIELD(category,'feature','ledger','report','ui_element','label'), default_tier, feature_key")->fetchAll(PDO::FETCH_ASSOC);
// v10: presets come exclusively from package_features
$pkg_features = [];
foreach ($pdo->query('SELECT package_key, feature_key FROM package_features')->fetchAll(PDO::FETCH_ASSOC) as $pf) {
    $pkg_features[$pf['package_key']][] = $pf['feature_key'];
}
$stored_features = $edit_company ? company_feature_rows($edit_id) : []; // raw stored state (not effective)
$flags_by_module = [];
$preset_flags = []; // v12: category = 'preset' renders in its own "System Presets" card
foreach ($all_flags as $row) {
    if (($row['category'] ?? '') === 'preset') {
        $preset_flags[] = $row;
        continue;
    }
    $flags_by_module[$row['module_key']][] = $row;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') ?> | <?= APP_NAME ?> Admin</title>
<?php require __DIR__ . '/../layout/auth_head.php'; ?>
    <style>
        /* v8: super-admin console follows the shared theme tokens */
        .admin-navbar { background: #121212 !important; border-bottom: 2px solid var(--brand-gold); }
        .admin-navbar .navbar-brand { color: #FFFFFF; display: flex; align-items: center; gap: .6rem; }
        .admin-navbar .brand-logo-pill { width: 34px; height: 34px; border-radius: 10px; }
        .admin-navbar .brand-logo-pill img { width: 26px; height: 26px; }
        .admin-card   { background: var(--bg-card); color: var(--text-primary); border: 1px solid var(--border-color); border-radius: .75rem; box-shadow: var(--shadow-sm); }
        .admin-card .card-header { background: var(--bg-subtle); border-bottom: 1px solid var(--border-color); }
        .module-checkbox-group { display: flex; align-items: start; gap: 10px; padding: 10px; border: 1px solid var(--border-color); border-radius: 6px; background: var(--bg-subtle); margin-bottom: 10px; cursor: pointer; }
        .module-checkbox-group.is-checked { border-color: var(--brand-gold); background: var(--brand-gold-soft); }
        .module-checkbox-group input { margin-top: 4px; }
        .module-checkbox-group .form-check-input:checked { background-color: #A07302; border-color: #A07302; }
        .module-checkbox-group .fw-bold,
        .module-checkbox-group .feature-label { color: var(--text-primary); }
        .module-checkbox-group .form-check-input:disabled ~ .feature-label { color: var(--text-primary); opacity: 0.65; }
        .admin-panel { background: var(--bg-subtle); border: 1px solid var(--border-color); }
        .admin-navbar .topbar-icon-btn { background: transparent; color: #FFFFFF; border-color: #333; }
    </style>
</head>
<body>

<nav class="navbar navbar-dark admin-navbar px-4">
    <span class="navbar-brand fw-bold">
        <span class="brand-logo-pill"><img src="<?= BASE_URL ?>/assets/img/logo.svg" alt="<?= APP_NAME ?> logo"></span>
        BANAM KHATA <span class="admin-badge ms-1">Admin</span>
    </span>
    <div class="d-flex align-items-center gap-3">
        <button type="button" class="topbar-icon-btn theme-toggle" id="themeToggle" aria-label="Switch between day and night mode" title="Switch between day and night mode">
            <span class="theme-on-light"><i class="bi bi-moon-stars-fill" aria-hidden="true"></i><span class="theme-label">Night</span></span>
            <span class="theme-on-dark"><i class="bi bi-sun-fill" aria-hidden="true"></i><span class="theme-label">Day</span></span>
        </button>
        <form method="POST" action="<?= BASE_URL ?>/admin/logout.php" class="m-0"><button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-box-arrow-right me-1"></i>Logout</button></form>
    </div>
</nav>

<div class="container-fluid py-4">
    <?php require_once __DIR__ . '/../layout/flash.php'; ?>

    <div class="row g-4">
        <!-- Companies List -->
        <div class="<?= $edit_company ? 'col-lg-5' : 'col-12' ?>">
            <div class="admin-card">
                <div class="card-header px-4 py-3 d-flex justify-content-between align-items-center">
                    <h2 class="h6 fw-bold mb-0"><i class="bi bi-building me-2 text-primary"></i>Registered Companies</h2>
                    <a href="company_create.php" class="btn btn-sm btn-primary fw-bold"><i class="bi bi-plus-lg me-1"></i>Create Tenant</a>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 table-hover">
                            <thead>
                                <tr>
                                    <th class="ps-4">Company</th>
                                    <th>Package</th>
                                    <th>Mods</th>
                                    <th class="text-center">STATUS</th>
                                    <th>ACCESS TIMER</th>
                                    <th>ACTION</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($companies as $co):
                                $isProtected = (is_protected_company($pdo, (int)$co['id']));
                                $timerInfo   = $formatTimerStatus($co);
                            ?>
                                <tr class="<?= ($edit_id === (int)$co['id']) ? 'table-active' : '' ?>">
                                    <td class="ps-4 fw-semibold"><?= htmlspecialchars($co['name']) ?><br><small class="text-secondary"><?= e($co['slug']) ?></small></td>
                                    <td><?= $package_badge($co['package_key'] ?? null) ?></td>
                                    <td><?= (int) $co['active_module_count'] ?></td>
                                    <td class="text-center">
                                        <?php if ((int)$co['is_active'] === 1): ?>
                                            <span class="badge bg-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">Inactive</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge <?= htmlspecialchars($timerInfo['badge']) ?>" style="font-weight:500;">
                                            <i class="bi <?= htmlspecialchars($timerInfo['icon']) ?> me-1"></i><?= htmlspecialchars($timerInfo['text']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="btn-group align-items-center">
                                            <a href="?id=<?= e($co['id']) ?>" class="btn btn-sm <?= ($edit_id === (int)$co['id']) ? 'btn-primary' : 'btn-outline-primary' ?>" title="Manage Modules">
                                                <i class="bi bi-sliders"></i>
                                            </a>
                                            <button type="button" class="btn btn-sm btn-outline-secondary edit-auth-btn" data-company-id="<?= e($co['id']) ?>" data-company-name="<?= htmlspecialchars($co['name']) ?>" data-email="<?= htmlspecialchars($co['owner_email'] ?? $co['email'] ?? '') ?>" title="Edit Credentials">
                                                <i class="bi bi-key"></i>
                                            </button>
                                            <?php if ($isProtected): ?>
                                                <span class="badge bg-warning-subtle text-warning border border-warning-subtle ms-1 px-2 py-1" title="Flagship demo company cannot be deleted or deactivated">
                                                    <i class="bi bi-lock-fill me-1"></i>Primary Demo
                                                </span>
                                            <?php else: ?>
                                                <form method="POST" action="company_toggle.php" style="display:inline;" onsubmit="return confirm('Change active status for this company? Inactive companies cannot log in.');">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="company_id" value="<?= e($co['id']) ?>">
                                                    <button type="submit" class="btn btn-sm <?= ((int)$co['is_active'] === 1) ? 'btn-outline-danger' : 'btn-outline-success' ?>" title="Toggle Status">
                                                        <i class="bi <?= ((int)$co['is_active'] === 1) ? 'bi-power' : 'bi-slash-circle' ?>"></i>
                                                    </button>
                                                </form>
                                                <button type="button" class="btn btn-sm btn-outline-danger delete-company-btn" 
                                                        data-bs-toggle="modal" data-bs-target="#deleteCompanyModal" 
                                                        data-company-id="<?= e($co['id']) ?>" 
                                                        data-company-name="<?= htmlspecialchars($co['name'], ENT_QUOTES, 'UTF-8') ?>" 
                                                        title="Permanently Delete Company">
                                                    <i class="bi bi-trash3"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Module Toggle UI -->
        <?php if ($edit_company):
            $editProtected = ((int)($edit_company['is_protected'] ?? 0) === 1);
            $editTimerInfo = $formatTimerStatus($edit_company);
            $editDurVal    = (int)($edit_company['trial_duration_value'] ?? 14);
            $editDurUnit   = (string)($edit_company['trial_duration_unit'] ?? 'days');
        ?>
        <div class="col-lg-7">
            <div class="admin-card">
                <div class="card-header px-4 py-3 d-flex justify-content-between align-items-center">
                    <h2 class="h6 fw-bold mb-0">
                        <i class="bi bi-gear me-2 text-warning"></i>Manage Modules: <?= htmlspecialchars($edit_company['name']) ?>
                    </h2>
                    <a href="company_modules.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-lg"></i> Close</a>
                </div>
                <div class="card-body p-4">
                    <!-- Auto-Disable Access Timer -->
                    <div class="mb-4 p-3 rounded admin-panel">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <label class="form-label mb-0 fw-bold" style="color: var(--text-primary);">
                                <i class="bi bi-clock-history me-1 text-gold"></i> Auto-Disable Access Timer
                            </label>
                            <span class="badge <?= htmlspecialchars($editTimerInfo['badge']) ?>">
                                <i class="bi <?= htmlspecialchars($editTimerInfo['icon']) ?> me-1"></i><?= htmlspecialchars($editTimerInfo['text']) ?>
                            </span>
                        </div>
                        <?php if ($editProtected): ?>
                            <div class="small text-secondary mb-0">
                                <i class="bi bi-shield-lock-fill text-warning me-1"></i>
                                <strong>Primary Demo · Unlimited / Protected:</strong> Demo Traders Ltd. cannot be deactivated, deleted, or assigned an expiry timer.
                            </div>
                        <?php else: ?>
                            <form method="POST" action="company_timer_save.php" class="row g-2 align-items-end">
                                <?= csrf_field() ?>
                                <input type="hidden" name="company_id" value="<?= e($edit_id) ?>">
                                <div class="col-sm-4">
                                    <label class="form-label small mb-1">Duration</label>
                                    <input type="number" name="duration_value" min="0" step="1" class="form-control form-control-sm" value="<?= htmlspecialchars((string)$editDurVal) ?>" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label small mb-1">Unit</label>
                                    <select name="duration_unit" class="form-select form-select-sm">
                                        <option value="days"<?= $editDurUnit === 'days' ? ' selected' : '' ?>>Days</option>
                                        <option value="months"<?= $editDurUnit === 'months' ? ' selected' : '' ?>>Months</option>
                                        <option value="years"<?= $editDurUnit === 'years' ? ' selected' : '' ?>>Years</option>
                                    </select>
                                </div>
                                <div class="col-sm-4">
                                    <button type="submit" class="btn btn-sm btn-primary w-100 fw-semibold">
                                        <i class="bi bi-stopwatch me-1"></i> Save Timer
                                    </button>
                                </div>
                                <div class="col-12">
                                    <div class="form-text small mb-0">Set <code>0</code> for no timer / unlimited access. Non-zero values start from now and auto-disable tenant login when expired.</div>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>

                    <!-- Presets -->
                    <div class="mb-4 p-3 rounded admin-panel">
                        <label class="form-label mb-2 fw-bold" style="color: var(--text-primary);"><i class="bi bi-magic me-1 text-gold"></i> Quick Presets</label>
                        <div class="d-flex gap-2 flex-wrap">
                            <?php
                            foreach ($packages as $pkg):   // v13.7 B0: labels read from packages (tier3 = "Tier 3 - Distribution")
                                $presetFeatures = $pkg_features[$pkg['key']] ?? [];
                                $btnLabel = (string)$pkg['label'];
                            ?>
                                <button type="button" class="btn btn-sm btn-outline-warning preset-btn" 
                                        data-pkg="<?= htmlspecialchars($pkg['key']) ?>"
                                        data-modules="<?= htmlspecialchars($pkg['module_keys']) ?>"
                                        data-features="<?= htmlspecialchars(json_encode(array_values($presetFeatures)), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($btnLabel) ?>
                                </button>
                            <?php endforeach; ?>
                            <button type="button" class="btn btn-sm btn-outline-danger" id="clearBtn">Clear All</button>
                        </div>
                    </div>

                    <form method="POST" action="company_consolidate_stock.php" class="mb-3" onsubmit="return confirm('Move all stock from non-default warehouses into the default warehouse?')">
                        <input type="hidden" name="company_id" value="<?= e($edit_id) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-info"><i class="bi bi-box-seam me-1"></i> Consolidate Stock to Default Warehouse</button>
                    </form>

                    <!-- v13 T3-01: make the tenant being edited impossible to miss -->
                    <div class="alert <?= !empty($edit_company['is_active']) ? 'alert-primary' : 'alert-warning' ?> d-flex flex-wrap align-items-center gap-2 py-2 mb-3" id="selectedCompanyBanner" role="status">
                        <i class="bi bi-building fs-5"></i>
                        <div>Editing switches &amp; labels for <strong id="selectedCompanyName"><?= e($edit_company['name'] ?? '') ?></strong>
                            <span class="badge bg-dark ms-1" id="selectedCompanyId">ID #<?= (int)$edit_id ?></span>
                            <?= !empty($edit_company['is_active']) ? '' : '<span class="badge bg-warning text-dark ms-1">Inactive company</span>' ?>
                            <?= !empty($edit_company['is_protected']) ? '<span class="badge bg-info text-dark ms-1">Protected</span>' : '' ?>
                            <span class="ms-1"><?= $package_badge($edit_company['package_key'] ?? null) ?></span>
                        </div>
                    </div>
                    <form method="POST" action="company_modules_save.php">
                        <?= form_nonce_field() ?>
                        <input type="hidden" name="company_id" value="<?= e($edit_id) ?>">
                        <input type="hidden" name="package_key" id="packageKeyInput" value="<?= htmlspecialchars($edit_company['package_key'] ?? '') ?>">

                        <div class="row g-3 align-items-start">
                            <?php foreach ($all_modules as $mod): 
                                $isChecked = in_array($mod['key'], $active_company_modules, true);
                            ?>
                            <div class="col-md-6">
                                <label class="module-checkbox-group<?= $isChecked ? ' is-checked' : '' ?>">
                                    <input class="form-check-input module-chk" type="checkbox" name="modules[]" value="<?= htmlspecialchars($mod['key']) ?>" <?= $isChecked ? 'checked' : '' ?>>
                                    <div>
                                        <div class="fw-bold"><?= htmlspecialchars($mod['label']) ?></div>
                                        <div class="small text-secondary" style="font-size:0.75rem"><?= htmlspecialchars($mod['description'] ?? '') ?></div>
                                        
                                        <?php if (!empty($flags_by_module[$mod['key']])):
                                            $subCnt = count($flags_by_module[$mod['key']]); ?>
                                            <div class="module-subflags-hint<?= $isChecked ? ' d-none' : '' ?>"><?= $subCnt ?> sub-option<?= $subCnt === 1 ? '' : 's' ?> — enable module to configure</div>
                                            <div class="module-subflags mt-2 pt-2 border-top<?= $isChecked ? '' : ' d-none' ?>">
                                                <?php $lastCat = null; foreach ($flags_by_module[$mod['key']] as $feat): ?>
                                                <?php
                                                    $cat = (string)($feat['category'] ?? 'feature');
                                                    $row = $stored_features[$feat['feature_key']] ?? null;
                                                    $feat_enabled = $row !== null ? $row['on'] : ((int)($feat['default_value'] ?? 0) === 1);
                                                    $feat_dom_id  = 'feat_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$feat['feature_key']);
                                                    $feat_label   = (string)$feat['name'];
                                                ?>
                                                <?php if ($cat !== $lastCat): $lastCat = $cat; ?>
                                                <div class="text-uppercase text-secondary mt-1" style="font-size:.65rem;letter-spacing:.05em"><?= htmlspecialchars($cat) ?></div>
                                                <?php endif; ?>
                                                <div class="form-check mb-1">
                                                    <input id="<?= htmlspecialchars($feat_dom_id, ENT_QUOTES, 'UTF-8') ?>" class="form-check-input feature-chk" type="checkbox" name="features[]" value="<?= htmlspecialchars($feat['feature_key']) ?>" data-parent-module="<?= htmlspecialchars($mod['key']) ?>" data-requires-module="<?= htmlspecialchars($feat['requires_module'] ?? '') ?>" data-requires-flag="<?= htmlspecialchars($feat['requires_flag'] ?? '') ?>" <?= $feat_enabled ? 'checked' : '' ?> <?= $isChecked ? '' : 'disabled' ?> onclick="event.stopPropagation()">
                                                    <label for="<?= htmlspecialchars($feat_dom_id, ENT_QUOTES, 'UTF-8') ?>" class="form-check-label feature-label small" onclick="event.stopPropagation()">
                                                        <?= htmlspecialchars($feat_label) ?>
                                                    </label>
                                                    <?php if ($cat === 'label'): ?>
                                                    <input type="text" maxlength="255" class="form-control form-control-sm mt-1" id="fv_<?= e($feat['feature_key']) ?>" aria-label="<?= e($feat_label) ?> text" name="feature_values[<?= htmlspecialchars($feat['feature_key']) ?>]" value="<?= htmlspecialchars((string)($row['value'] ?? '')) ?>" placeholder="<?= e(($feat['default_value'] ?? '') !== '' ? 'Default: ' . $feat['default_value'] : 'Custom text') ?>" onclick="event.stopPropagation()">
                                                    <?php endif; ?>
                                                </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                        
                                    </div>
                                </label>
                            </div>
                            <?php endforeach; ?>
                        </div>

                        <?php if ($preset_flags): ?>
                        <!-- v12: System Presets (print formats, payment mode, scanner, stock safety) -->
                        <div class="card mt-3 border-primary-subtle" id="systemPresetsCard">
                            <div class="card-header py-2 d-flex align-items-center gap-2">
                                <i class="bi bi-sliders"></i><strong>System Presets</strong>
                                <span class="small text-secondary ms-auto">Synced by the package preset buttons</span>
                            </div>
                            <div class="card-body py-2">
                                <div class="row g-2">
                                <?php foreach ($preset_flags as $feat):
                                    $row = $stored_features[$feat['feature_key']] ?? null;
                                    $feat_enabled = $row !== null ? $row['on'] : false;
                                    $modOn = in_array($feat['module_key'], $active_company_modules, true);
                                    $pid = 'preset_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$feat['feature_key']); ?>
                                    <div class="col-md-6">
                                        <div class="form-check">
                                            <input id="<?= e($pid) ?>" class="form-check-input feature-chk" type="checkbox" name="features[]" value="<?= e($feat['feature_key']) ?>"
                                                   data-parent-module="<?= e($feat['module_key']) ?>" data-requires-module="<?= e($feat['requires_module'] ?? '') ?>" data-requires-flag="<?= e($feat['requires_flag'] ?? '') ?>"
                                                   <?= $feat_enabled ? 'checked' : '' ?> <?= $modOn ? '' : 'disabled' ?>>
                                            <label for="<?= e($pid) ?>" class="form-check-label small">
                                                <span class="fw-semibold"><?= e($feat['name']) ?></span>
                                                <span class="badge bg-secondary-subtle text-secondary-emphasis ms-1"><?= e($feat['module_key']) ?></span>
                                                <?php if (!empty($feat['description'])): ?><div class="text-secondary" style="font-size:.72rem"><?= e($feat['description']) ?></div><?php endif; ?>
                                            </label>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="mt-4 pt-3 border-top">
                            <button type="submit" class="btn btn-primary fw-bold w-100"><i class="bi bi-save me-2"></i> Save Module Configuration</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const presetBtns = document.querySelectorAll('.preset-btn');
    const chkBoxes = document.querySelectorAll('.module-chk');
    const pkgInput = document.getElementById('packageKeyInput');
    const clearBtn = document.getElementById('clearBtn');
    
    // Checkbox active styling
    chkBoxes.forEach(chk => {
        chk.addEventListener('change', function() {
            const card = this.closest('.module-checkbox-group');
            card.classList.toggle('is-checked', this.checked); // v8: themed state
            const subWrap = card.querySelector('.module-subflags');
            const subHint = card.querySelector('.module-subflags-hint');
            if (subWrap) subWrap.classList.toggle('d-none', !this.checked);
            if (subHint) subHint.classList.toggle('d-none', this.checked);
            
            // Toggle child feature checkboxes
            const featureChks = document.querySelectorAll(`input.feature-chk[data-parent-module="${this.value}"]`);
            featureChks.forEach(fc => {
                fc.disabled = !this.checked;
            });
            
            // Toggle dependent feature checkboxes
            const depChks = document.querySelectorAll(`input.feature-chk[data-requires-module="${this.value}"]`);
            depChks.forEach(fc => {
                if (!this.checked) {
                    fc.disabled = true;
                    fc.checked = false;
                    fc.dispatchEvent(new Event('change'));
                } else {
                    fc.disabled = false;
                }
            });

            // Custom change means no longer a strict preset unless it matches one exactly, but we'll let the user override the pkg later or leave as is.
            if(pkgInput) pkgInput.value = ''; 
        });
    });

    presetBtns.forEach(btn => {
        btn.addEventListener('click', function() {
            const mods = JSON.parse(this.dataset.modules || '[]');
            const feats = JSON.parse(this.dataset.features || '[]');
            const pkgKey = this.dataset.pkg;
            
            chkBoxes.forEach(chk => {
                chk.checked = mods.includes(chk.value);
                // Trigger change event to update styles & enable/disable child feature checkboxes
                chk.dispatchEvent(new Event('change'));
            });
            document.querySelectorAll('input.feature-chk').forEach(fc => {
                fc.checked = !fc.disabled && feats.includes(fc.value);
            });
            if(pkgInput) pkgInput.value = pkgKey;
        });
    });

    if(clearBtn) {
        clearBtn.addEventListener('click', function() {
            chkBoxes.forEach(chk => {
                chk.checked = false;
                chk.dispatchEvent(new Event('change'));
            });
            document.querySelectorAll('input.feature-chk').forEach(fc => {
                fc.checked = false;
            });
            if(pkgInput) pkgInput.value = '';
        });
    }

    // v13.7 B0: requires_flag cascade. A flag is usable only while its module (and requires_module) is ticked
    // AND the flag it requires is ticked and usable — recursively, to a fixed point. Unticking a parent
    // unticks and disables every dependant; re-ticking re-enables them (they stay unticked until chosen).
    const featureChks = Array.from(document.querySelectorAll('input.feature-chk'));
    const byKey = {};
    featureChks.forEach(fc => { byKey[fc.value] = fc; });
    const modTicked = key => { const m = document.querySelector(`input.module-chk[value="${key}"]`); return !m || m.checked; };
    function applyFlagCascade() {
        for (let pass = 0; pass < 8; pass++) {
            let changed = false;
            featureChks.forEach(fc => {
                const reqFlag = fc.dataset.requiresFlag || '';
                if (!reqFlag) return;
                const parent = byKey[reqFlag];
                const modsOk = modTicked(fc.dataset.parentModule || '') && (!fc.dataset.requiresModule || modTicked(fc.dataset.requiresModule));
                const allowed = modsOk && !!parent && parent.checked && !parent.disabled;
                if (!allowed && (fc.checked || !fc.disabled)) { fc.checked = false; fc.disabled = true; changed = true; }
                else if (allowed && fc.disabled) { fc.disabled = false; changed = true; }
                fc.closest('.form-check')?.classList.toggle('opacity-50', !allowed);
                fc.title = allowed ? '' : 'Requires: ' + (parent ? (parent.closest('.form-check')?.querySelector('label')?.textContent || reqFlag).trim() : reqFlag);
            });
            if (!changed) break;
        }
    }
    featureChks.forEach(fc => fc.addEventListener('change', applyFlagCascade));
    chkBoxes.forEach(chk => chk.addEventListener('change', applyFlagCascade));
    presetBtns.forEach(btn => btn.addEventListener('click', () => {
        // presets tick children before their parents are re-enabled: re-tick listed children, then cascade
        const feats = JSON.parse(btn.dataset.features || '[]');
        featureChks.forEach(fc => { if (fc.dataset.requiresFlag && feats.includes(fc.value)) { fc.disabled = false; fc.checked = true; } });
        applyFlagCascade();
    }));
    if (clearBtn) clearBtn.addEventListener('click', applyFlagCascade);
    applyFlagCascade();

    // Edit Auth Modal binding
    const editAuthBtns = document.querySelectorAll('.edit-auth-btn');
    editAuthBtns.forEach(btn => {
        btn.addEventListener('click', function() {
            document.getElementById('modal_company_id').value = this.dataset.companyId;
            document.getElementById('modal_company_name').value = this.dataset.companyName;
            document.getElementById('modal_email').value = this.dataset.email;
            bootstrap.Modal.getOrCreateInstance(document.getElementById('editAuthModal')).show();
        });
    });

    const deleteModal = document.getElementById('deleteCompanyModal');
    if (deleteModal) {
        deleteModal.addEventListener('show.bs.modal', function(event) {
            const button = event.relatedTarget;
            const companyId = button.getAttribute('data-company-id');
            const companyName = button.getAttribute('data-company-name');

            document.getElementById('deleteCompanyId').value = companyId;
            document.getElementById('deleteCompanyName').textContent = companyName;
        });
    }
});
</script>

<!-- Edit Auth Modal -->
<div class="modal fade" id="editAuthModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="company_edit_auth.php" onsubmit="return confirm('Warning: This will overwrite the primary login credentials for this tenant. Continue?');">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-key me-2 text-warning"></i>Edit Tenant Credentials</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="company_id" id="modal_company_id">
                <div class="mb-3">
                    <label class="form-label">Company Name</label>
                    <input type="text" class="form-control" id="modal_company_name" readonly>
                </div>
                <div class="mb-3">
                    <label class="form-label">Primary Email</label>
                    <input type="email" class="form-control" name="email" id="modal_email" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">New Password</label>
                    <input type="text" class="form-control" name="new_password" placeholder="Leave blank to keep current password">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Credentials</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Company Modal -->
<div class="modal fade" id="deleteCompanyModal" tabindex="-1" aria-labelledby="deleteCompanyModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content border-danger">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title" id="deleteCompanyModalLabel">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i> Confirm Permanent Deletion
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="company_delete.php">
                <div class="modal-body">
                    <p class="text-danger fw-bold mb-2">WARNING: This is an irreversible process.</p>
                    <p>You are about to permanently delete <strong id="deleteCompanyName"></strong> and ALL of its associated data (users, products, invoices, stock levels, etc.).</p>
                    <p class="mb-0 text-muted">This action cannot be undone. Are you absolutely sure?</p>
                    <input type="hidden" name="company_id" id="deleteCompanyId" value="">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Yes, Delete Permanently</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="<?= BASE_URL ?>/assets/js/app.js?v=8"></script>
</body>
</html>

