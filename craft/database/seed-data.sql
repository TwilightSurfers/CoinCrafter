-- =============================================================================
-- seed-data.sql  –  Coin Crafter Pro
-- Run ONCE to populate chains, tiers, contract_templates, available_contracts,
-- and an initial gas_prices seed (stale-dated so estimate-gas.php will refresh
-- from CoinGecko on the first real request).
-- Safe to re-run: uses INSERT IGNORE / ON DUPLICATE KEY UPDATE throughout.
-- MySQL 8.x compatible: uses row-alias syntax instead of deprecated VALUES().
-- =============================================================================

-- ─── CHAINS ───────────────────────────────────────────────────────────────────
INSERT INTO chains (id, name, friendly_text, rpc_url, explorer_url, chain_id_hex, native_token, status, chain_type, is_testnet) VALUES
-- chain_type is always 'EVM' or 'SOLANA'. Testnets are flagged by is_testnet, never by chain_type.
('ETH',       'Ethereum',           'The leading smart contract platform',        'https://ethereum-rpc.publicnode.com',     'https://etherscan.io',        '0x1',     'ETH',  'ACTIVE', 'EVM',    0),
('BNB',       'BNB Smart Chain',    'High-speed, low-fee blockchain',             'https://bsc-dataseed.binance.org/',       'https://bscscan.com',         '0x38',    'BNB',  'ACTIVE', 'EVM',    0),
('POLY',      'Polygon',            'A scalable Ethereum sidechain',              'https://polygon-bor-rpc.publicnode.com',  'https://polygonscan.com',     '0x89',    'POL',  'ACTIVE', 'EVM',    0),
('AVAX',      'Avalanche',          'A fast, eco-friendly blockchain',            'https://api.avax.network/ext/bc/C/rpc',   'https://snowtrace.io',        '0xa86a',  'AVAX', 'ACTIVE', 'EVM',    0),
('BASE',      'Base',               'A secure, low-cost Ethereum L2',             'https://mainnet.base.org',                'https://basescan.org',        '0x2105',  'ETH',  'ACTIVE', 'EVM',    0),
('SOL',       'Solana',             'A high-throughput, low-cost blockchain',     'https://api.mainnet-beta.solana.com',     'https://solscan.io',          '0x0',     'SOL',  'ACTIVE', 'SOLANA', 0),
-- Testnets
('SEPOLIA',   'Sepolia',            'Ethereum Testnet',                           'https://ethereum-sepolia-rpc.publicnode.com', 'https://sepolia.etherscan.io', '0xaa36a7', 'ETH', 'ACTIVE', 'EVM', 1),
('BNBTEST',   'BNB Testnet',        'BNB Smart Chain: BNB Testnet',               'https://bsc-testnet-rpc.publicnode.com',  'https://testnet.bscscan.com', '0x61',    'BNB',  'ACTIVE', 'EVM',    1),
('AMOY',      'Polygon Amoy Testnet', 'Polygon Testnet',                          'https://polygon-amoy-bor-rpc.publicnode.com', 'https://amoy.polygonscan.com', '0x13882', 'POL', 'ACTIVE', 'EVM',    1),
('FUJI',      'Fuji',               'Avalanche Testnet',                          'https://api.avax-test.network/ext/bc/C/rpc','https://testnet.snowtrace.io','0xa869', 'AVAX', 'ACTIVE', 'EVM',    1),
('BASESEP',   'Base Sepolia',       'Base Testnet',                               'https://sepolia.base.org',                'https://sepolia.basescan.org', '0x14a34', 'ETH', 'ACTIVE', 'EVM',    1),
('SOLDEV',    'Solana Devnet',      'Solana Devnet',                              'https://api.devnet.solana.com',           'https://explorer.solana.com', '0x0',     'SOL',  'ACTIVE', 'SOLANA', 1)
AS new_chains
ON DUPLICATE KEY UPDATE
    name              = new_chains.name,
    friendly_text     = new_chains.friendly_text,
    explorer_url      = new_chains.explorer_url,
    native_token      = new_chains.native_token,
    chain_type        = new_chains.chain_type,
    is_testnet        = new_chains.is_testnet,
    status            = new_chains.status;
