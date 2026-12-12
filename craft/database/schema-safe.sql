SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

--
-- Database: `dbjtkltuglt6ac`
--

-- --------------------------------------------------------

--
-- Table structure for table `admin_audit_log`
--

CREATE TABLE `admin_audit_log` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `admin_user_id` bigint(20) UNSIGNED NOT NULL,
  `action` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `table_name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `record_id` bigint(20) UNSIGNED DEFAULT NULL,
  `details` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `admin_users`
--

CREATE TABLE `admin_users` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `username` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `role` enum('SUPER_ADMIN','VIEWER') COLLATE utf8mb4_unicode_ci DEFAULT 'SUPER_ADMIN',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `last_login` timestamp NULL DEFAULT NULL,
  `last_logout` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `available_contracts`
--

CREATE TABLE `available_contracts` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `chain_id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tier_id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_id` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contract_code` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `form_options` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `bytecode_path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `abi_path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `deployment_cost_estimate` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `gas_estimate` int(11) NOT NULL,
  `status` enum('ACTIVE','BETA','COMING_SOON') COLLATE utf8mb4_unicode_ci DEFAULT 'ACTIVE',
  `training_guide_text` json NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `chains`
--

CREATE TABLE `chains` (
  `id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `friendly_text` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `rpc_url` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `explorer_url` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `chain_id_hex` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `native_token` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `status` enum('ACTIVE','INACTIVE') COLLATE utf8mb4_unicode_ci DEFAULT 'ACTIVE',
  `chain_type` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT 'EVM' COMMENT 'EVM or SOLANA (uppercase)',
  `is_testnet` tinyint(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `contract_templates`
--

CREATE TABLE `contract_templates` (
  `id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `audit_firm` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `audit_date` date DEFAULT NULL,
  `audit_report_url` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `deployments`
--

CREATE TABLE `deployments` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_wallet` varchar(44) COLLATE utf8mb4_unicode_ci NOT NULL,
  `chain_id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tier_id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_id` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `token_name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_symbol` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contract_address` varchar(44) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `transaction_hash` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'EVM: lowercase 0x hex; Solana: base58, case-sensitive',
  `form_options` json NOT NULL,
  `status` enum('PENDING','SUCCESS','FAILED') COLLATE utf8mb4_unicode_ci DEFAULT 'PENDING',
  `donation_tokens` bigint(20) UNSIGNED DEFAULT 0,
  `donation_tx_hash` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'EVM: lowercase 0x hex; Solana: base58, case-sensitive',
  `platform_fee_usd` decimal(10,2) DEFAULT 0.00,
  `platform_fee_tx_hash` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'EVM: lowercase 0x hex; Solana: base58, case-sensitive',
  `fee_amount` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'Quoted fee in wei (base-10 string)',
  `fee_tx_hash` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'EVM: lowercase 0x hex; Solana: base58, case-sensitive',
  `fee_verified_at` timestamp NULL DEFAULT NULL,
  `idempotency_key` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `gas_used` bigint(20) UNSIGNED DEFAULT NULL,
  `gas_price` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `block_number` bigint(20) UNSIGNED DEFAULT NULL,
  `error_message` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `pdf_path` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `deployed_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `deployment_logs`
--

CREATE TABLE `deployment_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `deployment_id` bigint(20) UNSIGNED NOT NULL,
  `event_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `message` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `deployment_errors`
--

CREATE TABLE `deployment_errors` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `deployment_id` bigint(20) UNSIGNED DEFAULT NULL,
  `user_wallet` varchar(44) COLLATE utf8mb4_unicode_ci NOT NULL,
  `chain_id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tier_id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `template_id` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `error_code` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `error_type` enum('SDK_ERROR','VALIDATION_ERROR','NETWORK_ERROR','CONTRACT_ERROR','WALLET_ERROR','UNKNOWN') COLLATE utf8mb4_unicode_ci DEFAULT 'UNKNOWN',
  `severity` enum('LOW','MEDIUM','HIGH','CRITICAL') COLLATE utf8mb4_unicode_ci DEFAULT 'MEDIUM',
  `raw_error_message` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `sdk_error_details` json DEFAULT NULL,
  `plain_english_message` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `suggested_action` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_resolved` tinyint(1) DEFAULT 0,
  `frequency_count` int(10) UNSIGNED DEFAULT 1,
  `first_occurred_at` timestamp NULL DEFAULT current_timestamp(),
  `last_occurred_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `email_logs`
--

CREATE TABLE `email_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `type` enum('DAILY_ALERT','ERROR_NOTIFICATION') COLLATE utf8mb4_unicode_ci NOT NULL,
  `recipient_email` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `subject` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sent_at` timestamp NULL DEFAULT current_timestamp(),
  `status` enum('SENT','FAILED') COLLATE utf8mb4_unicode_ci DEFAULT 'SENT'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `error_translations`
--

CREATE TABLE `error_translations` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `error_pattern` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `error_type` enum('SDK_ERROR','VALIDATION_ERROR','NETWORK_ERROR','CONTRACT_ERROR','WALLET_ERROR') COLLATE utf8mb4_unicode_ci NOT NULL,
  `plain_english_message` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `suggested_action` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `priority` int(11) DEFAULT 100,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `gas_prices`
--

CREATE TABLE `gas_prices` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `chain_id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `gas_price_wei` bigint(20) UNSIGNED NOT NULL,
  `native_token_price_usd` decimal(10,2) NOT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `secure_settings`
--

CREATE TABLE `secure_settings` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `setting_key` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `setting_value` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `system_logs`
--

CREATE TABLE `system_logs` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `user_wallet` varchar(44) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `log_type` enum('SECURITY','ERROR','WARNING','INFO') COLLATE utf8mb4_unicode_ci NOT NULL,
  `severity` enum('LOW','MEDIUM','HIGH','CRITICAL') COLLATE utf8mb4_unicode_ci NOT NULL,
  `message` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `context` json DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `tiers`
--

CREATE TABLE `tiers` (
  `id` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `platform_fee_usd` decimal(10,2) NOT NULL,
  `status` enum('ACTIVE','INACTIVE') COLLATE utf8mb4_unicode_ci DEFAULT 'ACTIVE'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `admin_audit_log`
--
ALTER TABLE `admin_audit_log`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_admin_user_action` (`admin_user_id`,`action`),
  ADD KEY `idx_created_at` (`created_at`);

--
-- Indexes for table `admin_users`
--
ALTER TABLE `admin_users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`),
  ADD KEY `idx_username` (`username`);

