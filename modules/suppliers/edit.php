<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('customers_suppliers');
// Fix SEC-09: module + permission gates
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_permission('suppliers.edit');

// Normally handled by a modal. This is a standalone fallback.
$id = (int)($_GET['id'] ?? 0);
$pdo = get_pdo();
$cid = (int)$_SESSION['company_id'];
$stmt = $pdo->prepare('SELECT * FROM suppliers WHERE id=? AND company_id=? AND is_active=1');
$stmt->execute([$id, $cid]);
$supplier = $stmt->fetch();

if (!$supplier) {
    flash('Supplier not found.', 'danger');
    header('Location: index.php');
    exit;
}
$page_title = 'Edit Supplier';
?>
<?php require_once __DIR__ . '/../../layout/header.php'; ?>
<?php require_once __DIR__ . '/../../layout/navbar.php'; ?>
<?php require_once __DIR__ . '/../../layout/flash.php'; ?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h2><?= e($page_title) ?></h2>
    <a href="index.php" class="btn btn-secondary">Back</a>
</div>
<form method="POST" action="save.php">
    <input type="hidden" name="action" value="update">
    <input type="hidden" name="id" value="<?= e($id) ?>">
    <input type="hidden" name="is_active" value="<?= !empty($supplier['is_active']) ? '1' : '0' ?>">
    <div class="mb-3">
        <label>Name</label>
        <input type="text" name="name" class="form-control" value="<?= htmlspecialchars($supplier['name']) ?>" required>
    </div>
    <button type="submit" class="btn btn-primary">Save Changes</button>
</form>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