-- NOTE: rpc_url is intentionally excluded from the UPDATE so admin-edited URLs are kept.
-- RPCs are keyless public endpoints (verified 2026-12-12). The Admin Infura key is applied
-- server-side only (includes/chain-rpc.php); never store it here or send it to the browser.
-- Retired testnets (MUMBAI, BASEGOERLI) are not seeded; migrations keep legacy rows INACTIVE.

-- ─── TIERS ────────────────────────────────────────────────────────────────────
INSERT INTO tiers (id, name, description, platform_fee_usd, status) VALUES
('BASIC',    'Basic',    'Standard token with reflection and marketing tax features.',                                      9.99,  'ACTIVE'),
('ADVANCED', 'Advanced', 'Enhanced reflection token with liquidity, burn, and marketing taxes.',                           19.99, 'ACTIVE'),
('PREMIUM',  'Premium',  'Full-featured governance, yield, dividend, and vault contracts for serious projects.',           49.99, 'ACTIVE')
AS new_tiers
ON DUPLICATE KEY UPDATE
    name              = new_tiers.name,
    description       = new_tiers.description,
    platform_fee_usd  = new_tiers.platform_fee_usd,
    status            = new_tiers.status;

-- ─── CONTRACT TEMPLATES ───────────────────────────────────────────────────────
-- audit_* columns are NULL on purpose: these contracts are custom code and have
-- not been audited by the firms previously listed here.
INSERT INTO contract_templates (id, name, description, audit_firm, audit_date, audit_report_url) VALUES
('BASIC_ERC20',            'Basic ERC20',            'ERC-20 with a marketing tax. Owner can mint and burn.', NULL, NULL, NULL),
('BASIC_REFLECTION_BASIC', 'Basic Reflection',       'Reflection token with liquidity, burn, and marketing taxes.', NULL, NULL, NULL),
('BASIC_SPL_TOKEN',        'SPL Token (Basic)',       'Solana SPL token with transfer, mint, and burn.', NULL, NULL, NULL),
('BASIC_TOKEN_2022',       'Token-2022 (Basic)',      'Solana Token-2022 with transfer fee and metadata extensions.', NULL, NULL, NULL),
('ADVANCED_REFLECTION',    'Advanced Reflection',     'Advanced reflection token with liquidity, burn, and marketing taxes.', NULL, NULL, NULL),
('ADVANCED_SPL_TOKEN',     'SPL Token (Advanced)',   'Advanced Solana SPL token with transfer fee.', NULL, NULL, NULL),
('ADVANCED_TOKEN_2022',    'Token-2022 (Advanced)',  'Token-2022 with transfer fee, confidential transfers, non-transferable.', NULL, NULL, NULL),
('ERC_4626',               'Vault-Style Yield Token', 'Yield token: a yield tax fills an in-token pool that holders claim, plus a treasury wallet. Vault-style helpers only, not a full ERC-4626 vault (no underlying-asset deposits or withdrawals).', NULL, NULL, NULL),
('EVERGROW_DIVIDENDS',     'EverGrow Dividends',     'Dividend token: a dividend tax pools tokens in the contract and holders claim their share, paid in the token itself. Plus buyback and marketing taxes.', NULL, NULL, NULL),
('GOVERNANCE_YIELD',       'Governance + Yield',     'Governance and yield token with treasury and staking wallets.', NULL, NULL, NULL),
('OPENZEPPELIN_GOVERNOR',  'On-Chain Governor Token', 'Governor-style on-chain governance: vote delegation, proposals with a 4% quorum, plus governance and yield taxes. Custom code, not the OpenZeppelin Governor library.', NULL, NULL, NULL),
('SAFEMOON_ENHANCED',      'SafeMoon Enhanced',      'Enhanced SafeMoon reflection with auto-liquidity and marketing tax.', NULL, NULL, NULL),
('ERC20PAUSABLE',          'ERC20Pausable',          'ERC-20 with owner pause/unpause of transfers, reflection, and marketing tax.', NULL, NULL, NULL),
('PREMIUM_SPL_TOKEN',      'SPL Token (Premium)',    'Premium Solana SPL token with governance and yield features.', NULL, NULL, NULL),
('PREMIUM_TOKEN_2022',     'Token-2022 (Premium)',   'Premium Token-2022 with governance, yield, and transfer fee.', NULL, NULL, NULL)
AS new_ct
ON DUPLICATE KEY UPDATE
    name              = new_ct.name,
    description       = new_ct.description,
    audit_firm        = new_ct.audit_firm,
    audit_date        = new_ct.audit_date,
    audit_report_url  = new_ct.audit_report_url;

