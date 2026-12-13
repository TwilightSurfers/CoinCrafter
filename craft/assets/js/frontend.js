/**
 * /craft/assets/js/frontend.js (Version 2.8.3 - Refactored Wallet Connection)
 * Handles frontend logic for Coin Crafter Pro, rendering forms from CoinCrafterData.form_options.
 * Wallet connection logic is now centralized to prevent race conditions.
 * The `signer` object is created on-demand and stored, then passed to the deployment manager.
 */

/** Largest u64 token amount (Solana). */
const CC_U64_MAX = 18446744073709551615n;

/** True when supply × 10^decimals fits a u64 (supply: positive integer string, decimals 0-9). */
function ccSupplyFitsU64(supply, decimals) {
    const d = Number(decimals);
    if (!/^[1-9][0-9]*$/.test(String(supply)) || !Number.isInteger(d) || d < 0 || d > 9) return false;
    return BigInt(supply) * 10n ** BigInt(d) <= CC_U64_MAX;
}

/** Explorer link for an address/tx; appends the chain's suffix (?cluster=devnet on Solana Devnet). */
function ccExplorerUrl(chainId, kind, id) {
    const chain = window.CoinCrafterData?.chains?.[chainId];
    if (!chain?.explorer_url || !id) return '#';
    return chain.explorer_url.replace(/\/+$/, '') + '/' + kind + '/' + encodeURIComponent(id) + (chain.explorer_suffix || '');
}

class CoinCrafterFrontend {
    constructor() {
        this.selectedChain = null;
        this.selectedTier = null;
        this.selectedContractTemplateId = null;
        this.contractDataCache = {};
        this.isConnecting = false;
        this.signer = null;
        this.walletAddress = null;

        this.setupEventListeners();
        this.initializeDonationControls();
        this.updateWalletDetection();
        console.log('[DEBUG] CoinCrafterFrontend initialized');
    }

    /**
     * Fetches contract data from CoinCrafterData instead of API
     */
   async _getContractData() {
        const cacheKey = `${this.selectedChain}-${this.selectedContractTemplateId}`;
        if (this.contractDataCache[cacheKey]) {
            console.log('[DEBUG] Using cached contract data for', cacheKey);
            return this.contractDataCache[cacheKey];
        }

        const contractData = {
            contract_name: window.CoinCrafterData.contract_templates[this.selectedContractTemplateId]?.name || '',
            tier: window.CoinCrafterData.tiers[this.selectedTier?.id]?.name || '',
            form_options: window.CoinCrafterData.form_options[this.selectedContractTemplateId]?.form_options || [],
            abi: null,
            bytecode: null,
            constructor: null
        };

        // Fetch ABI + bytecode for EVM contracts
        const chainType = window.CoinCrafterData.chains[this.selectedChain]?.chain_type || 'EVM';
        const artifactsEndpoint = window.CoinCrafterData.apiEndpoints.contract;
        if (chainType === 'EVM' && artifactsEndpoint) {
            try {
                const response = await fetch(
                    `${artifactsEndpoint}?template_id=${encodeURIComponent(this.selectedContractTemplateId)}`
                );
                if (response.ok) {
                    const artifacts = await response.json();
                    if (artifacts.success) {
                        contractData.abi = artifacts.abi;
                        contractData.bytecode = artifacts.bytecode;
                        // Extract constructor definition for prepareConstructorArgs
                        contractData.constructor = artifacts.abi.find(e => e.type === 'constructor') || { inputs: [] };
                        console.log('[DEBUG] Loaded ABI + bytecode for', this.selectedContractTemplateId);
                    }
                }
            } catch (err) {
                console.warn('[WARN] Could not load contract artifacts:', err.message);
            }
        }

        this.contractDataCache[cacheKey] = contractData;
        console.log('[DEBUG] Fetched contract data:', contractData);
        return contractData;
    }

    /**
     * Renders form from JSON, matching evergrow_form.html two-column layout
     */
    _renderFormFromJSON(contractData) {
        const { contract_name, tier, form_options } = contractData;

        if (!Array.isArray(form_options)) {
            console.error('[ERROR] form_options is not an array:', form_options);
            return '<p class="text-danger">Invalid form definition.</p>';
        }

        const prefix = `${tier.toLowerCase()}_${contract_name.toLowerCase().replace(/[\s\W]+/g, '_')}_`;

        const groups = form_options.reduce((acc, field) => {
            const group = field.group || 'General';
            if (!acc[group]) acc[group] = { left: [], right: [] };
            acc[group][field.column || 'left'].push(field);
            return acc;
        }, {});

        let html = '';
        for (const group in groups) {
            html += `
                <fieldset class="mb-4">
                    <legend class="h5 mb-3">${group}</legend>
                    <div class="row">
                        <div class="col-md-6">`;

            groups[group].left.forEach(field => {
                html += this._renderSingleField(field, prefix);
            });

            html += `</div><div class="col-md-6">`;

            groups[group].right.forEach(field => {
                html += this._renderSingleField(field, prefix);
            });

            html += `</div></div></fieldset>`;
        }

        return html;
    }

