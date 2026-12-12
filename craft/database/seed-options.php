<?php
// /craft/database/seed-options.php - FINALIZED VERSION
define('ABSPATH', dirname(__DIR__) . '/');
require_once '../config.php';

$results = [];
$debug = [];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['seed_options'])) {
    try {
        // Database connection
        $pdo = new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
            DB_USER,
            DB_PASS,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
            ]
        );
        
        $debug[] = "✓ Database connection successful";
        
        // STEP 1: Drop foreign key constraints (tolerant — skips any that don't exist)
        $debug[] = "\n=== DROPPING FOREIGN KEY CONSTRAINTS ===";

        $fkDrops = [
            "ALTER TABLE available_contracts DROP FOREIGN KEY available_contracts_ibfk_1",
            "ALTER TABLE available_contracts DROP FOREIGN KEY available_contracts_ibfk_3",
            "ALTER TABLE deployments DROP FOREIGN KEY deployments_ibfk_1",
            "ALTER TABLE deployments DROP FOREIGN KEY deployments_ibfk_3",
            "ALTER TABLE deployment_errors DROP FOREIGN KEY deployment_errors_ibfk_2",
            "ALTER TABLE deployment_errors DROP FOREIGN KEY deployment_errors_ibfk_4",
            "ALTER TABLE gas_prices DROP FOREIGN KEY gas_prices_ibfk_2",
        ];
        foreach ($fkDrops as $sql) {
            try { $pdo->exec($sql); }
            catch (Exception $e) { $debug[] = "  (skipped — FK not found: " . $e->getMessage() . ")"; }
        }
        $debug[] = "✓ Foreign key drop step complete";
        
        // STEP 2: Backup and clear tables
        $debug[] = "\n=== BACKING UP AND CLEARING TABLES ===";
        
        $pdo->exec("CREATE TABLE IF NOT EXISTS chains_backup_20250705 AS SELECT * FROM chains");
        $pdo->exec("CREATE TABLE IF NOT EXISTS contract_templates_backup_20250705 AS SELECT * FROM contract_templates");
        $pdo->exec("CREATE TABLE IF NOT EXISTS available_contracts_backup_20250705 AS SELECT * FROM available_contracts");
        $debug[] = "✓ Created backup tables";
        
        $pdo->exec("DELETE FROM chains");
        $pdo->exec("DELETE FROM contract_templates");
        $pdo->exec("DELETE FROM available_contracts");
        $debug[] = "✓ Cleared chains, contract_templates, and available_contracts tables";
        
        // STEP 3: Seed chains table
        $debug[] = "\n=== SEEDING CHAINS TABLE ===";
        
        $chains = [
            ['BASE', 'Base', 'A secure, low-cost Ethereum L2', 'https://mainnet.base.org', 'https://basescan.org', '0x2105', 'ETH', 'ACTIVE', 'EVM', 0],
            ['ETH', 'Ethereum', 'The leading smart contract platform', 'https://mainnet.infura.io/v3/YOUR_INFURA_KEY', 'https://etherscan.io', '0x1', 'ETH', 'ACTIVE', 'EVM', 0],
            ['BNB', 'BNB Smart Chain', 'High-speed, low-fee blockchain', 'https://bsc-dataseed.binance.org/', 'https://bscscan.com', '0x38', 'BNB', 'ACTIVE', 'EVM', 0],
            ['POLY', 'Polygon', 'A scalable Ethereum sidechain', 'https://polygon-rpc.com/', 'https://polygonscan.com', '0x89', 'MATIC', 'ACTIVE', 'EVM', 0],
            ['AVAX', 'Avalanche', 'A fast, eco-friendly blockchain', 'https://api.avax.network/ext/bc/C/rpc', 'https://snowtrace.io', '0xa86a', 'AVAX', 'ACTIVE', 'EVM', 0],
            ['SEPOLIA', 'Sepolia', 'Ethereum Testnet', 'https://sepolia.infura.io/v3/YOUR_INFURA_KEY', 'https://sepolia.etherscan.io', '0xaa36a7', 'ETH', 'ACTIVE', 'EVM', 1],
            ['BASESEP', 'Base Sepolia', 'Base Testnet', 'https://sepolia.base.org', 'https://sepolia.basescan.org', '0x14a34', 'ETH', 'ACTIVE', 'EVM', 1],
            ['BNBTEST', 'BNB Smart Chain', 'BNB Testnet', 'https://data-seed-prebsc-1-s1.binance.org:8545/', 'https://testnet.bscscan.com', '0x61', 'BNB', 'ACTIVE', 'EVM', 1],
            ['FUJI', 'Fuji', 'Avalanche Testnet', 'https://api.avax-test.network/ext/bc/C/rpc', 'https://testnet.snowtrace.io', '0xa869', 'AVAX', 'ACTIVE', 'EVM', 1],
            ['SOL', 'Solana', 'A high-throughput, low-cost blockchain', 'https://api.mainnet-beta.solana.com', 'https://explorer.solana.com', '0x0', 'SOL', 'ACTIVE', 'SOLANA', 0],
            ['SOLDEV', 'Solana Devnet', 'Solana Devnet', 'https://api.devnet.solana.com', 'https://explorer.solana.com/?cluster=devnet', '0x0', 'SOL', 'ACTIVE', 'SOLANA', 1]
        ];
        
        $stmt = $pdo->prepare("INSERT INTO chains (id, name, friendly_text, rpc_url, explorer_url, chain_id_hex, native_token, status, chain_type, is_testnet) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $chainCount = 0;
        foreach ($chains as $chain) {
            $stmt->execute($chain);
            $chainCount++;
            $debug[] = "  ✓ Added chain: {$chain[0]} - {$chain[1]}";
        }
        $debug[] = "✓ Seeded $chainCount chains";
        
        // STEP 4: Seed contract_templates table
        $debug[] = "\n=== SEEDING CONTRACT TEMPLATES ===";
        
        $contractTemplates = [
            ['BASIC_ERC20', 'Basic ERC20', 'Standard ERC20 with mint/burn capabilities', NULL, NULL, NULL],
            ['BASIC_REFLECTION', 'Basic Reflection', 'Token with holder rewards through reflections', NULL, NULL, NULL],
            ['SPL_TOKEN', 'SPL Token', 'Standard Solana Program Library token', NULL, NULL, NULL],
            ['TOKEN_2022', 'Token-2022', 'Enhanced SPL token with advanced features', NULL, NULL, NULL],
            ['ERC_4626', 'ERC-4626', 'Tokenized vault standard with yield capabilities', NULL, NULL, NULL],
            ['EVERGROW_DIVIDENDS', 'EverGrow Dividends', 'Deflationary token with BUSD dividend rewards', NULL, NULL, NULL],
            ['GOVERNANCE_YIELD', 'Governance + Yield', 'Governance token with staking and yield distribution', NULL, NULL, NULL],
            ['OPENZEPPELIN_GOVERNOR', 'OpenZeppelin Governor', 'Advanced governance token with DAO capabilities', NULL, NULL, NULL],
            ['SAFEMOON_ENHANCED', 'SafeMoon Enhanced', 'Enhanced reflection token with advanced tokenomics', NULL, NULL, NULL],
            ['ERC20PAUSABLE', 'ERC20Pausable', 'ERC20 token with pausable transfers', NULL, NULL, NULL]
        ];
        
        $stmt = $pdo->prepare("INSERT INTO contract_templates (id, name, description, audit_firm, audit_date, audit_report_url) VALUES (?, ?, ?, ?, ?, ?)");
        $templateCount = 0;
        foreach ($contractTemplates as $template) {
            $stmt->execute($template);
            $templateCount++;
            $debug[] = "  ✓ Added template: {$template[0]} - {$template[1]}";
        }
        $debug[] = "✓ Seeded $templateCount contract templates";
        
        // STEP 5: Process JSON option files
        $debug[] = "\n=== PROCESSING JSON FILES ===";
        
        $optionsDir = ABSPATH . 'contracts/json-options/';
        
        if (!is_dir($optionsDir)) {
            throw new Exception("Options directory not found: $optionsDir");
        }
        
        if (!is_readable($optionsDir)) {
            throw new Exception("Options directory not readable: $optionsDir");
        }
        
        $debug[] = "✓ Options directory found and readable: $optionsDir";
        
        // Scan for JSON files
        $files = glob($optionsDir . '*.json');
        $debug[] = "✓ Found " . count($files) . " JSON files";
        
        if (empty($files)) {
            throw new Exception("No JSON files found in $optionsDir");
        }
        
        // Chain mapping
        $chainMapping = [
            'EVM' => ['BASE', 'ETH', 'BNB', 'POLY', 'AVAX', 'SEPOLIA', 'BASESEP', 'BNBTEST', 'FUJI'],
            'Solana' => ['SOL', 'SOLDEV']
        ];
        
        // Tier mapping
        $tierMapping = [
            'Basic' => 'BASIC',
            'Advanced' => 'ADVANCED',
            'Premium' => 'PREMIUM'
        ];
        
        // Placeholder data
        $placeholders = [
            'contract_code' => 'See source link in contract matrix',
            'bytecode_path' => 'N/A',
            'abi_path' => 'N/A',
            'training_guide_text' => json_encode(['features' => 'See contract matrix for features']),
            'gas_estimate' => 500000,
            'deployment_cost_estimate' => '~$0.50',
            'status' => 'ACTIVE'
        ];
        
        $debug[] = "✓ Chain mapping (9 EVM, 2 Solana) and placeholder data prepared";
        
        // Verify required tables have data
        $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM chains");
        $stmt->execute();
        $chainCount = $stmt->fetch()['count'];
        
        $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM tiers");
        $stmt->execute();
        $tierCount = $stmt->fetch()['count'];
        
        if ($chainCount < 11 || $tierCount == 0) {
            throw new Exception("Required base tables have insufficient data. Chains: $chainCount (expected 11), Tiers: $tierCount");
        }
        
        $debug[] = "✓ Verified base tables: Chains($chainCount), Tiers($tierCount)";
        
        // Process each file
        $processedCount = 0;
        $insertedCount = 0;
        
        foreach ($files as $filePath) {
            $filename = basename($filePath);
            $debug[] = "\n--- Processing: $filename ---";
            
            // Parse filename: EVM_Premium_ERC20Pausable.json
            $pattern = '/^(EVM|Solana)_([^_]+)_(.+)\.json$/';
            if (!preg_match($pattern, $filename, $matches)) {
                $errors[] = "⚠ Skipping invalid filename format: $filename (Expected: ChainType_Tier_Contract.json)";
                continue;
            }
            
            $chainType = $matches[1];    // EVM or Solana
            $tierName = $matches[2];     // Basic, Advanced, Premium
            $contractName = $matches[3]; // ERC20Pausable, Basic_Reflection, etc.
            
            $debug[] = "  ✓ Parsed: Chain=$chainType, Tier=$tierName, Contract=$contractName";
            
            // Validate tier
            if (!isset($tierMapping[$tierName])) {
                $errors[] = "⚠ Unknown tier in filename: $tierName (Expected: Basic, Advanced, Premium)";
                continue;
            }
            $tierId = $tierMapping[$tierName];
            
            // Convert contract name to template ID
            $templateId = strtoupper(str_replace(['-', '_'], '_', $contractName));
            $debug[] = "  ✓ Mapped: TierID=$tierId, TemplateID=$templateId";
            
            // Verify template exists
            $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM contract_templates WHERE id = ?");
            $stmt->execute([$templateId]);
            $templateExists = $stmt->fetch()['count'] > 0;
            
            if (!$templateExists) {
                $errors[] = "⚠ Template not found: $templateId (from $contractName). Add to contract_templates first.";
                continue;
            }
            
            // Read JSON content
            $jsonContent = file_get_contents($filePath);
            if ($jsonContent === false) {
                $errors[] = "⚠ Could not read file: $filename";
                continue;
            }
            
            if (empty(trim($jsonContent))) {
                $errors[] = "⚠ Empty file: $filename";
                continue;
            }
            
            $formOptions = json_decode($jsonContent, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $errors[] = "⚠ Invalid JSON in file: $filename - " . json_last_error_msg();
                continue;
            }
            
            if (!is_array($formOptions) || !isset($formOptions['form_options'])) {
                $errors[] = "⚠ JSON must contain form_options array in file: $filename";
                continue;
            }
            
            $debug[] = "  ✓ JSON content loaded and validated";
            
            // Transform form_options to match available_contracts.sql format
            $transformedOptions = [];
            $prefix = strtolower("{$tierId}_{$templateId}");
            foreach ($formOptions['form_options'] as $field) {
                $fieldId = "{$prefix}_{$field['id']}";
                $transformedField = [
                    'type' => $field['type'] === 'text' && $field['id'] === 'initial_supply' ? 'number' : $field['type'],
                    'label' => $field['label'],
                    'required' => $field['required'],
                ];
                
                if (isset($field['pattern'])) {
                    $transformedField['validation'] = ['pattern' => $field['pattern']];
                } elseif ($field['id'] === 'initial_supply') {
                    $transformedField['validation'] = ['min' => 1, 'max' => 1000000000000000];
                }
                
                if (isset($field['options'])) {
                    $transformedField['options'] = array_map('strval', array_map(function($val) {
                        return is_array($val) ? $val['value'] : $val;
                    }, $field['options']));
                    if (in_array($field['id'], ['reflection_tax', 'marketing_tax']) && $tierId === 'BASIC' && $templateId === 'BASIC_ERC20') {
                        $transformedField['options'] = array_map('strval', range(0.5, 12.5, 0.5));
                    } elseif ($field['id'] === 'transfer_fee' && $tierId === 'BASIC' && $templateId === 'TOKEN_2022') {
                        $transformedField['options'] = array_map('strval', range(0.5, 12.5, 0.5));
                    }
                }
                
                if (isset($field['disabled'])) {
                    $transformedField['disabled'] = $field['disabled'];
                }
                
                if (isset($field['value'])) {
                    $transformedField['value'] = $field['value'];
                }
                
                $transformedOptions[$fieldId] = $transformedField;
            }
            
            $debug[] = "  ✓ Transformed form_options for database";
            
            // Get chains for this chain type
            $chains = $chainMapping[$chainType] ?? [];
            if (empty($chains)) {
                $errors[] = "⚠ Unknown chain type: $chainType (Expected: EVM, Solana)";
                continue;
            }
            
            $debug[] = "  ✓ Will insert for chains: " . implode(', ', $chains);
            
            // Insert for each chain
            foreach ($chains as $chainId) {
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO available_contracts 
                        (chain_id, tier_id, template_id, contract_code, form_options, 
                         bytecode_path, abi_path, deployment_cost_estimate, gas_estimate, 
                         status, training_guide_text) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    
                    $basename     = pathinfo($filename, PATHINFO_FILENAME); // strip .json extension
                    $bytecodePath = $chainType === 'EVM' ? "contracts/evm/bytecode/{$basename}_Bytecode.bin" : 'N/A';
                    $abiPath      = $chainType === 'EVM' ? "contracts/evm/abi/{$basename}_Abi.json" : 'N/A';
                    
                    $stmt->execute([
                        $chainId,
                        $tierId,
                        $templateId,
                        $placeholders['contract_code'],
                        json_encode($transformedOptions),
                        $bytecodePath,
                        $abiPath,
                        $placeholders['deployment_cost_estimate'],
                        $placeholders['gas_estimate'],
                        $placeholders['status'],
                        $placeholders['training_guide_text']
                    ]);
                    
                    $insertedCount++;
                    $debug[] = "    ✓ Inserted: $chainId-$tierId-$templateId";
                    
                } catch (Exception $e) {
                    $errors[] = "⚠ Database error for $chainId-$tierId-$templateId: " . $e->getMessage();
                }
            }
            
            $processedCount++;
        }
        
        // STEP 6: Restore foreign key constraints (tolerant — skips any that already exist)
        $debug[] = "\n=== RESTORING FOREIGN KEY CONSTRAINTS ===";

        $fkAdds = [
            "ALTER TABLE available_contracts ADD CONSTRAINT available_contracts_ibfk_1 FOREIGN KEY (chain_id) REFERENCES chains (id)",
            "ALTER TABLE available_contracts ADD CONSTRAINT available_contracts_ibfk_3 FOREIGN KEY (template_id) REFERENCES contract_templates (id)",
            "ALTER TABLE deployments ADD CONSTRAINT deployments_ibfk_1 FOREIGN KEY (chain_id) REFERENCES chains (id)",
            "ALTER TABLE deployments ADD CONSTRAINT deployments_ibfk_3 FOREIGN KEY (template_id) REFERENCES contract_templates (id)",
            "ALTER TABLE deployment_errors ADD CONSTRAINT deployment_errors_ibfk_2 FOREIGN KEY (chain_id) REFERENCES chains (id)",
            "ALTER TABLE deployment_errors ADD CONSTRAINT deployment_errors_ibfk_4 FOREIGN KEY (template_id) REFERENCES contract_templates (id)",
            "ALTER TABLE gas_prices ADD CONSTRAINT gas_prices_ibfk_2 FOREIGN KEY (chain_id) REFERENCES chains (id)",
        ];
        foreach ($fkAdds as $sql) {
            try { $pdo->exec($sql); }
            catch (Exception $e) { $debug[] = "  (skipped — FK already exists or error: " . $e->getMessage() . ")"; }
        }
        $debug[] = "✓ Foreign key restore step complete";
        
        $results[] = "✓ Processing complete!";
        $results[] = "Chains seeded: $chainCount";
        $results[] = "Contract templates seeded: $templateCount";
        $results[] = "JSON files processed: $processedCount";
        $results[] = "Available contracts records created: $insertedCount";

        // Final count verification — expected is dynamic based on files processed
        $stmt = $pdo->prepare("SELECT COUNT(*) as total FROM available_contracts");
        $stmt->execute();
        $totalContracts = $stmt->fetch()['total'];
        $results[] = "Final count - Available Contracts: $totalContracts";
        
    } catch (Exception $e) {
        $errors[] = "Fatal error: " . $e->getMessage();
        error_log("Seed Options Error: " . $e->getMessage() . "\n" . $e->getTraceAsString());
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Seed Options - Coin Crafter Pro</title>
    <style>
        body { font-family: Arial, sans-serif; max-width: 1200px; margin: 0 auto; padding: 20px; }
        .button { background: #007bff; color: white; padding: 15px 30px; border: none; border-radius: 5px; font-size: 16px; cursor: pointer; }
        .button:hover { background: #0056b3; }
        .results { margin-top: 20px; padding: 15px; background: #f8f9fa; border-radius: 5px; }
        .debug { margin-top: 20px; padding: 15px; background: #e9ecef; border-radius: 5px; white-space: pre-line; font-family: monospace; font-size: 12px; max-height: 500px; overflow-y: auto; }
        .errors { margin-top: 20px; padding: 15px; background: #f8d7da; border: 1px solid #f5c6cb; border-radius: 5px; color: #721c24; }
        .success { color: #155724; background: #d4edda; border: 1px solid #c3e6cb; }
        .warning { margin: 20px 0; padding: 15px; background: #fff3cd; border: 1px solid #ffeaa7; border-radius: 5px; color: #856404; }
        h1 { color: #333; }
        h2 { color: #666; margin-top: 30px; }
        code { background: #f8f9fa; padding: 2px 6px; border-radius: 3px; font-family: 'Courier New', monospace; }
    </style>
</head>
<body>
    <h1>Coin Crafter Pro - Options Seeding (v2.5)</h1>
    
    <div class="warning">
        <strong>⚠️ WARNING:</strong> This script will <strong>DELETE ALL</strong> existing data from <code>chains</code>, <code>contract_templates</code>, and <code>available_contracts</code> tables before reseeding. Backups are created automatically.
    </div>
    
    <p>This script:</p>
    <ul>
        <li>Creates backups of <code>chains</code>, <code>contract_templates</code>, and <code>available_contracts</code></li>
        <li>Drops foreign key constraints</li>
        <li>Clears existing data in <code>chains</code>, <code>contract_templates</code>, and <code>available_contracts</code></li>
        <li>Seeds <code>chains</code> with 11 chains</li>
        <li>Seeds <code>contract_templates</code> with 10 templates</li>
        <li>Reads JSON files from <code>../contracts/json-options/</code> (relative to script)</li>
        <li>Populates <code>available_contracts</code> with 100 records</li>
        <li>Restores foreign key constraints</li>
    </ul>
    
    <form method="POST">
        <button type="submit" name="seed_options" class="button">🔄 Clear & Reseed Contract Data</button>
    </form>
    
    <?php if (!empty($results)): ?>
        <div class="results success">
            <h2>✅ Results</h2>
            <?php foreach ($results as $result): ?>
                <p><?php echo htmlspecialchars($result); ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    
    <?php if (!empty($errors)): ?>
        <div class="errors">
            <h2>❌ Errors</h2>
            <?php foreach ($errors as $error): ?>
                <p><?php echo htmlspecialchars($error); ?></p>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    
    <?php if (!empty($debug)): ?>
        <div class="debug">
            <h2>🔍 Debug Log</h2>
            <?php echo htmlspecialchars(implode("\n", $debug)); ?>
        </div>
    <?php endif; ?>
    
    <h2>📋 New File Naming Convention</h2>
    <p>Expected format: <code>{ChainType}_{Tier}_{Contract}.json</code></p>
    <ul>
        <li><strong>ChainType:</strong> <code>EVM</code> or <code>Solana</code></li>
        <li><strong>Tier:</strong> <code>Basic</code>, <code>Advanced</code>, or <code>Premium</code></li>
        <li><strong>Contract:</strong> Contract template name (e.g., <code>ERC20Pausable</code>, <code>Basic_Reflection</code>)</li>
    </ul>
    
    <h3>Examples:</h3>
    <ul>
        <li><code>EVM_Premium_ERC20Pausable.json</code> → EVM chains, Premium tier, ERC20Pausable template</li>
        <li><code>EVM_Advanced_Basic_Reflection.json</code> → EVM chains, Advanced tier, Basic_Reflection template</li>
        <li><code>Solana_Premium_Token_2022.json</code> → Solana chains, Premium tier, Token_2022 template</li>
    </ul>
    
    <h2>🔧 Chain Mapping</h2>
    <p>11 chains (including testnets):</p>
    <ul>
        <li><strong>EVM files</strong> → Applied to: BASE, ETH, BNB, POLY, AVAX, SEPOLIA, BASESEP, BNBTEST, FUJI</li>
        <li><strong>Solana files</strong> → Applied to: SOL, SOLDEV</li>
    </ul>
    
    <h2>📊 Contract Templates</h2>
    <p>Seeded contract templates in <code>contract_templates</code>:</p>
    <ul>
        <li>BASIC_ERC20, BASIC_REFLECTION, SPL_TOKEN, TOKEN_2022</li>
        <li>ERC_4626, EVERGROW_DIVIDENDS, GOVERNANCE_YIELD</li>
        <li>OPENZEPPELIN_GOVERNOR, SAFEMOON_ENHANCED, ERC20PAUSABLE</li>
    </ul>
    <p><strong>Note:</strong> Script generates 102 records in <code>available_contracts</code> (9 EVM files × 10 chains + 6 Solana files × 2 chains).</p>

</body>
</html>