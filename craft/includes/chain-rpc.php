<?php
/**
 * craft/includes/chain-rpc.php
 *
 * Which JSON-RPC URL to use for a chain, on the server and in the browser.
 * Pure functions (no DB) so scripts/tests can load this file directly.
 *
 * - The browser only ever gets a public, keyless URL (cc_public_rpc_url).
 *   The Admin Infura key never leaves the server.
 * - The server uses the Admin Infura key for ETH/SEPOLIA (and any URL that still
 *   carries an Infura placeholder) when one is configured; otherwise it falls back
 *   to the public endpoint, so a missing key never breaks fee verification.
 */

/** Keyless public RPC endpoints, verified live on 2026-12-12 (eth_chainId matched). */
const CC_PUBLIC_RPC_URLS = [
    'ETH'     => 'https://ethereum-rpc.publicnode.com',
    'SEPOLIA' => 'https://ethereum-sepolia-rpc.publicnode.com',
    'POLY'    => 'https://polygon-bor-rpc.publicnode.com',
    'AMOY'    => 'https://polygon-amoy-bor-rpc.publicnode.com',
    'BNBTEST' => 'https://bsc-testnet-rpc.publicnode.com',
];

/** Server-only Infura URLs used when the Admin infura_api_key is set. */
const CC_INFURA_RPC_URLS = [
    'ETH'     => 'https://mainnet.infura.io/v3/',
    'SEPOLIA' => 'https://sepolia.infura.io/v3/',
];

/** Placeholders older seeds and installers wrote into chains.rpc_url. */
const CC_INFURA_PLACEHOLDERS = ['YOUR_INFURA_KEY', '{INFURA_KEY}', 'YOUR_KEY'];

/** RPC hosts that no longer answer (polygon-rpc.com: HTTP 401; data-seed-prebsc: connection reset). */
const CC_DEAD_RPC_MARKERS = ['polygon-rpc.com', 'data-seed-prebsc-'];

function cc_rpc_has_placeholder(string $url): bool {
    foreach (CC_INFURA_PLACEHOLDERS as $placeholder) {
        if (str_contains($url, $placeholder)) {
            return true;
        }
    }
    return false;
}

function cc_rpc_is_dead(string $url): bool {
    foreach (CC_DEAD_RPC_MARKERS as $marker) {
        if (str_contains($url, $marker)) {
            return true;
        }
    }
    return false;
}

/**
 * URL safe to put in public HTML: never a placeholder, a dead host, or an Infura
 * URL (which would carry a key). Empty string when the chain has no public URL.
 */
function cc_public_rpc_url(array $chain): string {
    $url = trim((string) ($chain['rpc_url'] ?? ''));
    $unsafe = $url === '' || cc_rpc_has_placeholder($url) || cc_rpc_is_dead($url) || str_contains($url, 'infura.io');
    if (!$unsafe) {
        return $url;
    }
    return CC_PUBLIC_RPC_URLS[$chain['id'] ?? ''] ?? '';
}

/**
 * URL for server-side calls. Uses the Admin Infura key when it is set and the chain
 * has an Infura endpoint (or a placeholder URL); otherwise the stored URL, or the
 * public endpoint when the stored one is a placeholder or dead.
 */
function cc_server_rpc_url(array $chain, ?string $infuraKey): string {
    $id = (string) ($chain['id'] ?? '');
    $url = trim((string) ($chain['rpc_url'] ?? ''));
    $key = trim((string) $infuraKey);
    if ($key !== '' && preg_match('/^[A-Za-z0-9]{16,64}$/', $key)) {
        if (cc_rpc_has_placeholder($url)) {
            return str_replace(CC_INFURA_PLACEHOLDERS, $key, $url);
        }
        if (isset(CC_INFURA_RPC_URLS[$id])) {
            return CC_INFURA_RPC_URLS[$id] . $key;
        }
    }
    if ($url !== '' && !cc_rpc_has_placeholder($url) && !cc_rpc_is_dead($url)) {
        return $url;
    }
    if (isset(CC_PUBLIC_RPC_URLS[$id])) {
        return CC_PUBLIC_RPC_URLS[$id];
    }
    throw new RuntimeException("No working RPC URL is configured for chain $id");
}