-- ─── AVAILABLE CONTRACTS ─────────────────────────────────────────────────────
-- gas_estimate: units of gas needed to deploy the contract.
--   BasicERC20     ≈ 1 800 000 gas  (measured from bytecode size ~6 765 bytes)
--   BasicReflection≈ 2 100 000 gas  (measured from bytecode size ~7 549 bytes)
--   Solana tokens  use lamports; gas_estimate = rent-exempt mint + owner token account + tx fees
--                  (SPL 3 510 880, Token-2022 with fee + metadata 6 232 240). Advanced/Premium
--                  Solana templates need custom programs and stay COMING_SOON.
--
-- bytecode_path / abi_path: relative to ABSPATH (i.e. relative to craft/ parent).
-- form_options: stored as JSON string (mirrors the json-options/ file contents).
-- contract_code: short human-readable identifier (not the Solidity source).
-- training_guide_text: JSON object with getting-started tips shown in the PDF.

-- ── EVM chains × Basic tier – Basic ERC20 ────────────────────────────────────

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('ETH', 'BASIC', 'BASIC_ERC20',
 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 '~$5–15', 1800000, 'ACTIVE',
 '{"steps":["Deploy your token","Add liquidity on a DEX","Promote your project"]}')
AS new
ON DUPLICATE KEY UPDATE
    bytecode_path = new.bytecode_path, abi_path = new.abi_path,
    gas_estimate  = new.gas_estimate,  status   = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BNB', 'BASIC', 'BASIC_ERC20',
 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 '~$0.50–2', 1800000, 'ACTIVE',
 '{"steps":["Deploy your token","Add liquidity on PancakeSwap","Promote your project"]}')
AS new
ON DUPLICATE KEY UPDATE
    bytecode_path = new.bytecode_path, abi_path = new.abi_path,
    gas_estimate  = new.gas_estimate,  status   = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('POLY', 'BASIC', 'BASIC_ERC20',
 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 '~$0.10–1', 1800000, 'ACTIVE',
 '{"steps":["Deploy your token","Add liquidity on QuickSwap","Promote your project"]}')
AS new
ON DUPLICATE KEY UPDATE
    bytecode_path = new.bytecode_path, abi_path = new.abi_path,
    gas_estimate  = new.gas_estimate,  status   = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('AVAX', 'BASIC', 'BASIC_ERC20',
 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 '~$1–5', 1800000, 'ACTIVE',
 '{"steps":["Deploy your token","Add liquidity on Trader Joe","Promote your project"]}')
AS new
ON DUPLICATE KEY UPDATE
    bytecode_path = new.bytecode_path, abi_path = new.abi_path,
    gas_estimate  = new.gas_estimate,  status   = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BASE', 'BASIC', 'BASIC_ERC20',
 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 '~$0.50–3', 1800000, 'ACTIVE',
 '{"steps":["Deploy your token","Add liquidity on BaseSwap","Promote your project"]}')
AS new
ON DUPLICATE KEY UPDATE
    bytecode_path = new.bytecode_path, abi_path = new.abi_path,
    gas_estimate  = new.gas_estimate,  status   = new.status;

-- Testnets for Basic ERC20
INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SEPOLIA', 'BASIC', 'BASIC_ERC20', 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 'Free (testnet)', 1800000, 'ACTIVE',
 '{"steps":["Test your token on Sepolia","Verify on Etherscan testnet"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BNBTEST', 'BASIC', 'BASIC_ERC20', 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 'Free (testnet)', 1800000, 'ACTIVE',
 '{"steps":["Test your token on BNB Testnet","Verify on BscScan testnet"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BASESEP', 'BASIC', 'BASIC_ERC20', 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 'Free (testnet)', 1800000, 'ACTIVE',
 '{"steps":["Test your token on Base Sepolia","Verify on Basescan testnet"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('FUJI', 'BASIC', 'BASIC_ERC20', 'BasicERC20', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_ERC20_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_ERC20_Abi.json',
 'Free (testnet)', 1800000, 'ACTIVE',
 '{"steps":["Test your token on Fuji","Verify on Snowtrace testnet"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

