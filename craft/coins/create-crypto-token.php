<?php
/**
 * /craft/coins/create-crypto-token.php - Version 3.0.2
 * Refactored to eliminate dependency on get-contract-data.php.
 * Uses static blockchain and contract options, loads form options from JSON files, and retains database queries for chains, tiers, and wallet settings.
 * Renders token creation interface with two-column form layout (evergrow_form.html) and tooltips (mock-7.html).
 * Located in /craft/coins/, uses MySQL 8.0.41-32 and PHP 8.2.28.
 * Fixes: Corrected Font Awesome integrity, added jQuery, fixed form_options loading.
 */

define('ABSPATH', dirname(__DIR__, 2) . '/');

/**
 * Include required classes and configuration
 */
require_once '../config.php';
require_once '../classes/InputSanitizer.php';
require_once '../classes/SecurityManager.php';
require_once '../classes/CSRFProtection.php';

session_start();

// Cache buster: force fresh local assets on every load during development
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
$v = time();

/**
 * Initialize PDO connection for chain, tier, and wallet data
 */
$pdo = new PDO(
    "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

/**
 * Fetch chain data for JavaScript (retained for CoinCrafterData)
 */
$stmt = $pdo->prepare("SELECT id, name, friendly_text, rpc_url, native_token, chain_type, is_testnet, explorer_url, chain_id_hex FROM chains WHERE status = 'ACTIVE' ORDER BY name");
$stmt->execute();
$chainsForJS = $stmt->fetchAll(PDO::FETCH_ASSOC);
// One casing everywhere: 'EVM' | 'SOLANA'. Solana stays visible but disabled until rebuilt.
foreach ($chainsForJS as &$chain) {
    $chain['chain_type'] = strtoupper((string) $chain['chain_type']) === 'SOLANA' ? 'SOLANA' : 'EVM';
    $chain['is_testnet'] = (bool) $chain['is_testnet'];
    $chain['coming_soon'] = $chain['chain_type'] === 'SOLANA';
}
unset($chain);

/**
 * Fetch tiers for dropdown
 */
$stmt = $pdo->prepare("SELECT id, name, description, platform_fee_usd FROM tiers WHERE status = 'ACTIVE' ORDER BY platform_fee_usd ASC");
$stmt->execute();
$tiersArray = $stmt->fetchAll(PDO::FETCH_ASSOC);

/**
 * Fetch wallet settings and Infura key from secure_settings
 */
$security = new SecurityManager();
$stmt = $pdo->prepare("SELECT setting_key, setting_value FROM secure_settings WHERE setting_key IN ('fees_wallet_evm', 'donation_wallet_evm', 'fees_wallet_solana', 'donation_wallet_solana', 'infura_api_key')");
$stmt->execute();
$walletSettings = [];
$infuraApiKey   = '';
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    try {
        $decrypted = $security->decryptData($row['setting_value']);
        if ($row['setting_key'] === 'infura_api_key') {
            $infuraApiKey = $decrypted;
        } else {
            $walletSettings[$row['setting_key']] = $decrypted;
        }
    } catch (Exception $e) {
        error_log("Failed to decrypt setting {$row['setting_key']}: " . $e->getMessage(), 3, __DIR__ . '/../storage/logs/error.log');
        if ($row['setting_key'] === 'infura_api_key') {
            // Stored plain (cron uses it raw) — use value directly
            $infuraApiKey = $row['setting_value'];
        }
    }
}

// Replace placeholder in any chain RPC URLs that reference Infura
if (!empty($infuraApiKey)) {
    foreach ($chainsForJS as &$chain) {
        $chain['rpc_url'] = str_replace('YOUR_INFURA_KEY', $infuraApiKey, $chain['rpc_url']);
    }
    unset($chain);
}

/**
 * Generate CSRF token for form security
 */
$csrfToken = CSRFProtection::generateToken();

/**
 * Define contract-to-JSON file mapping for 15 contracts
 */
$contractJsonMap = [
    'BASIC_ERC20' => 'EVM_Basic_Basic_ERC20.json',
    'BASIC_REFLECTION_BASIC' => 'EVM_Basic_Basic_Reflection.json',
    'BASIC_SPL_TOKEN' => 'Solana_Basic_SPL_Token.json',
    'BASIC_TOKEN_2022' => 'Solana_Basic_Token_2022.json',
    'ADVANCED_REFLECTION' => 'EVM_Advanced_Basic_Reflection.json',
    'ADVANCED_SPL_TOKEN' => 'Solana_Advanced_SPL_Token.json',
    'ADVANCED_TOKEN_2022' => 'Solana_Advanced_Token_2022.json',
    'ERC_4626' => 'EVM_Premium_ERC_4626.json',
    'EVERGROW_DIVIDENDS' => 'EVM_Premium_EverGrow_Dividends.json',
    'GOVERNANCE_YIELD' => 'EVM_Premium_Governance_Yield.json',
    'OPENZEPPELIN_GOVERNOR' => 'EVM_Premium_OpenZeppelin_Governor.json',
    'SAFEMOON_ENHANCED' => 'EVM_Premium_SafeMoon_Enhanced.json',
    'ERC20PAUSABLE' => 'EVM_Premium_ERC20Pausable.json',
    'PREMIUM_SPL_TOKEN' => 'Solana_Premium_SPL_Token.json',
    'PREMIUM_TOKEN_2022' => 'Solana_Premium_Token_2022.json'
];

/**
 * Load ALL form options for all contracts
 */
$allFormOptions = [];
foreach ($contractJsonMap as $contractId => $jsonFile) {
    $jsonPath = ABSPATH . 'craft/contracts/json-options/' . $jsonFile;
    if (file_exists($jsonPath)) {
        $formOptions = json_decode(file_get_contents($jsonPath), true);
        if ($formOptions) {
            $allFormOptions[$contractId] = $formOptions;
        } else {
            error_log("Failed to decode JSON for contract $contractId at $jsonPath", 3, __DIR__ . '/../storage/logs/error.log');
        }
    } else {
        error_log("JSON file not found for contract $contractId at $jsonPath", 3, __DIR__ . '/../storage/logs/error.log');
    }
}

/**
 * Initialize CoinCrafterData for frontend
 */
