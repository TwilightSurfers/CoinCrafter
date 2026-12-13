# CoinCrafter

No-code token deployer. A standalone PHP 8.3/8.4 + JavaScript app served at `/craft/`. The visitor connects a wallet, picks a chain and a contract template, pays the platform fee in the chain's native coin, and deploys the token from the browser. The server quotes and verifies the fee. A PDF guide is generated after deployment. EVM chains work, and the 6 Premium EVM templates are live on the 5 EVM mainnets (paid, PREMIUM tier) and free on the 5 EVM testnets. Solana mainnet (`SOL`, paid in SOL) and Solana Devnet (`SOLDEV`, free) work with Phantom for all 6 Solana templates (Basic, Advanced and Premium, each as classic SPL and Token-2022). Every EVM template has an owner-only `mint()` and `burn(from)`: the Step 4 form and the PDF disclose it.

Layout: `craft/` is the app (`coins/` page, `api/`, `admin/`, `assets/`, `contracts/`, `database/`, `cron/`). `docker/` and `docker-compose.yml` are the local mirror. `scripts/check.sh` is the guardrail script.

## Local Docker mirror

Needs Docker Desktop running.

```
docker compose up -d --build
```

Open <http://localhost:8080/craft/>. First boot builds PHP 8.4 + Apache and a MySQL 8.4 database, then loads `schema-safe.sql`, the migrations and `seed-data.sql` (initdb steps `01`-`07` in `docker-compose.yml`; `install.php` runs the same files in the same order).

- Admin: `docker compose exec web php /usr/local/bin/create-admin.php admin <password-of-8+-chars>`, then log in at <http://localhost:8080/craft/admin/login.php>. Re-run it to reset the password. (`install.php` redirects locally because your working copy's `craft/.installed` marker is mounted in.)
- Config: `craft/config.docker.php` is mounted as `config.php` inside the container. It reads `CC_DB_*` from the compose environment and holds no real secrets. The container uses its own `storage/` and `vendor/` volumes, so your real `craft/config.php` and `.encryption_key` are never read.
- Reset the database: `docker compose down -v`.
- After editing `composer.json`: `docker compose down`, `docker volume rm <project>_craft_vendor`, then `up -d --build`.
- The DB is also on `127.0.0.1:33060` (user `coincrafter`, password `coincrafter-local`).

## Solana

- `craft/contracts/solana-templates.json`: the one list of Solana templates, their token program and the options each one wires (fixed supply, freeze authority, transfer fee and cap, metadata URI, non-transferable, interest-bearing rate, permanent delegate, pausable, treasury/staking allocations). The bundle and `solana.php` both read it.
- `craft/includes/solana.php`: chain gate (`CC_SOL_ENABLED_CHAINS` = `SOLDEV`, `SOL`), option validation (`cc_sol_token_config`), u64 supply check, explorer links (`?cluster=devnet` on Devnet only), and the server-side fee and mint verification over JSON-RPC (`getTransaction` jsonParsed at `confirmed`, `getAccountInfo` on the mint: authorities, exact Token-2022 extension set, allocations).
- `craft/assets/js/solana.bundle.js`: local browser bundle (`@solana/web3.js` 1.99.0, `@solana/spl-token` 0.4.15, `@solana/spl-token-metadata` 0.1.6, pinned in `craft/package.json`), loaded only when a Solana chain is picked. Rebuild after changing `scripts/solana/entry.mjs` or the versions: `cd craft && npm ci && cd .. && node scripts/build-solana-bundle.mjs`.
- Tests: `php scripts/tests/solana-verify.test.php` and `node scripts/tests/solana-bundle.test.mjs` (add `--devnet` / `--mainnet` to also simulate every template on the real token programs; `simulateTransaction` with a borrowed fee payer and `sigVerify` off, so nothing is spent). `check.sh` runs both.
- Free Devnet SOL: <https://faucet.solana.com/>.

## Checks

```
bash scripts/check.sh
```

Runs `php -l` on every PHP file, `node --check` on the JS, and static guardrails: shared bootstrap, `/craft/api` paths, no CSRF tokens in logs, upload excludes, pinned CDN versions, no runtime DDL, `chain_type` (not `type`), no guessed price fallbacks, case-preserved Solana signatures, a current `solana.bundle.js`, SOL and SOLDEV enabled, every Solana form field wired in the bundle and the server, owner `mint()` disclosure matching the `.sol` files, no dead RPCs or Infura key in public HTML, AMOY + POL pricing, the 25% total-tax cap (client + server), no dead form fields (every EVM form field feeds a constructor input), honest Premium names, Premium live on every EVM mainnet and testnet, the Phase 4 migration in `docker-compose.yml` and `install.php`, same-origin APIs (no CORS headers), SRI on every external script and stylesheet, a CSP limited to the hosts in use, no retired `ADVANCED_ERC20` artifacts, and the Solana, tax-cap, RPC and forms/artifacts unit tests. It must end with `check.sh: 0 errors`. Needs `php` and `node` on PATH.

## Production deploy (SiteGround)

1. Back up the database.
2. Run `craft/database/migrations/2026-12-12-fix-deployments-and-fees.sql`, then `craft/database/migrations/2026-12-12-solana-devnet.sql`, then `craft/database/seed-data.sql`, then `craft/database/migrations/2026-12-12-phase1-rpcs-amoy-fees.sql`, then `craft/database/migrations/2026-12-12-phase2-premium-testnets-and-cleanup.sql`, then `craft/database/migrations/2026-12-12-phase4-mainnet-premium-and-solana.sql` (all safe to re-run), in phpMyAdmin or Site Tools.
3. In admin settings, set `fees_wallet_evm` and `fees_wallet_solana` (mainnet SOL fees are refused until it is set). The Infura key is optional: chains default to keyless public RPCs, and a key (if set) is used server-side only for Ethereum and Sepolia.
4. From `craft` on Windows, run `upload-and-refresh.cmd`. It uploads over SSH (key at `%USERPROFILE%\.ssh\id_ed25519`), skips secrets, dumps, Docker files and `*.md`, and purges the SiteGround cache.
5. First deploy, or after a dependency change: on the server run `composer install --no-dev` inside `craft/`. `vendor/` is not in git or the upload; PDF and email need it.
6. Keep `craft/cron/update-gas-prices.php` on a cron schedule. The fee quote reads its prices, and falls back to a live CoinGecko lookup only when they are older than 2 hours.

## PHP version

PHP 8.3 or 8.4 is required (`craft/composer.json`: `"php": ">=8.3"`). PHP 8.2 security support ends December 31, 2026, so SiteGround must run 8.3 or 8.4. Docker runs `php:8.4-apache`. `composer.lock` is resolved with `config.platform.php` set to `8.3.0`, so the same `vendor/` installs on 8.3 and 8.4. `scripts/check.sh` fails on any PHP deprecation that `php -l` reports, such as PHP 8.4's implicitly nullable parameters.

Solidity sources pin `pragma solidity 0.8.39;` and `craft/package.json` pins `solc` to `0.8.39`. `node craft/contracts/compile.js` refuses a mismatched compiler and treats compiler warnings as errors.

Never commit `config.php`, `db-config.php`, `storage/.encryption_key` or SQL dumps. `.gitignore` and the upload excludes cover them.
