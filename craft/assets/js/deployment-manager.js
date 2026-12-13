/**
 * deployment-manager.js (Version 1.8 - EVM + Solana Devnet and mainnet)
 * Manages token deployment, transaction handling, and success/error modal display.
 * The signer comes from frontend.js (ethers signer for EVM, the Phantom provider for
 * Solana). The platform fee amount and wallet come from the server
 * (api/deploy-token.php), which also verifies the payment and the deployment on-chain.
 * Solana signatures and mint addresses are base58: never change their case.
 */

/** Every API call goes through this base so the app works under /craft/. */
const API_BASE = '/craft/api';

/** All bundled Solidity templates declare uint8 public constant decimals = 18. */
const DEFAULT_TOKEN_DECIMALS = 18;

const FEE_VERIFY_ATTEMPTS = 20;
const FEE_VERIFY_INTERVAL_MS = 3000;
const SOLANA_SUCCESS_ATTEMPTS = 10;
const SOLANA_SUCCESS_INTERVAL_MS = 2000;

const sleep = (ms) => new Promise(resolve => setTimeout(resolve, ms));

/**
 * "1.5" => 150 basis points; '' => 0; NaN for anything else (negative, text, >2 decimals).
 */
function ccTaxBps(value) {
    const raw = String(value ?? '').trim();
    if (raw === '') return 0;
    const m = /^(\d{1,3})(?:\.(\d{1,2}))?$/.exec(raw);
    return m ? Number(m[1]) * 100 + Number((m[2] || '0').padEnd(2, '0')) : NaN;
}

/**
 * Every bundled EVM constructor reverts when its taxes sum above 25% (2500 bps).
 * rules = CoinCrafterData.tax_rules from includes/tax-limits.php (the server checks
 * the same sum). Returns a user-facing error, or null when the taxes are fine.
 */
function ccTotalTaxError(templateId, values, rules) {
    const fields = rules?.fields?.[templateId] || [];
    const max = Number(rules?.max_total_bps ?? 2500);
    let total = 0;
    const parts = [];
    for (const field of fields) {
        const bps = ccTaxBps(values?.[field]);
        if (Number.isNaN(bps)) return `Invalid ${field.replace(/_/g, ' ')}: use a percentage like 1.5`;
        total += bps;
        if (bps > 0) parts.push(`${field.replace(/_/g, ' ')} ${bps / 100}%`);
    }
    if (total > max) {
        return `Total tax is ${total / 100}% (${parts.join(' + ')}). The contract rejects more than ${max / 100}% total; lower your taxes.`;
    }
    return null;
}

/**
 * Main controller class for Step 7 deployment and modal handling.
 */
class DeploymentManager {
    constructor() {
        this.deploymentId = null; // Server deployment record id
        this.deploymentData = null; // Data passed from frontend.js for deployment
        this._lastConstructorArgs = null;
        this._lastConstructorArgTypes = [];
        this.inFlight = false; // Guards against double-clicks / overlapping retries
        this.idempotencyKey = null; // Reused by Retry so a paid deployment is resumed, not re-charged
        this.idempotencyIntent = null;
        this.tokenDecimals = DEFAULT_TOKEN_DECIMALS;
        this.lastContractAddress = null;

        this.setupEventListeners();
    }

    /**
     * Sets up event listeners for deployment actions and modal interactions.
     */
    setupEventListeners() {
        // The 'deployToken' button click is handled by prepareDeployment in frontend.js,
        // which then calls startDeployment here.

        document.getElementById('copyAddressBtn')?.addEventListener('click', () => this.copyToClipboard('deployedContractAddress'));
        document.getElementById('copyConstructorArgsBtn')?.addEventListener('click', () => this.copyToClipboard('constructorArgsValue'));
        document.getElementById('copyTxHashBtn')?.addEventListener('click', () => this.copyToClipboard('deploymentTxHash'));
        document.getElementById('copyDonationTxBtn')?.addEventListener('click', () => this.copyToClipboard('donationTxHash'));
        document.getElementById('viewOnExplorerBtn')?.addEventListener('click', () => {
            const link = document.getElementById('explorerLink');
            if (link.href) window.open(link.href, '_blank');
        });
        document.getElementById('downloadTrainingBtn')?.addEventListener('click', () => this.downloadPDF());
        document.getElementById('addToMetaMaskBtn')?.addEventListener('click', () => this.addToWallet());
        document.getElementById('addToPhantomBtn')?.addEventListener('click', () => this.addToWallet());
        document.getElementById('copyShareBtn')?.addEventListener('click', () => this.copyShareMessage());
        document.getElementById('shareTwitter')?.addEventListener('click', () => this.shareOnSocial('twitter'));
        document.getElementById('shareLinkedIn')?.addEventListener('click', () => this.shareOnSocial('linkedin'));
        document.getElementById('shareTelegram')?.addEventListener('click', () => this.shareOnSocial('telegram'));
        document.getElementById('createAnotherTokenBtn')?.addEventListener('click', () => this.resetForm());
        document.getElementById('retryDeploymentBtn')?.addEventListener('click', () => this.startDeployment());
        document.getElementById('contactSupportBtn')?.addEventListener('click', () => window.open('https://coincrafterpro.com/contact', '_blank'));
    }

