<?php
/**
 * Error Translation API
 * Converts technical blockchain errors into plain English explanations
 *
 * Features:
 * - Pattern matching against error_translations table
 * - Error logging to deployment_errors table
 * - Chain-specific error handling (EVM vs Solana)
 * - Fallback responses for unknown errors
 * - Suggested actions for error resolution
 */

require_once __DIR__ . '/../includes/bootstrap.php';

// Set JSON response headers
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: ' . $_SERVER['HTTP_HOST']);
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');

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
        throw new Exception('Invalid CSRF token');
    }

    // Get error information
    $errorMessage = InputSanitizer::sanitizeString($data['error_message'] ?? '');
    $errorCode = InputSanitizer::sanitizeString($data['error_code'] ?? '');
    $chainId = InputSanitizer::sanitizeString($data['chain_id'] ?? '');
    $deploymentId = intval($data['deployment_id'] ?? 0);
    $userWallet = InputSanitizer::sanitizeString($data['user_wallet'] ?? '');

    if (empty($errorMessage)) {
        throw new Exception('error_message is required');
    }

    // Translate the error
    $translation = translateError($pdo, $errorMessage, $errorCode, $chainId);

    // Log the error for analysis
    logDeploymentError($pdo, $deploymentId, $userWallet, $chainId, $errorMessage, $errorCode, $translation);

    // Return translation
    echo json_encode([
        'success' => true,
        'translation' => $translation
    ]);

} catch (Exception $e) {
    error_log("Error Translation API Error: " . $e->getMessage());
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'error_code' => 'TRANSLATION_ERROR',
        'translation' => [
            'plain_english' => 'An unexpected error occurred.',
            'suggested_action' => 'Please try again or contact support if the problem persists.',
            'error_type' => 'UNKNOWN',
            'severity' => 'MEDIUM'
        ]
    ]);
}

/**
 * Translate error message to plain English
 */
function translateError($pdo, $errorMessage, $errorCode, $chainId) {
    // Normalize error message for pattern matching
    $normalizedError = strtolower(trim($errorMessage));

    // Try to find exact pattern match first
    $translation = findExactErrorMatch($pdo, $normalizedError);

    if ($translation) {
        return $translation;
    }

    // Try pattern matching
    $translation = findPatternMatch($pdo, $normalizedError);

    if ($translation) {
        return $translation;
    }

    // Try chain-specific error patterns
    $translation = findChainSpecificError($pdo, $normalizedError, $chainId);

    if ($translation) {
        return $translation;
    }

    // Analyze error content for common keywords
    $translation = analyzeErrorKeywords($normalizedError, $chainId);

    if ($translation) {
        return $translation;
    }

    // Return fallback translation
    return getFallbackTranslation($errorMessage, $errorCode, $chainId);
}

/**
 * Find exact error message match in database
 */
