<?php
/**
 * get-contract-artifacts.php
 * Returns ABI and bytecode for a given EVM contract template.
 * Called by frontend.js when the user selects an EVM contract.
 *
 * GET  /craft/api/get-contract-artifacts.php?template_id=BASIC_ERC20
 */

define('ABSPATH', dirname(__DIR__, 2) . '/');

require_once '../config.php';

header('Content-Type: application/json');
header('Cache-Control: public, max-age=3600'); // ABIs don't change in prod

// Only GET allowed
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$templateId = preg_replace('/[^A-Z0-9_]/', '', strtoupper($_GET['template_id'] ?? ''));
if (empty($templateId)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'template_id is required']);
    exit;
}

// Map template IDs (contract_templates.id in database/seed-data.sql) to artifact file prefixes.
// Basic and Advanced tiers share the same compiled artifact — tier differentiation is
// handled by the DB (gas estimate, cost display) not by the bytecode.
$artifactMap = [
    // Basic / Advanced (same bytecode, different tier rows in DB)
    // Keys must match the template IDs used by create-crypto-token.php and seed-data.sql.
    'BASIC_ERC20'              => 'EVM_Basic_Basic_ERC20',
    'BASIC_REFLECTION_BASIC'   => 'EVM_Basic_Basic_Reflection',
    // Advanced
    'ADVANCED_REFLECTION'      => 'EVM_Advanced_Basic_Reflection',
    // Premium
    'ERC20PAUSABLE'            => 'EVM_Premium_ERC20Pausable',
    'SAFEMOON_ENHANCED'        => 'EVM_Premium_SafeMoon_Enhanced',
    'ERC_4626'                 => 'EVM_Premium_ERC_4626',
    'GOVERNANCE_YIELD'         => 'EVM_Premium_Governance_Yield',
    'OPENZEPPELIN_GOVERNOR'    => 'EVM_Premium_OpenZeppelin_Governor',
    'EVERGROW_DIVIDENDS'       => 'EVM_Premium_EverGrow_Dividends',
];

if (!isset($artifactMap[$templateId])) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => "No artifacts for template: $templateId"]);
    exit;
}

$prefix  = $artifactMap[$templateId];
$abiPath = dirname(__DIR__) . "/contracts/evm/abi/{$prefix}_Abi.json";
$binPath = dirname(__DIR__) . "/contracts/evm/bytecode/{$prefix}_Bytecode.bin";

if (!file_exists($abiPath) || !file_exists($binPath)) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => "Contract artifacts not found for: $templateId"]);
    exit;
}

$abi      = json_decode(file_get_contents($abiPath), true);
$bytecode = '0x' . trim(file_get_contents($binPath));

echo json_encode([
    'success'     => true,
    'template_id' => $templateId,
    'abi'         => $abi,
    'bytecode'    => $bytecode,
]);
