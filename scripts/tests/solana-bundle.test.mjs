#!/usr/bin/env node
// scripts/tests/solana-bundle.test.mjs
// Loads the committed craft/assets/js/solana.bundle.js the way a browser would (one global
// script) and checks the transactions it builds, decoding them with the real
// @solana/web3.js + @solana/spl-token from craft/node_modules.
//   node scripts/tests/solana-bundle.test.mjs            (offline)
//   node scripts/tests/solana-bundle.test.mjs --devnet --mainnet [--write-fixture]
//     also simulates EVERY template (largest and smallest option set) on the real token
//     programs with simulateTransaction (sigVerify off, a fee payer borrowed from a recent
//     block, so nothing is signed or spent) and checks the resulting mint account.
//     --write-fixture saves those simulated mints to scripts/tests/fixtures/ for
//     scripts/tests/solana-verify.test.php, so the PHP verifier is tested on real program output.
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

// --- Advanced / Premium templates: every option is a real instruction --------
const P22 = spl.TOKEN_2022_PROGRAM_ID;
const W = () => web3.Keypair.generate().publicKey.toBase58();
const ser = (b) => b.transaction.serialize({ requireAllSignatures: false, verifySignatures: false });
const ixKinds = (tx) => tx.instructions.map((ix) => {
    if (ix.programId.equals(web3.SystemProgram.programId)) return 'createAccount';
    if (ix.programId.equals(spl.ASSOCIATED_TOKEN_PROGRAM_ID)) return ix.data.length && ix.data[0] === 1 ? 'ataIdem' : 'ata';
    const op = ix.data[0];
    const T = spl.TokenInstruction;
    return ({ [T.InitializeMint2]: 'initMint2', [T.MintTo]: 'mintTo', [T.SetAuthority]: 'setAuthority',
        [T.MetadataPointerExtension]: 'metadataPointer', [T.TransferFeeExtension]: 'transferFee',
        [T.InitializeNonTransferableMint]: 'nonTransferable', [T.InterestBearingMintExtension]: 'interestBearing',
        [T.InitializePermanentDelegate]: 'permanentDelegate', [T.PausableExtension]: 'pausable' })[op] || ('meta:' + op);
});
const MAX = (treasury, staking) => ({ transfer_fee: '10', transfer_fee_max: '5000', metadata_uri: 'https://arweave.net/' + 'x'.repeat(92),
    non_transferable: 'on', revoke_mint_authority: 'on', freeze_authority: 'on', treasury_wallet: treasury, treasury_percent: '20',
    staking_wallet: staking, staking_percent: '20', interest_rate: '10', permanent_delegate: 'on', pausable: 'on' });