-- ── EVM chains × Basic tier – Basic Reflection ───────────────────────────────

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('ETH', 'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 '~$6–18', 2100000, 'ACTIVE',
 '{"steps":["Deploy your reflection token","Add liquidity","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BNB', 'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 '~$0.60–2.50', 2100000, 'ACTIVE',
 '{"steps":["Deploy your reflection token","Add liquidity on PancakeSwap","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('POLY', 'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 '~$0.20–1.50', 2100000, 'ACTIVE',
 '{"steps":["Deploy your reflection token","Add liquidity on QuickSwap","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('AVAX', 'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 '~$1.50–6', 2100000, 'ACTIVE',
 '{"steps":["Deploy your reflection token","Add liquidity on Trader Joe","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BASE', 'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 '~$0.80–3', 2100000, 'ACTIVE',
 '{"steps":["Deploy your reflection token","Add liquidity on BaseSwap","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

-- ── Testnet chains – Basic Reflection (BASIC tier) ──────────────────────────

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SEPOLIA',    'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 'Free (testnet)', 2100000, 'ACTIVE', '{"steps":["Test your reflection token on Sepolia"]}')
AS new ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BNBTEST',    'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 'Free (testnet)', 2100000, 'ACTIVE', '{"steps":["Test your reflection token on BNB Testnet"]}')
AS new ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('FUJI',       'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 'Free (testnet)', 2100000, 'ACTIVE', '{"steps":["Test your reflection token on Fuji"]}')
AS new ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BASESEP',    'BASIC', 'BASIC_REFLECTION_BASIC', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Basic_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Basic_Basic_Reflection_Abi.json',
 'Free (testnet)', 2100000, 'ACTIVE', '{"steps":["Test your reflection token on Base Sepolia"]}')
AS new ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

-- ── Testnet chains – Advanced Reflection (ADVANCED tier) ─────────────────────

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SEPOLIA',    'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 'Free (testnet)', 2100000, 'ACTIVE', '{"steps":["Test your advanced reflection token on Sepolia"]}')
AS new ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BNBTEST',    'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 'Free (testnet)', 2100000, 'ACTIVE', '{"steps":["Test your advanced reflection token on BNB Testnet"]}')
AS new ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('FUJI',       'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 'Free (testnet)', 2100000, 'ACTIVE', '{"steps":["Test your advanced reflection token on Fuji"]}')
AS new ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BASESEP',    'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 'Free (testnet)', 2100000, 'ACTIVE', '{"steps":["Test your advanced reflection token on Base Sepolia"]}')
AS new ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

