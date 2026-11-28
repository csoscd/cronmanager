#!/usr/bin/env bash
# =============================================================================
# Cronmanager Agent Container – entrypoint.sh
#
# Steps executed on every container start:
#   1. Generate /opt/cronmanager/agent/config/config.json from environment variables.
#   2. Wait for MariaDB and apply schema.sql if the 'cronjobs' table is missing.
#   3. Fix SSH key permissions (host-mounted keys are often 644).
#   4. Configure nginx TLS reverse proxy (when AGENT_TLS_ENABLED=true).
#   5. Start the system cron daemon in the background.
#   6. Read bind address and port from the generated config and start the PHP
#      built-in server as the foreground process (PID 1 equivalent).
#      When TLS is enabled, PHP binds on 127.0.0.1:18865 and nginx terminates
#      TLS on 0.0.0.0:8865, proxying to the PHP server.
#
# Required environment variables:
#   AGENT_HMAC_SECRET   – shared secret for HMAC-SHA256 request signing
#   DB_PASSWORD         – MariaDB password for the application user
#
# Optional environment variables (shown with their defaults):
#   AGENT_BIND_ADDRESS  0.0.0.0
#   AGENT_PORT          8865
#   AGENT_WEB_PORT      (unset) When set, a second PHP built-in server instance is
#                               started on this port alongside the main exec pool.
#                               The web container's web_pool_url agent field should
#                               point here so UI reads are isolated from cron-wrapper
#                               writes on AGENT_PORT.  When AGENT_TLS_ENABLED=true,
#                               nginx terminates TLS on this port too (→ 127.0.0.1:18866);
#                               without TLS, PHP binds directly on 0.0.0.0:AGENT_WEB_PORT.
#                               Example: AGENT_WEB_PORT=8866
#   PHP_CLI_WEB_SERVER_WORKERS  6  Worker count for the optional web pool
#   DB_HOST             cronmanager-db
#   DB_PORT             3306
#   DB_NAME             cronmanager
#   DB_USER             cronmanager
#   LOG_PATH            /opt/cronmanager/agent/log/cronmanager-agent.log
#   LOG_LEVEL           info
#   LOG_MAX_DAYS        30
#   MAIL_ENABLED        false
#   MAIL_HOST           smtp.example.com
#   MAIL_PORT           587
#   MAIL_USERNAME       ""
#   MAIL_PASSWORD       ""
#   MAIL_FROM           alerts@example.com
#   MAIL_FROM_NAME      Cronmanager
#   MAIL_TO             admin@example.com
#   MAIL_ENCRYPTION     tls
#   TELEGRAM_ENABLED    false
#   TELEGRAM_BOT_TOKEN  ""
#   TELEGRAM_CHAT_ID    ""
#   TELEGRAM_TIMEOUT    15
#   CRON_WRAPPER_SCRIPT /opt/cronmanager/agent/bin/cron-wrapper.sh
#   AGENT_TLS_ENABLED   true
#   TLS_CERT_FILE       /opt/cronmanager/agent/tls/cert.pem
#   TLS_KEY_FILE        /opt/cronmanager/agent/tls/key.pem
#   INFLUXDB_ENABLED    false
#   INFLUXDB_URL        http://influxdb:8086
#   INFLUXDB_TOKEN      ""
#   INFLUXDB_ORG        ""
#   INFLUXDB_BUCKET     cronmanager
#   INFLUXDB_TIMEOUT    10
#   AGENT_SETTINGS_KEY  ""  (optional) When set, sensitive fields stored in the
#                           agent_settings DB table (mail.password, telegram.bot_token,
#                           influxdb.token) are encrypted with AES-256-CBC at rest.
#                           Use at least 32 random characters: openssl rand -hex 32
#                           If unset, values are stored as plaintext (same as before).
#                           Removing the key after setting it makes stored credentials
#                           unreadable — re-save all settings via the web UI afterwards.
#
# @author  Christian Schulz <technik@meinetechnikwelt.rocks>
# @license GNU General Public License version 3 or later
# =============================================================================

