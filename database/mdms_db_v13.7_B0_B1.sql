-- Banam Khata (MDMS) v13.7 Stage B (B0+B1) database
-- = your frozen v13.6 mdms_db + database/remediation_v20.sql already applied. Import ONCE into an empty mdms_db.
CREATE DATABASE IF NOT EXISTS `mdms_db` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
USE `mdms_db`;
-- MariaDB dump 10.19  Distrib 10.11.14-MariaDB, for debian-linux-gnu (x86_64)
--
-- Host: localhost    Database: mdms_db
-- ------------------------------------------------------
-- Server version	10.11.14-MariaDB-0ubuntu0.24.04.1

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

--
-- Table structure for table `areas`
--

DROP TABLE IF EXISTS `areas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `areas` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `warehouse_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  CONSTRAINT `fk_areas_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `areas`
--

LOCK TABLES `areas` WRITE;
/*!40000 ALTER TABLE `areas` DISABLE KEYS */;
INSERT INTO `areas` VALUES
(1,1,'tw',1,NULL),
(2,1,'aa2',1,NULL);
/*!40000 ALTER TABLE `areas` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `audit_logs`
--

DROP TABLE IF EXISTS `audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `super_admin_id` int(10) unsigned DEFAULT NULL COMMENT 'super_admins.id — set when a super-admin performs the action',
  `action` varchar(100) NOT NULL COMMENT 'e.g. user.login, product.create',
  `entity_type` varchar(60) DEFAULT NULL COMMENT 'Table name, e.g. products',
  `entity_id` int(10) unsigned DEFAULT NULL,
  `old_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`old_data`)),
  `new_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`new_data`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_audit_company` (`company_id`),
  KEY `idx_audit_user` (`user_id`),
  KEY `idx_audit_entity` (`entity_type`,`entity_id`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_super_admin` (`super_admin_id`),
  CONSTRAINT `fk_audit_logs_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=280 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Immutable audit trail of user actions';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `audit_logs`
--

LOCK TABLES `audit_logs` WRITE;
/*!40000 ALTER TABLE `audit_logs` DISABLE KEYS */;
INSERT INTO `audit_logs` VALUES
(1,NULL,NULL,1,'super_admin.created','super_admins',1,NULL,NULL,'127.0.0.1',NULL,'2026-09-10 15:06:19'),
(2,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-10 15:08:34'),
(3,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-10 15:27:07'),
(4,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-10 16:19:08'),
(5,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-10 16:34:51'),
(6,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-10 16:34:54'),
(7,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-10 17:57:12'),
(8,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-10 18:14:41'),
(9,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-11 10:24:19'),
(10,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-11 10:24:41'),
(11,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 10:36:03'),
(12,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 10:36:38'),
(13,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"tier1\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 10:36:50'),
(14,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"customers_suppliers\",\"inventory\",\"products\",\"sales\"],\"package\":\"custom\"}','127.0.0.1','CLI-Test','2026-09-12 10:55:09'),
(15,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:02:29'),
(16,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:02:38'),
(17,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:02:50'),
(18,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:02:57'),
(19,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"tier1\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:03:08'),
(20,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:03:32'),
(21,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:04:56'),
(22,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:05:01'),
(23,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"tier1\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:05:13'),
(24,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"tier1\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 11:12:55'),
(25,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-12 16:12:06'),
(26,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-12 16:14:27'),
(27,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 10:54:40'),
(28,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 11:00:03'),
(29,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 13:04:04'),
(30,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 13:04:13'),
(31,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 13:04:55'),
(32,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 13:06:01'),
(33,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 13:16:12'),
(34,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 14:45:06'),
(35,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 14:58:29'),
(36,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 14:58:51'),
(37,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 17:54:26'),
(38,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 17:54:49'),
(39,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 17:55:56'),
(40,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 17:56:12'),
(41,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 17:56:26'),
(42,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 18:06:47'),
(43,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 18:07:06'),
(44,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-15 18:07:16'),
(45,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 11:57:07'),
(46,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 11:57:15'),
(47,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 12:17:22'),
(48,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 12:43:27'),
(49,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 12:43:46'),
(50,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 12:52:55'),
(51,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 12:53:21'),
(52,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 13:10:44'),
(53,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 13:11:20'),
(54,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-16 13:20:14'),
(55,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-18 16:18:01'),
(56,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-18 16:19:03'),
(57,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/152.0.0.0 Safari/537.36','2026-09-18 16:30:19'),
(58,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 10:39:41'),
(59,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 10:40:51'),
(60,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 10:46:51'),
(61,NULL,NULL,1,'update_company_modules','company',5,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 10:46:58'),
(62,NULL,NULL,1,'update_company_modules','company',5,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 10:47:46'),
(63,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 10:48:37'),
(64,NULL,NULL,1,'update_company_modules','company',5,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"tier1\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 10:48:43'),
(66,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 15:22:15'),
(67,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 15:22:59'),
(68,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 17:04:34'),
(69,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-19 17:05:24'),
(70,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-19 17:37:47'),
(71,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-21 12:34:10'),
(72,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-21 15:08:51'),
(73,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-21 15:40:02'),
(74,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-21 15:54:57'),
(75,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-21 15:55:03'),
(76,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-21 16:03:53'),
(77,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-21 16:10:50'),
(78,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-22 10:47:22'),
(79,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-23 15:26:04'),
(80,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-23 15:49:37'),
(81,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-23 15:49:45'),
(82,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-23 17:30:28'),
(83,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-23 17:31:17'),
(84,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-25 12:23:36'),
(85,1,1,NULL,'assign','delivery_driver',7,NULL,'{\"message\":\"Assigned Driver ID 1 to Vehicle ID 1 in Area ID 2 \\/ Route ID 2\"}',NULL,NULL,'2026-09-25 12:48:17'),
(86,1,1,NULL,'assign','delivery_driver',8,NULL,'{\"message\":\"Assigned Driver ID 1 to Vehicle ID 1 in Area ID 1 \\/ Route ID 1\"}',NULL,NULL,'2026-09-25 12:48:34'),
(87,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-25 14:33:54'),
(88,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-25 14:34:01'),
(89,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-25 14:34:04'),
(90,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-25 14:50:48'),
(91,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-25 14:50:55'),
(92,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/153.0.0.0 Safari/537.36','2026-09-25 15:22:58'),
(93,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-27 03:13:00'),
(94,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-27 03:13:31'),
(95,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-27 03:13:40'),
(96,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-28 22:20:14'),
(97,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-28 23:45:36'),
(98,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-28 23:45:51'),
(99,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-28 23:46:05'),
(100,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-28 23:46:40'),
(101,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-29 03:05:51'),
(102,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"warehouse_multi\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 01:15:17'),
(103,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 01:15:38'),
(104,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 01:15:45'),
(105,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"warehouse_multi\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 02:48:34'),
(106,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 02:48:45'),
(107,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 02:49:00'),
(108,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 03:02:42'),
(109,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 03:03:04'),
(110,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 03:03:44'),
(111,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-09-30 03:16:31'),
(112,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 03:19:17'),
(113,1,1,NULL,'assign','delivery_driver',9,NULL,'{\"message\":\"Assigned Driver ID 1 to Vehicle ID 1 in Area ID 1 \\/ Route ID 1\"}',NULL,NULL,'2026-09-30 04:51:46'),
(114,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 05:49:03'),
(115,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 05:49:18'),
(116,1,1,NULL,'edit_assign','delivery_driver',9,NULL,'{\"message\":\"Edited Assignment ID 9\"}',NULL,NULL,'2026-09-30 23:25:05'),
(117,1,1,NULL,'edit_assign','delivery_driver',9,NULL,'{\"message\":\"Edited Assignment ID 9\"}',NULL,NULL,'2026-09-30 23:25:48'),
(118,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:38:35'),
(119,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:40:31'),
(120,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"tier1\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:40:37'),
(121,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"tier1\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:40:59'),
(122,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:41:19'),
(123,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:44:48'),
(124,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:45:08'),
(125,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:51:45'),
(126,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:52:04'),
(127,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:52:30'),
(128,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-09-30 23:53:05'),
(129,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 00:01:20'),
(130,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 00:01:53'),
(131,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 00:02:10'),
(132,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 00:03:53'),
(133,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 00:56:22'),
(134,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 13:19:02'),
(135,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 14:34:09'),
(136,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 14:54:00'),
(137,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:02:31'),
(138,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:03:20'),
(139,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:03:32'),
(140,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:29:54'),
(141,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:30:10'),
(142,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:30:19'),
(143,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:42:39'),
(144,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:42:46'),
(145,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:42:54'),
(146,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:50:40'),
(147,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:50:57'),
(148,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:51:22'),
(149,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 15:51:36'),
(150,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 16:23:47'),
(151,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 11:58:03'),
(152,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 11:58:13'),
(153,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 12:00:13'),
(154,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 12:00:29'),
(155,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 12:50:38'),
(156,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"roles_permissions\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 12:50:52'),
(157,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-01 12:51:05'),
(158,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-02 12:35:06'),
(159,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-03 12:10:30'),
(160,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-03 12:10:37'),
(161,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-03 12:11:19'),
(162,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-10-06 16:01:36'),
(163,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 10:31:23'),
(164,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 10:32:08'),
(165,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 10:32:19'),
(166,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 10:33:16'),
(167,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 10:33:21'),
(168,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 11:10:22'),
(169,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 11:46:54'),
(170,NULL,NULL,1,'super_admin.logout','super_admins',1,NULL,NULL,'::1',NULL,'2026-10-07 12:24:23'),
(171,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 12:24:28'),
(172,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 12:40:05'),
(173,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 15:40:45'),
(174,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 15:41:05'),
(175,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 16:45:51'),
(176,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-07 17:25:24'),
(177,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-08 11:00:01'),
(178,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-08 11:07:58'),
(179,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-08 11:08:07'),
(180,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-08 11:13:09'),
(181,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-08 11:28:05'),
(182,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-08 11:28:27'),
(183,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/154.0.0.0 Safari/537.36','2026-10-08 11:45:19'),
(184,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 10:55:17'),
(185,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 10:55:55'),
(186,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 10:56:34'),
(187,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 10:57:09'),
(188,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 10:58:06'),
(189,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 10:59:20'),
(190,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 11:01:08'),
(191,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 11:01:28'),
(192,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"areas_routes\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 11:01:46'),
(193,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 11:02:44'),
(194,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36','2026-10-16 11:06:55'),
(195,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:15:41'),
(196,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:16:25'),
(197,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:17:05'),
(198,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:17:12'),
(199,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:18:00'),
(200,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:18:31'),
(201,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:20:07'),
(202,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:20:20'),
(203,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:20:57'),
(204,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 13:21:08'),
(205,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-17 14:42:08'),
(206,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 10:55:42'),
(207,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"fleet\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 10:55:56'),
(208,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 10:57:22'),
(209,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 10:57:29'),
(210,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 10:59:18'),
(211,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 10:59:24'),
(212,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 10:59:52'),
(213,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 10:59:59'),
(214,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"roles_permissions\",\"sales\"],\"package\":\"\"}','127.0.0.1','','2026-11-18 11:22:56'),
(215,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 11:24:12'),
(216,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 11:30:09'),
(218,NULL,NULL,1,'company_deleted','company',10,NULL,NULL,'::1',NULL,'2026-11-18 16:42:36'),
(219,NULL,NULL,1,'company_deleted','company',9,NULL,NULL,'::1',NULL,'2026-11-18 16:42:40'),
(220,NULL,NULL,1,'company_deleted','company',8,NULL,NULL,'::1',NULL,'2026-11-18 16:42:44'),
(221,NULL,NULL,1,'company_deleted','company',2,NULL,NULL,'::1',NULL,'2026-11-18 16:42:47'),
(223,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-18 17:41:12'),
(224,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 11:27:35'),
(225,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 11:33:45'),
(226,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"accounting_full\"],\"package\":\"\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 11:34:10'),
(227,1,NULL,1,'update_company_modules','company',1,NULL,'{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\"],\"package\":\"tier1\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 11:36:47'),
(228,1,1,NULL,'invoice_payment','invoice',58,NULL,'{\"voucher_id\":33,\"amount\":120,\"date\":\"2026-11-19\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:41:02'),
(232,1,1,NULL,'barcodes_generated','product',NULL,NULL,'{\"count\":1,\"barcodes\":{\"8\":\"2001965077128\"}}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:45:19'),
(233,1,1,NULL,'cycle_count_create','cycle_count',1,NULL,'{\"warehouse_id\":1}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:50:27'),
(234,1,1,NULL,'cycle_count_adjust','cycle_count',1,'{\"status\":\"counted\"}','{\"status\":\"adjusted\",\"adjustment_id\":1}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:50:50'),
(235,1,1,NULL,'stock_adjustment_post','stock_adjustment',2,'{\"status\":\"draft\"}','{\"status\":\"posted\",\"items\":[{\"id\":2,\"product_id\":10,\"qty_in\":\"10.0000\",\"qty_out\":\"0.0000\",\"product_name\":\"Kurkuray\",\"sku\":\"SKU-0006\"}]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:51:29'),
(236,1,1,NULL,'po_receive','purchase_order',5,NULL,'{\"status\":\"received\"}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:52:13'),
(237,1,1,NULL,'invoice_create','invoice',59,NULL,'{\"invoice_number\":\"INV-00023\",\"customer_id\":2,\"amount_paid\":120,\"payment_mode\":\"cash\",\"total\":120}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:54:43'),
(238,1,1,NULL,'invoice_create','invoice',60,NULL,'{\"invoice_number\":\"INV-00024\",\"customer_id\":null,\"amount_paid\":160,\"payment_mode\":\"cash\",\"total\":160}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:56:35'),
(239,1,1,NULL,'invoice_create','invoice',61,NULL,'{\"invoice_number\":\"INV-00025\",\"customer_id\":2,\"amount_paid\":0,\"payment_mode\":\"credit\",\"total\":160}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/157.0.0.0 Safari/537.36','2026-11-19 17:57:24'),
(241,1,NULL,NULL,'sales_return_reverse','sales_return',2,'{\"status\": \"posted\", \"invoice_item_returned_qty\": 2}','{\"status\": \"reversed\", \"invoice_item_returned_qty\": 1, \"je\": \"128\", \"amount\": \"125.4600\", \"cost\": \"50.0000\", \"source\": \"remediation_v13\"}',NULL,NULL,'2026-12-12 06:55:37'),
(242,1,NULL,NULL,'legacy_cleanup','journal_entry',130,NULL,'{\"dr\": \"6900\", \"cr\": \"1290\", \"amount\": 650.91, \"finding\": \"FIN-H5\"}',NULL,NULL,'2026-12-14 12:22:00'),
(243,1,NULL,NULL,'legacy_cleanup','journal_entry',131,NULL,'{\"dr\": \"6200\", \"cr\": \"3100\", \"amount\": 239.00, \"finding\": \"FIN-L2\"}',NULL,NULL,'2026-12-14 12:22:00'),
(244,1,NULL,NULL,'legacy_cleanup','payment',19,'{\"status\": \"active\", \"amount\": 15.74}','{\"status\": \"voided\", \"reason\": \"Unposted legacy supplier payment — never in the books\"}',NULL,NULL,'2026-12-14 12:22:00'),
(245,1,NULL,NULL,'books_lock','company',1,NULL,'{\"books_locked_until\": \"2026-11-18\", \"books_start_date\": \"2026-11-19\", \"by\": \"remediation_v14\"}',NULL,NULL,'2026-12-14 12:22:00'),
(246,NULL,NULL,1,'company_deleted','company',11,NULL,NULL,'::1',NULL,'2026-12-14 17:35:46'),
(247,12,12,NULL,'company.onboarded','company',12,NULL,'{\"company\":\"Moiz distribution\",\"slug\":\"moiz-distribution\",\"package_key\":\"tier1\",\"requested_package\":null,\"warehouse_id\":15}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 17:36:28'),
(248,12,NULL,1,'update_company_modules','company',12,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"roles_permissions\",\"sales\"],\"package\":\"tier1\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":0,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":null,\"features\":[\"day_close_lock\",\"product_labels\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"receipt_footer_label\",\"receipt_header_label\",\"customer_360_view\",\"supplier_360_view\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 17:41:52'),
(249,12,NULL,1,'update_company_modules','company',12,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"sales\"],\"package\":null,\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":0,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":null,\"features\":[\"day_close_lock\",\"product_labels\",\"packaging_uom\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"receipt_footer_label\",\"receipt_header_label\",\"customer_360_view\",\"supplier_360_view\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 17:42:36'),
(250,12,NULL,1,'update_company_modules','company',12,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"sales\"],\"package\":null,\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":0,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":null,\"features\":[\"day_close_lock\",\"product_labels\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"receipt_footer_label\",\"receipt_header_label\",\"customer_360_view\",\"supplier_360_view\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 17:42:54'),
(251,1,1,NULL,'invoice_create','invoice',62,NULL,'{\"invoice_number\":\"INV-00026\",\"customer_id\":null,\"amount_paid\":120,\"payment_mode\":\"cash\",\"total\":120}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 17:46:02'),
(252,1,1,NULL,'invoice_create','invoice',63,NULL,'{\"invoice_number\":\"INV-00027\",\"customer_id\":null,\"amount_paid\":120,\"payment_mode\":\"cash\",\"total\":120}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 17:46:31'),
(253,1,1,NULL,'invoice_create','invoice',64,NULL,'{\"invoice_number\":\"INV-00028\",\"customer_id\":2,\"amount_paid\":0,\"payment_mode\":\"credit\",\"total\":120}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 17:47:15'),
(254,1,1,NULL,'payment_reverse','voucher',33,'{\"payments\":[{\"id\":55,\"invoice_id\":58,\"amount\":120}]}','{\"status\":\"voided\",\"journal_id\":135,\"invoices_reopened\":[58]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 17:54:04'),
(255,1,1,NULL,'voucher_expense','voucher',38,NULL,'{\"type\":\"expense\",\"date\":\"2026-12-14\",\"amount\":100,\"debit_account_id\":11,\"credit_account_id\":1,\"journal_id\":136,\"memo\":\"\",\"counted\":null,\"expected\":null,\"bank_account_id\":null}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 18:00:08'),
(256,1,1,NULL,'voucher_expense','voucher',39,NULL,'{\"type\":\"expense\",\"date\":\"2026-12-14\",\"amount\":46,\"debit_account_id\":158,\"credit_account_id\":1,\"journal_id\":137,\"memo\":\"\",\"counted\":null,\"expected\":null,\"bank_account_id\":null}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 18:00:27'),
(257,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"roles_permissions\",\"sales\"],\"package\":\"tier1\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":0,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":null,\"features\":[\"day_close_lock\",\"product_labels\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"receipt_footer_label\",\"receipt_header_label\",\"customer_360_view\",\"supplier_360_view\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-14 18:02:28'),
(258,1,1,NULL,'invoice_create','invoice',65,NULL,'{\"invoice_number\":\"INV-00029\",\"customer_id\":2,\"amount_paid\":0,\"payment_mode\":\"credit\",\"total\":40}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 10:34:19'),
(259,1,1,NULL,'bank_account_create','bank_account',1,NULL,'{\"code\":\"1020\",\"bank_name\":\"Easypaisa\",\"account_type\":\"mobile_wallet\",\"opening_balance\":0}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 10:35:23'),
(260,1,NULL,NULL,'tier1_roles_sync_v15','company',1,'{\"roles_permissions\":1}','{\"roles_permissions\":0,\"reason\":\"v15 tier1 roles moved to tier2\"}',NULL,NULL,'2026-12-15 11:11:01'),
(261,1,1,NULL,'invoice_void_reissue','invoice',65,'{\"status\":\"confirmed\",\"total_amount\":\"40.00\",\"amount_paid\":\"0.00\",\"payment_mode\":\"credit\",\"payments\":[],\"sales_order_id\":null,\"sales_order_status\":null}','{\"status\":\"void\",\"sales_order_status\":null,\"inventory_restored\":20}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 11:13:44'),
(262,1,1,NULL,'invoice_create','invoice',66,NULL,'{\"invoice_number\":\"INV-00030\",\"customer_id\":2,\"amount_paid\":0,\"payment_mode\":\"credit\",\"total\":40,\"reissue_from\":65}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 11:13:45'),
(263,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"sales\"],\"package\":\"tier1\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":0,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"van_sales\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"tier3\",\"features\":[\"day_close_lock\",\"product_labels\",\"packaging_uom\",\"stock_adjustments\",\"warehouse_multi\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"bogo_schemes\",\"quotations\",\"sales_orders\",\"manual_bonus_qty\",\"receipt_footer_label\",\"receipt_header_label\",\"wht_deduction\",\"discount_columns_ui\",\"tax_columns_ui\",\"credit_limit_enforcement\",\"customer_360_view\",\"supplier_360_view\",\"territory_tagging\",\"quick_purchase\",\"purchase_orders\",\"purchase_returns\",\"tax_engine\",\"bank_accounts\",\"cash_book\",\"expenses\",\"vouchers_full\",\"trial_balance\",\"balance_sheet\",\"cashbook_title_label\",\"pod_gps\",\"pod_photo\",\"pod_signature\",\"credit_debit_notes\",\"aging_reports\",\"cash_flow_statement\",\"ledger_drilldown\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 11:56:04'),
(264,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"accounting_full\",\"areas_routes\",\"core\",\"customers_suppliers\",\"fleet\",\"inventory\",\"procurement\",\"products\",\"roles_permissions\",\"sales\",\"tax_discount\",\"van_sales\"],\"package\":\"tier3\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":1,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"tier1\",\"features\":[\"day_close_lock\",\"product_labels\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"receipt_footer_label\",\"receipt_header_label\",\"customer_360_view\",\"supplier_360_view\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[\"Roles & Permissions switched off while 2 active staff user(s) exist. Staff & Roles menus are hidden while OFF; existing accounts stay intact in the database.\"]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 11:56:13'),
(265,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"sales\"],\"package\":\"tier1\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":0,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"van_sales\",\"fleet\",\"areas_routes\",\"accounting_full\"],\"package\":\"tier3\",\"features\":[\"day_close_lock\",\"product_labels\",\"packaging_uom\",\"stock_adjustments\",\"warehouse_multi\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"bogo_schemes\",\"quotations\",\"sales_orders\",\"manual_bonus_qty\",\"receipt_footer_label\",\"receipt_header_label\",\"wht_deduction\",\"discount_columns_ui\",\"tax_columns_ui\",\"credit_limit_enforcement\",\"customer_360_view\",\"supplier_360_view\",\"territory_tagging\",\"quick_purchase\",\"purchase_orders\",\"purchase_returns\",\"tax_engine\",\"bank_accounts\",\"cash_book\",\"expenses\",\"vouchers_full\",\"trial_balance\",\"balance_sheet\",\"cashbook_title_label\",\"pod_gps\",\"pod_photo\",\"pod_signature\",\"credit_debit_notes\",\"aging_reports\",\"cash_flow_statement\",\"ledger_drilldown\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 13:02:26'),
(266,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"accounting_full\",\"areas_routes\",\"core\",\"customers_suppliers\",\"fleet\",\"inventory\",\"procurement\",\"products\",\"roles_permissions\",\"sales\",\"tax_discount\",\"van_sales\"],\"package\":\"tier3\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":1,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"tier1\",\"features\":[\"day_close_lock\",\"product_labels\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"receipt_footer_label\",\"receipt_header_label\",\"customer_360_view\",\"supplier_360_view\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[\"Roles & Permissions switched off while 2 active staff user(s) exist. Staff & Roles menus are hidden while OFF; existing accounts stay intact in the database.\"]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 13:03:42'),
(267,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"sales\"],\"package\":\"tier1\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":0,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\"],\"package\":\"tier2\",\"features\":[\"day_close_lock\",\"product_labels\",\"packaging_uom\",\"stock_adjustments\",\"warehouse_multi\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"bogo_schemes\",\"quotations\",\"sales_orders\",\"manual_bonus_qty\",\"receipt_footer_label\",\"receipt_header_label\",\"wht_deduction\",\"discount_columns_ui\",\"tax_columns_ui\",\"credit_limit_enforcement\",\"customer_360_view\",\"supplier_360_view\",\"territory_tagging\",\"quick_purchase\",\"purchase_orders\",\"purchase_returns\",\"bank_accounts\",\"cash_book\",\"expenses\",\"vouchers_full\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 14:59:29'),
(268,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"areas_routes\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"roles_permissions\",\"sales\",\"tax_discount\"],\"package\":\"tier2\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":1,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"tier1\",\"features\":[\"day_close_lock\",\"product_labels\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"receipt_footer_label\",\"receipt_header_label\",\"customer_360_view\",\"supplier_360_view\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[\"Roles & Permissions switched off while 2 active staff user(s) exist. Staff & Roles menus are hidden while OFF; existing accounts stay intact in the database.\"]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 15:00:47'),
(269,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','python-requests/2.34.2','2026-12-15 15:07:37'),
(270,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Python-urllib/3.14','2026-12-15 15:08:59'),
(271,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Python-urllib/3.14','2026-12-15 15:09:45'),
(272,1,NULL,NULL,'tier1_pr_sync_v16','company',1,'{\"purchase_returns\":0}','{\"purchase_returns\":1,\"reason\":\"v16 purchase_returns added to tier1\"}',NULL,NULL,'2026-12-15 15:38:08'),
(273,1,1,NULL,'quick_purchase_create','quick_purchase',18,NULL,'{\"supplier_id\":1,\"date\":\"2026-12-15\",\"payment_mode\":\"credit\",\"bank_account_id\":null,\"payment_id\":null,\"purchase_je_id\":141,\"settlement_je_id\":null}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 17:43:46'),
(274,1,1,NULL,'quick_purchase_create','quick_purchase',19,NULL,'{\"supplier_id\":1,\"date\":\"2026-12-15\",\"payment_mode\":\"cash\",\"bank_account_id\":null,\"payment_id\":60,\"purchase_je_id\":142,\"settlement_je_id\":143}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-15 17:44:10'),
(275,NULL,NULL,1,'super_admin.login','super_admins',1,NULL,NULL,'::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-16 17:23:35'),
(276,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"sales\"],\"package\":\"tier1\",\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":0,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":null,\"features\":[\"day_close_lock\",\"product_labels\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"bogo_schemes\",\"manual_bonus_qty\",\"receipt_footer_label\",\"receipt_header_label\",\"wht_deduction\",\"discount_columns_ui\",\"tax_columns_ui\",\"customer_360_view\",\"supplier_360_view\",\"purchase_returns\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[\"Roles & Permissions switched off while 2 active staff user(s) exist. Staff & Roles menus are hidden while OFF; existing accounts stay intact in the database.\"]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-16 17:23:55'),
(277,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"sales\",\"tax_discount\"],\"package\":null,\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":1,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":null,\"features\":[\"day_close_lock\",\"product_labels\",\"packaging_uom\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"bogo_schemes\",\"manual_bonus_qty\",\"receipt_footer_label\",\"receipt_header_label\",\"wht_deduction\",\"discount_columns_ui\",\"tax_columns_ui\",\"customer_360_view\",\"supplier_360_view\",\"purchase_returns\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[\"Roles & Permissions switched off while 2 active staff user(s) exist. Staff & Roles menus are hidden while OFF; existing accounts stay intact in the database.\"]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-16 17:33:10'),
(278,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"sales\",\"tax_discount\"],\"package\":null,\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":1,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"tax_discount\",\"customers_suppliers\",\"procurement\",\"roles_permissions\",\"accounting_basic\",\"areas_routes\"],\"package\":null,\"features\":[\"day_close_lock\",\"product_labels\",\"packaging_uom\",\"stock_adjustments\",\"warehouse_multi\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"bogo_schemes\",\"quotations\",\"sales_orders\",\"manual_bonus_qty\",\"receipt_footer_label\",\"receipt_header_label\",\"wht_deduction\",\"discount_columns_ui\",\"tax_columns_ui\",\"credit_limit_enforcement\",\"customer_360_view\",\"supplier_360_view\",\"territory_tagging\",\"purchase_returns\",\"purchase_orders\",\"tax_engine\",\"bank_accounts\",\"cash_book\",\"expenses\",\"vouchers_full\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-17 14:57:00'),
(279,1,NULL,1,'update_company_modules','company',1,'{\"modules\":[\"accounting_basic\",\"areas_routes\",\"core\",\"customers_suppliers\",\"inventory\",\"procurement\",\"products\",\"roles_permissions\",\"sales\",\"tax_discount\"],\"package\":null,\"features\":[{\"feature_key\":\"aging_reports\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"allow_negative_stock\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"balance_sheet\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"bank_accounts\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"barcode_scanner\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"bogo_schemes\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_book\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"cash_flow_statement\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"cashbook_title_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"credit_debit_notes\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"credit_limit_enforcement\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"customer_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"day_close_lock\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"direct_invoicing\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"discount_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"expenses\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"invoice_payment_mode\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"ledger_drilldown\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"manual_bonus_qty\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"packaging_uom\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"pod_gps\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_photo\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"pod_signature\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"print_format_a4\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_a5\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"print_format_thermal\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"product_labels\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_orders\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"purchase_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"quick_purchase\",\"is_active\":0,\"custom_value\":null},{\"feature_key\":\"quotations\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_footer_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_header_label\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"receipt_print\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_orders\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"sales_returns\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"stock_adjustments\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"supplier_360_view\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_columns_ui\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"tax_engine\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"territory_tagging\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"trial_balance\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"vouchers_full\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"warehouse_multi\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"whatsapp_share\",\"is_active\":1,\"custom_value\":null},{\"feature_key\":\"wht_deduction\",\"is_active\":1,\"custom_value\":null}]}','{\"modules\":[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"],\"package\":\"tier1\",\"features\":[\"day_close_lock\",\"product_labels\",\"stock_adjustments\",\"direct_invoicing\",\"receipt_print\",\"sales_returns\",\"whatsapp_share\",\"receipt_footer_label\",\"receipt_header_label\",\"customer_360_view\",\"supplier_360_view\",\"purchase_returns\",\"quick_purchase\",\"bank_accounts\",\"cash_book\",\"expenses\",\"trial_balance\",\"cashbook_title_label\",\"barcode_scanner\",\"invoice_payment_mode\",\"print_format_a4\",\"print_format_a5\",\"print_format_thermal\"],\"values\":[],\"warnings\":[\"Roles & Permissions switched off while 2 active staff user(s) exist. Staff & Roles menus are hidden and non-owner staff logins are blocked while OFF; existing accounts stay intact in the database.\"]}','::1','Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36','2026-12-17 14:59:39');
/*!40000 ALTER TABLE `audit_logs` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `bank_accounts`
--

DROP TABLE IF EXISTS `bank_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bank_accounts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `account_id` int(10) unsigned NOT NULL,
  `bank_name` varchar(120) NOT NULL,
  `account_title` varchar(150) DEFAULT NULL,
  `account_number` varchar(60) DEFAULT NULL,
  `account_type` enum('bank','mobile_wallet','other') NOT NULL DEFAULT 'bank',
  `opening_balance` decimal(14,2) NOT NULL DEFAULT 0.00,
  `opening_date` date DEFAULT NULL,
  `notes` varchar(255) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bank_company_account` (`company_id`,`account_id`),
  UNIQUE KEY `uq_bank_account` (`account_id`),
  KEY `idx_bank_company_active` (`company_id`,`is_active`),
  CONSTRAINT `fk_bank_coa` FOREIGN KEY (`account_id`) REFERENCES `chart_of_accounts` (`id`),
  CONSTRAINT `fk_bank_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `bank_accounts`
--

