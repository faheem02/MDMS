<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products'); require_permission('products.create');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }

$pdo = get_pdo(); $cid = (int)$_SESSION['company_id']; $action = $_POST['action']??'';

if ($action === 'create' || $action === 'update') {
    $name     = trim($_POST['name'] ?? '');
    $parent   = !empty($_POST['parent_id']) ? (int)$_POST['parent_id'] : null;
    $desc     = trim($_POST['description'] ?? '');
    $is_active= !empty($_POST['is_active']) ? 1 : 0;
    if ($name === '') { flash('Category name required.','danger'); header('Location: index.php'); exit; }

    if ($action === 'create') {
        $pdo->prepare('INSERT INTO categories (company_id,name,parent_id,description,is_active) VALUES (?,?,?,?,?)')->execute([$cid,$name,$parent,$desc,$is_active]);
        flash('Category created.');
    } else {
        $id=(int)($_POST['id']??0);
        $pdo->prepare('UPDATE categories SET name=?,parent_id=?,description=?,is_active=? WHERE id=? AND company_id=?')->execute([$name,$parent,$desc,$is_active,$id,$cid]);
        flash('Category updated.');
    }
} elseif ($action === 'delete') {
    // Referenced master data is archived, never hard-deleted (REF-02 pattern)
    $__res = delete_or_archive($pdo, 'categories', (int)($_POST['id'] ?? 0), $cid, [['products','category_id'],['categories','parent_id'],['discount_schemes','category_id']]);
    flash($__res === 'archived' ? 'Category is in use, so it was archived (set inactive) instead of deleted.'
        : ($__res === 'deleted' ? 'Category deleted.' : 'Category not found.'), 'warning');
}
header('Location: index.php'); exit;
