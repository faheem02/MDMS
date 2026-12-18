<?php
/**
 * modules/sales/schemes_list.php — Bonus Schemes Engine
 */
declare(strict_types=1);

require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';

require_login();
require_once __DIR__ . '/../../includes/access_map.php';
require_access('sales.schemes');
require_module('sales');
$cid = (int)$_SESSION['company_id'];

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if (empty(feature_flag($cid, 'bogo_schemes'))) {
    flash('Bonus Schemes feature is not enabled for your company.', 'danger');
    header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
    exit;
}

$pdo = get_pdo();

// Fetch Products and Categories for Dropdowns
$pStmt = $pdo->prepare('SELECT id, name FROM products WHERE company_id = ? AND is_active = 1 ORDER BY name');
$pStmt->execute([$cid]);
$products = $pStmt->fetchAll(PDO::FETCH_ASSOC);

$cStmt = $pdo->prepare('SELECT id, name FROM categories WHERE company_id = ? AND is_active = 1 ORDER BY name');
$cStmt->execute([$cid]);
$categories = $cStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch Active Schemes
$sStmt = $pdo->prepare("
    SELECT ds.*, 
           p.name AS product_name, 
           c.name AS category_name,
           rp.name AS reward_product_name
    FROM discount_schemes ds
    LEFT JOIN products p ON ds.product_id = p.id AND p.company_id = ds.company_id
    LEFT JOIN categories c ON ds.category_id = c.id AND c.company_id = ds.company_id
    LEFT JOIN products rp ON ds.reward_product_id = rp.id AND rp.company_id = ds.company_id
    WHERE ds.company_id = ? 
    ORDER BY ds.is_active DESC, ds.id DESC
");
$sStmt->execute([$cid]);
$schemes = $sStmt->fetchAll(PDO::FETCH_ASSOC);

$page_title = 'Bonus Schemes';
require_once __DIR__ . '/../../layout/header.php';
require_once __DIR__ . '/../../layout/navbar.php';
require_once __DIR__ . '/../../layout/flash.php';
?>

<div class="container-fluid px-4 py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h3 mb-0 text-dark fw-bold"><i class="bi bi-tags me-2"></i>Bonus Schemes</h1>
        <?php if (user_can('products.edit')): ?>
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addSchemeModal">
            <i class="bi bi-plus-lg"></i> Add Scheme
        </button>
        <?php endif; ?>
    </div>

    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($_SESSION['flash_error']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['flash_error']); ?>
    <?php endif; ?>

    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($_SESSION['flash_success']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['flash_success']); ?>
    <?php endif; ?>

    <div class="card shadow-sm border-0 bg-white">
        <div class="card-header border-secondary">
            <h5 class="mb-0">All Schemes</h5>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-striped align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>Name / Description</th>
                            <th>Scope</th>
                            <th class="text-center">Threshold Qty (Base)</th>
                            <th class="text-center">Reward Qty (Base)</th>
                            <th>Reward Item</th>
                            <th>Valid Dates</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($schemes)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4 text-muted">
                                    <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                                    No bonus schemes found. Click "+ Add Scheme" to create one.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($schemes as $scheme): ?>
                                <tr>
                                    <td class="fw-bold"><?= htmlspecialchars($scheme['scheme_name'] ?? 'BOGO Scheme') ?></td>
                                    <td>
                                        <?php if ($scheme['product_id']): ?>
                                            <span class="badge bg-info text-dark">Product: <?= htmlspecialchars($scheme['product_name']) ?></span>
                                        <?php elseif ($scheme['category_id']): ?>
                                            <span class="badge bg-warning text-dark">Category: <?= htmlspecialchars($scheme['category_name']) ?></span>
                                        <?php else: ?>
                                            <span class="badge bg-secondary">Company-Wide</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center fw-bold"><?= (int)$scheme['threshold_qty'] ?></td>
                                    <td class="text-center fw-bold text-success">+<?= (int)$scheme['reward_bonus_qty'] ?></td>
                                    <td>
                                        <?php if ($scheme['reward_product_id']): ?>
                                            <span class="text-info"><i class="bi bi-box me-1"></i><?= htmlspecialchars($scheme['reward_product_name']) ?></span>
                                        <?php else: ?>
                                            <span class="text-muted fst-italic">Same as Ordered</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="small">
                                            Start: <?= $scheme['start_date'] ? date('d-m-Y', strtotime($scheme['start_date'])) : '<span class="text-muted">Always</span>' ?><br>
                                            End: <?= $scheme['end_date'] ? date('d-m-Y', strtotime($scheme['end_date'])) : '<span class="text-muted">Always</span>' ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($scheme['is_active']): ?>
                                            <span class="badge bg-success">Active</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger">Inactive</span>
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
</div>

<!-- Add Scheme Modal -->
<div class="modal fade" id="addSchemeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="POST" action="scheme_save.php">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <div class="modal-content">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title text-light">New Bonus Scheme</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label text-light">Scheme Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label text-light">Scope</label>
                            <select name="scope" id="schemeScope" class="form-select" required onchange="toggleScope()">
                                <option value="product">Specific Product</option>
                                <option value="category">Specific Category</option>
                                <option value="company">Company-Wide (All Products)</option>
                            </select>
                        </div>
                    <div class="col-md-8" id="productScopeContainer">
                        <label class="form-label text-light">Select Product</label>
                        <select name="product_id" class="form-select">
                            <option value="">-- Choose Product --</option>
                            <?php foreach ($products as $p): ?>
                                <option value="<?= e($p['id']) ?>"><?= htmlspecialchars($p['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-8 d-none" id="categoryScopeContainer">
                        <label class="form-label text-light">Select Category</label>
                        <select name="category_id" class="form-select">
                            <option value="">-- Choose Category --</option>
                            <?php foreach ($categories as $c): ?>
                                <option value="<?= e($c['id']) ?>"><?= htmlspecialchars($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label text-light">Threshold Qty (Base UoM)</label>
                            <input type="number" step="1" min="1" name="threshold_qty" class="form-control" required placeholder="e.g. 10">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label text-light">Reward Bonus Qty (Base UoM)</label>
                            <input type="number" step="1" min="1" name="reward_bonus_qty" class="form-control" required placeholder="e.g. 1">
                        </div>
                    </div>

                <div class="mb-3">
                    <label class="form-label text-light">Reward Product (Optional)</label>
                    <select name="reward_product_id" class="form-select">
                        <option value="">-- Same as Ordered Product --</option>
                        <?php foreach ($products as $p): ?>
                            <option value="<?= e($p['id']) ?>"><?= htmlspecialchars($p['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Select a product only if the reward is a DIFFERENT item.</div>
                </div>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label text-light">Start Date (Optional)</label>
                        <input type="date" name="start_date" class="form-control">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label text-light">End Date (Optional)</label>
                        <input type="date" name="end_date" class="form-control">
                    </div>
                </div>
            </div>
            <div class="modal-footer border-secondary">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-bold">Save Scheme</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleScope() {
    const scope = document.getElementById('schemeScope').value;
    const prodWrap = document.getElementById('productScopeContainer');
    const catWrap = document.getElementById('categoryScopeContainer');
    const prodSelect = prodWrap.querySelector('select');
    const catSelect = catWrap.querySelector('select');

    prodWrap.classList.add('d-none');
    catWrap.classList.add('d-none');
    prodSelect.disabled = true; prodSelect.required = false;
    catSelect.disabled = true; catSelect.required = false;

    if (scope === 'product') {
        prodWrap.classList.remove('d-none');
        prodSelect.disabled = false; prodSelect.required = true;
    } else if (scope === 'category') {
        catWrap.classList.remove('d-none');
        catSelect.disabled = false; catSelect.required = true;
    }
}
document.addEventListener('DOMContentLoaded', toggleScope);
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
