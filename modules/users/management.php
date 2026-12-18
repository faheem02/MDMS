<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/permission_gate.php';

require_login();
require_once __DIR__ . '/../../includes/module_gate.php';
require_module('roles_permissions'); // v13: matches the sidebar gate
if (empty($_SESSION['is_owner'])) {
    require_permission('users.view');
}

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

// Filter params
$filter_area = isset($_GET['filter_area']) && $_GET['filter_area'] !== '' ? (int)$_GET['filter_area'] : null;
$search = trim($_GET['search'] ?? '');

// Fetch Areas for filter and modal
$areas_stmt =$pdo->prepare('SELECT id, name FROM areas WHERE company_id = ? AND is_active = 1 ORDER BY name ASC');
$areas_stmt->execute([$cid]);
$areasList =$areas_stmt->fetchAll();

// Fetch Routes for modal
$routes_stmt =$pdo->prepare('SELECT id, area_id, name FROM routes WHERE company_id = ? AND is_active = 1 ORDER BY name ASC');
$routes_stmt->execute([$cid]);
$routesList =$routes_stmt->fetchAll();

// Build Master Query
$sql = 'SELECT u.id, u.name, u.email, u.is_active,
               r.name AS role_name,
               a.name AS area_name, a.id AS area_id,
               rt.name AS route_name, rt.id AS route_id,
               (SELECT COUNT(q.id) FROM quotations q WHERE q.created_by = u.id) AS total_quotes,
               (SELECT COALESCE(SUM(q.total_amount), 0) FROM quotations q WHERE q.created_by = u.id) AS quotes_value
        FROM users u
        LEFT JOIN user_roles ur ON ur.user_id = u.id
        LEFT JOIN roles r ON ur.role_id = r.id
        LEFT JOIN booker_assignments ba ON ba.user_id = u.id AND ba.active_lock = 1
        LEFT JOIN areas a ON ba.area_id = a.id
        LEFT JOIN routes rt ON ba.route_id = rt.id
        WHERE u.company_id = ? AND u.is_owner = 0';

$params = [$cid];

if ($filter_area !== null) {
    if ($filter_area === 0) {$sql .= ' AND ba.area_id IS NULL';
    } else {
        $sql .= ' AND ba.area_id = ?';
        $params[] =$filter_area;
    }
}

