<?php
/**
 * module_gate.php
 * Provides require_module($key).
 *
 * Reads from the SESSION CONTRACT defined in auth_guard.php:
 *   $_SESSION['active_modules'] — flat array of module_key strings active
 *                                  for the session company (from company_modules table).
 *
 * DESIGN DECISION: No is_owner bypass here.
 * Module access is determined SOLELY by what is in company_modules for the
 * company — regardless of the user's role. If an owner's company has not
 * activated a module, the owner is blocked too.
 *
 * The is_owner bypass lives exclusively in permission_gate.php, because
 * create_owner_role() already grants every permission. That is sufficient
 * for full owner access within the modules the company actually has active.
 */

declare(strict_types=1);

/**
 * Check whether the current company has a given module activated.
 * Checks ONLY $_SESSION['active_modules'] — no role/owner special-casing.
 *
 * @param  string $key  Module key, e.g. 'procurement'
 * @return bool
 */
function module_active(string $key): bool
{
    $active = $_SESSION['active_modules'] ?? [];
    return in_array($key, $active, true);
}

/**
 * Terminate the request with HTTP 403 if the company's subscription
 * does not include the requested module.
 *
 * Usage: require_module('procurement');
 *
 * @param  string $key  Module key, e.g. 'procurement'
 */
function require_module(string $key): void
{
    if (!module_active($key)) {
        http_response_code(403);
        $page403 = __DIR__ . '/../layout/403.php';
        if (file_exists($page403)) {
            require $page403;
        } else {
            echo '<h1>403 — Module Not Available</h1>';
            echo '<p>Your current subscription plan does not include the <strong>'
                . htmlspecialchars($key, ENT_QUOTES, 'UTF-8')
                . '</strong> module. Please upgrade to access this feature.</p>';
        }
        exit;
    }
}
