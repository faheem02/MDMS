ALTER TABLE `quick_purchase_items`
ADD COLUMN `bonus_uom_type` ENUM('base', 'packaging') NOT NULL DEFAULT 'base' AFTER `bonus_qty`;
