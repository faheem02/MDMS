<?php
/**
 * admin/company_timer_save.php — Super-Admin: Configure or clear a company's automatic expiry timer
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

$pdo            = get_pdo();
$company_id     = (int)(filter_input(INPUT_POST, 'company_id', FILTER_VALIDATE_INT) ?: 0);
$raw_duration   = trim((string)($_POST['duration_value'] ?? ''));
$duration_unit  = strtolower(trim((string)($_POST['duration_unit'] ?? 'days')));
$allowed_units  = ['days', 'months', 'years'];

if ($company_id <= 0) {
    flash('Invalid company ID.', 'danger');
    header('Location: company_modules.php');
    exit;
}

if ($raw_duration === '' || !ctype_digit($raw_duration)) {
    flash('Timer duration must be a non-negative whole number (set 0 for no timer).', 'danger');
    header('Location: company_modules.php?id=' . $company_id);
    exit;
}

$duration_value = (int)$raw_duration;
if (!in_array($duration_unit, $allowed_units, true)) {
    flash('Invalid duration unit selected.', 'danger');
    header('Location: company_modules.php?id=' . $company_id);
    exit;
}

$stmt = $pdo->prepare('SELECT id, name, slug, is_active, trial_duration_value, trial_duration_unit, expires_at FROM companies WHERE id = ? LIMIT 1');
$stmt->execute([$company_id]);
$co = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$co) {
    flash('Company not found.', 'danger');
    header('Location: company_modules.php');
    exit;
}

if (is_protected_company($pdo, (int)$co['id'])) {
    flash('Demo Traders Ltd. is the protected primary demo account and cannot have an expiry timer.', 'danger');
    header('Location: company_modules.php?id=' . $company_id);
    exit;
}

$sqlUnit = match ($duration_unit) {
    'months' => 'MONTH',
    'years'  => 'YEAR',
    default  => 'DAY',
};

try {
    $pdo->beginTransaction();

    $sa_id = (int)$_SESSION['super_admin_id'];
    if ($duration_value === 0) {
        $upd = $pdo->prepare(
            'UPDATE companies
                SET trial_duration_value = 0,
                    trial_duration_unit  = ?,
                    expires_at           = NULL
              WHERE id = ? AND is_protected = 0'
        );
        $upd->execute([$duration_unit, $company_id]);
        $msg = 'Expiry timer cleared for "' . $co['name'] . '" (unlimited access).';
    } else {
        $upd = $pdo->prepare(
            "UPDATE companies
                SET trial_duration_value = ?,
                    trial_duration_unit  = ?,
                    expires_at           = DATE_ADD(NOW(), INTERVAL ? {$sqlUnit}),
                    is_active            = 1
              WHERE id = ? AND is_protected = 0"
        );
        $upd->execute([$duration_value, $duration_unit, $duration_value, $company_id]);
        $msg = 'Expiry timer set to ' . $duration_value . ' ' . $duration_unit . ' for "' . $co['name'] . '" and access is active.';
    }

    $after = $pdo->prepare('SELECT is_active, trial_duration_value, trial_duration_unit, expires_at FROM companies WHERE id = ? LIMIT 1');
    $after->execute([$company_id]);
    $newRow = $after->fetch(PDO::FETCH_ASSOC) ?: [];

    $pdo->prepare(
        'INSERT INTO audit_logs (company_id, super_admin_id, action, entity_type, entity_id, old_data, new_data, ip_address, user_agent)
         VALUES (?, ?, "update_company_timer", "company", ?, ?, ?, ?, ?)'
    )->execute([
        $company_id,
        $sa_id,
        $company_id,
        json_encode([
            'is_active'            => (int)$co['is_active'],
            'trial_duration_value' => (int)$co['trial_duration_value'],
            'trial_duration_unit'  => $co['trial_duration_unit'],
            'expires_at'           => $co['expires_at'],
        ]),
        json_encode($newRow),
        $_SERVER['REMOTE_ADDR'] ?? null,
        isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
    ]);

    $pdo->commit();
    flash($msg, 'success');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Failed to update expiry timer: ' . $e->getMessage(), 'danger');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
header('Location: company_modules.php?id=' . $company_id);
exit;
