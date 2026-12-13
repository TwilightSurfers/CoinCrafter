-- =============================================================================
-- 2026-12-12-phase4-mainnet-premium-and-solana.sql  -  Coin Crafter Pro
--
-- Idempotent: safe to run more than once (MySQL 8.x). Run after
-- 2026-12-12-phase2-premium-testnets-and-cleanup.sql (and after
-- database/seed-data.sql on a fresh install). ASCII only on purpose.
--
-- Phase 4:
--   * Premium EVM: the 6 honest-labeled templates are ACTIVE on all 5 EVM mainnets
--     (ETH, BASE, BNB, POLY, AVAX) at the PREMIUM tier price.
--   * Solana mainnet (SOL) is live next to Solana Devnet, with Basic, Advanced and
--     Premium SPL / Token-2022 templates on both. Explorer links use
--     explorer.solana.com (no ?cluster on mainnet).
--   * Repairs cost labels that were double-encoded (UTF-8 en dash read as latin1).
-- =============================================================================

-- --- Cost labels: undo double-encoded en dashes ("\xc3\xa2\xe2\x82\xac\xe2\x80\x9c" -> "\xe2\x80\x93")
UPDATE available_contracts
  SET deployment_cost_estimate = REPLACE(deployment_cost_estimate,
        CONVERT(UNHEX('C3A2E282ACE2809C') USING utf8mb4), CONVERT(UNHEX('E28093') USING utf8mb4))
  WHERE INSTR(deployment_cost_estimate, CONVERT(UNHEX('C3A2E282ACE2809C') USING utf8mb4)) > 0;

-- --- Solana mainnet explorer: explorer.solana.com, like Devnet ------------------
UPDATE chains SET explorer_url = 'https://explorer.solana.com' WHERE id = 'SOL';

-- --- Honest Solana template descriptions (IDs unchanged) -------------------------
UPDATE contract_templates SET name = 'SPL Token (Basic)',
  description = 'Classic SPL token. Your wallet keeps the mint authority. Name and symbol are not stored on-chain.'
  WHERE id = 'BASIC_SPL_TOKEN';
UPDATE contract_templates SET name = 'Token-2022 (Basic)',
  description = 'Token-2022 with on-chain name and symbol (MetadataPointer + TokenMetadata) and a transfer fee.'
  WHERE id = 'BASIC_TOKEN_2022';
UPDATE contract_templates SET name = 'SPL Token (Advanced)',
  description = 'Classic SPL token with optional fixed supply (mint authority revoked at launch) and optional freeze authority.'
  WHERE id = 'ADVANCED_SPL_TOKEN';
UPDATE contract_templates SET name = 'Token-2022 (Advanced)',
  description = 'Token-2022 with on-chain metadata and URI, optional transfer fee with a cap, soulbound (non-transferable) option, fixed supply and freeze authority options.'
  WHERE id = 'ADVANCED_TOKEN_2022';
UPDATE contract_templates SET name = 'SPL Token (Premium)',
  description = 'Advanced SPL token plus treasury and staking-reserve allocations minted at launch.'
  WHERE id = 'PREMIUM_SPL_TOKEN';
UPDATE contract_templates SET name = 'Token-2022 (Premium)',
  description = 'Advanced Token-2022 plus interest-bearing display rate, permanent delegate and pausable options, and a treasury allocation that also withdraws transfer fees.'
  WHERE id = 'PREMIUM_TOKEN_2022';

-- --- Premium EVM templates: ACTIVE on every EVM mainnet -----------------------
-- Same 6 honest-labeled templates and measured gas as the testnets (Phase 2);
-- the fee is the PREMIUM tier price (tiers.platform_fee_usd), quoted live in the
-- chain's native coin by api/deploy-token.php. Gas cost is quoted live too.
INSERT INTO available_contracts
  (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path,
   deployment_cost_estimate, gas_estimate, status, training_guide_text)
