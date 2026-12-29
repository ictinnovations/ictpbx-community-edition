#!/usr/bin/env bash
# First boot: create both databases, load the FusionPBX and ICTCore schemas,
# write ictcore.conf and generate every password and key. Every boot: refresh
# the shipped config, re-apply settings that come from the environment, then
# hand over to supervisord. Mirrors ictcore-ce-install.sh steps 5-17.
#
# Environment (all optional):
#   PUBLIC_HOST     address users and phones reach this PBX at (default: this host's IP)
#   ADMIN_PASSWORD  first-boot password for admin@ictcore.org (default: random, printed once)
#   SIP_EXT_IP      public IP to advertise in SIP/SDP when the container is behind NAT
#   RTP_START, RTP_END  media port range (default 16384-16583)
#   SMTP_HOST, SMTP_PORT, SMTP_USER, SMTP_PASS, SMTP_FROM  outgoing mail, first boot only
set -euo pipefail

ICTCORE_DIR=/usr/ictcore
CONF=$ICTCORE_DIR/etc/ictcore.conf
FPBX_DIR=/var/www/fusionpbx
PGBIN=/usr/pgsql-16/bin
PGDATA=/var/lib/pgsql/16/data

log()  { echo "[ictpbx] $*"; }
fail() { echo "[ictpbx] FATAL: $*" >&2; exit 1; }

