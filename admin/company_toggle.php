<?php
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

$pdo        = get_pdo();
$target_cid = (int)($_POST['company_id'] ?? 0);

if ($target_cid <= 0) {
    flash('Invalid company ID.', 'danger');
    header('Location: company_modules.php');
    exit;
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT id, name, slug, is_active, trial_duration_value, trial_duration_unit, expires_at,
                (expires_at IS NOT NULL AND expires_at <= NOW()) AS is_expired
           FROM companies WHERE id = ? LIMIT 1 FOR UPDATE'
    );
    $stmt->execute([$target_cid]);
    $co = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$co) {
        $pdo->rollBack();
        flash('Company not found.', 'danger');
        header('Location: company_modules.php');
        exit;
    }

    if (is_protected_company($pdo, (int)$co['id'])) {
        $pdo->rollBack();
        flash('Demo Traders Ltd. is the protected primary demo account and cannot be deactivated.', 'danger');
        header('Location: company_modules.php');
        exit;
    }

    $wasActive = ((int)$co['is_active'] === 1);
    $nextActive = $wasActive ? 0 : 1;
    $extended = false;

    if ($nextActive === 1 && !empty($co['is_expired'])) {
        $pdo->prepare(
            "UPDATE companies
                SET is_active = 1,
                    trial_duration_value = 14,
                    trial_duration_unit  = 'days',
                    expires_at           = DATE_ADD(NOW(), INTERVAL 14 DAY)
              WHERE id = ? AND is_protected = 0"
        )->execute([$target_cid]);
        $extended = true;
    } else {
        $pdo->prepare(
            'UPDATE companies SET is_active = ? WHERE id = ? AND is_protected = 0'
        )->execute([$nextActive, $target_cid]);
    }

    $sa_id = (int)$_SESSION['super_admin_id'];
    $pdo->prepare(
        'INSERT INTO audit_logs (company_id, super_admin_id, action, entity_type, entity_id, old_data, new_data, ip_address, user_agent)
         VALUES (?, ?, ?, "company", ?, ?, ?, ?, ?)'
    )->execute([
        $target_cid,
        $sa_id,
        $nextActive === 1 ? 'company_activated' : 'company_deactivated',
        $target_cid,
        json_encode(['is_active' => (int)$co['is_active'], 'expires_at' => $co['expires_at']]),
        json_encode(['is_active' => $nextActive, 'extended_14d' => $extended]),
        $_SERVER['REMOTE_ADDR'] ?? null,
        isset($_SERVER['HTTP_USER_AGENT']) ? substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 255) : null,
    ]);

    $pdo->commit();

    if ($nextActive === 1) {
        flash(
            $extended
                ? 'Company "' . $co['name'] . '" re-activated and expiry timer extended by 14 days.'
                : 'Company "' . $co['name'] . '" activated successfully.',
            'success'
        );
    } else {
        flash('Company "' . $co['name'] . '" deactivated successfully.', 'success');
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('Failed to update company status: ' . $e->getMessage(), 'danger');
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
header('Location: company_modules.php');
exit;
