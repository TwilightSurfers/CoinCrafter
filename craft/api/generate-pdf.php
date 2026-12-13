<?php
/**
 * PDF Training Guide Generation API
 * Creates personalized training PDFs for token creators
 *
 * Features:
 * - Contract-specific guidance
 * - Chain-specific instructions
 * - User data personalization (anti-sharing)
 * - Next steps and tool recommendations
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/owner-powers.php';

// mPDF comes from Composer (craft/composer.json -> craft/vendor/).
$composerAutoload = CRAFT_ROOT . 'vendor/autoload.php';
if (!is_file($composerAutoload)) {
    error_log('generate-pdf: vendor/autoload.php missing; run composer install in craft/');
    cc_json_error(503, 'PDF generation is not available right now');
}
require_once $composerAutoload;

// Set headers for PDF download
// Same-origin only: no CORS headers (see api/estimate-gas.php).

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

try {
    // Get and decode JSON input
    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Invalid JSON data');
    }

    // Validate CSRF token
    if (!CSRFProtection::validateToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $data['csrf_token'] ?? '')) {
        cc_json_error(403, 'Invalid CSRF token');
    }

    // Get deployment ID
    $deploymentId = intval($data['deployment_id'] ?? 0);
    if ($deploymentId <= 0) {
        throw new Exception('Valid deployment_id is required');
    }
    if (!cc_owns_deployment($deploymentId) && !cc_is_admin()) {
        cc_json_error(403, 'Not authorized for this deployment');
    }

    // Generate and serve PDF
    $pdfData = generateTrainingPDF($pdo, $deploymentId);

    // Set PDF headers
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $pdfData['filename'] . '"');
    header('Content-Length: ' . strlen($pdfData['content']));
    header('Cache-Control: private, no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    echo $pdfData['content'];

} catch (Exception $e) {
    error_log("PDF Generation Error: " . $e->getMessage());

    // Return JSON error for AJAX calls
    header('Content-Type: application/json');
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'error_code' => 'PDF_GENERATION_ERROR'
    ]);
}

/**
 * Generate training PDF for deployment
 */
function generateTrainingPDF($pdo, $deploymentId) {
    // Get deployment details
    $deployment = getDeploymentDetails($pdo, $deploymentId);

    if (!$deployment) {
        throw new Exception('Deployment not found');
    }

    if ($deployment['status'] !== 'SUCCESS') {
        throw new Exception('PDF can only be generated for successful deployments');
    }

    // Create mPDF instance
    $mpdf = new \Mpdf\Mpdf([
        'mode' => 'utf-8',
        'format' => 'A4',
        'orientation' => 'P',
        'margin_left' => 15,
        'margin_right' => 15,
        'margin_top' => 16,
        'margin_bottom' => 16,
        'margin_header' => 9,
        'margin_footer' => 9,
        'tempDir' => CRAFT_ROOT . 'storage/temp'
    ]);

    // Set PDF metadata
    $mpdf->SetTitle($deployment['token_name'] . ' Training Guide');
    $mpdf->SetAuthor('Coin Crafter Pro');
    $mpdf->SetSubject('Token Launch Training Guide');
    $mpdf->SetKeywords($deployment['token_name'] . ', ' . $deployment['token_symbol'] . ', cryptocurrency, token');

    // Generate PDF content
    $htmlContent = generatePDFContent($deployment);

    // Write HTML to PDF
    $mpdf->WriteHTML($htmlContent);

    // Generate filename
    $filename = sanitizeFilename($deployment['token_name']) . '_' .
                $deployment['token_symbol'] . '_Training_Guide.pdf';

    return [
        'content' => $mpdf->Output('', 'S'), // Return as string
        'filename' => $filename
    ];
}

/**
 * Get deployment details with related data
 */
