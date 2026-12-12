#!/usr/bin/env node
// scripts/tests/tax-cap.test.mjs
// Loads craft/assets/js/deployment-manager.js as a browser script would and checks the
// client-side 25% total-tax cap with the rules the server exports (includes/tax-limits.php),
// so the browser and deploy-token.php can never disagree.
//   node scripts/tests/tax-cap.test.mjs
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import vm from 'node:vm';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const rules = JSON.parse(execFileSync('php', ['-r',
    'require $argv[1]; echo json_encode(cc_tax_rules());', path.join(root, 'craft/includes/tax-limits.php')]));

const ctx = vm.createContext({ window: {}, console, setTimeout });
vm.runInContext(readFileSync(path.join(root, 'craft/assets/js/deployment-manager.js'), 'utf8'), ctx);
const { ccTaxBps, ccTotalTaxError } = ctx;

let pass = 0, fail = 0;
const check = (name, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS ' + name); }
    else { fail++; console.log('FAIL ' + name + (detail ? '  -> ' + detail : '')); }
};

check('helpers are global functions', typeof ccTaxBps === 'function' && typeof ccTotalTaxError === 'function');
check('bps: 1.5 => 150, 10 => 1000, 0.05 => 5, "" => 0',
    ccTaxBps('1.5') === 150 && ccTaxBps('10') === 1000 && ccTaxBps('0.05') === 5 && ccTaxBps('') === 0);
check('bps: invalid => NaN', ['-1', 'abc', '1.555', '1e3'].every(v => Number.isNaN(ccTaxBps(v))));

check('25% exactly allowed (reflection 10 + liquidity 10 + burn 5)',
    ccTotalTaxError('BASIC_REFLECTION_BASIC', { reflection_tax: '10', liquidity_tax: '10', burn_tax: '5', marketing_tax: '' }, rules) === null);
const msg = ccTotalTaxError('SAFEMOON_ENHANCED', { reflection_tax: '10', liquidity_tax: '10', burn_tax: '5', marketing_tax: '0.5' }, rules);
check('25.5% rejected', typeof msg === 'string', String(msg));
check('message names the sum and the 25% limit', /25\.5%/.test(msg || '') && /more than 25% total/.test(msg || ''), String(msg));
check('4 x 10% = 40% rejected (ADVANCED_REFLECTION)',
    ccTotalTaxError('ADVANCED_REFLECTION', { reflection_tax: '10', liquidity_tax: '10', burn_tax: '10', marketing_tax: '10' }, rules) !== null);
check('BASIC_ERC20 ignores fields its constructor does not take',
    ccTotalTaxError('BASIC_ERC20', { marketing_tax: '5', burn_tax: '99' }, rules) === null);
check('GOVERNANCE_YIELD 10 + 10 allowed', ccTotalTaxError('GOVERNANCE_YIELD', { governance_tax: '10', yield_tax: '10' }, rules) === null);
check('ERC_4626 yield 26 rejected', ccTotalTaxError('ERC_4626', { yield_tax: '26' }, rules) !== null);
check('invalid tax value reported', /Invalid marketing tax/.test(ccTotalTaxError('BASIC_ERC20', { marketing_tax: 'abc' }, rules) || ''));
check('Solana template has no EVM sum', ccTotalTaxError('BASIC_SPL_TOKEN', { transfer_fee: '10' }, rules) === null);

// Same verdict as the PHP side for a grid of inputs.
let agree = true;
for (const template of Object.keys(rules.fields)) {
    for (const v of ['0', '2.5', '5', '6.25', '8.34', '10']) {
        const values = Object.fromEntries(rules.fields[template].map(f => [f, v]));
        const js = ccTotalTaxError(template, values, rules) === null;
        const php = execFileSync('php', ['-r',
            'require $argv[1]; try { cc_check_total_tax($argv[2], json_decode($argv[3], true)); echo "ok"; } catch (Throwable $e) { echo "no"; }',
            path.join(root, 'craft/includes/tax-limits.php'), template, JSON.stringify(values)]).toString() === 'ok';
        if (js !== php) { agree = false; console.log('  mismatch', template, v, js, php); }
    }
}
check('JS and PHP agree on every template x tax grid', agree);

console.log('\n' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
