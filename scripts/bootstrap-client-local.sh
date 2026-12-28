#!/usr/bin/env bash

set -Eeuo pipefail

usage() {
    cat <<'USAGE'
Usage:
  ./scripts/bootstrap-client-local.sh CLIENT_KEY [--local-url URL] [--no-select] [--new-database | --existing-database]

Sets up a new selected-client local MySQL database, protected client .env,
Laravel migrations, source-controlled bootstrap, and runtime validation.
Only APP_ENV=local and DB_CONNECTION=mysql with a loopback DB_HOST are supported.
Existing client databases are never dropped or wiped. Re-runs use the client
.env created by this script and reconcile only that client's database/user.

Options:
  --local-url URL  Local public URL (default: http://CLIENT_KEY.test)
  --no-select      Do not change the root .env CLIENT_KEY after validation
  --new-database   Require absent client .env, database and account; no takeover
  --existing-database  Require the selected existing database; no provisioning or credential changes
USAGE
}

fail() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CLIENT_KEY="${1:-}"
LOCAL_URL=""
SELECT_CLIENT=true
NEW_DATABASE=false
EXISTING_DATABASE=false
WEB_GROUP="${ENGAGE_SEO_WEB_GROUP:-www-data}"
WEB_USER="${ENGAGE_SEO_WEB_USER:-www-data}"

if [[ "$CLIENT_KEY" == --help || "$CLIENT_KEY" == -h ]]; then
    usage
    exit 0
fi

[[ "$CLIENT_KEY" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || { usage >&2; fail 'Invalid client key.'; }
shift

while (($#)); do
    case "$1" in
        --local-url)
            [[ $# -ge 2 ]] || fail '--local-url requires an argument.'
            LOCAL_URL="$2"
            shift 2
            ;;
        --new-database)
            NEW_DATABASE=true
            shift
            ;;
        --existing-database)
            EXISTING_DATABASE=true
            shift
            ;;
        --no-select)
            SELECT_CLIENT=false
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *) fail "Unknown option: $1" ;;
    esac
done

[[ "$NEW_DATABASE" != true || "$EXISTING_DATABASE" != true ]] \
    || fail '--new-database and --existing-database are mutually exclusive.'

[[ -n "$LOCAL_URL" ]] || LOCAL_URL="http://${CLIENT_KEY}.test"
[[ "$LOCAL_URL" =~ ^https?://[a-zA-Z0-9][a-zA-Z0-9.-]*(:[0-9]{1,5})?/?$ ]] \
    || fail 'Local URL must be an absolute http(s) origin, without a path, query, or fragment.'

for executable in php python3 sudo mysql; do
    command -v "$executable" >/dev/null 2>&1 || fail "Missing required command: $executable"
done

getent group "$WEB_GROUP" >/dev/null || fail "Missing PHP-FPM group: $WEB_GROUP"
getent passwd "$WEB_USER" >/dev/null || fail "Missing PHP-FPM user: $WEB_USER"

ROOT_ENV="$ROOT_DIR/.env"
CLIENT_DIR="$ROOT_DIR/client/$CLIENT_KEY"
CLIENT_ENV="$CLIENT_DIR/.env"
CLIENT_ENV_EXAMPLE="$CLIENT_DIR/.env.example"
PERMISSIONS_HELPER="$ROOT_DIR/scripts/operations/lib/client_environment_permissions.py"

[[ -f "$ROOT_DIR/artisan" && -f "$ROOT_DIR/vendor/autoload.php" ]] \
    || fail 'Engage SEO must have installed PHP dependencies.'
[[ -f "$ROOT_ENV" && ! -L "$ROOT_ENV" ]] || fail 'Expected a regular root .env.'
[[ -f "$CLIENT_DIR/config/client.php" && -f "$CLIENT_ENV_EXAMPLE" ]] \
    || fail 'The client scaffold is missing.'
[[ ! -L "$CLIENT_DIR" && ! -L "$CLIENT_ENV" ]] || fail 'Refusing symlinked client paths.'
if [[ "$EXISTING_DATABASE" == true ]]; then
    [[ -f "$CLIENT_ENV" ]] \
        || fail 'Existing database update requires a regular client environment.'
fi

# Reconcile only the selected runtime paths before reading configuration or
# touching MySQL. This does not read or rewrite .env contents.
python3 "$PERMISSIONS_HELPER" prepare-client \
    --root "$ROOT_DIR" --client "$CLIENT_KEY" \
    --runtime-user "$WEB_USER" --runtime-group "$WEB_GROUP" \
    || fail 'Local SEO runtime permissions preflight failed.'
sudo -u "$WEB_USER" test -r "$ROOT_ENV" \
    || fail 'The PHP-FPM identity cannot read the root .env.'
sudo -u "$WEB_USER" test -x "$CLIENT_DIR" \
    || fail 'The PHP-FPM identity cannot traverse the selected client directory.'
if [[ -e "$CLIENT_ENV" ]]; then
    sudo -u "$WEB_USER" test -r "$CLIENT_ENV" \
        || fail 'The PHP-FPM identity cannot read the selected-client .env.'
fi

# Read only non-secret platform values. Do not source .env into a shell.
mapfile -t PLATFORM < <(php -r '
require $argv[1]."/vendor/autoload.php";
$v = Dotenv\Dotenv::createArrayBacked($argv[1], ".env")->safeLoad();
foreach (["APP_ENV", "DB_CONNECTION", "DB_HOST", "CLIENT_KEY"] as $key) {
    echo trim((string) ($v[$key] ?? "")), PHP_EOL;
}
' "$ROOT_DIR")
[[ "${PLATFORM[0]:-}" == local ]] || fail 'Refusing: root APP_ENV must be local.'
[[ "${PLATFORM[1]:-mysql}" == mysql ]] || fail 'Refusing: root DB_CONNECTION must be mysql.'
DB_HOST="${PLATFORM[2]:-127.0.0.1}"
[[ "$DB_HOST" == localhost || "$DB_HOST" == 127.0.0.1 ]] \
    || fail 'Refusing: local bootstrap requires a loopback MySQL host.'
if [[ "$EXISTING_DATABASE" == true ]]; then
    [[ "${PLATFORM[3]:-}" == "$CLIENT_KEY" ]] \
        || fail 'Existing database update requires the selected local client.'
fi

# Derive stable MySQL identifiers within the MySQL identifier and username limits.
mapfile -t MYSQL_IDENTITIES < <(python3 - "$CLIENT_KEY" <<'PY'
import hashlib
import sys
key = sys.argv[1].replace('-', '_')
digest = hashlib.sha256(key.encode()).hexdigest()[:10]
print(f"engage_seo_{key[:38]}_{digest}"[:64])
print(f"seo_{key[:14]}_{digest}"[:32])
PY
)
DATABASE="${MYSQL_IDENTITIES[0]}"
DATABASE_USER="${MYSQL_IDENTITIES[1]}"
DATABASE_HOST="$DB_HOST"

if [[ "$EXISTING_DATABASE" != true ]]; then
    # Prefer the Ubuntu root socket account, falling back to interactive root MySQL
    # authentication. The password, if required, is entered through MySQL's TTY.
    MYSQL_ADMIN=(sudo mysql --protocol=socket)
    if ! "${MYSQL_ADMIN[@]}" --batch --skip-column-names -e 'SELECT 1' >/dev/null 2>&1; then
        MYSQL_ADMIN=(sudo mysql --protocol=socket -p)
        "${MYSQL_ADMIN[@]}" --batch --skip-column-names -e 'SELECT 1' >/dev/null \
            || fail 'Unable to authenticate to local MySQL as an administrator.'
    fi
fi

CREATED_ENV=false
if [[ "$NEW_DATABASE" == true && ( -e "$CLIENT_ENV" || -L "$CLIENT_ENV" ) ]]; then
    fail "Fresh database creation requires an absent client environment."
fi
if [[ -e "$CLIENT_ENV" ]]; then
    [[ -f "$CLIENT_ENV" && ! -L "$CLIENT_ENV" ]] || fail 'Refusing non-regular client .env.'
    # Existing .env may be reused only if it contains the exact generated
    # database identity. No existing client credentials are overwritten.
    mapfile -t EXISTING < <(php -r '
require $argv[1]."/vendor/autoload.php";
$v = Dotenv\Dotenv::createArrayBacked($argv[2], ".env")->safeLoad();
foreach (["DB_DATABASE", "DB_USERNAME", "APP_URL"] as $key) {
    echo trim((string) ($v[$key] ?? "")), PHP_EOL;
}
' "$ROOT_DIR" "$CLIENT_DIR")
    [[ "${EXISTING[0]:-}" == "$DATABASE" && "${EXISTING[1]:-}" == "$DATABASE_USER" ]] \
        || fail 'Client .env has a different database identity. Refusing to change it.'
    [[ "${EXISTING[2]:-}" == "$LOCAL_URL" ]] \
        || fail 'Existing client APP_URL differs; pass its original --local-url.'
elif [[ "$EXISTING_DATABASE" == true ]]; then
    fail 'Existing client environment disappeared; refusing database provisioning.'
else
    # Preflight existing database/user before writing any credentials.
    DB_PRESENT="$("${MYSQL_ADMIN[@]}" --batch --skip-column-names \
        -e "SELECT COUNT(*) FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME='${DATABASE}'")"
    USER_PRESENT="$("${MYSQL_ADMIN[@]}" --batch --skip-column-names \
        -e "SELECT COUNT(*) FROM mysql.user WHERE user='${DATABASE_USER}'")"
    [[ "$DB_PRESENT" == 0 && "$USER_PRESENT" == 0 ]] \
        || fail 'Generated database/user already exists without a matching client .env; refusing takeover.'

    SECRET="$(python3 - <<'PY'
import secrets
print(secrets.token_hex(24))
PY
)"
    TEMP_ENV="$(mktemp)"
    trap 'rm -f -- "${TEMP_ENV:-}"' EXIT
    {
        printf '# Created by scripts/bootstrap-client-local.sh. Never commit.\n'
        printf 'APP_URL=%s\n' "$LOCAL_URL"
        printf 'DB_DATABASE=%s\n' "$DATABASE"
        printf 'DB_USERNAME=%s\n' "$DATABASE_USER"
        printf 'DB_PASSWORD=%s\n' "$SECRET"
        printf 'CACHE_PREFIX=seo-%s-local-cache-\n' "$CLIENT_KEY"
        printf 'REDIS_PREFIX=seo-%s-local-\n' "$CLIENT_KEY"
    } > "$TEMP_ENV"
    chmod 600 "$TEMP_ENV"
    if [[ "$NEW_DATABASE" == true ]]; then
        # The prepared client directory inherits the authorized web group.
        # Exclusive creation prevents overwriting an environment that appeared
        # after the namespace preflight.
        python3 - "$TEMP_ENV" "$CLIENT_ENV" <<'PYENV'
import os
from pathlib import Path
import sys
source, destination = map(Path, sys.argv[1:])
fd = os.open(destination, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
with os.fdopen(fd, "wb") as stream:
    stream.write(source.read_bytes())
    stream.flush()
    os.fchmod(stream.fileno(), 0o640)
    os.fsync(stream.fileno())
PYENV
    else
        sudo install -o "$(id -un)" -g "$WEB_GROUP" -m 640 "$TEMP_ENV" "$CLIENT_ENV"
    fi
    rm -f "$TEMP_ENV"
    trap - EXIT
    CREATED_ENV=true
fi

# Verify the newly created runtime file too; do not proceed to MySQL grants on
# an environment that the actual service identity cannot read.
python3 "$PERMISSIONS_HELPER" verify-client \
    --root "$ROOT_DIR" --client "$CLIENT_KEY" \
    --runtime-user "$WEB_USER" --runtime-group "$WEB_GROUP" \
    || fail 'SEO client runtime permissions changed unexpectedly.'
sudo -u "$WEB_USER" test -r "$CLIENT_ENV" \
    || fail 'The PHP-FPM identity cannot read the client .env.'

if [[ "$EXISTING_DATABASE" != true ]]; then
# Get the credential only in-process, never on stdout. No SQL or password
# values are passed in command-line arguments.
DB_PASSWORD_VALUE="$(php -r '
require $argv[1]."/vendor/autoload.php";
$v = Dotenv\Dotenv::createArrayBacked($argv[2], ".env")->safeLoad();
echo $v["DB_PASSWORD"] ?? "";
' "$ROOT_DIR" "$CLIENT_DIR")"
[[ "$DB_PASSWORD_VALUE" =~ ^[a-f0-9]{48}$ ]] \
    || fail 'This bootstrap only resumes its own generated 48-character hex password.'

# Escape identifiers via a strict generated identifier alphabet, and password
# via a fixed hex alphabet. This only creates/grants this selected client's user.
[[ "$DATABASE" =~ ^[a-z0-9_]+$ && "$DATABASE_USER" =~ ^[a-z0-9_]+$ ]] \
    || fail 'Invalid derived MySQL identifiers.'
MYSQL_GRANT_HOST="$DATABASE_HOST"

if [[ "$NEW_DATABASE" == true ]]; then
    # Re-check absence using CREATE, not an upsert. A collision must abort
    # before granting or changing a preexisting account.
    DB_GRANT_SCOPE="${DATABASE//_/\\_}"
    SQL="$(cat <<SQL
CREATE DATABASE \`$DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER '$DATABASE_USER'@'$MYSQL_GRANT_HOST' IDENTIFIED BY '$DB_PASSWORD_VALUE';
GRANT ALL PRIVILEGES ON \`$DB_GRANT_SCOPE\`.* TO '$DATABASE_USER'@'$MYSQL_GRANT_HOST';
SQL
)"
else
SQL="$(cat <<SQL
CREATE DATABASE IF NOT EXISTS \`$DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DATABASE_USER'@'$MYSQL_GRANT_HOST' IDENTIFIED BY '$DB_PASSWORD_VALUE';
ALTER USER '$DATABASE_USER'@'$MYSQL_GRANT_HOST' IDENTIFIED BY '$DB_PASSWORD_VALUE';
GRANT ALL PRIVILEGES ON \`$DATABASE\`.* TO '$DATABASE_USER'@'$MYSQL_GRANT_HOST';
SQL
)"

fi

if ! printf '%s\n' "$SQL" | "${MYSQL_ADMIN[@]}" --batch --skip-force >/dev/null; then
    unset SQL DB_PASSWORD_VALUE SECRET
    fail 'MySQL setup failed. Client .env was retained for a safe rerun.'
fi
unset SQL DB_PASSWORD_VALUE SECRET
fi

cd "$ROOT_DIR"
# The explicit process CLIENT_KEY overrides the root selection until final
# success. Never migrate or bootstrap the previously selected client.
# Clear only compiled configuration before migrations. A brand-new client
# database does not yet have a database-backed cache table, so running
# optimize:clear (which invokes cache:clear) here would fail prematurely.
CLIENT_KEY="$CLIENT_KEY" php artisan config:clear --no-ansi
if [[ "$EXISTING_DATABASE" == true ]]; then
    CLIENT_KEY="$CLIENT_KEY" php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = $app["db"]->connection();
if ($app->environment() !== "local"
    || config("client.key") !== $argv[1]
    || $db->getDriverName() !== "mysql"
    || !in_array($db->getConfig("host"), ["localhost", "127.0.0.1"], true)
    || $db->getConfig("username") !== $argv[3]) {
    exit(1);
}
$row = $db->selectOne("SELECT DATABASE() AS db");
exit($row->db === $argv[2] ? 0 : 1);
' "$CLIENT_KEY" "$DATABASE" "$DATABASE_USER" \
        || fail 'Existing local database connection could not be verified. No migration was attempted.'
fi
CLIENT_KEY="$CLIENT_KEY" php artisan migrate --force --no-ansi
CLIENT_KEY="$CLIENT_KEY" php artisan optimize:clear --no-ansi
CLIENT_KEY="$CLIENT_KEY" php artisan client:bootstrap --no-ansi
CLIENT_KEY="$CLIENT_KEY" php artisan setup:validate --no-ansi

# Check the real web identity rather than trusting a successful developer CLI.
sudo -u "$WEB_USER" test -r "$CLIENT_ENV" \
    || fail 'The PHP-FPM identity cannot read the client .env.'
sudo -u "$WEB_USER" test -r "$CLIENT_DIR/config/client.php" \
    || fail 'The PHP-FPM identity cannot read client configuration.'
sudo -u "$WEB_USER" env CLIENT_KEY="$CLIENT_KEY" php artisan about --only=environment --no-ansi >/dev/null \
    || fail 'Laravel cannot boot as the PHP-FPM identity.'

if [[ "$SELECT_CLIENT" == true && "$EXISTING_DATABASE" != true ]]; then
    # Update CLIENT_KEY last, atomically, preserving owner/group/mode and every
    # unrelated root setting. Refuse ambiguous duplicate selection lines.
    python3 - "$ROOT_ENV" "$CLIENT_KEY" <<'PY'
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

path = Path(sys.argv[1])
key = sys.argv[2]
if not path.is_file() or path.is_symlink():
    raise SystemExit('Refusing unsafe root .env.')
current = path.read_text()
pattern = re.compile(r'(?m)^([ \t]*(?:export[ \t]+)?CLIENT_KEY[ \t]*=).*$')
count = len(pattern.findall(current))
if count > 1:
    raise SystemExit('Root .env has multiple CLIENT_KEY assignments; refusing modification.')
if count:
    updated = pattern.sub(lambda match: match.group(1) + key, current)
else:
    updated = current.rstrip('\n') + '\nCLIENT_KEY=' + key + '\n'
if updated != current:
    st = path.stat()
    if st.st_uid != os.getuid():
        raise SystemExit('Root .env is not owned by the current deploy user.')
    fd, temp = tempfile.mkstemp(prefix='.env.client-', dir=path.parent)
    try:
        with os.fdopen(fd, 'w') as stream:
            stream.write(updated)
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(temp, st.st_mode & 0o777)
        try:
            os.chown(temp, st.st_uid, st.st_gid)
        except PermissionError:
            subprocess.run(['sudo', 'chown', '--reference=' + str(path), temp], check=True)
        os.replace(temp, path)
    finally:
        Path(temp).unlink(missing_ok=True)
PY
    python3 "$PERMISSIONS_HELPER" verify-root \
        --root "$ROOT_DIR" --runtime-user "$WEB_USER" --runtime-group "$WEB_GROUP" \
        || fail 'Root .env permissions changed during selected-client update.'
    sudo -u "$WEB_USER" test -r "$ROOT_ENV" \
        || fail 'The PHP-FPM identity cannot read the updated root .env.'
fi

printf '\nEngage SEO local client ready\n'
printf '  Client:   %s\n' "$CLIENT_KEY"
printf '  URL:      %s\n' "$LOCAL_URL"
printf '  Database: %s\n' "$DATABASE"
printf '  Selected: %s\n' "$SELECT_CLIENT"