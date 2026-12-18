<?php
/**
 * modules/products/index.php — Product list with low-stock badge + search
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products'); require_permission('products.view');

$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$q   = trim($_GET['q'] ?? '');

$sql = '
    SELECT p.id, p.sku, p.name, p.cost_price, p.sale_price, p.reorder_level, p.is_active,
           c.name AS category_name,
           uom.abbreviation AS uom_abbr,
           COALESCE(SUM(sl.qty_on_hand),0) AS qty_on_hand
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN units_of_measure uom ON uom.id = p.base_uom_id
    LEFT JOIN stock_levels sl ON sl.product_id = p.id AND sl.company_id = p.company_id
    WHERE p.company_id = ?
';
// v12: "Scan to Find Product" — exact barcode / SKU jumps straight to the product
$scan_on = feature_flag($cid, 'barcode_scanner');
$scan = $scan_on ? trim((string)($_GET['scan'] ?? '')) : '';
$scan_miss = false;
if ($scan !== '') {
    $sf = $pdo->prepare('SELECT id FROM products WHERE company_id = ? AND (barcode = ? OR sku = ?) ORDER BY (barcode = ?) DESC LIMIT 1');
    $sf->execute([$cid, $scan, $scan, $scan]);
    $hit = (int)$sf->fetchColumn();
    if ($hit && user_can('products.edit')) {
        header('Location: form.php?id=' . $hit);
        exit;
    }
    if ($hit) {
        $q = $scan;            // view-only users: filter the list to the scanned product
    } else {
        $scan_miss = true;
    }
}
$params = [$cid];
if ($q !== '') {
    $sql .= ' AND (p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)';
    $like  = "%{$q}%";
    $params = array_merge($params, [$like, $like, $like]);
}
$sql .= ' GROUP BY p.id ORDER BY p.name';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

$page_title = 'Products';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>
<?= render_print_letterhead($pdo, $cid, 'Products Catalog', $q !== '' ? ('Search: ' . $q . ' · ' . count($products) . ' product(s)') : (count($products) . ' product(s)')) ?>
<div class="page-header">
    <h1 class="page-title"><i class="bi bi-box-seam"></i> Products</h1>
    <div class="d-flex align-items-center gap-2 no-print">
        <button type="button" class="btn btn-outline-secondary btn-sm no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
        <?php if (user_can('products.create')): ?>
        <a href="form.php" class="btn btn-primary btn-sm">
            <i class="bi bi-plus-lg me-1"></i>Add Product
        </a>
        <?php endif; ?>
    </div>
</div>

<?php if ($scan_on): ?>
<!-- v12: keyboard-wedge scan → jump to product -->
<form method="GET" class="mb-2" id="scanFindForm">
    <div class="input-group">
        <span class="input-group-text"><i class="bi bi-upc-scan text-primary"></i></span>
        <label for="scanFindInput" class="visually-hidden">Scan to find product</label>
        <input type="text" name="scan" id="scanFindInput" class="form-control" autocomplete="off" placeholder="Scan to Find Product (barcode or SKU, then Enter)" autofocus>
        <button class="btn btn-outline-primary">Find</button>
    </div>
    <?php if ($scan_miss): ?><div class="small text-danger mt-1" role="status">No product with barcode / SKU “<?= htmlspecialchars($scan, ENT_QUOTES, 'UTF-8') ?>”.</div><?php endif; ?>
</form>
<?php endif; ?>
<!-- Search -->
<form method="GET" class="mb-3 no-print">
    <div class="input-group search-input">
        <span class="input-group-text bg-white border-end-0"><i class="bi bi-search text-muted"></i></span>
        <input type="text" name="q" class="form-control border-start-0" placeholder="Search name, SKU, barcode…" value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($q): ?><a href="?" class="btn btn-outline-secondary">✕</a><?php endif; ?>
    </div>
</form>

<div class="table-card">
    <table class="table mb-0">
        <thead>
            <tr>
                <th>SKU</th>
                <th>Name</th>
                <th>Category</th>
                <?php if (user_can('products.edit')): ?>
                <th class="text-end">Cost</th>
                <?php endif; ?>
                <th class="text-end">Sale Price</th>
                <th class="text-end">Stock</th>
                <th>Status</th>
                <?php if (user_can('products.edit') || user_can('products.delete')): ?>
                <th class="no-print"></th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($products)): ?>
        <tr><td colspan="8" class="text-center py-5 text-muted-sm">
            <?php if ($q): ?>No products matching "<strong><?= htmlspecialchars($q, ENT_QUOTES,'UTF-8') ?></strong>".
            <?php else: ?><i class="bi bi-box-seam d-block fs-2 mb-2"></i>No products yet. <a href="form.php">Add your first product</a><?php endif; ?>
        </td></tr>
        <?php else: foreach ($products as $p): $low = ((float)$p['qty_on_hand'] <= (float)$p['reorder_level']); ?>
        <tr>
            <td class="font-monospace text-muted-sm"><?= htmlspecialchars($p['sku'], ENT_QUOTES, 'UTF-8') ?></td>
            <td class="fw-600">
                <a href="form.php?id=<?= e($p['id']) ?>" class="text-decoration-none">
                    <?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            </td>
            <td class="text-muted-sm"><?= htmlspecialchars($p['category_name'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
            <?php if (user_can('products.edit')): ?>
            <td class="text-end"><?= number_format((float)$p['cost_price'], 2) ?> <small class="text-muted"><?= htmlspecialchars($p['uom_abbr'] ?? '', ENT_QUOTES,'UTF-8') ?></small></td>
            <?php endif; ?>
            <td class="text-end fw-600"><?= number_format((float)$p['sale_price'], 2) ?> <small class="text-muted"><?= htmlspecialchars($p['uom_abbr'] ?? '', ENT_QUOTES,'UTF-8') ?></small></td>
            <td class="text-end">
                <?php if ($low && (float)$p['reorder_level'] > 0): ?>
                <span class="badge badge-low-stock"><?= number_format((float)$p['qty_on_hand'],2) ?> <?= htmlspecialchars($p['uom_abbr'] ?? '', ENT_QUOTES,'UTF-8') ?> ⚠</span>
                <?php else: ?>
                <?= number_format((float)$p['qty_on_hand'],2) ?> <small class="text-muted"><?= htmlspecialchars($p['uom_abbr'] ?? '', ENT_QUOTES,'UTF-8') ?></small>
                <?php endif; ?>
            </td>
            <td><?= $p['is_active'] ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>' ?></td>
            <?php if (user_can('products.edit') || user_can('products.delete')): ?>
            <td class="text-end no-print">
                <?php if (user_can('products.edit')): ?>
                <a href="form.php?id=<?= e($p['id']) ?>" class="btn btn-icon btn-outline-secondary btn-sm"><i class="bi bi-pencil"></i></a>
                <?php endif; ?>
                <?php if (user_can('products.delete')): ?>
                <form method="POST" action="save.php" class="d-inline" onsubmit="return confirm('Delete this product?')">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= e($p['id']) ?>">
                    <button class="btn btn-icon btn-outline-danger btn-sm"><i class="bi bi-trash"></i></button>
                </form>
                <?php endif; ?>
            </td>
            <?php endif; ?>
        </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
