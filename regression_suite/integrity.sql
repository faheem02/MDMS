-- MDMS Regression Suite: Financial & Inventory Integrity Checks
-- All violation counts and drift figures must equal 0 / 0.0000.

SELECT 'UNBALANCED_JE' AS check_name, COUNT(*) AS violation_count
FROM (
    SELECT h.id, SUM(l.debit) AS dr, SUM(l.credit) AS cr
    FROM journal_entries h
    LEFT JOIN journal_entry_lines l ON l.journal_entry_id = h.id
    GROUP BY h.id
    HAVING ABS(COALESCE(SUM(l.debit), 0) - COALESCE(SUM(l.credit), 0)) > 0.001
) t;

SELECT 'COMPANY_GL_IMBALANCE' AS check_name, COUNT(*) AS violation_count
FROM (
    SELECT company_id, SUM(debit) AS dr, SUM(credit) AS cr
    FROM journal_entry_lines
    GROUP BY company_id
    HAVING ABS(SUM(debit) - SUM(credit)) > 0.001
) t;

SELECT 'CUSTOMER_AR_DRIFT' AS check_name, COUNT(*) AS violation_count,
       COALESCE(MAX(ABS(c.balance - COALESCE(gl.net_dr, 0))), 0) AS max_drift
FROM customers c
LEFT JOIN (
    SELECT l.company_id, l.entity_id, ROUND(SUM(l.debit - l.credit), 2) AS net_dr
    FROM journal_entry_lines l
    JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id AND a.account_code = '1200'
    WHERE l.entity_type = 'customer'
    GROUP BY l.company_id, l.entity_id
) gl ON gl.company_id = c.company_id AND gl.entity_id = c.id
WHERE ABS(ROUND(c.balance, 2) - COALESCE(gl.net_dr, 0)) > 0.005;

SELECT 'SUPPLIER_AP_DRIFT' AS check_name, COUNT(*) AS violation_count,
       COALESCE(MAX(ABS(s.balance - COALESCE(gl.net_cr, 0))), 0) AS max_drift
FROM suppliers s
LEFT JOIN (
    SELECT l.company_id, l.entity_id, ROUND(SUM(l.credit - l.debit), 2) AS net_cr
    FROM journal_entry_lines l
    JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id AND a.account_code = '2000'
    WHERE l.entity_type = 'supplier'
    GROUP BY l.company_id, l.entity_id
) gl ON gl.company_id = s.company_id AND gl.entity_id = s.id
WHERE ABS(ROUND(s.balance, 2) - COALESCE(gl.net_cr, 0)) > 0.005;

SELECT 'CONTROL_1200_TIEOUT' AS check_name, c_tot.company_id, c_tot.cust_sum,
       COALESCE(g_tot.gl_1200, 0) AS gl_1200,
       ROUND(c_tot.cust_sum - COALESCE(g_tot.gl_1200, 0), 4) AS drift
FROM (SELECT company_id, ROUND(SUM(balance), 2) AS cust_sum FROM customers GROUP BY company_id) c_tot
LEFT JOIN (
    SELECT l.company_id, ROUND(SUM(l.debit - l.credit), 2) AS gl_1200
    FROM journal_entry_lines l
    JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id AND a.account_code = '1200'
    GROUP BY l.company_id
) g_tot ON g_tot.company_id = c_tot.company_id;

SELECT 'CONTROL_2000_TIEOUT' AS check_name, s_tot.company_id, s_tot.supp_sum,
       COALESCE(g_tot.gl_2000, 0) AS gl_2000,
       ROUND(s_tot.supp_sum - COALESCE(g_tot.gl_2000, 0), 4) AS drift
FROM (SELECT company_id, ROUND(SUM(balance), 2) AS supp_sum FROM suppliers GROUP BY company_id) s_tot
LEFT JOIN (
    SELECT l.company_id, ROUND(SUM(l.credit - l.debit), 2) AS gl_2000
    FROM journal_entry_lines l
    JOIN chart_of_accounts a ON a.id = l.account_id AND a.company_id = l.company_id AND a.account_code = '2000'
    GROUP BY l.company_id
) g_tot ON g_tot.company_id = s_tot.company_id;

SELECT 'STOCK_LEDGER_DRIFT' AS check_name, COUNT(*) AS violation_count
FROM stock_levels sl
LEFT JOIN (
    SELECT company_id, product_id, warehouse_id, SUM(qty_in - qty_out) AS ledger_qty
    FROM stock_ledger
    GROUP BY company_id, product_id, warehouse_id
) lg ON lg.company_id = sl.company_id AND lg.product_id = sl.product_id AND lg.warehouse_id = sl.warehouse_id
WHERE ABS(sl.qty_on_hand - COALESCE(lg.ledger_qty, 0)) > 0.001
UNION ALL SELECT 'gl1300_vs_stock_value', COUNT(*) FROM companies c LEFT JOIN (SELECT l.company_id, SUM(l.debit-l.credit) g FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE a.account_code='1300' GROUP BY 1) gl ON gl.company_id=c.id LEFT JOIN (SELECT company_id, SUM(ROUND((qty_in-qty_out)*COALESCE(unit_cost,0),4)) v FROM stock_ledger GROUP BY 1) sv ON sv.company_id=c.id WHERE ABS(COALESCE(gl.g,0)-COALESCE(sv.v,0))>0.0001   -- v13 T1-07: 4-dp ledger value, 0.0001 tolerance
UNION ALL SELECT 'po_returned_gt_received', COUNT(*) FROM purchase_order_items WHERE returned_qty > received_qty + 0.0001
UNION ALL SELECT 'qp_returned_gt_purchased', COUNT(*) FROM quick_purchase_items WHERE returned_qty > base_qty + 0.0001
UNION ALL SELECT 'stock_ledger_null_cost', COUNT(*) FROM stock_ledger WHERE unit_cost IS NULL;