function getDeploymentDetails($pdo, $deploymentId) {
    $stmt = $pdo->prepare("
        SELECT d.*, c.name as chain_name, c.chain_type, c.explorer_url,
               t.name as tier_name, t.platform_fee_usd,
               ct.name as template_name, ct.description as template_description
        FROM deployments d
        JOIN chains c ON d.chain_id = c.id
        JOIN tiers t ON d.tier_id = t.id
        JOIN contract_templates ct ON d.template_id = ct.id
        WHERE d.id = ?
    ");

    $stmt->execute([$deploymentId]);
    $deployment = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($deployment) {
        $deployment['form_options'] = json_decode($deployment['form_options'], true);
    }

    return $deployment;
}

/**
 * Generate complete PDF HTML content
 */
function generatePDFContent($deployment) {
    $chainType = strtoupper((string) $deployment['chain_type']) === 'SOLANA' ? 'solana' : 'evm';

    $html = '<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        ' . getPDFStyles() . '
    </style>
</head>
<body>
    ' . generateHeader($deployment) . '
    ' . generateDeploymentSummary($deployment) . '
    ' . generateOwnerPowersSection($deployment) . '
    ' . generateContractSpecificGuidance($deployment) . '
    ' . generateChainSpecificGuidance($deployment, $chainType) . '
    ' . generateNextStepsSection($deployment, $chainType) . '
    ' . generateToolsAndResources($deployment, $chainType) . '
    ' . generateSecurityGuidance($deployment) . '
    ' . generatePersonalizationFooter($deployment) . '
</body>
</html>';

    return $html;
}

/**
 * PDF Styles
 */
function getPDFStyles() {
    return '
        body {
            font-family: Arial, sans-serif;
            line-height: 1.6;
            color: #333;
            margin: 0;
            padding: 0;
        }

        .header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 20px;
            text-align: center;
            margin-bottom: 30px;
        }

        .header h1 {
            margin: 0;
            font-size: 28px;
            font-weight: bold;
        }

        .header .subtitle {
            font-size: 16px;
            margin-top: 10px;
            opacity: 0.9;
        }

        .section {
            margin-bottom: 25px;
            padding: 15px;
            border-left: 4px solid #667eea;
            background: #f8f9fa;
        }

        .section h2 {
            color: #667eea;
            margin-top: 0;
            margin-bottom: 15px;
            font-size: 20px;
        }

        .section h3 {
            color: #495057;
            margin-bottom: 10px;
            font-size: 16px;
        }

        .deployment-summary {
            background: #e3f2fd;
            border-left-color: #2196f3;
        }

        .warning-box {
            background: #fff3cd;
            border: 1px solid #ffeaa7;
            border-radius: 5px;
            padding: 15px;
            margin: 15px 0;
        }

        .warning-box strong {
            color: #856404;
        }

        .success-box {
            background: #d4edda;
            border: 1px solid #c3e6cb;
            border-radius: 5px;
            padding: 15px;
            margin: 15px 0;
        }

        .info-box {
            background: #d1ecf1;
            border: 1px solid #bee5eb;
            border-radius: 5px;
            padding: 15px;
            margin: 15px 0;
        }

        .step-list {
            counter-reset: step-counter;
            list-style: none;
            padding-left: 0;
        }

        .step-list li {
            counter-increment: step-counter;
            margin-bottom: 15px;
            padding-left: 40px;
            position: relative;
        }

        .step-list li::before {
            content: counter(step-counter);
            position: absolute;
            left: 0;
            top: 0;
            background: #667eea;
            color: white;
            width: 25px;
            height: 25px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 12px;
        }

        .contract-address {
            font-family: monospace;
            background: #f1f3f4;
            padding: 8px;
            border-radius: 4px;
            word-break: break-all;
        }

        .cost-breakdown {
            border-collapse: collapse;
            width: 100%;
            margin: 15px 0;
        }

        .cost-breakdown th,
        .cost-breakdown td {
            border: 1px solid #dee2e6;
            padding: 8px 12px;
            text-align: left;
        }

        .cost-breakdown th {
            background: #f8f9fa;
            font-weight: bold;
        }

        .footer {
            margin-top: 40px;
            padding: 20px;
            background: #f8f9fa;
            border-radius: 5px;
            font-size: 12px;
            color: #6c757d;
            text-align: center;
        }

        .personalization {
            border-top: 1px solid #dee2e6;
            padding-top: 10px;
            margin-top: 10px;
        }
    ';
}