{
    const mint = S.Keypair.generate();
    const b = await P({ template: 'ADVANCED_SPL_TOKEN', mint, decimals: 6, supply: '1000000', name: 'Adv', symbol: 'ADV',
        options: { revoke_mint_authority: 'on', freeze_authority: 'on', transfer_fee: '5' } });
    const tx = decode(b);
    check('ADV SPL: createAccount, initMint2, ATA, mintTo, setAuthority', ixKinds(tx).join(',') === 'createAccount,initMint2,ata,mintTo,setAuthority', ixKinds(tx).join(','));
    const im = spl.decodeInitializeMint2Instruction(tx.instructions[1], spl.TOKEN_PROGRAM_ID);
    check('ADV SPL: freeze authority = wallet when kept', im.data.freezeAuthority && im.data.freezeAuthority.equals(payer.publicKey));
    const sa = spl.decodeSetAuthorityInstruction(tx.instructions[4], spl.TOKEN_PROGRAM_ID);
    check('ADV SPL: fixed supply revokes MintTokens authority (new authority = none)', sa.data.authorityType === spl.AuthorityType.MintTokens && sa.data.newAuthority === null);
    check('ADV SPL: classic SPL ignores a transfer fee it cannot have', b.config.transferFeeBps === null);
    const plain = decode(await P({ template: 'ADVANCED_SPL_TOKEN', mint: S.Keypair.generate(), decimals: 6, supply: '1000000', name: 'Adv', symbol: 'ADV', options: {} }));
    check('ADV SPL: options off -> no setAuthority, no freeze authority', ixKinds(plain).join(',') === 'createAccount,initMint2,ata,mintTo'
        && spl.decodeInitializeMint2Instruction(plain.instructions[1], spl.TOKEN_PROGRAM_ID).data.freezeAuthority === null);
}
{
    const mint = S.Keypair.generate();
    const b = await P({ template: 'ADVANCED_TOKEN_2022', mint, decimals: 6, supply: '1000000', name: 'Adv 22', symbol: 'ADVT',
        options: { transfer_fee: '1.5', transfer_fee_max: '250', metadata_uri: 'https://example.com/t.json', non_transferable: 'on', pausable: 'on' } });
    const tx = decode(b);
    check('ADV 2022: MetadataPointer, TransferFee, NonTransferable, initMint2, TokenMetadata, ATA, mintTo',
        ixKinds(tx).join(',') === 'createAccount,metadataPointer,transferFee,nonTransferable,initMint2,meta:' + tx.instructions[5].data[0] + ',ata,mintTo', ixKinds(tx).join(','));
    const tf = spl.decodeInitializeTransferFeeConfigInstruction(tx.instructions[2], P22);
    check('ADV 2022: transfer fee 150 bps, max fee 250 tokens (x10^6)', tf.data.transferFeeBasisPoints === 150 && tf.data.maximumFee === 250000000n);
    check('ADV 2022: metadata URI stored on-chain', Buffer.from(tx.instructions[5].data).includes(Buffer.from('https://example.com/t.json')));
    check('ADV 2022: createAccount space covers exactly these extensions', web3.SystemInstruction.decodeCreateAccount(tx.instructions[0]).space
        === spl.getMintLen([spl.ExtensionType.MetadataPointer, spl.ExtensionType.TransferFeeConfig, spl.ExtensionType.NonTransferable]));
    check('ADV 2022: Premium-only option (pausable) ignored', !b.config.pausable && !ixKinds(tx).includes('pausable'));
    const nofee = await P({ template: 'ADVANCED_TOKEN_2022', mint: S.Keypair.generate(), decimals: 6, supply: '1000000', name: 'A', symbol: 'AA', options: { transfer_fee: '0' } });
    check('ADV 2022: "No transfer fee" -> no TransferFeeConfig', nofee.transferFeeBps === null && !ixKinds(decode(nofee)).includes('transferFee'));
}
{
    const treasury = W(), staking = W();
    const mint = S.Keypair.generate();
    const b = await P({ template: 'PREMIUM_SPL_TOKEN', mint, decimals: 0, supply: '1000000', name: 'Prem', symbol: 'PREM',
        options: { treasury_wallet: treasury, treasury_percent: '20', staking_wallet: staking, staking_percent: '5', revoke_mint_authority: 'on',
            governance_tax: '3', yield_tax: '2' }, donationPercent: 1, donationWallet });
    const tx = decode(b);
    check('PREM SPL: owner + donation + treasury + staking mints, then revoke', ixKinds(tx).join(',') === 'createAccount,initMint2,ata,mintTo,ataIdem,mintTo,ataIdem,mintTo,ataIdem,mintTo,setAuthority', ixKinds(tx).join(','));
    check('PREM SPL: 74% owner, 1% donation, 20% treasury, 5% staking, total exact', b.amounts.owner === 740000n && b.amounts.donation === 10000n
        && b.amounts.treasury === 200000n && b.amounts.staking === 50000n && b.amounts.owner + b.amounts.donation + b.amounts.treasury + b.amounts.staking === 1000000n);
    const tMint = spl.decodeMintToInstruction(tx.instructions[7], spl.TOKEN_PROGRAM_ID);
    check('PREM SPL: treasury share minted to the treasury wallet ATA', tMint.keys.destination.pubkey.equals(spl.getAssociatedTokenAddressSync(mint.publicKey, new web3.PublicKey(treasury), true)));
    check('PREM SPL: no governance/yield tax exists on classic SPL (ignored, not faked)', !('governanceTax' in b.config) && b.config.transferFeeBps === null);
}
{
    const treasury = W();
    const mint = S.Keypair.generate();
    const b = await P({ template: 'PREMIUM_TOKEN_2022', mint, decimals: 6, supply: '1000000000', name: 'N'.repeat(50), symbol: 'SSSSSSSSSS',
        options: MAX(treasury, W()), donationPercent: 10, donationWallet });
    const tx = decode(b);
    const kinds = ixKinds(tx);
    check('PREM 2022 (all options): every Token-2022 extension initialized before initMint2',
        kinds.slice(0, 8).join(',') === 'createAccount,metadataPointer,transferFee,nonTransferable,interestBearing,permanentDelegate,pausable,initMint2', kinds.join(','));
    const tf = spl.decodeInitializeTransferFeeConfigInstruction(tx.instructions[2], P22);
    check('PREM 2022: transfer fees withdrawable by the treasury wallet', tf.keys.mint && tf.data.withdrawWithheldAuthority.equals(new web3.PublicKey(treasury))
        && tf.data.transferFeeConfigAuthority.equals(payer.publicKey));
    check('PREM 2022: interest-bearing rate 1000 bps, rate authority = wallet', Buffer.from(tx.instructions[4].data).readInt16LE(34) === 1000
        && new web3.PublicKey(tx.instructions[4].data.subarray(2, 34)).equals(payer.publicKey));
    check('PREM 2022: staking allocation is not a Premium Token-2022 option (one-transaction size limit)', b.config.allocations.length === 1 && b.config.allocations[0].key === 'treasury');
    check('PREM 2022: largest option set fits one packet (<= 1232 bytes)', ser(b).length <= 1232, String(ser(b).length));
    check('PREM 2022: ends with fixed-supply revoke', kinds[kinds.length - 1] === 'setAuthority');
}
{
    const sizes = [];
    for (const tpl of Object.keys(S.TEMPLATES)) {
        const b = await P({ template: tpl, mint: S.Keypair.generate(), decimals: 6, supply: '1000000000', name: 'N'.repeat(50), symbol: 'SSSSSSSSSS',
            options: MAX(W(), W()), donationPercent: 10, donationWallet });
        sizes.push(tpl + '=' + ser(b).length);
        check(tpl + ': largest option set fits one packet (<= 1232 bytes)', ser(b).length <= 1232, String(ser(b).length));
    }
    console.log('INFO max tx sizes ' + sizes.join(' '));
}

