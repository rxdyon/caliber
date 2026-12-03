#!/usr/bin/env bash
# Runs on the VDS after rsync to /opt/relay-src. Touches only /var/www/relay, the relay DB,
# /etc/nginx/snippets/relay.conf and the www-data cron line for Relay.
set -euo pipefail

SRC=/opt/relay-src
APP=/var/www/relay
BACKUP_DIR=/var/backups/relay
STAMP=$(date +%Y%m%d-%H%M%S)
PHP=php8.3; command -v $PHP >/dev/null || PHP=php
log() { printf '\n== %s\n' "$*"; }

# Fingerprint of the other sites, to prove at the end that nothing else changed
others_fingerprint() {
  { find /var/www -mindepth 1 -maxdepth 1 ! -name 'relay*' -printf '%f %T@\n' | sort; md5sum /etc/nginx/sites-enabled/* 2>/dev/null | grep -v rxdyon.tech; } | md5sum
}
BEFORE=$(others_fingerprint)

log "backup"
mkdir -p "$BACKUP_DIR"
if [ -d "$APP" ]; then
  tar -C /var/www -czf "$BACKUP_DIR/files-$STAMP.tgz" relay
fi
if mysql -e 'USE relay' 2>/dev/null; then
  mysqldump --single-transaction relay | gzip > "$BACKUP_DIR/db-$STAMP.sql.gz"
fi
ls -1t "$BACKUP_DIR" | tail -n +21 | sed "s#^#$BACKUP_DIR/#" | xargs -r rm -f   # keep the last 20

log "files"
mkdir -p "$APP/storage/logs" "$APP/storage/sessions" "$APP/storage/cards"
rsync -a --delete --exclude config.php --exclude storage/ --exclude .github/ --exclude tests/ "$SRC/" "$APP/"

FIRST_RUN=0
if [ ! -f "$APP/config.php" ]; then
  FIRST_RUN=1
  log "first run: database and config"
  DB_PASS=$(openssl rand -hex 18)
  APP_KEY=$(openssl rand -hex 32)
  mysql <<SQL
CREATE DATABASE IF NOT EXISTS relay CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'relay'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER 'relay'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON relay.* TO 'relay'@'localhost';
FLUSH PRIVILEGES;
SQL
  # Reuse Polina's OpenAI-compatible AI settings if present (values are never printed)
  AI_URL=""; AI_KEY=""; AI_MODEL=""
  if [ -f /opt/polina/.env ]; then
    AI_URL=$(grep -E '^AI_BASE_URL=' /opt/polina/.env | head -1 | cut -d= -f2- | tr -d "\"'" || true)
    AI_KEY=$(grep -E '^AI_API_KEY=' /opt/polina/.env | head -1 | cut -d= -f2- | tr -d "\"'" || true)
    AI_MODEL=$(grep -E '^AI_MODEL=' /opt/polina/.env | head -1 | cut -d= -f2- | tr -d "\"'" || true)
  fi
  AI_ON=false; [ -n "$AI_KEY" ] && AI_ON=true
  umask 027
  cat > "$APP/config.php" <<PHPCONF
<?php
return [
    'app' => ['url' => 'https://rxdyon.tech/relay', 'key' => '$APP_KEY'],
    'debug' => false,
    'timezone' => 'Europe/Moscow',
    'db' => ['host' => 'localhost', 'port' => 3306, 'name' => 'relay', 'user' => 'relay', 'pass' => '$DB_PASS'],
    'brand' => ['name' => 'Relay', 'partner' => 'Halcyon'],
    'support' => ['hours' => 'Ежедневно 10:00–22:00 (МСК)'],
    'ai' => [
        'enabled' => $AI_ON,
        'base_url' => '${AI_URL:-https://api.deepseek.com/v1}',
        'key' => '$AI_KEY',
        'model' => '${AI_MODEL:-deepseek-chat}',
        'knowledge' => '',
    ],
];
PHPCONF
  umask 022
fi
chown -R root:www-data "$APP"
chmod 640 "$APP/config.php"
chown -R www-data:www-data "$APP/storage"
find "$APP" -path "$APP/storage" -prune -o -type d -exec chmod 755 {} +

log "migrations"
sudo -u www-data $PHP "$APP/bin/migrate.php"
$PHP "$APP/bin/create-owner.php" /root/relay-owner.txt
chown -R www-data:www-data "$APP/storage"
sudo -u www-data $PHP -r 'require "'"$APP"'/src/bootstrap.php"; Relay\Core\Jobs::push("voice_warm", [], 20);' || true

log "daemons"
cp "$SRC/deploy/relay-poller@.service" /etc/systemd/system/relay-poller@.service
systemctl daemon-reload
for r in telegram vk jobs; do
  systemctl enable "relay-poller@$r" >/dev/null 2>&1 || true
  systemctl restart "relay-poller@$r"
done
sleep 2
for r in telegram vk jobs; do printf '%-22s %s\n' "relay-poller@$r" "$(systemctl is-active relay-poller@$r)"; done

log "cron"
CRON_LINE="* * * * * $PHP $APP/bin/worker.php >/dev/null 2>&1"
( crontab -u www-data -l 2>/dev/null | grep -v "$APP/bin/worker.php" || true; echo "$CRON_LINE" ) | crontab -u www-data -

log "nginx"
SNIPPET=/etc/nginx/snippets/relay.conf
OLD_SNIPPET=$(mktemp)
[ -f "$SNIPPET" ] && cp "$SNIPPET" "$OLD_SNIPPET" || : > "$OLD_SNIPPET"
cp "$SRC/deploy/nginx-relay.conf" "$SNIPPET"
if ! nginx -t 2>/tmp/relay-nginx.err; then
  cat /tmp/relay-nginx.err
  if [ -s "$OLD_SNIPPET" ]; then cp "$OLD_SNIPPET" "$SNIPPET"; else rm -f "$SNIPPET"; fi
  echo "nginx config invalid, snippet rolled back"; exit 1
fi
systemctl reload nginx
systemctl reload php8.3-fpm 2>/dev/null || true   # drop opcache

log "checks"
INCLUDED=1
grep -q 'snippets/relay' /etc/nginx/sites-enabled/rxdyon.tech 2>/dev/null || INCLUDED=0
check() { # url expected-code
  local code; code=$(curl -s -o /dev/null -w '%{http_code}' --resolve rxdyon.tech:443:127.0.0.1 "https://rxdyon.tech$1")
  printf '%-28s %s (want %s)\n' "$1" "$code" "$2"; [ "$code" = "$2" ]
}
FAIL=0
if [ "$INCLUDED" = 1 ]; then
  sleep 1
  check /relay/ 200 || FAIL=1
  check /relay/panel/login 200 || FAIL=1
  check /relay/api/health 200 || FAIL=1
  check /relay/config.php 404 || FAIL=1
  check /relay/assets/landing.css 200 || FAIL=1
  check /relay/legal/privacy 200 || FAIL=1
  check /relay/legal/consent 200 || FAIL=1
  check /relay/legal/offer 200 || FAIL=1
  check / 200 || FAIL=1
  curl -s --resolve rxdyon.tech:443:127.0.0.1 https://rxdyon.tech/relay/api/health | grep -q '"ok":true' || FAIL=1
else
  echo "rxdyon.tech does not include the snippet yet (vds-sites deploy adds it) — checking via PHP CLI"
  (cd "$APP/public" && sudo -u www-data env REQUEST_URI=/relay/api/health REQUEST_METHOD=GET $PHP index.php | grep -q '"ok":true') || FAIL=1
fi

if [ "$FAIL" = 1 ]; then
  log "checks failed — rolling back files"
  if [ -f "$BACKUP_DIR/files-$STAMP.tgz" ]; then
    rm -rf "$APP.failed"; mv "$APP" "$APP.failed"
    tar -C /var/www -xzf "$BACKUP_DIR/files-$STAMP.tgz"
    systemctl reload php8.3-fpm 2>/dev/null || true
    for r in telegram vk jobs; do systemctl restart "relay-poller@$r" 2>/dev/null || true; done
  fi
  tail -20 "$APP.failed/storage/logs/"*.log 2>/dev/null || true
  exit 1
fi

AFTER=$(others_fingerprint)
[ "$BEFORE" = "$AFTER" ] && echo "other sites: untouched" || echo "WARNING: other sites changed during deploy"
[ "$FIRST_RUN" = 1 ] && echo "owner credentials: /root/relay-owner.txt (root only)"
echo "relay $(cat "$APP/REVISION" 2>/dev/null || echo dev): deployed"
