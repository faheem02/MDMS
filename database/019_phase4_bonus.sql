ALTER TABLE `purchase_order_items`
ADD COLUMN `bonus_qty` DECIMAL(15,4) NOT NULL DEFAULT 0.0000 AFTER `loose_qty`,
ADD COLUMN `bonus_uom_type` ENUM('base', 'packaging') NOT NULL DEFAULT 'base' AFTER `bonus_qty`;

ALTER TABLE `quick_purchase_items`
ADD COLUMN `bonus_qty` DECIMAL(15,4) NOT NULL DEFAULT 0.0000 AFTER `base_qty`,
ADD COLUMN `bonus_uom_type` ENUM('base', 'packaging') NOT NULL DEFAULT 'base' AFTER `bonus_qty`;