    /**
     * Renders a single form field with Bootstrap styling and mock-7.html tooltips
     */
    _renderSingleField(field, prefix) {
        const id = `${prefix}${field.id}`;
        const name = field.id;
        let html = `<div class="mb-3">`;

        const required = field.required ? 'required' : '';
        const tooltipText = this._getTooltipText(field.id);
        const tooltip = tooltipText ? `<span class="ms-1" data-bs-toggle="tooltip" title="${tooltipText}"><i class="fas fa-circle-question"></i></span>` : '';

        if (field.type === 'note') {
            // Read-only guidance (no input, nothing submitted).
            return `<div class="mb-3"><div class="form-label">${field.label}</div>`
                + `<div class="alert alert-info small py-2 mb-0" id="${id}" role="note"><i class="fas fa-circle-info me-1"></i>${field.description || ''}</div></div>`;
        }

        html += `<label for="${id}" class="form-label">${field.label}${tooltip}</label>`;

        switch (field.type) {
            case 'text':
            case 'number':
                const inputType = field.type;
                const pattern = field.pattern ? `pattern="${field.pattern}"` : '';
                const placeholder = field.placeholder ? `placeholder="${field.placeholder}"` : '';
                const maxlength = field.maxlength ? `maxlength="${field.maxlength}"` : '';
                const inputmode = field.inputmode ? `inputmode="${field.inputmode}"` : '';
                const disabled = field.disabled ? 'disabled' : '';
                html += `
                    <input
                        type="${inputType}"
                        class="form-control"
                        id="${id}"
                        name="${name}"
                        ${pattern}
                        ${placeholder}
                        ${maxlength}
                        ${inputmode}
                        ${required}
                        ${disabled}
                    >
                    <div class="invalid-feedback">${field.error_message || `Please provide a valid ${field.label.toLowerCase()}.`}</div>
                `;
                if (field.description) {
                    html += `<small class="form-text text-muted">${field.description}</small>`;
                }
                break;
            case 'select':
                html += `
                    <select class="form-select" id="${id}" name="${name}" ${required}>
                        <option value="">Select an option</option>
                `;
                if (field.options && Array.isArray(field.options)) {
                    field.options.forEach(option => {
                        const selected = field.default !== undefined && String(field.default) === String(option.value) ? ' selected' : '';
                        html += `<option value="${option.value}"${selected}>${option.label}</option>`;
                    });
                }
                html += `
                    </select>
                    <div class="invalid-feedback">${field.error_message || `Please select a ${field.label.toLowerCase()}.`}</div>
                    <small class="form-text text-muted" id="${id}_help">${field.description || ''}</small>
                `;
                break;
            case 'radio':
                html += `<div class="form-check">`;
                if (field.options && Array.isArray(field.options)) {
                    field.options.forEach(option => {
                        const radioId = `${id}_${option.value}`;
                        html += `
                            <div class="form-check">
                                <input
                                    class="form-check-input"
                                    type="radio"
                                    name="${name}"
                                    id="${radioId}"
                                    value="${option.value}"
                                    ${required}
                                >
                                <label class="form-check-label" for="${radioId}">${option.label}</label>
                            </div>
                        `;
                    });
                }
                html += `</div>`;
                if (field.description) {
                    html += `<small class="form-text text-muted">${field.description}</small>`;
                }
                html += `<div class="invalid-feedback">${field.error_message || `Please select a ${field.label.toLowerCase()}.`}</div>`;
                break;
            case 'checkbox':
                html += `
                    <div class="form-check">
                        <input
                            class="form-check-input"
                            type="checkbox"
                            id="${id}"
                            name="${name}"
                            ${required}
                        >
                        <label class="form-check-label" for="${id}">${field.label}</label>
                        <div class="invalid-feedback">${field.error_message || `Please check ${field.label.toLowerCase()}.`}</div>
                    </div>
                `;
                if (field.description) {
                    html += `<small class="form-text text-muted">${field.description}</small>`;
                }
                break;
        }

        html += `</div>`;
        return html;
    }