--
-- Indexes for table `available_contracts`
--
ALTER TABLE `available_contracts`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `idx_chain_tier_template` (`chain_id`,`tier_id`,`template_id`),
  ADD KEY `tier_id` (`tier_id`),
  ADD KEY `template_id` (`template_id`),
  ADD KEY `idx_status` (`status`);

--
-- Indexes for table `chains`
--
ALTER TABLE `chains`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `contract_templates`
--
ALTER TABLE `contract_templates`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `deployments`
--
ALTER TABLE `deployments`
  ADD PRIMARY KEY (`id`),
  ADD KEY `tier_id` (`tier_id`),
  ADD KEY `template_id` (`template_id`),
  ADD KEY `idx_user_wallet` (`user_wallet`),
  ADD KEY `idx_status_created` (`status`,`created_at`),
  ADD KEY `idx_chain_status` (`chain_id`,`status`),
  ADD UNIQUE KEY `uniq_fee_tx_hash` (`fee_tx_hash`),
  ADD UNIQUE KEY `uniq_idempotency_key` (`idempotency_key`);

--
-- Indexes for table `deployment_logs`
--
ALTER TABLE `deployment_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_deployment_event` (`deployment_id`,`event_type`),
  ADD KEY `idx_created_at` (`created_at`);

--
-- Indexes for table `deployment_errors`
--
ALTER TABLE `deployment_errors`
  ADD PRIMARY KEY (`id`),
  ADD KEY `deployment_id` (`deployment_id`),
  ADD KEY `tier_id` (`tier_id`),
  ADD KEY `template_id` (`template_id`),
  ADD KEY `idx_error_code` (`error_code`),
  ADD KEY `idx_chain_error` (`chain_id`,`error_code`),
  ADD KEY `idx_frequency` (`frequency_count` DESC),
  ADD KEY `idx_severity_time` (`severity`,`last_occurred_at`),
  ADD KEY `idx_user_wallet` (`user_wallet`),
  ADD KEY `idx_unresolved` (`user_resolved`,`severity`);

