ALTER TABLE `purchase_order_items` 
ADD COLUMN `loose_qty` DECIMAL(15,4) NOT NULL DEFAULT 0.0000 AFTER `qty`;
