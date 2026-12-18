<?php
/**
 * tests/check_flags.php — v10 0.1 phantom-flag guard (CLI).
 * Scans every feature_flag()/feature_value() call and every access_map 'flags' => [...]
 * and fails (exit 1) when a referenced key is not registered in feature_flags.
 * Usage: php tests/check_flags.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';

$root = dirname(__DIR__);
$known = array_flip(get_pdo()->query('SELECT feature_key FROM feature_flags')->fetchAll(PDO::FETCH_COLUMN));
$refs = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR)) {
        continue;
    }
    $src = file_get_contents($file->getPathname());
    $rel = substr($file->getPathname(), strlen($root) + 1);
    if (preg_match_all('/feature_(?:flag|value)\s*\(\s*[^,]+,\s*[\'"]([a-z0-9_]+)[\'"]/i', $src, $m)) {
        foreach ($m[1] as $k) { $refs[$k][] = $rel; }
    }
    if (preg_match_all("/'flags(?:_any)?'\s*=>\s*\[([^\]]*)\]/", $src, $m)) {
        foreach ($m[1] as $list) {
            preg_match_all("/'([a-z0-9_]+)'/", $list, $k2);
            foreach ($k2[1] as $k) { $refs[$k][] = $rel; }
        }
    }
}
$bad = array_diff_key($refs, $known);
$dead = array_diff_key($known, $refs);   // v13.7: registered but referenced nowhere = dead / unbuilt flag
// v13.7 B0: every requires_flag must name a real flag, and never itself (no self-dependency)
$reqRows = get_pdo()->query('SELECT feature_key, requires_flag FROM feature_flags WHERE requires_flag IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
$badReq = array_filter($reqRows, fn($parent, $child) => !isset($known[$parent]) || $parent === $child, ARRAY_FILTER_USE_BOTH);
printf("Flag references: %d distinct keys, registered: %d (%d/%d)\n", count($refs), count($known), count($refs) - count($bad), count($known));
foreach ($bad as $k => $files) {
    printf("  UNKNOWN %-28s %s\n", $k, implode(', ', array_unique($files)));
}
foreach (array_keys($dead) as $k) {
    printf("  DEAD    %-28s registered but never referenced\n", $k);
}
foreach ($badReq as $child => $parent) {
    printf("  BADREQ  %-28s requires_flag '%s' is not a registered flag\n", $child, $parent);
}
printf("requires_flag links: %d, invalid: %d\n", count($reqRows), count($badReq));
echo $bad ? "FAIL: " . count($bad) . " phantom flag(s)\n" : "PASS: 0 phantom flags\n";
echo $dead ? "FAIL: " . count($dead) . " dead flag(s)\n" : "PASS: 0 dead flags\n";
echo $badReq ? "FAIL: invalid requires_flag target(s)\n" : "PASS: every requires_flag targets a real flag\n";
exit(($bad || $dead || $badReq) ? 1 : 0);
