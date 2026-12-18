<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/flash_helpers.php';
require_once __DIR__ . '/../includes/super_admin_guard.php';
require_once __DIR__ . '/../config/database.php';

require_super_admin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: company_modules.php');
    exit;
}

$pdo = get_pdo();
$target_cid = (int)($_POST['company_id'] ?? 0);
$email = trim($_POST['email'] ?? '');
$new_password = trim($_POST['new_password'] ?? '');

if ($target_cid <= 0 || empty($email)) {
    flash('Invalid input provided.', 'danger');
    header('Location: company_modules.php');
    exit;
}

// Locate primary owner defensively
$stmt = $pdo->prepare('SELECT id, email FROM users WHERE company_id = ? ORDER BY is_owner DESC, id ASC LIMIT 1');
$stmt->execute([$target_cid]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    flash('No user found for this company.', 'danger');
    header('Location: company_modules.php');
    exit;
}

// Check per-company email uniqueness
$checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? AND company_id = ? AND id != ? LIMIT 1');
$checkStmt->execute([$email, $target_cid, $user['id']]);
if ($checkStmt->fetch()) {
    flash('Email already in use for this company.', 'danger');
    header('Location: company_modules.php');
    exit;
}

// Update credentials (plaintext)
if ($new_password !== '') {
    $updStmt = $pdo->prepare('UPDATE users SET email = ?, password_plain = ? WHERE id = ? AND company_id = ?');
    $updStmt->execute([$email, $new_password, $user['id'], $target_cid]);
} else {
    $updStmt = $pdo->prepare('UPDATE users SET email = ? WHERE id = ? AND company_id = ?');
    $updStmt->execute([$email, $user['id'], $target_cid]);
}

$pdo->prepare('UPDATE companies SET email = ? WHERE id = ?')->execute([$email, $target_cid]);

// Audit log recording
// Actor is the super admin (no tenant user_id in this session)
$auditStmt = $pdo->prepare("INSERT INTO audit_logs (company_id, user_id, super_admin_id, action, entity_type, entity_id, ip_address, created_at) VALUES (?, NULL, ?, 'company_credentials_updated', 'user', ?, ?, NOW())");
$auditStmt->execute([$target_cid, (int)$_SESSION['super_admin_id'], $user['id'], $_SERVER['REMOTE_ADDR'] ?? null]);

flash('Company credentials updated successfully.', 'success');
header('Location: company_modules.php');
exit;
