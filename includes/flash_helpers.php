<?php
/**
 * includes/flash_helpers.php
 * Decoupled flash message functions for global use.
 */
declare(strict_types=1);

/**
 * Store a one-time flash message in the session.
 *
 * @param string $msg   The message text.
 * @param string $type  Bootstrap alert type: success|danger|warning|info
 */
function flash(string $msg, string $type = 'success'): void
{
    $_SESSION['_flash'] = ['msg' => $msg, 'type' => $type];
}

/**
 * Retrieve and clear the pending flash message, or return null if none.
 *
 * @return array{msg:string,type:string}|null
 */
function get_flash(): ?array
{
    if (!empty($_SESSION['_flash'])) {
        $f = $_SESSION['_flash'];
        unset($_SESSION['_flash']);
        return $f;
    }
    return null;
}
