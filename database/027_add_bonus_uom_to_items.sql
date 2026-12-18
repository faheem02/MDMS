ALTER TABLE `quotation_items` 
  ADD COLUMN IF NOT EXISTS `bonus_uom_id` INT(11) DEFAULT NULL AFTER `bonus_qty`;

ALTER TABLE `sales_order_items` 
  ADD COLUMN IF NOT EXISTS `bonus_uom_id` INT(11) DEFAULT NULL AFTER `bonus_qty`;

ALTER TABLE `invoice_items` 
  ADD COLUMN IF NOT EXISTS `bonus_uom_id` INT(11) DEFAULT NULL AFTER `bonus_qty`;