$CoinCrafterData = [
    'csrf_token' => $csrfToken,
    'wallets' => [
        'fees' => [
            'evm' => $walletSettings['fees_wallet_evm'] ?? '0x0000000000000000000000000000000000000000',
            'solana' => $walletSettings['fees_wallet_solana'] ?? '11111111111111111111111111111111'
        ],
        'donation' => [
            'evm' => $walletSettings['donation_wallet_evm'] ?? '0x0000000000000000000000000000000000000000',
            'solana' => $walletSettings['donation_wallet_solana'] ?? '11111111111111111111111111111111'
        ]
    ],
    'chains' => array_column($chainsForJS, null, 'id'),
    'tiers' => array_column($tiersArray, null, 'id'),
    'apiEndpoints' => [
        'validate' => '/craft/api/validate-config.php',
        'estimate' => '/craft/api/estimate-gas.php',
        'deploy' => '/craft/api/deploy-token.php',
        'contract' => '/craft/api/get-contract-artifacts.php',
        'error' => '/craft/api/translate-error.php',
        'pdf' => '/craft/api/generate-pdf.php'
    ],
    'form_options' => $allFormOptions,
    'contract_templates' => [
        'BASIC_ERC20' => ['name' => 'Basic ERC20', 'tier' => 'Basic', 'platform' => 'EVM'],
        'BASIC_REFLECTION_BASIC' => ['name' => 'Basic Reflection', 'tier' => 'Basic', 'platform' => 'EVM'],
        'BASIC_SPL_TOKEN' => ['name' => 'SPL Token', 'tier' => 'Basic', 'platform' => 'Solana'],
        'BASIC_TOKEN_2022' => ['name' => 'Token-2022', 'tier' => 'Basic', 'platform' => 'Solana'],
        'ADVANCED_REFLECTION' => ['name' => 'Basic Reflection', 'tier' => 'Advanced', 'platform' => 'EVM'],
        'ADVANCED_SPL_TOKEN' => ['name' => 'SPL Token', 'tier' => 'Advanced', 'platform' => 'Solana'],
        'ADVANCED_TOKEN_2022' => ['name' => 'Token-2022', 'tier' => 'Advanced', 'platform' => 'Solana'],
        'ERC_4626' => ['name' => 'ERC-4626', 'tier' => 'Premium', 'platform' => 'EVM'],
        'EVERGROW_DIVIDENDS' => ['name' => 'EverGrow Dividends', 'tier' => 'Premium', 'platform' => 'EVM'],
        'GOVERNANCE_YIELD' => ['name' => 'Governance + Yield', 'tier' => 'Premium', 'platform' => 'EVM'],
        'OPENZEPPELIN_GOVERNOR' => ['name' => 'OpenZeppelin Governor', 'tier' => 'Premium', 'platform' => 'EVM'],
        'SAFEMOON_ENHANCED' => ['name' => 'SafeMoon Enhanced', 'tier' => 'Premium', 'platform' => 'EVM'],
        'ERC20PAUSABLE' => ['name' => 'ERC20Pausable', 'tier' => 'Premium', 'platform' => 'EVM'],
        'PREMIUM_SPL_TOKEN' => ['name' => 'SPL Token', 'tier' => 'Premium', 'platform' => 'Solana'],
        'PREMIUM_TOKEN_2022' => ['name' => 'Token-2022', 'tier' => 'Premium', 'platform' => 'Solana']
    ]
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Coin Crafter Pro - Cryptocurrency Token Creation Platform Version 1.4</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-yEPZ7jP9S0QKiUQ0m3jjsO4ProIW7wvR9gXkI7JOGa2XVsw53Yke2bsdkBbjmmiX" crossorigin="anonymous">
    <link href="https://fonts.googleapis.com/css2?family=Arvo:wght@400;700&family=Lato:wght@400&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css" integrity="sha512-Evv84Mr4kqVGRNSgIGL/F/aIDqQb7xQ2vcrdIwxfjThSH8CSR7PBEakCr51Ck+w+/U6swU2Im1vVX0SVk9ABhg==" crossorigin="anonymous" referrerpolicy="no-referrer" />
    <style>
        body {
            font-family: 'Lato', sans-serif;
            background-color: #f8f9fa;
        }
        h1, .accordion-button {
            font-family: 'Arvo', serif;
        }
        .accordion-button:not(.collapsed) {
            color: #007bff;
            background-color: #e7f1ff;
        }
        .progress {
            height: 1.5rem;
            margin-bottom: 1rem;
        }
        .accordion-flush .accordion-item {
            border-bottom: 1px solid #dee2e6;
        }
        .card-selectable {
            cursor: pointer;
            overflow: hidden;
            position: relative;
            transition: border-color 0.2s;
        }
        .card-selectable:hover {
            border-color: #007bff;
        }
        .card-selected {
            border: 2px solid #007bff;
            background-color: #e7f1ff;
        }
        .tier-bg-icon {
            position: absolute;
            bottom: -6px;
            right: 6px;
            font-size: 4.5rem;
            opacity: 0.07;
            transform: rotate(-20deg);
            transition: transform 0.3s ease, font-size 0.3s ease, opacity 0.3s ease;
            pointer-events: none;
            line-height: 1;
        }
        .card-selectable:hover .tier-bg-icon,
        .card-selected .tier-bg-icon {
            transform: rotate(0deg);
            font-size: 5.5rem;
            opacity: 0.13;
        }
        .card-text {
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .stepper {
            display: flex;
            justify-content: space-between;
            margin-bottom: 1.5rem;
            padding: 0;
            list-style: none;
        }
        .stepper li {
            flex: 1;
            text-align: center;
            position: relative;
        }
        .stepper li .step-circle {
            width: 30px;
            height: 30px;
            line-height: 30px;
            border-radius: 50%;
            background-color: #e9ecef;
            color: #6c757d;
            display: inline-block;
            margin-bottom: 0.5rem;
            transition: background-color 0.3s ease, color 0.3s ease;
        }
        .stepper li.active .step-circle {
            background-color: #007bff;
            color: #fff;
        }
        .stepper li .step-label {
            font-size: 0.9rem;
            color: #6c757d;
        }
        .stepper li.active .step-label {
            color: #007bff;
        }
        .stepper li::after {
            content: '';
            position: absolute;
            top: 14px;
            left: 50%;
            width: 100%;
            height: 2px;
            background-color: #e9ecef;
            z-index: -1;
        }
        .stepper li.active::after {
            background-color: #007bff;
        }
        .stepper li:last-child::after {
            content: none;
        }
        .stepper li.completed .step-circle {
            background-color: #28a745;
            color: #fff;
        }
        .stepper li.completed .step-circle i {
            line-height: 30px;
        }
        .stepper li .step-circle i {
            font-size: 14px;
            transition: opacity 0.2s ease;
        }
        @keyframes blink {
            0%, 100% { border-color: #007bff; box-shadow: 0 0 0 0.2rem rgba(0, 123, 255, 0.25); }
            50% { border-color: transparent; box-shadow: none; }
        }
        .blink-checkbox {
            animation: blink 1s ease-in-out 3;
        }
        @keyframes stepPulse {
            0%, 100% {
                box-shadow: 0 0 5px rgba(0, 123, 255, 0.5), 0 0 10px rgba(0, 123, 255, 0.3), 0 0 15px rgba(0, 123, 255, 0.1);
                transform: scale(1);
            }
            50% {
                box-shadow: 0 0 10px rgba(0, 123, 255, 0.8), 0 0 20px rgba(0, 123, 255, 0.5), 0 0 30px rgba(0, 123, 255, 0.3);
                transform: scale(1.05);
            }
        }
        .stepper li:nth-child(6).active .step-circle {
            animation: stepPulse 2.5s ease-in-out infinite;
        }
        .stepper li:nth-child(6).step-final.active .step-circle {
            animation: stepPulseGreen 2.5s ease-in-out infinite;
        }
        @keyframes stepPulseGreen {
            0%, 100% {
                box-shadow: 0 0 5px rgba(40, 167, 69, 0.5), 0 0 10px rgba(40, 167, 69, 0.3), 0 0 15px rgba(40, 167, 69, 0.1);
                transform: scale(1);
            }
            50% {
                box-shadow: 0 0 10px rgba(40, 167, 69, 0.8), 0 0 20px rgba(40, 167, 69, 0.5), 0 0 30px rgba(40, 167, 69, 0.3);
                transform: scale(1.05);
            }
        }
        .disabled-donation {
            opacity: 0.5;
            pointer-events: none;
            filter: grayscale(50%);
        }
        .disabled-donation .badge {
            opacity: 0.6;
        }
        input[type="range"]:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        input[type="range"]:disabled::-webkit-slider-thumb {
            cursor: not-allowed;
        }
        input[type="range"]:disabled::-moz-range-thumb {
            cursor: not-allowed;
        }
        input:disabled {
            background-color: #e9ecef !important;
            opacity: 0.7 !important;
            cursor: not-allowed !important;
        }
        .stepper-container {
            position: sticky;
            top: 0;
            z-index: 1020;
            background: #fff;
            padding: 15px 0 20px 0;
            margin-bottom: 1.5rem;
            border-bottom: 1px solid #dee2e6;
            border-bottom-left-radius: 7px;
            border-bottom-right-radius: 7px;
            border-top-left-radius: 7px;
            border-top-right-radius: 7px;
            box-shadow:
                0 2px 4px rgba(0,0,0,0.03),
                0 4px 8px rgba(0,0,0,0.02);
            transition: box-shadow 0.2s ease;
        }
        .stepper-container.scrolled {
            box-shadow:
                0 4px 8px rgba(0,0,0,0.06),
                0 8px 16px rgba(0,0,0,0.04),
                0 12px 24px rgba(0,0,0,0.02);
        }
        .stepper-container .stepper {
            margin-bottom: 1rem;
            max-width: none;
        }
        .stepper-container .progress {
            margin-bottom: 0;
            width: 100%;
            max-width: 100%;
            margin-left: auto;
            margin-right: auto;
        }
        .progress-wrapper {
            display: flex;
            justify-content: center;
            width: 100%;
            max-width: 100%;
        }
        .progress-wrapper .progress {
            width: 100%;
            max-width: 100%;
        }
        /* ── Selection info bar ─────────────────────────────── */
        .selection-info-bar {
            display: flex;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
            gap: 0.35rem 0.5rem;
            padding: 0.55rem 0 0 0;
            margin-top: 0.55rem;
            border-top: 1px solid #f0f2f5;
        }
        .info-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.3rem;
            padding: 0.2rem 0.65rem;
            border-radius: 50px;
            border: 1.5px solid #e9ecef;
            background: #f8f9fa;
            font-size: 0.76rem;
            color: #adb5bd;
            transition: background 0.25s ease, border-color 0.25s ease, color 0.25s ease;
            white-space: nowrap;
        }
        .info-chip.is-set {
            border-color: #007bff;
            background: #e7f1ff;
            color: #004ea8;
        }
        .info-chip-label {
            font-weight: 700;
            font-size: 0.68rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            opacity: 0.7;
        }
        .info-chip.is-set .info-chip-label { opacity: 1; }
        .info-chip-sep {
            color: #ced4da;
            font-size: 0.65rem;
        }
        @media (max-width: 575px) {
            .info-chip-sep { display: none; }
            .info-chip { font-size: 0.72rem; }
        }
        /* ─────────────────────────────────────────────────── */
        .stepper-container::before {
            content: '';
            position: absolute;
            bottom: 0;
            left: 0;
            right: 0;
            height: 1px;
            background: linear-gradient(90deg,
                transparent 0%,
                rgba(0,0,0,0.05) 20%,
                rgba(0,0,0,0.05) 80%,
                transparent 100%
            );
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-dark" style="background-color:#0d6efd;">
        <div class="container">
            <span class="navbar-brand fw-bold fs-4">
                <i class="fas fa-coins"></i> Coin Crafter Pro
            </span>
            <span class="text-white-50 small">Cryptocurrency Token Creation Platform</span>
        </div>
    </nav>
    <div class="container my-5">
        <h1 class="text-center mb-4" id="pageTitle"><i class="fa-regular fa-paper-plane"></i> Create Your Token</h1>
        <h3 class="text-center mb-4">Ready to begin your journey to a successful cryptocurrency project?</h3>
        <div class="alert alert-primary text-center mb-4" role="alert">
            <i class="fa-solid fa-check"></i> Start below to choose from dozens of potential token combinations.
        </div>
    </div>

    <div class="stepper-container">
        <div class="container">
            <ol class="stepper" id="progressStepper">
                <li data-step="1"><span class="step-circle">1</span><div class="step-label">Chain</div></li>
                <li data-step="2"><span class="step-circle">2</span><div class="step-label">Tier</div></li>
                <li data-step="3"><span class="step-circle">3</span><div class="step-label">Contract</div></li>
                <li data-step="4"><span class="step-circle">4</span><div class="step-label">Configure</div></li>
                <li data-step="5"><span class="step-circle">5</span><div class="step-label">Terms</div></li>
                <li data-step="6"><span class="step-circle">6</span><div class="step-label">Deploy</div></li>
                <li data-step="7"><span class="step-circle">7</span><div class="step-label">Results</div></li>
            </ol>
            <div class="progress-wrapper">
                <div class="progress" role="progressbar" aria-label="Token Creation Progress" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100">
                    <div class="progress-bar bg-primary" id="progressBar" style="width: 0%;">Select Blockchain</div>
                </div>
            </div>

            <div class="selection-info-bar" id="selectionInfoBar">
                <div class="info-chip" id="infoChipChain">
                    <i id="infoChainIcon" class="fas fa-link"></i>
                    <span class="info-chip-label">Chain</span>
                    <span id="infoChainValue">—</span>
                </div>
                <span class="info-chip-sep"><i class="fas fa-chevron-right"></i></span>
                <div class="info-chip" id="infoChipTier">
                    <i id="infoTierIcon" class="fas fa-layer-group"></i>
                    <span class="info-chip-label">Tier</span>
                    <span id="infoTierValue">—</span>
                </div>
                <span class="info-chip-sep"><i class="fas fa-chevron-right"></i></span>
                <div class="info-chip" id="infoChipContract">
                    <i class="fas fa-file-contract"></i>
                    <span class="info-chip-label">Contract</span>
                    <span id="infoContractValue">—</span>
                </div>
                <span class="info-chip-sep"><i class="fas fa-chevron-right"></i></span>
                <div class="info-chip" id="infoChipToken">
                    <i class="fas fa-coins"></i>
                    <span class="info-chip-label">Token</span>
                    <span id="infoTokenValue">—</span>
                </div>
            </div>
        </div>
    </div>

    <div class="container">
        <div class="accordion accordion-flush" id="tokenCreatorAccordion">
            <div class="accordion-item" data-step="1">
                <h2 class="accordion-header">
                    <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#step1" aria-expanded="true" aria-controls="step1">
                        Step 1: Select Blockchain
                    </button>
                </h2>
                <div id="step1" class="accordion-collapse collapse show" data-bs-parent="#tokenCreatorAccordion">
                    <div class="accordion-body">
                        <div class="row">
                            <div class="col-md-12 mb-3">
                                <select class="form-select" id="chainSelect" data-bs-toggle="tooltip" title="Choose a blockchain thoughtfully; research fees and compatibility">
                                    <option value="" disabled selected>Select a blockchain...</option>
                                    <?php foreach ([false => 'Live Chains', true => 'Test Nets'] as $isTestnet => $groupLabel): ?>
                                    <optgroup label="<?php echo $groupLabel; ?>">
                                        <?php foreach ($chainsForJS as $chain): ?>
                                            <?php if ($chain['is_testnet'] !== (bool) $isTestnet) continue; ?>
                                            <option value="<?php echo htmlspecialchars($chain['id']); ?>"<?php echo $chain['coming_soon'] ? ' disabled' : ''; ?>>
                                                <?php echo htmlspecialchars($chain['name'] . ': ' . $chain['friendly_text']); ?><?php echo $chain['coming_soon'] ? ' (coming soon)' : ''; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                    <?php endforeach; ?>
                                </select>
                                <p class="text-muted mt-2" id="chainDescription">Select a blockchain to proceed.</p>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-12 text-center">
                                <button class="btn btn-primary continue-btn d-none" id="continueStep1" data-next-step="2">Continue</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="accordion-item" data-step="2">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#step2" aria-expanded="false" aria-controls="step2">
                        Step 2: Select Tier
                    </button>
                </h2>
                <div id="step2" class="accordion-collapse collapse" data-bs-parent="#tokenCreatorAccordion">
                    <div class="accordion-body">
                        <?php
                        $tierIcons = ['BASIC' => 'fa-coins', 'ADVANCED' => 'fa-rocket', 'PREMIUM' => 'fa-crown'];
                        ?>
                        <div class="row">
                            <?php foreach ($tiersArray as $index => $tier): ?>
                                <div class="col-md-4 mb-4">
                                    <div class="card card-selectable tier-<?php echo strtolower($tier['id']); ?>"
                                         data-tier="<?php echo htmlspecialchars($tier['id']); ?>"
                                         data-price="<?php echo htmlspecialchars($tier['platform_fee_usd']); ?>">
                                        <div class="card-body">
                                            <h5 class="card-title"><?php echo htmlspecialchars($tier['name']); ?></h5>
                                            <p class="card-text"><?php echo htmlspecialchars($tier['description']); ?></p>
                                            <div class="mt-2">
                                                <span class="badge bg-success fs-6">$<?php echo number_format((float)$tier['platform_fee_usd'], 2); ?> USD</span>
                                                <small class="text-muted ms-1">platform fee</small>
                                            </div>
                                            <input type="radio" name="tier" value="<?php echo htmlspecialchars($tier['id']); ?>" class="d-none" id="tier<?php echo $index; ?>">
                                            <i class="fas <?php echo $tierIcons[$tier['id']] ?? 'fa-star'; ?> tier-bg-icon"></i>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="row">
                            <div class="col-12 text-center">
                                <button class="btn btn-outline-secondary back-btn" data-prev-step="1">Back</button>
                                <button class="btn btn-primary continue-btn d-none" id="continueStep2" data-next-step="3">Continue</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="accordion-item" data-step="3">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#step3" aria-expanded="false" aria-controls="step3">
                        Step 3: Select Contract
                    </button>
                </h2>
                <div id="step3" class="accordion-collapse collapse" data-bs-parent="#tokenCreatorAccordion">
                    <div class="accordion-body">
                        <div class="row">
                            <div class="col-md-12 mb-3">
                                <select class="form-select" id="contractSelect" data-bs-toggle="tooltip" title="Select a contract to view details.">
                                    <option value="" disabled selected>Select a contract</option>
                                </select>
                                <p class="text-muted mt-2" id="contractHelper">Select a contract to view details.</p>
                                <p class="text-muted mt-2">
                                    <a href="#" id="contractSourceLink">View Contract Source</a>
                                    <a href="#" id="auditReportLink" style="display:none">View Audit Report</a>
                                </p>
                                <p class="text-muted mt-2">Estimated Gas Fee & Deployment Cost: <span id="gasEstimate">Select a contract to view</span></p>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-12 text-center">
                                <button class="btn btn-outline-secondary back-btn" data-prev-step="2">Back</button>
                                <button class="btn btn-primary continue-btn d-none" id="continueStep3" data-next-step="4">Continue</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="accordion-item" data-step="4">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#step4" aria-expanded="false" aria-controls="step4">
                        Step 4: Configure Token
                    </button>
                </h2>
                <div id="step4" class="accordion-collapse collapse" data-bs-parent="#tokenCreatorAccordion">
                    <div class="accordion-body">
                        <form id="tokenConfigForm" novalidate>
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                            <div class="row">
                                <div class="col-12 mb-4" id="dynamicFormContainer">
                                    <!-- Form rendered by frontend.js using CoinCrafterData.form_options -->
                                </div>
                                <div class="col-12 text-center">
                                    <button class="btn btn-outline-secondary back-btn" data-prev-step="3">Back</button>
                                    <button type="button" class="btn btn-primary continue-btn d-none" id="continueStep4" data-next-step="5">Continue</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="accordion-item" data-step="5">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#step5" aria-expanded="false" aria-controls="step5">
                        Step 5: Terms & Conditions
                    </button>
                </h2>
                <div id="step5" class="accordion-collapse collapse" data-bs-parent="#tokenCreatorAccordion">
                    <div class="accordion-body">
                        <form id="termsForm" novalidate>
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                            <div class="row">
                                <div class="col-12 mb-3">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" id="termsCheck" required
                                               data-bs-toggle="tooltip" data-bs-placement="top"
                                               title="You must agree to the terms to create a token"
                                               aria-describedby="termsCheckError">
                                        <label class="form-check-label" for="termsCheck">
                                            I agree to the <a href="https://coincrafterpro.com/terms-and-conditions/" target="_blank">terms and conditions</a>.
                                        </label>
                                        <div id="termsCheckError" class="invalid-feedback">You must agree to the terms.</div>
                                    </div>
                                    <div class="form-check mt-2">
                                        <input class="form-check-input" type="radio" name="donationSupport" id="supportYes" value="yes">
                                        <label class="form-check-label" for="supportYes">Yes! I support Coin Crafter</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="donationSupport" id="supportNo" value="no" checked>
                                        <label class="form-check-label" for="supportNo">No. (Thanks anyways!)</label>
                                    </div>
                                </div>
                                <div class="row donation-controls disabled-donation">
                                    <div class="col-md-6 mb-3">
                                        <p class="text-muted mt-4 donation-info">
                                            Let Coin Crafter be your <b>first hodler!</b> (use this option) I want to support Coin Crafter!
                                            Estimated donation: <span class="badge bg-primary" id="donationAmount">0</span>
                                            of: <span class="badge bg-dark" id="tokenName">Token</span>
                                            project: <span class="badge bg-dark" id="tokenNameDisplay">Token</span>
                                            which is: <span class="badge bg-warning text-dark" id="donationPercentDisplay">0</span>%
                                            of <span class="badge bg-dark" id="tokenInitialSupplyAmt">0</span> which is the indicated total supply.
                                            <small>*This donation will occur as a post-deployment transfer, which must be approved in MetaMask. The donation transfer incurs a small additional gas fee.</small>
                                        </p>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label for="donationPercent" class="form-label">Donation (%)</label>
                                        <input type="range" class="form-range" id="donationPercent" name="donationPercent"
                                               min="0.01" max="1" step="0.01" value="0" disabled
                                               data-bs-toggle="tooltip" data-bs-placement="top"
                                               title="Donation percentage (0.01% to 1% Maximum)"
                                               aria-describedby="donationPercentError">
                                        <div id="donationPercentError" class="invalid-feedback">Select a donation percentage.</div>
                                    </div>
                                </div>
                                <div class="col-md-6"></div>
                                <div class="col-md-6 text-center mb-3">
                                    <button type="button" class="btn btn-primary" id="continueTerms"><i class="fa-solid fa-check"></i>&nbsp;&nbsp;Continue</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="accordion-item" data-step="6">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#step6" aria-expanded="false" aria-controls="step6">
                        Step 6: Deploy Token
                    </button>
                </h2>
                <div id="step6" class="accordion-collapse collapse" data-bs-parent="#tokenCreatorAccordion">
                    <div class="accordion-body">
                        <div class="row">
                            <div class="col-12 mb-4">
                                <p>You're ready to deploy your token! Connect your wallet, then confirm the transaction to launch your token on the selected blockchain.</p>
                            </div>
                            <div class="col-12 mb-4">
                                <div id="deploymentProgress" class="d-none">
                                    <label for="deployProgressBar" class="form-label">Deployment Progress</label>
                                    <div class="progress">
                                        <div class="progress-bar progress-bar-striped progress-bar-animated" id="deployProgressBar" role="progressbar" style="width: 0%" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
                                    </div>
                                    <small class="text-muted" id="deployProgressText">Preparing...</small>
                                </div>
                            </div>
                            <div class="col-12 text-center">
                                <button class="btn btn-outline-primary me-2" id="connectMetaMask" disabled>Connect MetaMask</button>
                                <button class="btn btn-outline-primary me-2" id="connectPhantom" disabled>Connect Phantom</button>
                                <button class="btn btn-primary" id="deployToken" disabled>Deploy Token</button>
                                <button class="btn btn-outline-secondary back-btn" data-prev-step="5">Back</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="accordion-item" data-step="7">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#step7" aria-expanded="false" aria-controls="step7">
                        Step 7: Results
                    </button>
                </h2>
                <div id="step7" class="accordion-collapse collapse" data-bs-parent="#tokenCreatorAccordion">
                    <div class="accordion-body">
                        <div class="row">
                            <div class="col-12 mb-4">
                                <p>Deployment results will appear here after the token is successfully deployed.</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="container my-5">
            <h3 class="mt-4"><i class="fa-regular fa-comments"></i> Want us to support even more contracts?</h3>
            <p><a href="https://coincrafterpro.com/contact-us/" target="_blank" title="Chat with Coin Crafter">Contact us</a> to share your ideas. Our contact page includes our email, Telegram, and Twitter info. After you launch, be sure to <a title="Coin Listing Library" href="https://memecoinpump.online/coin-library/" target="_blank">promote your coin online.</a></p>
        </div>
    </div>

    <div class="modal fade" id="deploymentSuccessModal" tabindex="-1" aria-labelledby="deploymentSuccessModalLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-xl">
            <div class="modal-content">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title" id="deploymentSuccessModalLabel">
                        <i class="fas fa-check-circle me-2"></i>
                        Token Successfully Created!
                    </h5>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="card border-success mb-3">
                                <div class="card-header bg-light">
                                    <h6 class="mb-0"><i class="fas fa-coins me-2"></i>Your New Token</h6>
                                </div>
                                <div class="card-body">
                                    <div class="token-info">
                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Token Name:</label>
                                            <p class="mb-1" id="deployedTokenName">Loading...</p>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Symbol:</label>
                                            <p class="mb-1" id="deployedTokenSymbol">Loading...</p>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Total Supply:</label>
                                            <p class="mb-1" id="deployedTokenSupply">Loading...</p>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Blockchain:</label>
                                            <p class="mb-1" id="deployedChainName">Loading...</p>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Contract Address:</label>
                                            <div class="input-group">
                                                <input type="text" class="form-control" id="deployedContractAddress" readonly>
                                                <button class="btn btn-outline-secondary" type="button" id="copyAddressBtn" data-bs-toggle="tooltip" title="Copy Address">
                                                    <i class="fas fa-copy"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="card border-info mb-3">
                                <div class="card-header bg-light">
                                    <h6 class="mb-0"><i class="fas fa-receipt me-2"></i>Cost Breakdown</h6>
                                </div>
                                <div class="card-body">
                                    <div class="cost-breakdown">
                                        <div class="d-flex justify-content-between mb-2">
                                            <span>Platform Fee:</span>
                                            <strong id="deployedPlatformFee">$0.00</strong>
                                        </div>
                                        <div class="d-flex justify-content-between mb-2">
                                            <span>Gas Fees:</span>
                                            <strong id="deployedGasFees">$0.00</strong>
                                        </div>
                                        <div class="d-flex justify-content-between mb-2" id="donationRow" style="display: none;">
                                            <span>Donation:</span>
                                            <strong id="deployedDonation">$0.00</strong>
                                        </div>
                                        <hr>
                                        <div class="d-flex justify-content-between">
                                            <span class="fw-bold">Total Cost:</span>
                                            <strong class="text-success" id="deployedTotalCost">$0.00</strong>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card border-primary mb-3">
                                <div class="card-header bg-light">
                                    <h6 class="mb-0"><i class="fas fa-rocket me-2"></i>Quick Actions</h6>
                                </div>
                                <div class="card-body">
                                    <div class="d-grid gap-2">
                                        <a href="#" id="explorerLink" class="btn btn-outline-primary" target="_blank" rel="noopener">
                                            <i class="fas fa-external-link-alt me-2"></i>
                                            View on <span id="explorerName">Block Explorer</span>
                                        </a>
                                        <button type="button" class="btn btn-outline-success" id="addToMetaMaskBtn" style="display: none;">
                                            <i class="fab fa-ethereum me-2"></i>
                                            Add Token to MetaMask
                                        </button>
                                        <button type="button" class="btn btn-outline-warning" id="addToPhantomBtn" style="display: none;">
                                            <i class="fas fa-ghost me-2"></i>
                                            Add Token to Phantom
                                        </button>
                                        <button type="button" class="btn btn-outline-info" id="downloadTrainingBtn">
                                            <i class="fas fa-download me-2"></i>
                                            Download Training Guide
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <div class="card border-warning mb-3">
                                <div class="card-header bg-light">
                                    <h6 class="mb-0"><i class="fas fa-share-alt me-2"></i>Share Your Success</h6>
                                </div>
                                <div class="card-body">
                                    <div class="mb-3">
                                        <label class="form-label">Share Message:</label>
                                        <textarea class="form-control" id="shareMessage" rows="3" readonly></textarea>
                                    </div>
                                    <div class="d-grid gap-2">
                                        <button type="button" class="btn btn-outline-primary" id="copyShareBtn">
                                            <i class="fas fa-copy me-2"></i>
                                            Copy Share Message
                                        </button>
                                        <div class="btn-group" role="group">
                                            <a href="#" id="shareTwitter" class="btn btn-outline-info" target="_blank">
                                                <i class="fab fa-twitter me-1"></i>
                                                Twitter
                                            </a>
                                            <a href="#" id="shareLinkedIn" class="btn btn-outline-primary" target="_blank">
                                                <i class="fab fa-linkedin me-1"></i>
                                                LinkedIn
                                            </a>
                                            <a href="#" id="shareTelegram" class="btn btn-outline-success" target="_blank">
                                                <i class="fab fa-telegram me-1"></i>
                                                Telegram
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="card border-secondary">
                                <div class="card-header bg-light">
                                    <h6 class="mb-0"><i class="fas fa-list-check me-2"></i>What's Next?</h6>
                                </div>
                                <div class="card-body">
                                    <div class="next-steps">
                                        <ol class="mb-0">
                                            <li class="mb-2">Download and read your training guide</li>
                                            <li class="mb-2">Add your token to your wallet</li>
                                            <li class="mb-2">Create liquidity pools on DEXs</li>
                                            <li class="mb-2">Consider locking liquidity and tokens</li>
                                            <li class="mb-2">Share your token with the community</li>
                                            <li class="mb-0">Monitor your token's performance</li>
                                        </ol>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="mt-3">
                        <div class="accordion" id="transactionAccordion">
                            <div class="accordion-item">
                                <h2 class="accordion-header" id="transactionHeading">
                                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#transactionCollapse" aria-expanded="false" aria-controls="transactionCollapse">
                                        <i class="fas fa-info-circle me-2"></i>
                                        Transaction Details
                                    </button>
                                </h2>
                                <div id="transactionCollapse" class="accordion-collapse collapse" aria-labelledby="transactionHeading" data-bs-parent="#transactionAccordion">
                                    <div class="accordion-body">
                                        <div class="row">
                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label fw-bold">Deployment Transaction:</label>
                                                    <div class="input-group">
                                                        <input type="text" class="form-control" id="deploymentTxHash" readonly>
                                                        <button class="btn btn-outline-secondary" type="button" id="copyTxHashBtn">
                                                            <i class="fas fa-copy"></i>
                                                        </button>
                                                    </div>
                                                </div>
                                                <div class="mb-3">
                                                    <label class="form-label fw-bold">Block Number:</label>
                                                    <p class="mb-0" id="deploymentBlockNumber">Loading...</p>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="mb-3" id="donationTxRow" style="display: none;">
                                                    <label class="form-label fw-bold">Donation Transaction:</label>
                                                    <div class="input-group">
                                                        <input type="text" class="form-control" id="donationTxHash" readonly>
                                                        <button class="btn btn-outline-secondary" type="button" id="copyDonationTxBtn">
                                                            <i class="fas fa-copy"></i>
                                                        </button>
                                                    </div>
                                                </div>
                                                <div class="mb-3">
                                                    <label class="form-label fw-bold">Deployed At:</label>
                                                    <p class="mb-0" id="deploymentTimestamp">Loading...</p>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="row" id="constructorArgsRow" style="display: none;">
                                            <div class="col-12">
                                                <div class="mb-0">
                                                    <label class="form-label fw-bold">
                                                        Constructor Arguments (ABI-encoded)
                                                        <span class="badge bg-secondary ms-1" data-bs-toggle="tooltip" title="Paste this into Etherscan's 'Constructor Arguments' field when verifying your contract source code.">?</span>
                                                    </label>
                                                    <div class="input-group">
                                                        <input type="text" class="form-control font-monospace" id="constructorArgsValue" readonly>
                                                        <button class="btn btn-outline-secondary" type="button" id="copyConstructorArgsBtn" data-bs-toggle="tooltip" title="Copy for Etherscan verification">
                                                            <i class="fas fa-copy"></i> Copy
                                                        </button>
                                                    </div>
                                                    <div class="form-text"><small><i class="fas fa-info-circle"></i> Use this when verifying your contract on Etherscan / BscScan / Polygonscan.</small></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-primary" id="createAnotherTokenBtn">
                        <i class="fas fa-plus me-2"></i>
                        Create Another Token
                    </button>
                    <button type="button" class="btn btn-success" data-bs-dismiss="modal">
                        <i class="fas fa-check me-2"></i>
                        Awesome! I'm Done
                    </button>
                </div>
            </div>
        </div>
    </div>
    <div class="modal fade" id="deploymentErrorModal" tabindex="-1" aria-labelledby="deploymentErrorModalLabel" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title" id="deploymentErrorModalLabel">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        Deployment Failed
                    </h5>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger" role="alert">
                        <h6 class="alert-heading">What Happened?</h6>
                        <p class="mb-0" id="errorPlainEnglish">An error occurred during token deployment.</p>
                    </div>
                    <div class="card border-warning mb-3">
                        <div class="card-header bg-light">
                            <h6 class="mb-0"><i class="fas fa-tools me-2"></i>How to Fix This</h6>
                        </div>
                        <div class="card-body">
                            <p id="errorSuggestedAction">Please check your settings and try again.</p>
                            <div id="commonSolutions">
                                <h6>Common Solutions:</h6>
                                <ul>
                                    <li>Ensure you have sufficient funds for gas fees</li>
                                    <li>Check that your wallet is connected to the correct network</li>
                                    <li>Try increasing gas price if network is congested</li>
                                    <li>Verify all token parameters are valid</li>
                                </ul>
                            </div>
                        </div>
                    </div>
                    <div class="accordion" id="errorAccordion">
                        <div class="accordion-item">
                            <h2 class="accordion-header" id="errorHeading">
                                <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#errorCollapse" aria-expanded="false" aria-controls="errorCollapse">
                                    <i class="fas fa-code me-2"></i>
                                    Technical Details
                                </button>
                            </h2>
                            <div id="errorCollapse" class="accordion-collapse collapse" aria-labelledby="errorHeading" data-bs-parent="#errorAccordion">
                                <div class="accordion-body">
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Error Code:</label>
                                        <p class="mb-1 font-monospace" id="errorCode">UNKNOWN</p>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Error Type:</label>
                                        <span class="badge bg-secondary" id="errorType">UNKNOWN</span>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Raw Error Message:</label>
                                        <pre class="bg-light p-2 small" id="rawErrorMessage">Loading...</pre>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-bold">Transaction Hash:</label>
                                        <p class="mb-1 font-monospace" id="failedTxHash">N/A</p>
                                    </div>
                                    <div class="mb-0">
                                        <label class="form-label fw-bold">Occurred At:</label>
                                        <p class="mb-0" id="errorTimestamp">Loading...</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" id="contactSupportBtn">
                        <i class="fas fa-life-ring me-2"></i>
                        Contact Support
                    </button>
                    <button type="button" class="btn btn-warning" id="retryDeploymentBtn">
                        <i class="fas fa-redo me-2"></i>
                        Try Again
                    </button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>
                        Close
                    </button>
                </div>
            </div>
        </div>
    </div>
    <div class="modal fade" id="pdfDownloadModal" tabindex="-1" aria-labelledby="pdfDownloadModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-sm">
            <div class="modal-content">
                <div class="modal-header">
                    <h6 class="modal-title" id="pdfDownloadModalLabel">
                        <i class="fas fa-file-pdf me-2"></i>
                        Generating Training Guide
                    </h6>
                </div>
                <div class="modal-body text-center">
                    <div class="spinner-border text-primary mb-3" role="status">
                        <span class="visually-hidden">Loading...</span>
                    </div>
                    <p class="mb-0">Creating your personalized training guide...</p>
                    <small class="text-muted">This may take a few seconds</small>
                </div>
            </div>
        </div>
    </div>
    <div class="toast-container position-fixed top-0 end-0 p-3">
        <div id="successToast" class="toast align-items-center text-white bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body">
                    <i class="fas fa-check-circle me-2"></i>
                    <span id="successToastMessage">Action completed successfully!</span>
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
        <div id="errorToast" class="toast align-items-center text-white bg-danger border-0" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body">
                    <i class="fas fa-exclamation-circle me-2"></i>
                    <span id="errorToastMessage">An error occurred!</span>
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
        <div id="infoToast" class="toast align-items-center text-white bg-info border-0" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body">
                    <i class="fas fa-info-circle me-2"></i>
                    <span id="infoToastMessage">Information update</span>
                </div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.slim.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.9/dist/js/bootstrap.bundle.min.js" integrity="sha384-WyOxWvTyr1QaMPfiPJSv76iReVthorl5uWlFtZPyK0IEB0hGzo9y5Bp9mYanr8Bu" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/ethers@6.17.0/dist/ethers.umd.min.js" integrity="sha384-lApM4ELRuFNT7NgNqnXB2zFWgSDdhVvmnOHov2DPJz/2zuNpZImXBeklFr18ilvi" crossorigin="anonymous"></script>
    <!-- Solana is disabled ("coming soon") until the mint flow is rebuilt with the
         Phantom wallet adapter. Its CDN scripts are intentionally not loaded:
         @solana/spl-token ships no IIFE bundle, so that script tag 404'd. -->
    <script src="/craft/assets/js/frontend.js?v=<?php echo $v; ?>"></script>
    <script src="/craft/assets/js/deployment-manager.js?v=<?php echo $v; ?>"></script>
    <script>
        /**
         * Populate contract select options with filtering by chain and tier
         */
        document.addEventListener('DOMContentLoaded', function() {
            const contractOptions = [
                { value: 'BASIC_ERC20',            text: 'Basic ERC20',           tier: 'BASIC',    platform: 'EVM' },
                { value: 'BASIC_REFLECTION_BASIC',  text: 'Basic Reflection',      tier: 'BASIC',    platform: 'EVM' },
                { value: 'BASIC_SPL_TOKEN',          text: 'SPL Token',             tier: 'BASIC',    platform: 'Solana' },
                { value: 'BASIC_TOKEN_2022',         text: 'Token-2022',            tier: 'BASIC',    platform: 'Solana' },
                { value: 'ADVANCED_REFLECTION',      text: 'Advanced Reflection',   tier: 'ADVANCED', platform: 'EVM' },
                { value: 'ADVANCED_SPL_TOKEN',       text: 'SPL Token (Advanced)',  tier: 'ADVANCED', platform: 'Solana' },
                { value: 'ADVANCED_TOKEN_2022',      text: 'Token-2022 (Advanced)', tier: 'ADVANCED', platform: 'Solana' },
                { value: 'ERC_4626',                 text: 'ERC-4626',              tier: 'PREMIUM',  platform: 'EVM' },
                { value: 'EVERGROW_DIVIDENDS',       text: 'EverGrow Dividends',    tier: 'PREMIUM',  platform: 'EVM' },
                { value: 'GOVERNANCE_YIELD',         text: 'Governance + Yield',    tier: 'PREMIUM',  platform: 'EVM' },
                { value: 'OPENZEPPELIN_GOVERNOR',    text: 'OpenZeppelin Governor', tier: 'PREMIUM',  platform: 'EVM' },
                { value: 'SAFEMOON_ENHANCED',        text: 'SafeMoon Enhanced',     tier: 'PREMIUM',  platform: 'EVM' },
                { value: 'ERC20PAUSABLE',            text: 'ERC20Pausable',         tier: 'PREMIUM',  platform: 'EVM' },
                { value: 'PREMIUM_SPL_TOKEN',        text: 'SPL Token (Premium)',   tier: 'PREMIUM',  platform: 'Solana' },
                { value: 'PREMIUM_TOKEN_2022',       text: 'Token-2022 (Premium)',  tier: 'PREMIUM',  platform: 'Solana' }
            ];

            window.updateContractOptions = function updateContractOptions() {
                const $contractSelect = $('#contractSelect');
                const selectedChain = $('#chainSelect').val();
                const selectedTier = $('input[name="tier"]:checked').val();
                const selectedChainType = window.CoinCrafterData.chains[selectedChain]?.chain_type;
                $contractSelect.empty().append('<option value="" disabled selected>Select a contract</option>');
                contractOptions.forEach(option => {
                    if (
                        (selectedChainType === 'SOLANA' && option.platform === 'Solana') ||
                        (selectedChainType === 'EVM' && option.platform === 'EVM')
                    ) {
                        if (!selectedTier || option.tier === selectedTier) {
                            $contractSelect.append(`<option value="${option.value}">${option.text}</option>`);
                        }
                    }
                });
                $('#contractHelper').text($contractSelect.find('option').length - 1 + ' contract(s) available.');
                const selectedContract = $contractSelect.val();
                const contractData = selectedContract ? window.CoinCrafterData.contract_templates[selectedContract] : null;
                const auditUrl = contractData?.audit_report_url || '';
                $('#auditReportLink').attr('href', auditUrl || '#').toggle(!!auditUrl);
            }

            $('#chainSelect').on('change', window.updateContractOptions);
            $('input[name="tier"]').on('change', window.updateContractOptions);

            window.CoinCrafterData = <?php echo json_encode($CoinCrafterData); ?>;
            window.currentStep = 1;

            if (typeof window.coinCrafterFrontend === 'undefined') {
                window.coinCrafterFrontend = new CoinCrafterFrontend();
            }
            if (typeof window.deploymentManager === 'undefined') {
                window.deploymentManager = new DeploymentManager();
            }

            // Prevent browser scroll-position restoration and always start at top
            if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
            window.scrollTo(0, 0);

            // Set scroll-padding-top so all scroll operations account for the sticky stepper
            const stepperEl = document.querySelector('.stepper-container');
            if (stepperEl) {
                document.documentElement.style.scrollPaddingTop = (stepperEl.offsetHeight + 12) + 'px';
            }

            // Initialize Bootstrap tooltips
            const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
            tooltipTriggerList.forEach(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl));
        });
    </script>
</body>
</html>