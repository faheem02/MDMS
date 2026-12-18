<?php
/**
 * modules/distribution/ajax_get_routes.php
 * Returns JSON array of active routes for a given area, scoped to the session company.
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/constants.php";
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../includes/session.php";
require_once __DIR__ . "/../../includes/auth_guard.php";
require_once __DIR__ . "/../../includes/module_gate.php";
require_once __DIR__ . "/../../includes/settings_helpers.php";

require_login();
require_module("areas_routes");

header("Content-Type: application/json");

$cid     = (int)$_SESSION["company_id"];
$area_id = (int)($_GET["area_id"] ?? $_POST["area_id"] ?? 0);

if ($area_id <= 0) { // v10: module gate above replaces the removed areas_routes flag
    echo json_encode([]);
    exit;
}

$pdo = get_pdo();
$stmt = $pdo->prepare(
    "SELECT id, name FROM routes WHERE area_id = ? AND company_id = ? AND is_active = 1 ORDER BY name ASC"
);
$stmt->execute([$area_id, $cid]);
echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
