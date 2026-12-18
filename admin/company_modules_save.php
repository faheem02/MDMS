<?php
/**
 * admin/company_modules_save.php — Save module selections
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/flash_helpers.php';
require_once __DIR__ . '/../includes/super_admin_guard.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

require_super_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: company_modules.php');
    exit;
}

$pdo = get_pdo();
$company_id = (int)($_POST['company_id'] ?? 0);
$selected_modules = $_POST['modules'] ?? [];
$package_key = trim($_POST['package_key'] ?? '');

if ($company_id <= 0) {
    die('Invalid company ID');
}

$selected_modules = array_values(array_filter(array_map('strval', (array)$selected_modules)));
$submitted_features = $_POST['features'] ?? [];
$active_feature_keys = [];
foreach ((array)$submitted_features as $k => $v) {
    if (is_numeric($k)) {
        $active_feature_keys[] = (string)$v;            // name="features[]" value="key"
    } elseif (!empty($v) && $v !== '0') {
        $active_feature_keys[] = (string)$k;            // name="features[key]" value="1"
    }
}
$feature_values = array_map(fn($v) => mb_substr(trim((string)$v), 0, 255), (array)($_POST['feature_values'] ?? []));

try {
    // v10 0.4: validate package_key against packages
    if ($package_key !== '') {
        $pk = $pdo->prepare('SELECT 1 FROM packages WHERE `key` = ?');
        $pk->execute([$package_key]);
        if (!$pk->fetchColumn()) {
            throw new RuntimeException('Unknown package: ' . $package_key);
        }
    }
    $cx = $pdo->prepare('SELECT id, name, package_key FROM companies WHERE id = ?');
    $cx->execute([$company_id]);
    $company_row = $cx->fetch(PDO::FETCH_ASSOC);
    if (!$company_row) {
        throw new RuntimeException('Company not found.');
    }

    // v10 0.4 (LAW 2): downgrade impact guard — blockers abort, warnings are shown
    $guard = feature_downgrade_check($pdo, $company_id, $selected_modules, $active_feature_keys);
    if ($guard['block']) {
        throw new RuntimeException(implode(' ', $guard['block']));
    }

    $pdo->beginTransaction();
    form_nonce_claim($pdo, 0);   // v13.7: platform-scope replay guard (double submit of the same form refused)

    // Snapshot old state for the audit trail
    $om = $pdo->prepare('SELECT module_key FROM company_modules WHERE company_id = ? AND is_active = 1 ORDER BY module_key');
    $om->execute([$company_id]);
    $of = $pdo->prepare('SELECT feature_key, is_active, custom_value FROM company_features WHERE company_id = ? ORDER BY feature_key');
    $of->execute([$company_id]);
    $old_data = ['modules' => $om->fetchAll(PDO::FETCH_COLUMN), 'package' => $company_row['package_key'],
                 'features' => $of->fetchAll(PDO::FETCH_ASSOC)];

    $all_keys = $pdo->query('SELECT `key` FROM modules')->fetchAll(PDO::FETCH_COLUMN);
    $sa_id = (int)$_SESSION['super_admin_id'];
    $upsert = $pdo->prepare('
        INSERT INTO company_modules (company_id, module_key, is_active, activated_by)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE is_active = VALUES(is_active), activated_by = VALUES(activated_by)
    ');
    foreach ($all_keys as $mk) {
        $upsert->execute([$company_id, $mk, in_array($mk, $selected_modules, true) ? 1 : 0, $sa_id]);
    }

    $pdo->prepare('UPDATE companies SET package_key = ? WHERE id = ?')
        ->execute([$package_key !== '' ? $package_key : null, $company_id]);

    $flagMeta = $pdo->query('SELECT feature_key, module_key, requires_module FROM feature_flags')->fetchAll(PDO::FETCH_ASSOC);
    $allowed_feature_keys = [];
    foreach ($flagMeta as $fm) {
        $modOk = in_array((string)$fm['module_key'], $selected_modules, true);
        $reqOk = empty($fm['requires_module']) || in_array((string)$fm['requires_module'], $selected_modules, true);
        if ($modOk && $reqOk) {
            $allowed_feature_keys[(string)$fm['feature_key']] = true;
        }
    }
    $active_feature_keys = array_values(array_filter(
        $active_feature_keys,
        fn($fk) => isset($allowed_feature_keys[(string)$fk])
    ));
    // v13.7 B0: fixed-point requires_flag pruning — a child flag whose parent flag is OFF is forced OFF,
    // at any depth, even on a crafted POST (the UI cascade is a convenience, this is the rule).
    $requiresMap = $pdo->query('SELECT feature_key, requires_flag FROM feature_flags WHERE requires_flag IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
    [$active_feature_keys, $pruned_child_flags] = prune_flag_keys($active_feature_keys, $requiresMap);

    // Explicit 1/0 for every registered flag (upsert keeps rows stable; custom_value saved)
    $flagUp = $pdo->prepare('
        INSERT INTO company_features (company_id, feature_key, is_active, custom_value) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE is_active = VALUES(is_active), custom_value = VALUES(custom_value)
    ');
    // v13 Step 3: custom_value (header / footer notes, cash-book title …) is only touched when its
    // input was actually submitted; any other save keeps the stored text (never wiped to NULL).
    $flagOnly = $pdo->prepare('
        INSERT INTO company_features (company_id, feature_key, is_active) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE is_active = VALUES(is_active)
    ');
    foreach ($flagMeta as $fm) {
        $fkey = (string)$fm['feature_key'];
        $on = in_array($fkey, $active_feature_keys, true) ? 1 : 0;
        if (array_key_exists($fkey, $feature_values)) {
            $val = $feature_values[$fkey];
            $flagUp->execute([$company_id, $fkey, $on, ($val === '' ? null : $val)]);
        } else {
            $flagOnly->execute([$company_id, $fkey, $on]);
        }
    }
    // Drop rows for flags no longer registered (phantoms)
    $pdo->prepare('DELETE cf FROM company_features cf LEFT JOIN feature_flags f ON f.feature_key = cf.feature_key
                    WHERE cf.company_id = ? AND f.feature_key IS NULL')->execute([$company_id]);
    enforce_flag_dependencies($pdo, $company_id);   // v13.7 B0: belt and braces on the stored rows

    $new_data = ['modules' => $selected_modules, 'package' => $package_key ?: null,
                 'features' => array_values(array_unique($active_feature_keys)),
                 'values' => array_filter($feature_values, fn($v) => $v !== ''), 'warnings' => $guard['warn'],
                 'pruned_child_flags' => $pruned_child_flags];
    $pdo->prepare('
        INSERT INTO audit_logs
        (company_id, super_admin_id, action, entity_type, entity_id, old_data, new_data, ip_address, user_agent)
        VALUES (?, ?, "update_company_modules", "company", ?, ?, ?, ?, ?)
    ')->execute([$company_id, $sa_id, $company_id, json_encode($old_data), json_encode($new_data),
                 $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $_SERVER['HTTP_USER_AGENT'] ?? '']);

    // v14 FIN-L5: switching day_close_lock OFF makes a stored lock dormant (closed dates become writable);
    // record that as books_unlock / books_relock so it is never invisible in the audit trail.
    $was_lock = false;
    foreach ($old_data['features'] as $ofr) { if ($ofr['feature_key'] === 'day_close_lock') { $was_lock = (int)$ofr['is_active'] === 1; } }
    $now_lock = in_array('day_close_lock', $active_feature_keys, true);
    $lk = $pdo->prepare('SELECT books_locked_until FROM companies WHERE id = ?');
    $lk->execute([$company_id]);
    $locked_until = $lk->fetchColumn() ?: null;
    if ($was_lock !== $now_lock && $locked_until !== null) {
        $pdo->prepare('
            INSERT INTO audit_logs (company_id, super_admin_id, action, entity_type, entity_id, old_data, new_data, ip_address, user_agent)
            VALUES (?, ?, ?, "company", ?, ?, ?, ?, ?)
        ')->execute([$company_id, $sa_id, $now_lock ? 'books_relock' : 'books_unlock', $company_id,
                     json_encode(['day_close_lock' => $was_lock, 'books_locked_until' => $locked_until]),
                     json_encode(['day_close_lock' => $now_lock, 'books_locked_until' => $locked_until, 'via' => 'super_admin_switch']),
                     $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $_SERVER['HTTP_USER_AGENT'] ?? '']);
    }

    $pdo->commit();
    $guard['warn']
        ? flash('Saved for ' . $company_row['name'] . ' (ID #' . $company_id . '). ' . implode(' ', $guard['warn']), 'warning')
        : flash('Saved for ' . $company_row['name'] . ' (ID #' . $company_id . ') — modules, switches and labels updated.', 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Failed to update modules: ' . $e->getMessage(), 'danger');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
header('Location: company_modules.php?id=' . $company_id);
exit;
