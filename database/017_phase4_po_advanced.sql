ALTER TABLE `purchase_orders`
ADD COLUMN `subtotal` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `status`,
ADD COLUMN `discount_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `subtotal`,
ADD COLUMN `tax_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `discount_amount`;

ALTER TABLE `purchase_order_items`
ADD COLUMN `uom_type` ENUM('base', 'packaging') NOT NULL DEFAULT 'base' AFTER `product_id`,
ADD COLUMN `packaging_factor` DECIMAL(15,4) NOT NULL DEFAULT 1.0000 AFTER `uom_type`,
ADD COLUMN `base_qty` DECIMAL(15,4) NOT NULL DEFAULT 0.0000 AFTER `qty`,
ADD COLUMN `tax_profile_id` INT NULL AFTER `cost_price`,
ADD COLUMN `tax_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `tax_profile_id`,
ADD COLUMN `discount_profile_id` INT NULL AFTER `tax_amount`,
ADD COLUMN `discount_amount` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `discount_profile_id`,
ADD COLUMN `net_unit_price` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `discount_amount`;

UPDATE `purchase_order_items` SET `base_qty` = `qty`, `net_unit_price` = `cost_price` WHERE `base_qty` = 0.0000;