-- v13: extended invariants (one row per check, 0 = pass)
SELECT 'unbalanced_je' chk, COUNT(*) n FROM (SELECT j.id FROM journal_entries j JOIN journal_entry_lines l ON l.journal_entry_id=j.id GROUP BY j.id HAVING ABS(SUM(l.debit)-SUM(l.credit))>0.001) x
UNION ALL SELECT 'customer_cache_drift', COUNT(*) FROM customers c LEFT JOIN (SELECT company_id,entity_id,SUM(debit-credit) b FROM journal_entry_lines WHERE entity_type='customer' GROUP BY 1,2) g ON g.company_id=c.company_id AND g.entity_id=c.id WHERE ABS(c.balance-COALESCE(g.b,0))>0.005
UNION ALL SELECT 'supplier_cache_drift', COUNT(*) FROM suppliers s LEFT JOIN (SELECT company_id,entity_id,SUM(credit-debit) b FROM journal_entry_lines WHERE entity_type='supplier' GROUP BY 1,2) g ON g.company_id=s.company_id AND g.entity_id=s.id WHERE ABS(s.balance-COALESCE(g.b,0))>0.005
UNION ALL SELECT 'ar_ap_without_entity', COUNT(*) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE a.account_code IN ('1200','2000') AND l.entity_type='none'
UNION ALL SELECT 'blank_stock_type', COUNT(*) FROM stock_ledger WHERE type=''
UNION ALL SELECT 'cross_tenant_je_account', COUNT(*) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE a.company_id<>l.company_id
UNION ALL SELECT 'invoice_balance_mismatch', COUNT(*) FROM invoices WHERE status<>'void' AND ABS(total_amount-wht_amount-amount_paid-credited_amount-balance_due)>0.011
UNION ALL SELECT 'invoice_paid_vs_payments', COUNT(*) FROM invoices i LEFT JOIN (SELECT invoice_id, SUM(amount) s FROM payments WHERE invoice_id IS NOT NULL AND status = 'active' GROUP BY 1) p ON p.invoice_id=i.id WHERE i.status<>'void' AND i.id>53 AND ABS(i.amount_paid-COALESCE(p.s,0))>0.011
UNION ALL SELECT 'ar_customer_null_id', COUNT(*) FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE a.account_code='1200' AND l.entity_type='customer' AND l.entity_id IS NULL
UNION ALL SELECT 'stock_levels_vs_ledger', COUNT(*) FROM stock_levels sl LEFT JOIN (SELECT product_id,warehouse_id,SUM(qty_in-qty_out) q FROM stock_ledger GROUP BY 1,2) x ON x.product_id=sl.product_id AND x.warehouse_id=sl.warehouse_id WHERE ABS(sl.qty_on_hand-COALESCE(x.q,0))>0.0001
UNION ALL SELECT 'returned_gt_sold', COUNT(*) FROM invoice_items WHERE returned_qty > qty + 0.0001
UNION ALL SELECT 'returned_qty_drift', COUNT(*) FROM invoice_items ii LEFT JOIN (SELECT sri.invoice_item_id, SUM(sri.qty) q FROM sales_return_items sri JOIN sales_returns sr ON sr.id = sri.sales_return_id AND sr.status IN ('draft','posted') GROUP BY 1) x ON x.invoice_item_id=ii.id WHERE ABS(ii.returned_qty-COALESCE(x.q,0))>0.0001
UNION ALL SELECT 'void_not_cancelled', COUNT(*) FROM invoices WHERE status='void' AND delivery_status<>'cancelled'
UNION ALL SELECT 'void_on_open_manifest', COUNT(*) FROM manifest_items mi JOIN invoices i ON i.id=mi.invoice_id JOIN manifests m ON m.id=mi.manifest_id WHERE i.status='void' AND m.status IN ('draft','out_for_delivery')
UNION ALL SELECT 'bs_unbalanced_companies', COUNT(*) FROM (SELECT l.company_id FROM journal_entry_lines l GROUP BY l.company_id HAVING ABS(SUM(l.debit)-SUM(l.credit))>0.01) z
UNION ALL SELECT 'po_received_gt_ordered', COUNT(*) FROM purchase_order_items WHERE received_qty > base_qty + 0.0001
UNION ALL SELECT 'gl1300_vs_stock_value', COUNT(*) FROM companies c LEFT JOIN (SELECT l.company_id, SUM(l.debit-l.credit) g FROM journal_entry_lines l JOIN chart_of_accounts a ON a.id=l.account_id WHERE a.account_code='1300' GROUP BY 1) gl ON gl.company_id=c.id LEFT JOIN (SELECT company_id, SUM(ROUND((qty_in-qty_out)*COALESCE(unit_cost,0),4)) v FROM stock_ledger GROUP BY 1) sv ON sv.company_id=c.id WHERE ABS(COALESCE(gl.g,0)-COALESCE(sv.v,0))>0.0001   -- v13 T1-07: 4-dp ledger value, 0.0001 tolerance
UNION ALL SELECT 'po_returned_gt_received', COUNT(*) FROM purchase_order_items WHERE returned_qty > received_qty + 0.0001
UNION ALL SELECT 'qp_returned_gt_purchased', COUNT(*) FROM quick_purchase_items WHERE returned_qty > base_qty + 0.0001
UNION ALL SELECT 'stock_ledger_null_cost', COUNT(*) FROM stock_ledger WHERE unit_cost IS NULL;
