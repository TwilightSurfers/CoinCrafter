// scripts/solana/entry.mjs
// Source for craft/assets/js/solana.bundle.js (build: node scripts/build-solana-bundle.mjs).
// Exposes window.CoinCrafterSolana: builds and signs SPL / Token-2022 mint transactions
// for Phantom. The browser never holds a private key except the fresh mint keypair.
// Which options each template wires comes from craft/contracts/solana-templates.json,
// the same file craft/includes/solana.php validates and verifies against.
import { Buffer } from 'buffer';
import bs58 from 'bs58';
import {
    Connection, Keypair, PublicKey, SystemProgram, Transaction,
} from '@solana/web3.js';
import {
    TOKEN_PROGRAM_ID, TOKEN_2022_PROGRAM_ID, ASSOCIATED_TOKEN_PROGRAM_ID,
    MINT_SIZE, ExtensionType, getMintLen, TYPE_SIZE, LENGTH_SIZE, AuthorityType,
    getAssociatedTokenAddressSync,
    createInitializeMint2Instruction,
    createAssociatedTokenAccountInstruction,
    createAssociatedTokenAccountIdempotentInstruction,
    createMintToInstruction,
    createSetAuthorityInstruction,
    createInitializeMetadataPointerInstruction,
    createInitializeTransferFeeConfigInstruction,
    createInitializeNonTransferableMintInstruction,
    createInitializeInterestBearingMintInstruction,
    createInitializePermanentDelegateInstruction,
    createInitializePausableConfigInstruction,
} from '@solana/spl-token';
import { createInitializeInstruction, pack } from '@solana/spl-token-metadata';
import SPEC from '../../craft/contracts/solana-templates.json';

export const U64_MAX = 18446744073709551615n;
export const TEMPLATE_SPEC = SPEC;
const PROGRAMS = { spl: TOKEN_PROGRAM_ID, token2022: TOKEN_2022_PROGRAM_ID };
export const TEMPLATES = Object.freeze(Object.fromEntries(
    Object.entries(SPEC.templates).map(([id, t]) => [id, PROGRAMS[t.program]])));
const URI_RE = new RegExp(SPEC.limits.metadata_uri_pattern);

/** supply * 10^decimals as a BigInt. supply: positive integer string; decimals: 0-9. */
export function toBaseUnits(supply, decimals) {
    if (!/^[1-9][0-9]*$/.test(String(supply))) throw new Error('Supply must be a positive whole number');
    const d = Number(decimals);
    if (!Number.isInteger(d) || d < 0 || d > 9) throw new Error('Decimals must be 0-9');
    return BigInt(supply) * 10n ** BigInt(d);
}

export function supplyFitsU64(supply, decimals) {
    try {
        return toBaseUnits(supply, decimals) <= U64_MAX;
    } catch (_) {
        return false;
    }
}

/** Percent string ("2.5") to basis points, within [minBps, maxBps]. */
function percentToBps(value, label, minBps, maxBps) {
    const raw = String(value ?? '').trim();
    if (!/^[0-9]{1,2}(\.[0-9]{1,2})?$/.test(raw)) throw new Error(label + ' must be a percentage');
    const bps = Math.round(Number(raw) * 100);
    if (bps < minBps || bps > maxBps) throw new Error(label + ' must be ' + (minBps / 100) + '-' + (maxBps / 100) + '%');
    return bps;
}

/** Split the supply: donationPercent (0-10, two decimals) goes to the donation wallet. */
export function splitDonation(totalBase, donationPercent) {
    const bps = BigInt(Math.round((Number(donationPercent) || 0) * 100));
    if (bps < 0n || bps > 1000n) throw new Error('Donation must be 0-10%');
    const donation = totalBase * bps / 10000n;
    return { owner: totalBase - donation, donation };
}

/** Transfer fee percent ("0.5".."10") to basis points. */
export function feePercentToBps(percent) {
    return percentToBps(percent, 'Transfer fee', SPEC.limits.transfer_fee_bps_min, SPEC.limits.transfer_fee_bps_max);
}

const isOn = (v) => v === true || v === 'on' || v === '1' || v === 1 || v === 'true';
const blank = (v) => v === undefined || v === null || String(v).trim() === '';

/**
 * Normalized, validated options for one template from raw form values. Options a template
 * does not list in solana-templates.json are ignored. Mirrors cc_sol_token_config() in
 * craft/includes/solana.php field for field.
 */
