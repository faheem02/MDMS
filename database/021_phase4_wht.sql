ALTER TABLE `purchase_order_items`
ADD COLUMN `wht_percent` DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER `discount_amount`,
ADD COLUMN `wht_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `wht_percent`;
