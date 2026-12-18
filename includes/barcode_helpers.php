<?php
declare(strict_types=1);

/**
 * includes/barcode_helpers.php — v12: collision-free numeric product barcodes (EAN-13 shape).
 * Prefix '2' = in-store / restricted-circulation range, so codes never clash with GS1 retail barcodes.
 * Layout: 2 + company(3) + random(8) + EAN check digit = 13 digits. Rendered as Code 128 on labels.
 */
function ean13_check_digit(string $twelve): int
{
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int)$twelve[$i] * ($i % 2 === 0 ? 1 : 3);
    }
    return (10 - ($sum % 10)) % 10;
}

function barcode_in_use(PDO $pdo, int $cid, string $code, int $except_product = 0): bool
{
    $st = $pdo->prepare('SELECT 1 FROM products WHERE company_id = ? AND barcode = ? AND id <> ? LIMIT 1');
    $st->execute([$cid, $code, $except_product]);
    return (bool)$st->fetchColumn();
}

function generate_barcode(PDO $pdo, int $cid): string
{
    for ($try = 0; $try < 50; $try++) {
        $twelve = '2' . str_pad((string)($cid % 1000), 3, '0', STR_PAD_LEFT) . str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $code = $twelve . ean13_check_digit($twelve);
        if (!barcode_in_use($pdo, $cid, $code)) {
            return $code;
        }
    }
    throw new RuntimeException('Could not generate a unique barcode — try again.');
}

/** Validate a user-entered / scanned barcode: printable ASCII for Code 128, max 64 chars. */
function normalise_barcode(?string $raw): ?string
{
    $b = trim((string)$raw);
    if ($b === '') {
        return null;
    }
    if (strlen($b) > 64 || !preg_match('/^[\x20-\x7E]+$/', $b)) {
        throw new RuntimeException('Barcode must be 1–64 printable characters (letters, digits, symbols).');
    }
    return $b;
}