function findExactErrorMatch($pdo, $normalizedError) {
    $stmt = $pdo->prepare("
        SELECT plain_english_message, suggested_action, error_type
        FROM error_translations
        WHERE LOWER(error_pattern) = ? AND is_active = 1
        ORDER BY priority ASC
        LIMIT 1
    ");

    $stmt->execute([$normalizedError]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result) {
        return [
            'plain_english' => $result['plain_english_message'],
            'suggested_action' => $result['suggested_action'],
            'error_type' => $result['error_type'],
            'severity' => getSeverityForErrorType($result['error_type']),
            'match_type' => 'exact'
        ];
    }

    return null;
}

/**
 * Find pattern match using LIKE queries
 */
function findPatternMatch($pdo, $normalizedError) {
    $stmt = $pdo->prepare("
        SELECT error_pattern, plain_english_message, suggested_action, error_type, priority
        FROM error_translations
        WHERE ? LIKE CONCAT('%', LOWER(error_pattern), '%') AND is_active = 1
        ORDER BY priority ASC, LENGTH(error_pattern) DESC
        LIMIT 1
    ");

    $stmt->execute([$normalizedError]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($result) {
        return [
            'plain_english' => $result['plain_english_message'],
            'suggested_action' => $result['suggested_action'],
            'error_type' => $result['error_type'],
            'severity' => getSeverityForErrorType($result['error_type']),
            'match_type' => 'pattern',
            'matched_pattern' => $result['error_pattern']
        ];
    }

    return null;
}

/**
 * Find chain-specific error patterns
 */
function findChainSpecificError($pdo, $normalizedError, $chainId) {
    $chainType = getChainType($chainId);

    if ($chainType === 'solana') {
        return analyzeSolanaError($normalizedError);
    } else {
        return analyzeEVMError($normalizedError, $chainId);
    }
}

/**
 * Analyze Solana-specific errors
 */
function analyzeSolanaError($normalizedError) {
    $solanaPatterns = [
        'insufficient funds' => [
            'plain_english' => 'You don\'t have enough SOL to pay for this transaction.',
            'suggested_action' => 'Add more SOL to your wallet. You need SOL for transaction fees and account rent.',
            'error_type' => 'WALLET_ERROR',
            'severity' => 'HIGH'
        ],
        'program error' => [
            'plain_english' => 'The Solana program encountered an error during execution.',
            'suggested_action' => 'This is usually temporary. Wait a moment and try again.',
            'error_type' => 'CONTRACT_ERROR',
            'severity' => 'MEDIUM'
        ],
        'account not found' => [
            'plain_english' => 'A required Solana account was not found.',
            'suggested_action' => 'The token account may need to be created first. Try the transaction again.',
            'error_type' => 'CONTRACT_ERROR',
            'severity' => 'MEDIUM'
        ],
        'user rejected' => [
            'plain_english' => 'You cancelled the transaction in your Phantom wallet.',
            'suggested_action' => 'Click "Approve" in your Phantom wallet to proceed with token creation.',
            'error_type' => 'WALLET_ERROR',
            'severity' => 'LOW'
        ],
        'signature verification failed' => [
            'plain_english' => 'Transaction signature verification failed.',
            'suggested_action' => 'Reconnect your Phantom wallet and try again.',
            'error_type' => 'WALLET_ERROR',
            'severity' => 'MEDIUM'
        ],
        'blockhash not found' => [
            'plain_english' => 'The transaction took too long and expired.',
            'suggested_action' => 'Try the transaction again. Solana transactions expire quickly.',
            'error_type' => 'NETWORK_ERROR',
            'severity' => 'LOW'
        ]
    ];

    foreach ($solanaPatterns as $pattern => $translation) {
        if (str_contains($normalizedError, $pattern)) {
            $translation['match_type'] = 'solana_specific';
            return $translation;
        }
    }

    return null;
}

/**
 * Analyze EVM-specific errors
 */
function analyzeEVMError($normalizedError, $chainId) {
    $evmPatterns = [
        'insufficient funds' => [
            'plain_english' => 'You don\'t have enough ETH/tokens to pay for gas fees.',
            'suggested_action' => 'Add more ' . getChainNativeToken($chainId) . ' to your wallet for gas fees.',
            'error_type' => 'WALLET_ERROR',
            'severity' => 'HIGH'
        ],
        'gas required exceeds allowance' => [
            'plain_english' => 'The transaction requires more gas than you\'ve allowed.',
            'suggested_action' => 'Increase the gas limit in your MetaMask settings and try again.',
            'error_type' => 'NETWORK_ERROR',
            'severity' => 'MEDIUM'
        ],
        'nonce too low' => [
            'plain_english' => 'Transaction conflict detected with pending transactions.',
            'suggested_action' => 'Wait for pending transactions to complete, then try again.',
            'error_type' => 'NETWORK_ERROR',
            'severity' => 'MEDIUM'
        ],
        'replacement transaction underpriced' => [
            'plain_english' => 'You tried to replace a transaction with insufficient gas price.',
            'suggested_action' => 'Increase the gas price significantly and try again.',
            'error_type' => 'NETWORK_ERROR',
            'severity' => 'MEDIUM'
        ],
        'execution reverted' => [
            'plain_english' => 'The smart contract rejected your transaction.',
            'suggested_action' => 'Check your token parameters and ensure all fields are valid.',
            'error_type' => 'CONTRACT_ERROR',
            'severity' => 'HIGH'
        ],
        'user rejected' => [
            'plain_english' => 'You cancelled the transaction in MetaMask.',
            'suggested_action' => 'Click "Confirm" in MetaMask to proceed with token deployment.',
            'error_type' => 'WALLET_ERROR',
            'severity' => 'LOW'
        ],
        'wrong network' => [
            'plain_english' => 'Your wallet is connected to the wrong blockchain network.',
            'suggested_action' => 'Switch to the ' . getChainDisplayName($chainId) . ' network in MetaMask.',
            'error_type' => 'NETWORK_ERROR',
            'severity' => 'HIGH'
        ],
        'gas price too low' => [
            'plain_english' => 'Your gas price is too low for current network conditions.',
            'suggested_action' => 'Increase gas price in MetaMask and try again.',
            'error_type' => 'NETWORK_ERROR',
            'severity' => 'MEDIUM'
        ]
    ];

    foreach ($evmPatterns as $pattern => $translation) {
        if (str_contains($normalizedError, $pattern)) {
            $translation['match_type'] = 'evm_specific';
            return $translation;
        }
    }

    return null;
}

/**
 * Analyze error keywords for general patterns
 */
function analyzeErrorKeywords($normalizedError, $chainId) {
    $keywordPatterns = [
        // Wallet connection issues
        ['keywords' => ['wallet', 'not', 'connected'], 'type' => 'WALLET_ERROR',
         'message' => 'Wallet connection issue detected.',
         'action' => 'Reconnect your wallet and try again.'],

        // Network issues
        ['keywords' => ['network', 'timeout'], 'type' => 'NETWORK_ERROR',
         'message' => 'Network connection timeout occurred.',
         'action' => 'Check your internet connection and try again.'],

        // Gas/fee issues
        ['keywords' => ['gas', 'fee'], 'type' => 'NETWORK_ERROR',
         'message' => 'Transaction fee issue encountered.',
         'action' => 'Ensure you have enough funds for gas fees.'],

        // Contract issues
        ['keywords' => ['revert', 'failed'], 'type' => 'CONTRACT_ERROR',
         'message' => 'Smart contract execution failed.',
         'action' => 'Check your input parameters and try again.'],

        // Rate limiting
        ['keywords' => ['rate', 'limit'], 'type' => 'NETWORK_ERROR',
         'message' => 'Too many requests sent too quickly.',
         'action' => 'Wait a few minutes before trying again.'],

        // Invalid parameters
        ['keywords' => ['invalid', 'parameter'], 'type' => 'VALIDATION_ERROR',
         'message' => 'Invalid input parameters detected.',
         'action' => 'Check all your token details and correct any errors.']
    ];

    foreach ($keywordPatterns as $pattern) {
        $matchCount = 0;
        foreach ($pattern['keywords'] as $keyword) {
            if (str_contains($normalizedError, $keyword)) {
                $matchCount++;
            }
        }

        // If most keywords match, use this pattern
        if ($matchCount >= count($pattern['keywords']) - 1) {
            return [
                'plain_english' => $pattern['message'],
                'suggested_action' => $pattern['action'],
                'error_type' => $pattern['type'],
                'severity' => getSeverityForErrorType($pattern['type']),
                'match_type' => 'keyword_analysis'
            ];
        }
    }

    return null;
}

/**
 * Get fallback translation for unknown errors
 */
function getFallbackTranslation($errorMessage, $errorCode, $chainId) {
    $chainType = getChainType($chainId);
    $chainName = getChainDisplayName($chainId);

    // Determine error type from error code or message content
    $errorType = 'UNKNOWN';
    $severity = 'MEDIUM';

    if (!empty($errorCode)) {
        if (str_contains(strtolower($errorCode), 'wallet')) {
            $errorType = 'WALLET_ERROR';
            $severity = 'HIGH';
        } elseif (str_contains(strtolower($errorCode), 'network')) {
            $errorType = 'NETWORK_ERROR';
            $severity = 'MEDIUM';
        } elseif (str_contains(strtolower($errorCode), 'contract')) {
            $errorType = 'CONTRACT_ERROR';
            $severity = 'HIGH';
        }
    }

    $baseMessage = 'An unexpected error occurred during token deployment.';
    $baseAction = 'Please try the following steps:';

    if ($chainType === 'solana') {
        $action = $baseAction . ' 1) Check your Phantom wallet connection, 2) Ensure you have enough SOL for fees, 3) Try again in a few minutes.';
    } else {
        $action = $baseAction . ' 1) Check your MetaMask connection, 2) Ensure you have enough ' . getChainNativeToken($chainId) . ' for gas, 3) Verify you\'re on the ' . $chainName . ' network.';
    }

    return [
        'plain_english' => $baseMessage,
        'suggested_action' => $action,
        'error_type' => $errorType,
        'severity' => $severity,
        'match_type' => 'fallback',
        'original_error' => substr($errorMessage, 0, 200) // Include truncated original error
    ];
}

/**
 * Log deployment error for analysis
 */
function logDeploymentError($pdo, $deploymentId, $userWallet, $chainId, $errorMessage, $errorCode, $translation) {
    try {
        // Determine template and tier from deployment if we have the ID
        $templateId = 'unknown';
        $tierId = 'unknown';

        if ($deploymentId > 0) {
            $stmt = $pdo->prepare("SELECT template_id, tier_id FROM deployments WHERE id = ?");
            $stmt->execute([$deploymentId]);
            $deployment = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($deployment) {
                $templateId = $deployment['template_id'];
                $tierId = $deployment['tier_id'];
            }
        }

        // Check if this error pattern exists already
        $stmt = $pdo->prepare("
            SELECT id, frequency_count FROM deployment_errors
            WHERE error_code = ? AND chain_id = ? AND template_id = ?
            ORDER BY last_occurred_at DESC LIMIT 1
        ");

        $stmt->execute([$errorCode ?: 'unknown', $chainId ?: 'unknown', $templateId]);
        $existingError = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existingError) {
            // Update existing error frequency
            $stmt = $pdo->prepare("
                UPDATE deployment_errors
                SET frequency_count = frequency_count + 1,
                    last_occurred_at = NOW(),
                    plain_english_message = ?,
                    suggested_action = ?
                WHERE id = ?
            ");

            $stmt->execute([
                $translation['plain_english'],
                $translation['suggested_action'],
                $existingError['id']
            ]);
        } else {
            // Insert new error record
            $stmt = $pdo->prepare("
                INSERT INTO deployment_errors (
                    deployment_id, user_wallet, chain_id, tier_id, template_id,
                    error_code, error_type, severity, raw_error_message,
                    sdk_error_details, plain_english_message, suggested_action,
                    frequency_count, first_occurred_at, last_occurred_at, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(), NOW(), NOW())
            ");

            $stmt->execute([
                $deploymentId > 0 ? $deploymentId : null,
                $userWallet ?: 'unknown',
                $chainId ?: 'unknown',
                $tierId,
                $templateId,
                $errorCode ?: 'unknown',
                $translation['error_type'],
                $translation['severity'],
                substr($errorMessage, 0, 1000), // Limit length
                json_encode(['match_type' => $translation['match_type'] ?? 'unknown']),
                $translation['plain_english'],
                $translation['suggested_action']
            ]);
        }

    } catch (Exception $e) {
        // Don't fail the API if logging fails
        error_log("Error logging failed: " . $e->getMessage());
    }
}

/**
 * Get severity level for error type
 */
function getSeverityForErrorType($errorType) {
    $severityMap = [
        'WALLET_ERROR' => 'HIGH',
        'CONTRACT_ERROR' => 'HIGH',
        'NETWORK_ERROR' => 'MEDIUM',
        'VALIDATION_ERROR' => 'MEDIUM',
        'SDK_ERROR' => 'MEDIUM',
        'UNKNOWN' => 'MEDIUM'
    ];

    return $severityMap[$errorType] ?? 'MEDIUM';
}

/**
 * Look up a chain row (name, native token, type) by its real id, e.g. BASESEP.
 */
function getChainRow($chainId) {
    static $cache = [];
    global $pdo;
    if (empty($chainId) || !isset($pdo)) return null;
    if (!array_key_exists($chainId, $cache)) {
        $cache[$chainId] = null;
        try {
            $stmt = $pdo->prepare("SELECT name, native_token, chain_type FROM chains WHERE id = ?");
            $stmt->execute([$chainId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $cache[$chainId] = $row ?: null;
        } catch (Exception $e) {
            error_log('translate-error chain lookup failed: ' . $e->getMessage());
        }
    }
    return $cache[$chainId];
}

/**
 * Get chain type (evm or solana)
 */
function getChainType($chainId) {
    if (empty($chainId)) return 'evm';

    $row = getChainRow($chainId);
    if ($row) {
        return strtoupper((string) $row['chain_type']) === 'SOLANA' ? 'solana' : 'evm';
    }
    return $chainId === 'solana' ? 'solana' : 'evm';
}

/**
 * Get chain display name (the name users see in the chain picker)
 */
function getChainDisplayName($chainId) {
    $row = getChainRow($chainId);
    if ($row) return $row['name'];
    return $chainId === '' ? 'selected' : $chainId;
}

/**
 * Get chain native token
 */
function getChainNativeToken($chainId) {
    $row = getChainRow($chainId);
    return $row ? $row['native_token'] : 'ETH';
}
