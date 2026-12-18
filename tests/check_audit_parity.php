<?php
/**
 * tests/check_audit_parity.php — v14 FIN-M8 static CI check.
 * Every PHP file that posts to the General Ledger (postJournalEntry / post_opening_balance /
 * post_inventory_valuation / bank_post_opening) must also write an audit_event()
 * (the call sits inside the same transaction). includes/accounting_engine.php is the engine itself and is
 * exempt — its helper functions are always called from audited controllers.
 * Usage: php tests/check_audit_parity.php   → exit 0 when every posting file is audited.
 */
$root = dirname(__DIR__);
$posting = '/\b(postJournalEntry|post_opening_balance|post_inventory_valuation|bank_post_opening)\s*\(/';   // post_sales_return() audits inside returns_engine.php
$bad = []; $checked = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = str_replace('\\', '/', $f->getPathname());
    if (substr($p, -4) !== '.php' || strpos($p, '/regression_suite/') !== false || strpos($p, '/tests/') !== false
        || strpos($p, '/database/') !== false || substr($p, -strlen('includes/accounting_engine.php')) === 'includes/accounting_engine.php') {
        continue;
    }
    $src = preg_replace('#//[^\n]*|/\*.*?\*/#s', '', (string)file_get_contents($p));   // ignore comments
    $src = preg_replace('/\bfunction\s+(postJournalEntry|post_opening_balance|post_inventory_valuation|post_sales_return|bank_post_opening)\s*\(/', '', $src);
    if (!preg_match($posting, $src)) {
        continue;
    }
    $checked++;
    if (!preg_match('/\baudit_event\s*\(/', $src)) {
        $bad[] = substr($p, strlen($root) + 1);
    }
}
echo "Files posting journals: {$checked}\n";
echo 'Unaudited JE callers: ' . count($bad) . "\n";
foreach ($bad as $b) {
    echo "  - {$b}\n";
}
exit($bad ? 1 : 0);
