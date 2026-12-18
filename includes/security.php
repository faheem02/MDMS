<?php
/**
 * includes/security.php — login throttling helpers (fix SEC-16).
 *
 * NOTE: password storage/comparison is intentionally left as plaintext
 * (SEC-02 excluded by directive). These helpers only count failed attempts.
 *
 * Backed by the `login_attempts` table (database/remediation_v7.sql). If the
 * table has not been created yet the helpers fail open so login keeps working.
 */
declare(strict_types=1);

const MDMS_LOGIN_MAX_ATTEMPTS = 5;
const MDMS_LOGIN_WINDOW_MIN   = 15;

function mdms_login_blocked(PDO $pdo, string $scope, string $email): bool
{
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        $st = $pdo->prepare(
            'SELECT SUM(email = ?) AS by_email, SUM(ip_address = ?) AS by_ip
             FROM login_attempts
             WHERE scope = ? AND attempted_at > (NOW() - INTERVAL ' . MDMS_LOGIN_WINDOW_MIN . ' MINUTE)'
        );
        $st->execute([$email, $ip, $scope]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return (int)($r['by_email'] ?? 0) >= MDMS_LOGIN_MAX_ATTEMPTS
            || (int)($r['by_ip'] ?? 0) >= MDMS_LOGIN_MAX_ATTEMPTS * 4;
    } catch (Throwable $e) {
        error_log('login throttle unavailable: ' . $e->getMessage());
        return false;
    }
}

function mdms_login_failed(PDO $pdo, string $scope, string $email): void
{
    try {
        $pdo->prepare('INSERT INTO login_attempts (scope, email, ip_address, attempted_at) VALUES (?, ?, ?, NOW())')
            ->execute([$scope, $email, $_SERVER['REMOTE_ADDR'] ?? 'cli']);
    } catch (Throwable $e) {
        error_log('login throttle unavailable: ' . $e->getMessage());
    }
}

function mdms_login_succeeded(PDO $pdo, string $scope, string $email): void
{
    try {
        $pdo->prepare('DELETE FROM login_attempts WHERE scope = ? AND email = ?')->execute([$scope, $email]);
    } catch (Throwable $e) {
        error_log('login throttle unavailable: ' . $e->getMessage());
    }
}

// ── v12 ON-01/ON-02: self-signup throttling (max 5 attempts per IP per hour) ──
const MDMS_SIGNUP_MAX_PER_HOUR = 5;

/** True when this IP already made MDMS_SIGNUP_MAX_PER_HOUR signup attempts in the last hour. */
function mdms_signup_blocked(PDO $pdo, string $ip): bool
{
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM signup_attempts WHERE ip_address = ? AND created_at > (NOW() - INTERVAL 1 HOUR)');
        $st->execute([$ip]);
        return (int)$st->fetchColumn() >= MDMS_SIGNUP_MAX_PER_HOUR;
    } catch (Throwable $e) {
        return false; // table missing (pre-v12): fail open
    }
}

function mdms_signup_record(PDO $pdo, string $ip, string $email, bool $ok): void
{
    try {
        $pdo->prepare('INSERT INTO signup_attempts (ip_address, email, succeeded) VALUES (?, ?, ?)')
            ->execute([$ip, mb_substr($email, 0, 190), $ok ? 1 : 0]);
    } catch (Throwable $e) {
        // best effort
    }
}
