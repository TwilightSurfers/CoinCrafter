-- =============================================================================
-- 2026-12-12-fix-deployments-and-fees.sql  -  Coin Crafter Pro
--
-- Idempotent: safe to run more than once (MySQL 8.0; no ADD COLUMN IF NOT EXISTS,
-- so each change is guarded through information_schema).
--
-- Run order on an existing database:
--   1. this migration
--   2. database/seed-data.sql (re-run; it upserts chains/templates)
--
-- Replaces the runtime DDL that used to live in api/deploy-token.php,
-- admin/logout.php and api/translate-error.php.
-- =============================================================================

-- --- Columns -----------------------------------------------------------------
SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_users' AND COLUMN_NAME = 'last_logout') = 0,
  'ALTER TABLE `admin_users` ADD COLUMN `last_logout` TIMESTAMP NULL DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chains' AND COLUMN_NAME = 'is_testnet') = 0,
  'ALTER TABLE `chains` ADD COLUMN `is_testnet` TINYINT(1) NOT NULL DEFAULT 0',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND COLUMN_NAME = 'fee_amount') = 0,
  'ALTER TABLE `deployments` ADD COLUMN `fee_amount` VARCHAR(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND COLUMN_NAME = 'fee_tx_hash') = 0,
  'ALTER TABLE `deployments` ADD COLUMN `fee_tx_hash` VARCHAR(66) COLLATE utf8mb4_unicode_ci DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND COLUMN_NAME = 'fee_verified_at') = 0,
  'ALTER TABLE `deployments` ADD COLUMN `fee_verified_at` TIMESTAMP NULL DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND COLUMN_NAME = 'idempotency_key') = 0,
  'ALTER TABLE `deployments` ADD COLUMN `idempotency_key` VARCHAR(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND COLUMN_NAME = 'gas_used') = 0,
  'ALTER TABLE `deployments` ADD COLUMN `gas_used` BIGINT UNSIGNED DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND COLUMN_NAME = 'gas_price') = 0,
  'ALTER TABLE `deployments` ADD COLUMN `gas_price` VARCHAR(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND COLUMN_NAME = 'block_number') = 0,
  'ALTER TABLE `deployments` ADD COLUMN `block_number` BIGINT UNSIGNED DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND COLUMN_NAME = 'error_message') = 0,
  'ALTER TABLE `deployments` ADD COLUMN `error_message` TEXT COLLATE utf8mb4_unicode_ci DEFAULT NULL',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --- Unique indexes ----------------------------------------------------------
-- MySQL UNIQUE allows many NULLs, so this is "unique where not null".
SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND INDEX_NAME = 'uniq_fee_tx_hash') = 0,
  'ALTER TABLE `deployments` ADD UNIQUE KEY `uniq_fee_tx_hash` (`fee_tx_hash`)',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @ddl := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'deployments' AND INDEX_NAME = 'uniq_idempotency_key') = 0,
  'ALTER TABLE `deployments` ADD UNIQUE KEY `uniq_idempotency_key` (`idempotency_key`)',
  'DO 0');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- --- deployment_logs (was CREATE TABLE IF NOT EXISTS on every API request) ---