    /**
     * POST JSON to an API endpoint. Throws with the server's message on any failure.
     */
    async apiPost(endpoint, body) {
        const response = await fetch(`${API_BASE}/${endpoint}`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': window.CoinCrafterData.csrf_token
            },
            body: JSON.stringify(body)
        });
        let result;
        try {
            result = await response.json();
        } catch (_) {
            throw new Error(`Server returned ${response.status}`);
        }
        if (!response.ok || !result.success) {
            throw new Error(result.message || `Server returned ${response.status}`);
        }
        return result;
    }

    setDeployButtonsDisabled(disabled) {
        ['deployToken', 'retryDeploymentBtn'].forEach(id => {
            const btn = document.getElementById(id);
            if (btn) btn.disabled = disabled;
        });
    }

    /**
     * Make sure the wallet is on the selected EVM chain before any money moves.
     */
    async ensureEvmChain(chainId) {
        const chain = window.CoinCrafterData.chains[chainId];
        const wanted = (chain?.chain_id_hex || '').toLowerCase();
        if (!window.ethereum) throw new Error('MetaMask not found');
        if (!/^0x[0-9a-f]+$/.test(wanted) || wanted === '0x0') {
            throw new Error('This chain is not configured for EVM deployment.');
        }

        const current = String(await window.ethereum.request({ method: 'eth_chainId' })).toLowerCase();
        if (current !== wanted) {
            this.updateDeploymentStatus(`Switching wallet to ${chain.name}...`, 3);
            try {
                await window.ethereum.request({ method: 'wallet_switchEthereumChain', params: [{ chainId: wanted }] });
            } catch (error) {
                if (error?.code === 4902 && chain.rpc_url && !chain.rpc_url.includes('YOUR_INFURA_KEY')) {
                    await window.ethereum.request({
                        method: 'wallet_addEthereumChain',
                        params: [{
                            chainId: wanted,
                            chainName: chain.name,
                            nativeCurrency: { name: chain.native_token, symbol: chain.native_token, decimals: 18 },
                            rpcUrls: [chain.rpc_url],
                            blockExplorerUrls: chain.explorer_url ? [chain.explorer_url] : []
                        }]
                    });
                } else {
                    throw new Error(`Please switch your wallet to ${chain.name} and try again.`);
                }
            }
            // A signer created before the switch is bound to the old network.
            await window.coinCrafterFrontend.refreshEvmSigner();
        }

        const network = await window.coinCrafterFrontend.getSigner().provider.getNetwork();
        if (network.chainId !== BigInt(wanted)) {
            throw new Error(`Your wallet is not on ${chain.name}. Switch networks and try again.`);
        }
    }

    /**
     * Pays the server-quoted platform fee (if any) and waits for the server to verify it.
     * The tx hash is persisted right after broadcast, so Retry never pays twice.
     */
    async payPlatformFee(fee, formData) {
        if (!fee.required) {
            this.updateDeploymentStatus('Testnet: no platform fee.', 10);
            return;
        }
        if (fee.verified) {
            this.updateDeploymentStatus('Platform fee already paid.', 10);
            return;
        }

        const signer = window.coinCrafterFrontend.getSigner();
        let txHash = fee.tx_hash;

        if (!txHash) {
            if (!fee.wallet || !ethers.isAddress(fee.wallet) || fee.wallet === ethers.ZeroAddress) {
                throw new Error('Platform fees wallet is not configured. Please contact support.');
            }
            const value = BigInt(fee.wei);
            if (value <= 0n) throw new Error('Platform fee quote is invalid. Please contact support.');

            // Pre-flight: the fee wallet must be a plain account that can receive native coin.
            const destCode = await signer.provider.getCode(fee.wallet);
            if (destCode !== '0x') {
                throw new Error('Platform fees wallet is a smart contract and cannot receive payments directly. Please contact support.');
            }

            this.updateDeploymentStatus(`Paying platform fee (${ethers.formatEther(value)} ${formData.native_token}, about $${fee.usd})...`, 5);
            const tx = await signer.sendTransaction({ to: fee.wallet, value });
            txHash = tx.hash;
            await this.recordFee(txHash); // persist before waiting
            this.updateDeploymentStatus('Waiting for the fee payment to confirm...', 8);
            await tx.wait();
        }

        for (let attempt = 0; attempt < FEE_VERIFY_ATTEMPTS; attempt++) {
            const result = await this.recordFee(txHash);
            if (result.verified) {
                this.updateDeploymentStatus('Platform fee confirmed!', 10);
                return;
            }
            await sleep(FEE_VERIFY_INTERVAL_MS);
        }
        throw new Error('Your fee payment is still confirming. Click Retry in a minute; you will not be charged again.');
    }

    async recordFee(txHash) {
        return this.apiPost('deploy-token.php', {
            action: 'record_fee',
            deployment_id: this.deploymentId,
            fee_tx_hash: txHash
        });
    }

    /**
     * Starts the token deployment process (also used by Retry).
     */
    async startDeployment() {
        if (this.inFlight) {
            this.showToast('info', 'A deployment is already in progress.');
            return;
        }
        this.inFlight = true;
        this.setDeployButtonsDisabled(true);

        try {
            this.deploymentData = window.CoinCrafterData.deploymentData;
            if (!this.deploymentData) throw new Error('No deployment data available');

            const formData = this.collectFormData();
            const isSolana = formData.chainType === 'SOLANA';
            if (isSolana && window.CoinCrafterData.chains[formData.chain_id]?.coming_soon) {
                throw new Error('Deployments on this Solana network are not available yet.');
            }
            // Solana options are validated by the same tokenConfig() that builds the mint.
            if (isSolana) this.solana = await window.coinCrafterFrontend.ensureSolanaBundle();
            if (!this.validateFormData(formData)) return;

            // Same intent => same key, so Retry resumes the existing (maybe already paid) record.
            const intent = JSON.stringify([formData.chain_id, formData.tier_id, formData.template_id,
                formData.token_name, formData.token_symbol, formData.total_supply,
                Object.entries(this.deploymentData.form_data || {}).sort()]);
            if (!this.idempotencyKey || this.idempotencyIntent !== intent) {
                this.idempotencyKey = crypto.randomUUID();
                this.idempotencyIntent = intent;
            }

            if (isSolana) {
                const provider = window.coinCrafterFrontend.getSigner();
                if (!provider?.publicKey) throw new Error('Please connect Phantom first.');
                formData.user_wallet = provider.publicKey.toBase58();
            } else {
                await this.ensureEvmChain(formData.chain_id);
                formData.user_wallet = await window.coinCrafterFrontend.getSigner().getAddress();
            }

            const record = await this.createDeploymentRecord(formData);
            this.deploymentId = record.deployment_id;

            let finalResult;
            if (isSolana) {
                await this.paySolanaFee(record.fee, formData);
                await this.deploySolanaToken(formData, record);
                finalResult = await this.confirmSolanaDeployment(formData);
            } else {
                await this.payPlatformFee(record.fee, formData);

                this.updateDeploymentStatus('Connecting to blockchain...', 30);
                const resumed = record.transaction_hash
                    ? await this.resumeEVMDeployment(formData, record.transaction_hash)
                    : false;
                if (!resumed) {
                    await this.deployEVMToken(formData);
                }

                finalResult = await this.updateDeploymentRecord({
                    contract_address: formData.contract_address,
                    transaction_hash: formData.transaction_hash,
                    block_number: formData.block_number,
                    gas_used: formData.gas_used,
                    gas_price: formData.gas_price,
                    donation_tx_hash: formData.donation_tx_hash,
                    status: 'SUCCESS'
                });
            }
            finalResult.deployment = {
                ...finalResult.deployment,
                gas_cost_native: formData.gas_cost_native,
                gas_cost_usd: formData.gas_cost_usd,
                donation_usd: formData.donation_usd
            };

            this.idempotencyKey = null; // done; the next deploy is a new intent
            this.updateDeploymentStatus('Deployment Successful!', 100);
            window.coinCrafterFrontend.showStep(7);
            this.showResultsModal(true, finalResult);
        } catch (error) {
            console.error('Deployment failed:', error);
            const translatedError = await this.handleDeploymentError(error);
            this.showResultsModal(false, translatedError);
        } finally {
            this.inFlight = false;
            this.setDeployButtonsDisabled(false);
        }
    }

    /**
     * Collects form data for deployment.
     */
    collectFormData() {
        const chain = window.CoinCrafterData.chains[this.deploymentData.chain_id] || {};
        const formData = {
            ...this.deploymentData.form_data,
            chain_id: this.deploymentData.chain_id,
            tier_id: this.deploymentData.tier_id,
            template_id: this.deploymentData.template_id,
            token_name: this.deploymentData.form_data['token_name'] || '',
            token_symbol: (this.deploymentData.form_data['token_symbol'] || '').toUpperCase(),
            total_supply: this.deploymentData.form_data['initial_supply'] || '',
            donation_percent: parseFloat(this.deploymentData.donation_percent) || 0,
            chainType: (chain.chain_type || 'EVM').toUpperCase(),
            reflection_tax: this.deploymentData.form_data['reflection_tax'] || '',
            marketing_tax: this.deploymentData.form_data['marketing_tax'] || '',
            marketing_wallet: this.deploymentData.form_data['marketing_wallet'] || '',
            native_token: chain.native_token || 'ETH'
        };
        return formData;
    }

    /**
     * Validates form data before deployment.
     */
    validateFormData(formData) {
        const errors = [];
        if (!formData.chain_id) errors.push('Chain ID is required');
        if (!formData.tier_id) errors.push('Tier ID is required');
        if (!formData.template_id) errors.push('Contract template ID is required');
        if (!formData.token_name || !/^[a-zA-Z0-9\s\-_]{1,50}$/.test(formData.token_name)) {
            errors.push('Invalid token name');
        }
        if (!formData.token_symbol || !/^[A-Z0-9]{2,10}$/.test(formData.token_symbol)) {
            errors.push('Invalid token symbol');
        }
        if (!formData.total_supply || !/^[1-9][0-9]{0,14}$/.test(formData.total_supply)) {
            errors.push('Invalid total supply');
        }
        if (formData.donation_percent < 0 || formData.donation_percent > 10) {
            errors.push('Invalid donation percentage');
        }
        const taxInRange = v => { const n = parseFloat(v); return !isNaN(n) && n >= 0.5 && n <= 10; };
        if (formData.reflection_tax && !taxInRange(formData.reflection_tax)) {
            errors.push('Invalid reflection tax percentage');
        }
        if (formData.marketing_tax && !taxInRange(formData.marketing_tax)) {
            errors.push('Invalid marketing tax percentage');
        }
        if (formData.marketing_wallet && !/^0x[a-fA-F0-9]{40}$/.test(formData.marketing_wallet)) {
            errors.push('Invalid marketing wallet address');
        }
        if (formData.chainType !== 'SOLANA') {
            // Before any fee payment or wallet tx: the constructor would revert above 25%.
            const taxError = ccTotalTaxError(formData.template_id, formData, window.CoinCrafterData?.tax_rules);
            if (taxError) errors.push(taxError);
        }
        if (formData.chainType === 'SOLANA') {
            if (!/^[0-9]$/.test(String(formData.decimals ?? ''))) {
                errors.push('Decimals must be 0-9');
            } else if (!ccSupplyFitsU64(formData.total_supply, formData.decimals)) {
                errors.push('Initial supply × 10^decimals is larger than Solana allows');
            }
            try {
                this.solana.tokenConfig(formData.template_id, formData.decimals, formData.total_supply, this.deploymentData.form_data || {});
            } catch (e) {
                errors.push(e.message);
            }
        }

        if (errors.length > 0) {
            this.showToast('error', errors.join(', '));
            return false;
        }
        return true;
    }

    /**
     * Creates (or resumes, via idempotency key) the deployment record.
     * The response carries the server-quoted fee: amount in wei, wallet, and paid state.
     */
    async createDeploymentRecord(formData) {
        try {
            const { chainType, native_token, ...fields } = formData;
            return await this.apiPost('deploy-token.php', {
                ...fields,
                action: 'create_deployment',
                idempotency_key: this.idempotencyKey
            });
        } catch (error) {
            this.showToast('error', 'Failed to create deployment record: ' + error.message);
            throw error;
        }
    }

    /**
     * Updates the deployment record with final details.
     */
    async updateDeploymentRecord(updateData) {
        try {
            return await this.apiPost('deploy-token.php', {
                action: 'update_deployment',
                deployment_id: this.deploymentId,
                ...updateData
            });
        } catch (error) {
            this.showToast('error', 'Failed to update deployment record: ' + error.message);
            throw error;
        }
    }

    contractDataFor(formData) {
        // Same key frontend.js uses in _getContractData
        return window.coinCrafterFrontend.contractDataCache[`${formData.chain_id}-${formData.template_id}`];
    }

    /**
     * A previous attempt already broadcast the deploy tx: finish from its receipt
     * instead of deploying (and paying gas for) a second contract.
     */
    async resumeEVMDeployment(formData, txHash) {
        const signer = window.coinCrafterFrontend.getSigner();
        this.updateDeploymentStatus('Resuming your earlier deployment...', 50);
        const receipt = await signer.provider.waitForTransaction(txHash, 1, 120000);
        if (!receipt || receipt.status !== 1 || !receipt.contractAddress) {
            return false;
        }
        formData.contract_address = receipt.contractAddress;
        formData.transaction_hash = receipt.hash;
        formData.block_number = receipt.blockNumber;
        formData.gas_used = receipt.gasUsed.toString();
        this.lastContractAddress = receipt.contractAddress;
        this.updateDeploymentStatus('Contract deployed!', 80);
        return true;
    }

    /**
     * Deploys an EVM-based token using Ethers.js.
     */
    async deployEVMToken(formData) {
        const contractData = this.contractDataFor(formData);
        if (!contractData) throw new Error('Contract data not found in cache');
        if (!contractData.abi || !contractData.bytecode) throw new Error('Contract ABI/bytecode not loaded — check artifacts endpoint');

        const signer = window.coinCrafterFrontend.getSigner();
        const factory = new ethers.ContractFactory(contractData.abi, contractData.bytecode, signer);

        const constructorArgs = this.prepareConstructorArgs(formData, contractData.constructor);
        this._lastConstructorArgs = constructorArgs;
        this._lastConstructorArgTypes = contractData.constructor?.inputs?.map(i => i.type) || [];
        this.updateDeploymentStatus('Estimating gas...', 40);
        const deployTx = await factory.getDeployTransaction(...constructorArgs);
        const gasEstimate = await signer.provider.estimateGas({ ...deployTx, from: await signer.getAddress() });
        const feeData = await signer.provider.getFeeData();
        const gasPrice = feeData.gasPrice;
        const estimatedCost = ethers.formatEther(gasEstimate * gasPrice);

        this.updateDeploymentStatus(`Deploying contract (est. cost: ${estimatedCost} ${formData.native_token})`, 50);
        const contract = await factory.deploy(...constructorArgs, { gasLimit: gasEstimate, gasPrice });

        // Persist the deploy tx hash right away so a retry can resume instead of redeploying.
        const pendingTx = contract.deploymentTransaction();
        try {
            await this.apiPost('deploy-token.php', {
                action: 'update_deployment',
                deployment_id: this.deploymentId,
                transaction_hash: pendingTx.hash
            });
        } catch (error) {
            console.warn('Could not persist deploy tx hash yet:', error.message);
        }

        await contract.waitForDeployment();
        const receipt = await pendingTx.wait();

        formData.contract_address = await contract.getAddress();
        formData.transaction_hash = receipt.hash;
        formData.block_number = receipt.blockNumber;
        formData.gas_used = receipt.gasUsed.toString();
        formData.gas_price = gasPrice.toString();
        formData.gas_cost_native = estimatedCost;
        formData.gas_cost_usd = await this.convertToUSD(estimatedCost, formData.native_token);
        this.lastContractAddress = formData.contract_address;

        this.tokenDecimals = Number(await contract.decimals());
        if (this.tokenDecimals !== DEFAULT_TOKEN_DECIMALS) {
            console.warn(`Token reports ${this.tokenDecimals} decimals; supply was encoded with ${DEFAULT_TOKEN_DECIMALS}.`);
        }

        if (formData.donation_percent > 0) {
            await this.handleDonationTransfer(formData, formData.contract_address);
        }

        this.updateDeploymentStatus('Contract deployed!', 80);
    }

    solanaConnection(chainId) {
        const chain = window.CoinCrafterData.chains[chainId];
        if (!chain?.rpc_url) throw new Error('Solana RPC is not configured for this chain.');
        return this.solana.connect(chain.rpc_url);
    }

    /**
     * Pays the server-quoted SOL platform fee (mainnet only; Devnet is free like every
     * testnet). The signature is recorded before broadcast, so Retry never pays twice.
     */
    async paySolanaFee(fee, formData) {
        if (!fee.required) {
            this.updateDeploymentStatus('Devnet: no platform fee.', 10);
            return;
        }
        if (fee.verified) {
            this.updateDeploymentStatus('Platform fee already paid.', 10);
            return;
        }
        let signature = fee.tx_hash;
        if (!signature) {
            if (!fee.wallet || !this.solana.isAddress(fee.wallet)) {
                throw new Error('Platform fees wallet is not configured. Please contact support.');
            }
            const lamports = BigInt(fee.lamports || '0');
            if (lamports <= 0n) throw new Error('Platform fee quote is invalid. Please contact support.');
            this.updateDeploymentStatus(`Paying platform fee (${Number(lamports) / 1e9} SOL, about $${fee.usd})...`, 5);
            signature = await this.solana.payFee(this.solanaConnection(formData.chain_id), window.coinCrafterFrontend.getSigner(),
                { from: formData.user_wallet, to: fee.wallet, lamports: fee.lamports },
                (sig) => this.recordFee(sig)); // persist before broadcast
        }
        for (let attempt = 0; attempt < FEE_VERIFY_ATTEMPTS; attempt++) {
            const result = await this.recordFee(signature);
            if (result.verified) {
                this.updateDeploymentStatus('Platform fee confirmed!', 10);
                return;
            }
            await sleep(FEE_VERIFY_INTERVAL_MS);
        }
        throw new Error('Your fee payment is still confirming. Click Retry in a minute; you will not be charged again.');
    }

    /**
     * Creates the SPL / Token-2022 mint with Phantom (one transaction, see
     * scripts/solana/entry.mjs). Resumes an earlier confirmed mint instead of minting twice.
     */
    async deploySolanaToken(formData, record) {
        const connection = this.solanaConnection(formData.chain_id);
        const provider = window.coinCrafterFrontend.getSigner();

        if (record.transaction_hash && record.contract_address) {
            this.updateDeploymentStatus('Checking your earlier Solana transaction...', 35);
            const state = await this.solana.signatureState(connection, record.transaction_hash);
            if (state === 'confirmed') {
                formData.transaction_hash = record.transaction_hash;
                formData.contract_address = record.contract_address;
                this.lastContractAddress = record.contract_address;
                this.tokenDecimals = Number(formData.decimals);
                this.updateDeploymentStatus('Token already created! Verifying on-chain...', 85);
                return;
            }
        }

        const donationWallet = window.CoinCrafterData.wallets?.donation?.solana;
        const useDonation = formData.donation_percent > 0 && donationWallet
            && donationWallet !== '11111111111111111111111111111111' && this.solana.isAddress(donationWallet);
        if (formData.donation_percent > 0 && !useDonation) {
            this.showToast('info', 'Donation wallet is not configured; skipping the donation.');
        }

        this.updateDeploymentStatus('Approve the token creation in Phantom...', 40);
        const result = await this.solana.deployMint(connection, provider, {
            template: formData.template_id,
            payer: formData.user_wallet,
            decimals: Number(formData.decimals),
            supply: formData.total_supply,
            name: formData.token_name,
            symbol: formData.token_symbol,
            options: this.deploymentData.form_data || {},
            donationPercent: useDonation ? formData.donation_percent : 0,
            donationWallet: useDonation ? donationWallet : null,
        }, async ({ signature, mint }) => {
            // Persist before broadcast so a closed tab or Retry can resume this mint.
            await this.apiPost('deploy-token.php', {
                action: 'update_deployment',
                deployment_id: this.deploymentId,
                transaction_hash: signature,
                contract_address: mint
            });
            this.updateDeploymentStatus('Sending to Solana...', 60);
        });

        formData.transaction_hash = result.signature;
        formData.contract_address = result.mint;
        if (result.donationAta) formData.donation_tx_hash = result.signature;
        formData.gas_cost_native = (result.rentLamports / 1e9).toFixed(6);
        formData.gas_cost_usd = null; // rent only; the USD estimate was shown in Step 5
        this.lastContractAddress = result.mint;
        this.tokenDecimals = Number(formData.decimals);
        this.updateDeploymentStatus('Token created! Verifying on-chain...', 85);
    }

    /**
     * Marks the deployment SUCCESS; the server re-reads the tx and the mint from the
     * chain. Retries briefly while the RPC catches up.
     */
    async confirmSolanaDeployment(formData) {
        let lastError = null;
        for (let attempt = 0; attempt < SOLANA_SUCCESS_ATTEMPTS; attempt++) {
            try {
                return await this.apiPost('deploy-token.php', {
                    action: 'update_deployment',
                    deployment_id: this.deploymentId,
                    contract_address: formData.contract_address,
                    transaction_hash: formData.transaction_hash,
                    donation_tx_hash: formData.donation_tx_hash || '',
                    status: 'SUCCESS'
                });
            } catch (error) {
                lastError = error;
                if (!/not confirmed yet/i.test(error.message)) throw error;
                await sleep(SOLANA_SUCCESS_INTERVAL_MS);
            }
        }
        throw lastError || new Error('Solana transaction is still confirming. Click Retry in a minute.');
    }

    /**
     * Maps form data to contract constructor inputs. ABI input names carry a
     * leading underscore (_name, _initialSupply, ...); unknown inputs fail loudly.
     */
    prepareConstructorArgs(formData, constructorInfo) {
        const toBP = (val) => ethers.parseUnits(val || '0', 2); // decimal % → basis points BigInt
        const toAddr = (val) => (val && /^0x[0-9a-fA-F]{40}$/.test(val)) ? val : ethers.ZeroAddress;
        const supply = () => ethers.parseUnits(formData.total_supply, DEFAULT_TOKEN_DECIMALS);
        const args = [];
        (constructorInfo?.inputs || []).forEach(input => {
            const key = input.name.replace(/^_+/, '');
            switch (key) {
                // ── Core ──────────────────────────────────────────────
                case 'name':             args.push(formData.token_name); break;
                case 'symbol':           args.push(formData.token_symbol); break;
                case 'initialSupply':
                case 'totalSupply':      args.push(supply()); break;
                // ── Tax fields (all in basis points) ──────────────────
                case 'reflectionTax':    args.push(toBP(formData.reflection_tax)); break;
                case 'marketingTax':     args.push(toBP(formData.marketing_tax)); break;
                case 'liquidityTax':     args.push(toBP(formData.liquidity_tax)); break;
                case 'burnTax':          args.push(toBP(formData.burn_tax)); break;
                case 'dividendTax':      args.push(toBP(formData.dividend_tax)); break;
                case 'buybackTax':       args.push(toBP(formData.buyback_tax)); break;
                case 'governanceTax':    args.push(toBP(formData.governance_tax)); break;
                case 'yieldTax':         args.push(toBP(formData.yield_tax)); break;
                // ── Wallet fields ─────────────────────────────────────
                case 'marketingWallet':  args.push(toAddr(formData.marketing_wallet)); break;
                case 'liquidityWallet':  args.push(toAddr(formData.liquidity_wallet)); break;
                case 'developmentWallet':args.push(toAddr(formData.development_wallet)); break;
                case 'founderWallet':    args.push(toAddr(formData.founder_wallet)); break;
                case 'taxWallet':        args.push(toAddr(formData.tax_wallet)); break;
                case 'reserveWallet':    args.push(toAddr(formData.reserve_wallet)); break;
                case 'treasuryWallet':   args.push(toAddr(formData.treasury_wallet)); break;
                case 'stakingWallet':    args.push(toAddr(formData.staking_wallet)); break;
                default:
                    throw new Error(`Unsupported constructor input "${input.name}" for this template`);
            }
        });
        return args;
    }

    /**
     * Transfers donation_percent of the new supply to the donation wallet (EVM).
     */
    async handleDonationTransfer(formData, contractAddress) {
        const donationWallet = window.CoinCrafterData.wallets.donation.evm;
        if (!donationWallet || !ethers.isAddress(donationWallet) || donationWallet === ethers.ZeroAddress) {
            // Never "donate" to the zero address: that burns the user's tokens.
            this.showToast('info', 'Donation wallet is not configured; skipping the donation.');
            return;
        }
        const contractData = this.contractDataFor(formData);
        if (!contractData?.abi) throw new Error('Contract ABI not loaded for donation transfer');

        const signer = window.coinCrafterFrontend.getSigner();
        const contract = new ethers.Contract(contractAddress, contractData.abi, signer);
        const total = ethers.parseUnits(formData.total_supply, this.tokenDecimals);
        const donationAmount = total * BigInt(Math.round(formData.donation_percent * 100)) / 10000n;

        this.updateDeploymentStatus('Initiating donation transfer...', 85);
        const tx = await contract.transfer(donationWallet, donationAmount);
        await tx.wait();

        formData.donation_tx_hash = tx.hash;
        formData.donation_usd = null; // a brand-new token has no market price
        this.updateDeploymentStatus('Donation transferred!', 90);
    }

    /**
     * Converts a native-coin amount to USD for display only. Returns null when no
     * price is available; never guesses.
     */
    async convertToUSD(amount, nativeToken) {
        const coinIds = { ETH: 'ethereum', BNB: 'binancecoin', MATIC: 'polygon-ecosystem-token', POL: 'polygon-ecosystem-token', AVAX: 'avalanche-2', SOL: 'solana' };
        const coinId = coinIds[String(nativeToken).toUpperCase()];
        if (!coinId) return null;
        try {
            const response = await fetch(`https://api.coingecko.com/api/v3/simple/price?ids=${coinId}&vs_currencies=usd`);
            const data = await response.json();
            const price = data[coinId]?.usd;
            return price ? (parseFloat(amount) * price).toFixed(2) : null;
        } catch (error) {
            console.error('USD conversion failed:', error);
            return null;
        }
    }

    /**
     * Updates deployment status UI (progress bar and text).
     */
    updateDeploymentStatus(message, percentage) {
        const progressBar = document.getElementById('deployProgressBar');
        const progressText = document.getElementById('deployProgressText');
        if (progressBar && progressText) {
            progressBar.style.width = `${percentage}%`;
            progressBar.setAttribute('aria-valuenow', percentage);
            progressText.textContent = message;
            progressBar.parentElement.classList.remove('d-none');
        }
        this.showToast('info', message);
    }

    /**
     * Handles deployment errors and translates them via API.
     */
    async handleDeploymentError(error) {
        const fallback = {
            plain_english: 'An error occurred during deployment.',
            suggested_action: 'Please check your settings and try again.'
        };
        let translation = fallback;
        try {
            const response = await fetch(`${API_BASE}/translate-error.php`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': window.CoinCrafterData.csrf_token
                },
                body: JSON.stringify({
                    error_code: error.code || 'UNKNOWN',
                    error_message: error.message || 'Unknown error',
                    chain_id: this.deploymentData?.chain_id || '',
                    deployment_id: this.deploymentId || 0,
                    user_wallet: window.CoinCrafterData.current_wallet || ''
                })
            });
            const result = await response.json();
            translation = result.translation || fallback;
        } catch (translateError) {
            console.error('Error translation failed:', translateError);
        }
        return {
            error_code: error.code || 'UNKNOWN',
            error_type: error.name || 'Error',
            raw_error_message: error.message || 'Unknown error',
            reason: error.shortMessage || error.message || 'Unknown error',
            transaction_hash: error.transactionHash || error.receipt?.hash || 'N/A',
            translation
        };
    }

    /**
     * Displays success or error modal with deployment results.
     */
    showResultsModal(isSuccess, data) {
        const successModalEl = document.getElementById('deploymentSuccessModal');
        const errorModalEl = document.getElementById('deploymentErrorModal');

        if (isSuccess && data.deployment) {
            const d = data.deployment;
            document.getElementById('deployedTokenName').textContent = d.token_name || 'N/A';
            document.getElementById('deployedTokenSymbol').textContent = d.token_symbol || 'N/A';
            document.getElementById('deployedTokenSupply').textContent = d.total_supply || 'N/A';
            document.getElementById('deployedChainName').textContent = window.CoinCrafterData.chains[this.deploymentData.chain_id]?.name || 'N/A';
            document.getElementById('deployedContractAddress').value = d.contract_address || 'N/A';
            document.getElementById('deployedPlatformFee').textContent = `$${d.platform_fee_usd || '0.00'}`;
            document.getElementById('deployedGasFees').textContent = `${d.gas_cost_native || '0'} ${d.native_token || 'N/A'}` + (d.gas_cost_usd ? ` (${d.gas_cost_usd})` : '');
            document.getElementById('deployedDonation').textContent = d.donation_usd > 0 ? `$${d.donation_usd}` : 'None';
            document.getElementById('deployedTotalCost').textContent = d.total_cost_usd ? `${d.total_cost_usd}` : 'See wallet history';
            document.getElementById('deploymentTxHash').value = d.transaction_hash || 'N/A';
            document.getElementById('deploymentBlockNumber').textContent = d.block_number || 'N/A';
            document.getElementById('deploymentTimestamp').textContent = d.deployed_at || new Date().toLocaleString();

            // Constructor args (EVM only) — ABI-encoded hex for Etherscan verification
            const constructorArgsRow = document.getElementById('constructorArgsRow');
            const constructorArgsValue = document.getElementById('constructorArgsValue');
            if (this._lastConstructorArgTypes.length > 0 && this._lastConstructorArgs?.length > 0) {
                try {
                    const encoded = ethers.AbiCoder.defaultAbiCoder()
                        .encode(this._lastConstructorArgTypes, this._lastConstructorArgs)
                        .slice(2); // strip 0x
                    constructorArgsValue.value = encoded;
                    constructorArgsRow.style.display = 'block';
                } catch (e) {
                    constructorArgsRow.style.display = 'none';
                }
            } else {
                constructorArgsRow.style.display = 'none';
            }

            document.getElementById('explorerLink').href = ccExplorerUrl(this.deploymentData.chain_id, 'address', d.contract_address);
            document.getElementById('explorerName').textContent = window.CoinCrafterData.chains[this.deploymentData.chain_id]?.name || 'Block Explorer';
            document.getElementById('donationRow').style.display = d.donation_usd > 0 ? 'flex' : 'none';
            document.getElementById('donationTxRow').style.display = d.donation_tx_hash ? 'block' : 'none';
            document.getElementById('donationTxHash').value = d.donation_tx_hash || 'N/A';
            const shareMessage = `Check out my new token: ${d.token_name} (${d.token_symbol}) on ${window.CoinCrafterData.chains[this.deploymentData.chain_id]?.name}! View it at ${ccExplorerUrl(this.deploymentData.chain_id, 'address', d.contract_address)}`;
            document.getElementById('shareMessage').value = shareMessage;
            new bootstrap.Modal(successModalEl, { backdrop: 'static', keyboard: false }).show();
        } else if (!isSuccess && data.translation) {
            const chainId = this.deploymentData?.chain_id || window.coinCrafterFrontend?.selectedChain;
            const chainName = window.CoinCrafterData.chains[chainId]?.name || '';
            document.getElementById('errorChainName').textContent = chainName ? ' on ' + chainName : '';
            document.getElementById('errorPlainEnglish').textContent = data.translation.plain_english || 'An error occurred during deployment.';
            // Surface the real reason (server or wallet message) instead of burying it in Technical Details.
            const reasonEl = document.getElementById('errorReason');
            const reason = String(data.reason || '').trim();
            const showReason = reason && reason !== 'Unknown error' && reason !== data.translation.plain_english;
            reasonEl.textContent = showReason ? 'Reason: ' + reason.slice(0, 300) : '';
            reasonEl.classList.toggle('d-none', !showReason);
            document.getElementById('errorSuggestedAction').textContent = data.translation.suggested_action || 'Please check your settings and try again.';
            document.getElementById('errorCode').textContent = data.error_code || 'UNKNOWN';
            document.getElementById('errorType').textContent = data.error_type || 'UNKNOWN';
            document.getElementById('rawErrorMessage').textContent = data.raw_error_message || 'N/A';
            document.getElementById('failedTxHash').textContent = data.transaction_hash || 'N/A';
            document.getElementById('errorTimestamp').textContent = new Date().toLocaleString();
            new bootstrap.Modal(errorModalEl, { backdrop: 'static', keyboard: false }).show();
        }
    }

    /**
     * Copies text to clipboard.
     */
    async copyToClipboard(elementId) {
        try {
            const element = document.getElementById(elementId);
            await navigator.clipboard.writeText(element.value);
            this.showToast('success', 'Copied to clipboard!');
        } catch (error) {
            this.showToast('error', 'Failed to copy to clipboard');
        }
    }

    /**
     * Copies the share message to clipboard.
     */
    async copyShareMessage() {
        try {
            const shareMessage = document.getElementById('shareMessage');
            await navigator.clipboard.writeText(shareMessage.value);
            this.showToast('success', 'Share message copied to clipboard!');
        } catch (error) {
            this.showToast('error', 'Failed to copy share message');
        }
    }

    /**
     * Shares token details on social media platforms.
     */
    shareOnSocial(platform) {
        try {
            const shareMessage = document.getElementById('shareMessage').value;
            let shareUrl;
            switch (platform) {
                case 'twitter':
                    shareUrl = `https://twitter.com/intent/tweet?text=${encodeURIComponent(shareMessage)}`;
                    break;
                case 'linkedin':
                    shareUrl = `https://www.linkedin.com/sharing/share-offsite/?url=${encodeURIComponent(shareMessage.split('View it at ')[1])}&title=${encodeURIComponent('My New Token')}`;
                    break;
                case 'telegram':
                    shareUrl = `https://t.me/share/url?url=${encodeURIComponent(shareMessage.split('View it at ')[1])}&text=${encodeURIComponent(shareMessage)}`;
                    break;
                default:
                    throw new Error('Unsupported social platform');
            }
            window.open(shareUrl, '_blank');
        } catch (error) {
            this.showToast('error', 'Failed to share on ' + platform + ': ' + error.message);
        }
    }

    /**
     * Downloads PDF training guide. Server errors are shown, never saved as a .pdf.
     */
    async downloadPDF() {
        const pdfModal = new bootstrap.Modal(document.getElementById('pdfDownloadModal'), { backdrop: 'static', keyboard: false });
        try {
            this.showToast('info', 'Generating PDF...');
            pdfModal.show();
            const response = await fetch(`${API_BASE}/generate-pdf.php`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': window.CoinCrafterData.csrf_token
                },
                body: JSON.stringify({ deployment_id: this.deploymentId })
            });
            const contentType = response.headers.get('Content-Type') || '';
            if (!response.ok || !contentType.includes('application/pdf')) {
                let message = `Server returned ${response.status}`;
                try {
                    const body = await response.json();
                    message = body.message || message;
                } catch (_) { /* not JSON */ }
                throw new Error(message);
            }
            const blob = await response.blob();
            const url = window.URL.createObjectURL(blob);
            const safeName = (this.deploymentData.form_data.token_name || 'Token').replace(/[^A-Za-z0-9_-]+/g, '_');
            const a = document.createElement('a');
            a.href = url;
            a.download = `CoinCrafter_Training_Guide_${safeName}.pdf`;
            a.click();
            window.URL.revokeObjectURL(url);
            this.showToast('success', 'PDF downloaded successfully');
        } catch (error) {
            this.showToast('error', 'Failed to generate PDF: ' + error.message);
        } finally {
            pdfModal.hide();
        }
    }

    /**
     * Adds token to wallet (MetaMask or Phantom).
     */
    async addToWallet() {
        try {
            const chainType = (window.CoinCrafterData.chains[this.deploymentData.chain_id]?.chain_type || 'EVM').toUpperCase();
            if (chainType === 'EVM' && window.ethereum && this.lastContractAddress) {
                await window.ethereum.request({
                    method: 'wallet_watchAsset',
                    params: {
                        type: 'ERC20',
                        options: {
                            address: this.lastContractAddress,
                            symbol: (this.deploymentData.form_data.token_symbol || '').toUpperCase(),
                            decimals: this.tokenDecimals,
                            image: ''
                        }
                    }
                });
                this.showToast('success', 'Token added to MetaMask');
            } else if (chainType === 'SOLANA' && window.solana) {
                const devnet = window.CoinCrafterData.chains[this.deploymentData.chain_id]?.is_testnet;
                this.showToast('info', 'Phantom lists the new token automatically once your wallet holds it' + (devnet ? ' (switch Phantom to Devnet for Solana Devnet tokens).' : '.'));
            } else {
                this.showToast('error', 'Wallet addition not supported for this chain');
            }
        } catch (error) {
            this.showToast('error', 'Failed to add token to wallet: ' + error.message);
        }
    }

    /**
     * Shares token via social media or link.
     */
    shareToken() {
        try {
            const shareData = {
                title: `Check out my new token: ${this.deploymentData.form_data.token_name}`,
                text: `I just created ${this.deploymentData.form_data.token_name} on ${window.CoinCrafterData.chains[this.deploymentData.chain_id]?.name}!`,
                url: ccExplorerUrl(this.deploymentData.chain_id, 'address', this.lastContractAddress)
            };
            if (navigator.share) {
                navigator.share(shareData);
            } else {
                this.copyToClipboard('deployedContractAddress');
                this.showToast('info', 'Contract address copied! Share it manually.');
            }
        } catch (error) {
            this.showToast('error', 'Failed to share token: ' + error.message);
        }
    }

    /**
     * Resets form for creating another token.
     */
    resetForm() {
        window.location.reload();
    }

    /**
     * Displays a toast notification.
     */
    showToast(type, message) {
        const toastElement = document.getElementById(`${type}Toast`);
        const messageElement = document.getElementById(`${type}ToastMessage`);
        if (toastElement && messageElement) {
            messageElement.textContent = message;
            const toast = new bootstrap.Toast(toastElement);
            toast.show();
        }
    }
}