// --- Rejections -------------------------------------------------------------
const rejects = async (o, re) => { try { await P(o); return false; } catch (e) { return re.test(e.message); } };
const base = (tpl, options) => ({ template: tpl, mint: S.Keypair.generate(), decimals: 6, supply: '1000', name: 'A', symbol: 'AA', options });
check('reject: u64 overflow (1e15 x 10^9)', await rejects({ template: 'BASIC_SPL_TOKEN', mint: S.Keypair.generate(), decimals: 9, supply: '1000000000000000', name: 'A', symbol: 'AA' }, /larger than Solana allows/));
check('reject: Basic Token-2022 without transfer fee', await rejects(base('BASIC_TOKEN_2022', {}), /Transfer fee/));
check('reject: unknown template', await rejects(base('FAKE_TOKEN', {}), /not available/));
check('reject: transfer fee above 10%', await rejects(base('ADVANCED_TOKEN_2022', { transfer_fee: '11' }), /Transfer fee must be 0.5-10%/));
check('reject: allocation without a wallet', await rejects(base('PREMIUM_SPL_TOKEN', { treasury_percent: '5' }), /treasury wallet/));
check('reject: allocation above 20%', await rejects(base('PREMIUM_SPL_TOKEN', { treasury_wallet: W(), treasury_percent: '25' }), /0-20%/));
check('reject: invalid allocation wallet', await rejects(base('PREMIUM_SPL_TOKEN', { treasury_wallet: '0xabc', treasury_percent: '5' }), /Invalid treasury wallet/));
check('reject: http:// or over-long metadata URI', await rejects(base('ADVANCED_TOKEN_2022', { metadata_uri: 'http://x.com/a.json' }), /Metadata URI/)
    && await rejects(base('ADVANCED_TOKEN_2022', { metadata_uri: 'https://' + 'a'.repeat(113) }), /Metadata URI/));
check('reject: max transfer fee overflowing u64', await rejects({ ...base('ADVANCED_TOKEN_2022', { transfer_fee: '1', transfer_fee_max: '999999999999999' }), decimals: 9 }, /Maximum transfer fee/));
check('reject: interest rate above 10%', await rejects(base('PREMIUM_TOKEN_2022', { interest_rate: '12' }), /Interest rate must be 0-10%/));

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

// --- Optional: real program execution (simulate, sigVerify off) --------------
const CLUSTERS = { '--devnet': ['devnet', 'https://api.devnet.solana.com'], '--mainnet': ['mainnet', 'https://api.mainnet-beta.solana.com'] };
const fixture = [];
const EXT_NAMES = { [spl.ExtensionType.MetadataPointer]: 'metadataPointer', [spl.ExtensionType.TransferFeeConfig]: 'transferFeeConfig',
    [spl.ExtensionType.NonTransferable]: 'nonTransferable', [spl.ExtensionType.InterestBearingConfig]: 'interestBearingConfig',
    [spl.ExtensionType.PermanentDelegate]: 'permanentDelegate', [spl.ExtensionType.PausableConfig]: 'pausableConfig' };
