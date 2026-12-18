<?php
declare(strict_types=1);

/**
 * includes/share_helpers.php — v12 SAL-06: signed, read-only public links (WhatsApp sharing)
 * share_url('invoice', 12, 1) → .../public/share.php?type=invoice&id=12&cid=1&sig=<hmac-sha256>
 * The secret comes from env MDMS_SHARE_SECRET, else config/share_secret.php (auto-generated once,
 * outside version control; config/ is web-denied by .htaccess).
 */
function share_secret(): string
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }
    $env = getenv('MDMS_SHARE_SECRET');
    if (is_string($env) && strlen($env) >= 32) {
        return $secret = $env;
    }
    $file = dirname(__DIR__) . '/config/share_secret.php';
    if (is_file($file)) {
        $v = include $file;
        if (is_string($v) && strlen($v) >= 32) {
            return $secret = $v;
        }
    }
    $v = bin2hex(random_bytes(32));
    @file_put_contents($file, "<?php\n// Auto-generated HMAC key for public share links. Keep private; changing it revokes all shared links.\nreturn '" . $v . "';\n", LOCK_EX);
    return $secret = $v;
}

function share_sig(string $type, int $id, int $cid): string
{
    return hash_hmac('sha256', $type . '|' . $id . '|' . $cid, share_secret());
}

function share_verify(string $type, int $id, int $cid, string $sig): bool
{
    return $id > 0 && $cid > 0 && $sig !== '' && hash_equals(share_sig($type, $id, $cid), $sig);
}

function share_url(string $type, int $id, int $cid): string
{
    $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
    return $base . '/public/share.php?' . http_build_query(['type' => $type, 'id' => $id, 'cid' => $cid, 'sig' => share_sig($type, $id, $cid)]);
}

/** Pakistani-friendly phone normalisation for wa.me (digits only; 03xx… → 923xx…). */
function wa_phone(?string $phone): string
{
    $d = preg_replace('/\D+/', '', (string)$phone);
    if ($d === '') {
        return '';
    }
    if (str_starts_with($d, '00')) {
        $d = substr($d, 2);
    } elseif (str_starts_with($d, '0')) {
        $d = '92' . substr($d, 1);
    }
    return $d;
}

/** v14 T1-U3: a usable Pakistani mobile number in international form (92 + 3xx + 7 digits = 12 digits). */
function wa_valid(string $normalized): bool
{
    return (bool)preg_match('/^923\d{9}$/', $normalized);
}

function wa_link(?string $phone, string $text): string
{
    // v14 T1-U3: never build a link to an invalid number — without a valid PK mobile WhatsApp opens its contact picker
    $n = wa_phone($phone);
    return 'https://wa.me/' . (wa_valid($n) ? $n : '') . '?text=' . rawurlencode($text);
}
