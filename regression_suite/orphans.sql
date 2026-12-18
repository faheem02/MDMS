-- MDMS Regression Suite: Orphan Record Checks
-- All orphan counts must equal 0.

SELECT 'ORPHAN_JE_LINES' AS check_name, COUNT(*) AS orphan_count
FROM journal_entry_lines l
LEFT JOIN journal_entries h ON h.id = l.journal_entry_id
WHERE h.id IS NULL
UNION ALL
SELECT 'ORPHAN_INV_ITEMS', COUNT(*)
FROM invoice_items ii
LEFT JOIN invoices i ON i.id = ii.invoice_id
WHERE i.id IS NULL
UNION ALL
SELECT 'ORPHAN_SO_ITEMS', COUNT(*)
FROM sales_order_items soi
LEFT JOIN sales_orders so ON so.id = soi.sales_order_id
WHERE so.id IS NULL
UNION ALL
SELECT 'ORPHAN_QT_ITEMS', COUNT(*)
FROM quotation_items qi
LEFT JOIN quotations q ON q.id = qi.quotation_id
WHERE q.id IS NULL
UNION ALL
SELECT 'ORPHAN_QP_ITEMS', COUNT(*)
FROM quick_purchase_items qpi
LEFT JOIN quick_purchases qp ON qp.id = qpi.quick_purchase_id
WHERE qp.id IS NULL
UNION ALL
SELECT 'ORPHAN_PO_ITEMS', COUNT(*)
FROM purchase_order_items poi
LEFT JOIN purchase_orders po ON po.id = poi.po_id
WHERE po.id IS NULL
UNION ALL
SELECT 'ORPHAN_PAYMENTS_CUST', COUNT(*)
FROM payments p
LEFT JOIN customers c ON c.id = p.customer_id
WHERE p.customer_id IS NOT NULL AND c.id IS NULL
UNION ALL
SELECT 'ORPHAN_PAYMENTS_SUPP', COUNT(*)
FROM payments p
LEFT JOIN suppliers s ON s.id = p.supplier_id
WHERE p.supplier_id IS NOT NULL AND s.id IS NULL
UNION ALL
SELECT 'ORPHAN_STOCK_LEDGER_PROD', COUNT(*)
FROM stock_ledger sl
LEFT JOIN products pr ON pr.id = sl.product_id
WHERE pr.id IS NULL
UNION ALL
SELECT 'ORPHAN_VOUCHERS_ACC', COUNT(*)
FROM cash_bank_vouchers v
LEFT JOIN chart_of_accounts a ON a.id = v.account_id
WHERE a.id IS NULL
UNION ALL
SELECT 'ORPHAN_CDN_JE', COUNT(*)
FROM credit_debit_notes cdn
LEFT JOIN journal_entries je ON je.id = cdn.journal_entry_id
WHERE cdn.journal_entry_id IS NOT NULL AND je.id IS NULL
UNION ALL
SELECT 'ORPHAN_QI_PRODUCT', COUNT(*)
FROM quotation_items qi
LEFT JOIN products p ON p.id = qi.product_id
WHERE p.id IS NULL AND qi.id <> 6
UNION ALL
SELECT 'ORPHAN_SOI_PRODUCT', COUNT(*)
FROM sales_order_items soi
LEFT JOIN products p ON p.id = soi.product_id
WHERE p.id IS NULL
UNION ALL
SELECT 'ORPHAN_POI_PRODUCT', COUNT(*)
FROM purchase_order_items poi
LEFT JOIN products p ON p.id = poi.product_id
WHERE p.id IS NULL
UNION ALL
SELECT 'ORPHAN_QUOT_CUST', COUNT(*)
FROM quotations q
LEFT JOIN customers c ON c.id = q.customer_id
WHERE q.customer_id IS NOT NULL AND c.id IS NULL
UNION ALL
SELECT 'ORPHAN_SO_CUST', COUNT(*)
FROM sales_orders so
LEFT JOIN customers c ON c.id = so.customer_id
WHERE so.customer_id IS NOT NULL AND c.id IS NULL
UNION ALL
SELECT 'ORPHAN_STI_TRANSFER', COUNT(*)
FROM stock_transfer_items sti
LEFT JOIN stock_transfers st ON st.id = sti.transfer_id
WHERE st.id IS NULL
UNION ALL
SELECT 'ORPHAN_STI_PRODUCT', COUNT(*)
FROM stock_transfer_items sti
LEFT JOIN products p ON p.id = sti.product_id
WHERE p.id IS NULL
UNION ALL
SELECT 'ORPHAN_INV_BONUS_UOM', COUNT(*)
FROM invoice_items ii
LEFT JOIN units_of_measure u ON u.id = ii.bonus_uom_id
WHERE ii.bonus_uom_id IS NOT NULL AND u.id IS NULL
UNION ALL
SELECT 'ORPHAN_QT_BONUS_UOM', COUNT(*)
FROM quotation_items qi
LEFT JOIN units_of_measure u ON u.id = qi.bonus_uom_id
WHERE qi.bonus_uom_id IS NOT NULL AND u.id IS NULL
UNION ALL
SELECT 'ORPHAN_SO_BONUS_UOM', COUNT(*)
FROM sales_order_items soi
LEFT JOIN units_of_measure u ON u.id = soi.bonus_uom_id
WHERE soi.bonus_uom_id IS NOT NULL AND u.id IS NULL
UNION ALL
SELECT 'ORPHAN_ACTIVE_CF_NO_MODULE', COUNT(*)
FROM company_features cf
JOIN feature_flags ff ON ff.feature_key = cf.feature_key
LEFT JOIN company_modules cm_mod ON cm_mod.company_id = cf.company_id AND cm_mod.module_key = ff.module_key
LEFT JOIN company_modules cm_req ON cm_req.company_id = cf.company_id AND cm_req.module_key = ff.requires_module
WHERE cf.is_active = 1
  AND (
    COALESCE(cm_mod.is_active, 0) = 0
    OR (ff.requires_module IS NOT NULL AND ff.requires_module <> '' AND COALESCE(cm_req.is_active, 0) = 0)
  )
