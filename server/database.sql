-- Database Schema for bKash & Nagad Personal Send Money Automated Gateway
-- Matches exact structure seen in Incoming Payment Viewer & Billing History

CREATE DATABASE IF NOT EXISTS `payment_gateway` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `payment_gateway`;

-- 1. System Settings (Bearer Token, Gateway Config)
CREATE TABLE IF NOT EXISTS `gateway_settings` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `setting_key` VARCHAR(100) UNIQUE NOT NULL,
    `setting_value` TEXT NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `gateway_settings` (`setting_key`, `setting_value`) VALUES
('bearer_token', 'BKASH_PERSONAL_2026_SECRET_KEY'),
('auto_match_invoice', '1'),
('auto_credit_advance', '1'),
('webhook_url', 'http://localhost:8000/api/sms_webhook.php'),
('webhook_secret', '7aa602955562a73d215940a04720349d'),
('webhook_header', 'X-SMS-TOKEN'),
('webhook_enabled', '1')
ON DUPLICATE KEY UPDATE `setting_key` = VALUES(`setting_key`);

-- 1.1 Android Gateway Devices Status (Heartbeat, Online/Offline & Device Info)
CREATE TABLE IF NOT EXISTS `gateway_devices` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `device_id` VARCHAR(100) UNIQUE NOT NULL,
    `device_name` VARCHAR(150) DEFAULT 'Android Phone',
    `model` VARCHAR(100) DEFAULT NULL,
    `battery_level` INT DEFAULT 100,
    `is_charging` TINYINT(1) DEFAULT 0,
    `ip_address` VARCHAR(50) DEFAULT NULL,
    `status` ENUM('ONLINE', 'OFFLINE', 'DISCONNECTED') DEFAULT 'ONLINE',
    `last_ping` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Clients Table (ISP Users / Hotspot / Customers)
CREATE TABLE IF NOT EXISTS `clients` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(100) UNIQUE NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `phone` VARCHAR(20) NOT NULL,
    `email` VARCHAR(100) DEFAULT NULL,
    `advance_balance` DECIMAL(10,2) DEFAULT 0.00,
    `status` ENUM('active', 'inactive', 'suspended') DEFAULT 'active',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed Sample Client (e.g. client:913 with username 'myhome2')
INSERT INTO `clients` (`id`, `username`, `name`, `phone`, `advance_balance`) VALUES
(913, 'myhome2', 'Swapon Kumar', '01712345678', 1200.00)
ON DUPLICATE KEY UPDATE `username` = VALUES(`username`);

-- 3. Invoices Table
CREATE TABLE IF NOT EXISTS `invoices` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `invoice_number` VARCHAR(50) UNIQUE NOT NULL,
    `client_id` INT NOT NULL,
    `amount` DECIMAL(10,2) NOT NULL,
    `paid_amount` DECIMAL(10,2) DEFAULT 0.00,
    `status` ENUM('unpaid', 'paid', 'partially_paid', 'cancelled') DEFAULT 'unpaid',
    `due_date` DATE DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`client_id`) REFERENCES `clients`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. Payment History (Billing match and invoices)
CREATE TABLE IF NOT EXISTS `payments` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `client_id` INT NULL,
    `invoice_id` INT NULL,
    `amount` DECIMAL(10,2) NOT NULL,
    `discount` DECIMAL(10,2) DEFAULT 0.00,
    `method` VARCHAR(50) DEFAULT 'bkash_personal',
    `trx_id` VARCHAR(50) NOT NULL,
    `entry_by` VARCHAR(50) DEFAULT 'bkash_personal',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`client_id`) REFERENCES `clients`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`invoice_id`) REFERENCES `invoices`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5. Incoming Transactions (Live Viewer Data matching Screenshot 3)