    /**
     * Returns tooltip text from mock-7.html for all fields across 15 contracts
     */
    _getTooltipText(fieldId) {
        const tooltips = {
            'token_name': 'Enter a valid token name (1–50 characters, alphanumeric, spaces, hyphens, underscores).',
            'token_symbol': 'Enter a valid token symbol (2–10 uppercase letters).',
            'initial_supply': 'Enter a valid integer (1 to 1 quadrillion, no scientific notation).',
            'initial_supply_options': 'Select an option or enter manually to enable the Initial Supply field.',
            'reflection_tax': 'Select a reflection tax percentage.',
            'marketing_tax': 'Select a marketing tax percentage.',
            'liquidity_tax': 'Select a liquidity tax percentage.',
            'burn_tax': 'Select a burn tax percentage.',
            'dividend_tax': 'Select a dividend tax percentage.',
            'buyback_tax': 'Select a buyback tax percentage.',
            'governance_tax': 'Select a governance tax percentage.',
            'yield_tax': 'Select a yield tax percentage.',
            'transfer_fee': 'Select a transfer fee percentage.',
            'decimals': 'Places after the decimal point (0-9, default 6). Initial supply × 10^decimals must fit in a u64.',
            'marketing_wallet': 'Enter a valid Ethereum address (0x followed by 40 hexadecimal characters).',
            'liquidity_wallet': 'Enter a valid Ethereum address (0x followed by 40 hexadecimal characters).',
            'treasury_wallet': 'Enter a valid wallet address for this chain (0x… on EVM, base58 on Solana). EVM: leave blank to use your connected wallet. Solana: leave blank for no treasury allocation.',
            'staking_wallet': 'Enter a valid wallet address for this chain (0x… on EVM, base58 on Solana). EVM: leave blank to use your connected wallet. Solana: leave blank for no reserve allocation.',
            'treasury_percent': 'Share of the initial supply minted straight to the treasury wallet (0-20%).',
            'staking_percent': 'Share of the initial supply minted straight to the staking / rewards reserve wallet (0-20%).',
            'transfer_fee_max': 'Optional cap on the fee for one transfer, in whole tokens. Blank = no cap.',
            'metadata_uri': 'Optional https:// link to your token JSON (image, description). Stored on-chain in the Token-2022 metadata.',
            'revoke_mint_authority': 'Fixed supply: nobody can ever mint more tokens after launch. Cannot be undone.',
            'freeze_authority': 'Keep the power to freeze any holder account. Many DEXs and buyers avoid tokens with a freeze authority.',
            'interest_rate': 'Token-2022 interest-bearing display rate. Wallets show balances growing at this rate; no new tokens are minted.',
            'permanent_delegate': 'Your wallet can move or burn tokens from any holder account at any time.',
            'pausable': 'Your wallet can pause and resume all transfers, mints and burns.',
            'development_wallet': 'Enter a valid Ethereum address (0x followed by 40 hexadecimal characters).',
            'founder_wallet': 'Enter a valid Ethereum address (0x followed by 40 hexadecimal characters).',
            'tax_wallet': 'Enter a valid Ethereum address (0x followed by 40 hexadecimal characters).',
            'reserve_wallet': 'Enter a valid Ethereum address (0x followed by 40 hexadecimal characters).',
            'dividend_wallet': 'Enter a valid Ethereum address (0x followed by 40 hexadecimal characters).',
            'non_transferable': 'Soulbound: holders can never transfer the token to another wallet.'
        };
        return tooltips[fieldId] || '';
    }

