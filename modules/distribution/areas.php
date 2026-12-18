<?php
/**
 * modules/distribution/areas.php — Area Master Data CRUD
 */
declare(strict_types=1);
require_once __DIR__ . "/../../config/constants.php";
require_once __DIR__ . "/../../config/database.php";
require_once __DIR__ . "/../../includes/session.php";
require_once __DIR__ . "/../../includes/functions.php";
require_once __DIR__ . "/../../includes/auth_guard.php";
require_once __DIR__ . "/../../includes/module_gate.php";
require_once __DIR__ . "/../../includes/permission_gate.php";
require_once __DIR__ . "/../../includes/settings_helpers.php";

require_login();
require_module("areas_routes");
require_permission('routes.view');
// v10: areas_routes is a MODULE (require_module above); the duplicate dead flag was removed.

$pdo = get_pdo();
$cid = (int)$_SESSION["company_id"];

$wStmt = $pdo->prepare('SELECT id, name FROM warehouses WHERE company_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC');
$wStmt->execute([$cid]);
$warehouses = $wStmt->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    require_permission('routes.manage');
    $action = $_POST["action"] ?? "";
    if ($action === "delete") { // handled first: the delete form posts no name
        $id = (int)($_POST["id"] ?? 0);
        // Fix REF-04: archive (is_active = 0) when referenced so history is never cascaded away
        $res = delete_or_archive($pdo, 'areas', $id, $cid, [['routes','area_id'],['customers','area_id'],['suppliers','area_id'],['invoices','area_id'],['manifests','area_id'],['quotations','area_id'],['sales_orders','area_id'],['booker_assignments','area_id'],['delivery_driver_assignments','area_id']]);
        flash($res === 'archived' ? 'Area is in use, so it was archived (set inactive) instead of deleted.'
            : ($res === 'deleted' ? 'Area deleted.' : 'Area not found.'), 'warning');
        header("Location: areas.php"); exit;
    }
    $name         = trim($_POST["name"] ?? "");
    $warehouse_id = !empty($_POST['warehouse_id']) ? (int)$_POST['warehouse_id'] : null;

    if ($name === "") { flash("Area name is required.", "danger"); header("Location: areas.php"); exit; }
    $active = !empty($_POST["is_active"]) ? 1 : 0;
    if ($warehouse_id !== null) { // tenant isolation
        $wck = $pdo->prepare('SELECT 1 FROM warehouses WHERE id = ? AND company_id = ?');
        $wck->execute([$warehouse_id, $cid]);
        if (!$wck->fetchColumn()) { flash("Invalid warehouse.", "danger"); header("Location: areas.php"); exit; }
    }

    if ($action === "create") {
        $pdo->prepare("INSERT INTO areas (company_id, name, warehouse_id, is_active) VALUES (?, ?, ?, ?)")->execute([$cid, $name, $warehouse_id, $active]);
        flash("Area created successfully.");
    } elseif ($action === "update") {
        $id = (int)($_POST["id"] ?? 0);
        $pdo->prepare("UPDATE areas SET name = ?, warehouse_id = ?, is_active = ? WHERE id = ? AND company_id = ?")->execute([$name, $warehouse_id, $active, $id, $cid]);
        flash("Area updated.");
    }
    header("Location: areas.php"); exit;
}

$areas = $pdo->prepare("SELECT a.*, w.name AS warehouse_name FROM areas a LEFT JOIN warehouses w ON a.warehouse_id = w.id WHERE a.company_id = ? ORDER BY a.name ASC");
$areas->execute([$cid]);
$rows = $areas->fetchAll();

$can_manage = user_can('routes.manage');
$edit = null;
if ($can_manage && !empty($_GET["edit"])) {
    $es = $pdo->prepare("SELECT * FROM areas WHERE id = ? AND company_id = ? LIMIT 1");
    $es->execute([(int)$_GET["edit"], $cid]);
    $edit = $es->fetch() ?: null;
}

$page_title = "Areas";
require_once __DIR__ . "/../../layout/header.php";
require_once __DIR__ . "/../../layout/navbar.php";
require_once __DIR__ . "/../../layout/flash.php";
?>
<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0">Distribution Areas</h1>
        <?php if ($can_manage): ?>
        <a href="areas.php" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#areaModal"><i class="bi bi-plus-lg me-1"></i> Add Area</a>
        <?php endif; ?>
    </div>
    <div class="card shadow">
        <div class="card-body p-0">
            <table class="table table-hover mb-0">
                <thead class="table-light"><tr><th>Name</th><th>Warehouse</th><th>Status</th><?php if ($can_manage): ?><th>Actions</th><?php endif; ?></tr></thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                    <tr>
                        <td><?= htmlspecialchars($r["name"], ENT_QUOTES, "UTF-8") ?></td>
                        <td><?= htmlspecialchars((string)($r['warehouse_name'] ?? '—')) ?></td>
                        <td><span class="badge bg-<?= $r["is_active"] ? "success" : "secondary" ?>"><?= $r["is_active"] ? "Active" : "Inactive" ?></span></td>
                        <?php if ($can_manage): ?>
                        <td>
                            <a href="?edit=<?= e($r["id"]) ?>" class="btn btn-sm btn-outline-secondary" data-warehouse-id="<?= $r['warehouse_id'] ?? '' ?>"><i class="bi bi-pencil"></i></a>
                            <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this area? If it is in use it will be archived instead.');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= e($r["id"]) ?>">
                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3"></i></button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($rows)): ?><tr><td colspan="<?= $can_manage ? 4 : 3 ?>" class="text-center text-muted py-4">No areas yet.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php if ($can_manage): ?>
<!-- Area Modal -->
<div class="modal fade" id="areaModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" method="POST" action="areas.php">
            <div class="modal-header">
                <h5 class="modal-title"><?= $edit ? "Edit Area" : "Add Area" ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="action" value="<?= $edit ? "update" : "create" ?>">
                <?php if ($edit): ?><input type="hidden" name="id" value="<?= e($edit["id"]) ?>"><?php endif; ?>
                <div class="mb-3">
                    <label class="form-label">Area Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" required value="<?= htmlspecialchars($edit["name"] ?? "", ENT_QUOTES, "UTF-8") ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Fulfillment Warehouse</label>
                    <select name="warehouse_id" id="areaWarehouseSelect" class="form-select">
                        <option value="">-- None / Select Warehouse --</option>
                        <?php foreach ($warehouses as $wh): ?>
                            <option value="<?= e($wh['id']) ?>" <?= (isset($edit['warehouse_id']) && $edit['warehouse_id'] == $wh['id']) ? 'selected' : '' ?>><?= htmlspecialchars($wh['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">Stock for orders in this area will be fulfilled from this warehouse.</small>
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
<?php if ($edit): ?><script>document.addEventListener("DOMContentLoaded",function(){new bootstrap.Modal(document.getElementById("areaModal")).show();});</script><?php endif; ?>
<?php endif; ?>
<?php require_once __DIR__ . "/../../layout/footer.php"; ?>
