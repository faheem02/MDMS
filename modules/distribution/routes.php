<?php
/**
 * modules/distribution/routes.php — Routes (Sub-Areas) CRUD
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/constants.php";
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../includes/session.php";
require_once __DIR__ . "/../../includes/functions.php";
require_once __DIR__ . "/../../includes/auth_guard.php";
require_once __DIR__ . "/../../includes/module_gate.php";
require_once __DIR__ . "/../../includes/settings_helpers.php";

require_once __DIR__ . "/../../includes/permission_gate.php";
require_login();
require_module("areas_routes");
require_permission('routes.view');
// v10: areas_routes is a MODULE (require_module above); the duplicate dead flag was removed.

$pdo = get_pdo();
$cid = (int)$_SESSION["company_id"];

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    require_permission('routes.manage');
    $action  = $_POST["action"] ?? "";
    $name    = trim($_POST["name"] ?? "");
    if ($action === "delete") { // handled first: the delete form posts no name/area
        $id = (int)($_POST["id"] ?? 0);
        // Fix REF-04: archive (is_active = 0) when referenced so history is never cascaded away
        $res = delete_or_archive($pdo, 'routes', $id, $cid, [['customers','route_id'],['suppliers','route_id'],['invoices','route_id'],['manifests','route_id'],['quotations','route_id'],['sales_orders','route_id'],['booker_assignments','route_id'],['delivery_driver_assignments','route_id']]);
        flash($res === 'archived' ? 'Route is in use, so it was archived (set inactive) instead of deleted.'
            : ($res === 'deleted' ? 'Route deleted.' : 'Route not found.'), 'warning');
        header("Location: routes.php"); exit;
    }
    $area_id = (int)($_POST["area_id"] ?? 0);
    if ($name === "" || $area_id === 0) { flash("Route name and area are required.", "danger"); header("Location: routes.php"); exit; }
    $active = !empty($_POST["is_active"]) ? 1 : 0;

    // Verify area belongs to this company
    $aCheck = $pdo->prepare("SELECT id FROM areas WHERE id = ? AND company_id = ?");
    $aCheck->execute([$area_id, $cid]);
    if (!$aCheck->fetch()) { flash("Invalid area selected.", "danger"); header("Location: routes.php"); exit; }

    if ($action === "create") {
        $pdo->prepare("INSERT INTO routes (company_id, area_id, name, is_active) VALUES (?, ?, ?, ?)")->execute([$cid, $area_id, $name, $active]);
        flash("Route created successfully.");
    } elseif ($action === "update") {
        $id = (int)($_POST["id"] ?? 0);
        $pdo->prepare("UPDATE routes SET area_id = ?, name = ?, is_active = ? WHERE id = ? AND company_id = ?")->execute([$area_id, $name, $active, $id, $cid]);
        flash("Route updated.");
    }
    header("Location: routes.php"); exit;
}

$routes = $pdo->prepare("SELECT r.*, a.name AS area_name FROM routes r JOIN areas a ON r.area_id = a.id WHERE r.company_id = ? ORDER BY a.name, r.name");
$routes->execute([$cid]);
$rows = $routes->fetchAll();

$allAreas = $pdo->prepare("SELECT id, name FROM areas WHERE company_id = ? AND is_active = 1 ORDER BY name");
$allAreas->execute([$cid]);
$areaList = $allAreas->fetchAll();

$can_manage = user_can('routes.manage');
$edit = null;
if ($can_manage && !empty($_GET["edit"])) {
    $es = $pdo->prepare("SELECT * FROM routes WHERE id = ? AND company_id = ? LIMIT 1");
    $es->execute([(int)$_GET["edit"], $cid]);
    $edit = $es->fetch() ?: null;
}

$page_title = "Routes";
require_once __DIR__ . "/../../layout/header.php";
require_once __DIR__ . "/../../layout/navbar.php";
require_once __DIR__ . "/../../layout/flash.php";
?>
<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">Distribution Routes <small class="text-muted fs-6">(Sub-Areas)</small></h1>
        <div>
            <a href="../distribution/areas.php" class="btn btn-outline-secondary me-2"><i class="bi bi-geo-alt me-1"></i>Manage Areas</a>
            <?php if ($can_manage): ?>
            <a href="routes.php" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#routeModal"><i class="bi bi-plus-lg me-1"></i> Add Route</a>
            <?php endif; ?>
        </div>
    </div>
    <div class="card shadow">
        <div class="card-body p-0">
            <table class="table table-hover mb-0">
                <thead class="table-light"><tr><th>Area</th><th>Route Name</th><th>Status</th><?php if ($can_manage): ?><th>Actions</th><?php endif; ?></tr></thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><span class="badge bg-info text-dark"><?= htmlspecialchars($r["area_name"], ENT_QUOTES, "UTF-8") ?></span></td>
                        <td><?= htmlspecialchars($r["name"], ENT_QUOTES, "UTF-8") ?></td>
                        <td><span class="badge bg-<?= $r["is_active"] ? "success" : "secondary" ?>"><?= $r["is_active"] ? "Active" : "Inactive" ?></span></td>
                        <?php if ($can_manage): ?>
                        <td>
                            <a href="?edit=<?= e($r["id"]) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-pencil"></i></a>
                            <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this route?');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= e($r["id"]) ?>">
                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3"></i></button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($rows)): ?><tr><td colspan="<?= $can_manage ? 4 : 3 ?>" class="text-center text-muted py-4">No routes yet. Create areas first, then add routes.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php if ($can_manage): ?>
<!-- Route Modal -->
<div class="modal fade" id="routeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="routes.php">
            <div class="modal-header">
                <h5 class="modal-title"><?= $edit ? "Edit Route" : "Add Route" ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="<?= $edit ? "update" : "create" ?>">
                <?php if ($edit): ?><input type="hidden" name="id" value="<?= e($edit["id"]) ?>"><?php endif; ?>
                <div class="mb-3">
                    <label class="form-label">Parent Area <span class="text-danger">*</span></label>
                    <select name="area_id" class="form-select" required>
                        <option value="">— Select Area —</option>
                        <?php foreach ($areaList as $a): ?>
                        <option value="<?= e($a["id"]) ?>" <?= isset($edit) && $edit["area_id"] == $a["id"] ? "selected" : "" ?>>
                            <?= htmlspecialchars($a["name"], ENT_QUOTES, "UTF-8") ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">Route Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" required value="<?= htmlspecialchars($edit["name"] ?? "", ENT_QUOTES, "UTF-8") ?>">
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="is_active" value="1" <?= !isset($edit) || !empty($edit["is_active"]) ? "checked" : "" ?>>
                    <label class="form-check-label">Active</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<?php if ($edit): ?><script>document.addEventListener("DOMContentLoaded",function(){new bootstrap.Modal(document.getElementById("routeModal")).show();});</script><?php endif; ?>
<?php endif; ?>
<?php require_once __DIR__ . "/../../layout/footer.php"; ?>