export function tokenConfig(template, decimals, supply, raw = {}) {
    const spec = SPEC.templates[template];
    if (!spec) throw new Error('Template not available on Solana: ' + template);
    const has = (f) => spec.features.includes(f);
    const d = Number(decimals);
    const total = toBaseUnits(supply, d);
    if (total > U64_MAX) throw new Error('Initial supply x 10^decimals is larger than Solana allows');

    let transferFeeBps = null;
    if (has('transfer_fee')) {
        const v = raw.transfer_fee;
        if (spec.transfer_fee_required || !(blank(v) || String(v).trim() === '0')) transferFeeBps = feePercentToBps(v);
    }
    let transferFeeMax = transferFeeBps === null ? null : total;
    if (transferFeeBps !== null && has('transfer_fee_max') && !blank(raw.transfer_fee_max)) {
        const max = toBaseUnits(String(raw.transfer_fee_max).trim(), d);
        if (max > U64_MAX) throw new Error('Maximum transfer fee x 10^decimals is larger than Solana allows');
        transferFeeMax = max;
    }
    const uri = has('metadata_uri') && !blank(raw.metadata_uri) ? String(raw.metadata_uri).trim() : '';
    if (uri !== '' && !URI_RE.test(uri)) throw new Error('Metadata URI must be an https:// link (up to 120 characters)');

    const allocations = [];
    for (const key of ['treasury', 'staking']) {
        if (!has(key + '_wallet')) continue;
        const wallet = blank(raw[key + '_wallet']) ? '' : String(raw[key + '_wallet']).trim();
        const bps = blank(raw[key + '_percent']) ? 0 : percentToBps(raw[key + '_percent'], key + ' allocation', 0, SPEC.limits.allocation_bps_max);
        if (bps > 0 && wallet === '') throw new Error('Enter the ' + key + ' wallet for its allocation');
        if (wallet !== '' && !isAddress(wallet)) throw new Error('Invalid ' + key + ' wallet address');
        if (bps > 0) allocations.push({ key, wallet, bps });
    }
    const interestRateBps = has('interest_rate') && !blank(raw.interest_rate)
        ? percentToBps(raw.interest_rate, 'Interest rate', 0, SPEC.limits.interest_rate_bps_max) : 0;

    return {
        template,
        program: spec.program,
        decimals: d,
        supplyBase: total,
        transferFeeBps,
        transferFeeMax,
        feeWithdrawWallet: transferFeeBps !== null && has('treasury_wallet') && !blank(raw.treasury_wallet) ? String(raw.treasury_wallet).trim() : null,
        metadataUri: uri,
        nonTransferable: has('non_transferable') && isOn(raw.non_transferable),
        revokeMintAuthority: has('revoke_mint_authority') && isOn(raw.revoke_mint_authority),
        freezeAuthority: has('freeze_authority') && isOn(raw.freeze_authority),
        interestRateBps: interestRateBps > 0 ? interestRateBps : null,
        permanentDelegate: has('permanent_delegate') && isOn(raw.permanent_delegate),
        pausable: has('pausable') && isOn(raw.pausable),
        allocations,
    };
}

/** Token-2022 mint extensions a config needs, in initialization order. */
export function mintExtensions(cfg) {
    if (cfg.program !== 'token2022') return [];
    const ext = [ExtensionType.MetadataPointer];
    if (cfg.transferFeeBps !== null) ext.push(ExtensionType.TransferFeeConfig);
    if (cfg.nonTransferable) ext.push(ExtensionType.NonTransferable);
    if (cfg.interestRateBps !== null) ext.push(ExtensionType.InterestBearingConfig);
    if (cfg.permanentDelegate) ext.push(ExtensionType.PermanentDelegate);
    if (cfg.pausable) ext.push(ExtensionType.PausableConfig);
    return ext;
}

/**
 * Account sizes for the mint. Token-2022: createAccount gets the extension space;
 * the rent must also cover the TokenMetadata the program reallocs in later.
 * Accepts a config from tokenConfig() or (legacy) a template id + { transferFeeBps }.
 */
export function mintSizes(cfgOrTemplate, { name = '', symbol = '', transferFeeBps = null, mint = PublicKey.default, updateAuthority = PublicKey.default } = {}) {
    const cfg = typeof cfgOrTemplate === 'string'
        ? { program: SPEC.templates[cfgOrTemplate]?.program, transferFeeBps, nonTransferable: false, interestRateBps: null, permanentDelegate: false, pausable: false, metadataUri: '' }
        : cfgOrTemplate;
    if (!cfg.program) throw new Error('Template not available on Solana: ' + cfgOrTemplate);
    if (cfg.program === 'spl') return { space: MINT_SIZE, rentSpace: MINT_SIZE };
    const space = getMintLen(mintExtensions(cfg));
    const metadataLen = TYPE_SIZE + LENGTH_SIZE + pack({ mint, updateAuthority, name, symbol, uri: cfg.metadataUri || '', additionalMetadata: [] }).length;
    return { space, rentSpace: space + metadataLen };
}