-- ── EVM chains × Advanced tier – Basic Reflection ────────────────────────────

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('ETH', 'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 '~$6–18', 2100000, 'ACTIVE',
 '{"steps":["Deploy your advanced reflection token","Configure liquidity wallet","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BNB', 'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 '~$0.60–2.50', 2100000, 'ACTIVE',
 '{"steps":["Deploy your advanced reflection token","Add liquidity on PancakeSwap","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('POLY', 'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 '~$0.20–1.50', 2100000, 'ACTIVE',
 '{"steps":["Deploy your advanced reflection token","Add liquidity on QuickSwap","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('AVAX', 'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 '~$1.50–6', 2100000, 'ACTIVE',
 '{"steps":["Deploy your advanced reflection token","Add liquidity on Trader Joe","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('BASE', 'ADVANCED', 'ADVANCED_REFLECTION', 'BasicReflection', '{}',
 'craft/contracts/evm/bytecode/EVM_Advanced_Basic_Reflection_Bytecode.bin',
 'craft/contracts/evm/abi/EVM_Advanced_Basic_Reflection_Abi.json',
 '~$0.80–3', 2100000, 'ACTIVE',
 '{"steps":["Deploy your advanced reflection token","Add liquidity on BaseSwap","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

-- ── Solana × Basic ────────────────────────────────────────────────────────────

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SOL', 'BASIC', 'BASIC_SPL_TOKEN', 'SplToken', '{}', '', '', '~0.0035 SOL', 3510880, 'ACTIVE',
 '{"steps":["Deploy your SPL token","Add to Raydium liquidity pool","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SOL', 'BASIC', 'BASIC_TOKEN_2022', 'Token2022', '{}', '', '', '~0.0062 SOL', 6232240, 'ACTIVE',
 '{"steps":["Deploy your Token-2022","Configure transfer fee","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SOLDEV', 'BASIC', 'BASIC_SPL_TOKEN', 'SplToken', '{}', '', '', 'Free (devnet SOL)', 3510880, 'ACTIVE',
 '{"steps":["Get free Devnet SOL at faucet.solana.com","Create your SPL token on Solana Devnet","View it on Solana Explorer (devnet)"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SOLDEV', 'BASIC', 'BASIC_TOKEN_2022', 'Token2022', '{}', '', '', 'Free (devnet SOL)', 6232240, 'ACTIVE',
 '{"steps":["Get free Devnet SOL at faucet.solana.com","Create your Token-2022 on Solana Devnet","View it on Solana Explorer (devnet)"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

-- ── Solana × Advanced ─────────────────────────────────────────────────────────

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SOL', 'ADVANCED', 'ADVANCED_SPL_TOKEN', 'SplToken', '{}', '', '', '~$0.01', 10000, 'COMING_SOON',
 '{"steps":["Deploy advanced SPL token","Set transfer fee","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SOL', 'ADVANCED', 'ADVANCED_TOKEN_2022', 'Token2022Advanced', '{}', '', '', '~$0.01', 10000, 'COMING_SOON',
 '{"steps":["Deploy Token-2022 with extensions","Configure confidential transfers","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

-- ── Solana × Premium ──────────────────────────────────────────────────────────

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SOL', 'PREMIUM', 'PREMIUM_SPL_TOKEN', 'SplTokenPremium', '{}', '', '', '~$0.02', 15000, 'COMING_SOON',
 '{"steps":["Deploy premium SPL token","Set up governance","Configure yield","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

INSERT INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('SOL', 'PREMIUM', 'PREMIUM_TOKEN_2022', 'Token2022Premium', '{}', '', '', '~$0.02', 15000, 'COMING_SOON',
 '{"steps":["Deploy premium Token-2022","Configure governance and yield","Set transfer fee","Market your token"]}')
AS new
ON DUPLICATE KEY UPDATE gas_estimate = new.gas_estimate, status = new.status;

-- ── Premium EVM contracts: mainnet COMING_SOON (testnets are ACTIVE, below) ──
INSERT IGNORE INTO available_contracts
    (chain_id, tier_id, template_id, contract_code, form_options, bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, status, training_guide_text)
VALUES
('ETH', 'PREMIUM', 'ERC_4626', 'ERC4626', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_ERC_4626_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_ERC_4626_Abi.json', '~$15–40', 1800000, 'COMING_SOON', '{"steps":[]}'),
('ETH', 'PREMIUM', 'EVERGROW_DIVIDENDS', 'EverGrowDividends', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_EverGrow_Dividends_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_EverGrow_Dividends_Abi.json', '~$15–40', 2300000, 'COMING_SOON', '{"steps":[]}'),
('ETH', 'PREMIUM', 'GOVERNANCE_YIELD', 'GovernanceYield', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_Governance_Yield_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_Governance_Yield_Abi.json', '~$20–50', 2500000, 'COMING_SOON', '{"steps":[]}'),
('ETH', 'PREMIUM', 'OPENZEPPELIN_GOVERNOR', 'OZGovernor', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_OpenZeppelin_Governor_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_OpenZeppelin_Governor_Abi.json', '~$20–50', 3000000, 'COMING_SOON', '{"steps":[]}'),
('ETH', 'PREMIUM', 'SAFEMOON_ENHANCED', 'SafeMoonEnhanced', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_SafeMoon_Enhanced_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_SafeMoon_Enhanced_Abi.json', '~$10–30', 2300000, 'COMING_SOON', '{"steps":[]}'),
('ETH', 'PREMIUM', 'ERC20PAUSABLE', 'ERC20Pausable', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_ERC20Pausable_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_ERC20Pausable_Abi.json', '~$8–20', 2100000, 'COMING_SOON', '{"steps":[]}'),
('BNB', 'PREMIUM', 'ERC_4626', 'ERC4626', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_ERC_4626_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_ERC_4626_Abi.json', '~$1–5', 1800000, 'COMING_SOON', '{"steps":[]}'),
('BNB', 'PREMIUM', 'EVERGROW_DIVIDENDS', 'EverGrowDividends', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_EverGrow_Dividends_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_EverGrow_Dividends_Abi.json', '~$1–5', 2300000, 'COMING_SOON', '{"steps":[]}'),
('BNB', 'PREMIUM', 'GOVERNANCE_YIELD', 'GovernanceYield', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_Governance_Yield_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_Governance_Yield_Abi.json', '~$1–5', 2500000, 'COMING_SOON', '{"steps":[]}'),
('BNB', 'PREMIUM', 'OPENZEPPELIN_GOVERNOR', 'OZGovernor', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_OpenZeppelin_Governor_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_OpenZeppelin_Governor_Abi.json', '~$1–5', 3000000, 'COMING_SOON', '{"steps":[]}'),
('BNB', 'PREMIUM', 'SAFEMOON_ENHANCED', 'SafeMoonEnhanced', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_SafeMoon_Enhanced_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_SafeMoon_Enhanced_Abi.json', '~$1–5', 2300000, 'COMING_SOON', '{"steps":[]}'),
('BNB', 'PREMIUM', 'ERC20PAUSABLE', 'ERC20Pausable', '{}', 'craft/contracts/evm/bytecode/EVM_Premium_ERC20Pausable_Bytecode.bin', 'craft/contracts/evm/abi/EVM_Premium_ERC20Pausable_Abi.json', '~$0.50–2', 2100000, 'COMING_SOON', '{"steps":[]}');

-- --- Testnet parity: every ACTIVE contract on a mainnet is also on its testnet ---
-- (BASESEP <- BASE, SEPOLIA <- ETH, BNBTEST <- BNB, FUJI <- AVAX, AMOY <- POLY). INSERT IGNORE on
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
      UNION ALL SELECT 'FUJI', 'AVAX'
      UNION ALL SELECT 'AMOY', 'POLY') AS m
JOIN chains c ON c.id = m.testnet_id
JOIN available_contracts src ON src.chain_id = m.mainnet_id AND src.status = 'ACTIVE'
WHERE src.template_id IS NOT NULL;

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

-- ─── GAS PRICES (Bootstrap seed) ──────────────────────────────────────────────
-- These are intentionally back-dated so estimate-gas.php treats them as stale
-- and immediately fetches fresh prices from CoinGecko on the first request.
-- The gas_price_wei and native_token_price_usd values are conservative fallbacks
-- used only if the CoinGecko API is unreachable.
--
-- Gas prices: default 20 Gwei (20000000000 wei) for EVM; 5000 lamports for Solana.
-- Token prices: conservative round numbers used as last-resort fallback only.
-- INSERT IGNORE: skips any chain_id that already has a row (keeps cron-populated prices intact).
-- estimate-gas.php treats updated_at='2000-01-01' as stale and fetches live prices from CoinGecko.
-- The values here are fallback-only, used when CoinGecko is unreachable.
INSERT IGNORE INTO gas_prices (chain_id, gas_price_wei, native_token_price_usd, updated_at) VALUES
('ETH',        20000000000,  2000.00, '2000-01-01 00:00:00'),
('BNB',         5000000000,   300.00, '2000-01-01 00:00:00'),
('POLY',       30000000000,     0.06, '2000-01-01 00:00:00'),
('AVAX',       25000000000,    20.00, '2000-01-01 00:00:00'),
('BASE',        1000000000,  2000.00, '2000-01-01 00:00:00'),
('SOL',               5000,   100.00, '2000-01-01 00:00:00'),
('SEPOLIA',    20000000000,  2000.00, '2000-01-01 00:00:00'),
('BNBTEST',     5000000000,   300.00, '2000-01-01 00:00:00'),
('FUJI',       25000000000,    20.00, '2000-01-01 00:00:00'),
('BASESEP',     1000000000,  2000.00, '2000-01-01 00:00:00'),
('AMOY',       30000000000,     0.06, '2000-01-01 00:00:00'),
('SOLDEV',            5000,   100.00, '2000-01-01 00:00:00');
