<?php
/**
 * modules/products/sku_gen.php — AJAX: returns next SKU from document_sequences
 * GET (no params needed — uses session company_id)
 * Returns: JSON {"sku": "SKU-0001"}
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = get_pdo();
    $cid = (int)$_SESSION['company_id'];
    $sku = next_document_number($pdo, $cid, 'sku');
    echo json_encode(['sku' => $sku]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