/**
 * Build the one mint transaction (unsigned). Instructions:
 *   createAccount,
 *   Token-2022 only: initialize MetadataPointer [, TransferFeeConfig] [, NonTransferable]
 *                    [, InterestBearingConfig] [, PermanentDelegate] [, PausableConfig],
 *   initializeMint2 (mint authority = wallet, freeze authority = wallet or none),
 *   Token-2022 only: initialize TokenMetadata (name, symbol, uri),
 *   create owner ATA, mintTo owner,
 *   [create donation / treasury / staking ATA, mintTo each],
 *   [setAuthority MintTokens -> none]   (fixed supply)
 * Every allocation is minted straight to its wallet, so total supply is exact and no
 * transfer fee applies to it.
 */
export async function buildMintTransaction(p) {
    if (!TEMPLATES[p.template]) throw new Error('Template not available on Solana: ' + p.template);
    const raw = { ...(p.options || {}) };
    if (p.transferFeePercent != null && raw.transfer_fee === undefined) raw.transfer_fee = p.transferFeePercent;
    const cfg = tokenConfig(p.template, p.decimals, p.supply, raw);
    const programId = PROGRAMS[cfg.program];
    const is2022 = cfg.program === 'token2022';
    const payer = new PublicKey(p.payer);
    const mint = p.mint.publicKey;
    const total = cfg.supplyBase;

    const { space, rentSpace } = mintSizes(cfg, { name: p.name, symbol: p.symbol, mint, updateAuthority: payer });
    const lamports = await p.getRent(rentSpace);

    const tx = new Transaction();
    tx.add(SystemProgram.createAccount({ fromPubkey: payer, newAccountPubkey: mint, space, lamports, programId }));
    if (is2022) {
        tx.add(createInitializeMetadataPointerInstruction(mint, payer, mint, programId));
        if (cfg.transferFeeBps !== null) {
            const withdraw = cfg.feeWithdrawWallet ? new PublicKey(cfg.feeWithdrawWallet) : payer;
            tx.add(createInitializeTransferFeeConfigInstruction(mint, payer, withdraw, cfg.transferFeeBps, cfg.transferFeeMax, programId));
        }
        if (cfg.nonTransferable) tx.add(createInitializeNonTransferableMintInstruction(mint, programId));
        if (cfg.interestRateBps !== null) tx.add(createInitializeInterestBearingMintInstruction(mint, payer, cfg.interestRateBps, programId));
        if (cfg.permanentDelegate) tx.add(createInitializePermanentDelegateInstruction(mint, payer, programId));
        if (cfg.pausable) tx.add(createInitializePausableConfigInstruction(mint, payer, programId));
    }
    tx.add(createInitializeMint2Instruction(mint, cfg.decimals, payer, cfg.freezeAuthority ? payer : null, programId));
    if (is2022) {
        tx.add(createInitializeInstruction({
            programId, metadata: mint, updateAuthority: payer, mint, mintAuthority: payer,
            name: p.name, symbol: p.symbol, uri: cfg.metadataUri,
        }));
    }

    const donationWallet = p.donationWallet && Number(p.donationPercent) > 0 ? p.donationWallet : null;
    const shares = [];
    if (donationWallet) shares.push({ key: 'donation', wallet: donationWallet, bps: BigInt(Math.round(Number(p.donationPercent) * 100)) });
    if (donationWallet && (shares[0].bps < 0n || shares[0].bps > 1000n)) throw new Error('Donation must be 0-10%');
    for (const a of cfg.allocations) shares.push({ key: a.key, wallet: a.wallet, bps: BigInt(a.bps) });
    const amounts = { total, owner: total, donation: 0n, treasury: 0n, staking: 0n };
    for (const s of shares) {
        s.amount = total * s.bps / 10000n;
        amounts[s.key] = s.amount;
        amounts.owner -= s.amount;
    }
    if (amounts.owner <= 0n) throw new Error('Allocations leave nothing for the owner');

    const ownerAta = getAssociatedTokenAddressSync(mint, payer, false, programId, ASSOCIATED_TOKEN_PROGRAM_ID);
    tx.add(createAssociatedTokenAccountInstruction(payer, ownerAta, payer, mint, programId, ASSOCIATED_TOKEN_PROGRAM_ID));
    tx.add(createMintToInstruction(mint, ownerAta, payer, amounts.owner, [], programId));

    const atas = {};
    for (const s of shares) {
        if (s.amount <= 0n) continue;
        const wallet = new PublicKey(s.wallet);
        const ata = getAssociatedTokenAddressSync(mint, wallet, true, programId, ASSOCIATED_TOKEN_PROGRAM_ID);
        atas[s.key] = ata.toBase58();
        tx.add(createAssociatedTokenAccountIdempotentInstruction(payer, ata, wallet, mint, programId, ASSOCIATED_TOKEN_PROGRAM_ID));
        tx.add(createMintToInstruction(mint, ata, payer, s.amount, [], programId));
    }
    if (cfg.revokeMintAuthority) {
        tx.add(createSetAuthorityInstruction(mint, payer, AuthorityType.MintTokens, null, [], programId));
    }

    tx.feePayer = payer;
    if (p.recentBlockhash) tx.recentBlockhash = p.recentBlockhash;
    return {
        transaction: tx,
        mint: mint.toBase58(),
        ownerAta: ownerAta.toBase58(),
        donationAta: atas.donation || null,
        allocationAtas: atas,
        amounts,
        rentLamports: lamports,
        transferFeeBps: cfg.transferFeeBps,
        config: cfg,
    };
}

