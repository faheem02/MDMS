<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products'); require_module('tax_discount'); /* v13 T2-05 */ require_permission('tax_profiles.create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit; }

$pdo    = get_pdo();
$cid    = (int) $_SESSION['company_id'];
$action = $_POST['action'] ?? '';

if ($action === 'create' || $action === 'update') {
    $name  = trim($_POST['name'] ?? '');
    $side  = $_POST['side'] === 'purchase' ? 'purchase' : 'sale';
    $std   = (float) ($_POST['standard_discount_percent'] ?? 0);
    $ext   = (float) ($_POST['extra_discount_percent']    ?? 0);
    $isDef = !empty($_POST['is_default']) ? 1 : 0;
    $isAct = !empty($_POST['is_active'])  ? 1 : 0;

    if ($name === '') { flash('Profile name required.', 'danger'); header('Location: index.php'); exit; }

    if ($isDef) {
        $pdo->prepare('UPDATE discount_profiles SET is_default=0 WHERE company_id=? AND side=?')->execute([$cid, $side]);
    }

    if ($action === 'create') {
        $pdo->prepare(
            'INSERT INTO discount_profiles (company_id,name,side,standard_discount_percent,extra_discount_percent,is_default,is_active)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([$cid,$name,$side,$std,$ext,$isDef,$isAct]);
        flash('Discount profile created.');
    } else {
        $id = (int)($_POST['id']??0);
        $pdo->prepare(
            'UPDATE discount_profiles SET name=?,side=?,standard_discount_percent=?,extra_discount_percent=?,is_default=?,is_active=?
             WHERE id=? AND company_id=?'
        )->execute([$name,$side,$std,$ext,$isDef,$isAct,$id,$cid]);
        flash('Discount profile updated.');
    }
} elseif ($action === 'delete') {
    // Referenced master data is archived, never hard-deleted (REF-02 pattern)
    $__res = delete_or_archive($pdo, 'discount_profiles', (int)($_POST['id'] ?? 0), $cid, [['products','purchase_discount_profile_id'],['products','sale_discount_profile_id'],['purchase_order_items','discount_profile_id']]);
    flash($__res === 'archived' ? 'Discount profile is in use, so it was archived (set inactive) instead of deleted.'
        : ($__res === 'deleted' ? 'Discount profile deleted.' : 'Discount profile not found.'), 'warning');
}
header('Location: index.php'); exit;
