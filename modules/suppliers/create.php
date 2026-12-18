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
require_permission('suppliers.create');

// Normally handled by a modal. This is a standalone fallback.
$page_title = 'Create Supplier';
?>
<?php require_once __DIR__ . '/../../layout/header.php'; ?>
<?php require_once __DIR__ . '/../../layout/navbar.php'; ?>
<?php require_once __DIR__ . '/../../layout/flash.php'; ?>
<div class="d-flex justify-content-between align-items-center mb-4">
    <h2><?= e($page_title) ?></h2>
    <a href="index.php" class="btn btn-secondary">Back</a>
</div>
<form method="POST" action="save.php">
    <input type="hidden" name="action" value="create">
    <div class="mb-3">
        <label>Name</label>
        <input type="text" name="name" class="form-control" required>
    </div>
    <div class="mb-3">
        <label>Opening Balance</label>
        <input type="number" step="0.01" name="opening_balance" class="form-control" value="0.00">
    </div>
    <button type="submit" class="btn btn-primary">Save</button>
</form>
<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
