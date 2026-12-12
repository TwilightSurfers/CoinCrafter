#!/usr/bin/env node
// scripts/tests/solana-bundle.test.mjs
// Loads the committed craft/assets/js/solana.bundle.js the way a browser would (one global
// script) and checks the transactions it builds, decoding them with the real
// @solana/web3.js + @solana/spl-token from craft/node_modules.
//   node scripts/tests/solana-bundle.test.mjs            (offline)
//   node scripts/tests/solana-bundle.test.mjs --devnet   (also simulates both mints on Solana Devnet)
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const require = createRequire(path.join(root, 'craft/package.json'));
const web3 = require('@solana/web3.js');
const spl = require('@solana/spl-token');

(0, eval)(readFileSync(path.join(root, 'craft/assets/js/solana.bundle.js'), 'utf8'));
const S = globalThis.CoinCrafterSolana;

let pass = 0, fail = 0;
const check = (name, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS ' + name); }
    else { fail++; console.log('FAIL ' + name + (detail ? '  -> ' + detail : '')); }
};

check('bundle defines window.CoinCrafterSolana', S && typeof S.buildMintTransaction === 'function');
check('bundle exposes deployMint / payFee / signatureState', ['deployMint', 'payFee', 'signatureState', 'connect'].every(k => typeof S[k] === 'function'));

// u64 guard
check('u64: 1e15 supply x 10^4 fits', S.supplyFitsU64('1000000000000000', 4));
check('u64: 1e15 supply x 10^5 overflows', !S.supplyFitsU64('1000000000000000', 5));
check('u64: 18446744073 x 10^9 fits (exact edge)', S.supplyFitsU64('18446744073', 9));
check('u64: 18446744074 x 10^9 overflows', !S.supplyFitsU64('18446744074', 9));
check('u64: decimals 10 rejected', !S.supplyFitsU64('1', 10));
check('u64: leading zero / non-integer rejected', !S.supplyFitsU64('01', 6) && !S.supplyFitsU64('1.5', 6));

const payer = web3.Keypair.generate();
const donationWallet = web3.Keypair.generate().publicKey.toBase58();
const rent = async (space) => (128 + space) * 6960;
const P = (o) => S.buildMintTransaction({ payer: payer.publicKey.toBase58(), getRent: rent,
    recentBlockhash: web3.Keypair.generate().publicKey.toBase58(), ...o });
const decode = (built) => web3.Transaction.from(built.transaction.serialize({ requireAllSignatures: false, verifySignatures: false }));

// --- Basic SPL ---------------------------------------------------------------
{
    const mint = S.Keypair.generate();
    const b = await P({ template: 'BASIC_SPL_TOKEN', mint, decimals: 6, supply: '1000000', name: 'Sol Coin', symbol: 'SLC' });
    const tx = decode(b);
    const progs = tx.instructions.map(i => i.programId.toBase58());
    check('SPL: 4 instructions (createAccount, initMint2, ATA, mintTo)', tx.instructions.length === 4, progs.join(','));
    check('SPL: createAccount space 82 owned by Tokenkeg', tx.instructions[0].programId.equals(web3.SystemProgram.programId)
        && web3.SystemInstruction.decodeCreateAccount(tx.instructions[0]).space === 82
        && web3.SystemInstruction.decodeCreateAccount(tx.instructions[0]).programId.equals(spl.TOKEN_PROGRAM_ID));
    const im = spl.decodeInitializeMint2Instruction(tx.instructions[1], spl.TOKEN_PROGRAM_ID);
    check('SPL: initializeMint2 decimals 6, authority = payer, no freeze', im.data.decimals === 6
        && im.data.mintAuthority.equals(payer.publicKey) && im.data.freezeAuthority === null);
    const mt = spl.decodeMintToInstruction(tx.instructions[3], spl.TOKEN_PROGRAM_ID);
    check('SPL: mintTo 1,000,000 x 10^6 to payer ATA', mt.data.amount === 1000000000000n
        && mt.keys.destination.pubkey.equals(spl.getAssociatedTokenAddressSync(mint.publicKey, payer.publicKey)));
    check('SPL: fee payer = wallet, mint is a required signer', tx.feePayer.equals(payer.publicKey)
        && tx.compileMessage().accountKeys.slice(0, tx.compileMessage().header.numRequiredSignatures).some(k => k.equals(mint.publicKey)));
    check('SPL: fits in one packet (<= 1232 bytes)', b.transaction.serialize({ requireAllSignatures: false, verifySignatures: false }).length <= 1232);
}

