#!/usr/bin/env bash
set -Eeuo pipefail
# KP Helpdesk 1.1 - Copyright (C) 2026 Rózsár Gábor / Kernel Pánik
# SPDX-License-Identifier: GPL-2.0-only
# Fresh Debian 13 host, root: bash install.sh
if (( EUID != 0 )); then echo 'HIBA: rootként futtasd: bash install.sh' >&2; exit 1; fi
. /etc/os-release
if [[ "${ID:-}" != debian || "${VERSION_ID:-}" != 13 ]]; then
  echo 'HIBA: kizárólag Debian 13 (trixie) rendszeren használható.' >&2; exit 1
fi
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INSTALL_DIR=/opt/kp-helpdesk
STATE_DIR=/var/lib/kp-helpdesk
CFG_DIR=/etc/kp-helpdesk
CFG="$CFG_DIR/config.php"
SECRETS=/root/kp-helpdesk-secrets.txt
SITE=/etc/nginx/sites-available/kp-helpdesk
if [[ -e "$CFG" || -e "$STATE_DIR/helpdesk.sqlite" || -e "$SITE" || -e "$INSTALL_DIR" ]]; then
  echo 'HIBA: létező telepítésre nem írok rá. Ez a telepítő tiszta Debianra készült.' >&2; exit 1
fi
for file in src/core.php public/api.php db/schema.sql config/config.php.dist nginx/kp-helpdesk.conf.template bin/housekeeping.php; do
  if [[ ! -f "$HERE/$file" ]]; then echo "HIBA: hiányzik: $file" >&2; exit 1; fi
done
IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
if [[ ! "$IP" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]]; then
  echo 'HIBA: nem találtam IPv4-címet. Állítsd be a gép hálózatát, és futtasd újra.' >&2; exit 1
fi
if [[ -e /etc/nginx/sites-enabled/kp-helpdesk ]]; then
  echo 'HIBA: már létezik KP Nginx-szabály.' >&2; exit 1
fi
printf '== KP Helpdesk 1.1 | Debian 13 | %s ==\n' "$IP"
echo '[1/7] Csomagok telepítése'
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends nginx php8.4-cli php8.4-fpm php8.4-sqlite3 php8.4-mbstring sqlite3 curl ca-certificates openssl

echo '[2/7] Alkalmazásfájlok'
install -d -m 0755 -o root -g root "$INSTALL_DIR"
cp -a "$HERE/src" "$HERE/public" "$HERE/db" "$HERE/bin" "$HERE/nginx" "$INSTALL_DIR/"
chown -R root:root "$INSTALL_DIR"
find "$INSTALL_DIR" -type d -exec chmod 0755 {} +
find "$INSTALL_DIR" -type f -exec chmod 0644 {} +
chmod 0755 "$INSTALL_DIR/bin/apply-config.sh"
install -d -m 0750 -o www-data -g www-data "$STATE_DIR"
install -d -m 0700 -o www-data -g www-data "$STATE_DIR/backups"
install -d -m 0750 -o root -g www-data "$CFG_DIR"

echo '[3/7] HTTPS önaláírt tanúsítvány (IP SAN)'
install -d -m 0700 -o root -g root /etc/ssl/kp-helpdesk
openssl req -x509 -newkey rsa:3072 -sha256 -nodes -days 365 \
  -keyout /etc/ssl/kp-helpdesk/server.key \
  -out /etc/ssl/kp-helpdesk/server.crt \
  -subj "/CN=$IP" -addext "subjectAltName=IP:$IP,IP:127.0.0.1,DNS:localhost" >/dev/null 2>&1
chmod 0600 /etc/ssl/kp-helpdesk/server.key
chmod 0644 /etc/ssl/kp-helpdesk/server.crt
sed "s/@@PUBLIC_URL@@/https:\/\/$IP/g" "$HERE/config/config.php.dist" > "$CFG"
chown root:www-data "$CFG"
chmod 0640 "$CFG"

echo '[4/7] SQLite, kezdeti fiók, API-token'
ADMIN_PASSWORD="$(php8.4 -r "echo rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');")"
API_TOKEN="$(php8.4 -r 'echo bin2hex(random_bytes(32));')"
printf '%s\n%s\n' "$ADMIN_PASSWORD" "$API_TOKEN" | runuser -u www-data -- env KP_CONFIG="$CFG" /usr/bin/php8.4 "$INSTALL_DIR/bin/init-db.php"
chmod 0600 "$STATE_DIR/helpdesk.sqlite"
chown www-data:www-data "$STATE_DIR/helpdesk.sqlite"
(
  umask 077
  printf '%s\n' \
    'KP Helpdesk 1.1 / kezdeti adatok (API-kulcscsere után az itt szereplő token ÉRVÉNYTELEN)' \
    'Admin felhasználó: admin' \
    "Admin jelszó: $ADMIN_PASSWORD" \
    "Hermes API-token: $API_TOKEN" \
    "URL: https://$IP/" > "$SECRETS"
)
chmod 0600 "$SECRETS"

echo '[5/7] Nginx, PHP-FPM, konfiguráció érvényesítése'
# A szokásos Debian Nginx welcome oldal helyére kerül a KP Helpdesk.
[[ ! -L /etc/nginx/sites-enabled/default ]] || rm /etc/nginx/sites-enabled/default
ln -s "$SITE" /etc/nginx/sites-enabled/kp-helpdesk
systemctl enable --now php8.4-fpm
# Első telepítéskor az Nginx még nem indítható a generált vhost nélkül.
KP_NGINX_OUTPUT="$SITE" KP_THEME_OUTPUT="$INSTALL_DIR/public/assets/theme.css" KP_CONFIG="$CFG" /usr/bin/php8.4 "$INSTALL_DIR/bin/apply-config.php"
nginx -t
systemctl enable --now nginx
systemctl reload nginx

echo '[6/7] Háttérfeladatok (SMTP sor, emlékeztető, SQLite backup)'
install -m 0644 "$HERE/systemd/kp-helpdesk-housekeeping.service" /etc/systemd/system/
install -m 0644 "$HERE/systemd/kp-helpdesk-housekeeping.timer" /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now kp-helpdesk-housekeeping.timer

echo '[7/7] HTTPS működés ellenőrzése'
if ! curl --noproxy '*' --cacert /etc/ssl/kp-helpdesk/server.crt --resolve "${IP}:443:127.0.0.1" -fsS --max-time 10 "https://$IP/" >/dev/null; then
  echo 'FIGYELEM: helyi HTTPS teszt sikertelen, lásd: journalctl -u nginx -u php8.4-fpm' >&2; exit 1
fi
printf '\nKÉSZ: KP Helpdesk 1.1\nWeb: https://%s/\nAdmin: admin\nJelszó: %s\nHermes API-token: %s\n' "$IP" "$ADMIN_PASSWORD" "$API_TOKEN"
echo "Titkok: $SECRETS"
echo "Központi konfiguráció: $CFG"
echo "Konfiguráció érvényesítése: $INSTALL_DIR/bin/apply-config.sh"
echo 'A böngésző az önaláírt tanúsítvány miatt figyelmeztet. Ez laborban várható.'
echo 'A HTTPS-tanúsítvány SHA256-ujjlenyomata a Hermes-prompt egyszeri beállításához:'
openssl x509 -in /etc/ssl/kp-helpdesk/server.crt -noout -fingerprint -sha256
echo 'A Hermeshez a CA/tanúsítvány biztonságos másolása és ellenőrzése szükséges; ne kapcsold ki a TLS-ellenőrzést.'