/**
 * Generate PDF header
 */
function generateHeader($deployment) {
    return '
    <div class="header">
        <h1>' . htmlspecialchars($deployment['token_name']) . ' (' . htmlspecialchars($deployment['token_symbol']) . ')</h1>
        <div class="subtitle">
            Complete Token Launch Training Guide<br>
            Generated on ' . date('F j, Y \a\t g:i A') . '
        </div>
    </div>';
}

/**
 * Generate deployment summary section
 */
function generateDeploymentSummary($deployment) {
    $totalCost = floatval($deployment['platform_fee_usd']);
    $donationAmount = 0;

    if ($deployment['donation_tokens'] > 0) {
        $donationAmount = $deployment['donation_tokens'] / pow(10, $deployment['form_options']['decimals'] ?? 18);
    }

    return '
    <div class="section deployment-summary">
        <h2>🎉 Deployment Summary</h2>

        <div class="success-box">
            <strong>Congratulations!</strong> Your token has been successfully deployed to the ' .
            htmlspecialchars($deployment['chain_name']) . ' blockchain.
        </div>

        <h3>Token Details</h3>
        <table class="cost-breakdown">
            <tr><th>Token Name</th><td>' . htmlspecialchars($deployment['token_name']) . '</td></tr>
            <tr><th>Symbol</th><td>' . htmlspecialchars($deployment['token_symbol']) . '</td></tr>
            <tr><th>Total Supply</th><td>' . number_format($deployment['form_options']['total_supply']) . '</td></tr>
            <tr><th>Blockchain</th><td>' . htmlspecialchars($deployment['chain_name']) . '</td></tr>
            <tr><th>Contract Type</th><td>' . htmlspecialchars($deployment['template_name']) . '</td></tr>
            <tr><th>Contract Address</th><td><div class="contract-address">' .
                htmlspecialchars($deployment['contract_address']) . '</div></td></tr>
        </table>

        <h3>Cost Breakdown</h3>
        <table class="cost-breakdown">
            <tr><th>Platform Fee</th><td>$' . number_format($deployment['platform_fee_usd'], 2) . '</td></tr>
            <tr><th>Gas Fees</th><td>Paid by you during deployment</td></tr>' .
            ($donationAmount > 0 ? '<tr><th>Donation</th><td>' . number_format($donationAmount) . ' tokens</td></tr>' : '') . '
        </table>
    </div>';
}

/**
 * Owner powers buyers should know about (includes/owner-powers.php). Shown only
 * when the deployed token actually grants them.
 */
function generateOwnerPowersSection($deployment) {
    $chainType = strtoupper((string) $deployment['chain_type']) === 'SOLANA' ? 'SOLANA' : 'EVM';
    $lines = cc_owner_power_lines($chainType, (string) $deployment['template_id'], (array) ($deployment['form_options'] ?? []));
    if (!$lines) {
        return '';
    }
    return '
    <div class="section">
        <h2>Owner Powers (Disclosure)</h2>
        <div class="warning-box">
            <ul>' . implode('', array_map(fn($l) => '<li>' . htmlspecialchars($l) . '</li>', $lines)) . '</ul>
            Share this with your community: these powers are visible to anyone on the block explorer.
        </div>
    </div>';
}

/** Percent string from stored form options ("2.5"), or null when unset. */
function pdfPercent($deployment, string $field): ?string {
    $v = $deployment['form_options'][$field] ?? null;
    return is_scalar($v) && is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') : null;
}

/**
 * Generate contract-specific guidance
 */
