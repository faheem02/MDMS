<?php
/**
 * layout/403.php — Shared 403 Access Denied page
 * Used by both permission_gate.php and module_gate.php.
 */
$page_title = '403 — Access Denied';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/navbar.php';
?>
<div class="container py-5 text-center">
    <div class="row justify-content-center">
        <div class="col-md-6">
            <div class="display-1 text-danger mb-3">
                <i class="bi bi-shield-lock-fill"></i>
            </div>
            <h1 class="h2 fw-bold text-danger">403 — Access Denied</h1>
            <p class="text-muted mt-3">
                You don't have permission to access this page, or your subscription plan
                does not include this module.
            </p>
            <a href="<?= BASE_URL ?>/modules/dashboard/index.php"
               class="btn btn-primary mt-3">
                <i class="bi bi-house-door me-1"></i> Back to Dashboard
            </a>
        </div>
    </div>
</div>
<?php require_once __DIR__ . '/footer.php'; ?>