--
-- Indexes for table `email_logs`
--
ALTER TABLE `email_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_type_sent` (`type`,`sent_at`);

--
-- Indexes for table `error_translations`
--
ALTER TABLE `error_translations`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `idx_error_pattern` (`error_pattern`),
  ADD KEY `idx_error_type` (`error_type`),
  ADD KEY `idx_priority` (`priority`);

--
-- Indexes for table `gas_prices`
--
ALTER TABLE `gas_prices`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_chain_id` (`chain_id`);

--
-- Indexes for table `secure_settings`
--
ALTER TABLE `secure_settings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `unique_setting_key` (`setting_key`);

--
-- Indexes for table `system_logs`
--
ALTER TABLE `system_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `idx_log_type_severity` (`log_type`,`severity`),
  ADD KEY `idx_created_at` (`created_at`),
  ADD KEY `idx_user_wallet` (`user_wallet`);

--
-- Indexes for table `tiers`
--
ALTER TABLE `tiers`
  ADD PRIMARY KEY (`id`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `admin_audit_log`
--
ALTER TABLE `admin_audit_log`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `admin_users`
--
ALTER TABLE `admin_users`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `available_contracts`
--
ALTER TABLE `available_contracts`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `deployments`
--
ALTER TABLE `deployments`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `deployment_logs`
--
ALTER TABLE `deployment_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `deployment_errors`
--
ALTER TABLE `deployment_errors`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `email_logs`
--
ALTER TABLE `email_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `error_translations`
--
ALTER TABLE `error_translations`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `gas_prices`
--
ALTER TABLE `gas_prices`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `secure_settings`
--
ALTER TABLE `secure_settings`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `system_logs`
--
ALTER TABLE `system_logs`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `admin_audit_log`
--
ALTER TABLE `admin_audit_log`
  ADD CONSTRAINT `admin_audit_log_ibfk_1` FOREIGN KEY (`admin_user_id`) REFERENCES `admin_users` (`id`);

--
-- Constraints for table `available_contracts`
--
ALTER TABLE `available_contracts`
  ADD CONSTRAINT `available_contracts_ibfk_1` FOREIGN KEY (`chain_id`) REFERENCES `chains` (`id`),
  ADD CONSTRAINT `available_contracts_ibfk_2` FOREIGN KEY (`tier_id`) REFERENCES `tiers` (`id`),
  ADD CONSTRAINT `available_contracts_ibfk_3` FOREIGN KEY (`template_id`) REFERENCES `contract_templates` (`id`);

--
-- Constraints for table `deployments`
--
ALTER TABLE `deployments`
  ADD CONSTRAINT `deployments_ibfk_1` FOREIGN KEY (`chain_id`) REFERENCES `chains` (`id`),
  ADD CONSTRAINT `deployments_ibfk_2` FOREIGN KEY (`tier_id`) REFERENCES `tiers` (`id`),
  ADD CONSTRAINT `deployments_ibfk_3` FOREIGN KEY (`template_id`) REFERENCES `contract_templates` (`id`);

--
-- Constraints for table `deployment_logs`
--
ALTER TABLE `deployment_logs`
  ADD CONSTRAINT `deployment_logs_ibfk_1` FOREIGN KEY (`deployment_id`) REFERENCES `deployments` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `deployment_errors`
--
ALTER TABLE `deployment_errors`
  ADD CONSTRAINT `deployment_errors_ibfk_1` FOREIGN KEY (`deployment_id`) REFERENCES `deployments` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `deployment_errors_ibfk_2` FOREIGN KEY (`chain_id`) REFERENCES `chains` (`id`),
  ADD CONSTRAINT `deployment_errors_ibfk_3` FOREIGN KEY (`tier_id`) REFERENCES `tiers` (`id`),
  ADD CONSTRAINT `deployment_errors_ibfk_4` FOREIGN KEY (`template_id`) REFERENCES `contract_templates` (`id`);

--
-- Constraints for table `gas_prices`
--
ALTER TABLE `gas_prices`
  ADD CONSTRAINT `gas_prices_ibfk_2` FOREIGN KEY (`chain_id`) REFERENCES `chains` (`id`);