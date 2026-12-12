-- =============================================================================
-- 2026-12-12-solana-devnet.sql  -  Coin Crafter Pro
--
-- Idempotent: safe to run more than once (MySQL 8.x). Run after
-- 2026-12-12-fix-deployments-and-fees.sql, then re-run database/seed-data.sql.
--
-- Solana Devnet (SOLDEV) V1: Basic SPL Token + Basic Token-2022.
-- =============================================================================

-- --- Hash columns: room for 88-char base58 Solana signatures, and a binary
--     collation because base58 is case-sensitive (EVM hashes are stored lowercase).
ALTER TABLE deployments
  MODIFY COLUMN transaction_hash     VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  MODIFY COLUMN donation_tx_hash     VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  MODIFY COLUMN platform_fee_tx_hash VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  MODIFY COLUMN fee_tx_hash          VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL;

-- --- SOLDEV explorer: the base URL only. Code appends /address/X or /tx/X and
--     then ?cluster=devnet (includes/solana.php cc_explorer_link, frontend explorerUrl).
UPDATE chains SET explorer_url = 'https://explorer.solana.com', is_testnet = 1, chain_type = 'SOLANA'
  WHERE id = 'SOLDEV';

-- --- SOLDEV contracts. gas_estimate for Solana = total lamports for the mint and the
--     owner's token account (rent-exempt) plus tx fees.
-- INSERT ... SELECT so a fresh database (chains not seeded yet) skips the rows;
-- seed-data.sql then inserts the same values.
INSERT INTO available_contracts
  (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path,
   deployment_cost_estimate, gas_estimate, status, training_guide_text)
SELECT v.chain_id, v.tier_id, v.template_id, v.contract_code, '{}', '', '',
       v.cost, v.gas, 'ACTIVE', v.guide
FROM (
  SELECT 'SOLDEV' AS chain_id, 'BASIC' AS tier_id, 'BASIC_SPL_TOKEN' AS template_id, 'SplToken' AS contract_code,
         'Free (devnet SOL)' AS cost, 3510880 AS gas,
         '{"steps":["Get free Devnet SOL at faucet.solana.com","Create your SPL token on Solana Devnet","View it on Solana Explorer (devnet)"]}' AS guide
  UNION ALL
  SELECT 'SOLDEV', 'BASIC', 'BASIC_TOKEN_2022', 'Token2022', 'Free (devnet SOL)', 6232240,
         '{"steps":["Get free Devnet SOL at faucet.solana.com","Create your Token-2022 on Solana Devnet","View it on Solana Explorer (devnet)"]}'
) AS v
JOIN chains c ON c.id = v.chain_id
JOIN tiers t ON t.id = v.tier_id
JOIN contract_templates ct ON ct.id = v.template_id
ON DUPLICATE KEY UPDATE gas_estimate = v.gas, status = 'ACTIVE',
  deployment_cost_estimate = v.cost, training_guide_text = v.guide;

UPDATE available_contracts SET gas_estimate = 3510880 WHERE chain_id = 'SOL' AND template_id = 'BASIC_SPL_TOKEN';
UPDATE available_contracts SET gas_estimate = 6232240 WHERE chain_id = 'SOL' AND template_id = 'BASIC_TOKEN_2022';

-- --- Advanced / Premium Solana templates need custom programs: coming soon.
UPDATE available_contracts SET status = 'COMING_SOON'
  WHERE chain_id IN ('SOL', 'SOLDEV') AND template_id NOT IN ('BASIC_SPL_TOKEN', 'BASIC_TOKEN_2022');

-- --- Price row for SOLDEV (the fee is 0 on devnet; the estimate still shows USD).
INSERT IGNORE INTO gas_prices (chain_id, gas_price_wei, native_token_price_usd, updated_at)
VALUES ('SOLDEV', 5000, 100.00, '2000-01-01 00:00:00');