const jsonable = (v) => JSON.parse(JSON.stringify(v, (_, x) => typeof x === 'bigint' ? x.toString() : x));
for (const [flag, [cluster, url]] of Object.entries(CLUSTERS)) {
    if (!process.argv.includes(flag)) continue;
    // Public RPCs rate-limit (HTTP 429 / code 429): back off and retry.
    const rpc = async (method, params) => {
        for (let attempt = 0; ; attempt++) {
            const res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }) });
            const j = res.status === 429 ? { error: { code: 429 } } : await res.json();
            if (j.error?.code === 429 && attempt < 8) { await new Promise((r) => setTimeout(r, 1500 * (attempt + 1))); continue; }
            if (j.error) throw new Error(method + ': ' + JSON.stringify(j.error));
            return j.result;
        }
    };
    let funded = null;
    try {
        check(cluster + ' RPC getHealth = ok', (await rpc('getHealth', [])) === 'ok');
        // Borrow a recent fee payer from a block as the (unsigned) simulation payer.
        const slot = await rpc('getSlot', [{ commitment: 'finalized' }]);
        const block = await rpc('getBlock', [slot, { encoding: 'json', transactionDetails: 'accounts', rewards: false, maxSupportedTransactionVersion: 1 }]);
        for (const t of (block?.transactions || []).slice(0, 40)) {
            const k0 = t.transaction.accountKeys[0];
            const key = typeof k0 === 'string' ? k0 : k0.pubkey;
            if ((await rpc('getBalance', [key, { commitment: 'confirmed' }])).value > 1e9) { funded = key; break; }
        }
    } catch (e) { console.log('INFO ' + cluster + ': could not find a funded account: ' + e.message); }
    if (!funded) { fail++; console.log('FAIL ' + cluster + ' simulation (no funded account found)'); continue; }
    for (const tpl of Object.keys(S.TEMPLATES)) {
        for (const variant of ['max', 'min']) {
            const mint = S.Keypair.generate();
            const options = variant === 'max' ? MAX(W(), W()) : (tpl === 'BASIC_TOKEN_2022' ? { transfer_fee: '0.5' } : {});
            const params = { template: tpl, payer: funded, decimals: 6, supply: '1000000', name: 'CoinCrafter Sim', symbol: 'CCSIM',
                options, donationPercent: variant === 'max' ? 2 : 0, donationWallet: variant === 'max' ? donationWallet : null };
            const b = await S.buildMintTransaction({ ...params, mint,
                getRent: (s) => rpc('getMinimumBalanceForRentExemption', [s]), recentBlockhash: (await rpc('getLatestBlockhash', [{ commitment: 'confirmed' }])).value.blockhash });
            const vtx = new web3.VersionedTransaction(web3.Transaction.from(ser(b)).compileMessage());
            const sim = await rpc('simulateTransaction', [Buffer.from(vtx.serialize()).toString('base64'),
                { encoding: 'base64', sigVerify: false, replaceRecentBlockhash: true, commitment: 'confirmed', accounts: { encoding: 'jsonParsed', addresses: [b.mint] } }]);
            const v = sim.value;
            const acct = v.accounts?.[0];
            const info = acct?.data?.parsed?.info || {};
            const want = S.mintExtensions(b.config).map((e) => EXT_NAMES[e]).concat(b.config.program === 'token2022' ? ['tokenMetadata'] : []).sort();
            const have = (info.extensions || []).map((e) => e.extension).sort();
            const label = cluster + ' simulate ' + tpl + ' (' + variant + ')';
            check(label + ' succeeds on the real token program', v.err === null, JSON.stringify(v.err) + ' ' + (v.logs || []).slice(-3).join(' | '));
            check(label + ': supply, authorities and extension set match the options', info.supply === b.amounts.total.toString()
                && info.mintAuthority === (b.config.revokeMintAuthority ? null : funded)
                && info.freezeAuthority === (b.config.freezeAuthority ? funded : null)
                && JSON.stringify(want) === JSON.stringify(have), JSON.stringify({ want, have, mintAuthority: info.mintAuthority }));
            fixture.push(jsonable({ cluster, template: tpl, variant, payer: funded, mint: b.mint, decimals: 6, supply: '1000000',
                name: params.name, symbol: params.symbol, options, config: b.config, amounts: b.amounts,
                wallets: Object.fromEntries(b.config.allocations.map((a) => [a.key, a.wallet])),
                account: acct ? { owner: acct.owner, lamports: acct.lamports, executable: acct.executable, data: acct.data } : null,
                unitsConsumed: v.unitsConsumed, txBytes: ser(b).length }));
        }
    }
}
if (process.argv.includes('--write-fixture') && fixture.length) {
    const out = path.join(root, 'scripts/tests/fixtures/solana-simulated-mints.json');
    (await import('node:fs')).mkdirSync(path.dirname(out), { recursive: true });
    (await import('node:fs')).writeFileSync(out, JSON.stringify({ _doc: 'Mint accounts returned by simulateTransaction on the real SPL / Token-2022 programs. Generated by: node scripts/tests/solana-bundle.test.mjs --devnet --mainnet --write-fixture', generated: new Date().toISOString().slice(0, 10), mints: fixture }, null, 1) + '\n');
    console.log('INFO wrote ' + path.relative(root, out) + ' (' + fixture.length + ' simulated mints)');
}

console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
