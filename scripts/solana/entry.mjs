// scripts/solana/entry.mjs
// Source for craft/assets/js/solana.bundle.js (build: node scripts/build-solana-bundle.mjs).
// Exposes window.CoinCrafterSolana: builds and signs SPL / Token-2022 mint transactions
// for Phantom. The browser never holds a private key except the fresh mint keypair.
import { Buffer } from 'buffer';
import bs58 from 'bs58';
import {
    Connection, Keypair, PublicKey, SystemProgram, Transaction,
} from '@solana/web3.js';
import {
    TOKEN_PROGRAM_ID, TOKEN_2022_PROGRAM_ID, ASSOCIATED_TOKEN_PROGRAM_ID,
    MINT_SIZE, ExtensionType, getMintLen, TYPE_SIZE, LENGTH_SIZE,
    getAssociatedTokenAddressSync,
    createInitializeMint2Instruction,
    createAssociatedTokenAccountInstruction,
    createAssociatedTokenAccountIdempotentInstruction,
    createMintToInstruction,
    createInitializeMetadataPointerInstruction,
    createInitializeTransferFeeConfigInstruction,
} from '@solana/spl-token';
import { createInitializeInstruction, pack } from '@solana/spl-token-metadata';

export const U64_MAX = 18446744073709551615n;
export const TEMPLATES = Object.freeze({
    BASIC_SPL_TOKEN: TOKEN_PROGRAM_ID,
    BASIC_TOKEN_2022: TOKEN_2022_PROGRAM_ID,
});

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

/** Split the supply: donationPercent (0-10, two decimals) goes to the donation wallet. */
export function splitDonation(totalBase, donationPercent) {
    const bps = BigInt(Math.round((Number(donationPercent) || 0) * 100));
    if (bps < 0n || bps > 1000n) throw new Error('Donation must be 0-10%');
    const donation = totalBase * bps / 10000n;
    return { owner: totalBase - donation, donation };
}

/** Transfer fee percent ("0.5".."10") to basis points. */
export function feePercentToBps(percent) {
    const bps = Math.round(Number(percent) * 100);
    if (!Number.isInteger(bps) || bps < 50 || bps > 1000) throw new Error('Transfer fee must be 0.5-10%');
    return bps;
}

/**
 * Account sizes for the mint. Token-2022: createAccount gets the extension space;
 * the rent must also cover the TokenMetadata the program reallocs in later.
 */
export function mintSizes(template, { name = '', symbol = '', transferFeeBps = null, mint = PublicKey.default, updateAuthority = PublicKey.default } = {}) {
    if (template === 'BASIC_SPL_TOKEN') return { space: MINT_SIZE, rentSpace: MINT_SIZE };
    if (template !== 'BASIC_TOKEN_2022') throw new Error('Template not available on Solana yet: ' + template);
    const extensions = [ExtensionType.MetadataPointer];
    if (transferFeeBps !== null) extensions.push(ExtensionType.TransferFeeConfig);
    const space = getMintLen(extensions);
    const metadataLen = TYPE_SIZE + LENGTH_SIZE + pack({ mint, updateAuthority, name, symbol, uri: '', additionalMetadata: [] }).length;
    return { space, rentSpace: space + metadataLen };
}

/**
 * Build the one mint transaction (unsigned). Instructions:
 *   SPL:        createAccount, initializeMint2, create owner ATA, mintTo [, donation ATA, mintTo]
 *   Token-2022: createAccount, initializeMetadataPointer, [initializeTransferFeeConfig],
 *               initializeMint2, initialize TokenMetadata (name, symbol), create owner ATA,
 *               mintTo [, donation ATA, mintTo]
 * The donation share is minted straight to the donation wallet, so total supply is exact
 * and no transfer fee applies to it.
 */
export async function buildMintTransaction(p) {
    const programId = TEMPLATES[p.template];
    if (!programId) throw new Error('Template not available on Solana yet: ' + p.template);
    const payer = new PublicKey(p.payer);
    const mint = p.mint.publicKey;
    const decimals = Number(p.decimals);
    const total = toBaseUnits(p.supply, decimals);
    if (total > U64_MAX) throw new Error('Initial supply x 10^decimals is larger than Solana allows');
    const is2022 = p.template === 'BASIC_TOKEN_2022';
    const transferFeeBps = is2022 && p.transferFeePercent != null && p.transferFeePercent !== ''
        ? feePercentToBps(p.transferFeePercent) : null;
    if (is2022 && transferFeeBps === null) throw new Error('Token-2022 template needs a transfer fee');

    const { space, rentSpace } = mintSizes(p.template, { name: p.name, symbol: p.symbol, transferFeeBps, mint, updateAuthority: payer });
    const lamports = await p.getRent(rentSpace);

    const tx = new Transaction();
    tx.add(SystemProgram.createAccount({ fromPubkey: payer, newAccountPubkey: mint, space, lamports, programId }));
    if (is2022) {
        tx.add(createInitializeMetadataPointerInstruction(mint, payer, mint, programId));
        tx.add(createInitializeTransferFeeConfigInstruction(mint, payer, payer, transferFeeBps, total, programId));
    }
    tx.add(createInitializeMint2Instruction(mint, decimals, payer, null, programId));
    if (is2022) {
        tx.add(createInitializeInstruction({
            programId, metadata: mint, updateAuthority: payer, mint, mintAuthority: payer,
            name: p.name, symbol: p.symbol, uri: '',
        }));
    }

    const { owner, donation } = splitDonation(total, p.donationPercent || 0);
    const ownerAta = getAssociatedTokenAddressSync(mint, payer, false, programId, ASSOCIATED_TOKEN_PROGRAM_ID);
    tx.add(createAssociatedTokenAccountInstruction(payer, ownerAta, payer, mint, programId, ASSOCIATED_TOKEN_PROGRAM_ID));
    if (owner > 0n) tx.add(createMintToInstruction(mint, ownerAta, payer, owner, [], programId));

    let donationAta = null;
    if (donation > 0n && p.donationWallet) {
        const wallet = new PublicKey(p.donationWallet);
        donationAta = getAssociatedTokenAddressSync(mint, wallet, true, programId, ASSOCIATED_TOKEN_PROGRAM_ID);
        tx.add(createAssociatedTokenAccountIdempotentInstruction(payer, donationAta, wallet, mint, programId, ASSOCIATED_TOKEN_PROGRAM_ID));
        tx.add(createMintToInstruction(mint, donationAta, payer, donation, [], programId));
    } else if (donation > 0n) {
        tx.instructions.pop();
        tx.add(createMintToInstruction(mint, ownerAta, payer, total, [], programId));
    }

    tx.feePayer = payer;
    if (p.recentBlockhash) tx.recentBlockhash = p.recentBlockhash;
    return {
        transaction: tx,
        mint: mint.toBase58(),
        ownerAta: ownerAta.toBase58(),
        donationAta: donationAta ? donationAta.toBase58() : null,
        amounts: { total, owner: donationAta ? owner : total, donation: donationAta ? donation : 0n },
        rentLamports: lamports,
        transferFeeBps,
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