if ($search !== '') {$sql .= ' AND (u.name LIKE ? OR u.email LIKE ?)';
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

$sql .= ' ORDER BY u.name ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$staff_members =$stmt->fetchAll();

$page_title = 'Staff Management';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1">Staff Management & Territory Performance</h4>
            <p class="text-muted mb-0">Roster of active personnel, territory routes, and commercial performance.</p>
        </div>
        <?php if (!empty($_SESSION['is_owner']) || user_can('users.create')): ?>
        <a href="<?= BASE_URL ?>/modules/users/index.php" class="btn btn-primary">
            <i class="bi bi-person-plus me-1"></i> Add Staff
        </a>
        <?php endif; ?>
    </div>

    <!-- Filter Card -->
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-body">
            <form method="GET" action="management.php" class="row g-2 align-items-center">
                <div class="col-md-5">
                    <input type="text" name="search" class="form-control" placeholder="Search staff name or email..." value="<?= htmlspecialchars($search) ?>">
                </div>
                <div class="col-md-4">
                    <select name="filter_area" class="form-select">
                        <option value="">-- All Areas --</option>
                        <option value="0" <?= $filter_area === 0 ? 'selected' : '' ?>>Unassigned Territory</option>
                        <?php foreach ($areasList as $ar): ?>
                        <option value="<?= e($ar['id']) ?>" <?= $filter_area === (int)$ar['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ar['name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-secondary flex-grow-1">
                        <i class="bi bi-filter me-1"></i> Filter
                    </button>
                    <a href="management.php" class="btn btn-outline-secondary">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Staff Roster Table -->
    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Name</th>
                        <th>Role</th>
                        <th>Assigned Area</th>
                        <th>Assigned Route</th>
                        <th class="text-center">Drafted Quotes</th>
                        <th class="text-end">Value (PKR)</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($staff_members)): ?>
                    <tr><td colspan="7" class="text-center py-4 text-muted">No personnel match the selected criteria.</td></tr>
                    <?php else: ?>
                        <?php foreach ($staff_members as $sm): ?>
                        <tr>
                            <td>
                                <a href="profile.php?id=<?= e($sm['id']) ?>" class="fw-bold text-decoration-none text-dark">
                                    <?= htmlspecialchars($sm['name']) ?>
                                </a>
                                <div class="small text-muted"><?= htmlspecialchars($sm['email']) ?></div>
                            </td>
                            <td><span class="badge bg-secondary"><?= htmlspecialchars($sm['role_name'] ?? 'No Role') ?></span></td>
                            <td><?= $sm['area_name'] ? htmlspecialchars($sm['area_name']) : '<span class="badge bg-light text-muted">Unassigned</span>' ?></td>
                            <td><?= $sm['route_name'] ? htmlspecialchars($sm['route_name']) : '<span class="badge bg-light text-muted">Unassigned</span>' ?></td>
                            <td class="text-center fw-bold"><?= number_format((int)$sm['total_quotes']) ?></td>
                            <td class="text-end fw-bold"><?= number_format((float)$sm['quotes_value'], 2) ?></td>
                            <td class="text-end">
                                <a href="profile.php?id=<?= e($sm['id']) ?>" class="btn btn-sm btn-outline-secondary me-1">
                                    <i class="bi bi-eye"></i> View
                                </a>
                                <?php if (!empty($_SESSION['is_owner']) || user_can('users.edit')): ?>
                                <button type="button" class="btn btn-sm btn-outline-primary"
                                    data-bs-toggle="modal" data-bs-target="#assignModal"
                                    data-userid="<?= e($sm['id']) ?>"
                                    data-username="<?= htmlspecialchars($sm['name']) ?>"
                                    data-area="<?= $sm['area_id'] ?? '' ?>"
                                    data-route="<?= $sm['route_id'] ?? '' ?>">
                                    <i class="bi bi-geo-alt"></i> Assign Area
                                </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Assign Territory Modal -->
<div class="modal fade" id="assignModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form action="assign_territory.php" method="POST">
                <div class="modal-header">
                    <h5 class="modal-title">Assign Territory: <span id="modalUserName" class="text-primary"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="user_id" id="modalUserId" value="">

                    <div class="mb-3">
                        <label class="form-label fw-bold">Area</label>
                        <select name="area_id" id="modalArea" class="form-select" onchange="filterRoutes()">
                            <option value="">-- No Area / Unassign --</option>
                            <?php foreach ($areasList as $a): ?>
                            <option value="<?= e($a['id']) ?>"><?= htmlspecialchars($a['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold">Route / Sub-Area</label>
                        <select name="route_id" id="modalRoute" class="form-select">
                            <option value="">-- Select Route --</option>
                            <?php foreach ($routesList as $r): ?>
                            <option value="<?= e($r['id']) ?>" data-area="<?= e($r['area_id']) ?>"><?= htmlspecialchars($r['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save Assignment</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function filterRoutes() {
    const areaId = document.getElementById('modalArea').value;
    const routeSelect = document.getElementById('modalRoute');
    const options = routeSelect.querySelectorAll('option[data-area]');

    routeSelect.value = '';
    options.forEach(opt => {
        if (areaId === '' || opt.getAttribute('data-area') === areaId) {
            opt.style.display = '';
        } else {
            opt.style.display = 'none';
        }
    });
}

const assignModal = document.getElementById('assignModal');
if (assignModal) {
    assignModal.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        document.getElementById('modalUserName').textContent = button.getAttribute('data-username');
        document.getElementById('modalUserId').value = button.getAttribute('data-userid');

        const currentArea = button.getAttribute('data-area') || '';
        const currentRoute = button.getAttribute('data-route') || '';

        document.getElementById('modalArea').value = currentArea;
        filterRoutes();

        setTimeout(() => {
            document.getElementById('modalRoute').value = currentRoute;
        }, 50);
    });
}
</script>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
