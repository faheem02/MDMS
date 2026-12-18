<?php
/**
 * session.php
 * Must be required at the very top of every page — before any output.
 * Starts a secure session, enforces CSRF on every POST and sets UTF-8 headers.
 *
 * CSRF (fix SEC-11): a per-session token is generated once. Every POST must
 * carry it in `csrf_token` (form field) or the `X-CSRF-Token` header.
 * All <form method="post"> tags rendered by PHP get the hidden field injected
 * automatically through output buffering, so individual views need no change.
 */

declare(strict_types=1);

if (!function_exists('mdms_session_name')) {
    /**
     * Separate session cookie names for Super-Admin (/admin/*) and Tenant routes
     * so concurrent tabs never overwrite or log each other out (SEC-14 isolation).
     */
    function mdms_session_name(?string $uri = null): string
    {
        $raw  = $uri ?? (string)($_SERVER['REQUEST_URI'] ?? ($_SERVER['SCRIPT_NAME'] ?? ''));
        $path = (string)(parse_url($raw, PHP_URL_PATH) ?: $raw);
        $path = str_replace('\\', '/', $path);

        if (defined('BASE_URL')) {
            $basePath = rtrim((string)(parse_url((string)BASE_URL, PHP_URL_PATH) ?: ''), '/');
            if ($basePath !== '' && str_starts_with(strtolower($path), strtolower($basePath))) {
                $rel = substr($path, strlen($basePath));
                return preg_match('#^/admin(?:/|$)#i', $rel === false ? '' : $rel) === 1
                    ? 'MDMS_ADMIN_SESS'
                    : 'MDMS_TENANT_SESS';
            }
        }

        return preg_match('#(?:^|/)admin(?:/|$)#i', $path) === 1
            ? 'MDMS_ADMIN_SESS'
            : 'MDMS_TENANT_SESS';
    }
}

if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    // Fix SEC-16: secure flag only under HTTPS so http://localhost (XAMPP) keeps working
    $__https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name(mdms_session_name());
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $__https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['csrf_token'];
    }

    function verify_csrf(?string $token): bool
    {
        return is_string($token) && $token !== ''
            && !empty($_SESSION['csrf_token'])
            && hash_equals((string)$_SESSION['csrf_token'], $token);
    }

    function csrf_field(): string
    {
        return '<input type="hidden" name="csrf_token" value="'
            . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
    }
}

if (!function_exists('e')) {
    /** Fix SEC-12: HTML-escape any scalar for output. */
    function e($value): string
    {
        if (is_bool($value)) {
            $value = $value ? '1' : '';
        }
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

if (PHP_SAPI !== 'cli') {
    csrf_token();

    // Reject any POST without a valid token (fix SEC-11)
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $__tok = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!verify_csrf(is_string($__tok) ? $__tok : '')) {
            http_response_code(419);
            header('Content-Type: text/html; charset=utf-8');
            exit('Your security token has expired or is invalid. Please go back, reload the page and try again.');
        }
    }

    // Auto-inject the token into every POST form rendered by this request
    if (!defined('MDMS_CSRF_OB')) {
        define('MDMS_CSRF_OB', true);
        ob_start(static function (string $html): string {
            if (stripos($html, '<form') === false) {
                return $html;
            }
            $field = csrf_field();
            return (string)preg_replace_callback(
                '/<form\b[^>]*\bmethod\s*=\s*["\']?post["\']?[^>]*>/i',
                static fn(array $m): string => $m[0] . $field,
                $html
            );
        });
    }

    header('Content-Type: text/html; charset=utf-8');
}