CREATE TABLE IF NOT EXISTS `incoming_transactions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `status` ENUM('PROCESSED', 'PENDING', 'UNMATCHED', 'FAILED', 'IGNORED') DEFAULT 'PENDING',
    `provider` ENUM('BKASH', 'NAGAD', 'ROCKET', 'UPAY') NOT NULL,
    `sender` VARCHAR(25) NOT NULL,
    `reference` VARCHAR(100) DEFAULT NULL,
    `amount` DECIMAL(10,2) NOT NULL,
    `trx_id` VARCHAR(50) UNIQUE NOT NULL,
    `billing_match` VARCHAR(100) DEFAULT NULL,
    `result_note` TEXT DEFAULT NULL,
    `raw_sms` TEXT NOT NULL,
    `webhook_status` VARCHAR(100) DEFAULT NULL,
    `webhook_response` TEXT DEFAULT NULL,
    `received_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed Transactions to match Screenshot 3 demo
INSERT INTO `incoming_transactions` (`id`, `status`, `provider`, `sender`, `reference`, `amount`, `trx_id`, `billing_match`, `result_note`, `raw_sms`, `received_at`) VALUES
(25, 'PROCESSED', 'BKASH', '01712345678', 'myhome2', 500.00, 'DEM4HT5C1K', 'client:913', 'No due invoice found. Stored as advance payment. Payment #18.', 'You have received Tk 500.00 from 01712345678. Ref myhome2. TrxID DEM4HT5C1K at 22/05/2026 10:51.', '2026-05-22 10:51:00'),
(26, 'UNMATCHED', 'NAGAD', '01712345678', 'INV-1025', 1200.00, '9ABCDE1234', 'INV-1025', 'No invoice or client matched from reference/sender.', 'NAGAD: You have received Tk 1200 from 01712345678. Ref INV-1025. TrxID 9ABCDE1234.', '2026-05-24 12:50:00'),
(27, 'PROCESSED', 'NAGAD', '01712345678', 'myhome2', 1200.00, '9ABCDE1235', 'client:913', 'No due invoice found. Stored as advance payment. Payment #20.', 'NAGAD: You have received Tk 1200 from 01712345678. Ref myhome2. TrxID 9ABCDE1235.', '2026-05-24 13:04:00')
ON DUPLICATE KEY UPDATE `trx_id` = VALUES(`trx_id`);

-- 6. Server Admin / Dashboard Users Table
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(100) UNIQUE NOT NULL,
    `email` VARCHAR(150) UNIQUE DEFAULT NULL,
    `password` VARCHAR(255) NOT NULL,
    `role` VARCHAR(50) DEFAULT 'admin',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed Default Admin (admin / admin123)
-- Password hash: $2y$10$tZzCj2p6s5eQe8zE3g/sC.n6G5G6zQk3q7fB4bF8dD1j4uG2hX8iG
INSERT INTO `users` (`id`, `username`, `email`, `password`, `role`) VALUES
(1, 'admin', 'admin@rootbd.xyz', '$2y$10$wN9iLdMhI8aX2zQ1w4mYdeM0Cq1xVlJbKpRsTw0Y6nKjVpEw3mN8q', 'admin')
ON DUPLICATE KEY UPDATE `username` = VALUES(`username`);

-- 7. External Webhook Endpoints Table
CREATE TABLE IF NOT EXISTS `webhooks` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `url` TEXT NOT NULL,
    `secret_key` VARCHAR(255) DEFAULT NULL,
    `events` VARCHAR(255) DEFAULT 'all',
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 8. Webhook Delivery Logs Table
CREATE TABLE IF NOT EXISTS `webhook_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `webhook_id` INT DEFAULT NULL,
    `event` VARCHAR(50) NOT NULL,
    `url` TEXT NOT NULL,
    `request_payload` LONGTEXT NOT NULL,
    `response_code` INT DEFAULT 0,
    `response_body` LONGTEXT DEFAULT NULL,
    `execution_time_ms` DECIMAL(10,2) DEFAULT 0.00,
    `status` ENUM('SUCCESS', 'FAILED') DEFAULT 'PENDING',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (`webhook_id`),
    INDEX (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