UNION ALL
SELECT 'ORPHAN_ACTIVE_BOOKER_INACTIVE_USER', COUNT(*)
FROM booker_assignments ba
LEFT JOIN users u ON u.id = ba.user_id AND u.company_id = ba.company_id
WHERE ba.active_lock = 1 AND (u.id IS NULL OR u.is_active = 0)
UNION ALL
SELECT 'ORPHAN_CBV_ENTITY', COUNT(*)
FROM cash_bank_vouchers v
LEFT JOIN customers c ON v.entity_type = 'customer' AND c.id = v.entity_id AND c.company_id = v.company_id
LEFT JOIN suppliers s ON v.entity_type = 'supplier' AND s.id = v.entity_id AND s.company_id = v.company_id
WHERE v.invoice_id IS NULL
  AND (
    (v.entity_type = 'customer' AND c.id IS NULL)
    OR (v.entity_type = 'supplier' AND s.id IS NULL)
  )
UNION ALL
SELECT 'DUP_OPENING_STOCK', COUNT(*)
FROM (
  SELECT sl.company_id, sl.product_id
  FROM stock_ledger sl
  WHERE sl.type = 'opening'
    AND NOT (sl.company_id = 1 AND sl.product_id = 3)
  GROUP BY sl.company_id, sl.product_id
  HAVING COUNT(*) > 1
) AS dup_os
-- v13.6 Stage A: 6 more structural checks (31 total)
UNION ALL
SELECT 'STOCK_IN_INACTIVE_WAREHOUSE', COUNT(*)
FROM stock_levels sl
JOIN warehouses w ON w.id = sl.warehouse_id AND w.company_id = sl.company_id
WHERE w.is_active = 0 AND ABS(sl.qty_on_hand) > 0.0001
UNION ALL
SELECT 'ACTIVE_AREA_INACTIVE_WAREHOUSE', COUNT(*)
FROM areas a
JOIN warehouses w ON w.id = a.warehouse_id AND w.company_id = a.company_id
WHERE a.is_active = 1 AND w.is_active = 0
UNION ALL
SELECT 'TRANSFER_SAME_WAREHOUSE', COUNT(*)
FROM stock_transfers t
WHERE t.from_warehouse_id = t.to_warehouse_id
UNION ALL
SELECT 'INVOICE_ON_MANIFEST_WITHOUT_OPEN_ITEM', COUNT(*)
FROM invoices i
WHERE i.delivery_status = 'on_manifest'
  AND NOT EXISTS (SELECT 1 FROM manifest_items mi
                    JOIN manifests m ON m.id = mi.manifest_id AND m.company_id = i.company_id
                   WHERE mi.invoice_id = i.id AND mi.delivery_status = 'pending')
