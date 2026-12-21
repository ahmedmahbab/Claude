-- Al Nour Elite - CAISSE
-- Minimal database bootstrap for `alnoure1_db_ane`
-- Generated: 2026-02-10

SET NAMES utf8mb4;

CREATE DATABASE IF NOT EXISTS `alnoure1_db_ane`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_general_ci;

USE `alnoure1_db_ane`;

CREATE TABLE IF NOT EXISTS `users` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `password` VARCHAR(255) NOT NULL,
  `full_name` VARCHAR(255) NOT NULL,
  `role` ENUM('admin','user') NOT NULL DEFAULT 'user',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `operations` (
  `رقم العملية` VARCHAR(50) NOT NULL,
  `التاريخ` DATE DEFAULT NULL,
  `إسم الزبون` VARCHAR(255) DEFAULT NULL,
  `المبلغ` DECIMAL(15,2) DEFAULT NULL,
  `الصندوق` VARCHAR(50) DEFAULT NULL,
  `الخدمة` VARCHAR(100) DEFAULT NULL,
  `تفصيل` TEXT DEFAULT NULL,
  `حالة الدفع` VARCHAR(50) DEFAULT NULL,
  `العملية` VARCHAR(50) DEFAULT NULL,
  `المحرر` VARCHAR(50) DEFAULT NULL,
  `project_id` VARCHAR(255) DEFAULT NULL,
  `supplier_name` VARCHAR(255) DEFAULT NULL,
  `supplier_cost` DECIMAL(10,2) DEFAULT 0.00,
  PRIMARY KEY (`رقم العملية`),
  KEY `idx_date` (`التاريخ`),
  KEY `project_id_index` (`project_id`),
  KEY `idx_editor` (`المحرر`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `prices` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `service` VARCHAR(100) NOT NULL,
  `package_name` VARCHAR(255) NOT NULL,
  `price` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `description` TEXT DEFAULT NULL,
  `sort_order` INT NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_service` (`service`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Edit requests from sales staff and advance-deposit refund requests, both approved by an admin
CREATE TABLE IF NOT EXISTS `change_requests` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `request_type` VARCHAR(30) NOT NULL,
  `operation_id` VARCHAR(50) DEFAULT NULL,
  `deposit_code` VARCHAR(255) DEFAULT NULL,
  `amount` DECIMAL(15,2) DEFAULT NULL,
  `payload` TEXT DEFAULT NULL,
  `original` TEXT DEFAULT NULL,
  `requested_by_id` INT NOT NULL,
  `requested_by` VARCHAR(50) NOT NULL,
  `requested_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `reviewed_by` VARCHAR(50) DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `review_note` TEXT DEFAULT NULL,
  `result_operation_id` VARCHAR(50) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_deposit_code` (`deposit_code`),
  KEY `idx_operation_id` (`operation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Seed admin account (password will be auto-hashed on first successful login by api.php)
INSERT INTO `users` (`username`, `password`, `full_name`, `role`, `is_active`)
VALUES ('admin', 'admin123', 'Administrator', 'admin', 1)
ON DUPLICATE KEY UPDATE
  `full_name` = VALUES(`full_name`),
  `role` = VALUES(`role`),
  `is_active` = VALUES(`is_active`);