LOCK TABLES `bank_accounts` WRITE;
/*!40000 ALTER TABLE `bank_accounts` DISABLE KEYS */;
INSERT INTO `bank_accounts` VALUES
(1,1,205,'Easypaisa','MY','03164513216','mobile_wallet',0.00,'2026-12-15',NULL,0,1,1,'2026-12-15 10:35:23','2026-12-15 10:35:23');
/*!40000 ALTER TABLE `bank_accounts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `booker_assignments`
--

DROP TABLE IF EXISTS `booker_assignments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `booker_assignments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `user_id` int(10) unsigned NOT NULL,
  `area_id` int(10) unsigned DEFAULT NULL,
  `route_id` int(10) unsigned DEFAULT NULL,
  `effective_from` datetime NOT NULL DEFAULT current_timestamp(),
  `effective_to` datetime DEFAULT NULL,
  `active_lock` tinyint(1) DEFAULT NULL COMMENT 'Set to 1 when active, NULL when closed. Enforces DB-level uniqueness.',
  `assigned_by` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_active_assignment` (`user_id`,`active_lock`),
  KEY `fk_booker_company` (`company_id`),
  KEY `fk_booker_area` (`area_id`),
  KEY `fk_booker_route` (`route_id`),
  KEY `fk_booker_assigned_by` (`assigned_by`),
  CONSTRAINT `fk_booker_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_booker_assigned_by` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_booker_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_booker_route` FOREIGN KEY (`route_id`) REFERENCES `routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_booker_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `booker_assignments`
--

LOCK TABLES `booker_assignments` WRITE;
/*!40000 ALTER TABLE `booker_assignments` DISABLE KEYS */;
INSERT INTO `booker_assignments` VALUES
(1,1,7,1,1,'2026-09-23 17:38:21','2026-09-24 12:41:25',0,1),
(3,1,7,2,2,'2026-09-24 12:41:25',NULL,1,1);
/*!40000 ALTER TABLE `booker_assignments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `branches`
--

DROP TABLE IF EXISTS `branches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `branches` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `address` text DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_branches_company` (`company_id`),
  CONSTRAINT `fk_branches_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Physical or logical branches of a company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `branches`
--

LOCK TABLES `branches` WRITE;
/*!40000 ALTER TABLE `branches` DISABLE KEYS */;
INSERT INTO `branches` VALUES
(1,1,'Head Office',NULL,NULL,1,1,'2026-09-10 12:23:15'),
(10,12,'Head Office',NULL,NULL,1,1,'2026-12-14 17:36:28');
/*!40000 ALTER TABLE `branches` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `cash_bank_vouchers`
--

DROP TABLE IF EXISTS `cash_bank_vouchers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cash_bank_vouchers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `voucher_date` date NOT NULL,
  `voucher_type` enum('receipt','payment','journal','capital_injection','expense','contra','drawings') NOT NULL,
  `account_id` int(10) unsigned NOT NULL,
  `contra_account_id` int(10) unsigned DEFAULT NULL,
  `entity_type` enum('customer','supplier','none') DEFAULT NULL,
  `entity_id` int(10) unsigned DEFAULT NULL,
  `amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `wht_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `reference_no` varchar(100) DEFAULT NULL,
  `memo` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `journal_entry_id` int(10) unsigned DEFAULT NULL,
  `bank_account_id` int(10) unsigned DEFAULT NULL,
  `invoice_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_vouchers_company` (`company_id`),
  KEY `idx_vouchers_account` (`account_id`),
  KEY `idx_cbv_company_date` (`company_id`,`voucher_date`),
  KEY `idx_cbv_company_type_date` (`company_id`,`voucher_type`,`voucher_date`),
  KEY `fk_cbv_bank_account` (`bank_account_id`),
  KEY `idx_cbv_invoice` (`company_id`,`invoice_id`),
  CONSTRAINT `fk_cbv_bank_account` FOREIGN KEY (`bank_account_id`) REFERENCES `bank_accounts` (`id`),
  CONSTRAINT `fk_vouchers_account` FOREIGN KEY (`account_id`) REFERENCES `chart_of_accounts` (`id`),
  CONSTRAINT `fk_vouchers_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=40 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `cash_bank_vouchers`
--

LOCK TABLES `cash_bank_vouchers` WRITE;
/*!40000 ALTER TABLE `cash_bank_vouchers` DISABLE KEYS */;
INSERT INTO `cash_bank_vouchers` VALUES
(1,1,'2026-09-19','capital_injection',1,NULL,'none',NULL,1000.00,0.00,'','',1,'2026-09-19 10:19:45',12,NULL,NULL),
(2,1,'2026-09-19','receipt',1,NULL,'customer',1,50.00,0.00,'INV-TEST-001','Direct Invoice Upfront Payment',1,'2026-09-19 12:25:33',14,NULL,18),
(3,1,'2026-09-19','receipt',1,NULL,'none',NULL,75.95,0.00,'INV-20260919-707','Payment against Invoice INV-20260919-707',1,'2026-09-19 14:40:45',19,NULL,NULL),
(4,1,'2026-09-19','receipt',1,NULL,'customer',1,842.00,0.00,'','',1,'2026-09-19 14:41:43',20,NULL,NULL),
(5,1,'2026-09-19','receipt',1,NULL,'none',NULL,125.95,0.00,'INV-20260919-185','Payment against Invoice INV-20260919-185',1,'2026-09-19 17:39:20',24,NULL,NULL),
(6,1,'2026-09-19','receipt',1,NULL,'none',NULL,125.95,0.00,'INV-20260919-602','Payment against Invoice INV-20260919-602',1,'2026-09-19 17:40:01',26,NULL,NULL),
(7,1,'2026-09-21','payment',1,NULL,'supplier',1,0.19,0.00,'','',1,'2026-09-21 17:33:05',29,NULL,NULL),
(8,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-710','Payment against Invoice INV-20260924-710',1,'2026-09-24 11:35:28',35,NULL,NULL),
(9,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-603','Payment against Invoice INV-20260924-603',1,'2026-09-24 11:41:13',37,NULL,NULL),
(10,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-484','Payment against Invoice INV-20260924-484',1,'2026-09-24 12:53:32',39,NULL,NULL),
(11,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-947','Payment against Invoice INV-20260924-947',1,'2026-09-24 13:04:18',41,NULL,NULL),
(12,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-010','Payment against Invoice INV-20260924-010',1,'2026-09-24 13:19:12',43,NULL,NULL),
(13,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-149','Payment against Invoice INV-20260924-149',1,'2026-09-24 17:08:45',45,NULL,NULL),
(14,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-041','Payment against Invoice INV-20260924-041',1,'2026-09-24 17:10:38',47,NULL,NULL),
(15,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-416','Payment against Invoice INV-20260924-416',1,'2026-09-24 17:50:23',49,NULL,NULL),
(16,1,'2026-09-24','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-061','Payment against Invoice INV-20260924-061',1,'2026-09-24 17:50:34',51,NULL,NULL),
(17,1,'2026-09-27','receipt',1,NULL,'customer',2,125.21,0.00,'INV-00003','Payment against Invoice INV-00003',1,'2026-09-27 05:06:47',53,NULL,NULL),
(18,1,'2026-09-27','receipt',1,NULL,'customer',1,50.00,0.00,'INV-TEST-001','Payment against Invoice INV-TEST-001',1,'2026-09-27 05:22:50',54,NULL,NULL),
(19,1,'2026-09-27','receipt',1,NULL,'customer',2,125.95,0.00,'INV-20260924-094','Payment against Invoice INV-20260924-094',1,'2026-09-27 05:22:59',55,NULL,NULL),
(20,1,'2026-09-27','receipt',1,NULL,'customer',2,125.21,0.00,'INV-00004','Payment against Invoice INV-00004',1,'2026-09-27 05:44:55',57,NULL,NULL),
(21,1,'2026-09-27','receipt',1,NULL,'customer',1,125.21,0.00,'INV-00005','Payment against Invoice INV-00005',1,'2026-09-27 05:46:15',59,NULL,NULL),
(22,1,'2026-09-28','receipt',1,NULL,'customer',1,125.21,0.00,'INV-00007','Payment against Invoice INV-00007',1,'2026-09-28 23:46:34',63,NULL,NULL),
(23,1,'2026-09-28','receipt',1,NULL,'none',NULL,125.21,0.00,'INV-00009','Payment against Invoice INV-00009',1,'2026-09-28 23:56:07',66,NULL,NULL),
(24,1,'2026-10-01','receipt',1,NULL,'none',NULL,120.00,0.00,'INV-00013','Payment against Invoice INV-00013',1,'2026-10-01 15:33:21',82,NULL,NULL),
(25,1,'2026-10-01','receipt',1,NULL,'none',NULL,120.00,0.00,'INV-00014','Payment against Invoice INV-00014',1,'2026-10-01 15:37:23',84,NULL,NULL),
(26,1,'2026-10-01','receipt',1,NULL,'none',NULL,120.00,0.00,'INV-00015','Payment against Invoice INV-00015',1,'2026-10-01 15:42:59',86,NULL,NULL),
(27,1,'2026-10-01','receipt',1,NULL,'none',NULL,120.00,0.00,'INV-00016','Payment against Invoice INV-00016',1,'2026-10-01 16:09:48',93,NULL,NULL),
(28,1,'2026-10-01','receipt',1,NULL,'none',NULL,120.00,0.00,'INV-00017','Payment against Invoice INV-00017',1,'2026-10-01 16:49:23',96,NULL,NULL),
(29,1,'2026-10-01','receipt',1,NULL,'none',NULL,120.00,0.00,'INV-00018','Payment against Invoice INV-00018',1,'2026-10-01 16:57:21',99,NULL,NULL),
(30,1,'2026-10-01','receipt',1,NULL,'none',NULL,120.00,0.00,'INV-00019','Payment against Invoice INV-00019',1,'2026-10-01 11:59:42',102,NULL,NULL),
(31,1,'2026-11-18','receipt',1,NULL,'customer',2,120.00,0.00,'INV-00021','Payment against Invoice INV-00021',1,'2026-11-18 11:28:24',115,NULL,NULL),
(33,1,'2026-11-19','receipt',2,NULL,'customer',2,120.00,0.00,'INV-00022','Payment against Invoice INV-00022',1,'2026-11-19 17:41:02',120,NULL,NULL),
(34,1,'2026-11-19','receipt',1,NULL,'customer',2,120.00,0.00,'INV-00023','Direct Invoice Upfront Payment',1,'2026-11-19 17:54:43',125,NULL,59),
(35,1,'2026-11-19','receipt',1,NULL,NULL,NULL,160.00,0.00,'INV-00024','Walk-in cash sale INV-00024',1,'2026-11-19 17:56:35',NULL,NULL,60),
(36,1,'2026-12-14','receipt',1,NULL,NULL,NULL,120.00,0.00,'INV-00026','Walk-in cash sale INV-00026',1,'2026-12-14 17:46:02',NULL,NULL,62),
(37,1,'2026-12-14','receipt',1,NULL,NULL,NULL,120.00,0.00,'INV-00027','Walk-in cash sale INV-00027',1,'2026-12-14 17:46:31',NULL,NULL,63),
(38,1,'2026-12-14','expense',1,11,NULL,NULL,100.00,0.00,NULL,'Expense: General Expenses',1,'2026-12-14 18:00:08',136,NULL,NULL),
(39,1,'2026-12-14','expense',1,158,NULL,NULL,46.00,0.00,NULL,'Expense: Shop Rent',1,'2026-12-14 18:00:27',137,NULL,NULL);
/*!40000 ALTER TABLE `cash_bank_vouchers` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `categories`
--

DROP TABLE IF EXISTS `categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `categories` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint(6) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_categories_company` (`company_id`),
  KEY `fk_categories_parent` (`parent_id`),
  CONSTRAINT `fk_categories_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_categories_parent` FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Product categories with optional nesting';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `categories`
--

LOCK TABLES `categories` WRITE;
/*!40000 ALTER TABLE `categories` DISABLE KEYS */;
INSERT INTO `categories` VALUES
(1,1,NULL,'DRINKS','',1,0,'2026-09-11 10:35:30'),
(2,1,1,'Cold','',1,0,'2026-09-11 10:35:42');
/*!40000 ALTER TABLE `categories` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `chart_of_accounts`
--

DROP TABLE IF EXISTS `chart_of_accounts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `chart_of_accounts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `account_code` varchar(50) NOT NULL,
  `name` varchar(200) NOT NULL,
  `type` enum('Asset','Liability','Equity','Revenue','Expense') NOT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_company_account_code` (`company_id`,`account_code`),
  CONSTRAINT `fk_chart_of_accounts_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=206 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `chart_of_accounts`
--

LOCK TABLES `chart_of_accounts` WRITE;
/*!40000 ALTER TABLE `chart_of_accounts` DISABLE KEYS */;
INSERT INTO `chart_of_accounts` VALUES
(1,1,'1000','Cash on Hand','Asset',1,1),
(2,1,'1010','Bank Account','Asset',1,1),
(3,1,'1200','Accounts Receivable','Asset',1,1),
(4,1,'1300','Inventory','Asset',1,1),
(5,1,'1400','WHT Advance','Asset',1,1),
(6,1,'2000','Accounts Payable','Liability',1,1),
(7,1,'2100','Tax Payable','Liability',1,1),
(8,1,'3000','Owner\'s Equity','Equity',1,1),
(9,1,'4000','Sales Revenue','Revenue',1,1),
(10,1,'5000','Cost of Goods Sold / COGS','Expense',1,1),
(11,1,'6000','General Expenses','Expense',1,1),
(34,1,'1015','Cash in Transit','Asset',1,1),
(35,1,'6100','Sales Returns & Allowances','Expense',1,1),
(36,1,'6200','Purchase Returns & Allowances','Expense',1,1),
(37,1,'6900','Cash Short/Over','Expense',1,1),
(44,1,'5100','Inventory Shrinkage & Loss','Expense',0,1),
(45,1,'6300','Vehicle & Fleet Expense','Expense',0,1),
(90,1,'2150','WHT Payable','Liability',1,1),
(95,1,'3100','Opening Balance Equity','Equity',1,1),
(114,1,'1290','Legacy Walk-in Receivable Suspense','Asset',1,1),
(156,1,'3200','Owner Drawings','Equity',1,1),
(158,1,'6110','Shop Rent','Expense',1,1),
(160,1,'6120','Salaries & Wages','Expense',1,1),
(162,1,'6130','Electricity & Utilities','Expense',1,1),
(164,1,'6140','Freight & Transport','Expense',1,1),
(166,1,'6150','Tea, Stationery & Misc','Expense',1,1),
(174,1,'5110','Inventory Rounding','Expense',1,1),
(178,12,'1000','Cash on Hand','Asset',1,1),
(179,12,'1010','Bank Account','Asset',1,1),
(180,12,'1015','Cash in Transit','Asset',1,1),
(181,12,'1200','Accounts Receivable','Asset',1,1),
(182,12,'1290','Legacy Walk-in Receivable Suspense','Asset',1,1),
(183,12,'1300','Inventory','Asset',1,1),
(184,12,'1400','WHT Advance (Receivable)','Asset',1,1),
(185,12,'2000','Accounts Payable','Liability',1,1),
(186,12,'2100','Tax Payable','Liability',1,1),
(187,12,'2150','WHT Payable','Liability',1,1),
(188,12,'3000','Owner\'s Equity','Equity',1,1),
(189,12,'3100','Opening Balance Equity','Equity',1,1),
(190,12,'3200','Owner Drawings','Equity',1,1),
(191,12,'4000','Sales Revenue','Revenue',1,1),
(192,12,'5000','Cost of Goods Sold / COGS','Expense',1,1),
(193,12,'5100','Inventory Shrinkage & Loss','Expense',1,1),
(194,12,'5110','Inventory Rounding','Expense',1,1),
(195,12,'6000','General Expenses','Expense',1,1),
(196,12,'6110','Shop Rent','Expense',1,1),
(197,12,'6120','Salaries & Wages','Expense',1,1),
(198,12,'6130','Electricity & Utilities','Expense',1,1),
(199,12,'6140','Freight & Transport','Expense',1,1),
(200,12,'6150','Tea, Stationery & Misc','Expense',1,1),
(201,12,'6100','Sales Returns & Allowances','Expense',1,1),
(202,12,'6200','Purchase Returns & Allowances','Expense',1,1),
(203,12,'6300','Vehicle & Fleet Expense','Expense',1,1),
(204,12,'6900','Cash Over/Short','Expense',1,1),
(205,1,'1020','Easypaisa 03164513216','Asset',0,1);
/*!40000 ALTER TABLE `chart_of_accounts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `companies`
--

DROP TABLE IF EXISTS `companies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `companies` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(200) NOT NULL,
  `slug` varchar(100) NOT NULL COMMENT 'URL-safe identifier',
  `email` varchar(180) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `tax_id` varchar(50) DEFAULT NULL,
  `country` varchar(80) DEFAULT 'Pakistan',
  `currency` varchar(10) NOT NULL DEFAULT 'PKR',
  `package_key` varchar(40) DEFAULT NULL COMMENT 'FK-free ref to packages.key for quick reads',
  `logo_path` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `staff_login_disabled` tinyint(1) NOT NULL DEFAULT 0,
  `wht_base` enum('gross','net') NOT NULL DEFAULT 'gross',
  `is_protected` tinyint(1) NOT NULL DEFAULT 0,
  `trial_duration_value` int(11) NOT NULL DEFAULT 14,
  `trial_duration_unit` enum('days','months','years') NOT NULL DEFAULT 'days',
  `expires_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `books_locked_until` date DEFAULT NULL,
  `requested_package` varchar(32) DEFAULT NULL,
  `books_start_date` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_companies_slug` (`slug`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Tenant companies (one per subscription)';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `companies`
--

LOCK TABLES `companies` WRITE;
/*!40000 ALTER TABLE `companies` DISABLE KEYS */;
INSERT INTO `companies` VALUES
(1,'Demo Traders Ltd.','demo-traders-ltd','admin@demotradersltd.com','+92-300-0000001',NULL,NULL,'Pakistan','PKR','tier1',NULL,1,0,'gross',1,0,'days',NULL,'2026-09-10 12:23:15','2026-12-17 14:59:39','2026-11-18',NULL,'2026-11-19'),
(12,'Moiz distribution','moiz-distribution','moiz@gmail.com',NULL,NULL,NULL,'Pakistan','PKR',NULL,NULL,1,0,'gross',0,14,'days','2026-12-28 17:36:28','2026-12-14 17:36:28','2026-12-14 17:41:52',NULL,NULL,NULL);
/*!40000 ALTER TABLE `companies` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `company_features`
--

DROP TABLE IF EXISTS `company_features`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `company_features` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `feature_key` varchar(64) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 0,
  `custom_value` varchar(255) DEFAULT NULL,
  `activated_at` datetime DEFAULT NULL,
  `activated_by` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_company_feature` (`company_id`,`feature_key`),
  CONSTRAINT `fk_company_features_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3582 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `company_features`
--

LOCK TABLES `company_features` WRITE;
/*!40000 ALTER TABLE `company_features` DISABLE KEYS */;
INSERT INTO `company_features` VALUES
(2591,1,'aging_reports',0,NULL,NULL,NULL),
(2593,1,'balance_sheet',0,NULL,NULL,NULL),
(2594,1,'bogo_schemes',0,NULL,NULL,NULL),
(2595,1,'cash_flow_statement',0,NULL,NULL,NULL),
(2596,1,'credit_debit_notes',0,NULL,NULL,NULL),
(2597,1,'credit_limit_enforcement',0,NULL,NULL,NULL),
(2598,1,'customer_360_view',1,NULL,NULL,NULL),
(2601,1,'direct_invoicing',1,NULL,NULL,NULL),
(2602,1,'discount_columns_ui',0,NULL,NULL,NULL),
(2604,1,'ledger_drilldown',0,NULL,NULL,NULL),
(2605,1,'manual_bonus_qty',0,NULL,NULL,NULL),
(2606,1,'pod_gps',0,NULL,NULL,NULL),
(2607,1,'pod_photo',0,NULL,NULL,NULL),
(2608,1,'pod_signature',0,NULL,NULL,NULL),
(2609,1,'purchase_returns',1,NULL,'2026-12-15 15:38:08',NULL),
(2610,1,'quick_purchase',1,NULL,NULL,NULL),
(2611,1,'sales_orders',0,NULL,NULL,NULL),
(2612,1,'sales_returns',1,NULL,NULL,NULL),
(2613,1,'supplier_360_view',1,NULL,NULL,NULL),
(2615,1,'tax_columns_ui',0,NULL,NULL,NULL),
(2616,1,'tax_engine',0,NULL,NULL,NULL),
(2617,1,'territory_tagging',0,NULL,NULL,NULL),
(2618,1,'trial_balance',1,NULL,NULL,NULL),
(2619,1,'warehouse_multi',0,NULL,NULL,NULL),
(2620,1,'stock_adjustments',1,NULL,NULL,NULL),
(2622,1,'wht_deduction',0,NULL,NULL,NULL),
(2628,1,'cash_book',1,NULL,NULL,NULL),
(2630,1,'cashbook_title_label',1,NULL,NULL,NULL),
(2632,1,'day_close_lock',1,NULL,NULL,NULL),
(2634,1,'expenses',1,NULL,NULL,NULL),
(2636,1,'vouchers_full',0,NULL,NULL,NULL),
(2644,1,'allow_negative_stock',0,NULL,NULL,NULL),
(2646,1,'barcode_scanner',1,NULL,NULL,NULL),
(2648,1,'invoice_payment_mode',1,NULL,NULL,NULL),
(2650,1,'print_format_a4',1,NULL,NULL,NULL),
(2652,1,'print_format_a5',1,NULL,NULL,NULL),
(2654,1,'print_format_thermal',1,NULL,NULL,NULL),
(2656,1,'product_labels',1,NULL,NULL,NULL),
(2658,1,'receipt_footer_label',1,NULL,NULL,NULL),
(2660,1,'receipt_header_label',1,NULL,NULL,NULL),
(2662,1,'receipt_print',1,NULL,NULL,NULL),
(2664,1,'whatsapp_share',1,NULL,NULL,NULL),
(2858,1,'bank_accounts',1,NULL,NULL,NULL),
(2860,1,'purchase_orders',0,NULL,NULL,NULL),
(2862,1,'quotations',0,NULL,NULL,NULL),
(2866,1,'packaging_uom',0,NULL,NULL,NULL),
(2869,12,'aging_reports',0,NULL,NULL,NULL),
(2870,12,'allow_negative_stock',0,NULL,NULL,NULL),
(2871,12,'balance_sheet',0,NULL,NULL,NULL),
(2872,12,'bank_accounts',1,NULL,NULL,NULL),
(2873,12,'barcode_scanner',1,NULL,NULL,NULL),
(2874,12,'bogo_schemes',0,NULL,NULL,NULL),
(2875,12,'cash_book',1,NULL,NULL,NULL),
(2876,12,'cash_flow_statement',0,NULL,NULL,NULL),
(2877,12,'cashbook_title_label',1,NULL,NULL,NULL),
(2878,12,'credit_debit_notes',0,NULL,NULL,NULL),
(2879,12,'credit_limit_enforcement',0,NULL,NULL,NULL),
(2880,12,'customer_360_view',1,NULL,NULL,NULL),
(2881,12,'day_close_lock',1,NULL,NULL,NULL),
(2882,12,'direct_invoicing',1,NULL,NULL,NULL),
(2883,12,'discount_columns_ui',0,NULL,NULL,NULL),
(2884,12,'expenses',1,NULL,NULL,NULL),
(2885,12,'invoice_payment_mode',1,NULL,NULL,NULL),
(2886,12,'ledger_drilldown',0,NULL,NULL,NULL),
(2887,12,'manual_bonus_qty',0,NULL,NULL,NULL),
(2888,12,'packaging_uom',0,NULL,NULL,NULL),
(2889,12,'pod_gps',0,NULL,NULL,NULL),
(2890,12,'pod_photo',0,NULL,NULL,NULL),
(2891,12,'pod_signature',0,NULL,NULL,NULL),
(2892,12,'print_format_a4',1,NULL,NULL,NULL),
(2893,12,'print_format_a5',1,NULL,NULL,NULL),
(2894,12,'print_format_thermal',1,NULL,NULL,NULL),
(2895,12,'product_labels',1,NULL,NULL,NULL),
(2896,12,'purchase_orders',0,NULL,NULL,NULL),
(2897,12,'purchase_returns',0,NULL,NULL,NULL),
(2898,12,'quick_purchase',1,NULL,NULL,NULL),
(2899,12,'quotations',0,NULL,NULL,NULL),
(2900,12,'receipt_footer_label',1,NULL,NULL,NULL),
(2901,12,'receipt_header_label',1,NULL,NULL,NULL),
(2902,12,'receipt_print',1,NULL,NULL,NULL),
(2903,12,'sales_orders',0,NULL,NULL,NULL),
(2904,12,'sales_returns',1,NULL,NULL,NULL),
(2905,12,'stock_adjustments',1,NULL,NULL,NULL),
(2906,12,'supplier_360_view',1,NULL,NULL,NULL),
(2907,12,'tax_columns_ui',0,NULL,NULL,NULL),
(2908,12,'tax_engine',0,NULL,NULL,NULL),
(2909,12,'territory_tagging',0,NULL,NULL,NULL),
(2910,12,'trial_balance',1,NULL,NULL,NULL),
(2911,12,'vouchers_full',0,NULL,NULL,NULL),
(2912,12,'warehouse_multi',0,NULL,NULL,NULL),
(2913,12,'whatsapp_share',1,NULL,NULL,NULL),
(2914,12,'wht_deduction',0,NULL,NULL,NULL),
(3576,1,'gate_pass',0,NULL,'2026-12-18 11:09:15',NULL),
(3577,12,'gate_pass',0,NULL,'2026-12-18 11:09:15',NULL),
(3579,1,'warehouse_valuation',0,NULL,'2026-12-18 11:09:15',NULL),
(3580,12,'warehouse_valuation',0,NULL,'2026-12-18 11:09:15',NULL);
/*!40000 ALTER TABLE `company_features` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `company_modules`
--

DROP TABLE IF EXISTS `company_modules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `company_modules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `module_key` varchar(80) NOT NULL COMMENT 'Matches modules.key',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `activated_by` int(10) unsigned DEFAULT NULL,
  `activated_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_company_module` (`company_id`,`module_key`),
  CONSTRAINT `fk_company_modules_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2170 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Enabled feature modules per tenant company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `company_modules`
--

LOCK TABLES `company_modules` WRITE;
/*!40000 ALTER TABLE `company_modules` DISABLE KEYS */;
INSERT INTO `company_modules` VALUES
(26,1,'core',1,1,'2026-09-12 10:36:50'),
(27,1,'products',1,1,'2026-09-12 10:36:50'),
(28,1,'inventory',1,1,'2026-09-12 10:36:50'),
(29,1,'sales',1,1,'2026-09-12 10:36:50'),
(30,1,'tax_discount',0,1,'2026-09-12 10:36:50'),
(31,1,'customers_suppliers',1,1,'2026-09-12 10:36:50'),
(32,1,'accounting_basic',1,1,'2026-09-12 10:55:09'),
(33,1,'accounting_full',0,1,'2026-09-12 10:55:09'),
(34,1,'areas_routes',0,1,'2026-09-12 10:55:09'),
(37,1,'fleet',0,1,'2026-09-12 10:55:09'),
(39,1,'procurement',1,1,'2026-09-12 10:55:09'),
(41,1,'roles_permissions',0,1,'2026-09-12 10:55:09'),
(44,1,'van_sales',0,1,'2026-09-12 10:55:09'),
(1980,12,'core',1,1,'2026-12-14 17:36:28'),
(1981,12,'products',1,1,'2026-12-14 17:36:28'),
(1982,12,'inventory',1,1,'2026-12-14 17:36:28'),
(1983,12,'sales',1,1,'2026-12-14 17:36:28'),
(1984,12,'customers_suppliers',1,1,'2026-12-14 17:36:28'),
(1985,12,'procurement',1,1,'2026-12-14 17:36:28'),
(1986,12,'roles_permissions',0,1,'2026-12-14 17:36:28'),
(1987,12,'accounting_basic',1,1,'2026-12-14 17:36:28'),
(1989,12,'accounting_full',0,1,'2026-12-14 17:41:52'),
(1990,12,'areas_routes',0,1,'2026-12-14 17:41:52'),
(1993,12,'fleet',0,1,'2026-12-14 17:41:52'),
(1999,12,'tax_discount',0,1,'2026-12-14 17:41:52'),
(2000,12,'van_sales',0,1,'2026-12-14 17:41:52');
/*!40000 ALTER TABLE `company_modules` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `credit_debit_notes`
--

DROP TABLE IF EXISTS `credit_debit_notes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `credit_debit_notes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `type` enum('credit_note','debit_note') NOT NULL,
  `entity_type` enum('customer','supplier') NOT NULL,
  `entity_id` int(10) unsigned NOT NULL,
  `reference_number` varchar(50) NOT NULL,
  `note_date` date NOT NULL,
  `amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `reason` text NOT NULL,
  `status` enum('draft','posted','voided') NOT NULL DEFAULT 'posted',
  `offset_account_id` int(10) unsigned NOT NULL,
  `journal_entry_id` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_company_entity` (`company_id`,`entity_type`,`entity_id`),
  KEY `idx_note_date` (`company_id`,`note_date`),
  KEY `idx_offset_account` (`company_id`,`offset_account_id`),
  CONSTRAINT `fk_credit_debit_notes_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Credit and Debit notes against customers and suppliers. journal_entry_id links to General Ledger.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `credit_debit_notes`
--

LOCK TABLES `credit_debit_notes` WRITE;
/*!40000 ALTER TABLE `credit_debit_notes` DISABLE KEYS */;
/*!40000 ALTER TABLE `credit_debit_notes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `customers`
--

DROP TABLE IF EXISTS `customers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `customers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(200) NOT NULL,
  `email` varchar(180) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `area_id` int(10) unsigned DEFAULT NULL,
  `route_id` int(10) unsigned DEFAULT NULL,
  `credit_limit` decimal(14,2) DEFAULT NULL,
  `price_list_id` int(10) unsigned DEFAULT NULL,
  `opening_balance` decimal(14,2) NOT NULL DEFAULT 0.00,
  `balance` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Positive = owes us',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by_booker_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_customers_company` (`company_id`),
  KEY `fk_customers_price_list` (`price_list_id`),
  KEY `fk_cust_area` (`area_id`),
  KEY `fk_cust_route` (`route_id`),
  KEY `fk_customers_booker` (`created_by_booker_id`),
  CONSTRAINT `fk_cust_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cust_route` FOREIGN KEY (`route_id`) REFERENCES `routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_customers_booker` FOREIGN KEY (`created_by_booker_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_customers_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_customers_price_list` FOREIGN KEY (`price_list_id`) REFERENCES `price_lists` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Customer party records per company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `customers`
--

LOCK TABLES `customers` WRITE;
/*!40000 ALTER TABLE `customers` DISABLE KEYS */;
INSERT INTO `customers` VALUES
(1,1,'xyz','xyz@gmail.com','23154','3',2,2,5000.00,NULL,421.30,-503.20,1,NULL,'2026-09-12 11:30:15','2026-12-12 06:55:37'),
(2,1,'test link','testlink@gmail.com',NULL,'4',2,2,NULL,NULL,0.00,440.00,1,7,'2026-09-24 11:30:47','2026-12-15 11:13:45');
/*!40000 ALTER TABLE `customers` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `cycle_count_items`
--

DROP TABLE IF EXISTS `cycle_count_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cycle_count_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `cycle_count_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `expected_qty` decimal(14,4) NOT NULL,
  `counted_qty` decimal(14,4) DEFAULT NULL,
  `variance_qty` decimal(14,4) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `cycle_count_id` (`cycle_count_id`),
  KEY `product_id` (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `cycle_count_items`
--

LOCK TABLES `cycle_count_items` WRITE;
/*!40000 ALTER TABLE `cycle_count_items` DISABLE KEYS */;
INSERT INTO `cycle_count_items` VALUES
(1,1,3,7.0000,7.0000,0.0000),
(2,1,8,0.0000,0.0000,0.0000),
(3,1,9,118.0000,118.0000,0.0000),
(4,1,10,0.0000,10.0000,10.0000);
/*!40000 ALTER TABLE `cycle_count_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `cycle_counts`
--

DROP TABLE IF EXISTS `cycle_counts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cycle_counts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `count_date` date NOT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('draft','counted','adjusted') DEFAULT 'draft',
  `linked_adjustment_id` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `company_id` (`company_id`),
  KEY `warehouse_id` (`warehouse_id`),
  CONSTRAINT `fk_cycle_counts_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `cycle_counts`
--

LOCK TABLES `cycle_counts` WRITE;
/*!40000 ALTER TABLE `cycle_counts` DISABLE KEYS */;
INSERT INTO `cycle_counts` VALUES
(1,1,1,'2026-11-19',NULL,'adjusted',1,1,'2026-11-19 17:50:27');
/*!40000 ALTER TABLE `cycle_counts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `delivery_driver_assignments`
--

DROP TABLE IF EXISTS `delivery_driver_assignments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `delivery_driver_assignments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `driver_id` int(10) unsigned NOT NULL,
  `vehicle_id` int(10) unsigned NOT NULL,
  `area_id` int(10) unsigned NOT NULL,
  `route_id` int(10) unsigned NOT NULL,
  `effective_from` date NOT NULL,
  `effective_to` date DEFAULT NULL,
  `active_lock` tinyint(1) DEFAULT NULL,
  `assigned_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_active_driver` (`driver_id`,`active_lock`),
  UNIQUE KEY `unique_active_vehicle` (`vehicle_id`,`active_lock`),
  KEY `company_id` (`company_id`),
  KEY `assigned_by` (`assigned_by`),
  KEY `fk_dda_area` (`area_id`),
  KEY `fk_dda_route` (`route_id`),
  CONSTRAINT `delivery_driver_assignments_ibfk_1` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `delivery_driver_assignments_ibfk_6` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_dda_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_dda_driver` FOREIGN KEY (`driver_id`) REFERENCES `drivers` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_dda_route` FOREIGN KEY (`route_id`) REFERENCES `routes` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_dda_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `delivery_driver_assignments`
--

LOCK TABLES `delivery_driver_assignments` WRITE;
/*!40000 ALTER TABLE `delivery_driver_assignments` DISABLE KEYS */;
INSERT INTO `delivery_driver_assignments` VALUES
(7,1,1,1,2,2,'2026-09-25','2026-09-29',NULL,1,'2026-09-25 07:48:17'),
(8,1,1,1,1,1,'2026-09-25','2026-09-29',NULL,1,'2026-09-25 07:48:34'),
(9,1,1,1,1,1,'2026-09-28','2026-09-29',1,1,'2026-09-29 23:51:46');
/*!40000 ALTER TABLE `delivery_driver_assignments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `discount_profiles`
--

DROP TABLE IF EXISTS `discount_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `discount_profiles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `side` enum('purchase','sale') NOT NULL DEFAULT 'sale',
  `standard_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `extra_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_disc_company_side` (`company_id`,`side`),
  CONSTRAINT `fk_disc_prof_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Discount profiles per company, split by purchase/sale side';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `discount_profiles`
--

LOCK TABLES `discount_profiles` WRITE;
/*!40000 ALTER TABLE `discount_profiles` DISABLE KEYS */;
INSERT INTO `discount_profiles` VALUES
(1,1,'st','sale',10.00,5.00,0,1,'2026-09-11 10:36:33'),
(2,1,'p.dsc','purchase',15.00,7.00,0,1,'2026-09-11 11:36:24');
/*!40000 ALTER TABLE `discount_profiles` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `discount_schemes`
--

DROP TABLE IF EXISTS `discount_schemes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `discount_schemes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `rule_type` varchar(50) NOT NULL DEFAULT 'bogo_qty',
  `product_id` int(11) DEFAULT NULL,
  `category_id` int(11) DEFAULT NULL,
  `threshold_qty` decimal(14,4) NOT NULL,
  `reward_bonus_qty` decimal(14,4) NOT NULL,
  `reward_product_id` int(11) DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_schemes_company` (`company_id`),
  KEY `idx_schemes_lookup` (`company_id`,`is_active`,`rule_type`),
  CONSTRAINT `fk_discount_schemes_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `discount_schemes`
--

LOCK TABLES `discount_schemes` WRITE;
/*!40000 ALTER TABLE `discount_schemes` DISABLE KEYS */;
INSERT INTO `discount_schemes` VALUES
(1,1,'test','bogo_qty',3,NULL,12.0000,1.0000,NULL,'2026-09-16','2026-09-18',1,'2026-09-16 10:50:04'),
(2,1,'test2','bogo_qty',3,NULL,12.0000,1.0000,NULL,'2026-09-19','2026-09-20',1,'2026-09-19 07:32:58');
/*!40000 ALTER TABLE `discount_schemes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `document_sequences`
--

DROP TABLE IF EXISTS `document_sequences`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `document_sequences` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `doc_type` varchar(60) NOT NULL COMMENT 'e.g. invoice, purchase_order',
  `prefix` varchar(20) DEFAULT '',
  `last_number` int(10) unsigned NOT NULL DEFAULT 0,
  `pad_length` tinyint(4) NOT NULL DEFAULT 5,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_docseq_company_type` (`company_id`,`doc_type`),
  CONSTRAINT `fk_docseq_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=28 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Auto-incrementing document number sequences per company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `document_sequences`
--

LOCK TABLES `document_sequences` WRITE;
/*!40000 ALTER TABLE `document_sequences` DISABLE KEYS */;
INSERT INTO `document_sequences` VALUES
(1,1,'invoice','INV-',30,5,'2026-12-15 11:13:44'),
(3,1,'sku','SKU-',6,4,'2026-11-19 17:45:57'),
(20,1,'purchase_return','PRN-',5,5,'2026-11-17 12:41:49'),
(26,12,'invoice','INV-',0,5,'2026-12-14 17:36:28'),
(27,12,'sku','SKU-',0,4,'2026-12-14 17:36:28');
/*!40000 ALTER TABLE `document_sequences` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `drivers`
--

DROP TABLE IF EXISTS `drivers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `drivers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `license_number` varchar(100) DEFAULT NULL,
  `license_expiry` date DEFAULT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `linked_user_id` int(10) unsigned DEFAULT NULL,
  `active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `company_id` (`company_id`),
  KEY `linked_user_id` (`linked_user_id`),
  CONSTRAINT `drivers_ibfk_1` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `drivers_ibfk_2` FOREIGN KEY (`linked_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `drivers`
--

LOCK TABLES `drivers` WRITE;
/*!40000 ALTER TABLE `drivers` DISABLE KEYS */;
INSERT INTO `drivers` VALUES
(1,1,'test driver1',NULL,NULL,'12345',NULL,1,'2026-09-25 07:24:51');
/*!40000 ALTER TABLE `drivers` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `feature_flags`
--

DROP TABLE IF EXISTS `feature_flags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `feature_flags` (
  `feature_key` varchar(64) NOT NULL,
  `module_key` varchar(64) NOT NULL,
  `requires_module` varchar(64) DEFAULT NULL,
  `category` enum('feature','ledger','ui_element','label','report','preset') NOT NULL DEFAULT 'feature',
  `requires_flag` varchar(64) DEFAULT NULL,
  `default_value` varchar(255) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `description` text DEFAULT NULL,
  `default_tier` tinyint(4) NOT NULL,
  PRIMARY KEY (`feature_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `feature_flags`
--

LOCK TABLES `feature_flags` WRITE;
/*!40000 ALTER TABLE `feature_flags` DISABLE KEYS */;
INSERT INTO `feature_flags` VALUES
('aging_reports','accounting_full',NULL,'report',NULL,NULL,'AR/AP Aging Reports',NULL,3),
('allow_negative_stock','inventory','inventory','preset',NULL,NULL,'Allow Negative Stock','Opt-in: lets stock fall below zero. OFF by default.',3),
('balance_sheet','accounting_basic',NULL,'report',NULL,NULL,'Balance Sheet Report','Access to the Balance Sheet (Assets vs Liabilities + Equity) report',3),
('bank_accounts','accounting_basic','accounting_basic','feature',NULL,NULL,'Banks & Mobile Wallets','Multiple bank / wallet accounts (102x) with opening balances and ledgers.',1),
('barcode_scanner','sales','sales','preset',NULL,NULL,'Barcode Scanner','Keyboard-wedge barcode scanning on products and New Invoice.',1),
('bogo_schemes','sales',NULL,'feature',NULL,NULL,'Bonus & Discount Schemes Engine','BOGO and Volume Schemes',2),
('cash_book','accounting_basic','accounting_basic','feature',NULL,NULL,'Cash Book','Daily cash book, physical cash count and over/short.',1),
('cash_flow_statement','accounting_full',NULL,'report',NULL,NULL,'Cash Flow Statement','Access to the Cash Flow Statement report (Tier 3 Full Accounting)',3),
('cashbook_title_label','accounting_basic','accounting_basic','label','cash_book','Cash Book','Cash Book Screen Title','Configurable heading of the Cash Book screen.',1),
('credit_debit_notes','accounting_full',NULL,'feature',NULL,NULL,'Credit & Debit Notes',NULL,3),
('credit_limit_enforcement','customers_suppliers',NULL,'feature',NULL,NULL,'Credit Limit Enforcement','Enables hard blocking of sales that exceed limits',2),
('customer_360_view','customers_suppliers',NULL,'ledger',NULL,NULL,'Customer Ledger','Enables chronological customer ledger timeline',1),
('day_close_lock','core',NULL,'feature',NULL,NULL,'Day Close / Period Lock','Owner can lock books through a date (companies.books_locked_until).',1),
('direct_invoicing','sales',NULL,'feature',NULL,NULL,'Allow Direct Invoicing','Tier 1 direct invoicing access',1),
('discount_columns_ui','tax_discount',NULL,'ui_element',NULL,NULL,'Discount Columns','Show Standard and Extra discount percentage columns',2),
('expenses','accounting_basic','accounting_basic','feature',NULL,NULL,'Expense Management','Daily shop expense entry (Dr 6xxx / Cr Cash or Bank).',1),
('gate_pass','inventory','sales','feature',NULL,NULL,'Delivery Gate Passes','Invoice-backed gate pass / challan, loading sheet, godown picking summary, packing list and pending passes. Operational only: posts no journal and no stock movement.',2),
('invoice_payment_mode','sales','sales','preset',NULL,NULL,'Invoice Payment Mode (Cash / Bank / Credit)','Payment mode dropdown on New Invoice.',1),
('ledger_drilldown','accounting_full',NULL,'report',NULL,NULL,'Ledger Drilldown','Allows clicking account heads in financial reports to view detailed GL lines',3),
('manual_bonus_qty','sales',NULL,'ui_element',NULL,NULL,'Manual Bonus Qty Column','Allow manual entry of free/bonus quantities on lines',2),
('packaging_uom','products',NULL,'feature',NULL,NULL,'Packaging Units (Box / Carton)','Pack UoM, packaging factor and price basis on the product form. Stored pack data is kept when OFF; stock always moves in base units.',2),
('pod_gps','fleet',NULL,'feature',NULL,NULL,'GPS Location Capture','Capture GPS coordinates at stop settlement',3),
('pod_photo','fleet',NULL,'feature',NULL,NULL,'Delivery Photo Evidence','Capture product drop-off photo via camera',3),
('pod_signature','fleet',NULL,'feature',NULL,NULL,'Digital Signature POD','Require customer digital signature on delivery',3),
('print_format_a4','sales','sales','preset','receipt_print',NULL,'Print Format: A4','Full-page A4 commercial / tax invoice layout.',1),
('print_format_a5','sales','sales','preset','receipt_print',NULL,'Print Format: A5','Compact half-page A5 shop invoice.',1),
('print_format_thermal','sales','sales','preset','receipt_print',NULL,'Print Format: 80mm Thermal','80 mm thermal receipt slip.',1),
('product_labels','products','products','feature',NULL,NULL,'Product Labels & Barcodes','Barcode numbers on products and the Labels printing page.',1),
('purchase_orders','procurement','procurement','feature',NULL,NULL,'Purchase Orders','Purchase order create / approve / receive and the Purchase Orders list.',2),
('purchase_returns','procurement',NULL,'feature',NULL,NULL,'Purchase Returns',NULL,1),
('quick_purchase','procurement',NULL,'feature',NULL,NULL,'Allow Quick Purchases (Direct Entry)','Permits direct-entry quick purchases alongside formal Purchase Orders.',1),
('quotations','sales','sales','feature',NULL,NULL,'Quotations','Customer quotations (and Quotation → Sales Order conversion with Sales Orders ON).',2),
('receipt_footer_label','sales','sales','label','receipt_print','Thank you for your business!','Receipt Footer Message','Printed at the bottom of every invoice / receipt.',1),
('receipt_header_label','sales','sales','label','receipt_print','','Receipt Header (address / tagline)','Printed under the company name.',1),
('receipt_print','sales','sales','feature',NULL,NULL,'Invoice / Receipt Printing','Master switch for printable invoices and receipts.',1),
('sales_orders','sales',NULL,'feature',NULL,NULL,'Sales Orders','Enables formal quotation, sales order, and partial fulfillment workflow.',2),
('sales_returns','sales',NULL,'feature',NULL,NULL,'Sales Returns','Process post-delivery and manual sales returns',1),
('stock_adjustments','inventory',NULL,'feature',NULL,NULL,'Stock Adjustments','Reason-coded breakage/expiry/shrinkage adjustments and cycle counts (1300 vs 5100). Available in every tier.',1),
('supplier_360_view','customers_suppliers',NULL,'ledger',NULL,NULL,'Supplier Ledger','Enables chronological supplier ledger timeline',1),
('tax_columns_ui','tax_discount',NULL,'ui_element',NULL,NULL,'Tax Calculation Columns','Show GST, FT, and WHT columns in transaction grids',2),
('tax_engine','procurement',NULL,'feature',NULL,NULL,'Advanced Tax Engine',NULL,3),
('territory_tagging','customers_suppliers','areas_routes','ui_element',NULL,NULL,'Territory Tagging','Enable Area and Route assignment on customer and supplier forms',2),
('trial_balance','accounting_basic',NULL,'report',NULL,NULL,'Trial Balance','Access to Trial Balance reports',1),
('vouchers_full','accounting_basic','accounting_basic','feature',NULL,NULL,'Contra, Drawings & Journal','Cash<->Bank contra, owner drawings and owner manual journal vouchers.',2),
('warehouse_multi','inventory',NULL,'feature',NULL,NULL,'Multi-Warehouse & Transfers','Enable multiple warehouses, bin tagging, and stock transfers',2),
('warehouse_valuation','inventory',NULL,'report','warehouse_multi',NULL,'Per-Warehouse Stock Valuation','Stock valuation grouped by warehouse (avg cost), reconciled to GL 1300 and the stock ledger. Requires Multiple Warehouses.',2),
('whatsapp_share','sales','sales','feature',NULL,NULL,'WhatsApp Sharing','wa.me sharing of invoices and statements via signed public links.',1),
('wht_deduction','tax_discount','tax_discount','feature',NULL,NULL,'WHT Deduction on Receipts','Withholding-tax field on customer receipts (Dr 1400 WHT Advance).',2);
/*!40000 ALTER TABLE `feature_flags` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `form_nonces`
--

DROP TABLE IF EXISTS `form_nonces`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `form_nonces` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `nonce` char(32) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_form_nonce` (`company_id`,`nonce`),
  KEY `idx_form_nonce_created` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `form_nonces`
--

LOCK TABLES `form_nonces` WRITE;
/*!40000 ALTER TABLE `form_nonces` DISABLE KEYS */;
INSERT INTO `form_nonces` VALUES
(1,1,'23686e092d755222b0604ef75150c7a3','2026-12-14 17:46:02'),
(2,1,'24e5fc9d3aaecb1dc81bed334728d3b2','2026-12-14 17:46:31'),
(3,1,'bd834d6f6bfb129a6481e0f0b4000365','2026-12-14 17:47:15'),
(4,1,'471424fb169534bc39eda5ba9f9d9ad0','2026-12-15 10:34:19'),
(5,1,'86a6a9fbe543b73fd905a390bc4a5752','2026-12-15 11:13:44'),
(6,1,'a94602065751a259aec16cd6d2e505e0','2026-12-15 17:43:46'),
(7,1,'0ea43b6a641d16230fd5c0c54a1d5cc5','2026-12-15 17:44:10');
/*!40000 ALTER TABLE `form_nonces` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `gate_pass_items`
--

DROP TABLE IF EXISTS `gate_pass_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `gate_pass_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `gate_pass_id` int(10) unsigned NOT NULL,
  `invoice_id` int(10) unsigned NOT NULL,
  `active_lock` tinyint(1) DEFAULT 1 COMMENT '1 while the pass is issued/dispatched; NULL once delivered/cancelled',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gpi_gp_inv` (`gate_pass_id`,`invoice_id`),
  UNIQUE KEY `uq_gpi_active_inv` (`invoice_id`,`active_lock`),
  KEY `idx_gpi_company_inv` (`company_id`,`invoice_id`),
  CONSTRAINT `fk_gpi_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`),
  CONSTRAINT `fk_gpi_gate_pass` FOREIGN KEY (`gate_pass_id`) REFERENCES `gate_passes` (`id`),
  CONSTRAINT `fk_gpi_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='v13.7 B1: invoices on a gate pass; uq_gpi_active_inv allows one open pass per invoice';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `gate_pass_items`
--

LOCK TABLES `gate_pass_items` WRITE;
/*!40000 ALTER TABLE `gate_pass_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `gate_pass_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `gate_passes`
--

DROP TABLE IF EXISTS `gate_passes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `gate_passes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `gp_number` varchar(32) NOT NULL,
  `gp_date` date NOT NULL,
  `status` enum('issued','dispatched','delivered','cancelled') NOT NULL DEFAULT 'issued',
  `driver_name` varchar(120) DEFAULT NULL,
  `vehicle_no` varchar(60) DEFAULT NULL,
  `receiver_name` varchar(120) DEFAULT NULL,
  `vehicle_id` int(10) unsigned DEFAULT NULL,
  `driver_id` int(10) unsigned DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `dispatched_by` int(10) unsigned DEFAULT NULL,
  `dispatched_at` datetime DEFAULT NULL,
  `delivered_by` int(10) unsigned DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `cancelled_by` int(10) unsigned DEFAULT NULL,
  `cancelled_at` datetime DEFAULT NULL,
  `cancel_reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gp_company_no` (`company_id`,`gp_number`),
  KEY `idx_gp_company_status_date` (`company_id`,`status`,`gp_date`),
  KEY `idx_gp_company_wh_status` (`company_id`,`warehouse_id`,`status`),
  KEY `idx_gp_warehouse` (`warehouse_id`),
  KEY `idx_gp_vehicle` (`vehicle_id`),
  KEY `idx_gp_driver` (`driver_id`),
  KEY `idx_gp_created_by` (`created_by`),
  CONSTRAINT `fk_gp_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`),
  CONSTRAINT `fk_gp_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_gp_driver` FOREIGN KEY (`driver_id`) REFERENCES `drivers` (`id`),
  CONSTRAINT `fk_gp_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`id`),
  CONSTRAINT `fk_gp_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='v13.7 B1: invoice-backed delivery gate passes (operational only: no journals, no stock movement)';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `gate_passes`
--

LOCK TABLES `gate_passes` WRITE;
/*!40000 ALTER TABLE `gate_passes` DISABLE KEYS */;
/*!40000 ALTER TABLE `gate_passes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `invoice_items`
--

DROP TABLE IF EXISTS `invoice_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoice_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned NOT NULL,
  `sales_order_item_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `uom_id` int(10) unsigned DEFAULT NULL,
  `qty` decimal(14,4) NOT NULL,
  `bonus_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `returned_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `returned_bonus_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `bonus_uom_id` int(11) DEFAULT NULL,
  `standard_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Snapshot of discount_profile.standard_discount_percent at sale time',
  `extra_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Snapshot of discount_profile.extra_discount_percent at sale time',
  `gst_percent` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Snapshot of tax_profile.gst_percent at sale time',
  `further_tax_percent` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Snapshot of tax_profile.further_tax_percent at sale time',
  `wht_percent` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Snapshot of tax_profile.wht_percent at sale time (WHT is deductive)',
  `unit_price` decimal(14,4) NOT NULL,
  `discount_pct` decimal(6,3) NOT NULL DEFAULT 0.000,
  `tax_rate` decimal(6,3) NOT NULL DEFAULT 0.000,
  `line_total` decimal(14,2) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_items_invoice` (`invoice_id`),
  KEY `fk_items_product` (`product_id`),
  KEY `fk_items_uom` (`uom_id`),
  CONSTRAINT `fk_items_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_items_uom` FOREIGN KEY (`uom_id`) REFERENCES `units_of_measure` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=68 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Line items of a sales invoice';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `invoice_items`
--

LOCK TABLES `invoice_items` WRITE;
/*!40000 ALTER TABLE `invoice_items` DISABLE KEYS */;
INSERT INTO `invoice_items` VALUES
(1,1,NULL,3,'cola',1,25.0000,3.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,261.38,'2026-09-11 12:56:26'),
(2,3,2,3,'cola',1,12.0000,1.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,1505.52,'2026-09-16 17:53:39'),
(3,4,1,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-18 10:27:26'),
(4,5,5,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,10.46,'2026-09-18 11:23:32'),
(5,6,6,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,10.46,'2026-09-18 11:24:11'),
(13,10,13,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,10.46,'2026-09-18 17:12:21'),
(14,11,14,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,10.46,'2026-09-18 17:15:14'),
(15,12,15,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,10.46,'2026-09-18 17:21:36'),
(16,13,16,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,10.46,'2026-09-18 17:25:23'),
(17,14,17,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,0.8333,0.000,0.000,0.88,'2026-09-18 17:40:28'),
(18,15,18,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,0.8333,0.000,0.000,0.88,'2026-09-18 17:41:40'),
(19,16,19,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,10.52,'2026-09-18 17:46:46'),
(20,17,20,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,10.52,'2026-09-18 17:52:49'),
(21,19,21,3,'cola',1,12.0000,1.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,126.20,'2026-09-19 12:33:39'),
(22,20,22,3,'cola',1,12.0000,1.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,10.0000,0.000,0.000,126.20,'2026-09-19 12:42:17'),
(23,22,NULL,3,'cola',NULL,1.0000,0.0000,0.0000,0.0000,NULL,0.00,0.00,0.00,0.00,0.00,100.0000,0.000,0.000,100.00,'2026-09-19 14:48:53'),
(24,23,23,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-19 17:39:12'),
(25,24,24,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-19 17:39:58'),
(26,25,25,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 11:31:32'),
(27,26,26,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 11:35:25'),
(28,27,27,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 11:41:09'),
(29,28,28,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 12:53:29'),
(30,29,29,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 13:04:16'),
(31,30,30,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 13:19:10'),
(32,31,31,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 17:02:25'),
(33,32,32,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 17:10:35'),
(34,33,33,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 17:50:21'),
(35,34,34,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,126.20,'2026-09-24 17:50:32'),
(38,37,35,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-27 05:04:55'),
(39,38,36,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-27 05:44:46'),
(40,39,37,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-27 05:46:13'),
(41,40,38,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-28 23:12:47'),
(42,41,39,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-28 23:46:32'),
(43,42,40,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-28 23:46:52'),
(44,43,41,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-28 23:55:46'),
(45,44,42,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-28 23:56:19'),
(46,45,43,3,'cola',1,1.0000,0.0000,0.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-29 00:06:44'),
(47,46,44,3,'cola',1,1.0000,0.0000,1.0000,0.0000,NULL,10.00,5.00,18.00,5.00,0.20,120.0000,0.000,0.000,125.46,'2026-09-29 00:06:52'),
(48,47,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-10-01 15:30:27'),
(49,48,NULL,9,'lays',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-10-01 15:36:23'),
(50,49,NULL,9,'lays',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-10-01 15:39:07'),
(51,50,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-10-01 16:09:41'),
(52,51,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-10-01 16:49:20'),
(53,52,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-10-01 16:57:14'),
(54,53,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-10-01 11:59:38'),
(55,54,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-11-18 11:27:44'),
(56,55,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-11-18 11:28:10'),
(57,58,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-11-19 11:38:13'),
(58,59,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-11-19 17:54:43'),
(59,60,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-11-19 17:56:35'),
(60,60,NULL,10,'Kurkuray',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,40.0000,0.000,0.000,40.00,'2026-11-19 17:56:35'),
(61,61,NULL,10,'Kurkuray',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,40.0000,0.000,0.000,40.00,'2026-11-19 17:57:24'),
(62,61,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-11-19 17:57:24'),
(63,62,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-12-14 17:46:02'),
(64,63,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-12-14 17:46:31'),
(65,64,NULL,3,'cola',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,120.0000,0.000,0.000,120.00,'2026-12-14 17:47:15'),
(66,65,NULL,10,'Kurkuray',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,40.0000,0.000,0.000,40.00,'2026-12-15 10:34:19'),
(67,66,NULL,10,'Kurkuray',1,1.0000,0.0000,0.0000,0.0000,1,0.00,0.00,0.00,0.00,0.00,40.0000,0.000,0.000,40.00,'2026-12-15 11:13:44');
/*!40000 ALTER TABLE `invoice_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `invoices`
--

DROP TABLE IF EXISTS `invoices`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `invoices` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `branch_id` int(10) unsigned DEFAULT NULL,
  `warehouse_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `sales_order_id` int(10) unsigned DEFAULT NULL,
  `invoice_number` varchar(40) NOT NULL,
  `invoice_date` date NOT NULL,
  `due_date` date DEFAULT NULL,
  `status` enum('draft','confirmed','partial','paid','void') NOT NULL DEFAULT 'draft',
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `tax_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `wht_amount` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Total WHT deducted from this invoice (deductive, buyer pays to govt)',
  `amount_paid` decimal(14,2) NOT NULL DEFAULT 0.00,
  `credited_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `balance_due` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'total_amount - wht_amount - amount_paid; updated on each payment',
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `area_id` int(10) unsigned DEFAULT NULL,
  `route_id` int(10) unsigned DEFAULT NULL,
  `booker_id` int(10) unsigned DEFAULT NULL,
  `delivery_status` enum('pending_delivery','on_manifest','delivered','partially_delivered','returned','cancelled') DEFAULT 'pending_delivery',
  `payment_mode` enum('cash','bank','credit') DEFAULT NULL,
  `bank_account_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_number_company` (`company_id`,`invoice_number`),
  KEY `idx_invoices_customer` (`customer_id`),
  KEY `idx_invoices_date` (`invoice_date`),
  KEY `fk_invoices_branch` (`branch_id`),
  KEY `fk_invoices_warehouse` (`warehouse_id`),
  KEY `idx_invoices_sales_order_id` (`sales_order_id`),
  KEY `fk_inv_bank_account` (`bank_account_id`),
  KEY `idx_inv_company_date` (`company_id`,`invoice_date`),
  CONSTRAINT `fk_inv_bank_account` FOREIGN KEY (`bank_account_id`) REFERENCES `bank_accounts` (`id`),
  CONSTRAINT `fk_invoices_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_invoices_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_invoices_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_invoices_sales_order` FOREIGN KEY (`sales_order_id`) REFERENCES `sales_orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_invoices_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=67 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Sales invoices';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `invoices`
--

LOCK TABLES `invoices` WRITE;
/*!40000 ALTER TABLE `invoices` DISABLE KEYS */;
INSERT INTO `invoices` VALUES
(1,1,1,1,NULL,NULL,'INV-00001','2026-09-11','2026-10-11','paid',212.50,48.88,37.50,261.38,0.52,260.86,0.00,0.00,'test',1,'2026-09-11 12:56:26','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(3,1,1,1,1,2,'INV-20260916-046','2026-09-16','2026-09-23','paid',1224.00,281.52,216.00,1505.52,3.01,1502.51,0.00,0.00,'',1,'2026-09-16 17:53:39','2026-09-27 05:21:45',2,2,NULL,'delivered',NULL,NULL),
(4,1,1,1,1,1,'INV-20260918-913','2026-09-18','2026-09-25','paid',102.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-18 10:27:26','2026-09-27 05:21:45',2,2,NULL,'delivered',NULL,NULL),
(5,1,1,1,NULL,5,'INV-20260918-264','2026-09-18','2026-09-25','paid',8.50,1.96,1.50,10.46,0.02,10.44,0.00,0.00,'',1,'2026-09-18 11:23:32','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(6,1,1,1,NULL,6,'INV-20260918-489','2026-09-18','2026-09-25','paid',8.50,1.96,1.50,10.46,0.02,10.44,0.00,0.00,'',1,'2026-09-18 11:24:11','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(10,1,1,1,1,9,'INV-20260918-472','2026-09-18','2026-09-25','paid',10.00,1.97,1.45,10.52,0.00,10.52,0.00,0.00,'',1,'2026-09-18 17:12:21','2026-09-27 05:21:45',2,2,NULL,'delivered',NULL,NULL),
(11,1,1,1,1,10,'INV-20260918-513','2026-09-18','2026-09-25','paid',10.00,1.97,1.45,10.52,0.00,10.52,0.00,0.00,'',1,'2026-09-18 17:15:14','2026-09-27 05:21:45',2,2,NULL,'delivered',NULL,NULL),
(12,1,1,1,1,11,'INV-20260918-606','2026-09-18','2026-09-25','paid',10.00,1.97,1.45,10.52,0.00,10.52,0.00,0.00,'',1,'2026-09-18 17:21:36','2026-09-27 05:21:45',2,2,NULL,'delivered',NULL,NULL),
(13,1,1,1,1,12,'INV-20260918-073','2026-09-18','2026-09-25','paid',10.00,1.97,1.45,10.52,0.00,10.52,0.00,0.00,'',1,'2026-09-18 17:25:23','2026-09-27 05:21:45',2,2,NULL,'delivered',NULL,NULL),
(14,1,1,1,1,13,'INV-20260918-732','2026-09-18','2026-09-25','paid',0.83,0.16,0.12,0.88,0.00,0.88,0.00,0.00,'',1,'2026-09-18 17:40:28','2026-09-27 05:21:45',2,2,NULL,'delivered',NULL,NULL),
(15,1,1,1,NULL,14,'INV-20260918-479','2026-09-18','2026-09-25','paid',0.83,0.16,0.12,0.88,0.00,0.88,0.00,0.00,'',1,'2026-09-18 17:41:40','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(16,1,1,1,NULL,15,'INV-20260918-863','2026-09-18','2026-09-25','paid',10.00,1.97,1.45,10.52,0.00,10.52,0.00,0.00,'',1,'2026-09-18 17:46:46','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(17,1,1,1,NULL,16,'INV-20260918-242','2026-09-18','2026-09-25','paid',10.00,1.97,1.45,10.52,0.02,10.50,0.00,0.00,'',1,'2026-09-18 17:52:49','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(18,1,NULL,NULL,1,NULL,'INV-TEST-001','2026-09-19',NULL,'paid',100.00,0.00,0.00,100.00,0.00,100.00,0.00,0.00,NULL,1,'2026-09-19 12:25:33','2026-09-27 05:22:50',2,2,NULL,'pending_delivery',NULL,NULL),
(19,1,1,1,NULL,17,'INV-20260919-440','2026-09-19','2026-09-26','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-19 12:33:39','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(20,1,1,1,NULL,18,'INV-20260919-707','2026-09-19','2026-09-26','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-19 12:42:17','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(21,1,NULL,NULL,1,NULL,'INV-TIER2-TEST','2026-09-19',NULL,'void',500.00,50.00,0.00,550.00,0.00,50.00,0.00,0.00,NULL,1,'2026-09-19 13:18:52','2026-11-17 12:41:48',2,2,NULL,'cancelled',NULL,NULL),
(22,1,1,1,1,NULL,'INV-00002','2026-09-19',NULL,'void',100.00,0.00,0.00,100.00,0.00,0.00,0.00,0.00,NULL,1,'2026-09-19 14:48:53','2026-11-17 12:41:48',2,2,NULL,'cancelled',NULL,NULL),
(23,1,1,1,NULL,19,'INV-20260919-185','2026-09-19','2026-09-26','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-19 17:39:12','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(24,1,1,1,NULL,20,'INV-20260919-602','2026-09-19','2026-09-26','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-19 17:39:58','2026-09-27 05:21:45',NULL,NULL,NULL,'delivered',NULL,NULL),
(25,1,1,1,2,21,'INV-20260924-094','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 11:31:32','2026-09-28 23:41:23',1,1,NULL,'delivered',NULL,NULL),
(26,1,1,1,2,22,'INV-20260924-710','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 11:35:25','2026-09-27 05:21:45',1,1,NULL,'delivered',NULL,NULL),
(27,1,1,1,2,23,'INV-20260924-603','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 11:41:09','2026-09-27 05:21:45',1,1,NULL,'delivered',NULL,NULL),
(28,1,1,1,2,24,'INV-20260924-484','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 12:53:29','2026-09-27 05:21:45',1,1,NULL,'delivered',NULL,NULL),
(29,1,1,1,2,25,'INV-20260924-947','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 13:04:16','2026-09-27 05:21:45',1,1,NULL,'delivered',NULL,NULL),
(30,1,1,1,2,26,'INV-20260924-010','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 13:19:10','2026-09-27 05:21:45',1,1,NULL,'delivered',NULL,NULL),
(31,1,1,1,2,27,'INV-20260924-149','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 17:02:25','2026-09-27 05:21:45',1,1,NULL,'delivered',NULL,NULL),
(32,1,1,1,2,28,'INV-20260924-041','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 17:10:35','2026-09-27 05:21:45',1,2,7,'delivered',NULL,NULL),
(33,1,1,1,2,29,'INV-20260924-416','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 17:50:21','2026-09-27 05:21:45',1,2,7,'delivered',NULL,NULL),
(34,1,1,1,2,30,'INV-20260924-061','2026-09-24','2026-10-01','paid',120.00,23.60,17.40,126.20,0.25,125.95,0.00,0.00,'',1,'2026-09-24 17:50:32','2026-09-27 05:21:45',1,2,7,'delivered',NULL,NULL),
(37,1,1,1,2,31,'INV-00003','2026-09-27','2026-10-04','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-27 05:04:55','2026-09-27 05:21:45',1,1,1,'delivered',NULL,NULL),
(38,1,1,1,2,32,'INV-00004','2026-09-27','2026-10-04','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-27 05:44:46','2026-09-27 05:44:55',1,2,7,'pending_delivery',NULL,NULL),
(39,1,1,1,1,33,'INV-00005','2026-09-27','2026-10-04','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-27 05:46:13','2026-09-27 05:46:15',2,2,1,'pending_delivery',NULL,NULL),
(40,1,1,1,1,34,'INV-00006','2026-09-28','2026-10-05','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-28 23:12:47','2026-09-28 23:42:22',2,2,1,'delivered',NULL,NULL),
(41,1,1,1,1,35,'INV-00007','2026-09-28','2026-10-05','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-28 23:46:32','2026-09-28 23:46:34',2,2,1,'pending_delivery',NULL,NULL),
(42,1,1,1,1,36,'INV-00008','2026-09-28','2026-10-05','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-28 23:46:52','2026-09-29 00:05:52',2,2,1,'delivered',NULL,NULL),
(43,1,1,1,NULL,37,'INV-00009','2026-09-28','2026-10-05','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-28 23:55:46','2026-09-28 23:56:07',NULL,NULL,1,'pending_delivery',NULL,NULL),
(44,1,1,1,1,38,'INV-00010','2026-09-28','2026-10-05','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-28 23:56:19','2026-09-29 00:05:52',2,2,1,'delivered',NULL,NULL),
(45,1,1,1,2,39,'INV-00011','2026-09-29','2026-10-06','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-29 00:06:44','2026-09-29 00:24:42',2,2,1,'delivered',NULL,NULL),
(46,1,1,1,1,40,'INV-00012','2026-09-29','2026-10-06','paid',120.00,23.46,18.00,125.46,0.25,125.21,0.00,0.00,'',1,'2026-09-29 00:06:52','2026-09-29 03:18:44',2,2,1,'delivered',NULL,NULL),
(47,1,1,1,NULL,NULL,'INV-00013','2026-10-01','2026-10-31','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-10-01 15:30:27','2026-10-01 15:33:21',NULL,NULL,1,'pending_delivery',NULL,NULL),
(48,1,1,1,NULL,NULL,'INV-00014','2026-10-01','2026-10-31','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-10-01 15:36:23','2026-10-01 15:37:23',NULL,NULL,1,'pending_delivery',NULL,NULL),
(49,1,1,1,NULL,NULL,'INV-00015','2026-10-01','2026-10-31','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-10-01 15:39:07','2026-10-01 15:42:59',NULL,NULL,1,'pending_delivery',NULL,NULL),
(50,1,1,1,NULL,NULL,'INV-00016','2026-10-01','2026-10-31','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-10-01 16:09:41','2026-10-01 16:09:48',NULL,NULL,1,'pending_delivery',NULL,NULL),
(51,1,1,1,NULL,NULL,'INV-00017','2026-10-01','2026-10-31','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-10-01 16:49:20','2026-10-01 16:49:23',NULL,NULL,1,'pending_delivery',NULL,NULL),
(52,1,1,1,NULL,NULL,'INV-00018','2026-10-01','2026-10-31','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-10-01 16:57:14','2026-10-01 16:57:21',NULL,NULL,1,'pending_delivery',NULL,NULL),
(53,1,1,1,NULL,NULL,'INV-00019','2026-10-01','2026-10-31','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-10-01 11:59:38','2026-10-01 11:59:42',NULL,NULL,1,'pending_delivery',NULL,NULL),
(54,1,1,1,NULL,NULL,'INV-00020','2026-11-18','2026-12-18','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-11-18 11:27:44','2026-11-18 11:27:44',NULL,NULL,1,'pending_delivery',NULL,NULL),
(55,1,1,1,2,NULL,'INV-00021','2026-11-18','2026-12-18','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-11-18 11:28:10','2026-11-18 11:28:24',2,2,1,'pending_delivery',NULL,NULL),
(58,1,1,1,2,NULL,'INV-00022','2026-11-19','2026-12-19','confirmed',120.00,0.00,0.00,120.00,0.00,0.00,0.00,120.00,NULL,1,'2026-11-19 11:38:13','2026-12-14 17:54:04',2,2,1,'pending_delivery',NULL,NULL),
(59,1,1,1,2,NULL,'INV-00023','2026-11-19','2026-12-19','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-11-19 17:54:43','2026-11-19 17:54:43',2,2,1,'delivered','cash',NULL),
(60,1,1,1,NULL,NULL,'INV-00024','2026-11-19','2026-12-19','paid',160.00,0.00,0.00,160.00,0.00,160.00,0.00,0.00,NULL,1,'2026-11-19 17:56:35','2026-11-19 17:56:35',NULL,NULL,1,'delivered','cash',NULL),
(61,1,1,1,2,NULL,'INV-00025','2026-11-19','2026-12-19','confirmed',160.00,0.00,0.00,160.00,0.00,0.00,0.00,160.00,NULL,1,'2026-11-19 17:57:24','2026-11-19 17:57:24',2,2,1,'delivered','credit',NULL),
(62,1,1,1,NULL,NULL,'INV-00026','2026-12-14','2027-01-13','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-12-14 17:46:02','2026-12-14 17:46:02',NULL,NULL,1,'delivered','cash',NULL),
(63,1,1,1,NULL,NULL,'INV-00027','2026-12-14','2027-01-13','paid',120.00,0.00,0.00,120.00,0.00,120.00,0.00,0.00,NULL,1,'2026-12-14 17:46:31','2026-12-14 17:46:31',NULL,NULL,1,'delivered','cash',NULL),
(64,1,1,1,2,NULL,'INV-00028','2026-12-14','2027-01-13','confirmed',120.00,0.00,0.00,120.00,0.00,0.00,0.00,120.00,NULL,1,'2026-12-14 17:47:15','2026-12-14 17:47:15',2,2,1,'delivered','credit',NULL),
(65,1,1,1,2,NULL,'INV-00029','2026-12-15','2027-01-14','void',40.00,0.00,0.00,40.00,0.00,0.00,0.00,0.00,NULL,1,'2026-12-15 10:34:19','2026-12-15 11:13:44',2,2,1,'cancelled','credit',NULL),
(66,1,1,1,2,NULL,'INV-00030','2026-12-15','2027-01-14','confirmed',40.00,0.00,0.00,40.00,0.00,0.00,0.00,40.00,NULL,1,'2026-12-15 11:13:44','2026-12-15 11:13:44',2,2,1,'delivered','credit',NULL);
/*!40000 ALTER TABLE `invoices` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `journal_entries`
--

DROP TABLE IF EXISTS `journal_entries`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `journal_entries` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `entry_date` date NOT NULL,
  `reference_type` varchar(60) DEFAULT NULL,
  `reference_id` int(10) unsigned DEFAULT NULL,
  `manifest_id` int(10) unsigned DEFAULT NULL,
  `memo` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_je_company` (`company_id`),
  KEY `fk_je_manifest` (`manifest_id`),
  KEY `idx_je_company_date` (`company_id`,`entry_date`),
  KEY `idx_je_company_ref` (`company_id`,`reference_type`,`reference_id`),
  CONSTRAINT `fk_je_manifest` FOREIGN KEY (`manifest_id`) REFERENCES `manifests` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_journal_entries_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=144 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `journal_entries`
--

LOCK TABLES `journal_entries` WRITE;
/*!40000 ALTER TABLE `journal_entries` DISABLE KEYS */;
INSERT INTO `journal_entries` VALUES
(4,1,'2026-09-18','invoice',10,NULL,'Invoice #INV-20260918-472',1,'2026-09-18 17:12:21'),
(5,1,'2026-09-18','invoice',11,NULL,'Invoice #INV-20260918-513',1,'2026-09-18 17:15:14'),
(6,1,'2026-09-18','invoice',12,NULL,'Invoice #INV-20260918-606',1,'2026-09-18 17:21:36'),
(7,1,'2026-09-18','invoice',13,NULL,'Invoice #INV-20260918-073',1,'2026-09-18 17:25:23'),
(8,1,'2026-09-18','invoice',14,NULL,'Invoice #INV-20260918-732',1,'2026-09-18 17:40:28'),
(9,1,'2026-09-18','invoice',15,NULL,'Invoice #INV-20260918-479',1,'2026-09-18 17:41:40'),
(10,1,'2026-09-18','invoice',16,NULL,'Invoice #INV-20260918-863',1,'2026-09-18 17:46:46'),
(11,1,'2026-09-18','invoice',17,NULL,'Invoice #INV-20260918-242',1,'2026-09-18 17:52:49'),
(12,1,'2026-09-19','voucher',1,NULL,'Voucher #1',1,'2026-09-19 10:19:45'),
(13,1,'2026-09-19','invoice',18,NULL,'Invoice INV-TEST-001',1,'2026-09-19 12:25:33'),
(14,1,'2026-09-19','voucher',2,NULL,'Payment for Invoice INV-TEST-001',1,'2026-09-19 12:25:33'),
(15,1,'2026-09-19','invoice',19,NULL,'Invoice #INV-20260919-440',1,'2026-09-19 12:33:39'),
(16,1,'2026-09-19','invoice',20,NULL,'Invoice #INV-20260919-707',1,'2026-09-19 12:42:18'),
(17,1,'2026-09-19','invoice',21,NULL,'Invoice INV-TIER2-TEST',1,'2026-09-19 13:18:52'),
(18,1,'2026-09-19','invoice_void',21,NULL,'Void Reversal for Invoice INV-TIER2-TEST',1,'2026-09-19 13:18:52'),
(19,1,'2026-09-19','voucher',3,NULL,'Payment for Invoice INV-20260919-707',1,'2026-09-19 14:40:45'),
(20,1,'2026-09-19','voucher',4,NULL,'Voucher #4',1,'2026-09-19 14:41:43'),
(21,1,'2026-09-19','invoice',22,NULL,'Invoice INV-00002',1,'2026-09-19 14:48:53'),
(22,1,'2026-09-19','invoice_void',22,NULL,'Void Reversal for Invoice INV-00002',1,'2026-09-19 14:48:53'),
(23,1,'2026-09-19','invoice',23,NULL,'Invoice #INV-20260919-185',1,'2026-09-19 17:39:12'),
(24,1,'2026-09-19','voucher',5,NULL,'Payment for Invoice INV-20260919-185',1,'2026-09-19 17:39:20'),
(25,1,'2026-09-19','invoice',24,NULL,'Invoice #INV-20260919-602',1,'2026-09-19 17:39:58'),
(26,1,'2026-09-19','voucher',6,NULL,'Payment for Invoice INV-20260919-602',1,'2026-09-19 17:40:01'),
(27,1,'2026-09-21','purchase_order',3,NULL,'PO Received',1,'2026-09-21 17:21:31'),
(28,1,'2026-09-21','supplier_payment',23,NULL,'Payment to Supplier',1,'2026-09-21 17:32:36'),
(29,1,'2026-09-21','voucher',7,NULL,'Voucher #7',1,'2026-09-21 17:33:05'),
(30,1,'2026-09-21','purchase_order',4,NULL,'PO Received',1,'2026-09-21 17:39:51'),
(33,1,'2026-09-24','invoice',25,NULL,'Invoice #INV-20260924-094',7,'2026-09-24 11:31:32'),
(34,1,'2026-09-24','invoice',26,NULL,'Invoice #INV-20260924-710',1,'2026-09-24 11:35:25'),
(35,1,'2026-09-24','voucher',8,NULL,'Payment for Invoice INV-20260924-710',1,'2026-09-24 11:35:28'),
(36,1,'2026-09-24','invoice',27,NULL,'Invoice #INV-20260924-603',1,'2026-09-24 11:41:09'),
(37,1,'2026-09-24','voucher',9,NULL,'Payment for Invoice INV-20260924-603',1,'2026-09-24 11:41:13'),
(38,1,'2026-09-24','invoice',28,NULL,'Invoice #INV-20260924-484',1,'2026-09-24 12:53:29'),
(39,1,'2026-09-24','voucher',10,NULL,'Payment for Invoice INV-20260924-484',1,'2026-09-24 12:53:32'),
(40,1,'2026-09-24','invoice',29,NULL,'Invoice #INV-20260924-947',1,'2026-09-24 13:04:16'),
(41,1,'2026-09-24','voucher',11,NULL,'Payment for Invoice INV-20260924-947',1,'2026-09-24 13:04:18'),
(42,1,'2026-09-24','invoice',30,NULL,'Invoice #INV-20260924-010',1,'2026-09-24 13:19:10'),
(43,1,'2026-09-24','voucher',12,NULL,'Payment for Invoice INV-20260924-010',1,'2026-09-24 13:19:12'),
(44,1,'2026-09-24','invoice',31,NULL,'Invoice #INV-20260924-149',1,'2026-09-24 17:02:25'),
(45,1,'2026-09-24','voucher',13,NULL,'Payment for Invoice INV-20260924-149',1,'2026-09-24 17:08:45'),
(46,1,'2026-09-24','invoice',32,NULL,'Invoice #INV-20260924-041',1,'2026-09-24 17:10:35'),
(47,1,'2026-09-24','voucher',14,NULL,'Payment for Invoice INV-20260924-041',1,'2026-09-24 17:10:38'),
(48,1,'2026-09-24','invoice',33,NULL,'Invoice #INV-20260924-416',1,'2026-09-24 17:50:21'),
(49,1,'2026-09-24','voucher',15,NULL,'Payment for Invoice INV-20260924-416',1,'2026-09-24 17:50:23'),
(50,1,'2026-09-24','invoice',34,NULL,'Invoice #INV-20260924-061',1,'2026-09-24 17:50:32'),
(51,1,'2026-09-24','voucher',16,NULL,'Payment for Invoice INV-20260924-061',1,'2026-09-24 17:50:34'),
(52,1,'2026-09-27','invoice',37,NULL,'Invoice #INV-00003',1,'2026-09-27 05:04:55'),
(53,1,'2026-09-27','voucher',17,NULL,'Payment for Invoice INV-00003',1,'2026-09-27 05:06:47'),
(54,1,'2026-09-27','voucher',18,NULL,'Payment for Invoice INV-TEST-001',1,'2026-09-27 05:22:50'),
(55,1,'2026-09-27','voucher',19,NULL,'Payment for Invoice INV-20260924-094',1,'2026-09-27 05:22:59'),
(56,1,'2026-09-27','invoice',38,NULL,'Invoice #INV-00004',1,'2026-09-27 05:44:46'),
(57,1,'2026-09-27','voucher',20,NULL,'Payment for Invoice INV-00004',1,'2026-09-27 05:44:55'),
(58,1,'2026-09-27','invoice',39,NULL,'Invoice #INV-00005',1,'2026-09-27 05:46:13'),
(59,1,'2026-09-27','voucher',21,NULL,'Payment for Invoice INV-00005',1,'2026-09-27 05:46:15'),
(60,1,'2026-09-28','invoice',40,NULL,'Invoice #INV-00006',1,'2026-09-28 23:12:48'),
(61,1,'2026-09-28','customer_receipt',40,2,'Manifest #2 — Invoice #40 Collection',1,'2026-09-28 23:42:22'),
(62,1,'2026-09-28','invoice',41,NULL,'Invoice #INV-00007',1,'2026-09-28 23:46:32'),
(63,1,'2026-09-28','voucher',22,NULL,'Payment for Invoice INV-00007',1,'2026-09-28 23:46:34'),
(64,1,'2026-09-28','invoice',42,NULL,'Invoice #INV-00008',1,'2026-09-28 23:46:52'),
(65,1,'2026-09-28','invoice',43,NULL,'Invoice #INV-00009',1,'2026-09-28 23:55:46'),
(66,1,'2026-09-28','voucher',23,NULL,'Payment for Invoice INV-00009',1,'2026-09-28 23:56:07'),
(67,1,'2026-09-28','invoice',44,NULL,'Invoice #INV-00010',1,'2026-09-28 23:56:19'),
(68,1,'2026-09-29','customer_receipt',42,3,'Manifest #3 — Invoice #42 Collection',1,'2026-09-29 00:05:52'),
(69,1,'2026-09-29','customer_receipt',44,3,'Manifest #3 — Invoice #44 Collection',1,'2026-09-29 00:05:52'),
(70,1,'2026-09-29','invoice',45,NULL,'Invoice #INV-00011',1,'2026-09-29 00:06:44'),
(71,1,'2026-09-29','invoice',46,NULL,'Invoice #INV-00012',1,'2026-09-29 00:06:52'),
(72,1,'2026-09-29','customer_receipt',45,4,'Manifest #4 — Invoice #45 Collection',1,'2026-09-29 00:24:42'),
(73,1,'2026-09-29','customer_receipt',46,4,'Manifest #4 — Invoice #46 Collection',1,'2026-09-29 03:18:44'),
(74,1,'2026-09-29','manifest_reconciliation',4,NULL,'Manifest #000004 Cash Reconciliation',1,'2026-09-29 04:16:25'),
(75,1,'2026-09-29','manifest_reconciliation',3,NULL,'Manifest #000003 Cash Reconciliation',1,'2026-09-29 04:16:46'),
(76,1,'2026-09-29','manifest_reconciliation',2,NULL,'Manifest #000002 Cash Reconciliation',1,'2026-09-29 04:16:52'),
(77,1,'2026-09-29','sales_return',1,NULL,'Sales Return SR-000001',1,'2026-09-29 05:32:04'),
(78,1,'2026-09-29','sales_return',2,NULL,'Sales Return SR-000002',1,'2026-09-29 05:37:06'),
(79,1,'2026-09-30','vehicle_expense',1,NULL,'Vehicle Expense: Fuel (123)',1,'2026-09-30 04:21:17'),
(80,1,'2026-09-30','vehicle_expense',2,NULL,'Vehicle Expense: Fuel (123)',1,'2026-09-30 05:05:51'),
(81,1,'2026-10-01','invoice',47,NULL,'Invoice INV-00013',1,'2026-10-01 15:30:27'),
(82,1,'2026-10-01','voucher',24,NULL,'Payment for Invoice INV-00013',1,'2026-10-01 15:33:21'),
(83,1,'2026-10-01','invoice',48,NULL,'Invoice INV-00014',1,'2026-10-01 15:36:23'),
(84,1,'2026-10-01','voucher',25,NULL,'Payment for Invoice INV-00014',1,'2026-10-01 15:37:23'),
(85,1,'2026-10-01','invoice',49,NULL,'Invoice INV-00015',1,'2026-10-01 15:39:07'),
(86,1,'2026-10-01','voucher',26,NULL,'Payment for Invoice INV-00015',1,'2026-10-01 15:42:59'),
(87,1,'2026-10-01','supplier_payment',43,NULL,'Payment to Supplier',1,'2026-10-01 15:43:47'),
(88,1,'2026-10-01','supplier_payment',44,NULL,'Payment to Supplier',1,'2026-10-01 15:45:26'),
(89,1,'2026-10-01','supplier_payment',45,NULL,'Payment to Supplier',1,'2026-10-01 15:58:38'),
(90,1,'2026-10-01','purchase',12,NULL,'Purchase ID 12',1,'2026-10-01 16:08:28'),
(91,1,'2026-10-01','supplier_payment',46,NULL,'Payment to Supplier',1,'2026-10-01 16:09:37'),
(92,1,'2026-10-01','invoice',50,NULL,'Invoice INV-00016',1,'2026-10-01 16:09:41'),
(93,1,'2026-10-01','voucher',27,NULL,'Payment for Invoice INV-00016',1,'2026-10-01 16:09:48'),
(94,1,'2026-10-01','purchase',13,NULL,'Purchase ID 13',1,'2026-10-01 16:10:02'),
(95,1,'2026-10-01','invoice',51,NULL,'Invoice INV-00017',1,'2026-10-01 16:49:20'),
(96,1,'2026-10-01','voucher',28,NULL,'Payment for Invoice INV-00017',1,'2026-10-01 16:49:23'),
(97,1,'2026-10-01','purchase',14,NULL,'Purchase ID 14',1,'2026-10-01 16:49:34'),
(98,1,'2026-10-01','invoice',52,NULL,'Invoice INV-00018',1,'2026-10-01 16:57:14'),
(99,1,'2026-10-01','voucher',29,NULL,'Payment for Invoice INV-00018',1,'2026-10-01 16:57:21'),
(100,1,'2026-10-01','purchase',15,NULL,'Purchase ID 15',1,'2026-10-01 16:57:52'),
(101,1,'2026-10-01','invoice',53,NULL,'Invoice INV-00019',1,'2026-10-01 11:59:38'),
(102,1,'2026-10-01','voucher',30,NULL,'Payment for Invoice INV-00019',1,'2026-10-01 11:59:42'),
(103,1,'2026-10-01','purchase',16,NULL,'Purchase ID 16',1,'2026-10-01 12:00:02'),
(104,1,'2026-10-01','purchase',17,NULL,'Purchase ID 17',1,'2026-10-01 12:00:23'),
(105,1,'2026-10-07','purchase_return',1,NULL,'Purchase Return #PRN-20261007-0001',1,'2026-10-07 15:50:18'),
(106,1,'2026-10-07','purchase_return',2,NULL,'Purchase Return #PRN-20261007-0002',1,'2026-10-07 15:50:48'),
(107,1,'2026-10-07','purchase_return',3,NULL,'Purchase Return #PRN-20261007-0003',1,'2026-10-07 16:02:41'),
(108,1,'2026-10-07','purchase_return',4,NULL,'Purchase Return #PRN-20261007-0004',1,'2026-10-07 16:03:18'),
(109,1,'2026-10-07','purchase_return',5,NULL,'Purchase Return #PRN-20261007-0005',1,'2026-10-07 16:46:12'),
(110,1,'2026-10-08','jv',999,NULL,'Legacy Walk-in Subledger Cleanup',1,'2026-10-08 11:36:59'),
(111,1,'2026-11-17','opening_balance',1,NULL,'Customer #1 opening balance (migration)',NULL,'2026-11-17 12:41:34'),
(112,1,'2026-11-18','opening_stock',86,NULL,'Opening stock entry',1,'2026-11-18 10:56:23'),
(113,1,'2026-11-18','invoice',54,NULL,'Invoice INV-00020',1,'2026-11-18 11:27:44'),
(114,1,'2026-11-18','invoice',55,NULL,'Invoice INV-00021',1,'2026-11-18 11:28:10'),
(115,1,'2026-11-18','voucher',31,NULL,'Payment for Invoice INV-00021',1,'2026-11-18 11:28:24'),
(118,1,'2026-11-19','invoice',58,NULL,'Invoice INV-00022',1,'2026-11-19 11:38:13'),
(119,1,'2026-11-19','stock_revaluation',NULL,NULL,'Inventory revaluation: GL 1300 brought to stock-ledger value (DB-01), adj 11066.76',NULL,'2026-11-19 11:52:45'),
(120,1,'2026-11-19','voucher',33,NULL,'Payment for Invoice INV-00022',1,'2026-11-19 17:41:02'),
(121,1,'2026-11-19','stock_adjustment',1,NULL,'Cycle count variance — CC-000001',1,'2026-11-19 17:50:50'),
(122,1,'2026-11-19','stock_adjustment',2,NULL,'Stock adjustment ADJ-000002 (other)',1,'2026-11-19 17:51:29'),
(123,1,'2026-11-19','purchase_order',5,NULL,'PO Receipt #5',1,'2026-11-19 17:52:13'),
(124,1,'2026-11-19','invoice',59,NULL,'Invoice INV-00023',1,'2026-11-19 17:54:43'),
(125,1,'2026-11-19','voucher',34,NULL,'Payment for Invoice INV-00023',1,'2026-11-19 17:54:43'),
(126,1,'2026-11-19','invoice',60,NULL,'Invoice INV-00024',1,'2026-11-19 17:56:35'),
(127,1,'2026-11-19','invoice',61,NULL,'Invoice INV-00025',1,'2026-11-19 17:57:24'),
(128,1,'2026-12-12','sales_return_reversal',2,NULL,'Reversal of duplicate Sales Return SR-000002 (Invoice #46)',NULL,'2026-12-12 06:55:37'),
(129,1,'2026-12-12','inventory_trueup',13,NULL,'v13 inventory rounding true-up 0.0085',NULL,'2026-12-12 06:55:37'),
(130,1,'2026-11-18','legacy_cleanup_v14',1,NULL,'Prior-period correction: clear legacy walk-in suspense (1290) — FIN-H5',NULL,'2026-12-14 12:22:00'),
(131,1,'2026-11-18','legacy_cleanup_v14',2,NULL,'Prior-period correction: reclass 239.00 legacy 6200 credit to Opening Balance Equity — FIN-L2',NULL,'2026-12-14 12:22:00'),
(132,1,'2026-12-14','invoice',62,NULL,'Invoice INV-00026',1,'2026-12-14 17:46:02'),
(133,1,'2026-12-14','invoice',63,NULL,'Invoice INV-00027',1,'2026-12-14 17:46:31'),
(134,1,'2026-12-14','invoice',64,NULL,'Invoice INV-00028',1,'2026-12-14 17:47:15'),
(135,1,'2026-12-14','payment_reverse',33,NULL,'Receipt #33 reversed',1,'2026-12-14 17:54:04'),
(136,1,'2026-12-14','voucher',38,NULL,'Expense: General Expenses (V#38)',1,'2026-12-14 18:00:08'),
(137,1,'2026-12-14','voucher',39,NULL,'Expense: Shop Rent (V#39)',1,'2026-12-14 18:00:27'),
(138,1,'2026-12-15','invoice',65,NULL,'Invoice INV-00029',1,'2026-12-15 10:34:19'),
(139,1,'2026-12-15','invoice_void',65,NULL,'Void Reversal for Invoice INV-00029',1,'2026-12-15 11:13:44'),
(140,1,'2026-12-15','invoice',66,NULL,'Invoice INV-00030',1,'2026-12-15 11:13:45'),
(141,1,'2026-12-15','purchase',18,NULL,'Purchase ID 18',1,'2026-12-15 17:43:46'),
(142,1,'2026-12-15','purchase',19,NULL,'Purchase ID 19',1,'2026-12-15 17:44:10'),
(143,1,'2026-12-15','purchase_settlement',19,NULL,'Upfront cash payment for Quick Purchase QP-19',1,'2026-12-15 17:44:10');
/*!40000 ALTER TABLE `journal_entries` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_je_guard_update` BEFORE UPDATE ON `journal_entries` FOR EACH ROW BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    IF NOT (NEW.company_id <=> OLD.company_id) OR NOT (NEW.entry_date <=> OLD.entry_date)
       OR NOT (NEW.reference_type <=> OLD.reference_type) OR NOT (NEW.created_by <=> OLD.created_by)
       OR NOT (NEW.created_at <=> OLD.created_at)
       OR (NOT (NEW.reference_id <=> OLD.reference_id) AND COALESCE(OLD.reference_id, 0) <> 0)
       OR (NOT (NEW.manifest_id <=> OLD.manifest_id) AND OLD.manifest_id IS NOT NULL) THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries are immutable — only a one-time manifest / reference link may be filled.';
    END IF;
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_je_no_delete` BEFORE DELETE ON `journal_entries` FOR EACH ROW BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal entries cannot be deleted — post a reversing entry instead.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `journal_entry_lines`
--

DROP TABLE IF EXISTS `journal_entry_lines`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `journal_entry_lines` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `journal_entry_id` bigint(20) unsigned NOT NULL,
  `company_id` int(10) unsigned NOT NULL,
  `account_id` int(10) unsigned NOT NULL,
  `entity_type` enum('customer','supplier','none') NOT NULL DEFAULT 'none',
  `entity_id` int(10) unsigned DEFAULT NULL,
  `debit` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `credit` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `memo` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_jel_je` (`journal_entry_id`),
  KEY `idx_jel_company` (`company_id`),
  KEY `idx_jel_account` (`account_id`),
  KEY `idx_jel_company_account` (`company_id`,`account_id`),
  KEY `idx_jel_company_entity` (`company_id`,`entity_type`,`entity_id`),
  CONSTRAINT `fk_jel_account` FOREIGN KEY (`account_id`) REFERENCES `chart_of_accounts` (`id`),
  CONSTRAINT `fk_jel_je` FOREIGN KEY (`journal_entry_id`) REFERENCES `journal_entries` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_journal_entry_lines_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=481 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `journal_entry_lines`
--

LOCK TABLES `journal_entry_lines` WRITE;
/*!40000 ALTER TABLE `journal_entry_lines` DISABLE KEYS */;
INSERT INTO `journal_entry_lines` VALUES
(14,4,1,3,'customer',1,10.5200,0.0000,'Invoice Total'),
(15,4,1,9,'none',NULL,0.0000,8.5500,'Invoice Revenue'),
(16,4,1,7,'none',NULL,0.0000,1.9700,'Invoice Tax'),
(17,4,1,10,'none',NULL,100.0000,0.0000,'Cost of Goods Sold'),
(18,4,1,4,'none',NULL,0.0000,100.0000,'Inventory Deduction'),
(19,5,1,3,'customer',1,10.5200,0.0000,'Invoice Total'),
(20,5,1,9,'none',NULL,0.0000,8.5500,'Invoice Revenue'),
(21,5,1,7,'none',NULL,0.0000,1.9700,'Invoice Tax'),
(22,5,1,10,'none',NULL,100.0000,0.0000,'Cost of Goods Sold'),
(23,5,1,4,'none',NULL,0.0000,100.0000,'Inventory Deduction'),
(24,6,1,3,'customer',1,10.5200,0.0000,'Invoice Total'),
(25,6,1,9,'none',NULL,0.0000,8.5500,'Invoice Revenue'),
(26,6,1,7,'none',NULL,0.0000,1.9700,'Invoice Tax'),
(27,6,1,10,'none',NULL,100.0000,0.0000,'Cost of Goods Sold'),
(28,6,1,4,'none',NULL,0.0000,100.0000,'Inventory Deduction'),
(29,7,1,3,'customer',1,10.5200,0.0000,'Invoice Total'),
(30,7,1,9,'none',NULL,0.0000,8.5500,'Invoice Revenue'),
(31,7,1,7,'none',NULL,0.0000,1.9700,'Invoice Tax'),
(32,7,1,10,'none',NULL,100.0000,0.0000,'Cost of Goods Sold'),
(33,7,1,4,'none',NULL,0.0000,100.0000,'Inventory Deduction'),
(34,8,1,3,'customer',1,0.8800,0.0000,'Invoice Total'),
(35,8,1,9,'none',NULL,0.0000,0.7200,'Invoice Revenue'),
(36,8,1,7,'none',NULL,0.0000,0.1600,'Invoice Tax'),
(37,8,1,10,'none',NULL,8.3333,0.0000,'Cost of Goods Sold'),
(38,8,1,4,'none',NULL,0.0000,8.3333,'Inventory Deduction'),
(39,9,1,114,'none',NULL,0.8800,0.0000,'Invoice Total'),
(40,9,1,9,'none',NULL,0.0000,0.7200,'Invoice Revenue'),
(41,9,1,7,'none',NULL,0.0000,0.1600,'Invoice Tax'),
(42,9,1,10,'none',NULL,8.3333,0.0000,'Cost of Goods Sold'),
(43,9,1,4,'none',NULL,0.0000,8.3333,'Inventory Deduction'),
(44,10,1,114,'none',NULL,10.5200,0.0000,'Invoice Total'),
(45,10,1,9,'none',NULL,0.0000,8.5500,'Invoice Revenue'),
(46,10,1,7,'none',NULL,0.0000,1.9700,'Invoice Tax'),
(47,10,1,10,'none',NULL,8.3333,0.0000,'Cost of Goods Sold'),
(48,10,1,4,'none',NULL,0.0000,8.3333,'Inventory Deduction'),
(49,11,1,114,'none',NULL,10.5200,0.0000,'Invoice Total'),
(50,11,1,9,'none',NULL,0.0000,8.5500,'Invoice Revenue'),
(51,11,1,7,'none',NULL,0.0000,1.9700,'Invoice Tax (GST + FT)'),
(52,11,1,5,'none',NULL,0.0200,0.0000,'WHT Advance (collected at source)'),
(53,11,1,114,'none',NULL,0.0000,0.0200,'WHT offset against AR'),
(54,11,1,10,'none',NULL,8.3333,0.0000,'Cost of Goods Sold'),
(55,11,1,4,'none',NULL,0.0000,8.3333,'Inventory Deduction'),
(56,12,1,1,'none',NULL,1000.0000,0.0000,'Capital Injection'),
(57,12,1,8,'none',NULL,0.0000,1000.0000,'Owner Investment / Capital Injection'),
(58,13,1,9,'none',NULL,0.0000,100.0000,'Sales Revenue'),
(59,13,1,7,'none',NULL,0.0000,0.0000,'Tax Payable'),
(60,13,1,3,'customer',1,100.0000,0.0000,'Accounts Receivable'),
(61,14,1,1,'none',NULL,50.0000,0.0000,'Cash Receipt'),
(62,14,1,3,'customer',1,0.0000,50.0000,'Payment offset against AR'),
(63,15,1,114,'none',NULL,126.2000,0.0000,'Invoice Total'),
(64,15,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(65,15,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(66,15,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(67,15,1,114,'none',NULL,0.0000,0.2500,'WHT offset against AR'),
(68,15,1,10,'none',NULL,108.3333,0.0000,'Cost of Goods Sold'),
(69,15,1,4,'none',NULL,0.0000,108.3333,'Inventory Deduction'),
(70,16,1,114,'none',NULL,126.2000,0.0000,'Invoice Total'),
(71,16,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(72,16,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(73,16,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(74,16,1,114,'none',NULL,0.0000,0.2500,'WHT offset against AR'),
(75,16,1,10,'none',NULL,108.3333,0.0000,'Cost of Goods Sold'),
(76,16,1,4,'none',NULL,0.0000,108.3333,'Inventory Deduction'),
(77,17,1,9,'none',NULL,0.0000,500.0000,'Sales Revenue'),
(78,17,1,7,'none',NULL,0.0000,50.0000,'Tax Payable'),
(79,17,1,3,'customer',1,550.0000,0.0000,'Accounts Receivable'),
(80,18,1,9,'none',NULL,500.0000,0.0000,'Void Reversal'),
(81,18,1,7,'none',NULL,50.0000,0.0000,'Void Reversal'),
(82,18,1,3,'customer',1,0.0000,550.0000,'Void Reversal'),
(83,19,1,1,'none',NULL,75.9500,0.0000,'Cash/Bank Receipt'),
(84,19,1,1,'none',NULL,0.0000,75.9500,'Payment offset against AR [walk-in reclass from 1200]'),
(85,20,1,1,'none',NULL,842.0000,0.0000,'Receipt Amount'),
(86,20,1,3,'customer',1,0.0000,842.0000,'Customer Receipt Settlement'),
(87,21,1,9,'none',NULL,0.0000,100.0000,'Sales Revenue'),
(88,21,1,7,'none',NULL,0.0000,0.0000,'Tax Payable'),
(89,21,1,3,'customer',1,100.0000,0.0000,'Accounts Receivable'),
(90,22,1,9,'none',NULL,100.0000,0.0000,'Void Reversal'),
(91,22,1,7,'none',NULL,0.0000,0.0000,'Void Reversal'),
(92,22,1,3,'customer',1,0.0000,100.0000,'Void Reversal'),
(93,23,1,114,'none',NULL,126.2000,0.0000,'Invoice Total'),
(94,23,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(95,23,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(96,23,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(97,23,1,114,'none',NULL,0.0000,0.2500,'WHT offset against AR'),
(98,23,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(99,23,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(100,24,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(101,24,1,1,'none',NULL,0.0000,125.9500,'Payment offset against AR [walk-in reclass from 1200]'),
(102,25,1,114,'none',NULL,126.2000,0.0000,'Invoice Total'),
(103,25,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(104,25,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(105,25,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(106,25,1,114,'none',NULL,0.0000,0.2500,'WHT offset against AR'),
(107,25,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(108,25,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(109,26,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(110,26,1,1,'none',NULL,0.0000,125.9500,'Payment offset against AR [walk-in reclass from 1200]'),
(111,27,1,4,'none',NULL,47.1900,0.0000,'PO Inventory Intake'),
(112,27,1,6,'supplier',1,0.0000,47.1900,'PO Liability'),
(113,28,1,6,'supplier',1,47.0000,0.0000,'Supplier Payment'),
(114,28,1,1,'none',NULL,0.0000,47.0000,'Payment Disbursed'),
(115,29,1,1,'none',NULL,0.0000,0.1900,'Payment Amount'),
(116,29,1,6,'supplier',1,0.1900,0.0000,'Supplier Payment Settlement'),
(117,30,1,4,'none',NULL,94.3800,0.0000,'PO Inventory Intake'),
(118,30,1,6,'supplier',1,0.0000,94.3800,'PO Liability'),
(123,33,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(124,33,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(125,33,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(126,33,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(127,33,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(128,33,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(129,33,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(130,34,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(131,34,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(132,34,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(133,34,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(134,34,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(135,34,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(136,34,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(137,35,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(138,35,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(139,36,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(140,36,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(141,36,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(142,36,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(143,36,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(144,36,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(145,36,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(146,37,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(147,37,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(148,38,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(149,38,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(150,38,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(151,38,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(152,38,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(153,38,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(154,38,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(155,39,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(156,39,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(157,40,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(158,40,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(159,40,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(160,40,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(161,40,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(162,40,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(163,40,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(164,41,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(165,41,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(166,42,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(167,42,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(168,42,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(169,42,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(170,42,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(171,42,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(172,42,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(173,43,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(174,43,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(175,44,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(176,44,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(177,44,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(178,44,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(179,44,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(180,44,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(181,44,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(182,45,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(183,45,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(184,46,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(185,46,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(186,46,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(187,46,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(188,46,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(189,46,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(190,46,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(191,47,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(192,47,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(193,48,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(194,48,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(195,48,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(196,48,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(197,48,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(198,48,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(199,48,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(200,49,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(201,49,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(202,50,1,3,'customer',2,126.2000,0.0000,'Invoice Total'),
(203,50,1,9,'none',NULL,0.0000,102.6000,'Invoice Revenue'),
(204,50,1,7,'none',NULL,0.0000,23.6000,'Invoice Tax (GST + FT)'),
(205,50,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(206,50,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(207,50,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(208,50,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(209,51,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(210,51,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(211,52,1,3,'customer',2,125.4600,0.0000,'Invoice Total'),
(212,52,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(213,52,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(214,52,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(215,52,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(216,52,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(217,52,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(218,53,1,1,'none',NULL,125.2100,0.0000,'Cash/Bank Receipt'),
(219,53,1,3,'customer',2,0.0000,125.2100,'Payment offset against AR'),
(220,54,1,1,'none',NULL,50.0000,0.0000,'Cash/Bank Receipt'),
(221,54,1,3,'customer',1,0.0000,50.0000,'Payment offset against AR'),
(222,55,1,1,'none',NULL,125.9500,0.0000,'Cash/Bank Receipt'),
(223,55,1,3,'customer',2,0.0000,125.9500,'Payment offset against AR'),
(224,56,1,3,'customer',2,125.4600,0.0000,'Invoice Total'),
(225,56,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(226,56,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(227,56,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(228,56,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(229,56,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(230,56,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(231,57,1,1,'none',NULL,125.2100,0.0000,'Cash/Bank Receipt'),
(232,57,1,3,'customer',2,0.0000,125.2100,'Payment offset against AR'),
(233,58,1,3,'customer',1,125.4600,0.0000,'Invoice Total'),
(234,58,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(235,58,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(236,58,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(237,58,1,3,'customer',1,0.0000,0.2500,'WHT offset against AR'),
(238,58,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(239,58,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(240,59,1,1,'none',NULL,125.2100,0.0000,'Cash/Bank Receipt'),
(241,59,1,3,'customer',1,0.0000,125.2100,'Payment offset against AR'),
(242,60,1,3,'customer',1,125.4600,0.0000,'Invoice Total'),
(243,60,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(244,60,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(245,60,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(246,60,1,3,'customer',1,0.0000,0.2500,'WHT offset against AR'),
(247,60,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(248,60,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(249,61,1,34,'none',NULL,125.2100,0.0000,'Cash collected — Manifest #2'),
(250,61,1,3,'customer',1,0.0000,125.2100,'AR cleared — Invoice #40'),
(251,62,1,3,'customer',1,125.4600,0.0000,'Invoice Total'),
(252,62,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(253,62,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(254,62,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(255,62,1,3,'customer',1,0.0000,0.2500,'WHT offset against AR'),
(256,62,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(257,62,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(258,63,1,1,'none',NULL,125.2100,0.0000,'Cash/Bank Receipt'),
(259,63,1,3,'customer',1,0.0000,125.2100,'Payment offset against AR'),
(260,64,1,3,'customer',1,125.4600,0.0000,'Invoice Total'),
(261,64,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(262,64,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(263,64,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(264,64,1,3,'customer',1,0.0000,0.2500,'WHT offset against AR'),
(265,64,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(266,64,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(267,65,1,114,'none',NULL,125.4600,0.0000,'Invoice Total'),
(268,65,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(269,65,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(270,65,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(271,65,1,114,'none',NULL,0.0000,0.2500,'WHT offset against AR'),
(272,65,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(273,65,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(274,66,1,1,'none',NULL,125.2100,0.0000,'Cash/Bank Receipt'),
(275,66,1,1,'none',NULL,0.0000,125.2100,'Payment offset against AR [walk-in reclass from 1200]'),
(276,67,1,3,'customer',1,125.4600,0.0000,'Invoice Total'),
(277,67,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(278,67,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(279,67,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(280,67,1,3,'customer',1,0.0000,0.2500,'WHT offset against AR'),
(281,67,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(282,67,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(283,68,1,34,'none',NULL,125.2100,0.0000,'Cash collected — Manifest #3'),
(284,68,1,3,'customer',1,0.0000,125.2100,'AR cleared — Invoice #42'),
(285,69,1,34,'none',NULL,125.2100,0.0000,'Cash collected — Manifest #3'),
(286,69,1,3,'customer',1,0.0000,125.2100,'AR cleared — Invoice #44'),
(287,70,1,3,'customer',2,125.4600,0.0000,'Invoice Total'),
(288,70,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(289,70,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(290,70,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(291,70,1,3,'customer',2,0.0000,0.2500,'WHT offset against AR'),
(292,70,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(293,70,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(294,71,1,3,'customer',1,125.4600,0.0000,'Invoice Total'),
(295,71,1,9,'none',NULL,0.0000,102.0000,'Invoice Revenue'),
(296,71,1,7,'none',NULL,0.0000,23.4600,'Invoice Tax (GST + FT)'),
(297,71,1,5,'none',NULL,0.2500,0.0000,'WHT Advance (collected at source)'),
(298,71,1,3,'customer',1,0.0000,0.2500,'WHT offset against AR'),
(299,71,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(300,71,1,4,'none',NULL,0.0000,50.0000,'Inventory Deduction'),
(301,72,1,34,'none',NULL,125.2100,0.0000,'Cash collected — Manifest #4'),
(302,72,1,3,'customer',2,0.0000,125.2100,'AR cleared — Invoice #45'),
(303,73,1,34,'none',NULL,125.2100,0.0000,'Cash collected — Manifest #4'),
(304,73,1,3,'customer',1,0.0000,125.2100,'AR cleared — Invoice #46'),
(305,74,1,34,'none',NULL,0.0000,250.4200,'Clear cash in transit — Manifest #000004'),
(306,74,1,2,'none',NULL,250.4200,0.0000,'Physical cash received in vault — Manifest #000004'),
(307,75,1,34,'none',NULL,0.0000,250.4200,'Clear cash in transit — Manifest #000003'),
(308,75,1,2,'none',NULL,250.4200,0.0000,'Physical cash received in vault — Manifest #000003'),
(309,76,1,34,'none',NULL,0.0000,125.2100,'Clear cash in transit — Manifest #000002'),
(310,76,1,2,'none',NULL,125.2100,0.0000,'Physical cash received in vault — Manifest #000002'),
(311,77,1,35,'none',NULL,125.4600,0.0000,'Sales Return SR-000001'),
(312,77,1,3,'customer',1,0.0000,125.4600,'AR reduction for SR-000001'),
(313,78,1,35,'none',NULL,125.4600,0.0000,'Sales Return SR-000002'),
(314,78,1,3,'customer',1,0.0000,125.4600,'AR reduction for SR-000002'),
(315,79,1,45,'none',NULL,10.0000,0.0000,'Fuel for Vehicle 123'),
(316,79,1,1,'none',NULL,0.0000,10.0000,'Payment for Vehicle Expense #1'),
(317,80,1,45,'none',NULL,10.0000,0.0000,'Fuel for Vehicle 123'),
(318,80,1,1,'none',NULL,0.0000,10.0000,'Payment for Vehicle Expense #2'),
(319,81,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(320,81,1,1,'none',NULL,120.0000,0.0000,'Accounts Receivable [walk-in reclass from 1200]'),
(321,82,1,1,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(322,82,1,1,'none',NULL,0.0000,120.0000,'Payment offset against AR [walk-in reclass from 1200]'),
(323,83,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(324,83,1,1,'none',NULL,120.0000,0.0000,'Accounts Receivable [walk-in reclass from 1200]'),
(325,84,1,1,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(326,84,1,1,'none',NULL,0.0000,120.0000,'Payment offset against AR [walk-in reclass from 1200]'),
(327,85,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(328,85,1,1,'none',NULL,120.0000,0.0000,'Accounts Receivable [walk-in reclass from 1200]'),
(329,86,1,1,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(330,86,1,1,'none',NULL,0.0000,120.0000,'Payment offset against AR [walk-in reclass from 1200]'),
(331,87,1,6,'supplier',1,94.3800,0.0000,'Supplier Payment'),
(332,87,1,1,'none',NULL,0.0000,94.3800,'Payment Disbursed'),
(333,88,1,6,'supplier',1,47.1100,0.0000,'Supplier Payment'),
(334,88,1,1,'none',NULL,0.0000,47.1100,'Payment Disbursed'),
(335,89,1,6,'supplier',1,47.1100,0.0000,'Supplier Payment'),
(336,89,1,1,'none',NULL,0.0000,47.1100,'Payment Disbursed'),
(337,90,1,4,'none',NULL,50.0000,0.0000,'Inventory Purchase'),
(338,90,1,6,'supplier',1,0.0000,50.0000,'Accounts Payable'),
(339,91,1,6,'supplier',1,100.0000,0.0000,'Supplier Payment'),
(340,91,1,1,'none',NULL,0.0000,100.0000,'Payment Disbursed'),
(341,92,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(342,92,1,1,'none',NULL,120.0000,0.0000,'Accounts Receivable [walk-in reclass from 1200]'),
(343,93,1,1,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(344,93,1,1,'none',NULL,0.0000,120.0000,'Payment offset against AR [walk-in reclass from 1200]'),
(345,94,1,4,'none',NULL,50.0000,0.0000,'Inventory Purchase'),
(346,94,1,1,'none',NULL,0.0000,50.0000,'Accounts Payable [walk-in reclass from 2000]'),
(347,95,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(348,95,1,1,'none',NULL,120.0000,0.0000,'Accounts Receivable [walk-in reclass from 1200]'),
(349,96,1,1,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(350,96,1,1,'none',NULL,0.0000,120.0000,'Payment offset against AR [walk-in reclass from 1200]'),
(351,97,1,4,'none',NULL,50.0000,0.0000,'Inventory Purchase'),
(352,97,1,6,'supplier',1,0.0000,50.0000,'Accounts Payable'),
(353,98,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(354,98,1,1,'none',NULL,120.0000,0.0000,'Accounts Receivable [walk-in reclass from 1200]'),
(355,99,1,1,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(356,99,1,1,'none',NULL,0.0000,120.0000,'Payment offset against AR [walk-in reclass from 1200]'),
(357,100,1,4,'none',NULL,50.0000,0.0000,'Inventory Purchase'),
(358,100,1,6,'supplier',1,0.0000,50.0000,'Accounts Payable'),
(359,101,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(360,101,1,1,'none',NULL,120.0000,0.0000,'Accounts Receivable [walk-in reclass from 1200]'),
(361,102,1,1,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(362,102,1,1,'none',NULL,0.0000,120.0000,'Payment offset against AR [walk-in reclass from 1200]'),
(363,103,1,4,'none',NULL,50.0000,0.0000,'Inventory Purchase'),
(364,103,1,1,'none',NULL,0.0000,50.0000,'Accounts Payable [walk-in reclass from 2000]'),
(365,104,1,4,'none',NULL,50.0000,0.0000,'Inventory Purchase'),
(366,104,1,1,'none',NULL,0.0000,60.5000,'Accounts Payable [walk-in reclass from 2000]'),
(367,104,1,7,'none',NULL,10.5000,0.0000,'Input Tax'),
(368,104,1,5,'none',NULL,0.0000,0.1000,'WHT Deducted at Source'),
(369,104,1,1,'none',NULL,0.1000,0.0000,'WHT offset against AP [walk-in reclass from 2000]'),
(370,105,1,6,'supplier',1,50.0000,0.0000,'AP reduced — Purchase Return #PRN-20261007-0001'),
(371,105,1,36,'none',NULL,0.0000,50.0000,'Purchase Returns & Allowances — PRN-20261007-0001'),
(372,106,1,6,'supplier',1,50.0000,0.0000,'AP reduced — Purchase Return #PRN-20261007-0002'),
(373,106,1,36,'none',NULL,0.0000,50.0000,'Purchase Returns & Allowances — PRN-20261007-0002'),
(374,107,1,6,'supplier',1,50.0000,0.0000,'AP reduced — Purchase Return #PRN-20261007-0003'),
(375,107,1,36,'none',NULL,0.0000,50.0000,'Purchase Returns & Allowances — PRN-20261007-0003'),
(376,108,1,6,'supplier',1,50.0000,0.0000,'AP reduced — Purchase Return #PRN-20261007-0004'),
(377,108,1,36,'none',NULL,0.0000,50.0000,'Purchase Returns & Allowances — PRN-20261007-0004'),
(378,109,1,6,'supplier',1,47.1900,0.0000,'AP reduced — Purchase Return #PRN-20261007-0005'),
(379,109,1,36,'none',NULL,0.0000,39.0000,'Purchase Returns & Allowances — PRN-20261007-0005'),
(380,109,1,7,'none',NULL,0.0000,8.1900,'Input Tax Reversal — Purchase Return #PRN-20261007-0005'),
(381,110,1,1,'none',NULL,453.0600,0.0000,'Legacy Walk-in AR Scrub [walk-in reclass from 1200]'),
(382,110,1,1,'none',NULL,0.0000,453.0600,'Legacy Walk-in AR Scrub Offset'),
(383,110,1,1,'none',NULL,160.4000,0.0000,'Legacy Walk-in AP Scrub [walk-in reclass from 2000]'),
(384,110,1,1,'none',NULL,0.0000,160.4000,'Legacy Walk-in AP Scrub Offset'),
(385,111,1,3,'customer',1,421.3000,0.0000,'Opening balance'),
(386,111,1,95,'none',NULL,0.0000,421.3000,'Opening Balance Equity'),
(387,112,1,4,'none',NULL,2500.0000,0.0000,'Opening stock'),
(388,112,1,95,'none',NULL,0.0000,2500.0000,'Opening Balance Equity'),
(389,113,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(390,113,1,1,'none',NULL,120.0000,0.0000,'Cash Walk-in Sale'),
(391,113,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(392,113,1,4,'none',NULL,0.0000,50.0000,'Inventory relieved'),
(393,114,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(394,114,1,3,'customer',2,120.0000,0.0000,'Accounts Receivable'),
(395,114,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(396,114,1,4,'none',NULL,0.0000,50.0000,'Inventory relieved'),
(397,115,1,1,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(398,115,1,3,'customer',2,0.0000,120.0000,'Payment offset against AR'),
(404,118,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(405,118,1,3,'customer',2,120.0000,0.0000,'Accounts Receivable'),
(406,118,1,10,'none',NULL,50.0000,0.0000,'Cost of Goods Sold'),
(407,118,1,4,'none',NULL,0.0000,50.0000,'Inventory relieved'),
(408,119,1,4,'none',NULL,11066.7600,0.0000,'Inventory revaluation'),
(409,119,1,95,'none',NULL,0.0000,11066.7600,'Opening Balance Equity (revaluation)'),
(410,120,1,2,'none',NULL,120.0000,0.0000,'Cash/Bank Receipt'),
(411,120,1,3,'customer',2,0.0000,120.0000,'Payment offset against AR'),
(412,121,1,4,'none',NULL,200.0000,0.0000,'Inventory valuation'),
(413,121,1,44,'none',NULL,0.0000,200.0000,'Cycle count variance — CC-000001'),
(414,122,1,4,'none',NULL,200.0000,0.0000,'Inventory valuation'),
(415,122,1,44,'none',NULL,0.0000,200.0000,'Stock adjustment ADJ-000002 (other)'),
(416,123,1,4,'none',NULL,20.0000,0.0000,'PO Inventory Intake'),
(417,123,1,6,'supplier',1,0.0000,20.0000,'PO Liability'),
(418,124,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(419,124,1,3,'customer',2,120.0000,0.0000,'Accounts Receivable'),
(420,124,1,10,'none',NULL,44.0500,0.0000,'Cost of Goods Sold'),
(421,124,1,4,'none',NULL,0.0000,44.0500,'Inventory relieved'),
(422,125,1,1,'none',NULL,120.0000,0.0000,'Cash Receipt'),
(423,125,1,3,'customer',2,0.0000,120.0000,'Payment offset against AR'),
(424,126,1,9,'none',NULL,0.0000,160.0000,'Sales Revenue'),
(425,126,1,1,'none',NULL,160.0000,0.0000,'Cash Walk-in Sale'),
(426,126,1,10,'none',NULL,64.0500,0.0000,'Cost of Goods Sold'),
(427,126,1,4,'none',NULL,0.0000,64.0500,'Inventory relieved'),
(428,127,1,9,'none',NULL,0.0000,160.0000,'Sales Revenue'),
(429,127,1,3,'customer',2,160.0000,0.0000,'Accounts Receivable'),
(430,127,1,10,'none',NULL,64.0500,0.0000,'Cost of Goods Sold'),
(431,127,1,4,'none',NULL,0.0000,64.0500,'Inventory relieved'),
(432,128,1,3,'customer',1,125.4600,0.0000,'AR restored — duplicate return SR-000002 reversed'),
(433,128,1,35,'none',NULL,0.0000,125.4600,'Sales returns reversal — SR-000002'),
(434,128,1,10,'none',NULL,50.0000,0.0000,'COGS restored — SR-000002 reversal'),
(435,128,1,4,'none',NULL,0.0000,50.0000,'Inventory out — SR-000002 reversal'),
(439,129,1,4,'none',NULL,0.0085,0.0000,'v13 inventory rounding true-up'),
(440,129,1,44,'none',NULL,0.0000,0.0085,'v13 inventory rounding true-up'),
(441,130,1,37,'none',NULL,650.9100,0.0000,'Legacy walk-in suspense written off'),
(442,130,1,114,'none',NULL,0.0000,650.9100,'Legacy walk-in suspense written off'),
(443,131,1,36,'none',NULL,239.0000,0.0000,'Legacy 6200 error reclassified'),
(444,131,1,95,'none',NULL,0.0000,239.0000,'Legacy 6200 error reclassified'),
(445,132,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(446,132,1,1,'none',NULL,120.0000,0.0000,'Cash Walk-in Sale'),
(447,132,1,10,'none',NULL,42.0629,0.0000,'Cost of Goods Sold'),
(448,132,1,4,'none',NULL,0.0000,42.0629,'Inventory relieved'),
(449,133,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(450,133,1,1,'none',NULL,120.0000,0.0000,'Cash Walk-in Sale'),
(451,133,1,10,'none',NULL,42.0629,0.0000,'Cost of Goods Sold'),
(452,133,1,4,'none',NULL,0.0000,42.0629,'Inventory relieved'),
(453,134,1,9,'none',NULL,0.0000,120.0000,'Sales Revenue'),
(454,134,1,3,'customer',2,120.0000,0.0000,'Accounts Receivable'),
(455,134,1,10,'none',NULL,42.0629,0.0000,'Cost of Goods Sold'),
(456,134,1,4,'none',NULL,0.0000,42.0629,'Inventory relieved'),
(457,135,1,2,'none',NULL,0.0000,120.0000,'Receipt reversed'),
(458,135,1,3,'customer',2,120.0000,0.0000,'Receipt reversed'),
(459,136,1,11,'none',NULL,100.0000,0.0000,'Expense: General Expenses'),
(460,136,1,1,'none',NULL,0.0000,100.0000,'Expense: General Expenses'),
(461,137,1,158,'none',NULL,46.0000,0.0000,'Expense: Shop Rent'),
(462,137,1,1,'none',NULL,0.0000,46.0000,'Expense: Shop Rent'),
(463,138,1,9,'none',NULL,0.0000,40.0000,'Sales Revenue'),
(464,138,1,3,'customer',2,40.0000,0.0000,'Accounts Receivable'),
(465,138,1,10,'none',NULL,20.0000,0.0000,'Cost of Goods Sold'),
(466,138,1,4,'none',NULL,0.0000,20.0000,'Inventory relieved'),
(467,139,1,9,'none',NULL,40.0000,0.0000,'Void Reversal'),
(468,139,1,3,'customer',2,0.0000,40.0000,'Void Reversal'),
(469,139,1,10,'none',NULL,0.0000,20.0000,'Void Reversal'),
(470,139,1,4,'none',NULL,20.0000,0.0000,'Void Reversal'),
(471,140,1,9,'none',NULL,0.0000,40.0000,'Sales Revenue'),
(472,140,1,3,'customer',2,40.0000,0.0000,'Accounts Receivable'),
(473,140,1,10,'none',NULL,20.0000,0.0000,'Cost of Goods Sold'),
(474,140,1,4,'none',NULL,0.0000,20.0000,'Inventory relieved'),
(475,141,1,4,'none',NULL,500.0000,0.0000,'Inventory Purchase'),
(476,141,1,6,'supplier',1,0.0000,500.0000,'Accounts Payable'),
(477,142,1,4,'none',NULL,2500.0000,0.0000,'Inventory Purchase'),
(478,142,1,6,'supplier',1,0.0000,2500.0000,'Accounts Payable'),
(479,143,1,6,'supplier',1,2500.0000,0.0000,'Upfront settlement for QP-19'),
(480,143,1,1,'none',NULL,0.0000,2500.0000,'Paid from Cash');
/*!40000 ALTER TABLE `journal_entry_lines` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_jel_no_update` BEFORE UPDATE ON `journal_entry_lines` FOR EACH ROW BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines are immutable — post a reversing entry instead.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_jel_no_delete` BEFORE DELETE ON `journal_entry_lines` FOR EACH ROW BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal lines cannot be deleted — post a reversing entry instead.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `login_attempts`
--

DROP TABLE IF EXISTS `login_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `login_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `scope` enum('tenant','admin') NOT NULL DEFAULT 'tenant',
  `email` varchar(180) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `attempted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_la_email` (`scope`,`email`,`attempted_at`),
  KEY `idx_la_ip` (`scope`,`ip_address`,`attempted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `login_attempts`
--

LOCK TABLES `login_attempts` WRITE;
/*!40000 ALTER TABLE `login_attempts` DISABLE KEYS */;
INSERT INTO `login_attempts` VALUES
(1,'admin','admin','::1','2026-12-09 17:49:59'),
(2,'admin','admin@demotradersltd.com','::1','2026-12-16 17:23:31');
/*!40000 ALTER TABLE `login_attempts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `manifest_items`
--

DROP TABLE IF EXISTS `manifest_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `manifest_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `manifest_id` int(10) unsigned NOT NULL,
  `invoice_id` int(10) unsigned NOT NULL,
  `delivery_status` enum('pending','delivered','partially_delivered','failed') DEFAULT 'pending',
  `delivered_amount` decimal(14,2) DEFAULT 0.00,
  `returned_amount` decimal(14,2) DEFAULT 0.00,
  `pod_reference` varchar(255) DEFAULT NULL,
  `pod_timestamp` datetime DEFAULT NULL,
  `pod_signature` longtext DEFAULT NULL,
  `pod_photo` longtext DEFAULT NULL,
  `pod_lat` decimal(10,8) DEFAULT NULL,
  `pod_lng` decimal(11,8) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `manifest_id` (`manifest_id`),
  KEY `invoice_id` (`invoice_id`),
  CONSTRAINT `manifest_items_ibfk_1` FOREIGN KEY (`manifest_id`) REFERENCES `manifests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `manifest_items_ibfk_2` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `manifest_items`
--

LOCK TABLES `manifest_items` WRITE;
/*!40000 ALTER TABLE `manifest_items` DISABLE KEYS */;
INSERT INTO `manifest_items` VALUES
(1,1,25,'delivered',0.00,0.00,'','2026-09-28 23:41:23',NULL,NULL,NULL,NULL,''),
(2,2,40,'delivered',125.21,0.00,'','2026-09-28 23:42:22',NULL,NULL,NULL,NULL,''),
(3,3,42,'delivered',125.21,0.00,'','2026-09-29 00:05:52','data:image/png;base64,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',NULL,-26.03980000,27.98394000,''),
(4,3,44,'delivered',125.21,0.00,'','2026-09-29 00:05:52','data:image/png;base64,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',NULL,-26.03980000,27.98394000,''),
(5,4,45,'delivered',125.21,0.00,'','2026-09-29 00:24:42','data:image/png;base64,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',NULL,-26.03980000,27.98394000,''),
(6,4,46,'delivered',125.21,0.00,'','2026-09-29 03:18:44',NULL,'data:image/jpeg;base64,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oIAJCFIJCMpCQABIACQABSkAIA3KQioICSgAkAAgoICSggJKCFEgAJAAJAAAgAAqCAylBATSgmxQICAylG5CoCbgAJIADJAABUbkBJQQoNAAMoABEABkgA6glIigCAAEAAiAAiAAEAAk5EKQ9r5QAQUoAIoABKAAkgAFIABIQpCIQpBQABIACQAC2gAFtAAJA2AFAAJBSAkoAJAAJAAJAABG4ALaOI4gFsmxSADCghQQACaAAZQAAIAAKgAJIADJAACAABCkKRAEDJAABAACAAEkAAIKQAVBCkQAAgAEQAElAB7XyghQRQAEQAgoAApAARQMAUEKQSEL0ISAAJAASAASAASAASAASAAO0AAtoABbQAC2gAFtAABAAJKACIACQUhQIAAIAAIAAIAAQAAlpQAZQAAIAAIACIUgMlQACAABAABAACAABAASCkKRARFBAAJKAD2vlgAIhACIQAUEAJAAEoABSAASMgBIAAkABIABIABIABIABIABIABIABIABIABIABIABJQARAASAABUAAQAAQAAUKACAAEtKgAZSFAAgAAgAJAAMmAAAVABSQAGSAAEAACAAkAAkBgEQAEn//Z',NULL,NULL,'');
/*!40000 ALTER TABLE `manifest_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `manifests`
--

DROP TABLE IF EXISTS `manifests`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `manifests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `driver_id` int(10) unsigned NOT NULL,
  `vehicle_id` int(10) unsigned NOT NULL,
  `area_id` int(10) unsigned NOT NULL,
  `route_id` int(10) unsigned NOT NULL,
  `manifest_date` date NOT NULL,
  `status` enum('draft','out_for_delivery','completed','partially_delivered') DEFAULT 'draft',
  `expected_cash_total` decimal(14,2) DEFAULT 0.00,
  `collected_cash_total` decimal(14,2) DEFAULT 0.00,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `is_reconciled` tinyint(1) DEFAULT 0,
  `variance_amount` decimal(14,2) DEFAULT 0.00,
  `reconciliation_notes` text DEFAULT NULL,
  `reconciled_by` int(10) unsigned DEFAULT NULL,
  `reconciled_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `company_id` (`company_id`),
  KEY `driver_id` (`driver_id`),
  KEY `vehicle_id` (`vehicle_id`),
  KEY `area_id` (`area_id`),
  KEY `route_id` (`route_id`),
  KEY `created_by` (`created_by`),
  KEY `idx_man_company_date` (`company_id`,`manifest_date`),
  CONSTRAINT `manifests_ibfk_1` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`),
  CONSTRAINT `manifests_ibfk_2` FOREIGN KEY (`driver_id`) REFERENCES `drivers` (`id`),
  CONSTRAINT `manifests_ibfk_3` FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`id`),
  CONSTRAINT `manifests_ibfk_4` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`),
  CONSTRAINT `manifests_ibfk_5` FOREIGN KEY (`route_id`) REFERENCES `routes` (`id`),
  CONSTRAINT `manifests_ibfk_6` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `manifests`
--

LOCK TABLES `manifests` WRITE;
/*!40000 ALTER TABLE `manifests` DISABLE KEYS */;
INSERT INTO `manifests` VALUES
(1,1,1,1,1,1,'2026-09-28','completed',0.00,0.00,1,'2026-09-28 22:21:15',1,0.00,NULL,1,'2026-09-29 04:16:55'),
(2,1,1,1,2,2,'2026-09-28','completed',125.21,125.21,1,'2026-09-28 23:41:40',1,0.00,NULL,1,'2026-09-29 04:16:52'),
(3,1,1,1,2,2,'2026-09-28','completed',250.42,250.42,1,'2026-09-28 23:56:38',1,0.00,NULL,1,'2026-09-29 04:16:46'),
(4,1,1,1,2,2,'2026-09-29','completed',250.42,250.42,1,'2026-09-29 00:07:51',1,0.00,NULL,1,'2026-09-29 04:16:25');
/*!40000 ALTER TABLE `manifests` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `modules`
--

DROP TABLE IF EXISTS `modules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `modules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(80) NOT NULL COMMENT 'Unique snake_case identifier, e.g. inventory',
  `label` varchar(120) NOT NULL COMMENT 'Human-readable name',
  `tier` tinyint(4) NOT NULL DEFAULT 1 COMMENT '1=Core, 2=Standard, 3=Premium',
  `description` text DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` smallint(6) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_modules_key` (`key`)
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='System-wide catalogue of feature modules';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `modules`
--

LOCK TABLES `modules` WRITE;
/*!40000 ALTER TABLE `modules` DISABLE KEYS */;
INSERT INTO `modules` VALUES
(1,'core','Core System',1,'Login, dashboard, settings, user management',1,10,'2026-09-10 12:21:04'),
(2,'products','Products & Catalogue',1,'Product master data, categories, UOM',1,20,'2026-09-10 12:21:04'),
(3,'inventory','Inventory Management',1,'Stock tracking, adjustments, ledger',1,30,'2026-09-10 12:21:04'),
(4,'sales','Sales & Invoicing',1,'Sales invoices and basic billing',1,40,'2026-09-10 12:21:04'),
(5,'tax_discount','Tax & Discount',1,'Tax profiles, discount rules',1,50,'2026-09-10 12:21:04'),
(6,'customers_suppliers','Customers & Suppliers',1,'Basic party management',1,60,'2026-09-10 12:21:04'),
(7,'procurement','Procurement',2,'Purchase orders, GRN, supplier billing',1,70,'2026-09-10 12:21:04'),
(8,'roles_permissions','Roles & Permissions',2,'Custom RBAC roles for staff',1,80,'2026-09-10 12:21:04'),
(9,'accounting_basic','Basic Accounting',2,'COA, journal entries, P&L',1,90,'2026-09-10 12:21:04'),
(11,'van_sales','Van Sales',3,'Mobile van sales with route assignment',1,110,'2026-09-10 12:21:04'),
(12,'fleet','Fleet Management',3,'Vehicle tracking, fuel, maintenance',1,120,'2026-09-10 12:21:04'),
(13,'areas_routes','Areas & Routes',3,'Geographic area and route mapping',1,130,'2026-09-10 12:21:04'),
(14,'accounting_full','Full Accounting',3,'AP/AR, full financials',1,140,'2026-09-10 12:21:04');
/*!40000 ALTER TABLE `modules` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `package_features`
--

DROP TABLE IF EXISTS `package_features`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `package_features` (
  `package_key` varchar(40) NOT NULL,
  `feature_key` varchar(64) NOT NULL,
  PRIMARY KEY (`package_key`,`feature_key`),
  KEY `idx_pf_feature` (`feature_key`),
  CONSTRAINT `fk_pf_feature` FOREIGN KEY (`feature_key`) REFERENCES `feature_flags` (`feature_key`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pf_package` FOREIGN KEY (`package_key`) REFERENCES `packages` (`key`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Which feature flags each package (tier) switches on â€” read by activate_package / seed_package_features / Super Admin presets';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `package_features`
--

LOCK TABLES `package_features` WRITE;
/*!40000 ALTER TABLE `package_features` DISABLE KEYS */;
INSERT INTO `package_features` VALUES
('tier1','bank_accounts'),
('tier1','barcode_scanner'),
('tier1','cash_book'),
('tier1','cashbook_title_label'),
('tier1','customer_360_view'),
('tier1','day_close_lock'),
('tier1','direct_invoicing'),
('tier1','expenses'),
('tier1','invoice_payment_mode'),
('tier1','print_format_a4'),
('tier1','print_format_a5'),
('tier1','print_format_thermal'),
('tier1','product_labels'),
('tier1','purchase_returns'),
('tier1','quick_purchase'),
('tier1','receipt_footer_label'),
('tier1','receipt_header_label'),
('tier1','receipt_print'),
('tier1','sales_returns'),
('tier1','stock_adjustments'),
('tier1','supplier_360_view'),
('tier1','trial_balance'),
('tier1','whatsapp_share'),
('tier2','aging_reports'),
('tier2','bank_accounts'),
('tier2','barcode_scanner'),
('tier2','bogo_schemes'),
('tier2','cash_book'),
('tier2','cash_flow_statement'),
('tier2','cashbook_title_label'),
('tier2','credit_debit_notes'),
('tier2','credit_limit_enforcement'),
('tier2','customer_360_view'),
('tier2','day_close_lock'),
('tier2','direct_invoicing'),
('tier2','discount_columns_ui'),
('tier2','expenses'),
('tier2','gate_pass'),
('tier2','invoice_payment_mode'),
('tier2','ledger_drilldown'),
('tier2','manual_bonus_qty'),
('tier2','packaging_uom'),
('tier2','print_format_a4'),
('tier2','print_format_a5'),
('tier2','print_format_thermal'),
('tier2','product_labels'),
('tier2','purchase_orders'),
('tier2','purchase_returns'),
('tier2','quick_purchase'),
('tier2','quotations'),
('tier2','receipt_footer_label'),
('tier2','receipt_header_label'),
('tier2','receipt_print'),
('tier2','sales_orders'),
('tier2','sales_returns'),
('tier2','stock_adjustments'),
('tier2','supplier_360_view'),
('tier2','tax_columns_ui'),
('tier2','territory_tagging'),
('tier2','trial_balance'),
('tier2','vouchers_full'),
('tier2','warehouse_multi'),
('tier2','warehouse_valuation'),
('tier2','whatsapp_share'),
('tier2','wht_deduction'),
('tier3','aging_reports'),
('tier3','balance_sheet'),
('tier3','bank_accounts'),
('tier3','barcode_scanner'),
('tier3','bogo_schemes'),
('tier3','cash_book'),
('tier3','cash_flow_statement'),
('tier3','cashbook_title_label'),
('tier3','credit_debit_notes'),
('tier3','credit_limit_enforcement'),
('tier3','customer_360_view'),
('tier3','day_close_lock'),
('tier3','direct_invoicing'),
('tier3','discount_columns_ui'),
('tier3','expenses'),
('tier3','gate_pass'),
('tier3','invoice_payment_mode'),
('tier3','ledger_drilldown'),
('tier3','manual_bonus_qty'),
('tier3','packaging_uom'),
('tier3','pod_gps'),
('tier3','pod_photo'),
('tier3','pod_signature'),
('tier3','print_format_a4'),
('tier3','print_format_a5'),
('tier3','print_format_thermal'),
('tier3','product_labels'),
('tier3','purchase_orders'),
('tier3','purchase_returns'),
('tier3','quick_purchase'),
('tier3','quotations'),
('tier3','receipt_footer_label'),
('tier3','receipt_header_label'),
('tier3','receipt_print'),
('tier3','sales_orders'),
('tier3','sales_returns'),
('tier3','stock_adjustments'),
('tier3','supplier_360_view'),
('tier3','tax_columns_ui'),
('tier3','tax_engine'),
('tier3','territory_tagging'),
('tier3','trial_balance'),
('tier3','vouchers_full'),
('tier3','warehouse_multi'),
('tier3','warehouse_valuation'),
('tier3','whatsapp_share'),
('tier3','wht_deduction');
/*!40000 ALTER TABLE `package_features` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `packages`
--

DROP TABLE IF EXISTS `packages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `packages` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(40) NOT NULL COMMENT 'e.g. tier1, tier2, tier3',
  `label` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `module_keys` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'JSON array of module key strings' CHECK (json_valid(`module_keys`)),
  `price` decimal(10,2) NOT NULL DEFAULT 0.00,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_packages_key` (`key`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Subscription tier bundles with their included module keys';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `packages`
--

LOCK TABLES `packages` WRITE;
/*!40000 ALTER TABLE `packages` DISABLE KEYS */;
INSERT INTO `packages` VALUES
(1,'tier1','Tier 1','Core modules for small businesses: products, inventory, basic sales, tax, customers/suppliers.','[\"core\",\"products\",\"inventory\",\"sales\",\"customers_suppliers\",\"procurement\",\"accounting_basic\"]',0.00,1,'2026-09-10 12:21:04'),
(2,'tier2','Tier 2','Everything in Tier 1 plus procurement, RBAC roles, basic accounting, and multi-warehouse.','[\"core\", \"products\", \"inventory\", \"sales\", \"customers_suppliers\", \"procurement\", \"roles_permissions\", \"accounting_basic\", \"tax_discount\", \"areas_routes\", \"accounting_full\"]',2999.00,1,'2026-09-10 12:21:04'),
(3,'tier3','Tier 3 - Distribution','Full platform: all Tier 2 modules plus van sales, fleet, areas/routes, and full accounting.','[\"core\", \"products\", \"inventory\", \"sales\", \"tax_discount\", \"customers_suppliers\", \"procurement\", \"roles_permissions\", \"accounting_basic\", \"van_sales\", \"fleet\", \"areas_routes\", \"accounting_full\"]',6999.00,1,'2026-09-10 12:21:04');
/*!40000 ALTER TABLE `packages` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `payments`
--

DROP TABLE IF EXISTS `payments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `payments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `invoice_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `amount` decimal(14,2) NOT NULL,
  `payment_date` date NOT NULL,
  `method` enum('cash','card','bank_transfer','cheque','other') NOT NULL DEFAULT 'cash',
  `reference` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `bank_account_id` int(10) unsigned DEFAULT NULL,
  `status` enum('active','voided') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'active',
  `voided_at` datetime DEFAULT NULL,
  `void_je_id` bigint(20) unsigned DEFAULT NULL,
  `voucher_id` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_payments_invoice` (`invoice_id`),
  KEY `idx_payments_customer` (`customer_id`),
  KEY `fk_payments_company` (`company_id`),
  KEY `fk_payments_supplier` (`supplier_id`),
  KEY `idx_pay_company_date` (`company_id`,`payment_date`),
  KEY `fk_pay_bank_account` (`bank_account_id`),
  KEY `idx_pay_status` (`company_id`,`status`),
  KEY `idx_pay_voucher` (`company_id`,`voucher_id`),
  CONSTRAINT `fk_pay_bank_account` FOREIGN KEY (`bank_account_id`) REFERENCES `bank_accounts` (`id`),
  CONSTRAINT `fk_payments_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_payments_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
  CONSTRAINT `fk_payments_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_payments_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=61 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Customer payment records';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `payments`
--

LOCK TABLES `payments` WRITE;
/*!40000 ALTER TABLE `payments` DISABLE KEYS */;
INSERT INTO `payments` VALUES
(1,1,1,NULL,NULL,260.85,'2026-09-11','cash',NULL,NULL,1,'2026-09-11 12:56:41',NULL,'active',NULL,NULL,NULL),
(2,1,1,NULL,NULL,0.01,'2026-09-11','cash',NULL,NULL,1,'2026-09-11 14:54:47',NULL,'active',NULL,NULL,NULL),
(3,1,3,1,NULL,1502.51,'2026-09-16','cash',NULL,NULL,1,'2026-09-16 17:54:08',NULL,'active',NULL,NULL,NULL),
(4,1,4,1,NULL,125.21,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 10:27:34',NULL,'active',NULL,NULL,NULL),
(5,1,5,NULL,NULL,10.44,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 11:23:44',NULL,'active',NULL,NULL,NULL),
(6,1,6,NULL,NULL,10.44,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 11:24:16',NULL,'active',NULL,NULL,NULL),
(7,1,10,1,NULL,10.52,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 17:12:37',NULL,'active',NULL,NULL,NULL),
(8,1,11,1,NULL,10.52,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 17:15:19',NULL,'active',NULL,NULL,NULL),
(9,1,12,1,NULL,10.52,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 17:21:39',NULL,'active',NULL,NULL,NULL),
(10,1,13,1,NULL,10.52,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 17:25:26',NULL,'active',NULL,NULL,NULL),
(11,1,14,1,NULL,0.88,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 17:40:41',NULL,'active',NULL,NULL,NULL),
(12,1,15,NULL,NULL,0.88,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 17:46:31',NULL,'active',NULL,NULL,NULL),
(13,1,16,NULL,NULL,10.52,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 17:50:37',NULL,'active',NULL,NULL,NULL),
(14,1,17,NULL,NULL,10.50,'2026-09-18','cash',NULL,NULL,1,'2026-09-18 17:52:58',NULL,'active',NULL,NULL,NULL),
(15,1,19,NULL,NULL,50.00,'2026-09-19','cash',NULL,NULL,1,'2026-09-19 12:34:01',NULL,'active',NULL,NULL,NULL),
(16,1,19,NULL,NULL,10.00,'2026-09-19','cash',NULL,NULL,1,'2026-09-19 12:34:38',NULL,'active',NULL,NULL,NULL),
(17,1,19,NULL,NULL,65.95,'2026-09-19','cash',NULL,NULL,1,'2026-09-19 12:34:57',NULL,'active',NULL,NULL,NULL),
(18,1,20,NULL,NULL,50.00,'2026-09-19','cash',NULL,NULL,1,'2026-09-19 12:44:20',NULL,'active',NULL,NULL,NULL),
(19,1,NULL,NULL,1,15.74,'2026-09-19','cash',NULL,NULL,1,'2026-09-19 13:21:43',NULL,'voided','2026-12-14 12:22:00',NULL,NULL),
(20,1,20,NULL,NULL,75.95,'2026-09-19','cash',NULL,NULL,1,'2026-09-19 14:40:45',NULL,'active',NULL,NULL,NULL),
(21,1,23,NULL,NULL,125.95,'2026-09-19','cash',NULL,NULL,1,'2026-09-19 17:39:20',NULL,'active',NULL,NULL,NULL),
(22,1,24,NULL,NULL,125.95,'2026-09-19','cash',NULL,NULL,1,'2026-09-19 17:40:01',NULL,'active',NULL,NULL,NULL),
(23,1,NULL,NULL,1,47.00,'2026-09-21','cash',NULL,NULL,1,'2026-09-21 17:32:36',NULL,'active',NULL,NULL,NULL),
(24,1,26,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 11:35:28',NULL,'active',NULL,NULL,8),
(25,1,27,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 11:41:12',NULL,'active',NULL,NULL,9),
(26,1,28,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 12:53:32',NULL,'active',NULL,NULL,10),
(27,1,29,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 13:04:18',NULL,'active',NULL,NULL,11),
(28,1,30,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 13:19:12',NULL,'active',NULL,NULL,12),
(29,1,31,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 17:08:45',NULL,'active',NULL,NULL,13),
(30,1,32,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 17:10:38',NULL,'active',NULL,NULL,14),
(31,1,33,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 17:50:23',NULL,'active',NULL,NULL,15),
(32,1,34,2,NULL,125.95,'2026-09-24','cash',NULL,NULL,1,'2026-09-24 17:50:34',NULL,'active',NULL,NULL,16),
(33,1,37,2,NULL,125.21,'2026-09-27','cash',NULL,NULL,1,'2026-09-27 05:06:47',NULL,'active',NULL,NULL,17),
(34,1,18,1,NULL,50.00,'2026-09-27','cash',NULL,NULL,1,'2026-09-27 05:22:50',NULL,'active',NULL,NULL,18),
(35,1,25,2,NULL,125.95,'2026-09-27','cash',NULL,NULL,1,'2026-09-27 05:22:59',NULL,'active',NULL,NULL,19),
(36,1,38,2,NULL,125.21,'2026-09-27','cash',NULL,NULL,1,'2026-09-27 05:44:55',NULL,'active',NULL,NULL,20),
(37,1,39,1,NULL,125.21,'2026-09-27','cash',NULL,NULL,1,'2026-09-27 05:46:15',NULL,'active',NULL,NULL,21),
(38,1,41,1,NULL,125.21,'2026-09-28','cash',NULL,NULL,1,'2026-09-28 23:46:34',NULL,'active',NULL,NULL,22),
(39,1,43,NULL,NULL,125.21,'2026-09-28','cash',NULL,NULL,1,'2026-09-28 23:56:07',NULL,'active',NULL,NULL,NULL),
(40,1,47,NULL,NULL,120.00,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 15:33:21',NULL,'active',NULL,NULL,NULL),
(41,1,48,NULL,NULL,120.00,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 15:37:23',NULL,'active',NULL,NULL,NULL),
(42,1,49,NULL,NULL,120.00,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 15:42:59',NULL,'active',NULL,NULL,NULL),
(43,1,NULL,NULL,1,94.38,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 15:43:47',NULL,'active',NULL,NULL,NULL),
(44,1,NULL,NULL,1,47.11,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 15:45:26',NULL,'active',NULL,NULL,NULL),
(45,1,NULL,NULL,1,47.11,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 15:58:38',NULL,'active',NULL,NULL,NULL),
(46,1,NULL,NULL,1,100.00,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 16:09:37',NULL,'active',NULL,NULL,NULL),
(47,1,50,NULL,NULL,120.00,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 16:09:48',NULL,'active',NULL,NULL,NULL),
(48,1,51,NULL,NULL,120.00,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 16:49:23',NULL,'active',NULL,NULL,NULL),
(49,1,52,NULL,NULL,120.00,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 16:57:21',NULL,'active',NULL,NULL,NULL),
(50,1,53,NULL,NULL,120.00,'2026-10-01','cash',NULL,NULL,1,'2026-10-01 11:59:42',NULL,'active',NULL,NULL,NULL),
(51,1,54,NULL,NULL,120.00,'2026-11-18','cash','INV-00020','Walk-in cash sale',1,'2026-11-18 11:27:44',NULL,'active',NULL,NULL,NULL),
(52,1,55,2,NULL,120.00,'2026-11-18','cash',NULL,NULL,1,'2026-11-18 11:28:24',NULL,'active',NULL,NULL,31),
(55,1,58,2,NULL,120.00,'2026-11-19','bank_transfer',NULL,NULL,1,'2026-11-19 17:41:02',NULL,'voided','2026-12-14 17:54:04',135,33),
(56,1,59,2,NULL,120.00,'2026-11-19','cash','INV-00023','Upfront payment at invoicing',1,'2026-11-19 17:54:43',NULL,'active',NULL,NULL,34),
(57,1,60,NULL,NULL,160.00,'2026-11-19','cash','INV-00024','Walk-in cash sale',1,'2026-11-19 17:56:35',NULL,'active',NULL,NULL,NULL),
(58,1,62,NULL,NULL,120.00,'2026-12-14','cash','INV-00026','Walk-in cash sale',1,'2026-12-14 17:46:02',NULL,'active',NULL,NULL,NULL),
(59,1,63,NULL,NULL,120.00,'2026-12-14','cash','INV-00027','Walk-in cash sale',1,'2026-12-14 17:46:31',NULL,'active',NULL,NULL,NULL),
(60,1,NULL,NULL,1,2500.00,'2026-12-15','cash','QP-19','Upfront payment for Quick Purchase #19',1,'2026-12-15 17:44:10',NULL,'active',NULL,NULL,NULL);
/*!40000 ALTER TABLE `payments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `permissions`
--

DROP TABLE IF EXISTS `permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `permissions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(100) NOT NULL COMMENT 'snake_case, e.g. products.create',
  `label` varchar(150) NOT NULL,
  `module_key` varchar(80) DEFAULT NULL COMMENT 'Optional grouping by module',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permissions_key` (`key`)
) ENGINE=InnoDB AUTO_INCREMENT=102 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='System-wide permission catalogue';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `permissions`
--

LOCK TABLES `permissions` WRITE;
/*!40000 ALTER TABLE `permissions` DISABLE KEYS */;
INSERT INTO `permissions` VALUES
(1,'dashboard.view','View Dashboard','core','2026-09-10 12:21:04'),
(2,'settings.view','View Settings','core','2026-09-10 12:21:04'),
(3,'settings.edit','Edit Settings','core','2026-09-10 12:21:04'),
(4,'users.view','View Users','core','2026-09-10 12:21:04'),
(5,'users.create','Create Users','core','2026-09-10 12:21:04'),
(6,'users.edit','Edit Users','core','2026-09-10 12:21:04'),
(7,'users.delete','Delete Users','core','2026-09-10 12:21:04'),
(8,'products.view','View Products','products','2026-09-10 12:21:04'),
(9,'products.create','Create Products','products','2026-09-10 12:21:04'),
(10,'products.edit','Edit Products','products','2026-09-10 12:21:04'),
(11,'products.delete','Delete Products','products','2026-09-10 12:21:04'),
(12,'categories.view','View Categories','products','2026-09-10 12:21:04'),
(13,'categories.create','Create Categories','products','2026-09-10 12:21:04'),
(14,'categories.edit','Edit Categories','products','2026-09-10 12:21:04'),
(15,'categories.delete','Delete Categories','products','2026-09-10 12:21:04'),
(16,'uom.view','View Units of Measure','products','2026-09-10 12:21:04'),
(17,'uom.create','Create UOM','products','2026-09-10 12:21:04'),
(18,'uom.edit','Edit UOM','products','2026-09-10 12:21:04'),
(19,'uom.delete','Delete UOM','products','2026-09-10 12:21:04'),
(20,'inventory.view','View Inventory','inventory','2026-09-10 12:21:04'),
(21,'inventory.adjust','Post Stock Adjustments','inventory','2026-09-10 12:21:04'),
(22,'inventory.transfer','Transfer Stock','inventory','2026-09-10 12:21:04'),
(23,'stock_ledger.view','View Stock Ledger','inventory','2026-09-10 12:21:04'),
(24,'invoices.view','View Invoices','sales','2026-09-10 12:21:04'),
(25,'invoices.create','Create Invoices','sales','2026-09-10 12:21:04'),
(26,'invoices.edit','Edit Invoices','sales','2026-09-10 12:21:04'),
(27,'invoices.delete','Delete Invoices','sales','2026-09-10 12:21:04'),
(28,'invoices.void','Void Invoices','sales','2026-09-10 12:21:04'),
(29,'payments.view','View Payments','sales','2026-09-10 12:21:04'),
(30,'payments.create','Record Payments','sales','2026-09-10 12:21:04'),
(31,'tax_profiles.view','View Tax Profiles','tax_discount','2026-09-10 12:21:04'),
(32,'tax_profiles.create','Create Tax Profiles','tax_discount','2026-09-10 12:21:04'),
(33,'tax_profiles.edit','Edit Tax Profiles','tax_discount','2026-09-10 12:21:04'),
(34,'tax_profiles.delete','Delete Tax Profiles','tax_discount','2026-09-10 12:21:04'),
(35,'customers.view','View Customers','customers_suppliers','2026-09-10 12:21:04'),
(36,'customers.create','Create Customers','customers_suppliers','2026-09-10 12:21:04'),
(37,'customers.edit','Edit Customers','customers_suppliers','2026-09-10 12:21:04'),
(38,'customers.delete','Delete Customers','customers_suppliers','2026-09-10 12:21:04'),
(39,'suppliers.view','View Suppliers','customers_suppliers','2026-09-10 12:21:04'),
(40,'suppliers.create','Create Suppliers','customers_suppliers','2026-09-10 12:21:04'),
(41,'suppliers.edit','Edit Suppliers','customers_suppliers','2026-09-10 12:21:04'),
(42,'suppliers.delete','Delete Suppliers','customers_suppliers','2026-09-10 12:21:04'),
(43,'purchases.view','View Purchases','procurement','2026-09-10 12:21:04'),
(44,'purchases.create','Create Purchase Orders','procurement','2026-09-10 12:21:04'),
(45,'purchases.edit','Edit Purchase Orders','procurement','2026-09-10 12:21:04'),
(46,'purchases.delete','Delete Purchase Orders','procurement','2026-09-10 12:21:04'),
(47,'grn.create','Receive Goods (GRN)','procurement','2026-09-10 12:21:04'),
(48,'roles.view','View Roles','roles_permissions','2026-09-10 12:21:04'),
(49,'roles.create','Create Roles','roles_permissions','2026-09-10 12:21:04'),
(50,'roles.edit','Edit Roles','roles_permissions','2026-09-10 12:21:04'),
(51,'roles.delete','Delete Roles','roles_permissions','2026-09-10 12:21:04'),
(52,'accounts.view','View Accounts (COA)','accounting_basic','2026-09-10 12:21:04'),
(53,'journals.view','View Journal Entries','accounting_basic','2026-09-10 12:21:04'),
(54,'journals.create','Create Journal Entries','accounting_basic','2026-09-10 12:21:04'),
(55,'reports.pl','View P&L Report','accounting_basic','2026-09-10 12:21:04'),
(56,'warehouses.view','View Warehouses','warehouse_multi','2026-09-10 12:21:04'),
(57,'warehouses.create','Create Warehouses','warehouse_multi','2026-09-10 12:21:04'),
(58,'warehouses.edit','Edit Warehouses','warehouse_multi','2026-09-10 12:21:04'),
(59,'van_sales.view','View Van Sales','van_sales','2026-09-10 12:21:04'),
(60,'van_sales.dispatch','Dispatch Van Load','van_sales','2026-09-10 12:21:04'),
(61,'fleet.view','View Fleet','fleet','2026-09-10 12:21:04'),
(62,'fleet.manage','Manage Fleet','fleet','2026-09-10 12:21:04'),
(63,'routes.view','View Routes','areas_routes','2026-09-10 12:21:04'),
(64,'routes.manage','Manage Routes','areas_routes','2026-09-10 12:21:04'),
(65,'ap.view','View Accounts Payable','accounting_full','2026-09-10 12:21:04'),
(66,'ar.view','View Accounts Receivable','accounting_full','2026-09-10 12:21:04'),
(67,'bank_recon.view','View Bank Reconciliation','accounting_full','2026-09-10 12:21:04'),
(68,'reports.balance_sheet','View Balance Sheet','accounting_full','2026-09-10 12:21:04'),
(69,'company_modules.manage','Manage Company Modules','core','2026-09-10 12:21:04'),
(80,'purchases.quick_purchase.create','Create Quick Purchase','purchases','2026-09-15 11:13:55'),
(81,'purchases.quick_purchase.view','View Quick Purchase','purchases','2026-09-15 11:13:55'),
(82,'inventory.stock.view','View Stock','inventory','2026-09-15 11:13:55'),
(83,'inventory.stock.adjust','Adjust Stock','inventory','2026-09-15 11:13:55'),
(84,'purchases.po.view','View Purchase Orders','procurement','2026-09-15 14:38:32'),
(85,'purchases.po.create','Create Purchase Orders','procurement','2026-09-15 14:38:32'),
(86,'purchases.po.approve','Approve Purchase Orders','procurement','2026-09-15 14:38:32'),
(87,'purchases.po.receive','Receive Purchase Orders','procurement','2026-09-15 14:38:32'),
(90,'sales.returns.create','Create Sales Returns','sales','2026-11-17 12:41:34'),
(91,'sales.returns.post','Post Sales Returns to GL','sales','2026-11-17 12:41:34'),
(92,'quotations.cancel','Cancel Quotations','sales','2026-11-17 12:41:34'),
(93,'customers.credit_override','Override Credit Limit','customers_suppliers','2026-11-17 12:41:34'),
(94,'purchases.returns.create','Create Purchase Returns','procurement','2026-11-17 12:41:34'),
(95,'expenses.create','Manage Expenses','accounting_basic','2026-12-14 12:22:00'),
(96,'suppliers.payment.create','Pay Suppliers','customers_suppliers','2026-12-14 12:22:00'),
(97,'warehouses.manage','Create / edit / set default warehouses','warehouse_multi','2026-12-17 16:59:23'),
(98,'warehouses.archive','Deactivate / reactivate warehouses','warehouse_multi','2026-12-17 16:59:23'),
(99,'gate_passes.view','View Gate Passes & Loading Sheets','inventory','2026-12-18 11:09:15'),
(100,'gate_passes.manage','Create, Issue & Dispatch Gate Passes','inventory','2026-12-18 11:09:15'),
(101,'gate_passes.cancel','Cancel Gate Passes','inventory','2026-12-18 11:09:15');
/*!40000 ALTER TABLE `permissions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `price_list_items`
--

DROP TABLE IF EXISTS `price_list_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `price_list_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `price_list_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `custom_base_price` decimal(14,4) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_price_list_product` (`price_list_id`,`product_id`),
  KEY `idx_pli_product` (`product_id`),
  CONSTRAINT `fk_pli_price_list` FOREIGN KEY (`price_list_id`) REFERENCES `price_lists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `price_list_items`
--

LOCK TABLES `price_list_items` WRITE;
/*!40000 ALTER TABLE `price_list_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `price_list_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `price_lists`
--

DROP TABLE IF EXISTS `price_lists`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `price_lists` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_price_lists_company` (`company_id`),
  CONSTRAINT `fk_price_lists_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `price_lists`
--

LOCK TABLES `price_lists` WRITE;
/*!40000 ALTER TABLE `price_lists` DISABLE KEYS */;
/*!40000 ALTER TABLE `price_lists` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `product_uom_conversions`
--

DROP TABLE IF EXISTS `product_uom_conversions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `product_uom_conversions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `from_uom_id` int(10) unsigned NOT NULL,
  `to_uom_id` int(10) unsigned NOT NULL,
  `factor` decimal(14,6) NOT NULL COMMENT 'from_uom * factor = to_uom quantity',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_puom_product_from_to` (`product_id`,`from_uom_id`,`to_uom_id`),
  KEY `fk_puom_company` (`company_id`),
  KEY `fk_puom_from_uom` (`from_uom_id`),
  KEY `fk_puom_to_uom` (`to_uom_id`),
  CONSTRAINT `fk_puom_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_puom_from_uom` FOREIGN KEY (`from_uom_id`) REFERENCES `units_of_measure` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_puom_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_puom_to_uom` FOREIGN KEY (`to_uom_id`) REFERENCES `units_of_measure` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='UOM conversion factors per product';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `product_uom_conversions`
--

LOCK TABLES `product_uom_conversions` WRITE;
/*!40000 ALTER TABLE `product_uom_conversions` DISABLE KEYS */;
INSERT INTO `product_uom_conversions` VALUES
(1,1,3,1,4,12.000000,'2026-09-11 11:39:56'),
(2,1,9,1,1,1.000000,'2026-09-30 23:43:02'),
(3,1,10,1,4,24.000000,'2026-11-19 17:48:22');
/*!40000 ALTER TABLE `product_uom_conversions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `products`
--

DROP TABLE IF EXISTS `products`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `products` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `base_uom_id` int(10) unsigned DEFAULT NULL,
  `purchase_tax_profile_id` int(10) unsigned DEFAULT NULL COMMENT 'FK → tax_profiles (side=purchase)',
  `sale_tax_profile_id` int(10) unsigned DEFAULT NULL COMMENT 'FK → tax_profiles (side=sale)',
  `purchase_discount_profile_id` int(10) unsigned DEFAULT NULL COMMENT 'FK → discount_profiles (side=purchase)',
  `sale_discount_profile_id` int(10) unsigned DEFAULT NULL COMMENT 'FK → discount_profiles (side=sale)',
  `sku` varchar(100) NOT NULL,
  `barcode` varchar(100) DEFAULT NULL,
  `name` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `cost_price` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `avg_cost` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `sale_price` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `reorder_level` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `price_basis` enum('base','packaging') NOT NULL DEFAULT 'base',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_sku_company` (`company_id`,`sku`),
  KEY `fk_products_category` (`category_id`),
  KEY `fk_products_base_uom` (`base_uom_id`),
  KEY `fk_products_purchase_tax` (`purchase_tax_profile_id`),
  KEY `fk_products_sale_tax` (`sale_tax_profile_id`),
  KEY `fk_products_purchase_disc` (`purchase_discount_profile_id`),
  KEY `fk_products_sale_disc` (`sale_discount_profile_id`),
  KEY `idx_products_company_barcode` (`company_id`,`barcode`),
  CONSTRAINT `fk_products_base_uom` FOREIGN KEY (`base_uom_id`) REFERENCES `units_of_measure` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_products_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_products_purchase_disc` FOREIGN KEY (`purchase_discount_profile_id`) REFERENCES `discount_profiles` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_products_purchase_tax` FOREIGN KEY (`purchase_tax_profile_id`) REFERENCES `tax_profiles` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_products_sale_disc` FOREIGN KEY (`sale_discount_profile_id`) REFERENCES `discount_profiles` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_products_sale_tax` FOREIGN KEY (`sale_tax_profile_id`) REFERENCES `tax_profiles` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Product/item master per company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `products`
--

LOCK TABLES `products` WRITE;
/*!40000 ALTER TABLE `products` DISABLE KEYS */;
INSERT INTO `products` VALUES
(3,1,2,1,2,1,2,1,'SKU-0004','111','cola',NULL,50.0000,50.0000,120.0000,0.0000,'base',1,'2026-09-11 11:39:56','2026-12-15 17:43:46'),
(8,1,1,4,NULL,NULL,NULL,NULL,'TEST-BASE-101','2001965077128','Test Base Product',NULL,30.0000,30.0000,50.0000,0.0000,'base',1,'2026-09-18 11:40:39','2026-11-19 17:45:19'),
(9,1,2,1,NULL,NULL,NULL,NULL,'SKU-0005','123','lays','lays',100.0000,100.0000,120.0000,0.0000,'base',1,'2026-09-30 23:43:02','2026-11-19 11:52:46'),
(10,1,1,1,2,1,NULL,1,'SKU-0006','2001440721973','Kurkuray',NULL,20.0000,20.0000,40.0000,0.0000,'base',1,'2026-11-19 17:48:22','2026-11-19 17:50:50');
/*!40000 ALTER TABLE `products` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `purchase_order_items`
--

DROP TABLE IF EXISTS `purchase_order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_order_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `po_id` int(11) NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `uom_type` enum('base','packaging') NOT NULL DEFAULT 'base',
  `packaging_factor` decimal(15,4) NOT NULL DEFAULT 1.0000,
  `qty` decimal(14,4) NOT NULL,
  `returned_qty` decimal(14,4) DEFAULT 0.0000,
  `loose_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `bonus_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `bonus_uom_type` enum('base','packaging') NOT NULL DEFAULT 'base',
  `base_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `received_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `cost_price` decimal(14,4) NOT NULL,
  `tax_profile_id` int(11) DEFAULT NULL,
  `tax_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_profile_id` int(11) DEFAULT NULL,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `wht_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `wht_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `net_unit_price` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `received_unit_cost` decimal(14,4) DEFAULT NULL,
  `total_price` decimal(14,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_poi_po` (`po_id`),
  KEY `idx_poi_product` (`product_id`),
  CONSTRAINT `fk_poi_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`id`),
  CONSTRAINT `fk_poi_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `purchase_order_items`
--

LOCK TABLES `purchase_order_items` WRITE;
/*!40000 ALTER TABLE `purchase_order_items` DISABLE KEYS */;
INSERT INTO `purchase_order_items` VALUES
(1,1,3,'base',12.0000,1.0000,0.0000,0.0000,0.0000,'base',1.0000,1.0000,8.3300,2,1.37,2,1.83,0.20,0.01,6.5000,NULL,7.87),
(2,2,3,'base',12.0000,1.0000,0.0000,0.0000,0.0000,'base',1.0000,1.0000,8.3300,2,1.37,2,1.83,0.20,0.01,6.5000,NULL,7.87),
(3,3,3,'base',12.0000,1.0000,1.0000,0.0000,0.0000,'base',1.0000,1.0000,50.0000,2,8.19,2,11.00,0.20,0.08,39.0000,NULL,47.19),
(4,4,3,'base',12.0000,2.0000,2.0000,0.0000,0.0000,'base',2.0000,2.0000,50.0000,2,16.38,2,22.00,0.20,0.16,39.0000,NULL,94.38),
(5,5,10,'base',24.0000,1.0000,0.0000,0.0000,0.0000,'base',1.0000,1.0000,20.0000,NULL,0.00,NULL,0.00,0.00,0.00,20.0000,NULL,20.00);
/*!40000 ALTER TABLE `purchase_order_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `purchase_orders`
--

DROP TABLE IF EXISTS `purchase_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `supplier_id` int(11) NOT NULL,
  `po_number` varchar(50) DEFAULT NULL,
  `po_date` date NOT NULL,
  `status` enum('draft','approved','partially_received','received','closed','cancelled') DEFAULT 'draft',
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `tax_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `created_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_po_company_date` (`company_id`,`po_date`),
  KEY `idx_po_company_supplier` (`company_id`,`supplier_id`),
  CONSTRAINT `fk_purchase_orders_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `purchase_orders`
--

LOCK TABLES `purchase_orders` WRITE;
/*!40000 ALTER TABLE `purchase_orders` DISABLE KEYS */;
INSERT INTO `purchase_orders` VALUES
(1,1,1,'PO-20260915-1','2026-09-15','received',6.50,1.83,1.37,7.87,1,'2026-09-15 12:06:34','2026-09-15 12:22:41'),
(2,1,1,'PO-20260915-2','2026-09-15','received',6.50,1.83,1.37,7.87,1,'2026-09-15 12:11:35','2026-09-15 12:28:02'),
(3,1,1,'PO-20260921-3','2026-09-21','received',39.00,11.00,8.19,47.19,1,'2026-09-21 12:21:30','2026-09-21 12:21:31'),
(4,1,1,'PO-20260921-4','2026-09-21','received',78.00,22.00,16.38,94.38,1,'2026-09-21 12:39:49','2026-09-21 12:39:51'),
(5,1,1,'PO-20261119-5','2026-11-19','received',20.00,0.00,0.00,20.00,1,'2026-11-19 12:52:02','2026-11-19 12:52:13');
/*!40000 ALTER TABLE `purchase_orders` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `purchase_return_items`
--

DROP TABLE IF EXISTS `purchase_return_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_return_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `purchase_return_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `quantity` decimal(14,4) NOT NULL,
  `unit_price` decimal(14,4) NOT NULL,
  `tax_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `subtotal` decimal(14,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_return` (`purchase_return_id`),
  KEY `idx_product` (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `purchase_return_items`
--

LOCK TABLES `purchase_return_items` WRITE;
/*!40000 ALTER TABLE `purchase_return_items` DISABLE KEYS */;
INSERT INTO `purchase_return_items` VALUES
(1,1,3,1.0000,50.0000,0.00,0.00,50.00),
(2,2,3,1.0000,50.0000,0.00,0.00,50.00),
(3,3,3,1.0000,50.0000,0.00,0.00,50.00),
(4,4,3,1.0000,50.0000,0.00,0.00,50.00),
(5,5,3,1.0000,50.0000,8.19,11.00,47.19);
/*!40000 ALTER TABLE `purchase_return_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `purchase_returns`
--

DROP TABLE IF EXISTS `purchase_returns`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `purchase_returns` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `supplier_id` int(10) unsigned NOT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `purchase_order_id` int(10) unsigned DEFAULT NULL,
  `quick_purchase_id` int(10) unsigned DEFAULT NULL,
  `return_number` varchar(50) NOT NULL,
  `return_date` date NOT NULL,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `reason` text DEFAULT NULL,
  `status` enum('draft','posted','voided') NOT NULL DEFAULT 'posted',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_supplier` (`supplier_id`),
  KEY `idx_pr_quick_purchase` (`quick_purchase_id`),
  KEY `idx_prt_company_date` (`company_id`,`return_date`),
  CONSTRAINT `fk_purchase_returns_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Core purchase returns. If GRN is built later, extend this table. DO NOT create a second one.';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `purchase_returns`
--

LOCK TABLES `purchase_returns` WRITE;
/*!40000 ALTER TABLE `purchase_returns` DISABLE KEYS */;
INSERT INTO `purchase_returns` VALUES
(1,1,1,1,4,NULL,'PRN-20261007-0001','2026-10-07',50.00,NULL,'posted',1,'2026-10-07 15:50:18','2026-10-07 15:50:18'),
(2,1,1,1,4,NULL,'PRN-20261007-0002','2026-10-07',50.00,NULL,'posted',1,'2026-10-07 15:50:48','2026-10-07 15:50:48'),
(3,1,1,1,4,NULL,'PRN-20261007-0003','2026-10-07',50.00,NULL,'posted',1,'2026-10-07 16:02:41','2026-10-07 16:02:41'),
(4,1,1,1,4,NULL,'PRN-20261007-0004','2026-10-07',50.00,NULL,'posted',1,'2026-10-07 16:03:18','2026-10-07 16:03:18'),
(5,1,1,1,3,NULL,'PRN-20261007-0005','2026-10-07',47.19,NULL,'posted',1,'2026-10-07 16:46:12','2026-10-07 16:46:12');
/*!40000 ALTER TABLE `purchase_returns` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `quick_purchase_items`
--

DROP TABLE IF EXISTS `quick_purchase_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quick_purchase_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quick_purchase_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `base_qty` decimal(14,4) NOT NULL,
  `returned_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `bonus_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `bonus_uom_type` enum('base','packaging') NOT NULL DEFAULT 'base',
  `base_unit_cost` decimal(14,4) NOT NULL,
  `standard_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `std_discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `extra_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `extra_discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `gst_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `gst_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `further_tax_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `further_tax_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `wht_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `wht_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_qpi_qp` (`quick_purchase_id`),
  KEY `fk_qpi_product` (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `quick_purchase_items`
--

LOCK TABLES `quick_purchase_items` WRITE;
/*!40000 ALTER TABLE `quick_purchase_items` DISABLE KEYS */;
INSERT INTO `quick_purchase_items` VALUES
(1,1,3,NULL,1.0000,0.0000,0.0000,'base',8.3300,10.00,0.83,5.00,0.42,18.00,1.27,5.00,0.35,0.20,0.02,8.70),
(2,2,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,15.00,7.50,7.00,3.50,18.00,7.02,3.00,1.17,0.20,0.08,47.19),
(3,3,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,15.00,7.50,7.00,3.50,18.00,7.02,3.00,1.17,0.20,0.08,47.19),
(4,4,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,15.00,7.50,7.00,3.50,18.00,7.02,3.00,1.17,0.20,0.08,47.19),
(5,5,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,15.00,7.50,7.00,3.50,18.00,7.02,3.00,1.17,0.20,0.08,47.19),
(6,6,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,15.00,7.50,7.00,3.50,18.00,7.02,3.00,1.17,0.20,0.08,47.19),
(7,7,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,15.00,7.50,7.00,3.50,18.00,7.02,3.00,1.17,0.20,0.08,47.19),
(12,12,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,50.00),
(13,13,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,50.00),
(14,14,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,50.00),
(15,15,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,50.00),
(16,16,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,50.00),
(17,17,3,NULL,1.0000,0.0000,0.0000,'base',50.0000,0.00,0.00,0.00,0.00,18.00,9.00,3.00,1.50,0.20,0.10,60.50),
(18,18,3,NULL,10.0000,0.0000,0.0000,'base',50.0000,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,500.00),
(19,19,3,NULL,50.0000,0.0000,0.0000,'base',50.0000,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,0.00,2500.00);
/*!40000 ALTER TABLE `quick_purchase_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `quick_purchases`
--

DROP TABLE IF EXISTS `quick_purchases`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quick_purchases` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `branch_id` int(10) unsigned DEFAULT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `purchase_date` date NOT NULL,
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `tax_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `wht_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `status` enum('posted','void') CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'posted',
  `voided_at` datetime DEFAULT NULL,
  `void_je_id` bigint(20) unsigned DEFAULT NULL,
  `bank_account_id` int(10) unsigned DEFAULT NULL,
  `payment_method` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_qp_company` (`company_id`),
  KEY `fk_qp_warehouse` (`warehouse_id`),
  KEY `fk_qp_supplier` (`supplier_id`),
  KEY `idx_qp_company_date` (`company_id`,`purchase_date`),
  CONSTRAINT `fk_qp_supplier_restrict` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_quick_purchases_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `quick_purchases`
--

LOCK TABLES `quick_purchases` WRITE;
/*!40000 ALTER TABLE `quick_purchases` DISABLE KEYS */;
INSERT INTO `quick_purchases` VALUES
(1,1,1,1,NULL,'2026-09-11',7.08,1.25,1.62,8.70,0.02,'test1',1,'2026-09-11 15:45:59','2026-09-11 15:45:59','posted',NULL,NULL,NULL,NULL),
(2,1,1,1,NULL,'2026-10-01',39.00,11.00,8.19,47.19,0.08,NULL,1,'2026-10-01 15:43:24','2026-10-01 15:43:24','posted',NULL,NULL,NULL,NULL),
(3,1,1,1,NULL,'2026-10-01',39.00,11.00,8.19,47.19,0.08,NULL,1,'2026-10-01 15:43:58','2026-10-01 15:43:58','posted',NULL,NULL,NULL,NULL),
(4,1,1,1,1,'2026-10-01',39.00,11.00,8.19,47.19,0.08,NULL,1,'2026-10-01 15:45:06','2026-10-01 15:45:06','posted',NULL,NULL,NULL,NULL),
(5,1,1,1,NULL,'2026-10-01',39.00,11.00,8.19,47.19,0.08,NULL,1,'2026-10-01 15:45:31','2026-10-01 15:45:31','posted',NULL,NULL,NULL,NULL),
(6,1,1,1,NULL,'2026-10-01',39.00,11.00,8.19,47.19,0.08,NULL,1,'2026-10-01 15:46:26','2026-10-01 15:46:26','posted',NULL,NULL,NULL,NULL),
(7,1,1,1,1,'2026-10-01',39.00,11.00,8.19,47.19,0.08,NULL,1,'2026-10-01 15:48:09','2026-10-01 15:48:09','posted',NULL,NULL,NULL,NULL),
(12,1,1,1,1,'2026-10-01',50.00,0.00,0.00,50.00,0.00,NULL,1,'2026-10-01 16:08:28','2026-10-01 16:08:28','posted',NULL,NULL,NULL,NULL),
(13,1,1,1,NULL,'2026-10-01',50.00,0.00,0.00,50.00,0.00,NULL,1,'2026-10-01 16:10:02','2026-10-01 16:10:02','posted',NULL,NULL,NULL,NULL),
(14,1,1,1,1,'2026-10-01',50.00,0.00,0.00,50.00,0.00,NULL,1,'2026-10-01 16:49:34','2026-10-01 16:49:34','posted',NULL,NULL,NULL,NULL),
(15,1,1,1,1,'2026-10-01',50.00,0.00,0.00,50.00,0.00,NULL,1,'2026-10-01 16:57:52','2026-10-01 16:57:52','posted',NULL,NULL,NULL,NULL),
(16,1,1,1,NULL,'2026-10-01',50.00,0.00,0.00,50.00,0.00,NULL,1,'2026-10-01 12:00:02','2026-10-01 12:00:02','posted',NULL,NULL,NULL,NULL),
(17,1,1,1,NULL,'2026-10-01',50.00,0.00,10.50,60.50,0.10,NULL,1,'2026-10-01 12:00:23','2026-10-01 12:00:23','posted',NULL,NULL,NULL,NULL),
(18,1,1,1,1,'2026-12-15',500.00,0.00,0.00,500.00,0.00,NULL,1,'2026-12-15 17:43:46','2026-12-15 17:43:46','posted',NULL,NULL,NULL,'credit'),
(19,1,1,1,1,'2026-12-15',2500.00,0.00,0.00,2500.00,0.00,NULL,1,'2026-12-15 17:44:10','2026-12-15 17:44:10','posted',NULL,NULL,NULL,'cash');
/*!40000 ALTER TABLE `quick_purchases` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `quotation_items`
--

DROP TABLE IF EXISTS `quotation_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quotation_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quotation_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `uom_id` int(10) unsigned DEFAULT NULL,
  `qty` decimal(14,4) NOT NULL,
  `bonus_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `bonus_uom_id` int(11) DEFAULT NULL,
  `unit_price` decimal(14,4) NOT NULL,
  `standard_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `extra_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `gst_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `further_tax_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `wht_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_qi_quotation` (`quotation_id`),
  KEY `idx_qi_product` (`product_id`),
  CONSTRAINT `fk_qi_quotation` FOREIGN KEY (`quotation_id`) REFERENCES `quotations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=25 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `quotation_items`
--

LOCK TABLES `quotation_items` WRITE;
/*!40000 ALTER TABLE `quotation_items` DISABLE KEYS */;
INSERT INTO `quotation_items` VALUES
(1,1,3,'',1,12.0000,1.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,120.00,'2026-09-16 16:13:44'),
(2,2,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.00,'2026-09-18 10:22:52'),
(3,3,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.00,'2026-09-18 10:45:10'),
(4,4,3,'',1,1.0000,0.0000,1,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,'2026-09-18 11:18:43'),
(5,4,3,'',4,12.0000,1.0000,1,10.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-18 11:18:43'),
(6,4,6,'',1,1.0000,0.0000,1,50.0000,0.00,0.00,0.00,0.00,0.00,50.00,'2026-09-18 11:18:43'),
(10,6,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,'2026-09-18 11:22:48'),
(11,7,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,'2026-09-18 17:14:39'),
(12,8,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-19 17:39:55'),
(13,9,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 11:31:12'),
(14,10,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 11:31:52'),
(15,11,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 11:40:49'),
(16,12,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 12:53:17'),
(17,13,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 13:03:50'),
(18,14,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 13:14:50'),
(19,15,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 14:48:52'),
(20,16,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 16:58:03'),
(21,17,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 17:09:39'),
(22,18,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 17:25:15'),
(23,19,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-24 17:50:08'),
(24,20,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,'2026-09-27 05:07:53');
/*!40000 ALTER TABLE `quotation_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `quotations`
--

DROP TABLE IF EXISTS `quotations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `quotations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `branch_id` int(10) unsigned DEFAULT NULL,
  `warehouse_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `quotation_number` varchar(50) NOT NULL,
  `quotation_date` date NOT NULL,
  `expiry_date` date DEFAULT NULL,
  `status` enum('draft','sent','accepted','rejected','expired','converted') NOT NULL DEFAULT 'draft',
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `tax_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `wht_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `area_id` int(10) unsigned DEFAULT NULL,
  `route_id` int(10) unsigned DEFAULT NULL,
  `booker_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_quotation_number` (`company_id`,`quotation_number`),
  KEY `idx_quotations_company` (`company_id`),
  KEY `idx_quotations_customer` (`customer_id`),
  KEY `idx_qt_company_date` (`company_id`,`quotation_date`),
  CONSTRAINT `fk_quot_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
  CONSTRAINT `fk_quotations_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=21 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `quotations`
--

LOCK TABLES `quotations` WRITE;
/*!40000 ALTER TABLE `quotations` DISABLE KEYS */;
INSERT INTO `quotations` VALUES
(1,1,NULL,NULL,1,'QT-20260916-0001','2026-09-16','2026-09-23','converted',0.00,0.00,0.00,1505.52,0.00,'',1,'2026-09-16 16:13:44','2026-09-24 13:01:57',NULL,NULL,NULL),
(2,1,NULL,NULL,NULL,'QT-20260918-0001','2026-09-18','2026-09-25','rejected',0.00,0.00,0.00,125.46,0.00,'',1,'2026-09-18 10:22:52','2026-09-24 13:01:57',NULL,NULL,NULL),
(3,1,NULL,NULL,NULL,'QT-20260918-0002','2026-09-18','2026-09-25','rejected',0.00,0.00,0.00,125.46,0.00,'',1,'2026-09-18 10:45:10','2026-09-24 13:01:57',NULL,NULL,NULL),
(4,1,NULL,NULL,1,'QT-20260918-0003','2026-09-18','2026-09-25','rejected',0.00,0.00,0.00,185.92,0.00,'Behavioral test',1,'2026-09-18 11:18:43','2026-09-24 13:01:57',NULL,NULL,NULL),
(6,1,NULL,NULL,NULL,'QT-20260918-0004','2026-09-18','2026-09-25','converted',0.00,0.00,0.00,10.46,0.00,'',1,'2026-09-18 11:22:48','2026-09-24 13:01:57',NULL,NULL,NULL),
(7,1,NULL,NULL,1,'QT-20260918-0005','2026-09-18','2026-09-25','converted',0.00,0.00,0.00,10.46,0.00,'',1,'2026-09-18 17:14:39','2026-09-24 13:01:57',NULL,NULL,NULL),
(8,1,NULL,NULL,NULL,'QT-20260919-0001','2026-09-19','2026-09-26','converted',0.00,0.00,0.00,125.46,0.00,'',1,'2026-09-19 17:39:55','2026-09-24 13:01:57',NULL,NULL,NULL),
(9,1,NULL,NULL,2,'QT-20260924-0001','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',1,'2026-09-24 11:31:12','2026-09-24 13:01:57',NULL,NULL,NULL),
(10,1,NULL,NULL,2,'QT-20260924-0002','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',1,'2026-09-24 11:31:52','2026-09-24 13:01:57',NULL,NULL,NULL),
(11,1,NULL,NULL,2,'QT-20260924-0003','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',1,'2026-09-24 11:40:49','2026-09-24 13:01:57',NULL,NULL,NULL),
(12,1,NULL,NULL,2,'QT-20260924-0004','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',1,'2026-09-24 12:53:17','2026-09-24 13:01:57',NULL,NULL,NULL),
(13,1,NULL,NULL,2,'QT-20260924-0005','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',7,'2026-09-24 13:03:50','2026-09-24 13:04:15',NULL,NULL,NULL),
(14,1,NULL,NULL,2,'QT-20260924-0006','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',7,'2026-09-24 13:14:50','2026-09-24 13:19:07',NULL,NULL,NULL),
(15,1,NULL,NULL,2,'QT-20260924-0007','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',7,'2026-09-24 14:48:52','2026-09-24 17:02:16',NULL,NULL,NULL),
(16,1,NULL,NULL,2,'QT-20260924-0008','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',7,'2026-09-24 16:58:03','2026-09-24 17:50:31',1,2,7),
(17,1,NULL,NULL,2,'QT-20260924-0009','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',7,'2026-09-24 17:09:39','2026-09-24 17:10:32',1,2,7),
(18,1,NULL,NULL,2,'QT-20260924-0010','2026-09-24','2026-10-01','rejected',0.00,0.00,0.00,125.46,0.00,'',1,'2026-09-24 17:25:15','2026-09-24 17:25:26',NULL,NULL,1),
(19,1,NULL,NULL,2,'QT-20260924-0011','2026-09-24','2026-10-01','converted',0.00,0.00,0.00,125.46,0.00,'',7,'2026-09-24 17:50:08','2026-09-24 17:50:20',1,2,7),
(20,1,NULL,NULL,2,'QT-20260927-0001','2026-09-27','2026-10-04','converted',0.00,0.00,0.00,125.46,0.00,'',7,'2026-09-27 05:07:53','2026-09-27 05:44:43',1,2,7);
/*!40000 ALTER TABLE `quotations` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `role_permissions`
--

DROP TABLE IF EXISTS `role_permissions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `role_permissions` (
  `role_id` int(10) unsigned NOT NULL,
  `permission_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`role_id`,`permission_id`),
  KEY `fk_rp_permission` (`permission_id`),
  CONSTRAINT `fk_rp_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Many-to-many pivot: roles to permissions';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `role_permissions`
--

LOCK TABLES `role_permissions` WRITE;
/*!40000 ALTER TABLE `role_permissions` DISABLE KEYS */;
INSERT INTO `role_permissions` VALUES
(1,1),
(1,2),
(1,3),
(1,4),
(1,5),
(1,6),
(1,7),
(1,8),
(1,9),
(1,10),
(1,11),
(1,12),
(1,13),
(1,14),
(1,15),
(1,16),
(1,17),
(1,18),
(1,19),
(1,20),
(1,21),
(1,22),
(1,23),
(1,24),
(1,25),
(1,26),
(1,27),
(1,28),
(1,29),
(1,30),
(1,31),
(1,32),
(1,33),
(1,34),
(1,35),
(1,36),
(1,37),
(1,38),
(1,39),
(1,40),
(1,41),
(1,42),
(1,43),
(1,44),
(1,45),
(1,46),
(1,47),
(1,48),
(1,49),
(1,50),
(1,51),
(1,52),
(1,53),
(1,54),
(1,55),
(1,56),
(1,57),
(1,58),
(1,59),
(1,60),
(1,61),
(1,62),
(1,63),
(1,64),
(1,65),
(1,66),
(1,67),
(1,68),
(1,69),
(1,80),
(1,81),
(1,82),
(1,83),
(1,84),
(1,85),
(1,86),
(1,87),
(1,90),
(1,91),
(1,92),
(1,93),
(1,94),
(1,95),
(1,96),
(1,97),
(1,98),
(1,99),
(1,100),
(1,101),
(7,8),
(7,24),
(7,25),
(7,35),
(7,90),
(7,91),
(13,1),
(13,2),
(13,3),
(13,4),
(13,5),
(13,6),
(13,7),
(13,8),
(13,9),
(13,10),
(13,11),
(13,12),
(13,13),
(13,14),
(13,15),
(13,16),
(13,17),
(13,18),
(13,19),
(13,20),
(13,21),
(13,22),
(13,23),
(13,24),
(13,25),
(13,26),
(13,27),
(13,28),
(13,29),
(13,30),
(13,31),
(13,32),
(13,33),
(13,34),
(13,35),
(13,36),
(13,37),
(13,38),
(13,39),
(13,40),
(13,41),
(13,42),
(13,43),
(13,44),
(13,45),
(13,46),
(13,47),
(13,48),
(13,49),
(13,50),
(13,51),
(13,52),
(13,53),
(13,54),
(13,55),
(13,56),
(13,57),
(13,58),
(13,59),
(13,60),
(13,61),
(13,62),
(13,63),
(13,64),
(13,65),
(13,66),
(13,67),
(13,68),
(13,69),
(13,80),
(13,81),
(13,82),
(13,83),
(13,84),
(13,85),
(13,86),
(13,87),
(13,90),
(13,91),
(13,92),
(13,93),
(13,94),
(13,95),
(13,96),
(13,97),
(13,98),
(13,99),
(13,100),
(13,101);
/*!40000 ALTER TABLE `role_permissions` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `roles`
--

DROP TABLE IF EXISTS `roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `roles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `description` text DEFAULT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = built-in, cannot be deleted',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_name_company` (`company_id`,`name`),
  CONSTRAINT `fk_roles_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='RBAC roles scoped to a company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `roles`
--

LOCK TABLES `roles` WRITE;
/*!40000 ALTER TABLE `roles` DISABLE KEYS */;
INSERT INTO `roles` VALUES
(1,1,'Owner','Company owner — full access to all permissions',1,'2026-09-10 12:23:15'),
(4,1,'Inventory Manager',NULL,0,'2026-09-15 11:33:10'),
(7,1,'Order Booker',NULL,1,'2026-09-23 16:28:52'),
(13,12,'Owner','Company owner — full access to all permissions',1,'2026-12-14 17:36:28');
/*!40000 ALTER TABLE `roles` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `routes`
--

DROP TABLE IF EXISTS `routes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `routes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `area_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_company` (`company_id`),
  KEY `idx_area` (`area_id`),
  CONSTRAINT `fk_routes_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_routes_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `routes`
--

LOCK TABLES `routes` WRITE;
/*!40000 ALTER TABLE `routes` DISABLE KEYS */;
INSERT INTO `routes` VALUES
(1,1,1,'r1',1),
(2,1,2,'r2',1);
/*!40000 ALTER TABLE `routes` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `sales_order_items`
--

DROP TABLE IF EXISTS `sales_order_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sales_order_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `sales_order_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `uom_id` int(10) unsigned DEFAULT NULL,
  `qty` decimal(14,4) NOT NULL,
  `bonus_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `bonus_uom_id` int(11) DEFAULT NULL,
  `unit_price` decimal(14,4) NOT NULL,
  `standard_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `extra_discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `gst_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `further_tax_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `wht_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `line_total` decimal(14,2) NOT NULL,
  `invoiced_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `invoiced_bonus_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_soi_so` (`sales_order_id`),
  KEY `idx_soi_product` (`product_id`),
  CONSTRAINT `fk_soi_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `fk_soi_sales_order` FOREIGN KEY (`sales_order_id`) REFERENCES `sales_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=46 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sales_order_items`
--

LOCK TABLES `sales_order_items` WRITE;
/*!40000 ALTER TABLE `sales_order_items` DISABLE KEYS */;
INSERT INTO `sales_order_items` VALUES
(1,1,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.00,1.0000,0.0000,'2026-09-16 16:15:09'),
(2,2,3,'',1,12.0000,1.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,120.00,12.0000,1.0000,'2026-09-16 17:14:20'),
(3,3,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.00,0.0000,0.0000,'2026-09-18 10:24:01'),
(4,4,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.00,0.0000,0.0000,'2026-09-18 10:46:52'),
(5,5,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 11:23:05'),
(6,6,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 11:23:59'),
(13,9,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 17:12:18'),
(14,10,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 17:15:03'),
(15,11,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 17:21:34'),
(16,12,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 17:25:21'),
(17,13,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 17:40:25'),
(18,14,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 17:41:19'),
(19,15,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 17:46:43'),
(20,16,3,'',1,1.0000,0.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,10.46,1.0000,0.0000,'2026-09-18 17:52:40'),
(21,17,3,'',1,12.0000,1.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,125.46,12.0000,1.0000,'2026-09-19 12:33:34'),
(22,18,3,'',1,12.0000,1.0000,NULL,10.0000,10.00,5.00,18.00,5.00,0.20,125.46,12.0000,1.0000,'2026-09-19 12:42:13'),
(23,19,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-19 17:39:10'),
(24,20,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-19 17:39:57'),
(25,21,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 11:31:20'),
(26,22,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 11:35:24'),
(27,23,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 11:41:07'),
(28,24,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 12:53:28'),
(29,25,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 13:04:15'),
(30,26,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 13:19:07'),
(31,27,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 17:02:16'),
(32,28,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 17:10:32'),
(33,29,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 17:50:20'),
(34,30,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-24 17:50:31'),
(35,31,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-27 05:00:35'),
(36,32,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-27 05:44:43'),
(37,33,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-27 05:46:03'),
(38,34,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-28 23:12:43'),
(39,35,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-28 23:46:30'),
(40,36,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-28 23:46:50'),
(41,37,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-28 23:55:44'),
(42,38,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-28 23:56:15'),
(43,39,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-29 00:06:42'),
(44,40,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,1.0000,0.0000,'2026-09-29 00:06:51'),
(45,41,3,'',1,1.0000,0.0000,NULL,120.0000,10.00,5.00,18.00,5.00,0.20,125.46,0.0000,0.0000,'2026-09-30 01:02:44');
/*!40000 ALTER TABLE `sales_order_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `sales_orders`
--

DROP TABLE IF EXISTS `sales_orders`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sales_orders` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `branch_id` int(10) unsigned DEFAULT NULL,
  `warehouse_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `quotation_id` int(10) unsigned DEFAULT NULL COMMENT 'Source quotation if converted',
  `so_number` varchar(50) NOT NULL,
  `order_date` date NOT NULL,
  `delivery_due_date` date DEFAULT NULL,
  `status` enum('draft','confirmed','partially_invoiced','fulfilled','invoiced','cancelled') NOT NULL DEFAULT 'draft',
  `subtotal` decimal(14,2) NOT NULL DEFAULT 0.00,
  `tax_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `total_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `wht_amount` decimal(14,2) NOT NULL DEFAULT 0.00,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `area_id` int(10) unsigned DEFAULT NULL,
  `route_id` int(10) unsigned DEFAULT NULL,
  `booker_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_so_number` (`company_id`,`so_number`),
  KEY `idx_so_company` (`company_id`),
  KEY `idx_so_customer` (`customer_id`),
  KEY `idx_so_quotation` (`quotation_id`),
  KEY `idx_so_company_date` (`company_id`,`order_date`),
  KEY `idx_so_company_quotation` (`company_id`,`quotation_id`),
  CONSTRAINT `fk_sales_orders_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`),
  CONSTRAINT `fk_so_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sales_orders`
--

LOCK TABLES `sales_orders` WRITE;
/*!40000 ALTER TABLE `sales_orders` DISABLE KEYS */;
INSERT INTO `sales_orders` VALUES
(1,1,1,1,1,NULL,'SO-20260916-0001','2026-09-16','2026-09-19','cancelled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-16 16:15:09','2026-09-27 05:45:40',2,2,NULL),
(2,1,1,1,1,1,'SO-20260916-0002','2026-09-16',NULL,'fulfilled',1224.00,281.52,216.00,1505.52,3.01,'',1,'2026-09-16 17:14:20','2026-12-12 06:55:37',2,2,NULL),
(3,1,1,1,NULL,NULL,'SO-20260918-0001','2026-09-18','2026-09-21','cancelled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-18 10:24:01','2026-09-18 10:44:57',NULL,NULL,NULL),
(4,1,1,1,NULL,NULL,'SO-20260918-0002','2026-09-18','2026-09-21','cancelled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-18 10:46:52','2026-09-18 11:22:25',NULL,NULL,NULL),
(5,1,1,1,NULL,6,'SO-20260918-0003','2026-09-18',NULL,'fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 11:23:05','2026-09-18 11:23:32',NULL,NULL,NULL),
(6,1,1,1,NULL,NULL,'SO-20260918-0004','2026-09-18','2026-09-21','fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 11:23:59','2026-09-18 11:24:12',NULL,NULL,NULL),
(9,1,1,1,1,NULL,'SO-20260918-0005','2026-09-18','2026-09-21','fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 17:12:18','2026-09-27 05:11:25',2,2,NULL),
(10,1,1,1,1,7,'SO-20260918-0006','2026-09-18',NULL,'fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 17:15:03','2026-09-27 05:11:25',2,2,NULL),
(11,1,1,1,1,NULL,'SO-20260918-0007','2026-09-18','2026-09-21','fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 17:21:34','2026-09-27 05:11:25',2,2,NULL),
(12,1,1,1,1,NULL,'SO-20260918-0008','2026-09-18','2026-09-21','fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 17:25:21','2026-09-27 05:11:25',2,2,NULL),
(13,1,1,1,1,NULL,'SO-20260918-0009','2026-09-18','2026-09-21','fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 17:40:25','2026-09-27 05:11:25',2,2,NULL),
(14,1,1,1,NULL,NULL,'SO-20260918-0010','2026-09-18','2026-09-21','fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 17:41:19','2026-09-18 17:41:40',NULL,NULL,NULL),
(15,1,1,1,NULL,NULL,'SO-20260918-0011','2026-09-18','2026-09-21','fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 17:46:43','2026-09-18 17:46:46',NULL,NULL,NULL),
(16,1,1,1,NULL,NULL,'SO-20260918-0012','2026-09-18','2026-09-21','fulfilled',8.50,1.96,1.50,10.46,0.02,'',1,'2026-09-18 17:52:40','2026-09-18 17:52:49',NULL,NULL,NULL),
(17,1,1,1,NULL,NULL,'SO-20260919-0001','2026-09-19','2026-09-22','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-19 12:33:34','2026-09-19 12:33:39',NULL,NULL,NULL),
(18,1,1,1,NULL,NULL,'SO-20260919-0002','2026-09-19','2026-09-22','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-19 12:42:13','2026-09-19 12:42:18',NULL,NULL,NULL),
(19,1,1,1,NULL,NULL,'SO-20260919-0003','2026-09-19','2026-09-22','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-19 17:39:10','2026-09-19 17:39:12',NULL,NULL,NULL),
(20,1,1,1,NULL,8,'SO-20260919-0004','2026-09-19',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-19 17:39:57','2026-09-19 17:39:58',NULL,NULL,NULL),
(21,1,1,1,2,9,'SO-20260924-0001','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',7,'2026-09-24 11:31:20','2026-09-27 05:11:25',1,1,NULL),
(22,1,1,1,2,10,'SO-20260924-0002','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 11:35:24','2026-09-27 05:11:25',1,1,NULL),
(23,1,1,1,2,11,'SO-20260924-0003','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 11:41:07','2026-09-27 05:11:25',1,1,NULL),
(24,1,1,1,2,12,'SO-20260924-0004','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 12:53:28','2026-09-27 05:11:25',1,1,NULL),
(25,1,1,1,2,13,'SO-20260924-0005','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 13:04:15','2026-09-27 05:11:25',1,1,NULL),
(26,1,1,1,2,14,'SO-20260924-0006','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 13:19:07','2026-09-27 05:11:25',1,1,NULL),
(27,1,1,1,2,15,'SO-20260924-0007','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 17:02:16','2026-09-27 05:11:25',1,1,NULL),
(28,1,1,1,2,17,'SO-20260924-0008','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 17:10:32','2026-09-24 17:10:35',1,2,7),
(29,1,1,1,2,19,'SO-20260924-0009','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 17:50:20','2026-09-24 17:50:21',1,2,7),
(30,1,1,1,2,16,'SO-20260924-0010','2026-09-24',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-24 17:50:31','2026-09-24 17:50:32',1,2,7),
(31,1,1,1,2,NULL,'SO-20260927-0001','2026-09-27','2026-09-30','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-27 05:00:35','2026-09-27 05:11:25',1,1,1),
(32,1,1,1,2,20,'SO-20260927-0002','2026-09-27',NULL,'fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-27 05:44:43','2026-09-27 05:44:46',1,2,7),
(33,1,1,1,1,NULL,'SO-20260927-0003','2026-09-27','2026-09-30','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-27 05:46:03','2026-09-27 05:46:13',2,2,1),
(34,1,1,1,1,NULL,'SO-20260928-0001','2026-09-28','2026-10-01','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-28 23:12:43','2026-09-28 23:12:48',2,2,1),
(35,1,1,1,1,NULL,'SO-20260928-0002','2026-09-28','2026-10-01','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-28 23:46:30','2026-09-28 23:46:32',2,2,1),
(36,1,1,1,1,NULL,'SO-20260928-0003','2026-09-28','2026-10-01','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-28 23:46:50','2026-09-28 23:46:52',2,2,1),
(37,1,1,1,NULL,NULL,'SO-20260928-0004','2026-09-28','2026-10-01','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-28 23:55:44','2026-09-28 23:55:46',NULL,NULL,1),
(38,1,1,1,1,NULL,'SO-20260928-0005','2026-09-28','2026-10-01','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-28 23:56:15','2026-09-28 23:56:19',2,2,1),
(39,1,1,1,2,NULL,'SO-20260929-0001','2026-09-29','2026-10-02','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-29 00:06:42','2026-09-29 00:06:44',2,2,1),
(40,1,1,1,1,NULL,'SO-20260929-0002','2026-09-29','2026-10-02','fulfilled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-29 00:06:51','2026-09-29 00:06:52',2,2,1),
(41,1,1,8,NULL,NULL,'SO-20260930-0001','2026-09-30','2026-10-03','cancelled',102.00,23.46,18.00,125.46,0.25,'',1,'2026-09-30 01:02:44','2026-09-30 01:14:37',NULL,NULL,1);
/*!40000 ALTER TABLE `sales_orders` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `sales_return_items`
--

DROP TABLE IF EXISTS `sales_return_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sales_return_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `sales_return_id` int(10) unsigned NOT NULL,
  `invoice_item_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `qty` decimal(14,4) NOT NULL,
  `bonus_qty` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `amount` decimal(14,4) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sales_return_id` (`sales_return_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `sales_return_items_ibfk_1` FOREIGN KEY (`sales_return_id`) REFERENCES `sales_returns` (`id`) ON DELETE CASCADE,
  CONSTRAINT `sales_return_items_ibfk_2` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sales_return_items`
--

LOCK TABLES `sales_return_items` WRITE;
/*!40000 ALTER TABLE `sales_return_items` DISABLE KEYS */;
INSERT INTO `sales_return_items` VALUES
(1,1,47,3,1.0000,0.0000,125.4600),
(2,2,47,3,1.0000,0.0000,125.4600);
/*!40000 ALTER TABLE `sales_return_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `sales_returns`
--

DROP TABLE IF EXISTS `sales_returns`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sales_returns` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `invoice_id` int(10) unsigned NOT NULL,
  `received_warehouse_id` int(10) unsigned DEFAULT NULL,
  `manifest_item_id` int(10) unsigned DEFAULT NULL,
  `return_date` date NOT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `total_amount` decimal(14,2) DEFAULT 0.00,
  `status` enum('draft','posted','reversed','cancelled') DEFAULT 'draft',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `company_id` (`company_id`),
  KEY `invoice_id` (`invoice_id`),
  KEY `manifest_item_id` (`manifest_item_id`),
  KEY `created_by` (`created_by`),
  KEY `idx_sr_company_date` (`company_id`,`return_date`),
  KEY `fk_sr_received_wh` (`received_warehouse_id`),
  CONSTRAINT `fk_sr_received_wh` FOREIGN KEY (`received_warehouse_id`) REFERENCES `warehouses` (`id`),
  CONSTRAINT `sales_returns_ibfk_1` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`),
  CONSTRAINT `sales_returns_ibfk_2` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`),
  CONSTRAINT `sales_returns_ibfk_3` FOREIGN KEY (`manifest_item_id`) REFERENCES `manifest_items` (`id`),
  CONSTRAINT `sales_returns_ibfk_4` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `sales_returns`
--

LOCK TABLES `sales_returns` WRITE;
/*!40000 ALTER TABLE `sales_returns` DISABLE KEYS */;
INSERT INTO `sales_returns` VALUES
(1,1,46,NULL,NULL,'2026-09-29',NULL,125.46,'posted',1,'2026-09-29 05:31:57'),
(2,1,46,NULL,NULL,'2026-09-29',NULL,125.46,'reversed',1,'2026-09-29 05:37:03');
/*!40000 ALTER TABLE `sales_returns` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `settings`
--

DROP TABLE IF EXISTS `settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `settings` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned DEFAULT NULL COMMENT 'NULL = global setting',
  `key` varchar(100) NOT NULL,
  `value` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_settings_company_key` (`company_id`,`key`),
  CONSTRAINT `fk_settings_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Key/value settings store (global and per-company)';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `settings`
--

LOCK TABLES `settings` WRITE;
/*!40000 ALTER TABLE `settings` DISABLE KEYS */;
INSERT INTO `settings` VALUES
(1,1,'fiscal_year_start','01-07','2026-09-10 12:23:15','2026-09-10 12:23:15'),
(2,1,'invoice_terms','Payment due within 30 days.','2026-09-10 12:23:15','2026-09-10 12:23:15');
/*!40000 ALTER TABLE `settings` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `signup_attempts`
--

DROP TABLE IF EXISTS `signup_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `signup_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ip_address` varchar(45) NOT NULL,
  `email` varchar(190) DEFAULT NULL,
  `succeeded` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_signup_ip_time` (`ip_address`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `signup_attempts`
--

LOCK TABLES `signup_attempts` WRITE;
/*!40000 ALTER TABLE `signup_attempts` DISABLE KEYS */;
INSERT INTO `signup_attempts` VALUES
(1,'::1','moiz@gmail.com',1,'2026-12-14 17:36:28');
/*!40000 ALTER TABLE `signup_attempts` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `stock_adjustment_items`
--

DROP TABLE IF EXISTS `stock_adjustment_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_adjustment_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `adjustment_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `qty_in` decimal(14,4) DEFAULT 0.0000,
  `qty_out` decimal(14,4) DEFAULT 0.0000,
  PRIMARY KEY (`id`),
  KEY `adjustment_id` (`adjustment_id`),
  KEY `product_id` (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_adjustment_items`
--

LOCK TABLES `stock_adjustment_items` WRITE;
/*!40000 ALTER TABLE `stock_adjustment_items` DISABLE KEYS */;
INSERT INTO `stock_adjustment_items` VALUES
(1,1,10,10.0000,0.0000),
(2,2,10,10.0000,0.0000);
/*!40000 ALTER TABLE `stock_adjustment_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `stock_adjustments`
--

DROP TABLE IF EXISTS `stock_adjustments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_adjustments` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `adjustment_date` date NOT NULL,
  `reason_code` enum('damage','expiry','shrinkage','count_variance','other') NOT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('draft','posted') DEFAULT 'draft',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `company_id` (`company_id`),
  KEY `warehouse_id` (`warehouse_id`),
  CONSTRAINT `fk_stock_adjustments_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_adjustments`
--

LOCK TABLES `stock_adjustments` WRITE;
/*!40000 ALTER TABLE `stock_adjustments` DISABLE KEYS */;
INSERT INTO `stock_adjustments` VALUES
(1,1,1,'2026-11-19','count_variance','Auto-generated from Cycle Count CC-000001','posted',1,'2026-11-19 17:50:50'),
(2,1,1,'2026-11-19','other',NULL,'posted',1,'2026-11-19 17:51:00');
/*!40000 ALTER TABLE `stock_adjustments` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `stock_ledger`
--

DROP TABLE IF EXISTS `stock_ledger`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_ledger` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `type` enum('purchase_in','sale_out','adjustment_in','adjustment_out','transfer_in','transfer_out','return_in','return_out','opening') NOT NULL,
  `qty_in` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `qty_out` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `balance_after` decimal(14,4) NOT NULL DEFAULT 0.0000 COMMENT 'Snapshot of qty_on_hand after this entry',
  `unit_cost` decimal(18,8) DEFAULT NULL,
  `ref_type` varchar(60) DEFAULT NULL COMMENT 'e.g. invoice, purchase_order',
  `ref_id` int(10) unsigned DEFAULT NULL COMMENT 'ID of the reference document',
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL COMMENT 'users.id',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `movement_date` date DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sl_product_warehouse` (`product_id`,`warehouse_id`),
  KEY `idx_sl_ref` (`ref_type`,`ref_id`),
  KEY `idx_sl_created_at` (`created_at`),
  KEY `fk_ledger_company` (`company_id`),
  KEY `fk_ledger_warehouse` (`warehouse_id`),
  KEY `idx_sl_company_movement_date` (`company_id`,`movement_date`),
  KEY `idx_sl_company_product` (`company_id`,`product_id`),
  KEY `idx_sl_company_prod_wh_date` (`company_id`,`product_id`,`warehouse_id`,`movement_date`),
  CONSTRAINT `fk_ledger_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ledger_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_ledger_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=107 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Append-only stock movement ledger';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_ledger`
--

LOCK TABLES `stock_ledger` WRITE;
/*!40000 ALTER TABLE `stock_ledger` DISABLE KEYS */;
INSERT INTO `stock_ledger` VALUES
(1,1,3,1,'opening',50.0000,0.0000,50.0000,50.00000000,'manual',NULL,NULL,1,'2026-09-11 11:59:34','2026-09-11'),
(2,1,3,1,'sale_out',0.0000,28.0000,22.0000,50.00000000,'invoice',1,NULL,1,'2026-09-11 12:56:26','2026-09-11'),
(3,1,3,1,'purchase_in',1.0000,0.0000,23.0000,8.33000000,'quick_purchase',1,NULL,1,'2026-09-11 15:45:59','2026-09-11'),
(4,1,3,1,'purchase_in',1.0000,0.0000,24.0000,50.00000000,'purchase_order',1,NULL,1,'2026-09-15 17:22:41','2026-09-15'),
(5,1,3,1,'purchase_in',1.0000,0.0000,25.0000,50.00000000,'purchase_order',2,NULL,1,'2026-09-15 17:28:02','2026-09-15'),
(6,1,3,1,'sale_out',0.0000,13.0000,12.0000,50.00000000,'invoice',3,'Invoice #INV-20260916-046',1,'2026-09-16 17:53:39','2026-09-16'),
(7,1,3,1,'sale_out',0.0000,1.0000,11.0000,50.00000000,'invoice',4,'Invoice #INV-20260918-913',1,'2026-09-18 10:27:26','2026-09-18'),
(8,1,3,1,'sale_out',0.0000,1.0000,10.0000,50.00000000,'invoice',5,'Invoice #INV-20260918-264',1,'2026-09-18 11:23:32','2026-09-18'),
(9,1,3,1,'sale_out',0.0000,1.0000,9.0000,50.00000000,'invoice',6,'Invoice #INV-20260918-489',1,'2026-09-18 11:24:11','2026-09-18'),
(17,1,3,1,'sale_out',0.0000,1.0000,839.0000,50.00000000,'invoice',10,'Invoice #INV-20260918-472',1,'2026-09-18 17:12:21','2026-09-18'),
(18,1,3,1,'sale_out',0.0000,1.0000,838.0000,50.00000000,'invoice',11,'Invoice #INV-20260918-513',1,'2026-09-18 17:15:14','2026-09-18'),
(19,1,3,1,'sale_out',0.0000,1.0000,837.0000,50.00000000,'invoice',12,'Invoice #INV-20260918-606',1,'2026-09-18 17:21:36','2026-09-18'),
(20,1,3,1,'sale_out',0.0000,1.0000,836.0000,50.00000000,'invoice',13,'Invoice #INV-20260918-073',1,'2026-09-18 17:25:23','2026-09-18'),
(21,1,3,1,'sale_out',0.0000,1.0000,835.0000,50.00000000,'invoice',14,'Invoice #INV-20260918-732',1,'2026-09-18 17:40:28','2026-09-18'),
(22,1,3,1,'sale_out',0.0000,1.0000,834.0000,50.00000000,'invoice',15,'Invoice #INV-20260918-479',1,'2026-09-18 17:41:40','2026-09-18'),
(23,1,3,1,'sale_out',0.0000,1.0000,833.0000,50.00000000,'invoice',16,'Invoice #INV-20260918-863',1,'2026-09-18 17:46:46','2026-09-18'),
(24,1,3,1,'sale_out',0.0000,1.0000,832.0000,50.00000000,'invoice',17,'Invoice #INV-20260918-242',1,'2026-09-18 17:52:49','2026-09-18'),
(25,1,3,1,'sale_out',0.0000,13.0000,487.0000,50.00000000,'invoice',19,'Invoice #INV-20260919-440',1,'2026-09-19 12:33:39','2026-09-19'),
(26,1,3,1,'sale_out',0.0000,13.0000,474.0000,50.00000000,'invoice',20,'Invoice #INV-20260919-707',1,'2026-09-19 12:42:18','2026-09-19'),
(27,1,3,1,'sale_out',0.0000,1.0000,499.0000,50.00000000,'invoice',22,NULL,1,'2026-09-19 14:48:53','2026-09-19'),
(28,1,3,1,'return_in',1.0000,0.0000,500.0000,50.00000000,'invoice',22,'Invoice Void Reversal',1,'2026-09-19 14:48:53','2026-09-19'),
(29,1,3,1,'sale_out',0.0000,1.0000,499.0000,50.00000000,'invoice',23,'Invoice #INV-20260919-185',1,'2026-09-19 17:39:12','2026-09-19'),
(30,1,3,1,'sale_out',0.0000,1.0000,498.0000,50.00000000,'invoice',24,'Invoice #INV-20260919-602',1,'2026-09-19 17:39:58','2026-09-19'),
(31,1,3,1,'purchase_in',1.0000,0.0000,499.0000,50.00000000,'purchase_order',3,NULL,1,'2026-09-21 17:21:31','2026-09-21'),
(32,1,3,1,'purchase_in',2.0000,0.0000,501.0000,50.00000000,'purchase_order',4,NULL,1,'2026-09-21 17:39:51','2026-09-21'),
(33,1,3,1,'sale_out',0.0000,1.0000,500.0000,50.00000000,'invoice',25,'Invoice #INV-20260924-094',7,'2026-09-24 11:31:32','2026-09-24'),
(34,1,3,1,'sale_out',0.0000,1.0000,499.0000,50.00000000,'invoice',26,'Invoice #INV-20260924-710',1,'2026-09-24 11:35:25','2026-09-24'),
(35,1,3,1,'sale_out',0.0000,1.0000,498.0000,50.00000000,'invoice',27,'Invoice #INV-20260924-603',1,'2026-09-24 11:41:09','2026-09-24'),
(36,1,3,1,'sale_out',0.0000,1.0000,497.0000,50.00000000,'invoice',28,'Invoice #INV-20260924-484',1,'2026-09-24 12:53:29','2026-09-24'),
(37,1,3,1,'sale_out',0.0000,1.0000,496.0000,50.00000000,'invoice',29,'Invoice #INV-20260924-947',1,'2026-09-24 13:04:16','2026-09-24'),
(38,1,3,1,'sale_out',0.0000,1.0000,495.0000,50.00000000,'invoice',30,'Invoice #INV-20260924-010',1,'2026-09-24 13:19:10','2026-09-24'),
(39,1,3,1,'sale_out',0.0000,1.0000,494.0000,50.00000000,'invoice',31,'Invoice #INV-20260924-149',1,'2026-09-24 17:02:25','2026-09-24'),
(40,1,3,1,'sale_out',0.0000,1.0000,493.0000,50.00000000,'invoice',32,'Invoice #INV-20260924-041',1,'2026-09-24 17:10:35','2026-09-24'),
(41,1,3,1,'sale_out',0.0000,1.0000,492.0000,50.00000000,'invoice',33,'Invoice #INV-20260924-416',1,'2026-09-24 17:50:21','2026-09-24'),
(42,1,3,1,'sale_out',0.0000,1.0000,491.0000,50.00000000,'invoice',34,'Invoice #INV-20260924-061',1,'2026-09-24 17:50:32','2026-09-24'),
(45,1,3,1,'sale_out',0.0000,1.0000,490.0000,50.00000000,'invoice',37,'Invoice #INV-00003',1,'2026-09-27 05:04:55','2026-09-27'),
(46,1,3,1,'sale_out',0.0000,1.0000,489.0000,50.00000000,'invoice',38,'Invoice #INV-00004',1,'2026-09-27 05:44:46','2026-09-27'),
(47,1,3,1,'sale_out',0.0000,1.0000,488.0000,50.00000000,'invoice',39,'Invoice #INV-00005',1,'2026-09-27 05:46:13','2026-09-27'),
(48,1,3,1,'sale_out',0.0000,1.0000,487.0000,50.00000000,'invoice',40,'Invoice #INV-00006',1,'2026-09-28 23:12:47','2026-09-28'),
(49,1,3,1,'sale_out',0.0000,1.0000,486.0000,50.00000000,'invoice',41,'Invoice #INV-00007',1,'2026-09-28 23:46:32','2026-09-28'),
(50,1,3,1,'sale_out',0.0000,1.0000,485.0000,50.00000000,'invoice',42,'Invoice #INV-00008',1,'2026-09-28 23:46:52','2026-09-28'),
(51,1,3,1,'sale_out',0.0000,1.0000,484.0000,50.00000000,'invoice',43,'Invoice #INV-00009',1,'2026-09-28 23:55:46','2026-09-28'),
(52,1,3,1,'sale_out',0.0000,1.0000,483.0000,50.00000000,'invoice',44,'Invoice #INV-00010',1,'2026-09-28 23:56:19','2026-09-28'),
(53,1,3,1,'sale_out',0.0000,1.0000,482.0000,50.00000000,'invoice',45,'Invoice #INV-00011',1,'2026-09-29 00:06:44','2026-09-29'),
(54,1,3,1,'sale_out',0.0000,1.0000,481.0000,50.00000000,'invoice',46,'Invoice #INV-00012',1,'2026-09-29 00:06:52','2026-09-29'),
(55,1,3,1,'return_in',1.0000,0.0000,482.0000,50.00000000,'sales_return',1,NULL,NULL,'2026-09-29 05:32:04','2026-09-29'),
(56,1,3,1,'return_in',1.0000,0.0000,483.0000,50.00000000,'sales_return',2,NULL,NULL,'2026-09-29 05:37:06','2026-09-29'),
(57,1,9,1,'opening',120.0000,0.0000,120.0000,100.00000000,'manual',NULL,NULL,1,'2026-09-30 23:43:51','2026-09-30'),
(58,1,3,1,'sale_out',0.0000,1.0000,482.0000,50.00000000,'invoice',47,NULL,1,'2026-10-01 15:30:27','2026-10-01'),
(59,1,9,1,'sale_out',0.0000,1.0000,119.0000,100.00000000,'invoice',48,NULL,1,'2026-10-01 15:36:23','2026-10-01'),
(60,1,9,1,'sale_out',0.0000,1.0000,118.0000,100.00000000,'invoice',49,NULL,1,'2026-10-01 15:39:07','2026-10-01'),
(61,1,3,1,'purchase_in',1.0000,0.0000,483.0000,50.00000000,'quick_purchase',2,NULL,1,'2026-10-01 15:43:24','2026-10-01'),
(62,1,3,1,'purchase_in',1.0000,0.0000,484.0000,50.00000000,'quick_purchase',3,NULL,1,'2026-10-01 15:43:58','2026-10-01'),
(63,1,3,1,'purchase_in',1.0000,0.0000,485.0000,50.00000000,'quick_purchase',4,NULL,1,'2026-10-01 15:45:06','2026-10-01'),
(64,1,3,1,'purchase_in',1.0000,0.0000,486.0000,50.00000000,'quick_purchase',5,NULL,1,'2026-10-01 15:45:31','2026-10-01'),
(65,1,3,1,'purchase_in',1.0000,0.0000,487.0000,50.00000000,'quick_purchase',6,NULL,1,'2026-10-01 15:46:26','2026-10-01'),
(66,1,3,1,'purchase_in',1.0000,0.0000,488.0000,50.00000000,'quick_purchase',7,NULL,1,'2026-10-01 15:48:09','2026-10-01'),
(71,1,3,1,'purchase_in',1.0000,0.0000,489.0000,50.00000000,'quick_purchase',12,NULL,1,'2026-10-01 16:08:28','2026-10-01'),
(72,1,3,1,'sale_out',0.0000,1.0000,488.0000,50.00000000,'invoice',50,NULL,1,'2026-10-01 16:09:41','2026-10-01'),
(73,1,3,1,'purchase_in',1.0000,0.0000,489.0000,50.00000000,'quick_purchase',13,NULL,1,'2026-10-01 16:10:02','2026-10-01'),
(74,1,3,1,'sale_out',0.0000,1.0000,488.0000,50.00000000,'invoice',51,NULL,1,'2026-10-01 16:49:20','2026-10-01'),
(75,1,3,1,'purchase_in',1.0000,0.0000,489.0000,50.00000000,'quick_purchase',14,NULL,1,'2026-10-01 16:49:34','2026-10-01'),
(76,1,3,1,'sale_out',0.0000,1.0000,488.0000,50.00000000,'invoice',52,NULL,1,'2026-10-01 16:57:14','2026-10-01'),
(77,1,3,1,'purchase_in',1.0000,0.0000,489.0000,50.00000000,'quick_purchase',15,NULL,1,'2026-10-01 16:57:52','2026-10-01'),
(78,1,3,1,'sale_out',0.0000,1.0000,488.0000,50.00000000,'invoice',53,NULL,1,'2026-10-01 11:59:38','2026-10-01'),
(79,1,3,1,'purchase_in',1.0000,0.0000,489.0000,50.00000000,'quick_purchase',16,NULL,1,'2026-10-01 12:00:02','2026-10-01'),
(80,1,3,1,'purchase_in',1.0000,0.0000,490.0000,50.00000000,'quick_purchase',17,NULL,1,'2026-10-01 12:00:23','2026-10-01'),
(81,1,3,1,'return_out',0.0000,1.0000,489.0000,50.00000000,'purchase_return',1,NULL,NULL,'2026-10-07 15:50:18','2026-10-07'),
(82,1,3,1,'return_out',0.0000,1.0000,488.0000,50.00000000,'purchase_return',2,NULL,NULL,'2026-10-07 15:50:48','2026-10-07'),
(83,1,3,1,'return_out',0.0000,1.0000,487.0000,50.00000000,'purchase_return',3,NULL,NULL,'2026-10-07 16:02:41','2026-10-07'),
(84,1,3,1,'return_out',0.0000,1.0000,486.0000,50.00000000,'purchase_return',4,NULL,NULL,'2026-10-07 16:03:18','2026-10-07'),
(85,1,3,1,'return_out',0.0000,1.0000,485.0000,50.00000000,'purchase_return',5,NULL,NULL,'2026-10-07 16:46:12','2026-10-07'),
(86,1,3,1,'opening',50.0000,0.0000,10.0000,50.00000000,'manual',NULL,NULL,1,'2026-11-18 10:56:23','2026-11-18'),
(87,1,3,1,'sale_out',0.0000,1.0000,9.0000,50.00000000,'invoice',54,NULL,1,'2026-11-18 11:27:44','2026-11-18'),
(88,1,3,1,'sale_out',0.0000,1.0000,8.0000,50.00000000,'invoice',55,NULL,1,'2026-11-18 11:28:10','2026-11-18'),
(89,1,3,1,'sale_out',0.0000,1.0000,7.0000,50.00000000,'invoice',58,NULL,1,'2026-11-19 11:38:13','2026-11-19'),
(90,1,10,1,'adjustment_in',10.0000,0.0000,10.0000,20.00000000,'cycle_count',1,'Cycle count variance (overage) — CC-000001',1,'2026-11-19 17:50:50','2026-11-19'),
(91,1,10,1,'adjustment_in',10.0000,0.0000,20.0000,20.00000000,'adjustment',2,'Stock adjustment ADJ-000002 (other)',1,'2026-11-19 17:51:29','2026-11-19'),
(92,1,10,1,'purchase_in',1.0000,0.0000,21.0000,20.00000000,'purchase_order',5,NULL,1,'2026-11-19 17:52:13','2026-11-19'),
(93,1,3,1,'sale_out',0.0000,1.0000,6.0000,44.04710000,'invoice',59,NULL,1,'2026-11-19 17:54:43','2026-11-19'),
(94,1,3,1,'sale_out',0.0000,1.0000,5.0000,44.04710000,'invoice',60,NULL,1,'2026-11-19 17:56:35','2026-11-19'),
(95,1,10,1,'sale_out',0.0000,1.0000,20.0000,20.00000000,'invoice',60,NULL,1,'2026-11-19 17:56:35','2026-11-19'),
(96,1,10,1,'sale_out',0.0000,1.0000,19.0000,20.00000000,'invoice',61,NULL,1,'2026-11-19 17:57:24','2026-11-19'),
(97,1,3,1,'sale_out',0.0000,1.0000,4.0000,44.04710000,'invoice',61,NULL,1,'2026-11-19 17:57:24','2026-11-19'),
(98,1,3,1,'adjustment_out',0.0000,1.0000,3.0000,50.00000000,'sales_return_reversal',2,'Duplicate return SR-000002 reversed (v13)',NULL,'2026-12-12 06:55:37','2026-12-12'),
(99,1,3,1,'sale_out',0.0000,1.0000,2.0000,42.06290000,'invoice',62,NULL,1,'2026-12-14 17:46:02','2026-12-14'),
(100,1,3,1,'sale_out',0.0000,1.0000,1.0000,42.06290000,'invoice',63,NULL,1,'2026-12-14 17:46:31','2026-12-14'),
(101,1,3,1,'sale_out',0.0000,1.0000,0.0000,42.06290000,'invoice',64,NULL,1,'2026-12-14 17:47:15','2026-12-14'),
(102,1,10,1,'sale_out',0.0000,1.0000,18.0000,20.00000000,'invoice',65,NULL,1,'2026-12-15 10:34:19','2026-12-15'),
(103,1,10,1,'return_in',1.0000,0.0000,19.0000,20.00000000,'invoice',65,'Invoice Void Reversal',1,'2026-12-15 11:13:44','2026-12-15'),
(104,1,10,1,'sale_out',0.0000,1.0000,18.0000,20.00000000,'invoice',66,NULL,1,'2026-12-15 11:13:44','2026-12-15'),
(105,1,3,1,'purchase_in',10.0000,0.0000,10.0000,50.00000000,'quick_purchase',18,NULL,1,'2026-12-15 17:43:46','2026-12-15'),
(106,1,3,1,'purchase_in',50.0000,0.0000,60.0000,50.00000000,'quick_purchase',19,NULL,1,'2026-12-15 17:44:10','2026-12-15');
/*!40000 ALTER TABLE `stock_ledger` ENABLE KEYS */;
UNLOCK TABLES;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_sl_no_update` BEFORE UPDATE ON `stock_ledger` FOR EACH ROW BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The stock ledger is immutable — post a correcting movement instead.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_general_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_sl_no_delete` BEFORE DELETE ON `stock_ledger` FOR EACH ROW BEGIN
  IF COALESCE(@mdms_allow_system_op, 0) <> 1 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Stock ledger rows cannot be deleted — post a correcting movement instead.';
  END IF;
END */;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;

--
-- Table structure for table `stock_levels`
--

DROP TABLE IF EXISTS `stock_levels`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_levels` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `qty_on_hand` decimal(14,4) NOT NULL DEFAULT 0.0000,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `bin_location` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stock_product_warehouse` (`product_id`,`warehouse_id`),
  KEY `fk_sl_company` (`company_id`),
  KEY `fk_sl_warehouse` (`warehouse_id`),
  KEY `idx_sl_company_prod_wh` (`company_id`,`product_id`,`warehouse_id`),
  CONSTRAINT `fk_sl_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sl_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sl_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `warehouses` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Running stock balance per product per warehouse';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_levels`
--

LOCK TABLES `stock_levels` WRITE;
/*!40000 ALTER TABLE `stock_levels` DISABLE KEYS */;
INSERT INTO `stock_levels` VALUES
(1,1,3,1,60.0000,'2026-12-15 17:44:10',NULL),
(3,1,8,1,0.0000,'2026-11-17 12:41:48',NULL),
(9,1,9,1,118.0000,'2026-10-01 15:39:07',NULL),
(10,1,10,1,18.0000,'2026-12-15 11:13:44',NULL);
/*!40000 ALTER TABLE `stock_levels` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `stock_transfer_items`
--

DROP TABLE IF EXISTS `stock_transfer_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_transfer_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `transfer_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `qty` decimal(14,4) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `transfer_id` (`transfer_id`),
  KEY `product_id` (`product_id`),
  CONSTRAINT `fk_sti_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `fk_sti_transfer` FOREIGN KEY (`transfer_id`) REFERENCES `stock_transfers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_transfer_items`
--

LOCK TABLES `stock_transfer_items` WRITE;
/*!40000 ALTER TABLE `stock_transfer_items` DISABLE KEYS */;
/*!40000 ALTER TABLE `stock_transfer_items` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `stock_transfers`
--

DROP TABLE IF EXISTS `stock_transfers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `stock_transfers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `from_warehouse_id` int(10) unsigned NOT NULL,
  `to_warehouse_id` int(10) unsigned NOT NULL,
  `transfer_date` date NOT NULL,
  `notes` text DEFAULT NULL,
  `status` enum('draft','completed') DEFAULT 'draft',
  `created_by` int(10) unsigned NOT NULL,
  `completed_by` int(10) unsigned DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `company_id` (`company_id`),
  KEY `from_warehouse_id` (`from_warehouse_id`),
  KEY `to_warehouse_id` (`to_warehouse_id`),
  CONSTRAINT `fk_stock_transfers_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `stock_transfers`
--

LOCK TABLES `stock_transfers` WRITE;
/*!40000 ALTER TABLE `stock_transfers` DISABLE KEYS */;
/*!40000 ALTER TABLE `stock_transfers` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `super_admins`
--

DROP TABLE IF EXISTS `super_admins`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `super_admins` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `email` varchar(180) NOT NULL,
  `password_plain` varchar(255) NOT NULL COMMENT 'Plain text password',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_super_admins_email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Platform super-admins — no tenant scope, full system access';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `super_admins`
--

LOCK TABLES `super_admins` WRITE;
/*!40000 ALTER TABLE `super_admins` DISABLE KEYS */;
INSERT INTO `super_admins` VALUES
(1,'Abdul Moeiz','moeiz@mdms.io','Admin@MDMS2026',1,'2026-12-16 17:23:35','2026-09-10 15:06:19','2026-12-16 17:23:35');
/*!40000 ALTER TABLE `super_admins` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `suppliers`
--

DROP TABLE IF EXISTS `suppliers`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `suppliers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(200) NOT NULL,
  `email` varchar(180) DEFAULT NULL,
  `phone` varchar(30) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `area_id` int(10) unsigned DEFAULT NULL,
  `route_id` int(10) unsigned DEFAULT NULL,
  `opening_balance` decimal(14,2) NOT NULL DEFAULT 0.00,
  `balance` decimal(14,2) NOT NULL DEFAULT 0.00 COMMENT 'Positive = we owe them',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_suppliers_company` (`company_id`),
  KEY `fk_supp_area` (`area_id`),
  KEY `fk_supp_route` (`route_id`),
  CONSTRAINT `fk_supp_area` FOREIGN KEY (`area_id`) REFERENCES `areas` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_supp_route` FOREIGN KEY (`route_id`) REFERENCES `routes` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_suppliers_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Supplier party records per company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `suppliers`
--

LOCK TABLES `suppliers` WRITE;
/*!40000 ALTER TABLE `suppliers` DISABLE KEYS */;
INSERT INTO `suppliers` VALUES
(1,1,'abc','abc@gmail.com','123456789',NULL,NULL,NULL,0.00,228.59,1,'2026-09-12 11:13:44','2026-12-15 17:44:10');
/*!40000 ALTER TABLE `suppliers` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `tax_profiles`
--

DROP TABLE IF EXISTS `tax_profiles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tax_profiles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL COMMENT 'e.g. Standard GST 17%',
  `gst_percent` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'General Sales Tax %',
  `further_tax_percent` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Further Tax % (applied on top of GST)',
  `wht_percent` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Withholding Tax %',
  `side` enum('purchase','sale') NOT NULL DEFAULT 'sale' COMMENT 'Whether this profile applies on purchase or sale side',
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_tax_profiles_company` (`company_id`),
  CONSTRAINT `fk_tax_profiles_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Tax profiles / GST slabs per company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `tax_profiles`
--

LOCK TABLES `tax_profiles` WRITE;
/*!40000 ALTER TABLE `tax_profiles` DISABLE KEYS */;
INSERT INTO `tax_profiles` VALUES
(1,1,'standard',18.00,5.00,0.20,'sale',0,1,'2026-09-11 10:36:17'),
(2,1,'st.p',18.00,3.00,0.20,'purchase',0,1,'2026-09-11 11:35:36');
/*!40000 ALTER TABLE `tax_profiles` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `units_of_measure`
--

DROP TABLE IF EXISTS `units_of_measure`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `units_of_measure` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(80) NOT NULL COMMENT 'e.g. Piece, Kilogram, Litre',
  `abbreviation` varchar(20) NOT NULL COMMENT 'e.g. Pcs, Kg, L',
  `is_base` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = base UOM for conversions',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_uom_name_company` (`company_id`,`name`),
  CONSTRAINT `fk_uom_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Units of measure per company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `units_of_measure`
--

LOCK TABLES `units_of_measure` WRITE;
/*!40000 ALTER TABLE `units_of_measure` DISABLE KEYS */;
INSERT INTO `units_of_measure` VALUES
(1,1,'Piece','Pcs',1,1,'2026-09-10 12:23:15'),
(4,1,'Box','Box',0,1,'2026-09-11 10:36:59'),
(11,12,'Piece','Pcs',1,1,'2026-12-14 17:36:28'),
(12,12,'Box','Box',0,1,'2026-12-14 17:43:17');
/*!40000 ALTER TABLE `units_of_measure` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `user_roles`
--

DROP TABLE IF EXISTS `user_roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_roles` (
  `user_id` int(10) unsigned NOT NULL,
  `role_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`user_id`,`role_id`),
  KEY `fk_ur_role` (`role_id`),
  CONSTRAINT `fk_ur_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ur_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Many-to-many pivot: users to roles';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `user_roles`
--

LOCK TABLES `user_roles` WRITE;
/*!40000 ALTER TABLE `user_roles` DISABLE KEYS */;
INSERT INTO `user_roles` VALUES
(1,1),
(2,4),
(7,7),
(12,13);
/*!40000 ALTER TABLE `user_roles` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `users`
--

DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `email` varchar(180) NOT NULL,
  `password_plain` varchar(255) NOT NULL COMMENT 'Plain text password',
  `is_owner` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = company owner/super-admin',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email_company` (`company_id`,`email`),
  CONSTRAINT `fk_users_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Application users scoped to a company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `users`
--

LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` VALUES
(1,1,'Demo Owner','admin@demotradersltd.com','Demo@1234',1,1,'2026-12-16 16:28:00','2026-09-10 12:23:15','2026-12-16 16:28:00'),
(2,1,'Staff User','staff@demo','staff123',0,1,'2026-09-21 12:33:53','2026-09-10 12:32:37','2026-09-21 12:33:53'),
(7,1,'Test Booker','booker@test.com','admin123',0,1,'2026-11-19 11:30:27','2026-09-23 17:38:21','2026-11-19 11:30:27'),
(12,12,'Abdul Moeiz','moiz@gmail.com','admin123',1,1,'2026-12-14 17:52:51','2026-12-14 17:36:28','2026-12-14 17:52:51');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `vehicle_expenses`
--

DROP TABLE IF EXISTS `vehicle_expenses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `vehicle_expenses` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `vehicle_id` int(10) unsigned NOT NULL,
  `expense_type` varchar(100) NOT NULL,
  `amount` decimal(14,2) NOT NULL,
  `expense_date` date NOT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_vexp_company` (`company_id`,`expense_date`),
  CONSTRAINT `fk_vehicle_expenses_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `vehicle_expenses`
--

LOCK TABLES `vehicle_expenses` WRITE;
/*!40000 ALTER TABLE `vehicle_expenses` DISABLE KEYS */;
INSERT INTO `vehicle_expenses` VALUES
(1,1,1,'Fuel',10.00,'2026-09-30','',1,'2026-09-29 23:21:17'),
(2,1,1,'Fuel',10.00,'2026-09-30','',1,'2026-09-30 00:05:51');
/*!40000 ALTER TABLE `vehicle_expenses` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `vehicles`
--

DROP TABLE IF EXISTS `vehicles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `vehicles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `registration_no` varchar(100) NOT NULL,
  `type` varchar(100) DEFAULT NULL,
  `warehouse_id` int(10) unsigned DEFAULT NULL,
  `capacity_kg` decimal(10,2) DEFAULT NULL,
  `active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `company_id` (`company_id`),
  CONSTRAINT `vehicles_ibfk_1` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `vehicles`
--

LOCK TABLES `vehicles` WRITE;
/*!40000 ALTER TABLE `vehicles` DISABLE KEYS */;
INSERT INTO `vehicles` VALUES
(1,1,'123','test van',NULL,NULL,1,'2026-09-25 07:25:08');
/*!40000 ALTER TABLE `vehicles` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Table structure for table `warehouses`
--

DROP TABLE IF EXISTS `warehouses`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `warehouses` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `branch_id` int(10) unsigned DEFAULT NULL,
  `name` varchar(150) NOT NULL,
  `address` text DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_warehouses_company` (`company_id`),
  KEY `fk_warehouses_branch` (`branch_id`),
  CONSTRAINT `fk_warehouses_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_warehouses_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Warehouses / storage locations per company';
/*!40101 SET character_set_client = @saved_cs_client */;

--
-- Dumping data for table `warehouses`
--

LOCK TABLES `warehouses` WRITE;
/*!40000 ALTER TABLE `warehouses` DISABLE KEYS */;
INSERT INTO `warehouses` VALUES
(1,1,1,'Main Warehouse',NULL,1,1,'2026-09-10 12:23:15'),
(8,1,NULL,'North Distribution Hub',NULL,0,1,'2026-09-29 22:56:38'),
(15,12,10,'Main Warehouse',NULL,1,1,'2026-12-14 17:36:28');
/*!40000 ALTER TABLE `warehouses` ENABLE KEYS */;
UNLOCK TABLES;

--
-- Dumping events for database 'mdms_db'
--

--
-- Dumping routines for database 'mdms_db'
--
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

-- Dump completed on 2026-12-18  3:09:17
