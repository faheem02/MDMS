<?php
/**
 * modules/categories/sub.php — AJAX endpoint
 * Returns <option> elements for sub-categories of a given parent.
 * GET ?parent_id=X
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_login();

header('Content-Type: text/html; charset=utf-8');
$pdo       = get_pdo();
$company_id= (int)$_SESSION['company_id'];
$parent_id = (int)($_GET['parent_id'] ?? 0);

if ($parent_id === 0) { echo '<option value="">— Sub Category —</option>'; exit; }

$stmt = $pdo->prepare(
    'SELECT id, name FROM categories WHERE company_id=? AND parent_id=? AND is_active=1 ORDER BY sort_order, name'
);
$stmt->execute([$company_id, $parent_id]);
$rows = $stmt->fetchAll();

echo '<option value="">— Sub Category (optional) —</option>';
foreach ($rows as $r) {
    $n = htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8');
    echo "<option value=\"{$r['id']}\">$n</option>";
}