// --- Basic Token-2022 with TransferFee + MetadataPointer + TokenMetadata + donation ---
let t22;
{
    const mint = S.Keypair.generate();
    const b = await P({ template: 'BASIC_TOKEN_2022', mint, decimals: 9, supply: '1000000000', name: 'Surf Token 2022', symbol: 'SURF',
        transferFeePercent: '2.5', donationPercent: 1.5, donationWallet });
    t22 = b;
    const tx = decode(b);
    const P22 = spl.TOKEN_2022_PROGRAM_ID;
    check('2022: 9 instructions', tx.instructions.length === 9, tx.instructions.map(i => i.programId.toBase58().slice(0, 6)).join(','));
    const ca = web3.SystemInstruction.decodeCreateAccount(tx.instructions[0]);
    const expectedSpace = spl.getMintLen([spl.ExtensionType.MetadataPointer, spl.ExtensionType.TransferFeeConfig]);
    check('2022: createAccount space = mint + MetadataPointer + TransferFeeConfig, owner Token-2022', ca.space === expectedSpace && ca.programId.equals(P22), ca.space + ' vs ' + expectedSpace);
    check('2022: rent covers the TokenMetadata realloc', ca.lamports > (128 + expectedSpace) * 6960 && b.rentLamports === ca.lamports);
    check('2022: ix1 = MetadataPointer initialize pointing at the mint', tx.instructions[1].programId.equals(P22)
        && tx.instructions[1].data[0] === spl.TokenInstruction.MetadataPointerExtension && tx.instructions[1].data[1] === 0
        && new web3.PublicKey(tx.instructions[1].data.subarray(34, 66)).equals(mint.publicKey));
    const tf = spl.decodeInitializeTransferFeeConfigInstruction(tx.instructions[2], P22);
    check('2022: TransferFeeConfig 250 bps, max fee = total supply', tf.data.transferFeeBasisPoints === 250 && tf.data.maximumFee === 1000000000n * 10n ** 9n);
    const im = spl.decodeInitializeMint2Instruction(tx.instructions[3], P22);
    check('2022: initializeMint2 decimals 9 after the extensions', im.data.decimals === 9);
    const md = Buffer.from(tx.instructions[4].data);
    check('2022: TokenMetadata initialize carries name + symbol on-chain', tx.instructions[4].programId.equals(P22)
        && md.includes(Buffer.from('Surf Token 2022')) && md.includes(Buffer.from('SURF')));
    const owner = spl.decodeMintToInstruction(tx.instructions[6], P22);
    const don = spl.decodeMintToInstruction(tx.instructions[8], P22);
    check('2022: 98.5% minted to owner, 1.5% to donation ATA, total exact', owner.data.amount + don.data.amount === 10n ** 18n
        && don.data.amount === 15n * 10n ** 15n
        && don.keys.destination.pubkey.equals(spl.getAssociatedTokenAddressSync(mint.publicKey, new web3.PublicKey(donationWallet), true, P22)));
    check('2022: fits in one packet (<= 1232 bytes)', b.transaction.serialize({ requireAllSignatures: false, verifySignatures: false }).length <= 1232,
        String(b.transaction.serialize({ requireAllSignatures: false, verifySignatures: false }).length));
}

// --- Rejections -------------------------------------------------------------
const rejects = async (o, re) => { try { await P(o); return false; } catch (e) { return re.test(e.message); } };
check('reject: u64 overflow (1e15 x 10^9)', await rejects({ template: 'BASIC_SPL_TOKEN', mint: S.Keypair.generate(), decimals: 9, supply: '1000000000000000', name: 'A', symbol: 'AA' }, /larger than Solana allows/));
check('reject: Token-2022 without transfer fee', await rejects({ template: 'BASIC_TOKEN_2022', mint: S.Keypair.generate(), decimals: 6, supply: '1000', name: 'A', symbol: 'AA' }, /transfer fee/));
check('reject: Advanced/Premium templates', await rejects({ template: 'ADVANCED_SPL_TOKEN', mint: S.Keypair.generate(), decimals: 6, supply: '1000', name: 'A', symbol: 'AA' }, /not available/));

