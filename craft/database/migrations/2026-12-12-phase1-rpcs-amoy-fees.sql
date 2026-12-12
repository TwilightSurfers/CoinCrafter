-- =============================================================================
-- 2026-12-12-phase1-rpcs-amoy-fees.sql  -  Coin Crafter Pro
--
-- Idempotent: safe to run more than once (MySQL 8.x). Run after
-- 2026-12-12-fix-deployments-and-fees.sql and 2026-12-12-solana-devnet.sql
-- (and after database/seed-data.sql on a fresh install).
--
-- Phase 1:
--   * Working, keyless public RPCs (verified live 2026-12-12 with eth_chainId):
--     polygon-rpc.com returns HTTP 401, data-seed-prebsc-* resets connections,
--     and the Infura placeholder broke ETH/SEPOLIA without an Admin key.
--     The Admin infura_api_key still overrides ETH/SEPOLIA server-side
--     (includes/chain-rpc.php); it is never written into chains.rpc_url.
--   * Polygon Amoy testnet (AMOY, chain id 80002 / 0x13882) replaces retired Mumbai.
--   * Polygon's native token is POL (CoinGecko id polygon-ecosystem-token).
--   * Token prices keep 8 decimals (POL trades near $0.06; 2 decimals skewed fee quotes).
--   * Testnet deployments carry no platform fee or revenue.
-- =============================================================================

-- --- Prices: 8 decimal places -------------------------------------------------
ALTER TABLE gas_prices MODIFY COLUMN native_token_price_usd DECIMAL(18,8) NOT NULL;

-- --- RPC URLs: replace dead hosts and Infura placeholders ---------------------
UPDATE chains SET rpc_url = 'https://polygon-bor-rpc.publicnode.com'
  WHERE id = 'POLY' AND (rpc_url LIKE '%polygon-rpc.com%' OR rpc_url = '');
UPDATE chains SET rpc_url = 'https://ethereum-rpc.publicnode.com'
  WHERE id = 'ETH' AND (rpc_url LIKE '%YOUR_INFURA_KEY%' OR rpc_url LIKE '%{INFURA_KEY}%' OR rpc_url LIKE '%YOUR_KEY%' OR rpc_url = '');
UPDATE chains SET rpc_url = 'https://ethereum-sepolia-rpc.publicnode.com'
  WHERE id = 'SEPOLIA' AND (rpc_url LIKE '%YOUR_INFURA_KEY%' OR rpc_url LIKE '%{INFURA_KEY}%' OR rpc_url LIKE '%YOUR_KEY%'
                            OR rpc_url = 'https://rpc.sepolia.org' OR rpc_url = '');
UPDATE chains SET rpc_url = 'https://bsc-testnet-rpc.publicnode.com'
  WHERE id = 'BNBTEST' AND (rpc_url LIKE '%data-seed-prebsc%' OR rpc_url = '');

-- --- Polygon: MATIC -> POL ----------------------------------------------------
UPDATE chains SET native_token = 'POL' WHERE id = 'POLY' AND native_token = 'MATIC';

-- --- Polygon Amoy testnet -----------------------------------------------------
-- rpc_url is left out of the UPDATE so an admin-edited URL is kept.
INSERT INTO chains (id, name, friendly_text, rpc_url, explorer_url, chain_id_hex, native_token, status, chain_type, is_testnet)
VALUES ('AMOY', 'Polygon Amoy Testnet', 'Polygon Testnet', 'https://polygon-amoy-bor-rpc.publicnode.com',
        'https://amoy.polygonscan.com', '0x13882', 'POL', 'ACTIVE', 'EVM', 1)
AS new_chain
ON DUPLICATE KEY UPDATE name = new_chain.name, friendly_text = new_chain.friendly_text,
  explorer_url = new_chain.explorer_url, chain_id_hex = new_chain.chain_id_hex,
  native_token = new_chain.native_token, status = new_chain.status,
  chain_type = new_chain.chain_type, is_testnet = new_chain.is_testnet;

-- --- Retired testnets stay hidden (rows kept for old deployments) -------------
UPDATE chains SET status = 'INACTIVE', is_testnet = 1 WHERE id IN ('MUMBAI', 'BASEGOERLI');
UPDATE available_contracts SET status = 'COMING_SOON' WHERE chain_id IN ('MUMBAI', 'BASEGOERLI');

-- --- Gas/price rows -----------------------------------------------------------
INSERT IGNORE INTO gas_prices (chain_id, gas_price_wei, native_token_price_usd, updated_at)
VALUES ('AMOY', 30000000000, 0.06, '2000-01-01 00:00:00');
-- The untouched POLY seed fallback was $0.50 (the old MATIC guess); POL is ~$0.06.
-- updated_at = updated_at keeps it stale (the column auto-updates otherwise).
UPDATE gas_prices SET native_token_price_usd = 0.06, updated_at = updated_at
  WHERE chain_id = 'POLY' AND updated_at = '2000-01-01 00:00:00' AND native_token_price_usd = 0.50;

-- --- Testnet parity: AMOY mirrors POLY's ACTIVE contracts ----------------------
-- INSERT IGNORE on idx_chain_tier_template: existing rows and admin edits are kept.
INSERT IGNORE INTO available_contracts
  (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path,
   deployment_cost_estimate, gas_estimate, status, training_guide_text)
SELECT 'AMOY', src.tier_id, src.template_id, src.contract_code, src.form_options,
       src.bytecode_path, src.abi_path, 'Free (testnet)', src.gas_estimate, 'ACTIVE',
       JSON_OBJECT('steps', JSON_ARRAY(CONCAT('Test your token on ', c.name), 'Verify it on the testnet block explorer'))
FROM available_contracts src
JOIN chains c ON c.id = 'AMOY'
WHERE src.chain_id = 'POLY' AND src.status = 'ACTIVE' AND src.template_id IS NOT NULL;

-- --- Testnet deployments are free: no platform fee revenue --------------------
UPDATE deployments d
JOIN chains c ON c.id = d.chain_id AND c.is_testnet = 1
SET d.platform_fee_usd = 0.00, d.fee_amount = '0'
WHERE d.platform_fee_usd <> 0 OR d.fee_amount IS NULL OR d.fee_amount <> '0';
