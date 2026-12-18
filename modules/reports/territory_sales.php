<?php
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('reports.territory'); // UI-02: same rule as the sidebar link
require_permission('invoices.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];

// Strict routing to handle "0" (Unassigned) properly without falsey evaluation
$has_area = isset($_GET['area_id']) && $_GET['area_id'] !== '';
$has_booker = isset($_GET['booker_id']) && $_GET['booker_id'] !== '';

$area_id = $has_area ? (int)$_GET['area_id'] : null;
$booker_id = $has_booker ? (int)$_GET['booker_id'] : null;

$level = 1;
if ($has_area && !$has_booker) $level = 2;
if ($has_area && $has_booker) $level = 3;

// Fetch all areas for the top dropdown filter
$areas_stmt = $pdo->prepare("SELECT id, name FROM areas WHERE company_id = ? ORDER BY name ASC");
$areas_stmt->execute([$cid]);
$all_areas = $areas_stmt->fetchAll();

// Date Filters
$start_date = $_GET['start_date'] ?? date('Y-m-01');
$end_date = $_GET['end_date'] ?? date('Y-m-t');

$page_title = 'Territory Sales Report';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<main class="content">
    <div class="container-fluid p-0">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h1 class="h3 mb-0"><strong>Territory Sales</strong> Drill-Down</h1>
            
            <form method="GET" class="d-flex gap-2 align-items-center">
                <?php if($has_booker): ?><input type="hidden" name="booker_id" value="<?= e($booker_id) ?>"><?php endif; ?>
                
                <select name="area_id" class="form-select form-select-sm" style="min-width: 150px;">
                    <option value="">-- All Areas --</option>
                    <option value="0" <?= $has_area && $area_id === 0 ? 'selected' : '' ?>>Unassigned</option>
                    <?php foreach($all_areas as $a): ?>
                        <option value="<?= e($a['id']) ?>" <?= $has_area && $area_id === $a['id'] ? 'selected' : '' ?>><?= htmlspecialchars($a['name']) ?></option>
                    <?php endforeach; ?>
                </select>

                <input type="date" class="form-control form-control-sm" name="start_date" value="<?= htmlspecialchars($start_date) ?>">
                <input type="date" class="form-control form-control-sm" name="end_date" value="<?= htmlspecialchars($end_date) ?>">
                <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-filter"></i> Filter</button>
                
                <?php if($has_area || $has_booker): ?>
                    <a href="territory_sales.php" class="btn btn-secondary btn-sm"><i class="bi bi-arrow-counterclockwise"></i> Reset</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="card flex-fill">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="card-title mb-0">
                    <?php 
                    if ($level === 1) echo "Performance by Area";
                    if ($level === 2) echo "Performance by Booker";
                    if ($level === 3) echo "Document List";
                    ?>
                </h5>
                <div>
                    <?php if ($level === 2): ?>
                        <a href="?start_date=<?= e($start_date) ?>&end_date=<?= e($end_date) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back to Areas</a>
                    <?php endif; ?>
                    <?php if ($level === 3): ?>
                        <a href="?area_id=<?= e($area_id) ?>&start_date=<?= e($start_date) ?>&end_date=<?= e($end_date) ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back to Bookers</a>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="table-responsive">
                <table class="table table-hover my-0">
                    <?php if ($level === 1): ?>
                        <thead>
                            <tr>
                                <th>Area Name</th>
                                <th class="text-center">Accepted/Converted Quotes</th>
                                <th class="text-end">Total Booked Value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $stmt = $pdo->prepare("
                                SELECT q.area_id, a.name AS area_name, COUNT(q.id) AS doc_count, SUM(q.total_amount) AS total_sales
                                FROM quotations q
                                LEFT JOIN areas a ON a.id = q.area_id
                                WHERE q.company_id = ? AND q.quotation_date BETWEEN ? AND ?
                                  AND q.status IN ('accepted', 'converted')
                                GROUP BY q.area_id
                                ORDER BY total_sales DESC
                            ");
                            $stmt->execute([$cid, $start_date, $end_date]);
                            while ($row = $stmt->fetch()):
                            ?>
                            <tr style="cursor: pointer;" onclick="window.location.href='?area_id=<?= $row['area_id'] ?? '0' ?>&start_date=<?= e($start_date) ?>&end_date=<?= e($end_date) ?>';">
                                <td><a href="?area_id=<?= $row['area_id'] ?? '0' ?>&start_date=<?= e($start_date) ?>&end_date=<?= e($end_date) ?>" class="fw-bold text-decoration-none"><?= htmlspecialchars($row['area_name'] ?? 'Unassigned') ?></a></td>
                                <td class="text-center"><?= number_format($row['doc_count']) ?></td>
                                <td class="text-end fw-bold text-success">PKR <?= number_format($row['total_sales'], 2) ?></td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>

                    <?php elseif ($level === 2): ?>
                        <thead>
                            <tr>
                                <th>Order Booker</th>
                                <th class="text-center">Accepted/Converted Quotes</th>
                                <th class="text-end">Total Booked Value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $area_condition = $area_id === 0 ? "q.area_id IS NULL" : "q.area_id = " . (int)$area_id;
                            $stmt = $pdo->prepare("
                                SELECT q.booker_id, u.name AS booker_name, COUNT(q.id) AS doc_count, SUM(q.total_amount) AS total_sales
                                FROM quotations q
                                LEFT JOIN users u ON u.id = q.booker_id
                                WHERE q.company_id = ? AND $area_condition AND q.quotation_date BETWEEN ? AND ?
                                  AND q.status IN ('accepted', 'converted')
                                GROUP BY q.booker_id
                                ORDER BY total_sales DESC
                            ");
                            $stmt->execute([$cid, $start_date, $end_date]);
                            while ($row = $stmt->fetch()):
                            ?>
                            <tr style="cursor: pointer;" onclick="window.location.href='?area_id=<?= e($area_id) ?>&booker_id=<?= $row['booker_id'] ?? '0' ?>&start_date=<?= e($start_date) ?>&end_date=<?= e($end_date) ?>';">
                                <td><a href="?area_id=<?= e($area_id) ?>&booker_id=<?= $row['booker_id'] ?? '0' ?>&start_date=<?= e($start_date) ?>&end_date=<?= e($end_date) ?>" class="fw-bold text-decoration-none"><?= htmlspecialchars($row['booker_name'] ?? 'Direct / Unassigned') ?></a></td>
                                <td class="text-center"><?= number_format($row['doc_count']) ?></td>
                                <td class="text-end fw-bold text-success">PKR <?= number_format($row['total_sales'], 2) ?></td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>

                    <?php elseif ($level === 3): ?>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Quotation #</th>
                                <th>Shop / Customer</th>
                                <th>Route</th>
                                <th>Status</th>
                                <th class="text-end">Value</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $area_condition = $area_id === 0 ? "q.area_id IS NULL" : "q.area_id = " . (int)$area_id;
                            $booker_condition = $booker_id === 0 ? "q.booker_id IS NULL" : "q.booker_id = " . (int)$booker_id;
                            $stmt = $pdo->prepare("
                                SELECT q.id, q.quotation_number, q.quotation_date, c.name AS customer_name, 
                                       rt.name AS route_name, q.total_amount, q.status
                                FROM quotations q
                                LEFT JOIN customers c ON c.id = q.customer_id
                                LEFT JOIN routes rt ON rt.id = q.route_id
                                WHERE q.company_id = ? AND $area_condition AND $booker_condition AND q.quotation_date BETWEEN ? AND ?
                                  AND q.status IN ('accepted', 'converted')
                                ORDER BY q.quotation_date DESC
                            ");
                            $stmt->execute([$cid, $start_date, $end_date]);
                            while ($row = $stmt->fetch()):
                            ?>
                            <?php $q_link = can_access('sales.quotations'); /* v13 */ ?>
                            <tr<?php if ($q_link): ?> style="cursor: pointer;" onclick="window.location.href='<?= BASE_URL ?>/modules/sales/quotation_view.php?id=<?= e($row['id']) ?>';"<?php endif; ?>>
                                <td><?= date('d-m-Y', strtotime($row['quotation_date'])) ?></td>
                                <td><?php if ($q_link): ?><a href="<?= BASE_URL ?>/modules/sales/quotation_view.php?id=<?= e($row['id']) ?>"><?= htmlspecialchars($row['quotation_number']) ?></a><?php else: ?><?= htmlspecialchars($row['quotation_number']) ?><?php endif; ?></td>
                                <td><?= htmlspecialchars($row['customer_name']) ?></td>
                                <td><?= htmlspecialchars($row['route_name'] ?? 'Unassigned') ?></td>
                                <td><span class="badge bg-success"><?= htmlspecialchars(ucfirst($row['status'])) ?></span></td>
                                <td class="text-end">PKR <?= number_format($row['total_amount'], 2) ?></td>
                            </tr>
                            <?php endwhile; ?>
                        </tbody>
                    <?php endif; ?>
                </table>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