// --- Signing order + signature id (Phantom signs first, mint keypair second) ---
{
    const mint = S.Keypair.generate();
    const fakeConn = {
        getLatestBlockhash: async () => ({ blockhash: web3.Keypair.generate().publicKey.toBase58(), lastValidBlockHeight: 100 }),
        getMinimumBalanceForRentExemption: rent,
        sent: null,
        sendRawTransaction: async function (raw) { this.sent = raw; return 'x'; },
        confirmTransaction: async () => ({ value: { err: null } }),
    };
    const order = [];
    const phantom = { signTransaction: async (tx) => { order.push('wallet'); tx.partialSign(payer); return tx; } };
    let persisted = null;
    const r = await S.deployMint(fakeConn, phantom, { template: 'BASIC_SPL_TOKEN', payer: payer.publicKey.toBase58(), decimals: 6, supply: '5000', name: 'A', symbol: 'AA' },
        (x) => { persisted = x; order.push('persist'); });
    const sent = web3.Transaction.from(fakeConn.sent);
    check('deployMint: wallet signs, server persists, then broadcast', order.join(',') === 'wallet,persist' && persisted.signature === r.signature);
    check('deployMint: broadcast tx fully signed (payer + mint) and verifies', sent.verifySignatures() && sent.signatures.length === 2);
    check('deployMint: signature is case-sensitive base58 tx id (87-88 chars)', /^[1-9A-HJ-NP-Za-km-z]{86,88}$/.test(r.signature) && r.signature === require('bs58').encode(sent.signature));
    void mint;
}

// --- Optional: real program execution on Devnet (simulate, sigVerify off) ----
if (process.argv.includes('--devnet')) {
    const conn = new web3.Connection('https://api.devnet.solana.com', 'confirmed');
    let funded = null;
    try {
        // Borrow a recent fee payer from a Devnet block as the (unsigned) simulation payer.
        const slot = await conn.getSlot('finalized');
        const res = await fetch(conn.rpcEndpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'getBlock', params: [slot, { encoding: 'json', transactionDetails: 'accounts', rewards: false, maxSupportedTransactionVersion: 1 }] }) });
        const block = (await res.json()).result;
        for (const t of (block?.transactions || []).slice(0, 20)) {
            const k0 = t.transaction.accountKeys[0];
            const key = typeof k0 === 'string' ? k0 : k0.pubkey;
            if (await conn.getBalance(new web3.PublicKey(key)) > 1e9) { funded = key; break; }
        }
    } catch (e) { console.log('INFO could not find a funded Devnet account: ' + e.message); }
    if (!funded) { console.log('SKIP devnet simulation (no funded account found)'); }
    else {
        for (const tpl of ['BASIC_SPL_TOKEN', 'BASIC_TOKEN_2022']) {
            const mint = S.Keypair.generate();
            const b = await S.buildMintTransaction({ template: tpl, payer: funded, mint, decimals: 6, supply: '1000000', name: 'Devnet Sim', symbol: 'DSIM',
                transferFeePercent: tpl === 'BASIC_TOKEN_2022' ? '1' : null, donationPercent: 2, donationWallet,
                getRent: (s) => conn.getMinimumBalanceForRentExemption(s), recentBlockhash: (await conn.getLatestBlockhash()).blockhash });
            const vtx = new web3.VersionedTransaction(web3.Transaction.from(b.transaction.serialize({ requireAllSignatures: false, verifySignatures: false })).compileMessage());
            const sim = await conn.simulateTransaction(vtx, { sigVerify: false, replaceRecentBlockhash: true });
            check('devnet simulate ' + tpl + ' succeeds on the real token programs', sim.value.err === null, JSON.stringify(sim.value.err) + ' ' + (sim.value.logs || []).slice(-4).join(' | '));
        }
    }
}

console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
