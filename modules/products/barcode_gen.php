<?php
/**
 * modules/products/barcode_gen.php — v12 AJAX: a fresh, collision-free barcode for this company.
 * Gate: products.labels (module products + flag product_labels + products.view) and create/edit permission.
 * Returns JSON {"barcode": "2001…"}
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_once __DIR__ . '/../../includes/barcode_helpers.php';
require_login();
require_once __DIR__ . '/../../includes/access_map.php';
header('Content-Type: application/json; charset=utf-8');
if (!can_access('products.labels') || !(user_can('products.create') || user_can('products.edit'))) {
    http_response_code(403);
    echo json_encode(['error' => 'Not allowed']);
    exit;
}
try {
    echo json_encode(['barcode' => generate_barcode(get_pdo(), (int)$_SESSION['company_id'])]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
