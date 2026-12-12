# CoinCrafter

No-code token deployer. A standalone PHP 8.2 + JavaScript app served at `/craft/`. The visitor connects a wallet, picks a chain and a contract template, pays the platform fee in the chain's native coin, and deploys the token from the browser. The server quotes and verifies the fee. A PDF guide is generated after deployment. EVM chains work; Solana is gated as "coming soon".

Layout: `craft/` is the app (`coins/` page, `api/`, `admin/`, `assets/`, `contracts/`, `database/`, `cron/`). `docker/` and `docker-compose.yml` are the local mirror. `scripts/check.sh` is the guardrail script.

## Local Docker mirror

Needs Docker Desktop running.

```
docker compose up -d --build
```

Open <http://localhost:8080/craft/>. First boot builds PHP 8.2 + Apache and a MySQL 8.4 database, then loads `schema-safe.sql`, the migration and `seed-data.sql`.

- Admin: `docker compose exec web php /usr/local/bin/create-admin.php admin <password-of-8+-chars>`, then log in at <http://localhost:8080/craft/admin/login.php>. Re-run it to reset the password. (`install.php` redirects locally because your working copy's `craft/.installed` marker is mounted in.)
- Config: `craft/config.docker.php` is mounted as `config.php` inside the container. It reads `CC_DB_*` from the compose environment and holds no real secrets. The container uses its own `storage/` and `vendor/` volumes, so your real `craft/config.php` and `.encryption_key` are never read.
- Reset the database: `docker compose down -v`.
- After editing `composer.json`: `docker compose down`, `docker volume rm <project>_craft_vendor`, then `up -d --build`.
- The DB is also on `127.0.0.1:33060` (user `coincrafter`, password `coincrafter-local`).

## Checks

```
bash scripts/check.sh
```

Runs `php -l` on every PHP file, `node --check` on the JS, and static guardrails: shared bootstrap, `/craft/api` paths, no CSRF tokens in logs, upload excludes, pinned CDN versions, no runtime DDL, `chain_type` (not `type`), no guessed price fallbacks. It must end with `check.sh: 0 errors`. Needs `php` and `node` on PATH.

## Production deploy (SiteGround)

1. Back up the database.
2. Run `craft/database/migrations/2026-12-12-fix-deployments-and-fees.sql` (safe to re-run), then `craft/database/seed-data.sql`, in phpMyAdmin or Site Tools.
3. In admin settings, set `fees_wallet_evm` and the Infura key.
4. From `craft` on Windows, run `upload-and-refresh.cmd`. It uploads over SSH (key at `%USERPROFILE%\.ssh\id_ed25519`), skips secrets, dumps, Docker files and `*.md`, and purges the SiteGround cache.
5. First deploy, or after a dependency change: on the server run `composer install --no-dev` inside `craft/`. `vendor/` is not in git or the upload; PDF and email need it.
6. Keep `craft/cron/update-gas-prices.php` on a cron schedule. The fee quote reads its prices, and falls back to a live CoinGecko lookup only when they are older than 2 hours.

Never commit `config.php`, `db-config.php`, `storage/.encryption_key` or SQL dumps. `.gitignore` and the upload excludes cover them.