/** base58 fee-payer signature of a signed transaction (the tx id). */
export function signatureOf(tx) {
    const sig = tx.signatures[0]?.signature;
    if (!sig) throw new Error('Transaction is not signed by the fee payer');
    return bs58.encode(sig);
}

/** Phantom signs first (it may add instructions), then the extra signers sign the final message. */
async function signWithWallet(provider, tx, extraSigners = []) {
    const signed = await provider.signTransaction(tx);
    const out = Transaction.from(signed.serialize({ requireAllSignatures: false, verifySignatures: false }));
    if (extraSigners.length) out.partialSign(...extraSigners);
    return out;
}

async function sendAndConfirm(connection, signed, blockhash, lastValidBlockHeight) {
    const raw = signed.serialize();
    const signature = signatureOf(signed);
    await connection.sendRawTransaction(raw, { skipPreflight: false, preflightCommitment: 'confirmed' });
    const res = await connection.confirmTransaction({ signature, blockhash, lastValidBlockHeight }, 'confirmed');
    if (res.value.err) throw new Error('Transaction failed on-chain: ' + JSON.stringify(res.value.err));
    return signature;
}

export function connect(rpcUrl) {
    return new Connection(rpcUrl, 'confirmed');
}

/**
 * Create the mint with Phantom. onSigned({signature, mint}) runs before broadcast so the
 * server has the signature and mint even if the page closes mid-confirm.
 */
export async function deployMint(connection, provider, params, onSigned) {
    const mintKeypair = Keypair.generate();
    const { blockhash, lastValidBlockHeight } = await connection.getLatestBlockhash('confirmed');
    const built = await buildMintTransaction({
        ...params,
        mint: mintKeypair,
        recentBlockhash: blockhash,
        getRent: (space) => connection.getMinimumBalanceForRentExemption(space),
    });
    const signed = await signWithWallet(provider, built.transaction, [mintKeypair]);
    const signature = signatureOf(signed);
    if (onSigned) await onSigned({ signature, mint: built.mint });
    await sendAndConfirm(connection, signed, blockhash, lastValidBlockHeight);
    return { ...built, signature };
}

/** Pay the platform fee in SOL. onSigned(signature) runs before broadcast. */
export async function payFee(connection, provider, { from, to, lamports }, onSigned) {
    const { blockhash, lastValidBlockHeight } = await connection.getLatestBlockhash('confirmed');
    const tx = new Transaction({ feePayer: new PublicKey(from), recentBlockhash: blockhash })
        .add(SystemProgram.transfer({ fromPubkey: new PublicKey(from), toPubkey: new PublicKey(to), lamports: BigInt(lamports) }));
    const signed = await signWithWallet(provider, tx);
    const signature = signatureOf(signed);
    if (onSigned) await onSigned(signature);
    return sendAndConfirm(connection, signed, blockhash, lastValidBlockHeight);
}

/** Status of an earlier signature: 'confirmed' | 'failed' | 'unknown'. */
export async function signatureState(connection, signature) {
    const { value } = await connection.getSignatureStatuses([signature], { searchTransactionHistory: true });
    const s = value[0];
    if (!s) return 'unknown';
    if (s.err) return 'failed';
    return (s.confirmationStatus === 'confirmed' || s.confirmationStatus === 'finalized') ? 'confirmed' : 'unknown';
}

export function isAddress(value) {
    try {
        return new PublicKey(value).toBase58() === value;
    } catch (_) {
        return false;
    }
}

export { Buffer, Keypair, PublicKey, Transaction, SystemProgram, TOKEN_PROGRAM_ID, TOKEN_2022_PROGRAM_ID };
