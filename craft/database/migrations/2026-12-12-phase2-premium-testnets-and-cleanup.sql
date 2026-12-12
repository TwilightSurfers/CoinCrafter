-- =============================================================================
-- 2026-12-12-phase2-premium-testnets-and-cleanup.sql  -  Coin Crafter Pro
--
-- Idempotent: safe to run more than once (MySQL 8.x). Run after
-- 2026-12-12-phase1-rpcs-amoy-fees.sql (and after database/seed-data.sql on a
-- fresh install).
--
-- Phase 2:
--   * Honest Premium names: ERC_4626 is a vault-style yield token (not a full
--     ERC-4626 vault), OPENZEPPELIN_GOVERNOR is custom Governor-style code (no
--     OpenZeppelin imports), EverGrow dividends are paid in the token itself.
--   * All 6 Premium EVM templates are ACTIVE and free on the 5 EVM testnets
--     (SEPOLIA, BASESEP, BNBTEST, FUJI, AMOY). Mainnet Premium status is not touched.
--   * Mainnet Premium rows get their real artifact paths and measured gas.
-- =============================================================================

-- --- Honest template names (IDs unchanged) -------------------------------------
UPDATE contract_templates SET name = 'Basic ERC20',
  description = 'ERC-20 with a marketing tax. Owner can mint and burn.'
  WHERE id = 'BASIC_ERC20';
UPDATE contract_templates SET name = 'Vault-Style Yield Token',
  description = 'Yield token: a yield tax fills an in-token pool that holders claim, plus a treasury wallet. Vault-style helpers only, not a full ERC-4626 vault (no underlying-asset deposits or withdrawals).'
  WHERE id = 'ERC_4626';
UPDATE contract_templates SET name = 'EverGrow Dividends',
  description = 'Dividend token: a dividend tax pools tokens in the contract and holders claim their share, paid in the token itself. Plus buyback and marketing taxes.'
  WHERE id = 'EVERGROW_DIVIDENDS';
UPDATE contract_templates SET name = 'On-Chain Governor Token',
  description = 'Governor-style on-chain governance: vote delegation, proposals with a 4% quorum, plus governance and yield taxes. Custom code, not the OpenZeppelin Governor library.'
  WHERE id = 'OPENZEPPELIN_GOVERNOR';
UPDATE contract_templates SET name = 'ERC20Pausable',
  description = 'ERC-20 with owner pause/unpause of transfers, reflection, and marketing tax.'
  WHERE id = 'ERC20PAUSABLE';

-- --- Premium EVM templates: ACTIVE and free on every EVM testnet ---------------
-- Mainnet Premium rows stay COMING_SOON until mainnet Premium is opened on purpose.
-- gas_estimate = measured deploy gas x 1.4, rounded up to 100k (anvil, 2026-12-12):
--   ERC4626Vault 1 232 255, EverGrowDividends 1 574 756, GovernanceYield 1 783 231,
--   OZGovernor 2 078 965, SafeMoonEnhanced 1 607 249, ERC20Pausable 1 462 226.
INSERT INTO available_contracts
  (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path,
   deployment_cost_estimate, gas_estimate, status, training_guide_text)
SELECT * FROM (
  SELECT t.chain_id, 'PREMIUM' AS tier_id, p.template_id, p.contract_code, '{}' AS form_options,
         CONCAT('craft/contracts/evm/bytecode/', p.prefix, '_Bytecode.bin') AS bytecode_path,
         CONCAT('craft/contracts/evm/abi/', p.prefix, '_Abi.json') AS abi_path,
         'Free (testnet)' AS deployment_cost_estimate, p.gas_estimate, 'ACTIVE' AS status,
         JSON_OBJECT('steps', JSON_ARRAY(CONCAT('Test your token on ', c.name), 'Verify it on the testnet block explorer')) AS training_guide_text
  FROM (SELECT 'ERC_4626' AS template_id, 'ERC4626' AS contract_code, 'EVM_Premium_ERC_4626' AS prefix, 1800000 AS gas_estimate
      UNION ALL SELECT 'EVERGROW_DIVIDENDS',    'EverGrowDividends', 'EVM_Premium_EverGrow_Dividends',    2300000
      UNION ALL SELECT 'GOVERNANCE_YIELD',      'GovernanceYield',   'EVM_Premium_Governance_Yield',      2500000
      UNION ALL SELECT 'OPENZEPPELIN_GOVERNOR', 'OZGovernor',        'EVM_Premium_OpenZeppelin_Governor', 3000000
      UNION ALL SELECT 'SAFEMOON_ENHANCED',     'SafeMoonEnhanced',  'EVM_Premium_SafeMoon_Enhanced',     2300000
      UNION ALL SELECT 'ERC20PAUSABLE',         'ERC20Pausable',     'EVM_Premium_ERC20Pausable',         2100000) AS p
  CROSS JOIN (SELECT 'SEPOLIA' AS chain_id UNION ALL SELECT 'BASESEP' UNION ALL SELECT 'BNBTEST'
              UNION ALL SELECT 'FUJI' UNION ALL SELECT 'AMOY') AS t
  JOIN chains c ON c.id = t.chain_id AND c.is_testnet = 1 AND c.chain_type = 'EVM'
) AS src
ON DUPLICATE KEY UPDATE
  contract_code = src.contract_code, bytecode_path = src.bytecode_path, abi_path = src.abi_path,
  deployment_cost_estimate = src.deployment_cost_estimate, gas_estimate = src.gas_estimate,
  status = 'ACTIVE';

-- --- Mainnet Premium rows: real artifacts and gas, status left as-is -----------
UPDATE available_contracts ac
JOIN (SELECT 'ERC_4626' AS template_id, 'ERC4626' AS contract_code, 'EVM_Premium_ERC_4626' AS prefix, 1800000 AS gas_estimate
      UNION ALL SELECT 'EVERGROW_DIVIDENDS',    'EverGrowDividends', 'EVM_Premium_EverGrow_Dividends',    2300000
      UNION ALL SELECT 'GOVERNANCE_YIELD',      'GovernanceYield',   'EVM_Premium_Governance_Yield',      2500000
      UNION ALL SELECT 'OPENZEPPELIN_GOVERNOR', 'OZGovernor',        'EVM_Premium_OpenZeppelin_Governor', 3000000
      UNION ALL SELECT 'SAFEMOON_ENHANCED',     'SafeMoonEnhanced',  'EVM_Premium_SafeMoon_Enhanced',     2300000
      UNION ALL SELECT 'ERC20PAUSABLE',         'ERC20Pausable',     'EVM_Premium_ERC20Pausable',         2100000) AS p ON p.template_id = ac.template_id
JOIN chains c ON c.id = ac.chain_id AND c.is_testnet = 0
SET ac.bytecode_path = CONCAT('craft/contracts/evm/bytecode/', p.prefix, '_Bytecode.bin'),
    ac.abi_path      = CONCAT('craft/contracts/evm/abi/', p.prefix, '_Abi.json'),
    ac.gas_estimate  = p.gas_estimate
WHERE ac.tier_id = 'PREMIUM';