function generateContractSpecificGuidance($deployment) {
    $templateId = (string) $deployment['template_id'];
    $guidance = match (true) {
        $templateId === 'BASIC_ERC20' => getBasicERC20Guidance($deployment),
        in_array($templateId, ['BASIC_REFLECTION_BASIC', 'ADVANCED_REFLECTION'], true) => getReflectionTokenGuidance($deployment),
        $templateId === 'SAFEMOON_ENHANCED' => getSafeMoonGuidance($deployment),
        in_array($templateId, ['GOVERNANCE_YIELD', 'OPENZEPPELIN_GOVERNOR'], true) => getGovernanceGuidance($deployment),
        str_ends_with($templateId, '_SPL_TOKEN') => getSPLTokenGuidance($deployment),
        str_ends_with($templateId, '_TOKEN_2022') => getToken2022Guidance($deployment),
        default => getGenericTokenGuidance($deployment),
    };

    return '
    <div class="section">
        <h2>📋 Contract-Specific Guidance</h2>
        ' . $guidance . '
    </div>';
}

/**
 * Basic ERC20 guidance
 */
function getBasicERC20Guidance($deployment) {
    return '
    <p>You have deployed a <strong>Basic ERC20 Token</strong> - the foundation of most cryptocurrency projects.</p>

    <div class="info-box">
        <h3>Key Features of Your Token:</h3>
        <ul>
            <li>Standard ERC20 functionality (transfer, approve, allowance)</li>
            <li>Initial supply of ' . number_format($deployment['form_options']['total_supply']) . ' tokens (the owner can mint more: see Owner Powers)</li>
            <li>Transfer taxes: ' . htmlspecialchars((pdfPercent($deployment, 'reflection_tax') ?? '0') . '% reflection, ' . (pdfPercent($deployment, 'marketing_tax') ?? '0') . '% marketing') . '</li>
            <li>Compatible with standard ERC20 wallets</li>
        </ul>
    </div>';
}

/**
 * Reflection token guidance
 */
function getReflectionTokenGuidance($deployment) {
    $reflectionFee = pdfPercent($deployment, 'reflection_tax') ?? '0';

    return '
    <p>You have deployed a <strong>Reflection Token</strong> with automatic rewards for holders.</p>

    <div class="info-box">
        <h3>How Reflection Works:</h3>
        <ul>
            <li>Every transaction charges a ' . htmlspecialchars($reflectionFee) . '% reflection fee</li>
            <li>This fee is automatically distributed to all token holders</li>
            <li>Holders earn passive income just by holding your token</li>
            <li>No claiming required - tokens appear automatically in wallets</li>
        </ul>
    </div>

    <div class="warning-box">
        <strong>Marketing Tip:</strong> Emphasize the passive income aspect in your marketing.
        Holders literally get rewarded for holding your token!
    </div>';
}

/**
 * Generate chain-specific guidance
 */
function generateChainSpecificGuidance($deployment, $chainType) {
    if ($chainType === 'solana') {
        return getSolanaChainGuidance($deployment);
    } else {
        return getEVMChainGuidance($deployment);
    }
}

/**
 * EVM chain guidance
 */
function getEVMChainGuidance($deployment) {
    $chainName = $deployment['chain_name'];
    $dexInfo = getChainDEXInfo($deployment['chain_id']);

    return '
    <div class="section">
        <h2>🔗 ' . htmlspecialchars($chainName) . ' Chain Guide</h2>

        <h3>Recommended DEXs for ' . htmlspecialchars($chainName) . ':</h3>
        <ul>
            ' . implode('', array_map(function($dex) {
                return '<li><strong>' . $dex['name'] . '</strong> - ' . $dex['description'] . '</li>';
            }, $dexInfo['dexs'])) . '
        </ul>

        <div class="info-box">
            <h3>Creating Liquidity Pools:</h3>
            <ol class="step-list">
                <li>Visit ' . $dexInfo['primary_dex'] . '</li>
                <li>Connect your wallet containing your tokens</li>
                <li>Navigate to "Add Liquidity" or "Create Pool"</li>
                <li>Pair your token with ' . $dexInfo['base_token'] . '</li>
                <li>Add equal value of both tokens (e.g., $1000 each)</li>
                <li>Confirm the transaction</li>
            </ol>
        </div>

        <div class="warning-box">
            <strong>Liquidity Locking Recommended:</strong> Consider locking your liquidity tokens
            using platforms like ' . $dexInfo['lock_platform'] . ' to build investor confidence.
        </div>
    </div>';
}

/**
 * Solana chain guidance
 */
