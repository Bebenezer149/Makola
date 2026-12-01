-- Makola: new tables added on the seller-tools branch
--   store_events   storefront analytics (Insights page)
--   store_reports  Contact support / Report abuse messages
--   shared_carts   "Buy for me" links
--   store_reviews  verified buyer ratings
--   COD checkout, seller debt, and handoff-code tracking
--
-- Generated from the Laravel migrations in database/migrations (exact statements Laravel runs).
-- You normally don't need this: the Docker entrypoint runs `php artisan migrate` on every deploy.
-- Use it only to apply the schema by hand. It also records the migrations in Laravel's
-- `migrations` table so the next automatic `migrate` doesn't try to create them again.
-- Database: MySQL / MariaDB (local development)
-- Run:      mysql -u root -p makola_backend < database/sql/mysql_up.sql
-- MySQL commits each CREATE TABLE immediately (no all-or-nothing), so first check this returns no rows:
--   SELECT migration FROM migrations WHERE migration IN (
--     '2026_11_30_000001_create_store_events_table', '2026_12_01_000001_create_store_reports_table',
--     '2026_12_01_000002_create_shared_carts_table', '2026_12_01_000003_create_store_reviews_table',
--     '2026_12_01_000003_add_cod_checkout_and_debt_tracking');

-- 2026_11_30_000001_create_store_events_table
create table `store_events` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `product_id` bigint unsigned null, `event_type` varchar(32) not null, `visitor_id` varchar(64) not null, `source` varchar(32) not null default 'direct', `created_at` timestamp not null default CURRENT_TIMESTAMP) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `store_events` add index `store_events_vendor_id_created_at_index`(`vendor_id`, `created_at`);
alter table `store_events` add index `store_events_dedupe_idx`(`vendor_id`, `event_type`, `visitor_id`, `created_at`);

-- 2026_12_01_000001_create_store_reports_table
create table `store_reports` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `product_id` bigint unsigned null, `type` varchar(16) not null, `reason` varchar(40) not null, `message` text not null, `contact` varchar(255) null, `status` varchar(16) not null default 'open', `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `store_reports` add index `store_reports_status_created_at_index`(`status`, `created_at`);
alter table `store_reports` add index `store_reports_vendor_id_index`(`vendor_id`);

-- 2026_12_01_000002_create_shared_carts_table
create table `shared_carts` (`id` bigint unsigned not null auto_increment primary key, `token` varchar(40) not null, `vendor_id` bigint unsigned not null, `items` json not null, `customer_name` varchar(255) not null, `phone_number` varchar(255) not null, `delivery_to` varchar(255) not null, `additional_notes` text null, `message` varchar(300) null, `payer_name` varchar(255) null, `order_id` bigint unsigned null, `expires_at` timestamp not null, `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `shared_carts` add index `shared_carts_vendor_id_index`(`vendor_id`);
alter table `shared_carts` add unique `shared_carts_token_unique`(`token`);

-- 2026_12_01_000003_create_store_reviews_table
create table `store_reviews` (`id` bigint unsigned not null auto_increment primary key, `vendor_id` bigint unsigned not null, `order_id` bigint unsigned not null, `rating` tinyint unsigned not null, `comment` text null, `reviewer_name` varchar(255) not null, `is_hidden` tinyint(1) not null default '0', `created_at` timestamp null, `updated_at` timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `store_reviews` add index `store_reviews_vendor_id_is_hidden_created_at_index`(`vendor_id`, `is_hidden`, `created_at`);
alter table `store_reviews` add unique `store_reviews_order_id_unique`(`order_id`);

-- Record them so `php artisan migrate` treats them as done.
SET @batch = (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations);
INSERT INTO migrations (migration, batch) VALUES
    ('2026_11_30_000001_create_store_events_table', @batch),
    ('2026_12_01_000001_create_store_reports_table', @batch),
    ('2026_12_01_000002_create_shared_carts_table', @batch),
    ('2026_12_01_000003_create_store_reviews_table', @batch);

-- 2026_12_01_000003_add_cod_checkout_and_debt_tracking
ALTER TABLE `users`
    ADD COLUMN `id_verified` tinyint(1) NOT NULL DEFAULT '0',
    ADD COLUMN `cod_enabled` tinyint(1) NOT NULL DEFAULT '0',
    ADD COLUMN `cod_debt_balance` decimal(10, 2) NOT NULL DEFAULT '0.00',
    ADD COLUMN `cod_reserved_commission` decimal(10, 2) NOT NULL DEFAULT '0.00',
    ADD COLUMN `cod_debt_payment_reserved` decimal(10, 2) NOT NULL DEFAULT '0.00';

ALTER TABLE `orders`
    ADD COLUMN `cod_commission_owed` decimal(10, 2) NOT NULL DEFAULT '0.00',
    ADD COLUMN `cod_amount_due_at_handoff` decimal(10, 2) NOT NULL DEFAULT '0.00',
    ADD COLUMN `cod_commission_reserved` tinyint(1) NOT NULL DEFAULT '0',
    ADD COLUMN `handoff_code_hash` varchar(255) NULL,
    ADD COLUMN `handoff_code_encrypted` text NULL,
    ADD COLUMN `handoff_code_expires_at` timestamp NULL,
    ADD COLUMN `handoff_code_sms_sent_at` timestamp NULL,
    ADD COLUMN `cod_completed_at` timestamp NULL;

ALTER TABLE `payments`
    MODIFY COLUMN `order_id` int NULL,
    ADD COLUMN `payment_purpose` varchar(255) NOT NULL DEFAULT 'ORDER_TOTAL',
    ADD INDEX `payments_vendor_id_payment_purpose_payment_status_index` (`vendor_id`, `payment_purpose`, `payment_status`);

CREATE TABLE `cod_debt_transactions` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `vendor_id` bigint unsigned NOT NULL,
    `order_id` bigint unsigned NULL,
    `payment_id` bigint unsigned NULL,
    `transaction_type` varchar(255) NOT NULL,
    `amount` decimal(10, 2) NOT NULL,
    `balance_after` decimal(10, 2) NOT NULL,
    `reference` varchar(255) NOT NULL,
    `created_at` timestamp NULL,
    `updated_at` timestamp NULL,
    CONSTRAINT `cod_debt_transactions_vendor_id_foreign` FOREIGN KEY (`vendor_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `cod_debt_transactions_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE SET NULL,
    CONSTRAINT `cod_debt_transactions_payment_id_foreign` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE SET NULL,
    UNIQUE KEY `cod_debt_transactions_reference_unique` (`reference`),
    INDEX `cod_debt_transactions_vendor_id_created_at_index` (`vendor_id`, `created_at`)
) DEFAULT CHARACTER SET utf8mb4 COLLATE 'utf8mb4_unicode_ci';

SET @batch = (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations);
INSERT INTO migrations (migration, batch)
VALUES ('2026_12_01_000003_add_cod_checkout_and_debt_tracking', @batch);
