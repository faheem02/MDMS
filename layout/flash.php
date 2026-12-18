<?php
/**
 * layout/flash.php
 * Display and consume any pending flash message from the session.
 * Include this immediately after navbar.php on every page.
 */
$_flash = get_flash();
if ($_flash): ?>
<div class="alert alert-<?= htmlspecialchars($_flash['type'], ENT_QUOTES, 'UTF-8') ?> alert-dismissible d-flex align-items-center mb-4" role="alert">
    <?php
    $icons = ['success'=>'check-circle-fill','danger'=>'exclamation-triangle-fill','warning'=>'exclamation-circle-fill','info'=>'info-circle-fill'];
    $icon = $icons[$_flash['type']] ?? 'info-circle-fill';
    ?>
    <i class="bi bi-<?= $icon ?> me-2 flex-shrink-0"></i>
    <div><?= htmlspecialchars($_flash['msg'], ENT_QUOTES, 'UTF-8') ?></div>
    <button type="button" class="btn-close ms-auto" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