function getSolanaChainGuidance($deployment) {
    return '
    <div class="section">
        <h2>⚡ Solana Chain Guide</h2>

        <h3>Recommended DEXs for Solana:</h3>
        <ul>
            <li><strong>Raydium</strong> - Leading Solana DEX with AMM and liquidity farming</li>
            <li><strong>Orca</strong> - User-friendly DEX with concentrated liquidity</li>
            <li><strong>Jupiter</strong> - Aggregator that finds best prices across DEXs</li>
        </ul>

        <div class="info-box">
            <h3>Creating Liquidity on Raydium:</h3>
            <ol class="step-list">
                <li>Visit raydium.io and connect your Phantom wallet</li>
                <li>Go to "Liquidity" → "Add Liquidity"</li>
                <li>Select your token and pair with SOL or USDC</li>
                <li>Add equal value of both tokens</li>
                <li>Confirm the transaction (low fees on Solana!)</li>
            </ol>
        </div>

        <div class="warning-box">
            <strong>Solana Advantage:</strong> Transaction fees are extremely low (~$0.001),
            making it cost-effective to create and manage liquidity pools.
        </div>
    </div>';
}

/**
 * Generate next steps section
 */
function generateNextStepsSection($deployment, $chainType) {
    return '
    <div class="section">
        <h2>🚀 Next Steps to Success</h2>

        <div class="info-box">
            <h3>Your 30-Day Launch Plan:</h3>
            <ol class="step-list">
                <li><strong>Week 1:</strong> Create liquidity pools and lock liquidity</li>
                <li><strong>Week 2:</strong> Set up social media presence and community</li>
                <li><strong>Week 3:</strong> Apply to CoinGecko and CoinMarketCap</li>
                <li><strong>Week 4:</strong> Launch marketing campaign and partnerships</li>
            </ol>
        </div>

        <h3>Immediate Actions (Next 24 Hours):</h3>
        <ul>
            <li>✅ Add your token to your wallet</li>
            <li>🏊 Create initial liquidity pool with 20-50% of supply</li>
            <li>🔒 Lock liquidity tokens for 6-12 months minimum</li>
            <li>📱 Set up Telegram and Twitter accounts</li>
            <li>🌐 Create a simple website with tokenomics</li>
        </ul>

        <div class="warning-box">
            <strong>Critical:</strong> Do NOT promote your token until you have locked liquidity.
            Investors will check this first!
        </div>
    </div>';
}

/**
 * Generate tools and resources section
 */
function generateToolsAndResources($deployment, $chainType) {
    $tools = getRecommendedTools($chainType);

    return '
    <div class="section">
        <h2>🛠️ Recommended Tools & Resources</h2>

        <h3>Free & Trustworthy Platforms:</h3>
        <ul>
            ' . implode('', array_map(function($tool) {
                return '<li><strong>' . $tool['name'] . '</strong> - ' . $tool['description'] . '</li>';
            }, $tools)) . '
        </ul>

        <div class="info-box">
            <h3>Marketing Essentials:</h3>
            <ul>
                <li><strong>DexTools</strong> - Token tracking and charts</li>
                <li><strong>CoinGecko</strong> - Apply for listing (free)</li>
                <li><strong>CoinMarketCap</strong> - Apply for listing (free)</li>
                <li><strong>Token Sniffer</strong> - Security audit display</li>
            </ul>
        </div>

        <div class="warning-box">
            <strong>Security Note:</strong> Only use the official websites of these platforms.
            Beware of fake sites that might steal your tokens!
        </div>
    </div>';
}

/**
 * Generate security guidance
 */
