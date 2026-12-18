<?php
/**
 * layout/auth_head.php — v8 shared <head> assets for the standalone auth pages
 * (tenant login, super-admin login, onboarding). Same zero-flash theme boot as header.php.
 */
?>
    <script>
    (function () {
        var t = null;
        try { t = localStorage.getItem('mdms_theme') || localStorage.getItem('mdms-theme'); } catch (e) {}
        if (t !== 'dark') t = 'light';
        document.documentElement.setAttribute('data-theme', t);
        document.documentElement.setAttribute('data-bs-theme', t);
    })();
    </script>
    <link rel="icon" type="image/svg+xml" href="<?= BASE_URL ?>/assets/img/logo.svg">
    <link rel="alternate icon" type="image/png" href="<?= BASE_URL ?>/assets/img/logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=8">
