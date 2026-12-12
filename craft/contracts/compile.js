/**
 * compile.js
 * Compiles all Solidity contracts and writes ABI + bytecode to the correct
 * paths consumed by the PHP/JS deployment stack.
 *
 * Output locations:
 *   contracts/evm/abi/<Name>_Abi.json
 *   contracts/evm/bytecode/<Name>_Bytecode.bin
 *
 * Usage:  node contracts/compile.js
 * Prereq: cd craft && npm ci   (installs the exact solc version the pragmas pin)
 */

const solc  = require('solc');
const fs    = require('fs');
const path  = require('path');

const SOLIDITY_DIR = path.join(__dirname, 'solidity');

// Every .sol pins an exact pragma, and the installed solc must be that exact version,
// so the committed bytecode is reproducible (craft/package.json pins solc to the same version).
const SOLC_VERSION = solc.version().split('+')[0];
const ABI_DIR      = path.join(__dirname, 'evm', 'abi');
const BIN_DIR      = path.join(__dirname, 'evm', 'bytecode');

// Map Solidity filename → output file prefix
// Add more entries here as new contracts are written
const CONTRACT_MAP = [
    // ── Basic / Advanced ─────────────────────────────────────────────────────
    { sol: 'BasicERC20.sol',          contractName: 'BasicERC20',          prefix: 'EVM_Basic_Basic_ERC20' },
    { sol: 'BasicReflection.sol',     contractName: 'BasicReflection',     prefix: 'EVM_Basic_Basic_Reflection' },
    { sol: 'BasicReflection.sol',     contractName: 'BasicReflection',     prefix: 'EVM_Advanced_Basic_Reflection' },
    // ── Premium ───────────────────────────────────────────────────────────────
    { sol: 'ERC20Pausable.sol',       contractName: 'ERC20Pausable',       prefix: 'EVM_Premium_ERC20Pausable' },
    { sol: 'SafeMoonEnhanced.sol',    contractName: 'SafeMoonEnhanced',    prefix: 'EVM_Premium_SafeMoon_Enhanced' },
    { sol: 'ERC4626Vault.sol',        contractName: 'ERC4626Vault',        prefix: 'EVM_Premium_ERC_4626' },
    { sol: 'GovernanceYield.sol',     contractName: 'GovernanceYield',     prefix: 'EVM_Premium_Governance_Yield' },
    { sol: 'OZGovernor.sol',          contractName: 'OZGovernor',          prefix: 'EVM_Premium_OpenZeppelin_Governor' },
    { sol: 'EverGrowDividends.sol',   contractName: 'EverGrowDividends',   prefix: 'EVM_Premium_EverGrow_Dividends' },
];

// Ensure output directories exist
[ABI_DIR, BIN_DIR].forEach(dir => {
    if (!fs.existsSync(dir)) fs.mkdirSync(dir, { recursive: true });
});

function compileSol(solFile) {
    const source = fs.readFileSync(path.join(SOLIDITY_DIR, solFile), 'utf8');
    const pragma = (source.match(/^pragma solidity ([^;]+);/m) || [])[1];
    if (pragma !== SOLC_VERSION) {
        console.error(`[ERROR] ${solFile} has "pragma solidity ${pragma};" but solc is ${SOLC_VERSION} (pin both to the same exact version)`);
        process.exit(1);
    }

    const input = {
        language: 'Solidity',
        sources: { [solFile]: { content: source } },
        settings: {
            optimizer: { enabled: true, runs: 200 },
            viaIR: true,
            outputSelection: {
                '*': { '*': ['abi', 'evm.bytecode.object'] }
            }
        }
    };

    const output = JSON.parse(solc.compile(JSON.stringify(input)));

    if (output.errors) {
        const serious = output.errors.filter(e => e.severity === 'error');
        if (serious.length > 0) {
            console.error(`\n[ERROR] Compilation errors in ${solFile}:`);
            serious.forEach(e => console.error(' ', e.formattedMessage));
            process.exit(1);
        }
        // Warnings fail the build too: the committed artifacts compile clean.
        if (output.errors.length > 0) {
            console.error(`\n[ERROR] Compiler warnings in ${solFile}:`);
            output.errors.forEach(w => console.error(' ', w.formattedMessage));
            process.exit(1);
        }
    }

    return output.contracts[solFile];
}

// Cache compiled results per .sol file to avoid recompiling the same file
const cache = {};

function getCompiled(solFile) {
    if (!cache[solFile]) {
        console.log(`\nCompiling ${solFile}...`);
        cache[solFile] = compileSol(solFile);
    }
    return cache[solFile];
}

let errors = 0;

for (const entry of CONTRACT_MAP) {
    const compiled = getCompiled(entry.sol);
    const contract = compiled[entry.contractName];

    if (!contract) {
        console.error(`  [ERROR] Contract "${entry.contractName}" not found in ${entry.sol}`);
        errors++;
        continue;
    }

    const abi      = contract.abi;
    const bytecode = contract.evm.bytecode.object;

    if (!bytecode || bytecode.length === 0) {
        console.error(`  [ERROR] Empty bytecode for ${entry.contractName}`);
        errors++;
        continue;
    }

    const abiPath = path.join(ABI_DIR, `${entry.prefix}_Abi.json`);
    const binPath = path.join(BIN_DIR, `${entry.prefix}_Bytecode.bin`);

    fs.writeFileSync(abiPath, JSON.stringify(abi, null, 2));
    fs.writeFileSync(binPath, bytecode);

    console.log(`  [OK] ${entry.prefix}`);
    console.log(`       ABI      → ${path.relative(process.cwd(), abiPath)}`);
    console.log(`       Bytecode → ${path.relative(process.cwd(), binPath)}`);
    console.log(`       Bytecode size: ${(bytecode.length / 2)} bytes`);
}

if (errors > 0) {
    console.error(`\nFinished with ${errors} error(s).`);
    process.exit(1);
} else {
    console.log('\nAll contracts compiled successfully.');
}
