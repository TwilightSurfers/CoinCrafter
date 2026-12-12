<?php
/**
 * craft/includes/tax-limits.php
 *
 * Every bundled EVM contract's constructor reverts when its taxes sum above 25%
 * (require(... <= 2500) in basis points). The form allows up to 10% per tax, so a
 * 4-tax template could reach 40% and revert on-chain after the platform fee was
 * paid. api/deploy-token.php checks the same sum before it quotes a fee, and the
 * page hands these rules to deployment-manager.js (CoinCrafterData.tax_rules).
 *
 * Fields per template mirror the constructor require() in contracts/solidity/*.sol;
 * scripts/tests/tax-and-rpc.test.php fails if they drift apart.
 */

const CC_MAX_TOTAL_TAX_BPS = 2500;

const CC_TEMPLATE_TAX_FIELDS = [
    'BASIC_ERC20'            => ['reflection_tax', 'marketing_tax'],
    'BASIC_REFLECTION_BASIC' => ['reflection_tax', 'liquidity_tax', 'burn_tax', 'marketing_tax'],
    'ADVANCED_REFLECTION'    => ['reflection_tax', 'liquidity_tax', 'burn_tax', 'marketing_tax'],
    'ERC20PAUSABLE'          => ['reflection_tax', 'marketing_tax'],
    'ERC_4626'               => ['yield_tax'],
    'EVERGROW_DIVIDENDS'     => ['dividend_tax', 'buyback_tax', 'marketing_tax'],
    'GOVERNANCE_YIELD'       => ['governance_tax', 'yield_tax'],
    'OPENZEPPELIN_GOVERNOR'  => ['governance_tax', 'yield_tax'],
    'SAFEMOON_ENHANCED'      => ['reflection_tax', 'liquidity_tax', 'burn_tax', 'marketing_tax'],
];

/** Rules for the browser (same numbers the server enforces). */
function cc_tax_rules(): array {
    return ['max_total_bps' => CC_MAX_TOTAL_TAX_BPS, 'fields' => CC_TEMPLATE_TAX_FIELDS];
}

/** "1.5" => 150 basis points. Empty => 0. Anything else (negative, >2 decimals, text) throws. */
function cc_tax_bps($value, string $field): int {
    $raw = trim((string) ($value ?? ''));
    if ($raw === '') {
        return 0;
    }
    if (!preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $raw, $m)) {
        throw new InvalidArgumentException("Invalid $field: use a percentage like 1.5");
    }
    return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
}

/**
 * Throws InvalidArgumentException when the template's taxes sum above 25%.
 * Returns the total in basis points.
 */
function cc_check_total_tax(string $templateId, array $data): int {
    $total = 0;
    $parts = [];
    foreach (CC_TEMPLATE_TAX_FIELDS[$templateId] ?? [] as $field) {
        $bps = cc_tax_bps($data[$field] ?? '', $field);
        $total += $bps;
        if ($bps > 0) {
            $parts[] = str_replace('_', ' ', $field) . ' ' . cc_bps_label($bps);
        }
    }
    if ($total > CC_MAX_TOTAL_TAX_BPS) {
        throw new InvalidArgumentException(sprintf(
            'Total tax is %s (%s). The contract rejects more than %s total; lower your taxes.',
            cc_bps_label($total), implode(' + ', $parts), cc_bps_label(CC_MAX_TOTAL_TAX_BPS)
        ));
    }
    return $total;
}

function cc_bps_label(int $bps): string {
    return rtrim(rtrim(number_format($bps / 100, 2, '.', ''), '0'), '.') . '%';
}