CREATE TABLE IF NOT EXISTS `deployment_logs` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `deployment_id` BIGINT UNSIGNED NOT NULL,
  `event_type` VARCHAR(50) NOT NULL,
  `message` TEXT,
  `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `deployment_logs_ibfk_1` FOREIGN KEY (`deployment_id`) REFERENCES `deployments` (`id`) ON DELETE CASCADE,
  KEY `idx_deployment_event` (`deployment_id`, `event_type`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --- Chains: one casing for chain_type, testnets flagged explicitly ----------
UPDATE chains SET chain_type = 'SOLANA' WHERE id IN ('SOL', 'SOLDEV');
UPDATE chains SET chain_type = 'EVM'    WHERE id NOT IN ('SOL', 'SOLDEV');
UPDATE chains SET is_testnet = 1 WHERE id IN ('SEPOLIA', 'BNBTEST', 'FUJI', 'BASESEP', 'SOLDEV', 'MUMBAI', 'BASEGOERLI');
UPDATE chains SET is_testnet = 0 WHERE id IN ('ETH', 'BNB', 'POLY', 'AVAX', 'BASE', 'SOL');
UPDATE chains SET rpc_url = REPLACE(rpc_url, 'YOUR_KEY', 'YOUR_INFURA_KEY')
  WHERE rpc_url LIKE '%YOUR_KEY%' AND rpc_url NOT LIKE '%YOUR_INFURA_KEY%';
UPDATE chains SET rpc_url = 'https://sepolia.infura.io/v3/YOUR_INFURA_KEY' WHERE id = 'SEPOLIA' AND rpc_url = 'https://rpc.sepolia.org';

-- Dead testnets: keep rows (old deployments reference them), hide them.
UPDATE chains SET status = 'INACTIVE' WHERE id IN ('MUMBAI', 'BASEGOERLI');
UPDATE available_contracts SET status = 'COMING_SOON' WHERE chain_id IN ('MUMBAI', 'BASEGOERLI');

-- Base Sepolia replaces Base Goerli.
INSERT INTO chains (id, name, friendly_text, rpc_url, explorer_url, chain_id_hex, native_token, status, chain_type, is_testnet)
VALUES ('BASESEP', 'Base Sepolia', 'Base Testnet', 'https://sepolia.base.org', 'https://sepolia.basescan.org', '0x14a34', 'ETH', 'ACTIVE', 'EVM', 1)
AS new_chain
ON DUPLICATE KEY UPDATE name = new_chain.name, explorer_url = new_chain.explorer_url,
  chain_id_hex = new_chain.chain_id_hex, status = new_chain.status,
  chain_type = new_chain.chain_type, is_testnet = new_chain.is_testnet;

INSERT IGNORE INTO available_contracts
  (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path,
   deployment_cost_estimate, gas_estimate, status, training_guide_text)
SELECT 'BASESEP', tier_id, template_id, contract_code, form_options, bytecode_path, abi_path,
       deployment_cost_estimate, gas_estimate, 'ACTIVE',
       REPLACE(CAST(training_guide_text AS CHAR), 'Base Goerli', 'Base Sepolia')
FROM available_contracts WHERE chain_id = 'BASEGOERLI';

-- --- Testnet parity: every ACTIVE contract on a mainnet is also on its testnet ---
-- (BASESEP <- BASE, SEPOLIA <- ETH, BNBTEST <- BNB, FUJI <- AVAX). INSERT IGNORE on
-- idx_chain_tier_template, so existing rows (and any admin edits) are never touched.
INSERT IGNORE INTO available_contracts
  (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path,
   deployment_cost_estimate, gas_estimate, status, training_guide_text)
SELECT m.testnet_id, src.tier_id, src.template_id, src.contract_code, src.form_options,
       src.bytecode_path, src.abi_path, 'Free (testnet)', src.gas_estimate, 'ACTIVE',
       JSON_OBJECT('steps', JSON_ARRAY(CONCAT('Test your token on ', c.name), 'Verify it on the testnet block explorer'))
FROM (SELECT 'BASESEP' AS testnet_id, 'BASE' AS mainnet_id
      UNION ALL SELECT 'SEPOLIA', 'ETH'
      UNION ALL SELECT 'BNBTEST', 'BNB'
      UNION ALL SELECT 'FUJI', 'AVAX') AS m
JOIN chains c ON c.id = m.testnet_id
JOIN available_contracts src ON src.chain_id = m.mainnet_id AND src.status = 'ACTIVE'
WHERE src.template_id IS NOT NULL;

-- --- Templates: no borrowed third-party audit claims ------------------------
UPDATE contract_templates SET audit_firm = NULL, audit_date = NULL, audit_report_url = NULL;
-- The Step 3 dropdown now takes its labels from this table.
UPDATE contract_templates SET name = 'Advanced Reflection' WHERE id = 'ADVANCED_REFLECTION';

-- --- Error translations (was INSERT IGNORE on every translate-error request) -
INSERT IGNORE INTO error_translations (error_pattern, error_type, plain_english_message, suggested_action, priority) VALUES
('insufficient funds for gas', 'WALLET_ERROR',   'You don''t have enough funds to pay for gas fees.',         'Add more cryptocurrency to your wallet to cover transaction costs.', 10),
('user denied transaction',    'WALLET_ERROR',   'Transaction was cancelled in your wallet.',                 'Click "Confirm" in your wallet to proceed with the transaction.',    20),
('transaction timeout',        'NETWORK_ERROR',  'The transaction took too long and timed out.',              'Try again with a higher gas price for faster processing.',           30),
('contract execution failed',  'CONTRACT_ERROR', 'The smart contract could not execute your transaction.',    'Check your token configuration parameters and try again.',           40),
('network congestion',         'NETWORK_ERROR',  'The blockchain network is currently congested.',            'Wait a few minutes or increase gas price for priority processing.',  50);