# Set key = value inside one [section], leaving the same key in other sections alone.
ini_set() {
  local file="$1" section="$2" key="$3" value="$4"
  awk -v sec="$section" -v k="$key" -v v="$value" '
    /^[[:space:]]*\[/ { in_sec = ($0 ~ "^[[:space:]]*\\[" sec "\\][[:space:]]*$") }
    in_sec && $0 ~ "^[[:space:]]*" k "[[:space:]]*=" { print k " = " v; next }
    { print }
  ' "$file" > "$file.tmp" && cat "$file.tmp" > "$file" && rm -f "$file.tmp"
}
ini_get() {
  sed -n "/^\[$1\]/,/^\[/{s/^$2[[:space:]]*=[[:space:]]*//p}" "$CONF" | head -1 | sed 's/^"\(.*\)"$/\1/'
}

# Passwords end up in ictcore.conf, SQL and FreeSWITCH XML; keep them to
# characters that need no quoting in any of the three.
safe_secret() { [[ "$1" =~ ^[A-Za-z0-9._@%+=:,-]{8,64}$ ]]; }
random_secret() { openssl rand -hex 16; }

mysql_root() { mysql --protocol=socket -u root "$@"; }
psql_pg()    { runuser -u postgres -- "$PGBIN/psql" -v ON_ERROR_STOP=1 -qtA "$@"; }
psql_fpbx()  { PGPASSWORD="$PG_PASS" "$PGBIN/psql" -h 127.0.0.1 -U fusionpbx -d fusionpbx -v ON_ERROR_STOP=1 -qtA "$@"; }

# The address FreeSWITCH calls $${local_ip_v4}: the source address of the
# default route. The webrtc profile binds 5066 there, not on loopback.
LOCAL_IP=$(ip -4 route get 8.8.8.8 2>/dev/null | awk '{for(i=1;i<NF;i++) if($i=="src"){print $(i+1); exit}}')
[[ -n "$LOCAL_IP" ]] || LOCAL_IP=$(hostname -I | awk '{print $1}')
[[ -n "$LOCAL_IP" ]] || fail "could not determine this container's IP address"
PUBLIC_HOST="${PUBLIC_HOST:-}"

# ── shipped config into the config volume ────────────────────
# Files that come with the image are refreshed so an upgrade reaches them;
# ictcore.conf, the JWT keys and everything the PBX modules generated stay.
cp -a /usr/share/ictpbx-etc/. "$ICTCORE_DIR/etc/"
cp -an /usr/share/ictpbx-data/. "$ICTCORE_DIR/data/"
mkdir -p "$ICTCORE_DIR/etc/ssh" "$ICTCORE_DIR/log" "$ICTCORE_DIR/cache" "$ICTCORE_DIR/data" /var/log/ictcore
[[ -s "$ICTCORE_DIR/etc/freeswitch/directory/fpbx_webrtc.xml" ]] \
  || printf '<include>\n</include>\n' > "$ICTCORE_DIR/etc/freeswitch/directory/fpbx_webrtc.xml"
touch "$ICTCORE_DIR/log/ictcore.log"
chown -R ictcore:ictcore "$ICTCORE_DIR/etc" "$ICTCORE_DIR/log" "$ICTCORE_DIR/cache" "$ICTCORE_DIR/data" /var/log/ictcore
ln -sfn "$CONF" /etc/ictcore.conf

# FreeSWITCH state: recordings, voicemail, uploaded hold music.
mkdir -p /var/lib/freeswitch/db /var/lib/freeswitch/recordings \
         /var/lib/freeswitch/storage/voicemail /var/lib/freeswitch/storage/music_on_hold /run/php-fpm
chown -R freeswitch:daemon /var/lib/freeswitch
chmod 2775 /var/lib/freeswitch/storage/music_on_hold

# ── secrets ──────────────────────────────────────────────────
FIRST_BOOT=0
if [[ -f "$CONF" ]]; then
  DB_PASS=$(ini_get db pass)
  PG_PASS=$(ini_get fusionpbx pass)
  ESL_PASS=$(ini_get freeswitch password)
  ADMIN_PASS=$(ini_get gatewayhub password)
  [[ -n "$DB_PASS" && -n "$PG_PASS" && -n "$ESL_PASS" ]] || fail "$CONF is missing a database or event socket password"
else
  FIRST_BOOT=1
  DB_PASS=$(random_secret); PG_PASS=$(random_secret); ESL_PASS=$(random_secret)
  if [[ -n "${ADMIN_PASSWORD:-}" ]]; then
    safe_secret "$ADMIN_PASSWORD" || fail "ADMIN_PASSWORD must be 8-64 characters from A-Z a-z 0-9 . _ @ % + = : , -"
    ADMIN_PASS="$ADMIN_PASSWORD"; ADMIN_GENERATED=0
  else
    ADMIN_PASS=$(openssl rand -base64 18 | tr -dc 'A-Za-z0-9' | cut -c1-16); ADMIN_GENERATED=1
  fi
fi
USER_PASS=$(openssl rand -base64 18 | tr -dc 'A-Za-z0-9' | cut -c1-16)
WEB_HOST="${PUBLIC_HOST:-$LOCAL_IP}"

# ── MariaDB (installer step 5) ───────────────────────────────
if [[ ! -d /var/lib/mysql/mysql ]]; then
  log "initialising MariaDB"
  chown -R mysql:mysql /var/lib/mysql
  mariadb-install-db --user=mysql --datadir=/var/lib/mysql >/dev/null
fi
chown -R mysql:mysql /var/lib/mysql
/usr/local/bin/ictpbx-mysqld --user=mysql --datadir=/var/lib/mysql >/tmp/mariadb-boot.log 2>&1 &
for i in $(seq 1 60); do
  mysqladmin --protocol=socket -u root ping --silent 2>/dev/null && break
  [[ $i -eq 60 ]] && { cat /tmp/mariadb-boot.log; fail "MariaDB did not start"; }
  sleep 1
done
mysql_root <<SQL
DROP USER IF EXISTS ''@'localhost';
DROP USER IF EXISTS ''@'$(hostname)';
DROP DATABASE IF EXISTS test;
CREATE DATABASE IF NOT EXISTS ictfax CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'ictfax'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER 'ictfax'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON ictfax.* TO 'ictfax'@'localhost';
FLUSH PRIVILEGES;
SQL

# ── PostgreSQL (installer step 6) ────────────────────────────
mkdir -p "$PGDATA" /run/postgresql
chown -R postgres:postgres /var/lib/pgsql /run/postgresql; chmod 700 "$PGDATA"
if [[ ! -s "$PGDATA/PG_VERSION" ]]; then
  log "initialising PostgreSQL"
  runuser -u postgres -- "$PGBIN/initdb" -D "$PGDATA" -E UTF8 --locale=C \
    --auth-local=peer --auth-host=md5 >/dev/null
fi
runuser -u postgres -- "$PGBIN/pg_ctl" -D "$PGDATA" -w -t 60 -l /tmp/postgres-boot.log \
  -o "-c listen_addresses=127.0.0.1" start >/dev/null || { cat /tmp/postgres-boot.log; fail "PostgreSQL did not start"; }
if [[ "$(psql_pg -c "SELECT 1 FROM pg_roles WHERE rolname='fusionpbx'")" != "1" ]]; then
  psql_pg -c "CREATE USER fusionpbx WITH PASSWORD '${PG_PASS}'"
fi
psql_pg -c "ALTER USER fusionpbx WITH PASSWORD '${PG_PASS}'"
if [[ "$(psql_pg -c "SELECT 1 FROM pg_database WHERE datname='fusionpbx'")" != "1" ]]; then
  psql_pg -c "CREATE DATABASE fusionpbx OWNER fusionpbx"
fi

# ── FusionPBX schema and seed rows (installer step 8) ────────
# 5.5.7 reads this with parse_ini_file() and no sections, so the keys are
# pre-flattened. apache owns it (upgrade_schema.php runs as apache); group
# ictcore lets ICTCore read it.
mkdir -p /etc/fusionpbx
cat > /etc/fusionpbx/config.conf <<FPBXCONF
database.0.type = pgsql
database.0.host = 127.0.0.1
database.0.port = 5432
database.0.name = fusionpbx
database.0.username = fusionpbx
database.0.password = "${PG_PASS}"
document.0.root = ${FPBX_DIR}
temp.0.dir = /tmp
php.0.dir = /usr/bin
FPBXCONF
chown apache:ictcore /etc/fusionpbx/config.conf
chmod 640 /etc/fusionpbx/config.conf

if [[ "$(psql_fpbx -c "SELECT to_regclass('public.v_domains') IS NOT NULL")" != "t" ]]; then
  log "loading the FusionPBX schema (takes a minute)"
  runuser -u apache -- php "$FPBX_DIR/core/upgrade/upgrade_schema.php" >/tmp/fusionpbx-schema.log 2>&1 \
    || { tail -30 /tmp/fusionpbx-schema.log; fail "FusionPBX schema load failed"; }
  n=$(psql_fpbx -c "SELECT count(*) FROM information_schema.tables WHERE table_schema='public' AND table_name LIKE 'v_%'")
  [[ "${n:-0}" -ge 50 ]] || { tail -30 /tmp/fusionpbx-schema.log; fail "FusionPBX schema created only ${n:-0} tables"; }
  log "FusionPBX schema loaded ($n tables)"
fi
# The first domain is named after the address phones register to.
psql_fpbx <<SQL
INSERT INTO v_domains (domain_uuid, domain_name, domain_enabled)
SELECT gen_random_uuid(), '${WEB_HOST}', 'true' WHERE NOT EXISTS (SELECT 1 FROM v_domains);
INSERT INTO v_default_settings (default_setting_uuid, default_setting_category, default_setting_subcategory,
  default_setting_name, default_setting_value, default_setting_enabled)
SELECT gen_random_uuid(), 'provision', 'enabled', 'boolean', 'true', true
WHERE NOT EXISTS (SELECT 1 FROM v_default_settings WHERE default_setting_category='provision' AND default_setting_subcategory='enabled');
INSERT INTO v_default_settings (default_setting_uuid, default_setting_category, default_setting_subcategory,
  default_setting_name, default_setting_value, default_setting_enabled)
SELECT gen_random_uuid(), 'provision', 'http_domain_filter', 'boolean', 'false', true
WHERE NOT EXISTS (SELECT 1 FROM v_default_settings WHERE default_setting_category='provision' AND default_setting_subcategory='http_domain_filter');
SQL
FPBX_DOMAIN_UUID=$(psql_fpbx -c "SELECT domain_uuid FROM v_domains WHERE domain_enabled='true' ORDER BY domain_uuid LIMIT 1")

# ── ICTCore schema (installer step 10) ───────────────────────
# Same files, same order as ictcore-ce-install.sh. tools/mirror-ce.sh checks
# every name below exists in the community tree.
DB_DIR=$ICTCORE_DIR/db
if [[ "$(mysql_root -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='ictfax' AND table_name='account'")" != "1" ]]; then
  log "loading the ICTCore schema"
  BASE_SCHEMA=database.sql
  [[ -f "$DB_DIR/mariadb-schema.sql" ]] && BASE_SCHEMA=mariadb-schema.sql
  SCHEMA_FILES=(
      "$BASE_SCHEMA"
      core_seed.sql
      tenant.sql
      voice.sql
      fax.sql
      sms.sql
      email.sql
      password_policy.sql
      contact_dnc.sql
      login_attempts.sql
      retry_interval.sql
      pbx_quota_extensions.sql
      provider_fpbx_cols.sql
      provider_fpbx_gateway_uuid.sql
      route_fpbx_dialplan_uuid.sql
      cdr_enriched_columns.sql
      extension_config.sql
      api_key.sql
      integration_api.sql
  )
  for f in "${SCHEMA_FILES[@]}"; do
    [[ -f "$DB_DIR/$f" ]] || { log "  missing $f, skipped"; continue; }
    mysql_root ictfax < "$DB_DIR/$f" 2>/tmp/mysql-load.err || log "  errors in $f (continuing): $(tail -3 /tmp/mysql-load.err | tr '\n' ' ')"
  done
fi
# Idempotent, so also applied on every later boot (picks up image upgrades).
mysql_root ictfax <<'SQL'
CREATE TABLE IF NOT EXISTS login_attempt (
    login_attempt_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT(6) NOT NULL,
    attempts    INT DEFAULT 0,
    ip_address  VARCHAR(255)
);
ALTER TABLE spool ADD COLUMN IF NOT EXISTS cost DECIMAL(10,4) DEFAULT 0;
ALTER TABLE tenant ADD COLUMN IF NOT EXISTS outbound_caller_id VARCHAR(32) NULL DEFAULT NULL;
SQL
if [[ -f "$DB_DIR/integration_api.sql" ]]; then
  mysql_root ictfax < "$DB_DIR/integration_api.sql" 2>/tmp/mysql-load.err \
    || log "errors in integration_api.sql (continuing): $(tail -3 /tmp/mysql-load.err | tr '\n' ' ')"
fi

# The seed sets the demo passwords helloAdmin/helloUser; they are replaced
# below whenever the seed runs, including on a fresh database volume paired
# with an existing config volume.
SEEDED=0
if [[ "$(mysql_root -N -B -e "SELECT COUNT(*) FROM ictfax.usr")" == "0" ]]; then
  log "seeding roles and the admin account"
  SEEDED=1
  DATA_FILES=(role_admin.sql role_end_user.sql demo_users.sql)
  for f in "${DATA_FILES[@]}"; do
    [[ -f "$DB_DIR/data/$f" ]] || { log "  missing data/$f, skipped"; continue; }
    mysql_root ictfax < "$DB_DIR/data/$f" 2>/tmp/mysql-load.err \
      || log "  errors in data/$f (continuing): $(tail -3 /tmp/mysql-load.err | tr '\n' ' ')"
  done
fi
if [[ -n "$FPBX_DOMAIN_UUID" ]]; then
  mysql_root ictfax -e "UPDATE tenant SET fpbx_domain_uuid='${FPBX_DOMAIN_UUID}' WHERE tenant_id=1 AND (fpbx_domain_uuid IS NULL OR fpbx_domain_uuid='')"
fi

# ── ictcore.conf (installer step 11) ─────────────────────────
if [[ "$FIRST_BOOT" == "1" ]]; then
  cat > "$CONF" <<CONF
[company]
name = ICTPBX

[website]
host  = ${WEB_HOST}
port  = 80
path  = /api/
url   = http://${WEB_HOST}/api

[provisioning]
host = ${WEB_HOST}
port = 5080
wss  = 443

[security]
hash_type    = RS256
token_expiry = 31104000
private_key  = /usr/ictcore/etc/ssh/ib_node
public_key   = /usr/ictcore/etc/ssh/ib_node.pub

[gatewayhub]
url      = http://127.0.0.1/api/responses
username = admin@ictcore.org
password = ${ADMIN_PASS}

[node]
id = 1

[db]
host = localhost
port = 3306
user = ictfax
name = ictfax
type = mysql
pass = "${DB_PASS}"

[sendmail]
from = ${SMTP_FROM:-}
host = ${SMTP_HOST:-}
port = ${SMTP_PORT:-}
user = ${SMTP_USER:-}
pass = ${SMTP_PASS:-}

[freeswitch]
user     = user
password = ${ESL_PASS}
host     = 127.0.0.1
port     = 8021
fs_cli   = /var/log/freeswitch/freeswitch.log

[kannel]
host =
port =
user =
pass =

[site]
title = ICTPBX

[domain]
name = ${WEB_HOST}

[edition]
mode = community

[fusionpbx]
host = 127.0.0.1
port = 5432
name = fusionpbx
user = fusionpbx
pass = "${PG_PASS}"
CONF
elif [[ -n "$PUBLIC_HOST" ]]; then
  ini_set "$CONF" website      host "$PUBLIC_HOST"
  ini_set "$CONF" website      url  "http://$PUBLIC_HOST/api"
  ini_set "$CONF" provisioning host "$PUBLIC_HOST"
  ini_set "$CONF" domain       name "$PUBLIC_HOST"
fi
chown ictcore:ictcore "$CONF"
chmod 640 "$CONF"

# ── JWT keypair (installer step 12) ──────────────────────────
SSH_DIR=$ICTCORE_DIR/etc/ssh
if [[ ! -f "$SSH_DIR/ib_node" ]]; then
  log "generating the JWT keypair"
  openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out "$SSH_DIR/ib_node" 2>/dev/null
  openssl rsa -in "$SSH_DIR/ib_node" -pubout -out "$SSH_DIR/ib_node.pub" 2>/dev/null
  openssl req -new -x509 -key "$SSH_DIR/ib_node" -out "$SSH_DIR/ib_node.crt" -days 3650 \
    -subj "/CN=${WEB_HOST}/O=ICTCore" 2>/dev/null
  cp "$SSH_DIR/ib_node" "$SSH_DIR/ib_node.pem"
  chown ictcore:ictcore "$SSH_DIR"/ib_node*
  chmod 640 "$SSH_DIR/ib_node" "$SSH_DIR/ib_node.pem"
  chmod 644 "$SSH_DIR/ib_node.pub" "$SSH_DIR/ib_node.crt"
fi

# ── accounts (installer step 15) ─────────────────────────────
if [[ "$SEEDED" == "1" ]]; then
  mysql_root ictfax -e "UPDATE usr SET passwd=MD5('${ADMIN_PASS}') WHERE email='admin@ictcore.org'; UPDATE usr SET passwd=MD5('${USER_PASS}') WHERE email='user@ictcore.org';"
  umask 077
  printf 'admin@ictcore.org  %s\nuser@ictcore.org   %s\n' "$ADMIN_PASS" "$USER_PASS" > "$ICTCORE_DIR/etc/initial-credentials.txt"
  umask 022
fi
if [[ "$FIRST_BOOT" == "1" ]]; then
  if [[ -n "${SMTP_HOST:-}" ]]; then
    mysql_root ictfax -e "INSERT INTO provider (name, type, host, port, username, password, active, tenant_id)
      SELECT 'SMTP', 'smtp', '${SMTP_HOST}', ${SMTP_PORT:-587}, '${SMTP_USER:-}', '${SMTP_PASS:-}', 1, 1 FROM dual
      WHERE NOT EXISTS (SELECT 1 FROM provider WHERE type='smtp' AND tenant_id=1)"
  fi
fi

# ── FreeSWITCH settings from the environment ─────────────────
A=/etc/freeswitch/autoload_configs
sed -i "s|name=\"password\" value=\"[^\"]*\"|name=\"password\" value=\"${ESL_PASS}\"|" $A/event_socket.conf.xml
RTP_START="${RTP_START:-16384}"; RTP_END="${RTP_END:-16583}"
[[ "$RTP_START" =~ ^[0-9]+$ && "$RTP_END" =~ ^[0-9]+$ && "$RTP_START" -lt "$RTP_END" ]] || fail "RTP_START/RTP_END must be numbers, start below end"
sed -i -e "s|<param name=\"rtp-start-port\" value=\"[0-9]*\"/>|<param name=\"rtp-start-port\" value=\"${RTP_START}\"/>|" \
       -e "s|<param name=\"rtp-end-port\" value=\"[0-9]*\"/>|<param name=\"rtp-end-port\" value=\"${RTP_END}\"/>|" $A/switch.conf.xml
EXT_IP="${SIP_EXT_IP:-auto-nat}"
for p in /etc/freeswitch/sip_profiles/webrtc.xml "$ICTCORE_DIR/etc/freeswitch/sip_profiles/ictcore.xml"; do
  sed -i -e "s|<param name=\"ext-rtp-ip\" value=\"[^\"]*\"/>|<param name=\"ext-rtp-ip\" value=\"${EXT_IP}\"/>|" \
         -e "s|<param name=\"ext-sip-ip\" value=\"[^\"]*\"/>|<param name=\"ext-sip-ip\" value=\"${EXT_IP}\"/>|" "$p"
done

sed "s|__FS_WS_IP__|${LOCAL_IP}|g" /usr/share/ictpbx/httpd-ictpbx.conf > /etc/httpd/conf.d/ictpbx.conf

# ── files generated from the database ────────────────────────
# One <domain> per tenant in the directory wrapper, and mod_callcenter's
# queue list. The image's copies of both are empty until these run.
# (Every PHP CLI run on this stack prints a harmless duplicate-imagick warning.)
if ! gen_out=$(runuser -u ictcore -- php -r 'chdir("/usr/ictcore/core"); include_once "Core.php";
  $ok = \ICT\Core\FpbxDomain::write_directory_wrapper();
  try { \ICT\Core\CallQueue::sync_callcenter_conf(\ICT\Core\FpbxDomain::fpbx_db()); } catch (\Throwable $e) { fwrite(STDERR, "callcenter: ".$e->getMessage()."\n"); }
  exit($ok ? 0 : 1);' 2>&1); then
  log "directory wrapper not written yet; it is written on the first extension save"
fi
printf '%s\n' "$gen_out" | grep -v -i -e imagick -e '^$' || true

# Route cache: an upgraded image may add or rename API classes.
rm -f "$ICTCORE_DIR"/cache/*

# ── hand over to supervisord ─────────────────────────────────
mysqladmin --protocol=socket -u root shutdown 2>/dev/null || true
runuser -u postgres -- "$PGBIN/pg_ctl" -D "$PGDATA" -w -m fast stop >/dev/null || true
wait 2>/dev/null || true

if [[ "$SEEDED" == "1" ]]; then
  log "──────────────────────────────────────────────────────────"
  log "ICTPBX is ready: http://${WEB_HOST}/"
  if [[ "$FIRST_BOOT" == "1" && "${ADMIN_GENERATED:-1}" == "0" ]]; then
    log "  admin@ictcore.org  password: the ADMIN_PASSWORD you set"
  else
    log "  admin@ictcore.org  password: ${ADMIN_PASS}"
  fi
  log "  user@ictcore.org   password: ${USER_PASS}"
  log "These are also in /usr/ictcore/etc/initial-credentials.txt"
  log "──────────────────────────────────────────────────────────"
fi
exec "$@"
