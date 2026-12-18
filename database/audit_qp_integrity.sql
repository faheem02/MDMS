-- Quick purchase line items audit
SELECT 
    qpi.quick_purchase_id,
    qpi.product_id,
    qpi.base_qty,
    qpi.bonus_qty,
    qpi.base_unit_cost,
    qp.purchase_date
FROM quick_purchase_items qpi
JOIN quick_purchases qp ON qp.id = qpi.quick_purchase_id
ORDER BY qpi.id DESC
LIMIT 20;

-- Stock ledger entries for quick purchases
SELECT 
    sl.product_id,
    sl.ref_type,
    sl.ref_id,
    sl.qty_in,
    sl.qty_out,
    sl.balance_after,
    sl.created_at
FROM stock_ledger sl
WHERE sl.ref_type = 'quick_purchase'
ORDER BY sl.id DESC
LIMIT 20;