function generateSecurityGuidance($deployment) {
    return '
    <div class="section">
        <h2>🔐 Security & Best Practices</h2>

        <div class="warning-box">
            <h3>⚠️ Critical Security Reminders:</h3>
            <ul>
                <li><strong>Never share your private keys</strong> - Store them securely offline</li>
                <li><strong>Use hardware wallets</strong> for large amounts</li>
                <li><strong>Verify all contract addresses</strong> before transactions</li>
                <li><strong>Be cautious of impersonators</strong> - scammers target new projects</li>
            </ul>
        </div>

        <h3>Building Investor Confidence:</h3>
        <ul>
            <li>🔒 Lock liquidity for extended periods (6+ months)</li>
            <li>🏛️ Consider multi-signature wallets for team funds</li>
            <li>📋 Publish clear tokenomics and roadmap</li>
            <li>🤝 Be transparent about team and project goals</li>
            <li>📊 Regular community updates and progress reports</li>
        </ul>

        <div class="success-box">
            <strong>Remember:</strong> Your token\'s success depends on community trust.
            Transparency and security build lasting value!
        </div>
    </div>';
}

/**
 * Generate personalization footer
 */
function generatePersonalizationFooter($deployment) {
    $personalData = [
        'deployment_id' => $deployment['id'],
        'contract_address' => $deployment['contract_address'],
        'token_name' => $deployment['token_name'],
        'generation_time' => time(),
        'user_wallet' => $deployment['user_wallet']
    ];

    return '
    <div class="footer">
        <div class="personalization">
            <strong>This personalized guide was generated for:</strong><br>
            Token: ' . htmlspecialchars($deployment['token_name']) . ' (' . htmlspecialchars($deployment['token_symbol']) . ')<br>
            Contract: ' . htmlspecialchars($deployment['contract_address']) . '<br>
            Generated: ' . date('Y-m-d H:i:s T') . '<br>
            Guide ID: ' . hash('sha256', json_encode($personalData)) . '
        </div>

        <p><strong>Coin Crafter Pro</strong> - Professional Token Creation Platform</p>
        <p>This guide contains specific information for your token deployment and should not be shared.</p>
    </div>';
}

/**
 * Get chain-specific DEX information
 */
function getChainDEXInfo($chainId) {
    $dexInfo = [
        'ethereum' => [
            'primary_dex' => 'Uniswap',
            'base_token' => 'ETH',
            'lock_platform' => 'Unicrypt',
            'dexs' => [
                ['name' => 'Uniswap V3', 'description' => 'Most popular DEX with concentrated liquidity'],
                ['name' => 'SushiSwap', 'description' => 'Community-driven DEX with yield farming'],
                ['name' => '1inch', 'description' => 'DEX aggregator for best prices']
            ]
        ],
        'bsc' => [
            'primary_dex' => 'PancakeSwap',
            'base_token' => 'BNB',
            'lock_platform' => 'PinkSale',
            'dexs' => [
                ['name' => 'PancakeSwap V3', 'description' => 'Leading BSC DEX with low fees'],
                ['name' => 'Biswap', 'description' => 'Growing DEX with competitive fees'],
                ['name' => 'ApeSwap', 'description' => 'Community-focused DEX']
            ]
        ],
        'polygon' => [
            'primary_dex' => 'QuickSwap',
            'base_token' => 'POL',
            'lock_platform' => 'Unicrypt',
            'dexs' => [
                ['name' => 'QuickSwap', 'description' => 'Leading Polygon DEX'],
                ['name' => 'SushiSwap', 'description' => 'Cross-chain DEX on Polygon'],
                ['name' => 'Uniswap V3', 'description' => 'Now available on Polygon']
            ]
        ],
        'base' => [
            'primary_dex' => 'Uniswap',
            'base_token' => 'ETH',
            'lock_platform' => 'Unicrypt',
            'dexs' => [
                ['name' => 'Uniswap V3', 'description' => 'Available on Base with low fees'],
                ['name' => 'BaseSwap', 'description' => 'Native Base DEX'],
                ['name' => 'Aerodrome', 'description' => 'Base-native liquidity protocol']
            ]
        ],
        'avalanche' => [
            'primary_dex' => 'Trader Joe',
            'base_token' => 'AVAX',
            'lock_platform' => 'Unicrypt',
            'dexs' => [
                ['name' => 'Trader Joe', 'description' => 'Leading Avalanche DEX'],
                ['name' => 'Pangolin', 'description' => 'Community-driven DEX'],
                ['name' => 'SushiSwap', 'description' => 'Cross-chain presence']
            ]
        ]
    ];

    return $dexInfo[$chainId] ?? $dexInfo['ethereum'];
}