set -uo pipefail

AGENT_DIR="${AGENT_DIR:-/opt/cronmanager/agent}"
CONFIG_FILE="${AGENT_DIR}/config/config.json"
SCHEMA_FILE="${SCHEMA_FILE:-/opt/cronmanager/schema.sql}"

# ── Logging helpers ───────────────────────────────────────────────────────────
log_info()  { echo "[entrypoint] [INFO]  $(date -Iseconds) $*"; }
log_warn()  { echo "[entrypoint] [WARN]  $(date -Iseconds) $*"; }
log_error() { echo "[entrypoint] [ERROR] $(date -Iseconds) $*" >&2; }

# =============================================================================
# 1. Generate config.json from environment variables
# =============================================================================

log_info "Generating ${CONFIG_FILE} from environment variables..."

# Validate required variables
if [[ -z "${AGENT_HMAC_SECRET:-}" ]]; then
    log_error "AGENT_HMAC_SECRET is required but not set."
    exit 1
fi
if [[ -z "${DB_PASSWORD:-}" ]]; then
    log_error "DB_PASSWORD is required but not set."
    exit 1
fi

mkdir -p "${AGENT_DIR}/config"

php -r "
\$config = [
    'agent' => array_filter([
        'bind_address' => getenv('AGENT_BIND_ADDRESS') ?: '0.0.0.0',
        'port'         => (int)(getenv('AGENT_PORT') ?: 8865),
        'hmac_secret'  => getenv('AGENT_HMAC_SECRET'),
        'tls_enabled'  => filter_var(getenv('AGENT_TLS_ENABLED') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'web_port'     => getenv('AGENT_WEB_PORT') ? (int)getenv('AGENT_WEB_PORT') : null,
        'web_workers'  => getenv('AGENT_WEB_PORT') ? (int)(getenv('PHP_CLI_WEB_SERVER_WORKERS') ?: 6) : null,
    ], fn(\$v) => \$v !== null),
    'database' => [
        'host'     => getenv('DB_HOST') ?: 'cronmanager-db',
        'port'     => (int)(getenv('DB_PORT') ?: 3306),
        'name'     => getenv('DB_NAME') ?: 'cronmanager',
        'user'     => getenv('DB_USER') ?: 'cronmanager',
        'password' => getenv('DB_PASSWORD'),
    ],
    'logging' => [
        'path'     => getenv('LOG_PATH') ?: '/opt/cronmanager/agent/log/cronmanager-agent.log',
        'level'    => getenv('LOG_LEVEL') ?: 'info',
        'max_days' => (int)(getenv('LOG_MAX_DAYS') ?: 30),
    ],
    'mail' => [
        'enabled'   => filter_var(getenv('MAIL_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'host'      => getenv('MAIL_HOST') ?: 'smtp.example.com',
        'port'      => (int)(getenv('MAIL_PORT') ?: 587),
        'username'  => getenv('MAIL_USERNAME') ?: '',
        'password'  => getenv('MAIL_PASSWORD') ?: '',
        'from'      => getenv('MAIL_FROM') ?: 'alerts@example.com',
        'from_name' => getenv('MAIL_FROM_NAME') ?: 'Cronmanager',
        'to'        => getenv('MAIL_TO') ?: 'admin@example.com',
        'encryption'=> getenv('MAIL_ENCRYPTION') ?: 'tls',
    ],
    'telegram' => [
        'enabled'   => filter_var(getenv('TELEGRAM_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'bot_token' => getenv('TELEGRAM_BOT_TOKEN') ?: '',
        'chat_id'   => getenv('TELEGRAM_CHAT_ID') ?: '',
        'timeout'   => (int)(getenv('TELEGRAM_TIMEOUT') ?: 15),
    ],
    'cron' => [
        'wrapper_script' => getenv('CRON_WRAPPER_SCRIPT') ?: '/opt/cronmanager/agent/bin/cron-wrapper.sh',
    ],
    'influxdb' => [
        'enabled' => filter_var(getenv('INFLUXDB_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'url'     => getenv('INFLUXDB_URL')    ?: 'http://influxdb:8086',
        'token'   => getenv('INFLUXDB_TOKEN')  ?: '',
        'org'     => getenv('INFLUXDB_ORG')    ?: '',
        'bucket'  => getenv('INFLUXDB_BUCKET') ?: 'cronmanager',
        'timeout' => (int)(getenv('INFLUXDB_TIMEOUT') ?: 10),
    ],
];
file_put_contents('${CONFIG_FILE}', json_encode(\$config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
echo 'Config written.' . PHP_EOL;
"

log_info "Config written to ${CONFIG_FILE}."

# =============================================================================
# 2. Wait for MariaDB, apply schema, and run pending migrations
# =============================================================================

DB_HOST="${DB_HOST:-cronmanager-db}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:-cronmanager}"
DB_USER="${DB_USER:-cronmanager}"
MIGRATIONS_DIR="${AGENT_DIR}/sql/migrations"

log_info "Waiting for MariaDB at ${DB_HOST}:${DB_PORT}..."

MAX_RETRIES=30
RETRY_WAIT=2
CONNECTED=false

for i in $(seq 1 $MAX_RETRIES); do
    if DB_HOST="${DB_HOST}" DB_PORT="${DB_PORT}" DB_NAME="${DB_NAME}" DB_USER="${DB_USER}" \
       php -r "
        try {
            \$pdo = new PDO(
                'mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME'),
                getenv('DB_USER'),
                getenv('DB_PASSWORD'),
                [PDO::ATTR_TIMEOUT => 3]
            );
            exit(0);
        } catch (Exception \$e) {
            exit(1);
        }
    " 2>/dev/null; then
        CONNECTED=true
        log_info "MariaDB is reachable (attempt ${i}/${MAX_RETRIES})."
        break
    fi
    log_info "MariaDB not ready yet (attempt ${i}/${MAX_RETRIES}), retrying in ${RETRY_WAIT}s..."
    sleep $RETRY_WAIT
done

if [[ "$CONNECTED" == false ]]; then
    log_error "Could not connect to MariaDB after ${MAX_RETRIES} attempts. Aborting."
    exit 1
fi

# ── 2a. Apply schema.sql on first boot ────────────────────────────────────────

log_info "Checking database schema..."
FRESH_INSTALL=false

TABLE_EXISTS=$(DB_HOST="${DB_HOST}" DB_PORT="${DB_PORT}" DB_NAME="${DB_NAME}" DB_USER="${DB_USER}" \
php -r "
    try {
        \$pdo = new PDO(
            'mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME'),
            getenv('DB_USER'),
            getenv('DB_PASSWORD')
        );
        \$stmt = \$pdo->query(\"SHOW TABLES LIKE 'cronjobs'\");
        echo \$stmt->rowCount() > 0 ? 'yes' : 'no';
    } catch (Exception \$e) {
        echo 'error: ' . \$e->getMessage();
        exit(1);
    }
" 2>/dev/null)

if [[ "$TABLE_EXISTS" == "no" ]]; then
    log_info "Schema not found – applying ${SCHEMA_FILE}..."
    if [[ ! -f "$SCHEMA_FILE" ]]; then
        log_error "Schema file not found: ${SCHEMA_FILE}"
        exit 1
    fi
    DB_HOST="${DB_HOST}" DB_PORT="${DB_PORT}" DB_NAME="${DB_NAME}" DB_USER="${DB_USER}" \
    SCHEMA_FILE="${SCHEMA_FILE}" php -r "
        \$sql = file_get_contents(getenv('SCHEMA_FILE'));
        try {
            \$pdo = new PDO(
                'mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME'),
                getenv('DB_USER'),
                getenv('DB_PASSWORD')
            );
            \$pdo->exec(\$sql);
            echo 'Schema applied successfully.' . PHP_EOL;
        } catch (Exception \$e) {
            fwrite(STDERR, 'Schema init failed: ' . \$e->getMessage() . PHP_EOL);
            exit(1);
        }
    "
    log_info "Database schema initialised."
    FRESH_INSTALL=true
elif [[ "$TABLE_EXISTS" == "yes" ]]; then
    log_info "Database schema already present."
else
    log_warn "Could not determine schema state (${TABLE_EXISTS}) – continuing anyway."
fi

# ── 2b. Ensure schema_migrations table exists ─────────────────────────────────
# Needed for installations that predate the migration-tracking feature.

DB_HOST="${DB_HOST}" DB_PORT="${DB_PORT}" DB_NAME="${DB_NAME}" DB_USER="${DB_USER}" \
php -r "
    \$pdo = new PDO(
        'mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME'),
        getenv('DB_USER'),
        getenv('DB_PASSWORD')
    );
    \$pdo->exec(\"CREATE TABLE IF NOT EXISTS schema_migrations (
        filename   VARCHAR(255) NOT NULL,
        applied_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (filename)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci\");
" 2>/dev/null && log_info "schema_migrations table ready." \
             || log_warn "Could not ensure schema_migrations table."

# ── 2c. Seed schema_migrations on fresh install ───────────────────────────────
# All bundled migrations are already included in schema.sql, so mark them as
# applied without executing them again.

if [[ "$FRESH_INSTALL" == true ]]; then
    log_info "Fresh install – seeding schema_migrations with bundled migrations..."
    for mig in $(ls -1v "${MIGRATIONS_DIR}"/*.sql 2>/dev/null); do
        fname=$(basename "$mig")
        DB_HOST="${DB_HOST}" DB_PORT="${DB_PORT}" DB_NAME="${DB_NAME}" DB_USER="${DB_USER}" \
        MIGRATION_NAME="${fname}" php -r "
            \$pdo = new PDO(
                'mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME'),
                getenv('DB_USER'),
                getenv('DB_PASSWORD')
            );
            \$stmt = \$pdo->prepare('INSERT IGNORE INTO schema_migrations (filename) VALUES (?)');
            \$stmt->execute([getenv('MIGRATION_NAME')]);
        " 2>/dev/null && log_info "  seeded: ${fname}" \
                      || log_warn "  could not seed: ${fname}"
    done
fi

# ── 2d. Apply pending migrations ──────────────────────────────────────────────

log_info "Checking for pending migrations..."
MIGRATIONS_APPLIED=0

for mig in $(ls -1v "${MIGRATIONS_DIR}"/*.sql 2>/dev/null); do
    fname=$(basename "$mig")

    ALREADY_APPLIED=$(DB_HOST="${DB_HOST}" DB_PORT="${DB_PORT}" DB_NAME="${DB_NAME}" DB_USER="${DB_USER}" \
    MIGRATION_NAME="${fname}" php -r "
        \$pdo = new PDO(
            'mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME'),
            getenv('DB_USER'),
            getenv('DB_PASSWORD')
        );
        \$stmt = \$pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE filename = ?');
        \$stmt->execute([getenv('MIGRATION_NAME')]);
        echo \$stmt->fetchColumn();
    " 2>/dev/null || echo "0")

    if [[ "${ALREADY_APPLIED}" -gt 0 ]]; then
        log_info "  already applied: ${fname}"
        continue
    fi

    log_info "  applying: ${fname}..."
    RESULT=$(DB_HOST="${DB_HOST}" DB_PORT="${DB_PORT}" DB_NAME="${DB_NAME}" DB_USER="${DB_USER}" \
    MIGRATION_FILE="${mig}" MIGRATION_NAME="${fname}" php -r "
        try {
            \$sql = file_get_contents(getenv('MIGRATION_FILE'));
            \$pdo = new PDO(
                'mysql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_NAME'),
                getenv('DB_USER'),
                getenv('DB_PASSWORD'),
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            \$pdo->exec(\$sql);
            \$stmt = \$pdo->prepare('INSERT IGNORE INTO schema_migrations (filename) VALUES (?)');
            \$stmt->execute([getenv('MIGRATION_NAME')]);
            echo 'ok';
        } catch (Exception \$e) {
            echo 'fail: ' . \$e->getMessage();
        }
    " 2>/dev/null)

    if [[ "$RESULT" == "ok" ]]; then
        log_info "  applied: ${fname}"
        MIGRATIONS_APPLIED=$((MIGRATIONS_APPLIED + 1))
    else
        log_warn "  FAILED: ${fname} – ${RESULT#fail: }"
        log_warn "  Migration will be retried on next container start."
    fi
done

if [[ "$MIGRATIONS_APPLIED" -gt 0 ]]; then
    log_info "${MIGRATIONS_APPLIED} migration(s) applied."
else
    log_info "No pending migrations."
fi

# =============================================================================
# 3. Fix SSH key permissions
#    The host's ~/.ssh directory is mounted read-only.  SSH refuses to use
#    keys if the directory or files have permissions wider than 0700/0600.
#    We copy the keys to a writable location and fix permissions there.
# =============================================================================


if [[ -d /root/.ssh ]]; then
    SSH_PERMS_OK=true

    _dir_perm=$(stat -c '%a' /root/.ssh 2>/dev/null || echo "000")
    if [[ "$_dir_perm" != "700" && "$_dir_perm" != "600" ]]; then
        SSH_PERMS_OK=false
    fi

    if [[ "$SSH_PERMS_OK" == false ]]; then
        log_warn "/root/.ssh permissions may be too open ($_dir_perm). Copying to writable location..."
        mkdir -p /root/.ssh-rw
        cp -rp /root/.ssh/. /root/.ssh-rw/ 2>/dev/null || true
        chmod 700 /root/.ssh-rw
        find /root/.ssh-rw -type f -exec chmod 600 {} \;
        export HOME_SSH=/root/.ssh-rw
        log_info "SSH keys copied to /root/.ssh-rw with correct permissions."
    else
        log_info "SSH key permissions look correct."
    fi
else
    log_warn "/root/.ssh not found – remote (SSH) targets will not be available."
fi

# =============================================================================
# 4. Configure nginx TLS reverse proxy
#    When AGENT_TLS_ENABLED=true, nginx terminates TLS on 0.0.0.0:8865 and
#    forwards plain HTTP to the PHP built-in server on 127.0.0.1:18865.
#    A self-signed certificate is generated automatically when no cert files
#    are found at the configured paths.
# =============================================================================

AGENT_TLS_ENABLED="${AGENT_TLS_ENABLED:-true}"
TLS_CERT_FILE="${TLS_CERT_FILE:-/opt/cronmanager/agent/tls/cert.pem}"
TLS_KEY_FILE="${TLS_KEY_FILE:-/opt/cronmanager/agent/tls/key.pem}"
TLS_INTERNAL_PORT=18865
WEB_INTERNAL_PORT=18866

if [[ "${AGENT_TLS_ENABLED}" == "true" ]]; then
    log_info "TLS enabled – configuring nginx reverse proxy..."

    TLS_DIR=$(dirname "${TLS_CERT_FILE}")
    mkdir -p "${TLS_DIR}"

    # Auto-generate a self-signed certificate when none exists
    if [[ ! -f "${TLS_CERT_FILE}" ]] || [[ ! -f "${TLS_KEY_FILE}" ]]; then
        log_info "No TLS certificate found at ${TLS_CERT_FILE} – generating self-signed certificate..."
        TLS_CERT_FILE="${TLS_CERT_FILE}" TLS_KEY_FILE="${TLS_KEY_FILE}" php -r "
            \$key = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            if (!\$key) {
                fwrite(STDERR, 'openssl_pkey_new failed: ' . implode(', ', array_reverse(array_keys(openssl_error_string() ? [] : []))) . PHP_EOL);
                exit(1);
            }
            \$csr = openssl_csr_new(
                ['CN' => 'cronmanager-agent', 'O' => 'Cronmanager'],
                \$key,
                ['digest_alg' => 'sha256']
            );
            \$cert = openssl_csr_sign(\$csr, null, \$key, 3650, ['digest_alg' => 'sha256'], 0);
            openssl_x509_export(\$cert, \$certPem);
            openssl_pkey_export(\$key, \$keyPem);
            file_put_contents(getenv('TLS_CERT_FILE'), \$certPem);
            file_put_contents(getenv('TLS_KEY_FILE'), \$keyPem);
            chmod(getenv('TLS_KEY_FILE'), 0600);
            echo 'Certificate written.' . PHP_EOL;
        " || { log_error "Failed to generate self-signed TLS certificate."; exit 1; }
        log_info "Self-signed TLS certificate generated (valid 10 years)."
    else
        log_info "TLS certificate found at ${TLS_CERT_FILE}."
    fi

    # Remove the default nginx site to avoid port conflicts
    rm -f /etc/nginx/sites-enabled/default

    # Use the configured external port (from env var; config.json is not yet read at this point)
    AGENT_EXTERNAL_PORT="${AGENT_PORT:-8865}"

    # Write the agent nginx vhost
    cat > /etc/nginx/sites-enabled/cronmanager-agent.conf << NGINX_EOF
server {
    listen 0.0.0.0:${AGENT_EXTERNAL_PORT} ssl;

    ssl_certificate     ${TLS_CERT_FILE};
    ssl_certificate_key ${TLS_KEY_FILE};
    ssl_protocols       TLSv1.2 TLSv1.3;
    ssl_ciphers         HIGH:!aNULL:!MD5;
    ssl_session_cache   shared:SSL:10m;
    ssl_session_timeout 10m;

    access_log /dev/stdout;
    error_log  /dev/stderr;

    location / {
        proxy_pass         http://127.0.0.1:${TLS_INTERNAL_PORT};
        proxy_set_header   Host \$host;
        proxy_set_header   X-Real-IP \$remote_addr;
        proxy_read_timeout 60;
        proxy_connect_timeout 10;
    }

    # Prune endpoints can take several minutes (large DELETE + OPTIMIZE TABLE)
    location ~ ^/maintenance/(logs|perflog)/prune$ {
        proxy_pass         http://127.0.0.1:${TLS_INTERNAL_PORT};
        proxy_set_header   Host \$host;
        proxy_set_header   X-Real-IP \$remote_addr;
        proxy_read_timeout 300;
        proxy_connect_timeout 10;
    }
}
NGINX_EOF

    # Optionally add a second server block for the web pool
    if [[ -n "${AGENT_WEB_PORT:-}" ]]; then
        cat >> /etc/nginx/sites-enabled/cronmanager-agent.conf << NGINX_WEB_EOF

server {
    listen 0.0.0.0:${AGENT_WEB_PORT} ssl;

    ssl_certificate     ${TLS_CERT_FILE};
    ssl_certificate_key ${TLS_KEY_FILE};
    ssl_protocols       TLSv1.2 TLSv1.3;
    ssl_ciphers         HIGH:!aNULL:!MD5;
    ssl_session_cache   shared:SSL:10m;
    ssl_session_timeout 10m;

    access_log /dev/stdout;
    error_log  /dev/stderr;

    location / {
        proxy_pass         http://127.0.0.1:${WEB_INTERNAL_PORT};
        proxy_set_header   Host \$host;
        proxy_set_header   X-Real-IP \$remote_addr;
        proxy_read_timeout 60;
        proxy_connect_timeout 10;
    }
}
NGINX_WEB_EOF
        log_info "Web pool nginx block added (0.0.0.0:${AGENT_WEB_PORT} → 127.0.0.1:${WEB_INTERNAL_PORT})."
    fi

    # Validate config and start nginx
    if nginx -t 2>&1; then
        nginx
        log_info "nginx TLS reverse proxy started (0.0.0.0:${AGENT_EXTERNAL_PORT} → 127.0.0.1:${TLS_INTERNAL_PORT})."
    else
        log_error "nginx configuration test failed – aborting."
        exit 1
    fi
else
    log_info "TLS disabled (AGENT_TLS_ENABLED=${AGENT_TLS_ENABLED})."
fi

# =============================================================================
# 5. Resync crontab from database
#    Rebuilds all crontab entries so that jobs are never lost after a
#    container recreation (e.g. Portainer stack redeploy, image update).
# =============================================================================

RESYNC_SCRIPT="${AGENT_DIR}/bin/resync-crontab.php"

if [[ -f "$RESYNC_SCRIPT" ]]; then
    log_info "Resyncing crontab entries from database..."
    if php "${RESYNC_SCRIPT}" 2>&1; then
        log_info "Crontab resync completed."
    else
        log_warn "Crontab resync exited with errors – jobs may need a manual resync."
    fi
else
    log_warn "Resync script not found at ${RESYNC_SCRIPT} – skipping crontab resync."
fi

# =============================================================================
# 5b. Startup orphan cleanup
#     Marks any execution_log rows still in "running" state (finished_at IS NULL)
#     as interrupted (exit_code = -5) so they do not remain stuck in the UI
#     after an ungraceful agent shutdown or container restart.
#     A 2-minute grace period prevents false positives for jobs just launched.
# =============================================================================

CLEANUP_SCRIPT="${AGENT_DIR}/bin/startup-cleanup.php"

if [[ -f "$CLEANUP_SCRIPT" ]]; then
    log_info "Running startup orphan cleanup..."
    php "${CLEANUP_SCRIPT}" 2>&1 || true
    log_info "Startup orphan cleanup done."
else
    log_warn "Startup cleanup script not found at ${CLEANUP_SCRIPT} – skipping."
fi

# =============================================================================
# 5c. Install execution-limit checker cron entry and start cron daemon
# =============================================================================

LIMITS_CRON_FILE="/etc/cron.d/cronmanager-limits"
LIMITS_CHECKER="${AGENT_DIR}/bin/check-limits.php"

log_info "Installing execution-limit checker cron entry..."
printf '* * * * * root /usr/bin/php %s >> /dev/null 2>&1\n' "${LIMITS_CHECKER}" \
    > "${LIMITS_CRON_FILE}"
chmod 0644 "${LIMITS_CRON_FILE}"
log_info "Cron entry written to ${LIMITS_CRON_FILE}."

PRUNE_CRON_FILE="/etc/cron.d/cronmanager-prune"
PRUNE_SCRIPT="${AGENT_DIR}/bin/prune-logs.php"

log_info "Installing log pruner cron entry..."
printf '0 2 * * * root /usr/bin/php %s >> /dev/null 2>&1\n' "${PRUNE_SCRIPT}" \
    > "${PRUNE_CRON_FILE}"
chmod 0644 "${PRUNE_CRON_FILE}"
log_info "Cron entry written to ${PRUNE_CRON_FILE}."

log_info "Starting cron daemon..."
cron -f &
CRON_PID=$!
log_info "Cron daemon started (PID ${CRON_PID})."

# =============================================================================
# 5d. Start optional web pool (background)
#     When AGENT_WEB_PORT is set, a second PHP built-in server instance is
#     started for web UI / API traffic, keeping cron-wrapper calls (always on
#     AGENT_PORT) isolated from busy UI reads.
#
#     TLS mode (AGENT_TLS_ENABLED=true):
#       PHP binds on 127.0.0.1:18866; nginx terminates TLS on 0.0.0.0:AGENT_WEB_PORT.
#       Set web_pool_url = https://<host>:AGENT_WEB_PORT in the web container.
#
#     Plain HTTP mode:
#       PHP binds directly on 0.0.0.0:AGENT_WEB_PORT.
#       Set web_pool_url = http://<host>:AGENT_WEB_PORT in the web container.
#       Only use this for same-Docker-network deployments.
# =============================================================================

# Resolve agent entry point here so it is available for both the web pool
# (step 5d) and the main exec pool (step 6).
AGENT_PHP="${AGENT_DIR}/agent.php"
if [[ ! -f "$AGENT_PHP" ]]; then
    log_error "Agent entry point not found: ${AGENT_PHP}"
    exit 1
fi

AGENT_WEB_PORT="${AGENT_WEB_PORT:-}"
if [[ -n "${AGENT_WEB_PORT}" ]]; then
    WEB_WORKERS="${PHP_CLI_WEB_SERVER_WORKERS:-6}"

    if [[ "${AGENT_TLS_ENABLED}" == "true" ]]; then
        WEB_PHP_BIND="127.0.0.1:${WEB_INTERNAL_PORT}"
        log_info "Starting web pool on 127.0.0.1:${WEB_INTERNAL_PORT} (nginx TLS on 0.0.0.0:${AGENT_WEB_PORT}, ${WEB_WORKERS} workers)..."
    else
        WEB_PHP_BIND="0.0.0.0:${AGENT_WEB_PORT}"
        log_info "Starting web pool on 0.0.0.0:${AGENT_WEB_PORT} (plain HTTP, ${WEB_WORKERS} workers)..."
    fi

    PHP_CLI_SERVER_WORKERS="${WEB_WORKERS}" php \
        -d opcache.enable=1 \
        -d opcache.enable_cli=1 \
        -d opcache.jit=off \
        -S "${WEB_PHP_BIND}" "${AGENT_PHP}" &
    WEB_PHP_PID=$!
    log_info "Web pool started (PID ${WEB_PHP_PID})."
fi

# =============================================================================
# 6. Start PHP built-in server (foreground – becomes main process)
#
#    TLS mode  : PHP binds on 127.0.0.1:18865 (internal only); nginx handles
#                the external TLS port 8865.
#    Plain mode: PHP binds on AGENT_BIND_ADDRESS:AGENT_PORT (default 0.0.0.0:8865).
# =============================================================================

# Re-read bind address and port from the generated config file
BIND_ADDRESS="0.0.0.0"
PORT="8865"

if [[ -f "$CONFIG_FILE" ]]; then
    _parsed=$(php -r "
        \$c = json_decode(file_get_contents('${CONFIG_FILE}'), true);
        if (!\$c) { echo '0.0.0.0 8865'; exit; }
        echo (\$c['agent']['bind_address'] ?? '0.0.0.0') . ' ' . (\$c['agent']['port'] ?? '8865');
    " 2>/dev/null || echo "0.0.0.0 8865")
    BIND_ADDRESS="${_parsed%% *}"
    PORT="${_parsed##* }"
fi

# When TLS is enabled, nginx owns the external port – PHP binds internally only
if [[ "${AGENT_TLS_ENABLED}" == "true" ]]; then
    BIND_ADDRESS="127.0.0.1"
    PORT="${TLS_INTERNAL_PORT}"
    log_info "TLS mode: PHP built-in server binding on ${BIND_ADDRESS}:${PORT} (nginx on :${AGENT_PORT:-8865})"
fi

# Concurrency: without PHP_CLI_SERVER_WORKERS the built-in server handles all
# requests strictly serially – a single slow request (or a cron-wrapper call)
# blocks every UI page load. Configurable via env, sane default of 8 workers.
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-8}"

log_info "Starting Cronmanager agent on ${BIND_ADDRESS}:${PORT} (${PHP_CLI_SERVER_WORKERS} workers)"
exec php \
    -d opcache.enable=1 \
    -d opcache.enable_cli=1 \
    -d opcache.jit=off \
    -S "${BIND_ADDRESS}:${PORT}" "${AGENT_PHP}"