    /**
     * Attaches listeners for dynamic form interactions and initializes tooltips
     */
    _attachDynamicFormListeners(contractData) {
        const { contract_name, tier } = contractData;
        const prefix = `${tier.toLowerCase()}_${contract_name.toLowerCase().replace(/[\s\W]+/g, '_')}_`;

        const initialSupplyOptions = document.querySelectorAll(`input[name="initial_supply_options"]`);
        const initialSupplyInput = document.getElementById(`${prefix}initial_supply`);

        if (initialSupplyOptions.length > 0 && initialSupplyInput) {
            initialSupplyOptions.forEach(radio => {
                radio.addEventListener('change', (e) => {
                    if (e.target.value === 'manual') {
                        initialSupplyInput.disabled = false;
                        initialSupplyInput.readOnly = false;
                        initialSupplyInput.value = '';
                        initialSupplyInput.focus();
                    } else {
                        initialSupplyInput.disabled = false;
                        initialSupplyInput.readOnly = true;
                        initialSupplyInput.value = e.target.value;
                    }
                    this._applySupplyGuard(prefix);
                });
            });
        }

        // Solana: initial supply × 10^decimals must fit in a u64.
        const decimalsSelect = document.getElementById(`${prefix}decimals`);
        if (decimalsSelect) {
            decimalsSelect.addEventListener('change', () => this._applySupplyGuard(prefix));
            initialSupplyInput?.addEventListener('input', () => this._applySupplyGuard(prefix));
            this._applySupplyGuard(prefix);
        }

        document.querySelectorAll('#tokenConfigForm input, #tokenConfigForm select, #tokenConfigForm input[type="checkbox"]').forEach(input => {
            input.addEventListener('input', () => {
                const errorDiv = input.nextElementSibling;
                if (errorDiv && errorDiv.classList.contains('invalid-feedback')) {
                    const pattern = input.getAttribute('pattern');
                    if (pattern && !new RegExp(pattern).test(input.value) && input.type !== 'checkbox') {
                        errorDiv.style.display = 'block';
                    } else if (input.required && !input.value && input.type !== 'checkbox') {
                        errorDiv.style.display = 'block';
                    } else if (input.type === 'checkbox' && input.required && !input.checked) {
                        errorDiv.style.display = 'block';
                    } else {
                        errorDiv.style.display = 'none';
                    }
                }
            });
        });

        // Initialize Bootstrap tooltips for form fields
        const tooltipTriggerList = document.querySelectorAll('#dynamicFormContainer [data-bs-toggle="tooltip"]');
        tooltipTriggerList.forEach(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl));
    }

    /**
     * Solana u64 guard: marks the supply and decimals fields invalid when
     * supply × 10^decimals > 18,446,744,073,709,551,615. Returns true when it fits.
     */
    _applySupplyGuard(prefix) {
        const decimalsSelect = document.getElementById(`${prefix}decimals`);
        const supplyInput = document.getElementById(`${prefix}initial_supply`);
        if (!decimalsSelect || !supplyInput) return true;
        const decimals = decimalsSelect.value;
        const supply = supplyInput.value;
        const fits = !supply || !/^[1-9][0-9]*$/.test(supply) || decimals === '' || ccSupplyFitsU64(supply, decimals);
        const message = fits ? '' : 'Initial supply × 10^decimals is larger than Solana allows. Lower the supply or the decimals.';
        decimalsSelect.setCustomValidity(message);
        supplyInput.setCustomValidity(message);
        const help = document.getElementById(`${prefix}decimals_help`);
        if (help && decimals !== '') {
            const max = CC_U64_MAX / (10n ** BigInt(decimals));
            help.textContent = `Max supply at ${decimals} decimals: ${max.toLocaleString('en-US')}`;
            help.classList.toggle('text-danger', !fits);
            help.classList.toggle('text-muted', fits);
        }
        return fits;
    }

    /**
     * Loads craft/assets/js/solana.bundle.js once (only for Solana chains).
     */
    ensureSolanaBundle() {
        if (window.CoinCrafterSolana) return Promise.resolve(window.CoinCrafterSolana);
        if (!this._solanaBundlePromise) {
            this._solanaBundlePromise = new Promise((resolve, reject) => {
                const script = document.createElement('script');
                script.src = window.CoinCrafterData.solana_bundle_url;
                script.async = true;
                script.onload = () => window.CoinCrafterSolana
                    ? resolve(window.CoinCrafterSolana)
                    : reject(new Error('Solana library did not initialize'));
                script.onerror = () => {
                    this._solanaBundlePromise = null;
                    reject(new Error('Could not load the Solana library. Check your connection and try again.'));
                };
                document.head.appendChild(script);
            });
        }
        return this._solanaBundlePromise;
    }

    /**
     * Initializes donation controls for Step 5
     */
    initializeDonationControls() {
        const supportYes = document.getElementById('supportYes');
        const supportNo = document.getElementById('supportNo');
        const donationControls = document.querySelector('.donation-controls');
        const donationPercent = document.getElementById('donationPercent');

        if (supportYes && supportNo && donationControls && donationPercent) {
            supportYes.addEventListener('change', () => {
                donationControls.classList.remove('disabled-donation');
                donationPercent.disabled = false;
                this.updateDonationPreview();
            });
            supportNo.addEventListener('change', () => {
                donationControls.classList.add('disabled-donation');
                donationPercent.disabled = true;
                donationPercent.value = '0';
                this.updateDonationPreview();
            });
        }
    }

    /**
     * Updates wallet detection for MetaMask and Phantom
     */
    updateWalletDetection() {
        const metaMaskBtn = document.getElementById('connectMetaMask');
        const phantomBtn = document.getElementById('connectPhantom');
        if (!this.selectedChain) { // FIX: Add null check to prevent error on load
            return;
        }
        const chainType = window.CoinCrafterData.chains[this.selectedChain]?.chain_type || 'EVM';

        if (metaMaskBtn && phantomBtn) {
            metaMaskBtn.disabled = chainType !== 'EVM' || !window.ethereum;
            // A Solana network that is not enabled server-side shows as "coming soon".
            const comingSoon = !!window.CoinCrafterData.chains[this.selectedChain]?.coming_soon;
            phantomBtn.disabled = comingSoon || chainType !== 'SOLANA' || !window.solana?.isPhantom;
        }
    }

    /**
     * Sends API requests for validation, estimation, etc.
     */
    async _fetchAPI(endpoint, data) {
        const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'include',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': window.CoinCrafterData.csrf_token
            },
            body: JSON.stringify(data)
        });
        if (!response.ok) {
            let errorMsg = `API error ${response.status}`;
            try {
                const errBody = await response.json();
                errorMsg = errBody.message || errorMsg;
                console.error('[API Error]', endpoint, errBody);
            } catch (_) {}
            throw new Error(errorMsg);
        }
        return await response.json();
    }

    /**
     * Displays toast notifications
     */
    showToast(type, message) {
        const toastId = `${type}Toast`;
        const toastMessageId = `${type}ToastMessage`;
        const toastEl = document.getElementById(toastId);
        const toastMessageEl = document.getElementById(toastMessageId);

        if (toastEl && toastMessageEl) {
            toastMessageEl.textContent = message;
            const toast = new bootstrap.Toast(toastEl, { delay: 5000 });
            toast.show();
        }
    }

    /**
     * Sets up event listeners for all steps
     */
    setupEventListeners() {
        // Step-specific selections
        document.getElementById('chainSelect')?.addEventListener('change', (e) => this.handleChainSelection(e.target.value));
        document.querySelectorAll('.card-selectable').forEach(card => {
            card.addEventListener('click', () => this.handleTierSelection(card));
        });
        document.getElementById('contractSelect')?.addEventListener('change', (e) => this.handleContractSelection(e.target.value));
        document.getElementById('termsCheck')?.addEventListener('change', (e) => this.handleTermsCheck(e.target.checked));

        // Wallet and deployment
        document.getElementById('connectMetaMask')?.addEventListener('click', () => this.connectWallet('metamask'));
        document.getElementById('connectPhantom')?.addEventListener('click', () => this.connectWallet('phantom'));
        document.getElementById('deployToken')?.addEventListener('click', () => this.prepareDeployment());

        // Step navigation
        document.querySelectorAll('.back-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const step = parseInt(btn.dataset.prevStep);
                if (step) this.showStep(step);
            });
        });

        ['continueStep1', 'continueStep2', 'continueStep3'].forEach(id => {
            document.getElementById(id)?.addEventListener('click', (e) => {
                const step = parseInt(e.target.dataset.nextStep);
                if (step) this.showStep(step);
            });
        });

        document.getElementById('continueStep4')?.addEventListener('click', () => this.validateAndContinueStep4());

        document.getElementById('continueTerms')?.addEventListener('click', () => {
            const termsCheck = document.getElementById('termsCheck');
            if (termsCheck && termsCheck.checked) {
                termsCheck.classList.remove('is-invalid');
                this.showStep(6);
            } else {
                termsCheck?.classList.add('is-invalid');
            }
        });

        // Listener for donation slider
        document.getElementById('donationPercent')?.addEventListener('input', () => this.updateDonationPreview());

        // Listener for changes in the config form to keep donation preview updated
        document.getElementById('tokenConfigForm')?.addEventListener('input', () => this.updateDonationPreview());
    }

    /**
     * Handles blockchain selection in Step 1
     */
    handleChainSelection(chainId) {
        this.selectedChain = chainId;
        this.selectedTier = null;
        this.selectedContractTemplateId = null;
        this.contractDataCache = {};

        // Reset tier cards and radios
        document.querySelectorAll('.card-selectable').forEach(c => c.classList.remove('card-selected'));
        document.querySelectorAll('input[name="tier"]').forEach(r => r.checked = false);
        // Re-run contract options now that the tier radio is cleared (shows all for new chain)
        if (typeof window.updateContractOptions === 'function') window.updateContractOptions();

        // Clear configuration form
        const formContainer = document.getElementById('dynamicFormContainer');
        if (formContainer) formContainer.innerHTML = '';

        // Hide continue buttons from previous selections
        ['continueStep2', 'continueStep3', 'continueStep4'].forEach(id => {
            document.getElementById(id)?.classList.add('d-none');
        });

        // Reset gas estimate display
        const gasEstimateEl = document.getElementById('gasEstimate');
        if (gasEstimateEl) gasEstimateEl.textContent = 'Select a contract to view.';

        const chainData = window.CoinCrafterData.chains[this.selectedChain];
        // Testnets charge no platform fee: say so on the Step 2 tier cards.
        document.querySelectorAll('.tier-fee-badge').forEach(badge => {
            badge.textContent = chainData?.is_testnet ? 'Free on testnet' : badge.dataset.mainnetLabel;
        });
        document.querySelectorAll('.tier-fee-note').forEach(note => {
            note.textContent = chainData?.is_testnet ? 'no platform fee' : 'platform fee';
        });
        if (chainData) {
            document.getElementById('chainDescription').textContent = chainData.friendly_text || 'Selected blockchain.';
            const faucetTip = document.getElementById('chainFaucetTip');
            if (faucetTip) {
                faucetTip.classList.toggle('d-none', !chainData.faucet_url);
                const faucetLink = document.getElementById('chainFaucetLink');
                if (faucetLink && chainData.faucet_url) faucetLink.href = chainData.faucet_url;
            }
            if (chainData.chain_type === 'SOLANA' && !chainData.coming_soon) {
                this.ensureSolanaBundle().catch(err => this.showToast('error', err.message));
            }
            document.getElementById('pageTitle').innerHTML = `<i class="fa-regular fa-paper-plane"></i> Create Your Token on: ${chainData.name}`;
            this.updateWalletDetection();
        }
        this._updateInfoBar();
        this.showStep(2);
    }

    /**
     * Handles tier selection in Step 2
     */
    handleTierSelection(selectedCard) {
        document.querySelectorAll('.card-selectable').forEach(c => c.classList.remove('card-selected'));
        selectedCard.classList.add('card-selected');
        const radio = selectedCard.querySelector('input[name="tier"]');
        radio.checked = true;
        // Dispatch change so jQuery's updateContractOptions re-filters the dropdown for this tier
        radio.dispatchEvent(new Event('change', { bubbles: true }));
        this.selectedTier = { id: selectedCard.dataset.tier, price: selectedCard.dataset.price };
        this.contractDataCache = {};
        this._updateInfoBar();
        this.showStep(3);
    }

    /**
     * Handles contract selection in Step 3
     */
    handleContractSelection(templateId) {
        if (!templateId) return;
        this.selectedContractTemplateId = templateId;

        // Update audit report and source code links
        const contractInfo = window.CoinCrafterData.contract_templates[templateId];
        const auditLink = document.getElementById('auditReportLink');
        const sourceLink = document.getElementById('contractSourceLink');
        const linksContainer = document.getElementById('contractInfoLinks');
        const separator = linksContainer?.querySelector('.link-separator');

        if (auditLink || sourceLink) {
            const hasAudit = contractInfo && contractInfo.audit_report_url && contractInfo.audit_report_url !== '#';
            const hasSource = contractInfo && contractInfo.contract_source_url && contractInfo.contract_source_url !== '#';

            if (auditLink) {
                auditLink.href = hasAudit ? contractInfo.audit_report_url : '#';
                auditLink.style.display = hasAudit ? 'inline' : 'none';
            }
            if (sourceLink) {
                sourceLink.href = hasSource ? contractInfo.contract_source_url : '#';
                sourceLink.style.display = hasSource ? 'inline' : 'none';
            }
            if (separator) separator.style.display = hasAudit && hasSource ? 'inline' : 'none';
            if (linksContainer) linksContainer.style.display = (hasAudit || hasSource) ? 'block' : 'none';
        }

        this._updateInfoBar();
        this.updateConfigurationForm();
        document.getElementById('continueStep3').classList.remove('d-none');
    }

    /**
     * Handles terms checkbox in Step 5
     */
    handleTermsCheck(isChecked) {
        const termsCheck = document.getElementById('termsCheck');
        if (termsCheck) {
            termsCheck.classList.toggle('is-invalid', !isChecked);
        }
    }

    /**
     * Validates the Step 4 form and proceeds if valid.
     */
    async validateAndContinueStep4() {
        const form = document.getElementById('tokenConfigForm');
        if (!form) {
            this.showToast('error', 'Configuration form not found.');
            return;
        }

        form.classList.add('was-validated');
        const decimalsField = form.querySelector('[name="decimals"]');
        if (decimalsField) this._applySupplyGuard(decimalsField.id.replace(/decimals$/, ''));

        // EVM contracts revert when their taxes sum above 25%: stop here, before any fee.
        const chainType = window.CoinCrafterData.chains[this.selectedChain]?.chain_type || 'EVM';
        const taxRules = window.CoinCrafterData.tax_rules;
        const taxFields = taxRules?.fields?.[this.selectedContractTemplateId] || [];
        const taxError = chainType === 'EVM' && typeof ccTotalTaxError === 'function'
            ? ccTotalTaxError(this.selectedContractTemplateId, Object.fromEntries(new FormData(form).entries()), taxRules)
            : null;
        taxFields.forEach(name => form.querySelector(`[name="${name}"]`)?.classList.toggle('is-invalid', !!taxError));
        if (taxError) {
            this.showToast('error', taxError);
            form.querySelector(`[name="${taxFields[0]}"]`)?.focus();
            return;
        }

        if (form.checkValidity()) {
            this.showStep(5);
        } else {
            this.showToast('error', 'Please correct the highlighted errors before continuing.');
            const firstInvalid = form.querySelector(':invalid');
            if (firstInvalid) {
                firstInvalid.focus();
                firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        }
    }

    /**
     * Updates configuration form in Step 4
     */
    async updateConfigurationForm() {
        const formContainer = document.getElementById('dynamicFormContainer');
        formContainer.innerHTML = '<div class="text-center p-5"><div class="spinner-border" role="status"><span class="visually-hidden">Loading...</span></div></div>';

        try {
            const contractData = await this._getContractData();

            if (contractData && contractData.form_options) {
                const renderedHtml = this._renderFormFromJSON(contractData);
                formContainer.innerHTML = renderedHtml;

                const form = document.getElementById('tokenConfigForm');
                if(form) form.setAttribute('novalidate', '');

                this._attachDynamicFormListeners(contractData);
                await this.updateCostEstimates();

                document.getElementById('continueStep4').classList.remove('d-none');
            } else {
                formContainer.innerHTML = '<p class="text-danger">Could not load configuration. The contract JSON file is missing.</p>';
            }
        } catch (error) {
            console.error('[ERROR] Error loading configuration form:', error);
            formContainer.innerHTML = `<p class="text-danger">Error loading configuration form. Please try selecting the contract again.</p>`;
        }
    }

    /**
     * Updates cost estimates in Step 3
     */
    async updateCostEstimates() {
        const gasEstimateEl = document.getElementById('gasEstimate');
        if (!this.selectedContractTemplateId || !this.selectedTier) {
            gasEstimateEl.textContent = 'Select a contract to view.';
            return;
        }
        gasEstimateEl.textContent = 'Estimating...';

        try {
            const result = await this._fetchAPI(window.CoinCrafterData.apiEndpoints.estimate, {
                chain_id: this.selectedChain,
                tier_id: this.selectedTier.id,
                template_id: this.selectedContractTemplateId
            });
            if (result.is_testnet) {
                // Test coins are free: never show a real-money USD figure on a testnet.
                gasEstimateEl.textContent = result.unit === 'lamports'
                    ? `Free (devnet): ~${result.gas_cost_native} devnet SOL for rent + network fees, $0.00 platform fee`
                    : `Free (testnet): ${result.gas_estimate} gas paid in test ${result.native_token}, $0.00 platform fee`;
            } else {
                gasEstimateEl.textContent = result.unit === 'lamports'
                    ? `~${result.gas_cost_native} SOL for rent + network fees (~$${result.gas_cost_usd})`
                    : `${result.gas_estimate} gas (~$${result.gas_cost_usd})`;
            }
        } catch (error) {
            gasEstimateEl.textContent = 'Could not estimate costs.';
        }
    }

    /**
     * Updates the donation preview text in Step 5.
     */
    updateDonationPreview() {
        const form = document.getElementById('tokenConfigForm');
        if (!form) return;

        const tokenNameInput = form.querySelector('[name="token_name"]');
        const initialSupplyInput = form.querySelector('[name="initial_supply"]');
        const donationPercentSlider = document.getElementById('donationPercent');

        const tokenName = tokenNameInput?.value || 'Your Token';
        const initialSupply = parseInt(initialSupplyInput?.value, 10) || 0;
        const donationPercent = parseFloat(donationPercentSlider?.value) || 0;

        const donationAmount = Math.floor(initialSupply * (donationPercent / 100));

        // Update all relevant spans (elements may not exist if step 5 hasn't rendered yet)
        const set = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
        set('donationAmount', donationAmount.toLocaleString());
        set('tokenName', tokenName);
        set('tokenNameDisplay', tokenName);
        set('donationPercentDisplay', donationPercent.toFixed(2));
        set('tokenInitialSupplyAmt', initialSupply.toLocaleString());
        this._updateInfoBar();
    }

    /**
     * Connects to MetaMask or Phantom wallet
     */
    async connectWallet(walletType) {
        if (this.isConnecting) {
            this.showToast('info', 'Wallet connection already in progress.');
            return;
        }

        this.isConnecting = true;
        const connectBtn = document.getElementById(walletType === 'metamask' ? 'connectMetaMask' : 'connectPhantom');
        if(connectBtn) connectBtn.disabled = true;

        try {
            const chainType = window.CoinCrafterData.chains[this.selectedChain]?.chain_type || 'EVM';

            if (walletType === 'metamask' && chainType === 'EVM') {
                if (!window.ethereum) throw new Error('MetaMask not found');
                const provider = new ethers.BrowserProvider(window.ethereum);
                this.signer = await provider.getSigner();
                this.walletAddress = await this.signer.getAddress();
            } else if (walletType === 'phantom' && window.CoinCrafterData.chains[this.selectedChain]?.coming_soon) {
                throw new Error('Deployments on this Solana network are not available yet.');
            } else if (walletType === 'phantom' && chainType === 'SOLANA') {
                if (!window.solana?.isPhantom) throw new Error('Phantom wallet not found');
                const response = await window.solana.connect();
                this.walletAddress = response.publicKey.toBase58();
                // For Solana, the wallet object itself is the signer
                this.signer = window.solana;
            } else {
                throw new Error('Selected wallet is not compatible with the chosen blockchain.');
            }

            window.CoinCrafterData.current_wallet = this.walletAddress;
            this.updateWalletButtonText(walletType, this.walletAddress);
            this.showToast('success', `${walletType} connected: ${this.walletAddress.substring(0, 6)}...`);
            document.getElementById('deployToken').disabled = false;
        } catch (error) {
            this.showToast('error', `Connection failed: ${error.message}`);
            if(connectBtn) connectBtn.disabled = false;
        } finally {
            this.isConnecting = false;
        }
    }

    /**
     * Returns the stored signer object.
     */
    getSigner() {
        return this.signer;
    }

    /**
     * Rebuilds the EVM signer after a wallet network switch; ethers v6 providers
     * are bound to the network they were created on.
     */
    async refreshEvmSigner() {
        if (!window.ethereum) throw new Error('MetaMask not found');
        const provider = new ethers.BrowserProvider(window.ethereum);
        this.signer = await provider.getSigner();
        this.walletAddress = await this.signer.getAddress();
        window.CoinCrafterData.current_wallet = this.walletAddress;
        return this.signer;
    }

    /**
     * Updates wallet button text after connection
     */
    updateWalletButtonText(walletType, walletAddress) {
        const metaMaskBtn = document.getElementById('connectMetaMask');
        const phantomBtn = document.getElementById('connectPhantom');
        if (walletType === 'metamask' && metaMaskBtn) {
            metaMaskBtn.innerHTML = `<i class="fa-solid fa-check"></i> Connected: ${walletAddress.substring(0, 6)}...`;
            metaMaskBtn.disabled = true;
        } else if (walletType === 'phantom' && phantomBtn) {
            phantomBtn.innerHTML = `<i class="fa-solid fa-check"></i> Connected: ${walletAddress.substring(0, 6)}...`;
            phantomBtn.disabled = true;
        }
    }

    /**
     * Prepares and validates data for deployment
     */
    async prepareDeployment() {
        if (!this.signer) {
            this.showToast('error', 'Please connect your wallet before deploying.');
            return;
        }

        try {
            const form = document.getElementById('tokenConfigForm');
            const formData = new FormData(form);
            const configData = Object.fromEntries(formData.entries());

            const data = {
                chain_id: this.selectedChain,
                tier_id: this.selectedTier.id,
                template_id: this.selectedContractTemplateId,
                donation_percent: document.getElementById('donationPercent').value,
                form_data: configData
            };

            // Pass the necessary data to the deployment manager
            window.CoinCrafterData.deploymentData = data;
            window.deploymentManager.startDeployment();

        } catch (error) {
            this.showToast('error', `Deployment preparation failed: ${error.message}`);
        }
    }

    /**
     * Refreshes the sticky selection info bar beneath the progress bar.
     * Reads current state from this.selected* and the live config form.
     */
    _updateInfoBar() {
        const chainIconMap = {
            ETH: 'fab fa-ethereum', SEPOLIA: 'fab fa-ethereum',
            BASE: 'fab fa-ethereum', BASESEP: 'fab fa-ethereum',
            BNB: 'fas fa-link',     BNBTEST: 'fas fa-link',
            POLY: 'fas fa-bolt',    AMOY: 'fas fa-bolt',
            AVAX: 'fas fa-mountain', FUJI: 'fas fa-mountain',
            SOL: 'fas fa-sun',      SOLDEV: 'fas fa-sun'
        };
        const tierIconMap = {
            BASIC: 'fas fa-coins', ADVANCED: 'fas fa-rocket', PREMIUM: 'fas fa-crown'
        };

        const setChip = (chipId, valueId, isSet, label, iconId, iconClass) => {
            const chip = document.getElementById(chipId);
            const val  = document.getElementById(valueId);
            if (!chip || !val) return;
            chip.classList.toggle('is-set', isSet);
            val.textContent = isSet ? label : '—';
            if (iconId && iconClass) {
                const ic = document.getElementById(iconId);
                if (ic) ic.className = iconClass;
            }
        };

        const chainData    = this.selectedChain ? window.CoinCrafterData?.chains?.[this.selectedChain] : null;
        const tierData     = this.selectedTier   ? window.CoinCrafterData?.tiers?.[this.selectedTier.id] : null;
        const contractData = this.selectedContractTemplateId
            ? window.CoinCrafterData?.contract_templates?.[this.selectedContractTemplateId] : null;

        setChip('infoChipChain',    'infoChainValue',    !!chainData,    chainData?.name,    'infoChainIcon', chainIconMap[this.selectedChain] || 'fas fa-link');
        setChip('infoChipTier',     'infoTierValue',     !!tierData,     tierData?.name,     'infoTierIcon',  tierIconMap[this.selectedTier?.id] || 'fas fa-layer-group');
        setChip('infoChipContract', 'infoContractValue', !!contractData, contractData?.name, null, null);

        const nameInput = document.querySelector('#dynamicFormContainer [name="token_name"]');
        const symInput  = document.querySelector('#dynamicFormContainer [name="token_symbol"]');
        const tokenName = nameInput?.value?.trim();
        const tokenSym  = symInput?.value?.trim();
        const tokenLabel = tokenName ? (tokenSym ? `${tokenName} (${tokenSym})` : tokenName) : null;
        setChip('infoChipToken', 'infoTokenValue', !!tokenLabel, tokenLabel, null, null);
    }

    /**
     * Shows a specific step in the accordion
     */
    showStep(step) {
        const collapseEl = document.getElementById(`step${step}`);
        if (collapseEl) {
            bootstrap.Collapse.getOrCreateInstance(collapseEl, { toggle: false }).show();

            collapseEl.addEventListener('shown.bs.collapse', function scrollToStep() {
                collapseEl.removeEventListener('shown.bs.collapse', scrollToStep);
                const header = collapseEl.previousElementSibling;
                if (header) {
                    const stickyEl = document.querySelector('.stepper-container');
                    const offset = (stickyEl ? stickyEl.offsetHeight : 0) + 12;
                    const y = header.getBoundingClientRect().top + window.scrollY - offset;
                    window.scrollTo({ top: y, behavior: 'smooth' });
                }
            });
        }

        const stepperItems = document.querySelectorAll('#progressStepper li');
        stepperItems.forEach(item => {
            const itemStep = parseInt(item.dataset.step);
            const circle = item.querySelector('.step-circle');

            // First, reset item to its default state
            item.classList.remove('active', 'completed');
            circle.textContent = itemStep;

            // Then, apply the correct state
            if (itemStep < step) {
                item.classList.add('completed');
                circle.innerHTML = '<i class="fa-solid fa-check"></i>';
            } else if (itemStep === step) {
                item.classList.add('active');
            }
        });

        const progressBar = document.getElementById('progressBar');
        const progress = ((step - 1) / 6) * 100;
        progressBar.style.width = `${progress}%`;
        progressBar.textContent = step === 1 ? 'Select Blockchain' : step === 2 ? 'Select Tier' : step === 3 ? 'Select Contract' : step === 4 ? 'Configure Token' : step === 5 ? 'Accept Terms' : step === 6 ? 'Deploy Token' : 'View Results';
        window.currentStep = step;

        // --- New logic for Step 5 ---
        if (step === 5) {
            // Trigger the donation preview update as soon as the step is shown
            this.updateDonationPreview();

            // Trigger the checkbox blink animation
            const termsCheck = document.getElementById('termsCheck');
            if (termsCheck) {
                termsCheck.classList.add('blink-checkbox');
                setTimeout(() => {
                    termsCheck.classList.remove('blink-checkbox');
                }, 3000); // Animation lasts for 3 seconds
            }
        }
    }
}
