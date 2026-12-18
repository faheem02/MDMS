<?php
/**
 * modules/sales/scheme_save.php — Save Bonus Scheme
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/constants.php';
require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/includes/session.php';
require_once dirname(__DIR__, 2) . '/includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';

require_once __DIR__ . '/../../includes/permission_gate.php';
require_login();
require_module('sales');
require_permission('products.edit');
$cid = (int)$_SESSION['company_id'];

if (empty(feature_flag($cid, 'bogo_schemes'))) {
    http_response_code(403);
    die('Bonus Schemes feature disabled.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: schemes_list.php');
    exit;
}

if (empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
    $_SESSION['flash_error'] = "Invalid or expired security token. Please try again.";
    header("Location: schemes_list.php");
    exit;
}

$pdo = get_pdo();

try {
    $scheme_name = trim($_POST['name'] ?? '');
    $scope = $_POST['scope'] ?? '';
    
    $product_id = !empty($_POST['product_id']) && $scope === 'product' ? (int)$_POST['product_id'] : null;
    $category_id = !empty($_POST['category_id']) && $scope === 'category' ? (int)$_POST['category_id'] : null;
    $reward_product_id = !empty($_POST['reward_product_id']) ? (int)$_POST['reward_product_id'] : null;
    
    $threshold_qty = (float)($_POST['threshold_qty'] ?? 0);
    $reward_bonus_qty = (float)($_POST['reward_bonus_qty'] ?? 0);
    
    $start_date = !empty($_POST['start_date']) ? trim($_POST['start_date']) : null;
    $end_date   = !empty($_POST['end_date']) ? trim($_POST['end_date']) : null;

    if ($start_date && $end_date && $end_date < $start_date) {
        throw new Exception("End Date cannot be earlier than Start Date.");
    }

    if ($scheme_name === '') throw new Exception("Scheme Name is required.");
    if ($threshold_qty < 1 || floor($threshold_qty) !=$threshold_qty) {
        throw new Exception("Threshold Quantity must be a whole number greater than or equal to 1.");
    }
    if ($reward_bonus_qty < 1 || floor($reward_bonus_qty) !=$reward_bonus_qty) {
        throw new Exception("Reward Bonus Quantity must be a whole number greater than or equal to 1.");
    }
    if ($scope === 'product' && !$product_id) throw new Exception("Product is required for product-scoped scheme.");
    if ($scope === 'category' && !$category_id) throw new Exception("Category is required for category-scoped scheme.");

    $pdo->beginTransaction();

    // 1. Verify Product
    if (!empty($product_id)) {
        $stmt =$pdo->prepare("SELECT id FROM products WHERE id = ? AND company_id = ?");
        $stmt->execute([$product_id,$cid]);
        if (!$stmt->fetch()) throw new Exception("Security Violation: Product does not belong to your company.");
    }

    // 2. Verify Category
    if (!empty($category_id)) {
        $stmt =$pdo->prepare("SELECT id FROM categories WHERE id = ? AND company_id = ?");
        $stmt->execute([$category_id,$cid]);
        if (!$stmt->fetch()) throw new Exception("Security Violation: Category does not belong to your company.");
    }

    // 3. Verify Reward Product
    if (!empty($reward_product_id)) {
        $stmt =$pdo->prepare("SELECT id FROM products WHERE id = ? AND company_id = ?");
        $stmt->execute([$reward_product_id,$cid]);
        if (!$stmt->fetch()) throw new Exception("Security Violation: Reward Product does not belong to your company.");
    }

    $iStmt = $pdo->prepare("
        INSERT INTO discount_schemes (
            company_id, name, rule_type, product_id, category_id, 
            threshold_qty, reward_bonus_qty, reward_product_id, 
            start_date, end_date, is_active
        ) VALUES (?, ?, 'bogo_qty', ?, ?, ?, ?, ?, ?, ?, 1)
    ");
    $iStmt->execute([
        $cid, $scheme_name, $product_id, $category_id, 
        $threshold_qty, $reward_bonus_qty, $reward_product_id, 
        $start_date, $end_date
    ]);

    $pdo->commit();
    $_SESSION['flash_success'] = "Bonus scheme '{$scheme_name}' created successfully.";
    header("Location: schemes_list.php");
    exit;

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $_SESSION['flash_error'] =$e->getMessage();
    header("Location: schemes_list.php");
    exit;
}
