CREATE TABLE IF NOT EXISTS `discount_schemes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `company_id` int(11) NOT NULL,
  `scheme_name` varchar(255) NOT NULL,
  `rule_type` varchar(50) NOT NULL DEFAULT 'bogo_qty',
  `product_id` int(11) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `threshold_qty` decimal(10,4) NOT NULL,
  `reward_bonus_qty` decimal(10,4) NOT NULL,
  `reward_product_id` int(11) DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_schemes_company` (`company_id`),
  KEY `idx_schemes_lookup` (`company_id`, `is_active`, `rule_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