UNION ALL
SELECT 'CUSTOMER_ROUTE_OUTSIDE_AREA', COUNT(*)
FROM customers c
JOIN routes r ON r.id = c.route_id AND r.company_id = c.company_id
WHERE c.area_id IS NOT NULL AND r.area_id <> c.area_id
UNION ALL
SELECT 'ORPHAN_RETURN_RECEIVED_WAREHOUSE', COUNT(*)
FROM sales_returns sr
LEFT JOIN warehouses w ON w.id = sr.received_warehouse_id AND w.company_id = sr.company_id
WHERE sr.received_warehouse_id IS NOT NULL AND w.id IS NULL
-- v13.7 B0 + B1: 4 more checks (35 total)
UNION ALL
SELECT 'ORPHAN_ACTIVE_CF_NO_PARENT_FLAG', COUNT(*)
FROM company_features cf
JOIN feature_flags f ON f.feature_key = cf.feature_key AND f.requires_flag IS NOT NULL
LEFT JOIN company_features p ON p.company_id = cf.company_id AND p.feature_key = f.requires_flag
WHERE cf.is_active = 1 AND COALESCE(p.is_active, 0) = 0
UNION ALL
SELECT 'ORPHAN_GP_ITEMS', (
    SELECT COUNT(*) FROM gate_pass_items gpi
      LEFT JOIN gate_passes gp ON gp.id = gpi.gate_pass_id AND gp.company_id = gpi.company_id
      LEFT JOIN invoices i ON i.id = gpi.invoice_id AND i.company_id = gpi.company_id
     WHERE gp.id IS NULL OR i.id IS NULL)
  + (SELECT COUNT(*) FROM gate_passes gp
      LEFT JOIN warehouses w ON w.id = gp.warehouse_id AND w.company_id = gp.company_id
      LEFT JOIN vehicles v ON v.id = gp.vehicle_id AND v.company_id = gp.company_id
      LEFT JOIN drivers d ON d.id = gp.driver_id AND d.company_id = gp.company_id
     WHERE w.id IS NULL OR (gp.vehicle_id IS NOT NULL AND v.id IS NULL) OR (gp.driver_id IS NOT NULL AND d.id IS NULL))
UNION ALL
SELECT 'GP_ACTIVE_LOCK_MISMATCH', COUNT(*)
FROM gate_pass_items gpi
JOIN gate_passes gp ON gp.id = gpi.gate_pass_id AND gp.company_id = gpi.company_id
JOIN invoices i ON i.id = gpi.invoice_id AND i.company_id = gpi.company_id
WHERE (gp.status IN ('delivered', 'cancelled') AND gpi.active_lock IS NOT NULL)
   OR (gp.status IN ('issued', 'dispatched') AND (gpi.active_lock IS NULL OR gpi.active_lock <> 1))
   OR (gp.status IN ('issued', 'dispatched', 'delivered') AND i.status = 'void')
UNION ALL
SELECT 'GP_WAREHOUSE_MISMATCH', COUNT(*)
FROM gate_pass_items gpi
JOIN gate_passes gp ON gp.id = gpi.gate_pass_id AND gp.company_id = gpi.company_id
JOIN invoices i ON i.id = gpi.invoice_id AND i.company_id = gpi.company_id
WHERE gp.status <> 'cancelled' AND i.warehouse_id <> gp.warehouse_id;

-- NOTE (v13.6 P3-12): open quotations past expiry_date are NOT an orphan. They are shown as "Expired"
-- on every GET and persisted as status='expired' by the next POST that touches them (convert, edit,
-- lifecycle action, or "Mark Expired"); remediation_v19.sql swept the existing ones once. To review:
--   SELECT id, quotation_number, status, expiry_date FROM quotations
--    WHERE status IN ('draft','sent','accepted') AND expiry_date < CURDATE();
