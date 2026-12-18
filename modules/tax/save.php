<?php
/**
 * modules/tax/save.php — POST handler for tax_profiles CRUD
 */
declare(strict_types=1);
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/session.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth_guard.php';
require_once __DIR__ . '/../../includes/module_gate.php';
require_once __DIR__ . '/../../includes/permission_gate.php';
require_login(); require_module('products'); require_module('tax_discount'); /* v13 T2-05 */ require_permission('tax_profiles.create');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php'); exit;
}

$pdo    = get_pdo();
$cid    = (int) $_SESSION['company_id'];
$action = $_POST['action'] ?? '';

if ($action === 'create' || $action === 'update') {
    $name       = trim($_POST['name'] ?? '');
    $side       = $_POST['side'] === 'purchase' ? 'purchase' : 'sale';
    $gst        = (float) ($_POST['gst_percent'] ?? 0);
    $ft         = (float) ($_POST['further_tax_percent'] ?? 0);
    $wht        = (float) ($_POST['wht_percent'] ?? 0);
    $is_default = !empty($_POST['is_default']) ? 1 : 0;
    $is_active  = !empty($_POST['is_active'])  ? 1 : 0;

    if ($name === '') {
        flash('Profile name is required.', 'danger');
        header('Location: index.php'); exit;
    }

    // Only one default per side per company
    if ($is_default) {
        $pdo->prepare(
            'UPDATE tax_profiles SET is_default = 0 WHERE company_id = ? AND side = ?'
        )->execute([$cid, $side]);
    }

    if ($action === 'create') {
        $pdo->prepare(
            'INSERT INTO tax_profiles
                (company_id, name, gst_percent, further_tax_percent, wht_percent, side, is_default, is_active)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([$cid, $name, $gst, $ft, $wht, $side, $is_default, $is_active]);
        flash('Tax profile created.');
    } else {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare(
            'UPDATE tax_profiles
             SET name=?, gst_percent=?, further_tax_percent=?, wht_percent=?,
                 side=?, is_default=?, is_active=?
             WHERE id=? AND company_id=?'
        )->execute([$name, $gst, $ft, $wht, $side, $is_default, $is_active, $id, $cid]);
        flash('Tax profile updated.');
    }
} elseif ($action === 'delete') {
    $id = (int) ($_POST['id'] ?? 0);
    // Referenced master data is archived, never hard-deleted (REF-02 pattern)
    $__res = delete_or_archive($pdo, 'tax_profiles', (int)($_POST['id'] ?? 0), $cid, [['products','purchase_tax_profile_id'],['products','sale_tax_profile_id'],['purchase_order_items','tax_profile_id']]);
    flash($__res === 'archived' ? 'Tax profile is in use, so it was archived (set inactive) instead of deleted.'
        : ($__res === 'deleted' ? 'Tax profile deleted.' : 'Tax profile not found.'), 'warning');
}

header('Location: index.php'); exit;