/**
 * Get recommended tools by chain type
 */
function getRecommendedTools($chainType) {
    if ($chainType === 'solana') {
        return [
            ['name' => 'Solscan', 'description' => 'Solana blockchain explorer'],
            ['name' => 'Jupiter', 'description' => 'Token swap aggregator'],
            ['name' => 'Raydium', 'description' => 'Liquidity pools and farming'],
            ['name' => 'Metaplex', 'description' => 'Token metadata management']
        ];
    } else {
        return [
            ['name' => 'Etherscan/BSCScan', 'description' => 'Blockchain explorer and verification'],
            ['name' => 'DexTools', 'description' => 'Trading charts and analytics'],
            ['name' => 'Unicrypt', 'description' => 'Liquidity locking platform'],
            ['name' => 'Token Sniffer', 'description' => 'Security audit and verification']
        ];
    }
}

/**
 * SPL Token guidance
 */
function getSPLTokenGuidance($deployment) {
    return '
    <p>You have deployed an <strong>SPL Token</strong> on Solana - the fastest and cheapest blockchain for tokens.</p>

    <div class="info-box">
        <h3>SPL Token Advantages:</h3>
        <ul>
            <li>Lightning-fast transactions (400ms confirmation)</li>
            <li>Extremely low fees (~$0.001 per transaction)</li>
            <li>Compatible with all Solana wallets (Phantom, Solflare, etc.)</li>
            <li>Easy integration with Solana DeFi ecosystem</li>
        </ul>
    </div>';
}

/**
 * Token-2022 guidance
 */
function getToken2022Guidance($deployment) {
    return '
    <p>You have deployed a <strong>Token-2022</strong> - Solana\'s advanced token standard with enhanced features.</p>

    <div class="info-box">
        <h3>Token-2022 Features:</h3>
        <ul>
            <li>Native metadata support (no external programs needed)</li>
            <li>Transfer fee capabilities for revenue generation</li>
            <li>Enhanced security and compliance features</li>
            <li>Forward compatibility with future Solana updates</li>
        </ul>
    </div>';
}

/**
 * Generic token guidance
 */
function getGenericTokenGuidance($deployment) {
    return '
    <p>You have successfully deployed your custom token with advanced features.</p>

    <div class="info-box">
        <p>This training guide covers the essential steps to launch and grow your token project successfully.</p>
    </div>';
}

/**
 * SafeMoon guidance
 */
function getSafeMoonGuidance($deployment) {
    $taxes = '';
    foreach (['reflection_tax' => 'Reflection', 'liquidity_tax' => 'Liquidity', 'burn_tax' => 'Burn', 'marketing_tax' => 'Marketing'] as $field => $label) {
        $taxes .= '<li>' . $label . ' Tax: ' . htmlspecialchars(pdfPercent($deployment, $field) ?? '0') . '%</li>';
    }

    return '
    <p>You have deployed a <strong>SafeMoon-style Token</strong> with transfer taxes and reflection rewards.</p>

    <div class="info-box">
        <h3>Your Tax Configuration (every transfer):</h3>
        <ul>
            ' . $taxes . '
        </ul>
    </div>';
}

/**
 * Governance guidance
 */
function getGovernanceGuidance($deployment) {
    return '
    <p>You have deployed a <strong>Governance Token</strong> that enables decentralized decision-making.</p>

    <div class="info-box">
        <h3>Governance Features:</h3>
        <ul>
            <li>Token holders can vote on proposals</li>
            <li>Voting power is proportional to token holdings</li>
            <li>Enable community-driven project development</li>
        </ul>
    </div>';
}

/**
 * Sanitize filename for safe PDF download
 */
function sanitizeFilename($filename) {
    $filename = preg_replace('/[^a-zA-Z0-9_-]/', '_', $filename);
    $filename = preg_replace('/_+/', '_', $filename);
    $filename = trim($filename, '_');
    return substr($filename, 0, 50); // Limit length
}