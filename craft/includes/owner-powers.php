<?php
/**
 * craft/includes/owner-powers.php
 *
 * Owner powers a buyer should know about, shown in the Step 4 form notes and in the
 * PDF guide (api/generate-pdf.php). Pure data and functions: no DB, no globals, so
 * scripts/tests can load this file alone.
 *
 * CC_EVM_OWNER_MINT_TEMPLATES lists every EVM template whose Solidity source has an
 * owner-only "function mint(" (and "function burn(address from, ...)").
 * scripts/tests/owner-mint-disclosure.test.php parses craft/contracts/solidity/*.sol
 * and fails if this list, the form notes or the PDF drift from the contracts.
 */

/** EVM template id => Solidity source with an owner-only mint() and burn(from). */
const CC_EVM_OWNER_MINT_TEMPLATES = [
    'BASIC_ERC20' => 'BasicERC20.sol',
    'BASIC_REFLECTION_BASIC' => 'BasicReflection.sol',
    'ADVANCED_REFLECTION' => 'BasicReflection.sol',
    'ERC20PAUSABLE' => 'ERC20Pausable.sol',
    'ERC_4626' => 'ERC4626Vault.sol',
    'EVERGROW_DIVIDENDS' => 'EverGrowDividends.sol',
    'GOVERNANCE_YIELD' => 'GovernanceYield.sol',
    'OPENZEPPELIN_GOVERNOR' => 'OZGovernor.sol',
    'SAFEMOON_ENHANCED' => 'SafeMoonEnhanced.sol',
];

/** The exact sentence the PDF prints when the owner can mint more tokens. */
const CC_OWNER_MINT_LINE = 'Owner can mint more tokens: the owner wallet can create new tokens at any time and grow the total supply.';
const CC_OWNER_BURN_LINE = "Owner can burn holders' tokens: the owner wallet can burn tokens from any holder's wallet (burn(from, amount)).";

/**
 * Owner-power disclosure lines for one deployment.
 * $chainType: 'EVM' | 'SOLANA'. $options: the stored form_options.
 */
function cc_owner_power_lines(string $chainType, string $templateId, array $options): array {
    $on = fn(string $k) => in_array($options[$k] ?? null, [true, 1, '1', 'on'], true);
    $lines = [];
    if ($chainType === 'EVM') {
        if (isset(CC_EVM_OWNER_MINT_TEMPLATES[$templateId])) {
            $lines[] = CC_OWNER_MINT_LINE;
            $lines[] = CC_OWNER_BURN_LINE;
        }
        if ($templateId === 'ERC20PAUSABLE') {
            $lines[] = 'Owner can pause transfers: while paused, every transfer reverts.';
        }
        return $lines;
    }
    // Solana: the mint authority stays with the deploying wallet unless it was revoked at launch.
    if (!$on('revoke_mint_authority')) {
        $lines[] = CC_OWNER_MINT_LINE . ' (Solana mint authority kept by your wallet.)';
    }
    if ($on('freeze_authority')) {
        $lines[] = "Owner can freeze accounts: your wallet is the freeze authority and can freeze any holder's token account.";
    }
    if ($on('permanent_delegate')) {
        $lines[] = "Owner is a permanent delegate: your wallet can move or burn tokens from any holder's account.";
    }
    if ($on('pausable')) {
        $lines[] = 'Owner can pause the token: your wallet can pause all transfers, mints and burns.';
    }
    return $lines;
}
