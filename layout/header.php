<?php
/**
 * layout/header.php — Opens the HTML document and app-layout shell.
 * Expects $page_title to be set before including.
 */
$page_title = $page_title ?? APP_NAME;
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/functions.php'; // ensures flash/user_can available
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php if (!empty($_SESSION['company_id']) && function_exists('wht_js_helper') && function_exists('get_pdo')) { echo wht_js_helper(company_wht_base(get_pdo(), (int)$_SESSION['company_id']), wht_enabled((int)$_SESSION['company_id'])); } ?>
    <meta name="csrf-token" content="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <meta name="description" content="<?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?> — Multi-tenant Distribution Management System">
    <title><?= htmlspecialchars($page_title, ENT_QUOTES, 'UTF-8') ?> | <?= APP_NAME ?></title>
    <!-- v8 zero-flash boot: theme + sidebar state applied BEFORE any stylesheet paints -->
    <script>
    (function () {
        var d = document.documentElement, t = null, c = null;
        try {
            t = localStorage.getItem('mdms_theme') || localStorage.getItem('mdms-theme');          /* legacy key migrated */
            c = localStorage.getItem('mdms_sidebar_collapsed');
            if (c === null && localStorage.getItem('mdms-sidebar-collapsed') === '1') c = '1';
        } catch (e) {}
        if (t !== 'dark') t = 'light';
        d.setAttribute('data-theme', t);
        d.setAttribute('data-bs-theme', t);
        if (c === '1' || c === 'true') d.classList.add('sidebar-collapsed');
    })();
    </script>
    <link rel="icon" type="image/svg+xml" href="<?= BASE_URL ?>/assets/img/logo.svg">
    <link rel="alternate icon" type="image/png" href="<?= BASE_URL ?>/assets/img/logo.png">
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=8">
    <script>
    // Fix SEC-12: HTML escaper for any string interpolated into markup
    window.mdmsEsc = function (v) { return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); };
    // Fix SEC-11: attach the CSRF token to every non-GET fetch()/XHR request
    (function () {
        var m = document.querySelector('meta[name="csrf-token"]');
        var tok = m ? m.getAttribute('content') : '';
        if (window.fetch) {
            var of = window.fetch;
            window.fetch = function (input, init) {
                init = init || {};
                var method = (init.method || (input && input.method) || 'GET').toUpperCase();
                if (method !== 'GET' && method !== 'HEAD') {
                    var h = new Headers(init.headers || (input && input.headers) || {});
                    if (!h.has('X-CSRF-Token')) h.set('X-CSRF-Token', tok);
                    init.headers = h;
                }
                return of.call(this, input, init);
            };
        }
        var oo = XMLHttpRequest.prototype.open, os = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.open = function (method) { this._mdmsMethod = String(method || 'GET').toUpperCase(); return oo.apply(this, arguments); };
        XMLHttpRequest.prototype.send = function () { if (this._mdmsMethod && this._mdmsMethod !== 'GET' && this._mdmsMethod !== 'HEAD') { try { this.setRequestHeader('X-CSRF-Token', tok); } catch (e) {} } return os.apply(this, arguments); };
    })();
    // v8: null-safe helpers for line-grid calculators — a hidden (flag-off) tax or
    // discount input simply reads as 0 and ignores writes, instead of throwing on null.
    window.mdmsNum = function (row, sel) { var el = row ? row.querySelector(sel) : null; var v = el ? parseFloat(el.value) : 0; return isFinite(v) ? v : 0; };
    window.mdmsSet = function (row, sel, val) { var el = row ? row.querySelector(sel) : null; if (el) el.value = val; };
    </script>
</head>
<body class="app-body">
<div id="app-layout">
<div id="sidebarBackdrop" class="sidebar-backdrop d-lg-none" aria-hidden="true"></div>