SELECT * FROM (
  SELECT m.chain_id, 'PREMIUM' AS tier_id, p.template_id, p.contract_code, '{}' AS form_options,
         CONCAT('craft/contracts/evm/bytecode/', p.prefix, '_Bytecode.bin') AS bytecode_path,
         CONCAT('craft/contracts/evm/abi/', p.prefix, '_Abi.json') AS abi_path,
         'Live quote' AS deployment_cost_estimate, p.gas_estimate, 'ACTIVE' AS status,
         JSON_OBJECT('steps', JSON_ARRAY(CONCAT('Deploy your token on ', c.name), 'Verify it on the block explorer', 'Add liquidity and lock it')) AS training_guide_text
  FROM (SELECT 'ERC_4626' AS template_id, 'ERC4626' AS contract_code, 'EVM_Premium_ERC_4626' AS prefix, 1800000 AS gas_estimate
      UNION ALL SELECT 'EVERGROW_DIVIDENDS',    'EverGrowDividends', 'EVM_Premium_EverGrow_Dividends',    2300000
      UNION ALL SELECT 'GOVERNANCE_YIELD',      'GovernanceYield',   'EVM_Premium_Governance_Yield',      2500000
      UNION ALL SELECT 'OPENZEPPELIN_GOVERNOR', 'OZGovernor',        'EVM_Premium_OpenZeppelin_Governor', 3000000
      UNION ALL SELECT 'SAFEMOON_ENHANCED',     'SafeMoonEnhanced',  'EVM_Premium_SafeMoon_Enhanced',     2300000
      UNION ALL SELECT 'ERC20PAUSABLE',         'ERC20Pausable',     'EVM_Premium_ERC20Pausable',         2100000) AS p
  CROSS JOIN (SELECT 'ETH' AS chain_id UNION ALL SELECT 'BASE' UNION ALL SELECT 'BNB'
              UNION ALL SELECT 'POLY' UNION ALL SELECT 'AVAX') AS m
  JOIN chains c ON c.id = m.chain_id AND c.is_testnet = 0 AND c.chain_type = 'EVM'
) AS src
ON DUPLICATE KEY UPDATE
  contract_code = src.contract_code, bytecode_path = src.bytecode_path, abi_path = src.abi_path,
  deployment_cost_estimate = src.deployment_cost_estimate, gas_estimate = src.gas_estimate,
  training_guide_text = src.training_guide_text, status = 'ACTIVE';

-- --- Solana templates: all 6 ACTIVE on Solana Devnet (free) and mainnet ----------
-- Every option each template offers is wired on-chain (craft/contracts/solana-templates.json)
-- and checked by api/deploy-token.php. gas_estimate = lamports for the rent-exempt mint
-- and token accounts of the largest option set + 2 signatures, measured with live
-- getMinimumBalanceForRentExemption via simulateTransaction on Devnet and mainnet
-- (2026-12-12; Devnet and mainnet match). Mainnet fees are the tier price in SOL.
INSERT INTO available_contracts
  (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path,
   deployment_cost_estimate, gas_estimate, status, training_guide_text)
SELECT * FROM (
  SELECT n.chain_id, s.tier_id, s.template_id, s.contract_code, '{}' AS form_options, '' AS bytecode_path, '' AS abi_path,
         IF(n.is_testnet = 1, 'Free (devnet SOL)', s.cost_label) AS deployment_cost_estimate,
         s.gas_estimate, 'ACTIVE' AS status,
         IF(n.is_testnet = 1,
            JSON_OBJECT('steps', JSON_ARRAY('Get free Devnet SOL at faucet.solana.com', CONCAT('Create your ', s.label, ' on Solana Devnet'), 'View it on Solana Explorer (devnet)')),
            JSON_OBJECT('steps', JSON_ARRAY(CONCAT('Create your ', s.label, ' on Solana'), 'View it on Solana Explorer', 'Add liquidity on Raydium or Orca'))) AS training_guide_text
  FROM (SELECT 'BASIC' AS tier_id, 'BASIC_SPL_TOKEN' AS template_id, 'SplToken' AS contract_code, 'SPL token' AS label, 2059700 AS gas_estimate, '~0.0021 SOL' AS cost_label
      UNION ALL SELECT 'BASIC',    'BASIC_TOKEN_2022',    'Token2022',         'Token-2022',        3197850, '~0.0032 SOL'
      UNION ALL SELECT 'ADVANCED', 'ADVANCED_SPL_TOKEN',  'SplToken',          'SPL token',         2059700, '~0.0021 SOL'
      UNION ALL SELECT 'ADVANCED', 'ADVANCED_TOKEN_2022', 'Token2022Advanced', 'Token-2022',        3530025, '~0.0035 SOL'
      UNION ALL SELECT 'PREMIUM',  'PREMIUM_SPL_TOKEN',   'SplTokenPremium',   'SPL token',         3568650, '~0.0036 SOL'
      UNION ALL SELECT 'PREMIUM',  'PREMIUM_TOKEN_2022',  'Token2022Premium',  'Token-2022',        4701650, '~0.0047 SOL') AS s
  CROSS JOIN (SELECT id AS chain_id, is_testnet FROM chains WHERE id IN ('SOL', 'SOLDEV') AND chain_type = 'SOLANA') AS n
) AS src
ON DUPLICATE KEY UPDATE
  contract_code = src.contract_code, deployment_cost_estimate = src.deployment_cost_estimate,
  gas_estimate = src.gas_estimate, training_guide_text = src.training_guide_text, status = 'ACTIVE';
