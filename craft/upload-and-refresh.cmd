@echo off
REM ============================================================================
REM upload-and-refresh.cmd
REM
REM One-shot Coin Crafter Pro deploy for /craft/ on the WordPress site.
REM No password prompt. Uses your Windows OpenSSH key:
REM   %USERPROFILE%\.ssh\id_ed25519
REM
REM What this does, in a single SSH connection:
REM   1. Bundles this craft folder into a compressed tar stream
REM   2. Pipes it over SSH (public key auth only)
REM   3. Server unpacks into the live /craft/ folder
REM   4. Fixes storage permissions
REM
REM USAGE: Double-click this file. Import id_ed25519.pub on SiteGround first.
REM
REM ----------------------------------------------------------------------------
REM NOT SENT (server already has these / must not overwrite):
REM   config.php, db-config.php   -> live DB credentials stay on the server
REM   storage/.encryption_key     -> server key; overwriting it breaks every
REM                                  encrypted wallet/API setting in the DB
REM   .installed                  -> server install marker
REM   config.docker.php, docker/, docker-compose.yml -> local Docker mirror only
REM   *.sql                       -> local dumps (schema/seed/migrations are
REM                                  applied by hand, never uploaded)
REM   node_modules/               -> solc is local-only
REM   .git/, .claude/             -> local tooling
REM   storage logs/sessions       -> runtime
REM   this script itself
REM ============================================================================

SETLOCAL ENABLEDELAYEDEXPANSION

SET "SSH_USER=u2290-yhmejvjoqxco"
SET "SSH_HOST=ssh.coincrafterpro.com"
SET "SSH_PORT=18765"
SET "SSH_KEY=%USERPROFILE%\.ssh\id_ed25519"
SET "REMOTE_PATH=/home/u2290-yhmejvjoqxco/www/coincrafterpro.com/public_html/craft"

where tar >nul 2>&1
IF %ERRORLEVEL% NEQ 0 (
    echo.
    echo ERROR: tar.exe not found.
    echo Update Windows or install Git for Windows.
    echo.
    pause
    exit /b 1
)

where ssh >nul 2>&1
IF %ERRORLEVEL% NEQ 0 (
    echo.
    echo ERROR: ssh.exe not found.
    echo Enable OpenSSH Client under Optional features.
    echo.
    pause
    exit /b 1
)

IF NOT EXIST "%SSH_KEY%" (
    echo.
    echo ERROR: SSH key not found at %SSH_KEY%
    echo.
    pause
    exit /b 1
)

PUSHD "%~dp0"

echo.
echo ============================================================================
echo  Coin Crafter Pro deploy
echo ============================================================================
echo  Local:   %CD%
echo  Remote:  %SSH_USER%@%SSH_HOST%:%REMOTE_PATH%
echo  Key:     %SSH_KEY%
echo ============================================================================
echo.

tar -czf - ^
    --exclude="config.php" ^
    --exclude="db-config.php" ^
    --exclude=".encryption_key" ^
    --exclude="storage/.encryption_key" ^
    --exclude=".installed" ^
    --exclude="config.docker.php" ^
    --exclude="docker" ^
    --exclude="docker-compose.yml" ^
    --exclude="composer.lock" ^
    --exclude=".env*" ^
    --exclude="*.sql" ^
    --exclude=".git" ^
    --exclude=".gitignore" ^
    --exclude=".gitattributes" ^
    --exclude=".claude" ^
    --exclude="node_modules" ^
    --exclude="storage/logs/*" ^
    --exclude="storage/sessions/*" ^
    --exclude="*.md" ^
    --exclude="*.log" ^
    --exclude="upload-and-refresh.cmd" ^
    --exclude=".vscode" ^
    --exclude=".idea" ^
    --exclude=".DS_Store" ^
    --exclude="Thumbs.db" ^
    --exclude="*.swp" ^
    --exclude="*.swo" ^
    --exclude="*~" ^
    . | ssh -p %SSH_PORT% -i "%SSH_KEY%" -o IdentitiesOnly=yes -o PreferredAuthentications=publickey -o PasswordAuthentication=no %SSH_USER%@%SSH_HOST% "cd %REMOTE_PATH% && tar -xzf - --exclude=config.php --exclude=db-config.php --exclude=storage/.encryption_key --exclude=.installed && chmod -R 775 storage && wp --path=~/www/coincrafterpro.com/public_html sg purge && echo '==^> Site refreshed at https://coincrafterpro.com/craft/'"

SET "DEPLOY_EXIT=%ERRORLEVEL%"
POPD

echo.
IF !DEPLOY_EXIT! NEQ 0 (
    echo ============================================================================
    echo  Deploy FAILED with exit code !DEPLOY_EXIT!.
    echo  Most common causes:
    echo    - Public key not imported on this SiteGround site yet
    echo    - Host fingerprint prompt on first run ^(answer yes, then re-run^)
    echo    - Wrong remote path
    echo ============================================================================
) ELSE (
    echo ============================================================================
    echo  Done. Check https://coincrafterpro.com/craft/ in an incognito window.
    echo ============================================================================
)

echo.
echo This window stays open. Close it when you are done reading.
echo.
cmd /k
