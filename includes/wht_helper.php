<?php
/**
 * includes/wht_helper.php — v13.6 Stage A (P3-7 / N-2): ONE withholding-tax engine.
 *
 * companies.wht_base decides the WHT base for every NEW or EDITED draft document:
 *   'gross' (default, FBR 236G / 236H / 153) = (net + GST + further tax) × wht%
 *   'net'                                    =  net × wht%
 * Posted invoices, GRNs and returns keep the WHT they were saved with (returns / GRNs
 * pro-rate the stored figure) — changing the setting is never retroactive.
 * The identical JS formula is emitted by wht_js_helper() into <head> so previews match to the paisa.
 */
declare(strict_types=1);

if (!function_exists('company_wht_base')) {
    function company_wht_base(PDO $pdo, int $company_id): string
    {
        static $memo = [];
        if (isset($memo[$company_id])) {
            return $memo[$company_id];
        }
        $base = 'gross';
        try {
            $st = $pdo->prepare('SELECT wht_base FROM companies WHERE id = ? LIMIT 1');
            $st->execute([$company_id]);
            $v = (string)$st->fetchColumn();
            if ($v === 'net' || $v === 'gross') {
                $base = $v;
            }
        } catch (Throwable $e) {
            $base = 'gross';   // pre-v19 schema: column absent → FBR default
        }
        return $memo[$company_id] = $base;
    }
}

if (!function_exists('calculate_wht_amount')) {
    /** Unrounded WHT for one line; callers keep their existing rounding convention. */
    function calculate_wht_amount(float $net, float $gst, float $further_tax, float $wht_pct, string $base): float
    {
        if ($wht_pct <= 0) {
            return 0.0;
        }
        $basis = ($base === 'net') ? $net : ($net + $gst + $further_tax);
        return $basis * $wht_pct / 100;
    }
}

if (!function_exists('wht_enabled')) {
    /**
     * v13.6: WHT is deducted only when the wht_deduction feature is ON. tax_columns_ui alone (GST / further tax)
     * never brings WHT with it — every writer zeroes the WHT % when this is false, and the JS twin returns 0.
     */
    function wht_enabled(int $cid): bool
    {
        return !empty(feature_flag($cid, 'wht_deduction'));
    }
}

if (!function_exists('wht_js_helper')) {
    /** <script> defining window.mdmsWht(net, gst, ft, pct) — same formula and same gate as the PHP writers. */
    function wht_js_helper(string $base, bool $on = true): string
    {
        $b = $base === 'net' ? 'net' : 'gross';
        return '<script>window.MDMS_WHT_BASE=' . json_encode($b) . ';window.MDMS_WHT_ON=' . ($on ? 'true' : 'false') . ';'
            . 'window.mdmsWht=function(net,gst,ft,pct,base){net=+net||0;gst=+gst||0;ft=+ft||0;pct=+pct||0;'
            . 'if(!window.MDMS_WHT_ON||pct<=0)return 0;base=base||window.MDMS_WHT_BASE;return (base==="net"?net:(net+gst+ft))*pct/100;};</script>';
    }
}
